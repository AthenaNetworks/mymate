<?php

namespace App\Actions\Alerts;

use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\AlertMessages;
use App\Actions\Alerts\Messages\AlertSummary;
use App\Actions\Alerts\Messages\DiscordMessage;
use App\Actions\Alerts\Messages\DiscordPost;
use App\Actions\Alerts\Messages\EmailContent;
use App\Actions\Alerts\Messages\RecoveryProgress;
use App\Actions\Alerts\Messages\TeamsCard;
use App\Enums\AlertCondition;
use App\Enums\TransportType;
use App\Jobs\DeliverAlertEmailJob;
use App\Jobs\DeliverNocgenieAlertJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Support\EngineLog;
use App\Support\MailSettings;
use App\Support\OutboundError;
use App\Support\OutboundHostGuard;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use RuntimeException;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Deliver one alert to every enabled transport on its policy.
 * Per-transport failures are isolated + logged (never the secret). Marks the event
 * delivered if at least one transport accepted it.
 */
class SendAlert
{
    /** The hosted NOCgenie service; a transport can point at a self-hosted one instead. */
    public const NOCGENIE_URL = 'https://app.nocgenie.com';

    public function __construct(private MailSettings $mail, private AlertMessages $messages) {}

    public function send(AlertPolicy $policy, AlertEvent $event): void
    {
        $this->fire($policy, $event);
    }

    /**
     * Alerts of one outage that go in one message ({@see AlertEvent::$sent_with}). Only for the
     * transports that get recovery updates, since the recovery is shared too: the others get each alert.
     *
     * @param  non-empty-list<AlertEvent>  $events
     */
    public function sendTogether(AlertPolicy $policy, array $events): void
    {
        $lead = array_shift($events);
        $this->fire($policy, $lead);
        foreach ($events as $event) {
            $this->fire($policy, $event, updates: false);
            if ($lead->delivered && ! $event->delivered) {
                $event->update(['delivered' => true]);
            }
        }
    }

    /** @param  bool|null  $updates  as in {@see recover()} */
    private function fire(AlertPolicy $policy, AlertEvent $event, ?bool $updates = null): void
    {
        $delivered = false;
        $queued = false;
        $text = $this->firingText($event);
        $context = $this->webhookContext('alert.firing', $policy, $event);

        foreach ($policy->transports->where('enabled', true) as $transport) {
            if ($updates !== null && $transport->getsRecoveryUpdates() !== $updates) {
                continue;
            }
            try {
                if ($transport->type === TransportType::Nocgenie) {
                    // A pager mustn't lose a page to a short outage, so NOCgenie goes through a
                    // queued job that retries for ~20 min; it marks the event delivered itself.
                    DeliverNocgenieAlertJob::deliverLater($transport, $event, $text, $context);
                    $queued = true;

                    continue;
                }
                if ($this->isQueued($transport)) {
                    // It may draw graphs or have to wait, and it marks the event delivered itself.
                    DeliverAlertEmailJob::dispatch($transport->id, $event->id, false);
                    $queued = true;

                    continue;
                }
                if ($transport->type === TransportType::Teams) {
                    $this->post($transport->config, $this->messages->simpleTeams($policy, $event, false, $text));
                } else {
                    $this->deliver($transport, $event->sent_with !== null && $transport->getsRecoveryUpdates() ? $this->togetherText($policy, $event, $text) : $text, $context);
                }
                $delivered = true;
            } catch (\Throwable $e) {
                EngineLog::error('alert: transport failed', [
                    'transport_id' => $transport->id,
                    'type' => $transport->type->value,
                    // Never the raw message: a connection failure's ends with the request URL,
                    // which is the secret for a webhook and holds Telegram's bot token.
                    'error' => OutboundError::reason($e),
                ]);
            }
        }

        // A queued job (NOCgenie, a formatted message, Discord) marks the event delivered when it lands;
        // don't undo that here.
        if ($delivered || ! $queued) {
            $event->update(['delivered' => $delivered]);
        }
    }

    /**
     * Notify that a previously-firing condition has cleared (recovery alert). Same
     * transports as the firing alert, prefixed so it reads as a resolution. Best-effort
     * + isolated per transport, like {@see send()}. For a device that held others back, `$progress`
     * says how many of them are back.
     */
    public function sendRecovery(AlertPolicy $policy, AlertEvent $event, ?RecoveryProgress $progress = null): void
    {
        $this->recover($policy, $event, $progress);
    }

    /** More of the devices behind it are back. Only for transports people read ({@see AlertTransport::getsRecoveryUpdates()}). */
    public function sendRecoveryUpdate(AlertPolicy $policy, AlertEvent $event, RecoveryProgress $progress): void
    {
        $this->recover($policy, $event, $progress, updates: true);
    }

    /** The alert upstream reported this device as back. The transports that don't list devices still need its own recovery. */
    public function sendRecoveryReportedUpstream(AlertPolicy $policy, AlertEvent $event): void
    {
        $this->recover($policy, $event, null, updates: false);
    }

    /** @param  bool|null  $updates  only the transports that get updates, or only those that don't; null = all */
    private function recover(AlertPolicy $policy, AlertEvent $event, ?RecoveryProgress $progress, ?bool $updates = null): void
    {
        $context = $this->webhookContext('alert.resolved', $policy, $event);

        foreach ($policy->transports->where('enabled', true) as $transport) {
            if ($updates !== null && $transport->getsRecoveryUpdates() !== $updates) {
                continue;
            }
            // No update follows on these, so their one recovery is the end of it.
            $says = $progress !== null && $progress->updates && ! $transport->getsRecoveryUpdates()
                ? self::alone($event, $progress)
                : $progress;
            $message = $this->recoveryText($event, $says);
            try {
                if ($transport->type === TransportType::Nocgenie) {
                    DeliverNocgenieAlertJob::deliverLater($transport, $event, $message, $context);

                    continue;
                }
                if ($this->isQueued($transport)) {
                    dispatch((new DeliverAlertEmailJob($transport->id, $event->id, true))->saying($says));

                    continue;
                }
                if ($transport->type === TransportType::Teams) {
                    $this->post($transport->config, $this->messages->simpleTeams($policy, $event, true, $event->message, $says));
                } else {
                    $people = ! in_array($transport->type, [TransportType::Webhook, TransportType::Pagerduty], true);
                    $this->deliver($transport, $people ? $this->readableRecovery($policy, $event, $says) : $message, $context);
                }
            } catch (\Throwable $e) {
                EngineLog::error('alert: recovery transport failed', [
                    'transport_id' => $transport->id,
                    'type' => $transport->type->value,
                    'error' => OutboundError::reason($e), // as in send(): never the raw message
                ]);
            }
        }
    }

    /**
     * What a recovery says on a transport without updates: its own device and those behind it, not
     * the others of a shared STILL DOWN, which each got an alert there and get a recovery too.
     */
    private static function alone(AlertEvent $event, RecoveryProgress $progress): RecoveryProgress
    {
        $own = $event->sent_with === null ? $progress->counted : array_values(array_intersect($progress->counted, $event->dependents ?? []));

        return new RecoveryProgress($own, array_values(array_intersect($progress->back, $own)));
    }

    /** One line for every device of a shared STILL DOWN, or its recovery with `$progress`; `$else` if that fails. */
    private function togetherText(AlertPolicy $policy, AlertEvent $event, string $else, ?RecoveryProgress $progress = null): string
    {
        try {
            $context = $this->messages->context($policy, $event, $progress !== null, $progress, together: true);
        } catch (\Throwable $e) {
            EngineLog::warning('alert: shared wording failed, sent the plain one', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return $else;
        }
        if ($context['group'] === null) {
            return $else;
        }

        return ($progress !== null ? $context['alert']['emoji'].' '.$context['alert']['resolved_message'] : $context['alert']['message']).' '.AlertMessages::names($context);
    }

    /**
     * Firing text with how long the breach was sustained before it fired,
     * e.g. "Device X is down. (sustained 10 min)". Zero for instant (duration_minutes=0)
     * policies - breach_started_at and fired_at are the same timestamp there - so no
     * pointless "(sustained 0 min)" is appended.
     */
    private function firingText(AlertEvent $event): string
    {
        if ($event->breach_started_at === null) {
            return $event->message;
        }

        $minutes = (int) $event->breach_started_at->diffInMinutes($event->fired_at ?? now());

        return $minutes > 0 ? "{$event->message} (sustained {$minutes} min)" : $event->message;
    }

    /**
     * Recovery text, prefixed with the real outage length - from when the breach
     * actually started to when the condition actually cleared (`recovery_started_at`),
     * not counting the recovery-confirmation wait itself. "Resolved after N min: ..." reads
     * naturally regardless of condition wording (device down, high util, ...). Instant
     * policies never set `recovery_started_at`, so they fall back to the original
     * unprefixed "Resolved: ..." (unchanged behaviour). An update, or the message that ends a series
     * of them, says how many of the devices behind it are back instead.
     */
    private function recoveryText(AlertEvent $event, ?RecoveryProgress $progress = null): string
    {
        if ($progress !== null && ($progress->isUpdate() || $progress->followUp)) {
            $name = preg_match('/^device:(\d+)/', $event->dedupe_key, $m) === 1 ? (string) Device::whereKey((int) $m[1])->value('name') : '';

            return ($progress->isUpdate() ? '🔄 Update: ' : '✅ Resolved: ')
                .($progress->followUp ? '' : "{$name} is back. ")
                .count($progress->back).' of '.count($progress->counted).' devices behind '.($progress->followUp ? $name : 'it').' are back.';
        }
        if ($event->breach_started_at !== null && $event->recovery_started_at !== null) {
            $minutes = (int) $event->breach_started_at->diffInMinutes($event->recovery_started_at);
            if ($minutes > 0) {
                return "✅ Resolved after {$minutes} min: {$event->message}";
            }
        }

        return '✅ Resolved: '.$event->message;
    }

    /**
     * The same for people: how things are now, then the alert that is over. Programs (a webhook,
     * NOCgenie, PagerDuty) keep {@see recoveryText()}, which they may match on.
     */
    private function readableRecovery(AlertPolicy $policy, AlertEvent $event, ?RecoveryProgress $progress): string
    {
        if ($progress !== null && $event->sent_with !== null && $progress->shared((int) substr($event->dedupe_key, strlen('device:')))) {
            return $this->togetherText($policy, $event, $this->recoveryText($event, $progress), $progress);
        }
        if ($progress !== null && ($progress->isUpdate() || $progress->followUp)) {
            return $this->recoveryText($event, $progress); // it says how many devices are back
        }
        try {
            $alert = $this->messages->context($policy, $event, true)['alert'];
        } catch (\Throwable $e) {
            EngineLog::warning('alert: recovery wording failed, sent the plain one', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return $this->recoveryText($event, $progress);
        }
        $down = $alert['kind'] === AlertCondition::DeviceDown->value && $alert['resolved_message'] !== AlertContext::CLOSED;
        $lasted = $alert['duration'] !== null ? ' ('.($down ? 'down ' : 'after ').$alert['duration'].')' : '';

        return '✅ '.rtrim($alert['resolved_message'], '.').$lasted.'. '.AlertSummary::ORIGINAL.$event->message;
    }

    /**
     * The structured part of a generic Webhook POST, sent beside `text` so a receiver
     * (an on-call tool, a script) can pair a recovery with its alert without parsing the
     * wording. `alert.dedupe_key` is stable for the life of the condition; `message`
     * can change while it fires (a latency or utilisation figure), so match on the key.
     *
     * @return array<string, mixed>
     */
    private function webhookContext(string $kind, AlertPolicy $policy, AlertEvent $event): array
    {
        $condition = $policy->condition;

        return [
            'source' => 'mymate',
            'version' => 1,
            'event' => $kind,
            'instance' => rtrim((string) config('app.url'), '/'),
            'alert' => [
                'id' => $event->id,
                'dedupe_key' => $event->dedupe_key,
                'status' => $kind === 'alert.resolved' ? 'resolved' : 'firing',
                'message' => $event->message,
                'breach_started_at' => $event->breach_started_at?->toIso8601String(),
                'fired_at' => $event->fired_at?->toIso8601String(),
                'resolved_at' => $kind === 'alert.resolved' ? ($event->resolved_at ?? now())->toIso8601String() : null,
                'url' => rtrim((string) config('app.url'), '/').'/alerts',
            ],
            'policy' => [
                'id' => $policy->id,
                'name' => $policy->name,
                'condition' => $condition instanceof \BackedEnum ? $condition->value : $condition,
            ],
        ] + $this->subjectContext($event) + [
            'sustained_minutes' => $event->breach_started_at !== null
                ? (int) $event->breach_started_at->diffInMinutes($event->fired_at ?? now())
                : 0,
        ];
    }

    /**
     * The device (and interface) an alert is about, read off its dedupe key the way
     * AlertStateChanged does (`device:12`, `device:12:iface:40`, `device:12:probe:3`). Link,
     * agent and discovery alerts have no single device, so they send neither block.
     *
     * @return array<string, mixed>
     */
    private function subjectContext(AlertEvent $event): array
    {
        if (! preg_match('/^device:(\d+)/', $event->dedupe_key, $m)) {
            return [];
        }
        $device = Device::with('site')->find((int) $m[1]);
        if ($device === null) {
            return [];
        }
        $base = rtrim((string) config('app.url'), '/');
        $out = ['device' => [
            'id' => $device->id,
            'name' => $device->name,
            'mgmt_ip' => $device->mgmt_ip,
            'type' => $device->device_type?->value,
            'vendor' => $device->vendor,
            'model' => $device->model,
            'site' => $device->site?->name,
            'url' => "{$base}/devices/{$device->id}",
        ]];
        if (preg_match('/:iface:(\d+)/', $event->dedupe_key, $i)) {
            $name = $device->interfaces()->whereKey((int) $i[1])->value('name');
            if ($name !== null) {
                $out['interface'] = ['name' => $name];
            }
        }

        return $out;
    }

    /**
     * Send one message through one transport. `config` is the decrypted array. Only the
     * generic Webhook and NOCgenie types carry `$context` (Slack, Teams and Discord reject or ignore
     * unknown fields, and they're for people, not programs).
     *
     * @param  array<string, mixed>|null  $context
     */
    public function deliver(AlertTransport $transport, string $message, ?array $context = null): void
    {
        $config = $transport->config;

        match ($transport->type) {
            // Use the operator's SMTP server when configured; else the
            // default mailer (env). apply() returns the mailer name or null (= default).
            TransportType::Email => Mail::mailer($this->mail->apply())->raw($message, function ($m) use ($config): void {
                $m->to($config['email'])->subject('My Mate alert');
            }),
            // Slack, Teams, Messenger and a generic Webhook all take an incoming webhook that
            // accepts a {"text": ...} POST - one path for every such URL transport (Teams takes a card instead).
            //  SSRF hardening: re-check the target immediately before sending, send to the
            // addresses that were checked (a second lookup could answer differently - DNS
            // rebinding) and never follow a redirect (a validated public URL could otherwise
            // 302 to an internal target).
            TransportType::Slack, TransportType::Messenger => $this->deliverWebhook($config, $message),
            // Teams webhooks are Power Automate Workflows now (the Office 365 connectors are
            // retired), and those only post an Adaptive Card. A bare {"text"} is accepted with a
            // 2xx and then fails inside the flow, so nothing arrives (GitHub #84).
            TransportType::Teams => $this->post($config, TeamsCard::simple($message)),
            // The generic Webhook also gets the structured fields (see webhookContext()).
            TransportType::Webhook => $this->deliverWebhook($config, $message, extra: $context ?? self::testContext()),
            // NOCgenie takes the same body as the generic Webhook, with its token in a header.
            TransportType::Nocgenie => $this->deliverNocgenie($config, $message, $context ?? self::testContext()),
            TransportType::Discord => $this->postDiscord($config, DiscordMessage::simple($message, mention: AlertMessages::mention($transport))),
            TransportType::Telegram => $this->deliverTelegram($config, $message),
            TransportType::Pagerduty => $this->deliverPagerduty($config, $message),
        };
    }

    /**
     * What the Test button sends: the usual one-line test message, or for a transport
     * with a message format, the sample alert written by its template.
     */
    public function sendTest(AlertTransport $transport): void
    {
        if ($transport->isFormatted()) {
            match ($transport->type) {
                TransportType::Teams => $this->post($transport->config, $this->messages->testTeams($transport)),
                TransportType::Discord => $this->discordCard($transport, fn (bool $textLinks) => $this->messages->testDiscord($transport, $textLinks)),
                default => $this->deliverEmail($transport, $this->messages->testEmail($transport)),
            };

            return;
        }
        $this->deliver($transport, 'My Mate test alert - this transport is working.');
    }

    /**
     * Whether its alerts go through {@see DeliverAlertEmailJob}: the ones that take a while to
     * write, and all of Discord's, which limits how fast messages come and says when to try again.
     */
    private function isQueued(AlertTransport $transport): bool
    {
        return $transport->isFormatted() || $transport->type === TransportType::Discord;
    }

    /** Write one alert with the transport's template, and send it ({@see DeliverAlertEmailJob}). */
    public function deliverFormatted(AlertTransport $transport, AlertPolicy $policy, AlertEvent $event, bool $recovery, ?RecoveryProgress $progress = null): void
    {
        if ($transport->type === TransportType::Discord) {
            $this->deliverDiscord($transport, $policy, $event, $recovery, $progress);

            return;
        }
        $context = $this->messages->context($policy, $event, $recovery, $progress, together: $transport->getsRecoveryUpdates());
        if ($transport->type === TransportType::Teams) {
            try {
                $this->post($transport->config, $this->messages->teams($transport, $context, $recovery), timeout: 15);
            } catch (RequestException $e) {
                if (! in_array($e->response->status(), [400, 413], true)) {
                    throw $e;
                }
                // It won't take the card (too big, or something in it): the plain one still says it.
                EngineLog::warning('alert: Teams refused the card, sent the plain message', ['transport_id' => $transport->id, 'error' => OutboundError::reason($e)]);
                $this->post($transport->config, $this->messages->simpleTeams($policy, $event, $recovery, $event->message, $progress), timeout: 15);
            }

            return;
        }
        $this->deliverEmail($transport, $this->messages->email($transport, $context, $recovery));
    }

    private function deliverDiscord(AlertTransport $transport, AlertPolicy $policy, AlertEvent $event, bool $recovery, ?RecoveryProgress $progress): void
    {
        if ($transport->isFormatted()) {
            $context = $this->messages->context($policy, $event, $recovery, $progress, together: $transport->getsRecoveryUpdates());
            try {
                $this->discordCard($transport, fn (bool $textLinks) => $this->messages->discord($transport, $context, $recovery, textLinks: $textLinks));

                return;
            } catch (RequestException $e) {
                if (! in_array($e->response->status(), [400, 413], true)) {
                    throw $e;
                }
                EngineLog::warning('alert: Discord refused the card, sent the plain message', ['transport_id' => $transport->id, 'error' => OutboundError::reason($e)]);
            }
        }
        $text = $recovery ? $event->message : $this->firingText($event);
        $this->postDiscord($transport->config, $this->messages->simpleDiscord($transport, $policy, $event, $recovery, $text, $progress));
    }

    /**
     * Post a card, and once more with its links in the text if Discord refuses it: it turns down the
     * whole message over one address it doesn't take in a button.
     *
     * @param  callable(bool): DiscordPost  $write
     */
    private function discordCard(AlertTransport $transport, callable $write): void
    {
        $post = $write(false);
        try {
            $this->postDiscord($transport->config, $post);
        } catch (RequestException $e) {
            if ($e->response->status() !== 400 || ! isset($post->body['components'])) {
                throw $e;
            }
            $this->postDiscord($transport->config, $write(true));
        }
    }

    /**
     * An email with a message format: its own subject, and an HTML part for the rich format
     * beside the text one. Through the same mailer as the one-line email.
     */
    public function deliverEmail(AlertTransport $transport, EmailContent $content): void
    {
        $to = $transport->config['email'] ?? null;
        $mailer = Mail::mailer($this->mail->apply());
        $address = function ($m) use ($to, $content): void {
            $m->to($to)->subject($content->subject);
            foreach ($content->images as $image) {
                $m->getSymfonyMessage()->addPart(
                    (new DataPart($image['png'], $image['name'], 'image/png'))->asInline()->setContentId($image['cid']),
                );
            }
        };

        if ($content->html !== null) {
            $mailer->send(['html' => new HtmlString($content->html), 'raw' => $content->text], [], $address);
        } else {
            $mailer->raw($content->text, $address);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $extra
     */
    private function deliverWebhook(array $config, string $message, array $extra = []): void
    {
        $this->post($config, ['text' => $message] + $extra);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $body
     */
    private function post(array $config, array $body, int $timeout = 30): void
    {
        $url = (string) ($config['webhook_url'] ?? '');
        $this->guarded($url, $timeout)->asJson()->post($url, $body)->throw();
    }

    /**
     * `wait` makes Discord answer only once the message is saved, and say so if it isn't;
     * `with_components` makes it show the buttons.
     *
     * @param  array<string, mixed>  $config
     */
    private function postDiscord(array $config, DiscordPost $post): void
    {
        $url = (string) ($config['webhook_url'] ?? '');
        $request = $this->guarded($url, 15);
        $url .= (str_contains($url, '?') ? '&' : '?').'wait=true&with_components=true';
        if ($post->files === []) {
            $request->asJson()->post($url, $post->body)->throw();

            return;
        }
        $n = 0;
        foreach ($post->files as $name => $png) {
            $request->attach('files['.$n++.']', $png, $name, ['Content-Type' => 'image/png']);
        }
        $request->post($url, ['payload_json' => json_encode($post->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)])->throw();
    }

    /** A request to an operator's webhook URL, to the addresses that were just checked. */
    private function guarded(string $url, int $timeout): PendingRequest
    {
        $target = OutboundHostGuard::inspectUrl($url);
        if ($target->isUnresolved()) {
            // A lookup that failed just now, not a bad destination: say that, and nothing is
            // written off - the next alert looks the name up again.
            throw new RuntimeException('Webhook host name could not be resolved.');
        }
        if (! $target->isSafe()) {
            throw new RuntimeException('Webhook target is not a safe outbound destination.');
        }

        return Http::timeout($timeout)->withoutRedirecting()->withOptions($target->pinned());
    }

    /** What the Test button sends in place of an alert's structured fields. @return array<string, mixed> */
    private static function testContext(): array
    {
        return ['source' => 'mymate', 'version' => 1, 'event' => 'test', 'instance' => rtrim((string) config('app.url'), '/')];
    }

    /**
     * One attempt at NOCgenie's inbound API: the generic Webhook body POSTed to
     * `<base>/api/v1/inbound` with the integration token in `X-NOCgenie-Token`. The base
     * defaults to the hosted service; a self-hosted one is guarded like any operator-supplied
     * URL. Retrying is the caller's job ({@see DeliverNocgenieAlertJob}; the Test button tries
     * once): a 5xx or 429 - or a host name that doesn't resolve just now - throws
     * {@see NocgenieUnavailable}, a dropped connection throws ConnectionException, and anything
     * that won't fix itself throws {@see TransportRejected}.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $context
     */
    private function deliverNocgenie(array $config, string $message, array $context): void
    {
        $token = (string) ($config['nocgenie_token'] ?? '');
        if ($token === '') {
            throw new TransportRejected('NOCgenie transport is missing its integration token.');
        }
        $base = rtrim((string) (($config['nocgenie_url'] ?? '') ?: self::NOCGENIE_URL), '/');
        $target = OutboundHostGuard::inspectUrl($base);
        if ($target->isUnresolved()) {
            // DNS failing is an outage like any other, not a verdict on the URL: retry it.
            throw new NocgenieUnavailable('NOCgenie host name could not be resolved.');
        }
        if (! $target->isSafe()) {
            throw new TransportRejected('NOCgenie URL is not a safe outbound destination.');
        }

        $res = Http::asJson()->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15)
            ->withOptions($target->pinned()) // connect to the addresses that were just checked
            ->withHeaders(['X-NOCgenie-Token' => $token])
            ->post("{$base}/api/v1/inbound", ['text' => $message] + $context);

        if ($res->successful()) {
            return; // 202, including an unparseable body NOCgenie kept for review
        }
        if ($res->serverError() || $res->status() === 429) {
            $wait = $res->header('Retry-After');
            throw new NocgenieUnavailable("NOCgenie returned HTTP {$res->status()}.", is_numeric($wait) ? (int) $wait : null);
        }

        throw new TransportRejected(match ($res->status()) {
            401, 404 => 'NOCgenie rejected the integration token (missing, unknown or disabled).',
            410 => 'NOCgenie refused the alert: the organisation is closed.',
            default => "NOCgenie refused the alert (HTTP {$res->status()}).",
        });
    }

    /**
     * Telegram Bot API. Host is fixed (api.telegram.org), so it's not routed through
     * OutboundHostGuard (that guards operator-supplied URLs, not a known trusted host).
     *
     * @param  array<string, mixed>  $config
     */
    private function deliverTelegram(array $config, string $message): void
    {
        $token = (string) ($config['telegram_token'] ?? '');
        $chatId = (string) ($config['telegram_chat_id'] ?? '');
        if ($token === '' || $chatId === '') {
            throw new RuntimeException('Telegram transport is missing its bot token or chat id.');
        }

        Http::asJson()->post("https://api.telegram.org/bot{$token}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $message,
        ])->throw();
    }

    /**
     * PagerDuty Events API v2 (fixed host). A trigger event with the message as the summary.
     *
     * @param  array<string, mixed>  $config
     */
    private function deliverPagerduty(array $config, string $message): void
    {
        $routingKey = (string) ($config['pagerduty_key'] ?? '');
        if ($routingKey === '') {
            throw new RuntimeException('PagerDuty transport is missing its routing key.');
        }

        Http::asJson()->post('https://events.pagerduty.com/v2/enqueue', [
            'routing_key' => $routingKey,
            'event_action' => 'trigger',
            'payload' => [
                'summary' => mb_substr($message, 0, 1024),
                'source' => 'My Mate',
                'severity' => 'error',
            ],
        ])->throw();
    }
}

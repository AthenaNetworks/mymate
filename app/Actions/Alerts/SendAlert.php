<?php

namespace App\Actions\Alerts;

use App\Enums\AlertCondition;
use App\Enums\TransportType;
use App\Jobs\DeliverNocgenieAlertJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Support\EngineLog;
use App\Support\MailSettings;
use App\Support\OutboundError;
use App\Support\OutboundHostGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Deliver one alert to every enabled transport on its policy.
 * Per-transport failures are isolated + logged (never the secret). Marks the event
 * delivered if at least one transport accepted it.
 */
class SendAlert
{
    /** The hosted NOCgenie service; a transport can point at a self-hosted one instead. */
    public const NOCGENIE_URL = 'https://app.nocgenie.com';

    /** The most devices or problems a combined message spells out. */
    private const COMBINED_LINES = 20;

    public function __construct(private MailSettings $mail) {}

    public function send(AlertPolicy $policy, AlertEvent $event): void
    {
        if ($event->shadow) {
            return; // a policy on trial: recorded, never delivered
        }
        $delivered = false;
        $queued = false;
        $text = $this->firingText($event);
        $context = $this->webhookContext('alert.firing', $policy, $event);

        foreach ($policy->transports->where('enabled', true) as $transport) {
            try {
                if ($transport->type === TransportType::Nocgenie) {
                    // A pager mustn't lose a page to a short outage, so NOCgenie goes through a
                    // queued job that retries for ~20 min; it marks the event delivered itself.
                    DeliverNocgenieAlertJob::deliverLater($transport, $event, $text, $context);
                    $queued = true;

                    continue;
                }
                $this->deliver($transport, $text, $context);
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

        // A queued NOCgenie job marks the event delivered when it lands; don't undo that here.
        if ($delivered || ! $queued) {
            $event->update(['delivered' => $delivered]);
        }
    }

    /**
     * Notify that a previously-firing condition has cleared (recovery alert). Same
     * transports as the firing alert, prefixed so it reads as a resolution. Best-effort
     * + isolated per transport, like {@see send()}.
     */
    public function sendRecovery(AlertPolicy $policy, AlertEvent $event): void
    {
        if ($event->shadow) {
            return;
        }
        $message = $this->recoveryText($event);
        $context = $this->webhookContext('alert.resolved', $policy, $event);

        foreach ($policy->transports->where('enabled', true) as $transport) {
            try {
                if ($transport->type === TransportType::Nocgenie) {
                    DeliverNocgenieAlertJob::deliverLater($transport, $event, $message, $context);

                    continue;
                }
                $this->deliver($transport, $message, $context);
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
     * One message for alert suppressed devices that have now been down long enough to matter.
     *
     * @param  list<array{0: AlertPolicy, 1: AlertEvent}>  $items
     */
    public function sendSustainedOutages(array $items, int $minutes): void
    {
        $this->sendCombined($items, function (array $events) use ($minutes): array {
            $names = self::deviceNames($events);
            $for = $minutes === 1 ? '1 minute' : "{$minutes} minutes";

            if (count($names) === 1) {
                $head = "🔴 {$names[0]} has been down for {$for}";

                return [$head, "{$head}. Its alerts are suppressed."];
            }
            $head = '🔴 '.count($names)." alert suppressed devices have been down for {$for}";

            return [$head, "{$head}: ".self::shortList($names, ', ').'.'];
        });
    }

    /**
     * One message for what is still wrong on devices whose alert suppression is over.
     *
     * @param  list<array{0: AlertPolicy, 1: AlertEvent}>  $items
     * @param  int  $ended  how many devices' suppression ended, including those that are fine
     */
    public function sendSuppressionEnded(array $items, int $ended): void
    {
        $this->sendCombined($items, function (array $events) use ($ended): array {
            $names = self::deviceNames($events);
            $problems = array_values(array_unique(array_map(fn (AlertEvent $e) => $e->message, $events)));
            $total = max($ended, count($names));
            $head = $total === 1
                ? "Alert suppression ended for {$names[0]}. It still has a problem:"
                : "Alert suppression ended for {$total} devices. ".count($names).(count($names) === 1 ? ' still has a problem:' : ' still have a problem:');

            $subject = $total === 1
                ? "🔔 Alert suppression ended for {$names[0]}, it still has a problem"
                : "🔔 Alert suppression ended for {$total} devices, ".count($names).(count($names) === 1 ? ' still has a problem' : ' still have a problem');

            return [$subject, count($problems) === 1 ? "🔔 {$head} {$problems[0]}" : "🔔 {$head}\n- ".self::shortList($problems, "\n- ")];
        });
    }

    /**
     * Tell people a flapping device's repeat alerts are being suppressed, or still are after a day.
     * The generic Webhook, NOCgenie and PagerDuty are skipped: they expect alerts and their
     * recoveries, and this is neither (it would open an incident that nothing closes).
     *
     * @param  array<int, array{0: AlertTransport, 1: list<Device>}>  $byTransport
     * @param  array{conditions: list<string>, outage_minutes: int, flapping_quiet_minutes: int, flapping_max_hours: int}  $settings
     */
    public function sendFlapping(array $byTransport, array $settings, bool $still): void
    {
        $quiet = self::duration($settings['flapping_quiet_minutes']);
        $for = self::duration($settings['flapping_max_hours'] * 60);
        foreach ($byTransport as [$transport, $devices]) {
            if (in_array($transport->type, [TransportType::Webhook, TransportType::Nocgenie, TransportType::Pagerduty], true)) {
                continue;
            }
            $names = array_map(fn (Device $d) => $d->mgmt_ip ? "{$d->name} ({$d->mgmt_ip})" : (string) $d->name, $devices);
            $one = count($names) === 1;
            $who = $one ? $names[0] : count($names).' devices';
            $head = $still
                ? "🔕 {$who} ".($one ? 'has' : 'have')." kept dropping for {$for}. Alerts stay suppressed until there are no drops for {$quiet}"
                : "🔕 {$who} ".($one ? 'keeps' : 'keep')." dropping, so repeat alerts are suppressed until there are no drops for {$quiet}";
            $subject = $still
                ? "🔕 {$who} ".($one ? 'has' : 'have')." kept dropping for {$for}, alerts still suppressed"
                : "🔕 {$who} ".($one ? 'keeps' : 'keep').' dropping, repeat alerts suppressed';
            $list = $one ? '' : self::shortList($names, ', ').'. ';
            $more = in_array(AlertCondition::DeviceDown->value, $settings['conditions'], true)
                ? 'An outage of '.self::duration($settings['outage_minutes']).' or more is still reported.' : '';
            $head .= $one ? '.' : ':';
            try {
                $this->deliver($transport, trim("{$head} {$list}{$more}"), subject: $subject);
            } catch (\Throwable $e) {
                EngineLog::error('alert: flapping notice failed', [
                    'transport_id' => $transport->id,
                    'type' => $transport->type->value,
                    'error' => OutboundError::reason($e), // as in send(): never the raw message
                ]);
            }
        }
    }

    /** "15 minutes", "2 hours", "90 minutes". */
    private static function duration(int $minutes): string
    {
        [$n, $unit] = $minutes % 60 === 0 ? [intdiv($minutes, 60), 'hour'] : [$minutes, 'minute'];

        return "{$n} {$unit}".($n === 1 ? '' : 's');
    }

    /**
     * Send several alerts as one message per transport, whichever policies they came from. The
     * generic Webhook and NOCgenie are read by programs that pair each alert with its recovery, so
     * those still get one per alert.
     *
     * @param  list<array{0: AlertPolicy, 1: AlertEvent}>  $items
     * @param  \Closure(list<AlertEvent>): array{0: string, 1: string}  $text  the subject of an email, and the message
     */
    private function sendCombined(array $items, \Closure $text): void
    {
        /** @var array<int, array{0: AlertTransport, 1: list<array{0: AlertPolicy, 1: AlertEvent}>}> $byTransport */
        $byTransport = [];
        foreach ($items as $item) {
            foreach ($item[0]->transports->where('enabled', true) as $transport) {
                $byTransport[$transport->id] ??= [$transport, []];
                $byTransport[$transport->id][1][] = $item;
            }
        }

        foreach ($byTransport as [$transport, $own]) {
            $perAlert = in_array($transport->type, [TransportType::Webhook, TransportType::Nocgenie], true);
            foreach ($perAlert ? array_map(fn (array $i) => [$i], $own) : [$own] as $batch) {
                $events = array_column($batch, 1);
                try {
                    if ($perAlert) {
                        $context = $this->webhookContext('alert.firing', ...$batch[0]);
                        if ($transport->type === TransportType::Nocgenie) {
                            DeliverNocgenieAlertJob::deliverLater($transport, $events[0], $this->firingText($events[0]), $context);

                            continue; // the job marks it delivered when it lands
                        }
                        $this->deliver($transport, $this->firingText($events[0]), $context);
                    } else {
                        [$subject, $message] = $text($events);
                        $this->deliver($transport, $message, subject: $subject);
                    }
                    AlertEvent::whereKey(array_map(fn (AlertEvent $e) => $e->id, $events))->update(['delivered' => true]);
                } catch (\Throwable $e) {
                    EngineLog::error('alert: combined transport failed', [
                        'transport_id' => $transport->id,
                        'type' => $transport->type->value,
                        'error' => OutboundError::reason($e), // as in send(): never the raw message
                    ]);
                }
            }
        }
    }

    /**
     * The devices these alerts are about, by name and address, each once.
     *
     * @param  list<AlertEvent>  $events
     * @return list<string>
     */
    private static function deviceNames(array $events): array
    {
        $ids = array_map(fn (AlertEvent $e) => preg_match('/^device:(\d+)/', $e->dedupe_key, $m) === 1 ? (int) $m[1] : 0, $events);

        return Device::whereKey(array_unique($ids))->orderBy('name')->get(['id', 'name', 'mgmt_ip'])
            ->map(fn (Device $d) => $d->mgmt_ip ? "{$d->name} ({$d->mgmt_ip})" : $d->name)->all();
    }

    /** @param  list<string>  $lines */
    private static function shortList(array $lines, string $glue): string
    {
        $more = count($lines) - self::COMBINED_LINES;

        return implode($glue, array_slice($lines, 0, self::COMBINED_LINES)).($more > 0 ? $glue."and {$more} more" : '');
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
     * unprefixed "Resolved: ..." (unchanged behaviour).
     */
    private function recoveryText(AlertEvent $event): string
    {
        if ($event->breach_started_at !== null && $event->recovery_started_at !== null) {
            $minutes = (int) $event->breach_started_at->diffInMinutes($event->recovery_started_at);
            if ($minutes > 0) {
                return "✅ Resolved after {$minutes} min: {$event->message}";
            }
        }

        return '✅ Resolved: '.$event->message;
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
     * unknown fields, and they're for people, not programs). Only an email uses `$subject`.
     *
     * @param  array<string, mixed>|null  $context
     */
    public function deliver(AlertTransport $transport, string $message, ?array $context = null, string $subject = 'My Mate alert'): void
    {
        $config = $transport->config;

        match ($transport->type) {
            // Use the operator's SMTP server when configured; else the
            // default mailer (env). apply() returns the mailer name or null (= default).
            TransportType::Email => Mail::mailer($this->mail->apply())->raw($message, function ($m) use ($config, $subject): void {
                $m->to($config['email'])->subject(Str::squish($subject));
            }),
            // Slack, Teams, Messenger and a generic Webhook all take an incoming webhook that
            // accepts a {"text": ...} POST - one path for every such URL transport (Teams adds a card).
            //  SSRF hardening: re-check the target immediately before sending, send to the
            // addresses that were checked (a second lookup could answer differently - DNS
            // rebinding) and never follow a redirect (a validated public URL could otherwise
            // 302 to an internal target).
            TransportType::Slack, TransportType::Messenger => $this->deliverWebhook($config, $message),
            // Teams webhooks are Power Automate Workflows now (the Office 365 connectors are
            // retired), and those only post an Adaptive Card. A bare {"text"} is accepted with a
            // 2xx and then fails inside the flow, so nothing arrives (GitHub #84).
            TransportType::Teams => $this->deliverWebhook($config, $message, extra: self::teamsCard($message)),
            // The generic Webhook also gets the structured fields (see webhookContext()).
            TransportType::Webhook => $this->deliverWebhook($config, $message, extra: $context ?? self::testContext()),
            // NOCgenie takes the same body as the generic Webhook, with its token in a header.
            TransportType::Nocgenie => $this->deliverNocgenie($config, $message, $context ?? self::testContext()),
            // Discord incoming webhooks want the message under "content", not "text".
            TransportType::Discord => $this->deliverWebhook($config, $message, key: 'content'),
            TransportType::Telegram => $this->deliverTelegram($config, $message),
            TransportType::Pagerduty => $this->deliverPagerduty($config, $message),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $extra
     */
    private function deliverWebhook(array $config, string $message, string $key = 'text', array $extra = []): void
    {
        $url = (string) ($config['webhook_url'] ?? '');

        $target = OutboundHostGuard::inspectUrl($url);
        if ($target->isUnresolved()) {
            // A lookup that failed just now, not a bad destination: say that, and nothing is
            // written off - the next alert looks the name up again.
            throw new RuntimeException('Webhook host name could not be resolved.');
        }
        if (! $target->isSafe()) {
            throw new RuntimeException('Webhook target is not a safe outbound destination.');
        }

        Http::asJson()->withoutRedirecting()->withOptions($target->pinned())->post($url, [$key => $message] + $extra)->throw();
    }

    /**
     * The Workflows "post to a channel when a webhook request is received" envelope: a message
     * with one Adaptive Card attachment holding the alert text.
     *
     * @return array<string, mixed>
     */
    private static function teamsCard(string $message): array
    {
        return [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.2',
                    'body' => [['type' => 'TextBlock', 'text' => $message, 'wrap' => true]],
                ],
            ]],
        ];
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

<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\AlertCondition;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Support\EngineLog;

/**
 * Formatted alert messages for transports that have a message format: builds the alert's
 * context, renders the transport's template (or the built-in one) and shapes the result for the
 * transport: {@see EmailMessage} for email, {@see TeamsCard} for Teams, {@see DiscordMessage} for
 * Discord. Another chat transport's adapter would sit beside them.
 */
class AlertMessages
{
    public function __construct(
        private AlertContext $contexts,
        private TemplateRenderer $renderer,
        private EmailMessage $email,
        private TeamsCard $teams,
        private DiscordMessage $discord,
    ) {}

    /** @return array<string, mixed> */
    public function context(AlertPolicy $policy, AlertEvent $event, bool $recovery, ?RecoveryProgress $progress = null, bool $together = false): array
    {
        return $this->contexts->forEvent($policy, $event, $recovery, $progress, $together);
    }

    /** @param array<string, mixed> $context */
    public function email(AlertTransport $transport, array $context, bool $recovery): EmailContent
    {
        $rendered = $this->renderer->render(
            $transport->template?->content,
            $context['alert']['kind'] ?? null,
            $recovery,
            $context,
        );

        return $this->email->build($transport->format, $rendered, $transport->message_options ?? [], $recovery, $context);
    }

    /**
     * A Teams message in the transport's format.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function teams(AlertTransport $transport, array $context, bool $recovery, string $prefix = ''): array
    {
        $rendered = $this->renderer->render($transport->template?->content, $context['alert']['kind'] ?? null, $recovery, $context);

        return $this->teams->build(
            $transport->format,
            new RenderedMessage($prefix.$rendered->subject, $rendered->markdown, $rendered->short, $rendered->fallback),
            $context, $recovery,
        );
    }

    /**
     * A Discord message in the transport's format. Only a new alert pings its mention.
     *
     * @param  array<string, mixed>  $context
     */
    public function discord(AlertTransport $transport, array $context, bool $recovery, string $prefix = '', bool $textLinks = false): DiscordPost
    {
        $rendered = $this->renderer->render($transport->template?->content, $context['alert']['kind'] ?? null, $recovery, $context);

        return $this->discord->build(
            $transport->format,
            new RenderedMessage($prefix.$rendered->subject, $rendered->markdown, $rendered->short, $rendered->fallback),
            $context, $recovery, $recovery ? null : self::mention($transport), $textLinks,
        );
    }

    /**
     * What a Teams transport without a format sends ({@see simple()}).
     *
     * @return array<string, mixed>
     */
    public function simpleTeams(AlertPolicy $policy, AlertEvent $event, bool $recovery, string $text, ?RecoveryProgress $progress = null): array
    {
        return TeamsCard::simple(...$this->simple($policy, $event, $recovery, $text, $progress));
    }

    /** What a Discord transport without a format sends ({@see simple()}). */
    public function simpleDiscord(AlertTransport $transport, AlertPolicy $policy, AlertEvent $event, bool $recovery, string $text, ?RecoveryProgress $progress = null): DiscordPost
    {
        [$title, $message] = $this->simple($policy, $event, $recovery, $text, $progress);

        return DiscordMessage::simple($title, $message, $recovery ? null : self::mention($transport));
    }

    /** `here`, a role id, or null for nobody. */
    public static function mention(AlertTransport $transport): ?string
    {
        return $transport->message_options['mention'] ?? null;
    }

    /**
     * A chat message without a template: the subject a formatted email would have, and the alert's
     * message under it unless that only says the same.
     *
     * @return array{0: string, 1: string}
     */
    private function simple(AlertPolicy $policy, AlertEvent $event, bool $recovery, string $text, ?RecoveryProgress $progress): array
    {
        try {
            $context = $this->contexts->forEvent($policy, $event, $recovery, $progress, together: true); // both chats get updates
            $title = $this->renderer->render(null, $context['alert']['kind'] ?? null, $recovery, $context)->subject;
        } catch (\Throwable $e) {
            EngineLog::warning('alert: chat title failed, sent the message alone', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return [$recovery ? "✅ Resolved: {$text}" : $text, '']; // never lose the alert to its wording
        }

        if ($context['group'] !== null) {
            return [$title, self::names($context)];
        }
        if ($recovery && $policy->condition !== AlertCondition::DeviceDown) {
            return [$title, $context['alert']['resolved_message'].' '.AlertSummary::ORIGINAL.$event->message];
        }

        return [$title, str_contains($title, $event->message) || $policy->condition === AlertCondition::DeviceDown ? '' : $text];
    }

    /** The devices of a shared STILL DOWN or its recovery, for a message without a template. @param array<string, mixed> $context */
    public static function names(array $context): string
    {
        $back = $context['alert']['resolved'];
        $list = array_filter($back ? $context['dependents'] : $context['group']['list'], fn (array $d) => $d['down'] !== $back);
        $names = array_map(fn (array $d) => $d['name'].($d['ip'] !== null ? " ({$d['ip']})" : ''), array_slice($list, 0, 20));
        $more = count($list) - count($names);

        return ($back ? 'Back: ' : 'Still down: ').implode(', ', $names).($more > 0 ? " and {$more} more" : '').'.';
    }

    public function testDiscord(AlertTransport $transport, bool $textLinks = false): DiscordPost
    {
        return $this->discord($transport, $this->contexts->sample(AlertCondition::DeviceDown, false), false, '[TEST] ', $textLinks);
    }

    /** @return array<string, mixed> */
    public function testTeams(AlertTransport $transport): array
    {
        return $this->teams($transport, $this->contexts->sample(AlertCondition::DeviceDown, false), false, '[TEST] ');
    }

    /** What a formatted transport's Test button sends: the sample device-down alert. */
    public function testEmail(AlertTransport $transport): EmailContent
    {
        $content = $this->email($transport, $this->contexts->sample(AlertCondition::DeviceDown, false), false);

        // An SMS gateway mail may have no subject; mark the text instead then.
        return $content->subject !== ''
            ? new EmailContent('[TEST] '.$content->subject, $content->text, $content->html, $content->images)
            : new EmailContent('', EmailMessage::cut('[TEST] '.$content->text, EmailMessage::shortMax($transport->message_options ?? [])));
    }
}

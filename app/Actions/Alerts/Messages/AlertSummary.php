<?php

namespace App\Actions\Alerts\Messages;

/** What a chat transport's summary card says under its title: a line or two, and two buttons. */
final class AlertSummary
{
    /** Put before an alert's own message once it's over, so it can't be read as how things are now. */
    public const ORIGINAL = 'The original alert was: ';

    /**
     * @param  array<string, mixed>  $context  the alert's template context
     * @return array{0: list<string>, 1: list<array{title: string, url: string}>} plain text lines, and buttons
     */
    public static function of(array $context, bool $recovery): array
    {
        $alert = $context['alert'];
        $down = ($alert['kind'] ?? null) === 'device_down';
        $start = $alert['started_at'] ?? null;
        $end = $alert['resolved_at'] ?? null;
        $count = (int) ($context['dependents_count'] ?? 0);
        $facts = array_filter([
            match (true) {
                $recovery && $start !== null && $end !== null => ($down ? 'Down ' : '').$start->format('H:i').' to '.$end->format('H:i T'),
                ! $recovery && $start !== null => ($down ? 'Down since ' : 'Since ').$start->format('H:i T'),
                default => null,
            },
            $context['device']['site'] ?? null,
            match (true) {
                $count === 0 => null,
                $recovery => ($context['dependents_up'] ?? 0)." of {$count} dependents back up",
                default => "{$count} dependent ".($count === 1 ? 'device' : 'devices').' suppressed',
            },
        ]);

        $lines = match (true) {
            $down => [],
            $recovery => [(string) $alert['resolved_message'], self::ORIGINAL.$alert['message']],
            default => [(string) $alert['message']], // it has the figures
        };
        if ($facts !== []) {
            $lines[] = implode(' · ', $facts);
        }
        $restart = collect($context['known'] ?? [])->firstWhere('key', 'restart');
        if ($restart !== null) {
            $lines[] = trim("{$restart['strong']} {$restart['text']}");
        }
        $buttons = array_filter([
            isset($context['device']['url']) ? ['title' => 'Open device', 'url' => $context['device']['url']] : null,
            ['title' => 'Alerts', 'url' => $context['links']['alerts']],
        ]);

        return [$lines, array_values($buttons)];
    }
}

<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\Graphs\AlertGraphs;
use App\Actions\Alerts\Graphs\Graph;
use App\Enums\MessageFormat;

/**
 * Shapes a rendered alert for Microsoft Teams: the message a Workflows webhook posts, with one
 * Adaptive Card in it.
 *
 *  - card: the template's subject as a coloured title, its body as text, facts and graphs, and its
 *    line of links as buttons;
 *  - summary: the title, one line saying when, where and how many dependents, and two buttons.
 *
 * Teams refuses a message over 28 KB, pictures included, and can't fetch one from a server it
 * can't reach. So graphs go in the card as small pictures ({@see SvgToPng::small()}), and one that
 * doesn't fit becomes a button that opens it in My Mate.
 */
class TeamsCard
{
    /** Bytes of JSON; Teams' limit is "approximately 28 KB". */
    public const LIMIT = 27_000;

    /** Teams shows at most six buttons on a card. */
    private const MAX_BUTTONS = 6;

    public function __construct(private AlertGraphs $graphs) {}

    /**
     * @param  array<string, mixed>  $context  the alert's template context
     * @return array<string, mixed> the webhook's JSON body
     */
    public function build(MessageFormat $format, RenderedMessage $message, array $context, bool $recovery): array
    {
        [$body, $buttons] = $format === MessageFormat::Summary
            ? $this->summary($context, $recovery)
            : $this->detail($message->markdown, $context);

        return self::fit($message->subject, $body, $buttons, $recovery);
    }

    /**
     * What a Teams transport without a format sends: the title and, for anything but a device
     * going down (which the title already says), the alert's own message.
     *
     * @return array<string, mixed>
     */
    public static function simple(string $title, string $message = ''): array
    {
        $body = [CardMarkdown::text(CardMarkdown::escape($title), ['weight' => 'Bolder'])];
        if ($message !== '') {
            $body[] = CardMarkdown::text(CardMarkdown::escape($message));
        }

        return self::envelope($message === '' ? $title : "{$title}\n{$message}", $body);
    }

    /**
     * @param  list<array<string, mixed>>  $body
     * @param  list<array<string, mixed>>  $actions
     * @return array<string, mixed>
     */
    public static function envelope(string $text, array $body, array $actions = []): array
    {
        return [
            'text' => $text,
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.2',
                    'body' => $body,
                ] + ($actions !== [] ? ['actions' => $actions] : []),
            ]],
        ];
    }

    /** The size Teams counts: the JSON as it is sent. @param array<string, mixed> $payload */
    public static function bytes(array $payload): int
    {
        return strlen((string) json_encode($payload));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: list<array<string, mixed>>, 1: list<array{title: string, url: string}>}
     */
    private function detail(string $markdown, array $context): array
    {
        $images = [];
        $markdown = AlertGraphs::place($markdown, $this->graphs->in($markdown, $context, true, small: true), function (Graph $g) use (&$images): string {
            if ($g->png === null) {
                return AlertGraphs::link($g); // alone in its paragraph, so it becomes a button
            }
            $id = 'graph-'.(count($images) + 1);
            $images[$id] = $g->png;

            return AlertGraphs::picture($g, "cid:{$id}");
        });

        return CardMarkdown::convert($markdown, $images);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: list<array<string, mixed>>, 1: list<array{title: string, url: string}>}
     */
    private function summary(array $context, bool $recovery): array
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

        $body = [];
        if (! $down) {
            $body[] = CardMarkdown::text(CardMarkdown::escape((string) $alert['message'])); // it has the figures
        }
        if ($facts !== []) {
            $body[] = CardMarkdown::text(CardMarkdown::escape(implode(' · ', $facts)));
        }
        $buttons = array_filter([
            isset($context['device']['url']) ? ['title' => 'Open device', 'url' => $context['device']['url']] : null,
            ['title' => 'Alerts', 'url' => $context['links']['alerts']],
        ]);

        return [$body, array_values($buttons)];
    }

    /**
     * Put the card together within the limit: graphs turn into buttons first, last one first, then
     * the end of the text goes.
     *
     * @param  list<array<string, mixed>>  $body
     * @param  list<array{title: string, url: string}>  $buttons
     * @return array<string, mixed>
     */
    private static function fit(string $title, array $body, array $buttons, bool $recovery): array
    {
        $header = [
            'type' => 'Container',
            'style' => $recovery ? 'good' : 'attention',
            'bleed' => true,
            'items' => [CardMarkdown::text(CardMarkdown::escape($title), ['weight' => 'Bolder', 'size' => 'Medium'])],
        ];
        $cut = false;
        while (true) {
            $actions = array_map(
                fn ($b) => ['type' => 'Action.OpenUrl', 'title' => $b['title'], 'url' => $b['url']],
                array_slice($buttons, 0, self::MAX_BUTTONS),
            );
            $payload = self::envelope($title, [$header, ...$body, ...($cut ? [CardMarkdown::text('Shortened to fit in Teams.', ['isSubtle' => true])] : [])], $actions);
            if ($body === [] || self::bytes($payload) <= self::LIMIT) {
                return $payload;
            }
            $pictures = array_keys(array_filter($body, fn ($e) => $e['type'] === 'Image' && str_starts_with($e['url'], 'data:')));
            if ($pictures !== []) {
                [$graph] = array_splice($body, end($pictures), 1);
                if (isset($graph['selectAction'])) {
                    $traffic = str_contains($graph['selectAction']['url'], '/ports/');
                    $buttons[] = ['title' => $traffic ? 'Traffic graph' : 'Latency graph', 'url' => $graph['selectAction']['url']];
                }

                continue;
            }
            array_pop($body);
            $cut = true;
        }
    }
}

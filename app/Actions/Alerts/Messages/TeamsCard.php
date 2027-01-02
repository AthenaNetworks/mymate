<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\Graphs\AlertGraphs;
use App\Actions\Alerts\Graphs\Graph;
use App\Enums\MessageFormat;

/**
 * Shapes a rendered alert for Microsoft Teams: the message a Workflows webhook posts, with one
 * Adaptive Card in it.
 *
 *  - card: the template's subject as a coloured title, and its body as text, facts and graphs;
 *  - summary: the title, and one line saying when, where and how many dependents.
 *
 * Both have one button, to the device's page. The other links are in the text.
 *
 * Teams refuses a message over 28 KB, pictures included, and can't fetch one from a server it
 * can't reach. So graphs go in the card as small pictures ({@see SvgToPng::small()}), and one that
 * doesn't fit becomes a link that opens it in My Mate.
 */
class TeamsCard
{
    /** Bytes of JSON; Teams' limit is "approximately 28 KB". */
    public const LIMIT = 27_000;

    /** The card's one button, here and in Discord. */
    public const BUTTON = 'Device Overview';

    public function __construct(private AlertGraphs $graphs) {}

    /**
     * @param  array<string, mixed>  $context  the alert's template context
     * @return array<string, mixed> the webhook's JSON body
     */
    public function build(MessageFormat $format, RenderedMessage $message, array $context, bool $recovery): array
    {
        $body = $format === MessageFormat::Summary
            ? $this->summary($context, $recovery)
            : $this->detail($message->markdown, $context);

        return self::fit($message->subject, $body, AlertContext::overviewUrl($context), ($context['alert']['update'] ?? false) ? 'warning' : ($recovery ? 'good' : 'attention'));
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
     * @return list<array<string, mixed>>
     */
    private function detail(string $markdown, array $context): array
    {
        $images = [];
        $markdown = AlertGraphs::place($markdown, $this->graphs->in($markdown, $context, true, small: true), function (Graph $g) use (&$images): string {
            if ($g->png === null) {
                return AlertGraphs::link($g);
            }
            $id = 'graph-'.(count($images) + 1);
            $images[$id] = $g->png;

            return AlertGraphs::picture($g, "cid:{$id}");
        });

        return CardMarkdown::convert($markdown, $images);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function summary(array $context, bool $recovery): array
    {
        $lines = array_map(fn ($l) => CardMarkdown::text(CardMarkdown::escape($l)), AlertSummary::of($context, $recovery));

        return AlertContext::overviewUrl($context) !== null ? $lines : [...$lines, CardMarkdown::text("[Alerts]({$context['links']['alerts']})")];
    }

    /**
     * Put the card together within the limit: graphs turn into links first, last one first, then
     * the end of the text goes.
     *
     * @param  list<array<string, mixed>>  $body
     * @return array<string, mixed>
     */
    private static function fit(string $title, array $body, ?string $overview, string $style): array
    {
        $header = [
            'type' => 'Container',
            'style' => $style,
            'bleed' => true,
            'items' => [CardMarkdown::text(CardMarkdown::escape($title), ['weight' => 'Bolder', 'size' => 'Medium'])],
        ];
        $actions = $overview !== null ? [['type' => 'Action.OpenUrl', 'title' => self::BUTTON, 'url' => $overview]] : [];
        $cut = false;
        while (true) {
            $payload = self::envelope($title, [$header, ...$body, ...($cut ? [CardMarkdown::text('Shortened to fit in Teams.', ['isSubtle' => true])] : [])], $actions);
            if ($body === [] || self::bytes($payload) <= self::LIMIT) {
                return $payload;
            }
            $pictures = array_keys(array_filter($body, fn ($e) => $e['type'] === 'Image' && str_starts_with($e['url'], 'data:')));
            if ($pictures !== []) {
                $at = end($pictures);
                $url = $body[$at]['selectAction']['url'] ?? null;
                $name = str_contains((string) $url, '/ports/') ? 'Traffic graph' : 'Latency graph';
                array_splice($body, $at, 1, $url === null ? [] : [CardMarkdown::text("[{$name}](".str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $url).') (too large to show in Teams)')]);

                continue;
            }
            array_pop($body);
            $cut = true;
        }
    }
}

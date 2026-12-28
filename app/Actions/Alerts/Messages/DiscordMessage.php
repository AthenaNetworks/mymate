<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\Graphs\AlertGraphs;
use App\Actions\Alerts\Graphs\Graph;
use App\Enums\MessageFormat;

/**
 * Shapes a rendered alert for a Discord webhook, as embeds with a red or green bar.
 *
 *  - card: the template's subject as the title, its body as text, fields and full-size graphs, and
 *    its line of links as buttons;
 *  - summary: the title, one line saying when, where and how many dependents, and two buttons.
 *
 * An embed always shows its text, then its fields, then one picture, so a body in another order
 * carries on in the next embed. Text over Discord's limit is cut from the end; graphs are kept.
 *
 * Only the transport's own mention can ping anyone: `allowed_mentions` turns off all others.
 */
class DiscordMessage
{
    /** Characters in all embeds together. Discord takes 6000; the rest is for the "shortened" note. */
    public const LIMIT = 5_900;

    private const MAX_EMBEDS = 10;

    private const MAX_FIELDS = 25;

    private const MAX_DESCRIPTION = 4_096;

    /** Five rows of five. */
    private const MAX_BUTTONS = 25;

    private const RED = 0xDC2626;

    private const GREEN = 0x16A34A;

    private const AMBER = 0xD97706;

    public function __construct(private AlertGraphs $graphs) {}

    /**
     * @param  array<string, mixed>  $context  the alert's template context
     * @param  string|null  $mention  `here` or a role id, to ping with it
     * @param  bool  $textLinks  write links in the text: Discord refuses a whole message over a button address it doesn't like
     */
    public function build(MessageFormat $format, RenderedMessage $message, array $context, bool $recovery, ?string $mention = null, bool $textLinks = false): DiscordPost
    {
        [$elements, $buttons, $files] = $format === MessageFormat::Summary
            ? $this->summary($context, $recovery)
            : $this->detail($message->markdown, $context);

        $buttons = array_slice($buttons, 0, self::MAX_BUTTONS);
        $textLinks = $textLinks || array_filter($buttons, fn ($b) => ! self::linkable($b['url'])) !== [];
        $links = $textLinks ? implode(' · ', array_map(
            fn ($b) => '['.DiscordMarkdown::escape($b['title']).']('.str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $b['url']).')', $buttons,
        )) : '';

        $url = $context['device']['url'] ?? $context['links']['alerts'] ?? '';
        $title = self::cut(DiscordMarkdown::escape($message->subject !== '' ? $message->subject : 'My Mate alert'), 256);
        $body = self::mention($mention) + [
            'embeds' => self::embeds($title, ! $textLinks && self::linkable($url) ? $url : null, $elements, $links, ($context['alert']['update'] ?? false) ? self::AMBER : ($recovery ? self::GREEN : self::RED)),
        ];
        if (! $textLinks && $buttons !== []) {
            $body['components'] = array_map(fn (array $row) => ['type' => 1, 'components' => array_map(
                fn ($b) => ['type' => 2, 'style' => 5, 'label' => self::cut($b['title'] !== '' ? $b['title'] : 'Open', 80), 'url' => $b['url']], $row,
            )], array_chunk($buttons, 5));
        }

        return new DiscordPost($body, $files);
    }

    /** What a Discord transport without a format sends: the title, and the alert's message where that says more. */
    public static function simple(string $title, string $message = '', ?string $mention = null): DiscordPost
    {
        $body = self::mention($mention);
        // Even with @here allowed, a name that contains one must not ping.
        $safe = fn (string $s, int $max) => (string) preg_replace('/@(?=everyone|here)/i', "@\u{200b}", DiscordMarkdown::escape(self::cut($s, $max)));
        $text = $safe($title, 300).($message !== '' ? "\n".$safe($message, 600) : '');
        $body['content'] = isset($body['content']) ? "{$body['content']} {$text}" : $text;

        return new DiscordPost($body);
    }

    /** The characters Discord counts towards its limit. @param array<string, mixed> $body */
    public static function characters(array $body): int
    {
        $n = 0;
        foreach ($body['embeds'] ?? [] as $e) {
            $n += self::len($e['title'] ?? '') + self::len($e['description'] ?? '') + self::len($e['footer']['text'] ?? '');
            foreach ($e['fields'] ?? [] as $f) {
                $n += self::len($f['name']) + self::len($f['value']);
            }
        }

        return $n;
    }

    /** @return array<string, mixed> */
    private static function mention(?string $mention): array
    {
        return match (true) {
            $mention === 'here' => ['content' => '@here', 'allowed_mentions' => ['parse' => ['everyone']]],
            $mention !== null && ctype_digit($mention) => ['content' => "<@&{$mention}>", 'allowed_mentions' => ['parse' => [], 'roles' => [$mention]]],
            default => ['allowed_mentions' => ['parse' => []]],
        };
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: list<array<string, mixed>>, 1: list<array{title: string, url: string}>, 2: array<string, string>}
     */
    private function detail(string $markdown, array $context): array
    {
        $images = $files = $opens = [];
        $markdown = AlertGraphs::place($markdown, $this->graphs->in($markdown, $context, true), function (Graph $g) use (&$images, &$files, &$opens): string {
            if ($g->png === null) {
                return AlertGraphs::link($g); // alone in its paragraph, so it becomes a button
            }
            $id = 'graph-'.(count($images) + 1);
            $images[$id] = $files["{$id}.png"] = $g->png;
            $opens[] = ['title' => $g->label, 'url' => $g->url]; // a picture in an embed can't be a link

            return AlertGraphs::picture($g, "cid:{$id}");
        });
        [$elements, $buttons] = DiscordMarkdown::convert($markdown, $images);

        return [$elements, [...$buttons, ...$opens], $files];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: list<array<string, mixed>>, 1: list<array{title: string, url: string}>, 2: array<string, string>}
     */
    private function summary(array $context, bool $recovery): array
    {
        [$lines, $buttons] = AlertSummary::of($context, $recovery);

        return [array_map(fn ($l) => DiscordMarkdown::text(DiscordMarkdown::escape($l)), $lines), $buttons, []];
    }

    /**
     * @param  list<array<string, mixed>>  $elements
     * @return list<array<string, mixed>>
     */
    private static function embeds(string $title, ?string $url, array $elements, string $links, int $color): array
    {
        $embeds = [['title' => $title, 'color' => $color] + ($url !== null ? ['url' => $url] : [])];
        $at = 0;
        $left = self::LIMIT - self::len($title) - ($links !== '' ? self::len($links) + 2 : 0);
        $cut = false;
        $next = function () use (&$embeds, &$at, $color): bool {
            if (count($embeds) >= self::MAX_EMBEDS) {
                return false;
            }
            $embeds[++$at] = ['color' => $color];

            return true;
        };
        /** Add one piece of text to the description; false when there's no embed left for it. */
        $write = function (string $text, string $gap) use (&$embeds, &$at, $next): bool {
            $now = $embeds[$at]['description'] ?? '';
            if (isset($embeds[$at]['fields']) || isset($embeds[$at]['image']) || self::len($now.$gap.$text) > self::MAX_DESCRIPTION) {
                if (! $next()) {
                    return false;
                }
                $now = '';
            }
            $embeds[$at]['description'] = $now === '' ? $text : $now.$gap.$text;

            return true;
        };

        $gap = "\n\n";
        foreach ($elements as $e) {
            if ($e['type'] === 'Image') {
                if (! isset($embeds[$at]['image']) || $next()) {
                    $embeds[$at]['image'] = ['url' => $e['url']];
                }

                continue;
            }
            if ($cut) {
                continue; // no more text, but the graphs still go
            }
            if ($e['type'] === 'FactSet') {
                foreach ($e['facts'] as $fact) {
                    $field = ['name' => $fact['title'], 'value' => self::cut($fact['value'], 1024)];
                    $size = self::len($field['name']) + self::len($field['value']);
                    if ($size > $left || ((isset($embeds[$at]['image']) || count($embeds[$at]['fields'] ?? []) >= self::MAX_FIELDS) && ! $next())) {
                        $cut = true;
                        break;
                    }
                    $embeds[$at]['fields'][] = $field + ['inline' => self::len($field['value']) <= 60];
                    $left -= $size;
                }

                continue;
            }

            $heading = ($e['size'] ?? null) === 'Medium';
            $code = ($e['fontType'] ?? null) === 'Monospace';
            foreach ($code ? [$e['text']] : explode("\n", $e['text']) as $i => $line) {
                $line = match (true) {
                    $code || trim($line) === '' => $line,
                    $heading => "### {$line}",
                    ($e['weight'] ?? null) === 'Bolder' => "**{$line}**",
                    $e['isSubtle'] ?? false => "> {$line}",
                    default => $line,
                };
                $before = $i > 0 ? "\n" : $gap;
                $room = min(self::MAX_DESCRIPTION, $left - self::len($before));
                if (self::len($line) > $room) {
                    $cut = true;
                    if ($code || $room < 100) {
                        break;
                    }
                    $line = self::cut($line, $room);
                }
                if (! $write($line, $before)) {
                    $cut = true;
                    break;
                }
                $left -= self::len($before.$line);
                if ($cut) {
                    break;
                }
            }
            $gap = $heading || ($e['spacing'] ?? null) === 'Small' ? "\n" : "\n\n";
        }

        if ($links !== '') {
            $write($links, "\n\n");
        }
        if ($cut) {
            $embeds[$at]['footer'] = ['text' => 'Shortened to fit in Discord.'];
        }

        return $embeds;
    }

    /** Whether Discord takes it as an address: a web one, and not a bare name like "localhost". */
    private static function linkable(string $url): bool
    {
        return strlen($url) <= 512 && preg_match('#^https?://#i', $url) === 1
            && str_contains(rtrim((string) parse_url($url, PHP_URL_HOST), '.'), '.');
    }

    private static function cut(string $text, int $max): string
    {
        if (self::len($text) <= $max) {
            return $text;
        }
        $text = mb_substr($text, 0, $max);
        while (self::len($text) >= $max) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text, '\\ ').'…';
    }

    /** Length as Discord's own software counts it, where most emoji are two. */
    private static function len(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}

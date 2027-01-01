<?php

namespace App\Actions\Alerts\Messages;

use DOMElement;
use DOMNode;
use DOMText;

/**
 * A rendered template body (Markdown) as Adaptive Card elements. A card's TextBlock only knows
 * bold, italic, links and lists, so the rest is built from what a card has: headings are larger
 * bold text, a paragraph or a one-item list of nothing but links is a row of buttons, a list of "Label: value" lines with different labels is a
 * FactSet, and a graph is an Image. {@see DiscordMarkdown} is the same for Discord's Markdown.
 */
class CardMarkdown
{
    /** The label of a "Label: value" list item. */
    private const FACT = '/^([^:*\[\]\\\\\n]{1,30}): (.+)$/s';

    /** A line break inside a paragraph. */
    protected const BREAK = "\n\n";

    /** @var list<array<string, mixed>> */
    private array $body = [];

    /** @var list<array{title: string, url: string}> */
    private array $buttons = [];

    private bool $separate = false;

    /** @param array<string, string> $images picture data by the content id the Markdown names */
    final private function __construct(private array $images) {}

    /**
     * @param  array<string, string>  $images
     * @return array{0: list<array<string, mixed>>, 1: list<array{title: string, url: string}>} elements and buttons
     */
    public static function convert(string $markdown, array $images = []): array
    {
        $self = new static($images);
        $root = MarkdownOutput::dom($markdown);
        if ($root !== null) {
            $self->blocks($root);
        }

        return [$self->body, $self->buttons];
    }

    /** Plain text for a TextBlock, so that nothing in a name formats or links. */
    public static function escape(string $text): string
    {
        $text = (string) preg_replace('/[\\\\*`]|~~/', '\\\\$0', $text);
        $text = (string) preg_replace('/(?<![A-Za-z0-9])_|_(?![A-Za-z0-9])/', '\\\\_', $text);

        // Square brackets only mean something before "(": left alone otherwise, as in "[DOWN]".
        return str_replace('](', ']\\(', $text);
    }

    /** @return array<string, mixed> */
    public static function text(string $text, array $more = []): array
    {
        // A list, heading or quote mark at the start of what is a plain paragraph.
        $text = (string) preg_replace(['/^([-+#>])(?=\s|#)/', '/^(\d+)([.)])(?=\s)/'], ['\\\\$1', '$1\\\\$2'], $text);

        return ['type' => 'TextBlock', 'text' => $text, 'wrap' => true] + $more;
    }

    /** A code block's text. */
    protected static function code(string $text): string
    {
        return str_replace("\n", "\n\n", static::escape($text));
    }

    /** Where a picture is loaded from. */
    protected static function picture(string $id, string $png): string
    {
        return 'data:image/png;base64,'.base64_encode($png);
    }

    private function blocks(DOMNode $node, array $more = []): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                if (trim($child->textContent) !== '') {
                    $this->add(self::text(static::escape(trim($child->textContent)), $more));
                }

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            match (true) {
                $tag === 'p' => $this->paragraph($child, $more),
                in_array($tag, ['ul', 'ol'], true) => $this->list($child, $tag === 'ol'),
                (bool) preg_match('/^h[1-6]$/', $tag) => $this->add(self::text($this->inline($child), ['weight' => 'Bolder', 'size' => 'Medium', 'spacing' => 'Medium'])),
                $tag === 'pre' => $this->add(['type' => 'TextBlock', 'text' => static::code(rtrim($child->textContent)), 'wrap' => true, 'fontType' => 'Monospace']),
                $tag === 'hr' => $this->separate = true,
                $tag === 'table' => $this->table($child),
                default => $this->blocks($child, $tag === 'blockquote' ? ['isSubtle' => true] : $more),
            };
        }
    }

    private function paragraph(DOMElement $p, array $more): void
    {
        foreach (iterator_to_array($p->getElementsByTagName('img')) as $img) {
            $this->image($img);
            $holder = $img->parentNode instanceof DOMElement && strtolower($img->parentNode->tagName) === 'a' ? $img->parentNode : $img;
            $holder->parentNode?->removeChild($holder);
        }

        $links = self::onlyLinks($p);
        if ($links !== null) {
            array_push($this->buttons, ...$links);

            return;
        }
        $this->add(self::text(trim($this->inline($p)), $more));
    }

    /** What to make buttons of: null when there's anything but links in it. @return list<array{title: string, url: string}>|null */
    private static function onlyLinks(DOMElement $of): ?array
    {
        $links = [];
        foreach ($of->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'a' && self::safe($child->getAttribute('href'))) {
                $links[] = ['title' => trim($child->textContent), 'url' => $child->getAttribute('href')];
            } elseif (! $child instanceof DOMText || ! preg_match('/^[\s·|,\/•-]*$/u', $child->textContent)) {
                return null;
            }
        }

        return $links;
    }

    private function image(DOMElement $img): void
    {
        $src = $img->getAttribute('src');
        $data = str_starts_with($src, 'cid:') ? ($this->images[substr($src, 4)] ?? null) : null;
        $url = $data !== null ? static::picture(substr($src, 4), $data) : $src;
        if ($data === null && ! str_starts_with($url, 'https://')) {
            return;
        }
        $image = ['type' => 'Image', 'url' => $url, 'altText' => $img->getAttribute('alt'), 'size' => 'Stretch'];
        $link = $img->parentNode instanceof DOMElement ? $img->parentNode->getAttribute('href') : '';
        $this->add($image + (self::safe($link) ? ['selectAction' => ['type' => 'Action.OpenUrl', 'url' => $link]] : []));
    }

    private function list(DOMElement $list, bool $ordered): void
    {
        $only = $list->getElementsByTagName('li');
        $links = $only->length === 1 ? self::onlyLinks($only->item(0)) : null;
        if ($links !== null && count($links) > 1) {
            array_push($this->buttons, ...$links);
            // Their heading would be left with nothing under it.
            if (preg_match('/^\*\*[^*]+\*\*$/', end($this->body)['text'] ?? '') === 1) {
                array_pop($this->body);
            }

            return;
        }
        $items = $this->items($list);
        $facts = [];
        foreach ($items as $item) {
            if ($ordered || ! preg_match(self::FACT, $item, $m)) {
                $facts = [];
                break;
            }
            $facts[] = ['title' => $m[1], 'value' => $m[2]];
        }
        // Facts are for looking values up: one alone, or "Back: ..." on every line, reads better as text.
        if (count($facts) > 1 && count(array_unique(array_column($facts, 'title'))) === count($facts)) {
            $this->add(['type' => 'FactSet', 'facts' => $facts]);
        } elseif ($items !== []) {
            $this->add(['type' => 'TextBlock', 'text' => implode("\n", self::lines($items, $ordered)), 'wrap' => true]);
        }
    }

    /** The text of each item, with a list inside one as indented lines under it. @return list<string> */
    private function items(DOMElement $list): array
    {
        $items = [];
        foreach ($list->childNodes as $li) {
            if (! $li instanceof DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $under = [];
            foreach (iterator_to_array($li->childNodes) as $child) {
                if ($child instanceof DOMElement && in_array($tag = strtolower($child->tagName), ['ul', 'ol'], true)) {
                    array_push($under, ...self::lines($this->items($child), $tag === 'ol'));
                    $li->removeChild($child);
                }
            }
            $items[] = trim($this->inline($li)).implode('', array_map(fn (string $l) => "\n  ".str_replace("\n", "\n  ", $l), $under));
        }

        return $items;
    }

    /** @param list<string> $items @return list<string> */
    private static function lines(array $items, bool $ordered): array
    {
        return array_map(fn ($item, $i) => ($ordered ? ($i + 1).'. ' : '- ').$item, $items, array_keys($items));
    }

    private function table(DOMElement $table): void
    {
        foreach ($table->getElementsByTagName('tr') as $i => $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof DOMElement) {
                    $cells[] = trim($this->inline($cell));
                }
            }
            $this->add(self::text(implode(' · ', $cells), ['spacing' => 'Small'] + ($i === 0 ? ['weight' => 'Bolder'] : [])));
        }
    }

    private function inline(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text = static::escape((string) preg_replace('/\s+/', ' ', $child->textContent));
                $out .= str_ends_with($out, "\n") ? ltrim($text) : $text; // no space at the start of a line

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            $inner = $tag === 'br' ? '' : $this->inline($child);
            $out .= match (true) {
                $tag === 'br' => static::BREAK,
                trim($inner) === '' => '',
                $tag === 'strong' => '**'.trim($inner).'**',
                $tag === 'em' => '_'.trim($inner).'_',
                $tag === 'a' && self::safe($child->getAttribute('href')) => '['.trim($inner).']('.str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $child->getAttribute('href')).')',
                default => $inner,
            };
        }

        return $out;
    }

    /** @param array<string, mixed> $element */
    private function add(array $element): void
    {
        if (($element['text'] ?? null) === '') {
            return;
        }
        $this->body[] = $element + ($this->separate ? ['separator' => true] : []);
        $this->separate = false;
    }

    private static function safe(string $url): bool
    {
        return (bool) preg_match('#^(https?://|mailto:)#i', $url);
    }
}

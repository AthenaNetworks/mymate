<?php

namespace App\Actions\Alerts\Messages;

use DOMElement;
use DOMNode;
use DOMText;

/**
 * A rendered template body (Markdown) as Adaptive Card elements. A card's TextBlock only knows
 * bold, italic, links and lists, so the rest is built from what a card has: headings are larger
 * bold text, a list of "Label: value" lines is a FactSet, a paragraph of nothing but links is a
 * row of buttons, and a graph is an Image. {@see DiscordMarkdown} is the same for Discord's Markdown.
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

        $links = [];
        foreach ($p->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'a' && self::safe($child->getAttribute('href'))) {
                $links[] = ['title' => trim($child->textContent), 'url' => $child->getAttribute('href')];
            } elseif (! $child instanceof DOMText || ! preg_match('/^[\s·|,\/•-]*$/u', $child->textContent)) {
                $links = null;
                break;
            }
        }
        if ($links !== null) {
            array_push($this->buttons, ...$links);

            return;
        }
        $this->add(self::text(trim($this->inline($p)), $more));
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
        $items = [];
        foreach ($list->childNodes as $li) {
            if ($li instanceof DOMElement && strtolower($li->tagName) === 'li') {
                $items[] = trim($this->inline($li));
            }
        }
        $facts = [];
        foreach ($items as $item) {
            if ($ordered || ! preg_match(self::FACT, $item, $m)) {
                $facts = [];
                break;
            }
            $facts[] = ['title' => $m[1], 'value' => $m[2]];
        }
        if ($facts !== []) {
            $this->add(['type' => 'FactSet', 'facts' => $facts]);
        } elseif ($items !== []) {
            $lines = array_map(fn ($item, $i) => ($ordered ? ($i + 1).'. ' : '- ').$item, $items, array_keys($items));
            $this->add(['type' => 'TextBlock', 'text' => implode("\n", $lines), 'wrap' => true]);
        }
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
            // A blank corner cell would leave the line starting with a separator.
            $cells = ($cells[0] ?? null) === '' ? array_slice($cells, 1) : $cells;
            $this->add(self::text(implode(' · ', $cells), ['spacing' => 'Small'] + ($i === 0 ? ['weight' => 'Bolder'] : [])));
        }
    }

    private function inline(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $out .= static::escape((string) preg_replace('/\s+/', ' ', $child->textContent));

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

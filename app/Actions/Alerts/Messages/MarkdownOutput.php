<?php

namespace App\Actions\Alerts\Messages;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Str;

/**
 * A rendered template body (Markdown) as HTML for a rich email, or as plain text for the plain
 * format and the rich email's text copy. Raw HTML in a template is escaped, never passed
 * through, and unsafe link schemes (javascript:, data:) are dropped.
 */
final class MarkdownOutput
{
    public static function html(string $markdown): string
    {
        return trim(Str::markdown($markdown, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
        ]));
    }

    /**
     * Plain text: paragraphs and headings as lines with a blank line between, list items as
     * "- item", table rows as "a | b", and links as "text: url" (or just the url when the text is the url).
     */
    public static function text(string $markdown): string
    {
        $root = self::dom($markdown);
        $text = $root !== null ? self::blocks($root) : '';
        $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    /** The body as a DOM tree (one div), for the outputs that aren't HTML. */
    public static function dom(string $markdown): ?DOMElement
    {
        $html = self::html($markdown);
        if ($html === '') {
            return null;
        }
        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $doc->getElementsByTagName('div')->item(0);
    }

    private static function blocks(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $t = trim($child->textContent);
                $out .= $t !== '' ? $t."\n\n" : '';

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            $out .= match (true) {
                in_array($tag, ['ul', 'ol'], true) => self::list($child, $tag === 'ol')."\n",
                $tag === 'table' => self::table($child)."\n",
                $tag === 'hr' => "---\n\n",
                $tag === 'pre' => rtrim($child->textContent)."\n\n",
                $tag === 'blockquote', $tag === 'div' => self::blocks($child),
                default => trim(self::inline($child))."\n\n",
            };
        }

        return $out;
    }

    /** One line per row, "a | b | c". */
    private static function table(DOMElement $table): string
    {
        $out = '';
        foreach ($table->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof DOMElement) {
                    $cells[] = trim(self::inline($cell));
                }
            }
            $out .= implode(' | ', ($cells[0] ?? null) === '' ? array_slice($cells, 1) : $cells)."\n";
        }

        return $out;
    }

    private static function list(DOMElement $list, bool $ordered): string
    {
        $out = '';
        $n = 1;
        foreach ($list->childNodes as $li) {
            if (! $li instanceof DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $out .= ($ordered ? ($n++).'. ' : '- ').trim(self::inline($li))."\n";
        }

        return $out;
    }

    private static function inline(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $out .= (string) preg_replace('/\s+/', ' ', $child->textContent);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'br') {
                $out .= "\n";
            } elseif ($tag === 'a') {
                $label = trim(self::inline($child));
                $href = $child->getAttribute('href');
                $out .= $href === '' || $href === $label ? ($href ?: $label) : "{$label}: {$href}";
            } elseif (in_array($tag, ['ul', 'ol'], true)) {
                $out .= "\n".rtrim(self::list($child, $tag === 'ol'));
            } elseif ($tag === 'p') {
                $out .= trim(self::inline($child))."\n";
            } else {
                $out .= self::inline($child);
            }
        }

        return $out;
    }
}

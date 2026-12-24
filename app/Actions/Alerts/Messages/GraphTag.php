<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\Graphs\AlertGraphs;
use Keepsuit\Liquid\Exceptions\SyntaxException;
use Keepsuit\Liquid\Parse\TagParseContext;
use Keepsuit\Liquid\Parse\TokenType;
use Keepsuit\Liquid\Render\RenderContext;
use Keepsuit\Liquid\Tag;

/**
 * `{% graph "latency" %}` or `{% graph "bandwidth" window: "6h" %}`: a graph around the alert.
 *
 * It only writes a placeholder, a Markdown image with a `graph:` address. What becomes of it is up
 * to the format: an inline picture in a rich email, a link in a plain one ({@see AlertGraphs}).
 * `window` is how far back from the start of the alert the graph goes.
 */
class GraphTag extends Tag
{
    private const UNITS = ['m' => 1, 'h' => 60, 'd' => 1440];

    /** The longest run-up, in minutes. */
    private const MAX_WINDOW = 7 * 1440;

    private string $name = '';

    private ?int $window = null;

    public static function tagName(): string
    {
        return 'graph';
    }

    public function parse(TagParseContext $context): static
    {
        $this->name = trim((string) $context->params->consume(TokenType::String)->data, '"\'');
        if (! in_array($this->name, AlertGraphs::NAMES, true)) {
            throw new SyntaxException('Unknown graph "'.$this->name.'": use '.implode(' or ', AlertGraphs::NAMES));
        }
        $context->params->consumeOrFalse(TokenType::Comma);
        if (! $context->params->isEnd()) {
            $context->params->id('window');
            $context->params->consume(TokenType::Colon);
            $value = trim((string) $context->params->consume(TokenType::String)->data, '"\'');
            if (! preg_match('/^(\d{1,4})\s*([mhd])$/', $value, $m)) {
                throw new SyntaxException('A graph window is a number and m, h or d, like "90m", "6h" or "2d"');
            }
            $this->window = max(10, min(self::MAX_WINDOW, (int) $m[1] * self::UNITS[$m[2]]));
        }
        $context->params->assertEnd();

        return $this;
    }

    public function render(RenderContext $context): string
    {
        // Blank lines around it: a picture is its own paragraph.
        return "\n\n![{$this->name}](graph:{$this->name}".($this->window !== null ? "?window={$this->window}" : '').")\n\n";
    }
}

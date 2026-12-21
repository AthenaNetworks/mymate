<?php

namespace App\Actions\Alerts\Messages;

/**
 * One alert written out by a template, before any transport shapes it: a one-line subject, the
 * body as Markdown and the short line, all plain strings. `fallback` is set when the transport's
 * template failed and the built-in one was used instead.
 */
final class RenderedMessage
{
    public function __construct(
        public readonly string $subject,
        public readonly string $markdown,
        public readonly string $short,
        public readonly bool $fallback = false,
    ) {}
}

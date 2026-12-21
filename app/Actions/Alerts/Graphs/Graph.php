<?php

namespace App\Actions\Alerts\Graphs;

/** One graph for a message: a link to it in the app, a sentence saying what it shows, and the picture. */
final class Graph
{
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $url,
        /** For a screen reader, or a mail client that doesn't show pictures. */
        public readonly string $alt = '',
        /** PNG bytes; null when it couldn't be drawn, so it's a link instead. */
        public readonly ?string $png = null,
    ) {}
}

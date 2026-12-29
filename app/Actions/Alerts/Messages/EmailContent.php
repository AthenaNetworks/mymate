<?php

namespace App\Actions\Alerts\Messages;

/** An email ready to send: a subject, a text part, and an HTML part for the rich format. */
final class EmailContent
{
    /** @param list<array{cid: string, name: string, png: string}> $images */
    public function __construct(
        public readonly string $subject,
        public readonly string $text,
        public readonly ?string $html = null,
        /** Pictures the HTML shows, by content id. */
        public readonly array $images = [],
    ) {}
}

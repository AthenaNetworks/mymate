<?php

namespace App\Actions\Alerts\Messages;

/** An email ready to send: a subject, a text part, and an HTML part for the rich format. */
final class EmailContent
{
    public function __construct(
        public readonly string $subject,
        public readonly string $text,
        public readonly ?string $html = null,
    ) {}
}

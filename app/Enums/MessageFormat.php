<?php

namespace App\Enums;

/**
 * How an Email transport writes an alert from its template. A transport with no format (null)
 * sends the original one-line message instead, unchanged.
 */
enum MessageFormat: string
{
    case Short = 'short'; // one line cut to a length, no links: email-to-SMS gateways, pagers
    case Plain = 'plain'; // full detail as plain text, links written out, no HTML
    case Rich = 'rich';   // HTML with a plain-text copy

    public function label(): string
    {
        return match ($this) {
            self::Short => 'Short (SMS)',
            self::Plain => 'Plain text',
            self::Rich => 'Rich',
        };
    }
}

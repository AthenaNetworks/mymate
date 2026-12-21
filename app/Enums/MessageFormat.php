<?php

namespace App\Enums;

/**
 * How a transport writes an alert from its template. A transport with no format (null) sends the
 * original one-line message instead. Each transport type has its own formats.
 */
enum MessageFormat: string
{
    // Email
    case Short = 'short'; // one line cut to a length, no links: email-to-SMS gateways, pagers
    case Plain = 'plain'; // full detail as plain text, links written out, no HTML
    case Rich = 'rich';   // HTML with a plain-text copy

    // Microsoft Teams and Discord
    case Card = 'card';       // the whole template as a card, with graphs and buttons
    case Summary = 'summary'; // a small card: the title, when and where, and two buttons

    /** @return list<self> */
    public static function for(TransportType $type): array
    {
        return match ($type) {
            TransportType::Email => [self::Short, self::Plain, self::Rich],
            TransportType::Teams, TransportType::Discord => [self::Card, self::Summary],
            default => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Short => 'Short (SMS)',
            self::Plain => 'Plain text',
            self::Rich => 'Rich',
            self::Card => 'Detail card',
            self::Summary => 'Summary card',
        };
    }
}

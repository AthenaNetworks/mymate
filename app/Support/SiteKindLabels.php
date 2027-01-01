<?php

namespace App\Support;

use App\Enums\SiteKind;

/** What the kinds of site are called, in the order they're offered. */
final class SiteKindLabels
{
    /** @return array<string, string> kind => label */
    public static function all(): array
    {
        $out = [];
        foreach (SiteKind::cases() as $k) {
            $out[$k->value] = match ($k) {
                SiteKind::Tower => 'Tower',
                SiteKind::Cabinet => 'Cabinet',
                SiteKind::Pop => 'PoP',
                SiteKind::Other => 'Other',
            };
        }

        return $out;
    }

    /** A site's kind as a plain string. */
    public static function key(mixed $kind): string
    {
        return $kind instanceof SiteKind ? $kind->value : (string) $kind;
    }
}

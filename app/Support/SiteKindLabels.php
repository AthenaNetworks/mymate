<?php

namespace App\Support;

use App\Models\SiteKind;

/** What the kinds of site are called, in the order they're offered (Settings > Site kinds). */
final class SiteKindLabels
{
    /** @return array<string, string> kind => label */
    public static function all(): array
    {
        return SiteKind::query()->orderBy('sort')->orderBy('label')->pluck('label', 'key')->all();
    }

    /** A site's kind as a plain string. */
    public static function key(mixed $kind): string
    {
        return (string) $kind;
    }
}

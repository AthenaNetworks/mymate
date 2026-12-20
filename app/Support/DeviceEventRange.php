<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The device page Events tab's time range: a preset reaching back from now. The availability
 * strip and the event list below it share it, so the list never shows a stretch the strip
 * doesn't. Rolling (ending now) rather than bar-aligned like OutageWindow: the strip has no bars.
 */
final class DeviceEventRange
{
    /** range key => span in seconds. */
    public const RANGES = [
        '6h' => 21600,
        '12h' => 43200,
        '24h' => 86400,
        '7d' => 604800,
        '30d' => 2592000,
        '90d' => 7776000,
    ];

    public const DEFAULT = '7d';

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} [from, to] in UTC */
    public static function window(string $range, ?CarbonImmutable $now = null): array
    {
        $to = ($now ?? CarbonImmutable::now())->utc();

        return [$to->subSeconds(self::RANGES[$range] ?? self::RANGES[self::DEFAULT]), $to];
    }
}

<?php

namespace App\Support;

/**
 * Small set arithmetic on time intervals, as [start, end] pairs of unix seconds (end exclusive).
 * Availability needs it to count overlapping outages once, take maintenance out of the time
 * measured, and split an outage into the part its parent was also down for and the rest.
 *
 * Every function takes and returns a "normalised" list: sorted by start, no overlaps, no empty
 * intervals. union() makes one from any list.
 */
final class Intervals
{
    /**
     * @param  list<array{0: int, 1: int}>  $spans  any order, may overlap
     * @return list<array{0: int, 1: int}>
     */
    public static function union(array $spans): array
    {
        $spans = array_values(array_filter($spans, fn (array $s) => $s[1] > $s[0]));
        usort($spans, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $out = [];
        foreach ($spans as [$start, $end]) {
            $last = count($out) - 1;
            if ($last >= 0 && $start <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $end);
            } else {
                $out[] = [$start, $end];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $a  normalised
     * @param  list<array{0: int, 1: int}>  $b  normalised
     * @return list<array{0: int, 1: int}>
     */
    public static function intersect(array $a, array $b): array
    {
        $out = [];
        $i = $j = 0;
        while ($i < count($a) && $j < count($b)) {
            $start = max($a[$i][0], $b[$j][0]);
            $end = min($a[$i][1], $b[$j][1]);
            if ($end > $start) {
                $out[] = [$start, $end];
            }
            if ($a[$i][1] < $b[$j][1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $out;
    }

    /**
     * What's in $a and not in $b.
     *
     * @param  list<array{0: int, 1: int}>  $a  normalised
     * @param  list<array{0: int, 1: int}>  $b  normalised
     * @return list<array{0: int, 1: int}>
     */
    public static function subtract(array $a, array $b): array
    {
        $out = [];
        $j = 0;
        foreach ($a as [$start, $end]) {
            while ($j < count($b) && $b[$j][1] <= $start) {
                $j++;
            }
            $k = $j;
            $cursor = $start;
            while ($k < count($b) && $b[$k][0] < $end) {
                if ($b[$k][0] > $cursor) {
                    $out[] = [$cursor, $b[$k][0]];
                }
                $cursor = max($cursor, $b[$k][1]);
                $k++;
            }
            if ($cursor < $end) {
                $out[] = [$cursor, $end];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $spans  normalised
     * @return list<array{0: int, 1: int}>
     */
    public static function clip(array $spans, int $from, int $to): array
    {
        return self::intersect($spans, $to > $from ? [[$from, $to]] : []);
    }

    /** @param  list<array{0: int, 1: int}>  $spans  normalised */
    public static function length(array $spans): int
    {
        $total = 0;
        foreach ($spans as [$start, $end]) {
            $total += $end - $start;
        }

        return $total;
    }
}

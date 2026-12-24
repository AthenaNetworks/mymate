<?php

namespace App\Actions\Alerts\Graphs;

/**
 * Made-up readings for previews and test messages without a real device: a link that fills up and
 * a device that slows down, loses pings and goes quiet. The same every time, so a preview doesn't
 * jump about while a template is edited.
 */
final class SampleSeries
{
    /** @return list<array{t:int, min:?float, p10:?float, p50:?float, p90:?float, max:?float, loss:?float}> */
    public static function latency(int $from, int $to, int $step, int $start, ?int $end): array
    {
        $out = [];
        for ($t = $from, $i = 0; $t < $to; $t += $step, $i++) {
            if ($t >= $start && $t < ($end ?? $to)) {
                $out[] = ['t' => $t, 'min' => null, 'p10' => null, 'p50' => null, 'p90' => null, 'max' => null, 'loss' => 100.0];

                continue;
            }
            $ramp = self::ramp($t, $start);
            $p50 = 3.2 + 0.4 * self::noise($i) + 8 * $ramp;
            $out[] = [
                't' => $t, 'min' => $p50 * 0.75, 'p10' => $p50 * 0.88, 'p50' => $p50,
                'p90' => $p50 * (1.15 + 0.3 * $ramp), 'max' => $p50 * (1.3 + 0.5 * self::noise($i + 7) + 0.4 * $ramp),
                'loss' => $ramp > 0.85 ? 30.0 : ($ramp > 0.55 ? 8.0 : 0.0),
            ];
        }

        return $out;
    }

    /** @return list<array{t:int, in:?float, out:?float}> */
    public static function traffic(int $from, int $to, int $step, int $start, ?int $end): array
    {
        $out = [];
        for ($t = $from, $i = 0; $t < $to; $t += $step, $i++) {
            $down = $t >= $start && $t < ($end ?? $to);
            $out[] = [
                't' => $t,
                'in' => $down ? 0.0 : (170 + 40 * self::noise($i) + 730 * self::ramp($t, $start)) * 1e6,
                'out' => $down ? 0.0 : (45 + 15 * self::noise($i + 3)) * 1e6,
            ];
        }

        return $out;
    }

    /** 0 until 14 minutes before the start, then up to 1 at the start. */
    private static function ramp(int $t, int $start): float
    {
        return $t >= $start ? 0.0 : max(0.0, 1 - ($start - $t) / 840);
    }

    private static function noise(int $i): float
    {
        return (($i * 9301 + 49297) % 2333) / 2333;
    }
}

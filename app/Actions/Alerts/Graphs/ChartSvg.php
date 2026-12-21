<?php

namespace App\Actions\Alerts\Graphs;

use Carbon\Carbon;

/**
 * Draws the two alert graphs as SVG: latency in the Smokeping style (the median as a line coloured
 * by packet loss, over grey smoke, with light red where nothing answered) and traffic (in and out as filled areas). Both mark where the
 * alert started and shade it. Always on white, since mail clients recolour things unpredictably in
 * dark mode.
 *
 * Steps are ['t' => unix seconds, ...values], evenly spaced, with null where there's no reading.
 */
final class ChartSvg
{
    private const W = 560;

    private const H = 216;

    private const X0 = 48;

    private const X1 = 552;

    private const Y0 = 44;

    private const Y1 = 188;

    private const TEXT = '#4b5563';

    /** Loss colours: none, some, 20% and over. */
    public const LOSS = ['#047857', '#d97706', '#be123c'];

    /** Every colour in a graph, with a few in between for smooth edges, for a small picture. */
    public const PALETTE = [
        '#ffffff', '#111827', '#4b5563', '#9ca3af', '#6b7280', '#d1d5db', '#e5e7eb', '#cbd5e1', // text, grid, smoke
        '#047857', '#d97706', '#be123c', '#82bbab', '#ecbb83', '#df899e', // the latency line
        '#fda4af', '#fee0e4', '#fef3c7', '#fed7bf', // no reply, the alert, both
        '#2563eb', '#ea580c', '#d8e2fb', '#fbe1d3', '#d6cad2', '#92b1f5', '#f5ac86', // traffic
        '#b91c1c', '#991b1b', '#cc8d8d', // limits, the mark
    ];

    /** Behind the steps where every ping was lost. */
    private const LOST = '#fda4af';

    private const IN = '#2563eb';

    private const OUT = '#ea580c';

    /**
     * @param  int  $from  unix seconds, as are $to, $start and $end
     * @param  ?int  $end  when the alert cleared; null while it's still going
     */
    public function __construct(
        private readonly int $from,
        private readonly int $to,
        private readonly int $start,
        private readonly ?int $end,
        private readonly string $timezone,
        private readonly string $markLabel,
    ) {}

    /** @param list<array{t:int, min:?float, p10:?float, p50:?float, p90:?float, max:?float, loss:?float}> $steps */
    public function latency(string $title, array $steps, int $step): string
    {
        $p90 = array_filter(array_column($steps, 'p90'), fn ($v) => $v !== null);
        $max = array_filter(array_column($steps, 'max'), fn ($v) => $v !== null);
        // One stray reading shouldn't flatten the rest, so the axis stops at three times the p90s.
        $top = self::niceTop($max === [] ? 10 : min(max($max), 3 * max($p90)));
        $y = $this->scale($top);
        $steps = self::bridge($steps, fn ($s) => $s['p50'] !== null || $s['loss'] !== null);
        $lines = ['', '', ''];
        $lost = $columns = $join = '';
        $left = null; // where the line broke off, to pick it up again after the lost pings
        foreach ($steps as $i => $s) {
            [$x0, $x1] = [$this->x($s['t']), $this->x($s['t'] + $step)];
            if ($s['p50'] === null) {
                if (($s['loss'] ?? 0) > 0) {
                    $columns .= sprintf('M%s %dH%sV%dH%sZ', $x0, self::Y0, $x1, self::Y1, $x0);
                    $lost .= sprintf('M%s %dH%s', $x0, self::Y1 - 2, $x1);
                }

                continue;
            }
            // Each step's part of the line is in its own colour: from half way to the step before,
            // through its middle, to half way to the next. At a break it runs to the step's edge.
            [$before, $after] = [$steps[$i - 1]['p50'] ?? null, $steps[$i + 1]['p50'] ?? null];
            if ($i > 0 && $steps[$i - 1]['t'] + $step < $s['t']) {
                $x0 = $this->x(($steps[$i - 1]['t'] + $step + $s['t']) / 2);
            }
            if (isset($steps[$i + 1]) && $steps[$i + 1]['t'] > $s['t'] + $step) {
                $x1 = $this->x(($s['t'] + $step + $steps[$i + 1]['t']) / 2);
            }
            $a = $y($before === null ? $s['p50'] : ($before + $s['p50']) / 2);
            $b = $y($after === null ? $s['p50'] : ($after + $s['p50']) / 2);
            $kind = ($s['loss'] ?? 0) >= 20 ? 2 : (($s['loss'] ?? 0) > 0 ? 1 : 0);
            $lines[$kind] .= "M{$x0} {$a}L{$this->x($s['t'] + $step / 2)} {$y($s['p50'])}L{$x1} {$b}";
            if ($before === null && $left !== null) {
                $join .= "M{$left}L{$x0} {$a}";
            }
            $left = "{$x1} {$b}";
        }
        $body = $columns === '' ? '' : sprintf('<path d="%s" fill="%s" fill-opacity="0.35"/>', $columns, self::LOST);
        $body .= $this->band($steps, $step, $y, 'min', 'max', '#e5e7eb').$this->band($steps, $step, $y, 'p10', 'p90', '#cbd5e1');
        if ($join !== '') {
            $body .= "<path d=\"{$join}\" fill=\"none\" stroke=\"#6b7280\" stroke-width=\"1.2\" stroke-dasharray=\"1.5 3\"/>";
        }
        foreach ($lines as $i => $d) {
            $body .= self::path($d, self::LOSS[$i], 2);
        }
        $body .= self::path($lost, self::LOSS[2], 4, 'butt');

        return $this->frame($title, [
            ['no loss', self::LOSS[0]], ['<20% loss', self::LOSS[1]], ['20%+ loss', self::LOSS[2]],
            ...($columns === '' ? [] : [['no reply', self::LOST]]),
        ], $top, fn (float $v) => self::num($v).' ms', $body);
    }

    /**
     * @param  list<array{t:int, in:?float, out:?float}>  $steps  bits per second
     * @param  array{0:string, 1:string}  $labels  what "in" and "out" are called
     * @param  list<array{0:string, 1:float, 2:string}>  $limits  [label, bps, colour], drawn when they fit
     */
    public function traffic(string $title, array $steps, int $step, array $labels, array $limits = []): string
    {
        $steps = self::bridge($steps, fn ($s) => $s['in'] !== null || $s['out'] !== null);
        $vals = array_filter([...array_column($steps, 'in'), ...array_column($steps, 'out')], fn ($v) => $v !== null);
        $peak = $vals === [] ? 1000 : max($vals);
        // A limit far above the traffic would flatten it, so it's only named in the legend.
        $drawn = array_filter($limits, fn ($l) => $l[1] <= 3 * $peak);
        $top = self::niceTop(max($peak, ...array_column($drawn, 1), ...[1000]));
        $y = $this->scale($top);
        $body = '';
        foreach (['in' => self::IN, 'out' => self::OUT] as $key => $colour) {
            $area = $line = '';
            foreach (self::runs($steps, $key) as $run) {
                $pts = array_map(fn ($s) => $this->x($s['t'] + $step / 2).' '.$y($s[$key]), $run);
                $line .= 'M'.implode('L', $pts);
                $area .= 'M'.$this->x($run[0]['t'] + $step / 2).' '.self::Y1.'L'.implode('L', $pts).'L'.$this->x(end($run)['t'] + $step / 2).' '.self::Y1.'Z';
            }
            if ($area !== '') {
                $body .= "<path d=\"{$area}\" fill=\"{$colour}\" fill-opacity=\"0.18\"/>";
            }
            $body .= self::path($line, $colour, 1.5);
        }
        foreach ($drawn as [$label, $bps, $colour]) {
            $body .= sprintf('<path d="M%d %sH%d" stroke="%s" stroke-width="1.5" stroke-dasharray="5 4"/>', self::X0, $y($bps), self::X1, $colour);
            $body .= self::text(self::X0 + 5, (float) $y($bps) + 11, $label.' '.self::bps($bps), 10, colour: $colour);
        }
        $legend = [[$labels[0], self::IN], [$labels[1], self::OUT]];
        foreach (array_diff_key($limits, $drawn) as [$label, $bps, $colour]) {
            $legend[] = [$label.' '.self::bps($bps), $colour];
        }

        return $this->frame($title, $legend, $top, fn (float $v) => self::bps($v, short: true), $body);
    }

    /** "965 Mbps", or "965 M" on an axis. */
    public static function bps(float $v, bool $short = false): string
    {
        foreach ([[1e9, 'G'], [1e6, 'M'], [1e3, 'k']] as [$unit, $s]) {
            if ($v >= $unit) {
                return self::num($v / $unit).' '.$s.($short ? '' : 'bps');
            }
        }

        return self::num($v).($short ? '' : ' bps');
    }

    public static function num(float $v): string
    {
        return (string) (float) number_format($v, $v >= 100 ? 0 : ($v >= 10 ? 1 : 2), '.', '');
    }

    /**
     * @param  list<array{0:string, 1:string}>  $legend
     * @param  \Closure(float): string  $unit
     */
    private function frame(string $title, array $legend, float $top, \Closure $unit, string $body): string
    {
        $y = $this->scale($top);
        $grid = $labels = '';
        for ($i = 1; $i <= 4; $i++) {
            $v = $top * $i / 4;
            $grid .= sprintf('M%d %sH%d', self::X0, $y($v), self::X1);
            $labels .= self::text(self::X0 - 5, (float) $y($v) + 3.5, $unit($v), anchor: 'end');
        }
        $ticks = '';
        foreach ($this->ticks() as $t => $label) {
            $ticks .= sprintf('M%s %dV%d', $this->x($t), self::Y1, self::Y1 + 4);
            $labels .= self::text((float) $this->x($t), self::Y1 + 18, $label, anchor: 'middle');
        }

        // The title has the first line and the legend the second.
        $x = 4;
        $key = '';
        foreach ($legend as [$label, $colour]) {
            $key .= sprintf('<rect x="%.1f" y="23.5" width="9" height="9" rx="2" fill="%s"/>', $x, $colour);
            $key .= self::text($x + 13, 32, $label, 10);
            $x += 13 + mb_strlen($label) * 6.1 + 12;
        }
        $title = mb_strlen($title) > 70 ? rtrim(mb_substr($title, 0, 69)).'…' : $title;

        // The alert: shaded (amber, as red is lost pings), with a line and the time where it started.
        $a = (float) $this->x(max($this->start, $this->from));
        $b = (float) $this->x($this->end ?? $this->to);
        $shade = sprintf('<rect x="%.1f" y="%d" width="%.1f" height="%d" fill="#fef3c7"/>', $a, self::Y0, max(0, $b - $a), self::Y1 - self::Y0);
        $mark = '';
        if ($this->start >= $this->from) {
            $mark = sprintf('<path d="M%.1f %dV%d" stroke="#991b1b" stroke-width="1.5" stroke-dasharray="3 3"/>', $a, self::Y0, self::Y1);
            $right = $a - self::X0 < 130;
            $mark .= self::text($right ? $a + 5 : $a - 5, self::Y0 + 11, $this->markLabel, 10, $right ? 'start' : 'end', '#991b1b');
        }

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%1$d" height="%2$d" font-family="DejaVu Sans, sans-serif">', self::W, self::H)
            .'<rect width="100%" height="100%" fill="#ffffff"/>'
            .self::text(4, 15, $title, 11.5, weight: 700, colour: '#111827').$key
            .$shade
            ."<path d=\"{$grid}\" stroke=\"#e5e7eb\" stroke-width=\"1\"/>"
            .$body.$mark
            .sprintf('<path d="M%d %dH%d%s" stroke="#9ca3af" stroke-width="1" fill="none"/>', self::X0, self::Y1, self::X1, $ticks)
            .$labels.'</svg>';
    }

    /** Up to six round times across the graph, in the message time zone. @return array<int, string> */
    private function ticks(): array
    {
        $span = $this->to - $this->from;
        $step = 86400 * (int) ceil($span / 86400 / 6);
        foreach ([300, 600, 900, 1800, 3600, 7200, 10800, 21600, 43200] as $s) {
            if ($span / $s <= 6) {
                $step = $s;
                break;
            }
        }
        // Round on the local clock, so a zone with a half-hour offset still gets round times.
        $offset = Carbon::createFromTimestamp($this->from, $this->timezone)->getOffset();
        $out = [];
        for ($t = (int) ceil(($this->from + $offset) / $step) * $step - $offset; $t <= $this->to; $t += $step) {
            $x = (float) $this->x($t);
            if ($x < self::X0 + 10 || $x > self::X1 - 10) {
                continue; // its label would hang over the edge
            }
            $at = Carbon::createFromTimestamp($t, $this->timezone);
            $out[$t] = $step >= 86400 || ($span > 86400 && $at->format('H:i') === '00:00') ? $at->format('j M') : $at->format('H:i');
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $steps */
    private function band(array $steps, int $step, \Closure $y, string $lo, string $hi, string $colour): string
    {
        $d = '';
        foreach (self::runs($steps, $lo) as $run) {
            $d .= 'M'.$this->x($run[0]['t']).' '.$y($run[0][$hi]);
            foreach ($run as $s) {
                $d .= 'V'.$y($s[$hi]).'H'.$this->x($s['t'] + $step);
            }
            foreach (array_reverse($run) as $s) {
                $d .= 'V'.$y($s[$lo]).'H'.$this->x($s['t']);
            }
            $d .= 'Z';
        }

        return $d === '' ? '' : "<path d=\"{$d}\" fill=\"{$colour}\"/>";
    }

    /**
     * Drop a step or two in a row without readings, so the line runs on: a reading that came a
     * little late or was skipped isn't a gap. Longer ones stay.
     *
     * @param  list<array<string, mixed>>  $steps
     * @param  \Closure(array<string, mixed>): bool  $read
     * @return list<array<string, mixed>>
     */
    private static function bridge(array $steps, \Closure $read): array
    {
        $out = $blank = [];
        foreach ($steps as $s) {
            if (! $read($s)) {
                $blank[] = $s;

                continue;
            }
            array_push($out, ...(count($blank) > 2 || $out === [] ? $blank : []), ...[$s]);
            $blank = [];
        }

        return [...$out, ...$blank];
    }

    /**
     * The unbroken stretches of steps that have a value.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<non-empty-list<array<string, mixed>>>
     */
    private static function runs(array $steps, string $key): array
    {
        $runs = [];
        $run = [];
        foreach ($steps as $s) {
            if ($s[$key] !== null) {
                $run[] = $s;
            } elseif ($run !== []) {
                $runs[] = $run;
                $run = [];
            }
        }

        return $run === [] ? $runs : [...$runs, $run];
    }

    private function x(float $t): string
    {
        $f = ($t - $this->from) / max(1, $this->to - $this->from);

        return sprintf('%.1f', self::X0 + max(0, min(1, $f)) * (self::X1 - self::X0));
    }

    /** @return \Closure(float): string */
    private function scale(float $top): \Closure
    {
        return fn (float $v): string => sprintf('%.1f', self::Y1 - max(0, min(1, $v / $top)) * (self::Y1 - self::Y0));
    }

    /** The next 1, 2, 4, 6 or 8 times a power of ten, so quarters of it are round too. */
    private static function niceTop(float $v): float
    {
        $v = max($v, 0.4);
        $p = 10 ** floor(log10($v));
        foreach ([1, 2, 4, 6, 8, 10] as $m) {
            if ($v <= $m * $p * 1.0001) {
                return $m * $p;
            }
        }

        return 10 * $p;
    }

    private static function path(string $d, string $colour, float $width, string $cap = 'round'): string
    {
        return $d === '' ? '' : "<path d=\"{$d}\" fill=\"none\" stroke=\"{$colour}\" stroke-width=\"{$width}\" stroke-linecap=\"{$cap}\" stroke-linejoin=\"round\"/>";
    }

    private static function text(float $x, float $y, string $text, float $size = 9.5, string $anchor = 'start', string $colour = self::TEXT, int $weight = 400): string
    {
        // Names come from the network: escaped, and without the control characters XML refuses.
        $safe = htmlspecialchars((string) preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($text)), ENT_XML1 | ENT_QUOTES);

        return sprintf('<text x="%.1f" y="%.1f" font-size="%s" text-anchor="%s" fill="%s" font-weight="%d">%s</text>', $x, $y, $size, $anchor, $colour, $weight, $safe);
    }
}

<?php

namespace App\Actions\Alerts\Messages;

use App\Models\Device;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The "What we know" lines of a device-down message: how long it was down, whether it restarted
 * and what that points to, and how the devices behind it are. Each is a fact with an optional
 * `strong` start or `cause`, so a template can set those apart, and a `text`.
 *
 * Whether a device restarted comes from its uptime, which only SNMP devices have. Nothing is said
 * when that isn't known: a down device can't be read, and the first reading after it returns can
 * be later than the message.
 *
 * A fact: array{key: string, strong: ?string, cause: ?string, text: string}. A member is one
 * device of the message: array{device: Device, name: string, start: Carbon, end: ?Carbon}.
 */
final class OutageFacts
{
    /** Members whose times are this close tell one story, so they share a line. */
    private const SAME_SECONDS = 120;

    /** Silent for longer than this before it started up: more than most restarts take, so it may have had no power. */
    private const POWER_SECONDS = 60;

    /** A boot is worked out from the uptime, so it can come out a little before the first missed ping. */
    private const BOOT_SLACK = 180;

    /** The most devices that get a line each. */
    private const LINES = 10;

    /**
     * While it's down.
     *
     * @param  non-empty-list<array{device: Device, name: string, start: Carbon, end: ?Carbon}>  $members
     * @return list<array<string, mixed>>
     */
    public static function down(array $members, Carbon $now): array
    {
        $since = fn (array $m): string => $m['start']->format('H:i T, j M').self::lasted($m['start'], $now);
        if (count($members) > 1) {
            if (self::close(array_column($members, 'start'))) {
                $first = collect($members)->sortBy('start')->first();

                return [self::fact('down', 'The '.count($members).' devices have been down since '.$since($first).'.')];
            }

            return self::each($members, fn (array $m) => self::fact('down', "{$m['name']} has been down since {$since($m)}."));
        }
        $facts = [self::fact('down', 'Down since '.$since($members[0]).'.')];
        $reply = self::lastReply($members[0]['device']->id, $members[0]['start']);
        if ($reply !== null) {
            $facts[] = self::fact('last_reply', 'Last reply at '.$reply['at']->format($reply['at']->isSameDay($members[0]['start']) ? 'H:i' : 'H:i, j M').' with '.$reply['ms'].' ms latency.');
        }

        return $facts;
    }

    /**
     * Once it's back.
     *
     * @param  bool  $named  one device of several: say which
     * @param  non-empty-list<array{device: Device, name: string, start: Carbon, end: ?Carbon}>  $members
     * @return list<array<string, mixed>>
     */
    public static function back(array $members, bool $named = false): array
    {
        $boots = self::boots($members);
        $one = count($members) === 1;
        $it = $named && $one ? $members[0]['name'] : 'The device';
        $who = $one ? $it : 'The '.count($members).' devices';
        $known = array_filter($boots, fn (array $b) => $b['restarted'] !== null);
        $restarted = array_filter($boots, fn (array $b) => $b['restarted'] === true);

        $same = $one || (self::close(array_column($members, 'start')) && self::close(array_column($members, 'end'))
            && (count($known) === 0 || count($known) === count($members))
            && (count($restarted) === 0 || (count($restarted) === count($members) && self::close(array_column($restarted, 'at')))));
        if (! $same) {
            return self::each($members, function (array $m, int $i) use ($boots): array {
                $b = $boots[$i];
                $then = match ($b['restarted']) {
                    true => ' It restarted at '.self::clock($b['at'], $m['end']).'.',
                    false => ' It did not restart.',
                    null => '',
                };

                return self::fact('down', "{$m['name']} was down for ".self::span($m['start'], $m['end']).".{$then}");
            });
        }

        $start = collect($members)->min('start');
        $end = collect($members)->max('end');
        $facts = [self::fact('down', "{$who} ".($one ? 'was' : 'were').' down for '.self::span($start, $end).'.')];
        if ($known === []) {
            return $facts;
        }
        if ($restarted === []) {
            $up = $one && $boots[0]['uptime_s'] !== null ? 'It has been up '.self::words(intdiv($boots[0]['uptime_s'], 60)).'.' : '';
            $facts[] = self::fact('restart', $up, strong: match (count($members)) {
                1 => "{$it} did not restart.", 2 => 'Neither device restarted.', default => 'None of the devices restarted.'
            });
            $facts[] = self::fact('cause', '', cause: 'The cause was more likely '.($one ? 'its' : 'their').' connection or something upstream.');

            return $facts;
        }
        $at = collect($restarted)->min('at');
        $previous = $one ? $boots[0]['previous_s'] : null;
        $facts[] = self::fact('restart', $previous !== null ? 'It had been up '.self::words(intdiv($previous, 60)).'.' : '', strong: match (count($members)) {
            1 => $it, 2 => 'Both devices', default => 'All '.count($members).' devices'
        }.' restarted at '.self::clock($at, $end).'.');
        $silent = (int) $start->diffInSeconds($at, false);
        if ($silent > self::POWER_SECONDS && ! self::upgrading($members, $start, $end)) {
            $facts[] = self::fact('cause', ($one ? 'it was' : 'they were').' silent for '.self::words(intdiv($silent, 60)).' before '.($one ? 'it' : 'they').' started up again.',
                cause: ($one ? $it : 'The devices').' may have lost power:');
        }

        return $facts;
    }

    /** While it's down: how many of the devices behind it are down too. @return list<array<string, mixed>> */
    public static function dependentsDown(int $total, int $down): array
    {
        return match (true) {
            $down === 0 => [],
            $down < $total => [self::fact('dependents', "{$down} of the {$total} dependent devices ".($down === 1 ? 'is' : 'are').' also offline.')],
            $total === 1 => [self::fact('dependents', '1 dependent device is also offline.')],
            default => [self::fact('dependents', "{$total} dependent devices are also offline.")],
        };
    }

    /** Once it's back: how many of all those the outage took down are still down. @return list<array<string, mixed>> */
    public static function dependentsBack(int $total, int $down, bool $more): array
    {
        if ($total === 0) {
            return [];
        }
        $text = match (true) {
            $down === 0 && $total === 1 => 'The dependent device is online.',
            $down === 0 && $total === 2 => 'Both dependent devices are online.',
            $down === 0 => "All {$total} dependent devices are online.",
            $total === 1 => 'The dependent device is still down.',
            default => "{$down} of the {$total} dependent devices ".($down === 1 ? 'is' : 'are').' still down.',
        };

        return [self::fact('dependents', $text.($more ? ' Additional notifications to follow.' : ''))];
    }

    /** @return array{key: string, strong: ?string, cause: ?string, text: string} */
    public static function fact(string $key, string $text, ?string $strong = null, ?string $cause = null): array
    {
        return ['key' => $key, 'strong' => $strong, 'cause' => $cause, 'text' => $text];
    }

    /** "1 minute", "2 hours 5 minutes", "16 days 23 hours". */
    public static function words(int $minutes): string
    {
        $n = fn (int $n, string $unit): string => "{$n} {$unit}".($n === 1 ? '' : 's');
        $two = fn (int $a, string $ua, int $b, string $ub): string => $n($a, $ua).($b > 0 ? ' '.$n($b, $ub) : '');

        return match (true) {
            $minutes < 1 => 'less than a minute',
            $minutes < 60 => $n($minutes, 'minute'),
            $minutes < 1440 => $two(intdiv($minutes, 60), 'hour', $minutes % 60, 'minute'),
            default => $two(intdiv($minutes, 1440), 'day', intdiv($minutes % 1440, 60), 'hour'),
        };
    }

    /** The time, and the day too when that isn't the day of the time it's read beside. */
    public static function clock(CarbonInterface $at, CarbonInterface $beside): string
    {
        return $at->format($at->isSameDay($beside) ? 'H:i T' : 'H:i T, j M');
    }

    /**
     * Whether each member restarted in its outage. Only a recorded reboot counts as a yes, and only a
     * reading from after it came back as a no.
     *
     * @param  non-empty-list<array{device: Device, name: string, start: Carbon, end: ?Carbon}>  $members
     * @return list<array{restarted: ?bool, at: ?Carbon, previous_s: ?int, uptime_s: ?int}>
     */
    private static function boots(array $members): array
    {
        $from = (int) collect($members)->min(fn (array $m) => $m['start']->getTimestamp()) - self::BOOT_SLACK;
        $to = (int) collect($members)->max(fn (array $m) => $m['end']->getTimestamp()) + 60;
        $utc = fn (int $t): string => gmdate('Y-m-d H:i:s', $t);
        $recorded = DB::table('device_reboots')->whereIntegerInRaw('device_id', array_map(fn (array $m) => $m['device']->id, $members))
            ->whereBetween('booted_at', [$utc($from), $utc($to)])->orderBy('booted_at')->get(['device_id', 'booted_at', 'previous_uptime_s'])
            ->map(fn ($r) => ['id' => (int) $r->device_id, 'ts' => Carbon::parse($r->booted_at, 'UTC')->getTimestamp(), 'previous_s' => $r->previous_uptime_s === null ? null : (int) $r->previous_uptime_s]);

        return array_map(function (array $m) use ($recorded): array {
            $start = $m['start']->getTimestamp();
            $end = $m['end']->getTimestamp();
            $d = $m['device'];
            // The last one: it may have restarted more than once.
            $boot = $recorded->last(fn (array $b) => $b['id'] === $d->id && $b['ts'] >= $start - self::BOOT_SLACK && $b['ts'] <= $end + 60);
            if ($boot !== null) {
                return ['restarted' => true, 'at' => Carbon::createFromTimestamp($boot['ts'], $m['start']->getTimezone()), 'previous_s' => $boot['previous_s'], 'uptime_s' => null];
            }
            $read = $d->uptime_at?->getTimestamp();
            $up = $d->uptime_seconds;
            $steady = $up !== null && $read !== null && $read >= $end && $read - $up < $start - self::BOOT_SLACK;

            return ['restarted' => $steady ? false : null, 'at' => null, 'previous_s' => null, 'uptime_s' => $steady ? (int) $up : null];
        }, $members);
    }

    /** Whether My Mate was upgrading one of them, which restarts it and can take a while. */
    private static function upgrading(array $members, CarbonInterface $start, CarbonInterface $end): bool
    {
        return DB::table('device_upgrades')->whereIntegerInRaw('device_id', array_map(fn (array $m) => $m['device']->id, $members))
            ->where('started_at', '<=', $end->copy()->utc()->format('Y-m-d H:i:s'))
            ->where(fn ($q) => $q->whereNull('finished_at')->orWhere('finished_at', '>=', $start->copy()->utc()->format('Y-m-d H:i:s')))
            ->exists();
    }

    /** The last answered ping before it went down. (The device's own latest reading is blank once pings fail.) @return array{at: Carbon, ms: float}|null */
    public static function lastReply(int $deviceId, CarbonInterface $start): ?array
    {
        $row = DB::table('ping_samples')->where('device_id', $deviceId)->whereNotNull('rtt_ms')
            ->whereBetween('ts', [$start->copy()->utc()->subDay()->format('Y-m-d H:i:s'), now()->utc()->format('Y-m-d H:i:s')])
            ->orderByDesc('ts')->first(['ts', 'rtt_ms']);

        return $row === null ? null : ['at' => Carbon::parse($row->ts, 'UTC')->setTimezone($start->getTimezone()), 'ms' => round((float) $row->rtt_ms, 1)];
    }

    /** "1 hour 12 minutes from 13:04 to 14:17 CST" */
    private static function span(CarbonInterface $start, CarbonInterface $end): string
    {
        return self::words((int) $start->diffInMinutes($end)).' from '.($start->isSameDay($end) ? $start->format('H:i') : $start->format('H:i T, j M')).' to '
            .($start->isSameDay($end) ? $end->format('H:i T') : $end->format('H:i T, j M'));
    }

    private static function lasted(CarbonInterface $start, CarbonInterface $now): string
    {
        $minutes = (int) $start->diffInMinutes($now);

        return $minutes > 0 ? ' ('.AlertContext::duration($minutes).')' : '';
    }

    /** @param array<CarbonInterface> $times */
    private static function close(array $times): bool
    {
        $t = array_map(fn (CarbonInterface $c) => $c->getTimestamp(), $times);

        return max($t) - min($t) <= self::SAME_SECONDS;
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $members
     * @param  \Closure(array<string, mixed>, int): array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    private static function each(array $members, \Closure $line): array
    {
        $shown = array_slice($members, 0, self::LINES);
        $more = count($members) - count($shown);

        return [...array_map($line, $shown, array_keys($shown)), ...($more > 0 ? [self::fact('down', "And {$more} more.")] : [])];
    }
}

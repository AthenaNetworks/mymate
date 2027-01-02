<?php

namespace App\Support;

use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * The memory the queue workers use, read from Linux's /proc, and what the server has free, for the
 * Polling load block.
 *
 * It counts each worker's own memory (RssAnon, plus what's swapped out), not the PHP code all of them
 * share: adding up the whole RSS would count that once per worker. That's also what one more worker
 * would cost. Each worker's database connection uses some more, on the database server.
 *
 * Null when it can't be read: no /proc, Horizon unreachable, or its workers on another machine or in
 * another container.
 */
class WorkerMemory
{
    public function __construct(private readonly string $proc = '/proc', private readonly string $cgroup = '/sys/fs/cgroup') {}

    /** @return array{queues: array<string, array{average_bytes: int, total_bytes: int}>, workers: int, total_bytes: int, available_bytes: int|null}|null */
    public function read(): ?array
    {
        try {
            $masters = app(MasterSupervisorRepository::class)->names();
        } catch (Throwable) {
            return null;
        }

        $workers = $this->workers();
        // Only this My Mate's own: another one on the same machine has its workers in /proc too. And
        // with a Horizon on another machine as well, the totals would leave that one's workers out.
        $workers = array_intersect_key($workers, array_flip($masters));
        if ($masters === [] || count($workers) < count($masters)) {
            return null;
        }

        $sizes = [];
        foreach ($workers as $byQueue) {
            foreach ($byQueue as $queue => $bytes) {
                $sizes[$queue] = [...$sizes[$queue] ?? [], ...$bytes];
            }
        }
        $all = array_merge(...array_values($sizes));

        return [
            'queues' => array_map(static fn (array $b): array => ['average_bytes' => intdiv(array_sum($b), count($b)), 'total_bytes' => array_sum($b)], $sizes),
            'workers' => count($all),
            'total_bytes' => array_sum($all),
            'available_bytes' => $this->available(),
        ];
    }

    /** "410 MB", "1.4 GB". */
    public static function format(int $bytes): string
    {
        $mb = $bytes / 1024 ** 2;

        return $mb < 1000 ? round($mb).' MB' : round($mb / 1024, 1).' GB';
    }

    /** @return array<string, array<string, list<int>>> Horizon master => queue => each worker's bytes */
    private function workers(): array
    {
        $out = [];
        foreach (glob($this->proc.'/[0-9]*', GLOB_ONLYDIR | GLOB_NOSORT) ?: [] as $dir) {
            // A process can end at any moment, so a file that's gone is just skipped.
            $args = explode("\0", (string) @file_get_contents($dir.'/cmdline'));
            if (! in_array('horizon:work', $args, true)) {
                continue;
            }
            $options = [];
            foreach ($args as $arg) {
                if (preg_match('/^--(queue|supervisor)=(.+)$/', $arg, $m) === 1) {
                    $options[$m[1]] = $m[2];
                }
            }
            $kb = self::fields((string) @file_get_contents($dir.'/status'));
            if (count($options) === 2 && isset($kb['RssAnon'])) {
                // --supervisor=<master>:<supervisor>
                $out[explode(':', $options['supervisor'])[0]][$options['queue']][] = ($kb['RssAnon'] + ($kb['VmSwap'] ?? 0)) * 1024;
            }
        }

        return $out;
    }

    /** What the server can still give out, or the container when it has a limit of its own and that's nearer. */
    private function available(): ?int
    {
        $free = self::fields((string) @file_get_contents($this->proc.'/meminfo'))['MemAvailable'] ?? null;
        $free = $free === null ? null : $free * 1024;

        $limit = trim((string) @file_get_contents($this->cgroup.'/memory.max')); // "max" when there's none
        $used = trim((string) @file_get_contents($this->cgroup.'/memory.current'));
        if (ctype_digit($limit) && ctype_digit($used)) {
            // File cache counts as used here, but the kernel gives it back when it's needed.
            $cache = preg_match('/^inactive_file (\d+)$/m', (string) @file_get_contents($this->cgroup.'/memory.stat'), $m) === 1 ? (int) $m[1] : 0;
            $left = max(0, (int) $limit - (int) $used + $cache);
            $free = $free === null ? $left : min($free, $left);
        }

        return $free;
    }

    /** @return array<string, int> the "Name:  123 kB" lines */
    private static function fields(string $text): array
    {
        preg_match_all('/^(\w+):\s+(\d+) kB$/m', $text, $m);

        return array_map(intval(...), array_combine($m[1], $m[2]));
    }
}

<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsDevice;
use App\Console\Commands\Concerns\PrunesResolved;
use App\Enums\DeviceType;
use App\Models\Map;
use App\Support\RetentionSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Delete resolved outages that ended before a cutoff. Open outages are never touched, and each
 * device's latest resolved outage(s) are kept (--keep-latest, default 1) so "when did this last go
 * down?" always has an answer.
 *
 * Scheduled daily with the retention setting only (MYMATE_OUTAGES_RETENTION_DAYS, 0 = keep forever
 * = do nothing). Run by hand it can be aimed: filters AND together, and repeating an option ORs
 * its values, e.g.
 *
 *   php artisan mymate:outages:prune-resolved --dry-run --days=365
 *   php artisan mymate:outages:prune-resolved --device-type=unknown --shorter-than=60s --days=30
 *   php artisan mymate:outages:prune-resolved --cause=Service --cause=none --before=2026-11-04
 */
class PruneResolvedOutagesCommand extends Command
{
    use FindsDevice;
    use PrunesResolved;

    private const SIGNATURE = 'mymate:outages:prune-resolved
        {--days= : Delete outages that ended more than this many days ago (overrides MYMATE_OUTAGES_RETENTION_DAYS)}
        {--before= : Delete outages that ended before this date, YYYY-MM-DD (instead of --days)}
        {--device=* : Only this device: id, management IP or name. Repeatable}
        {--device-type=* : Only devices of this type, as they are now: %s. Repeatable}
        {--map=* : Only devices placed on this map now, by id or name. A device on several maps loses its outages everywhere. Repeatable}
        {--include-submaps : With --map, also devices on its sub-maps, all the way down}
        {--shorter-than= : Only outages shorter than this: 60s, 5m, 1h (a bare number is seconds)}
        {--cause=* : Only outages with this cause, any case; "none" matches no cause. Repeatable}
        {--keep-latest=1 : Always keep each device\'s N most recent resolved outages; 0 keeps none}
        {--dry-run : Show what would be deleted, and delete nothing}
        {--force : Don\'t ask before deleting}';

    protected $description = 'Delete resolved outages older than the retention period (open outages are never touched)';

    public function __construct()
    {
        $types = implode(', ', array_map(static fn (DeviceType $t): string => $t->value, DeviceType::cases()));
        $this->signature = sprintf(self::SIGNATURE, $types);
        parent::__construct();
    }

    public function handle(RetentionSettings $retention): int
    {
        // Filters first: a bad value should fail before anything is counted.
        $filters = [];
        $deviceIds = $this->resolveDevices($filters);
        $types = $this->resolveTypes($filters);
        $mapIds = $this->resolveMaps($filters);
        $shorterThan = $this->resolveShorterThan($filters);
        $causes = $this->resolveCauses($filters);
        $keepLatest = $this->option('keep-latest');
        if ($deviceIds === false || $types === false || $mapIds === false || $shorterThan === false || $causes === false) {
            return self::FAILURE;
        }
        if (! ctype_digit((string) $keepLatest)) {
            $this->error('--keep-latest must be a whole number of 0 or more.');

            return self::FAILURE;
        }
        $keepLatest = (int) $keepLatest;

        $cutoff = $this->resolveCutoff($retention->outagesDays(), 'MYMATE_OUTAGES_RETENTION_DAYS', $filters !== []);
        if (is_int($cutoff)) {
            return $cutoff;
        }

        $matching = function () use ($cutoff, $deviceIds, $types, $mapIds, $shorterThan, $causes): Builder {
            $q = DB::table('outages')->whereNotNull('outages.ended_at')->where('outages.ended_at', '<', $cutoff);
            if ($deviceIds !== null) {
                $q->whereIn('outages.device_id', $deviceIds);
            }
            if ($types !== null) {
                $q->whereIn('outages.device_id', fn ($s) => $s->select('id')->from('devices')->whereIn('device_type', $types));
            }
            if ($mapIds !== null) {
                $q->whereIn('outages.device_id', fn ($s) => $s->select('device_id')->from('device_map_positions')->whereIn('map_id', $mapIds));
            }
            if ($shorterThan !== null) {
                $q->where('outages.duration_s', '<', $shorterThan);
            }
            if ($causes !== null) {
                $q->where(function (Builder $w) use ($causes): void {
                    if (in_array('none', $causes, true)) {
                        $w->orWhereNull('outages.cause');
                    }
                    $named = array_values(array_diff($causes, ['none']));
                    if ($named !== []) {
                        $w->orWhereIn(DB::raw('lower(outages.cause)'), $named);
                    }
                });
            }

            return $q;
        };
        $deletable = function () use ($matching, $keepLatest): Builder {
            $q = $matching();
            if ($keepLatest > 0) {
                // Each device's true latest resolved outages, whatever the filters match.
                $q->whereNotIn('outages.id', fn ($s) => $s->select('id')->fromSub(
                    DB::table('outages')->whereNotNull('ended_at')
                        ->selectRaw('id, row_number() over (partition by device_id order by started_at desc, id desc) as rn'),
                    'ranked',
                )->where('rn', '<=', $keepLatest));
            }

            return $q;
        };

        if ($keepLatest > 0) {
            $filters[] = "keep latest: {$keepLatest} per device";
        }
        $count = $deletable()->count();
        $spared = $keepLatest > 0 ? $matching()->count() - $count : 0;
        $cutoffText = $cutoff->toDateTimeString();
        $warning = $retention->playbackWarning($cutoff);

        if ($this->option('dry-run')) {
            $this->dryRun($deletable, $count, $spared, $cutoffText, $filters);
            if ($warning !== null) {
                $this->warn($warning);
            }

            return self::SUCCESS;
        }
        if ($count === 0) {
            $this->info("Nothing to delete: no resolved outages ended before {$cutoffText} (filters: {$this->describeFilters($filters)}).");

            return self::SUCCESS;
        }
        if ($warning !== null) {
            $this->warn($warning);
        }
        $question = 'Delete '.number_format($count)." resolved outages that ended before {$cutoffText}? (filters: {$this->describeFilters($filters)})";
        if (! $this->confirmDeletion($question)) {
            $this->info('Nothing deleted.');

            return self::SUCCESS;
        }

        $deleted = $this->deleteInBatches('outages', $deletable);
        $sparedText = $spared > 0 ? ' '.number_format($spared).' kept as their device\'s latest.' : '';
        $this->summarise(
            'Deleted '.number_format($deleted)." resolved outages that ended before {$cutoffText} (filters: {$this->describeFilters($filters)}).{$sparedText}",
            ['deleted' => $deleted, 'cutoff' => $cutoffText, 'filters' => $this->describeFilters($filters), 'kept_latest' => $spared],
        );

        return self::SUCCESS;
    }

    /** @param  callable(): Builder  $deletable */
    private function dryRun(callable $deletable, int $count, int $spared, string $cutoffText, array $filters): void
    {
        $this->info('Dry run: nothing is deleted.');
        $this->line("Cutoff: ended before {$cutoffText}");
        $this->line("Filters: {$this->describeFilters($filters)}");
        $this->line('Would delete: '.number_format($count).' resolved outages'
            .($spared > 0 ? ' ('.number_format($spared).' more kept as their device\'s latest)' : ''));
        if ($count === 0) {
            return;
        }

        $range = $deletable()->selectRaw('min(outages.ended_at) as oldest, max(outages.ended_at) as newest')->first();
        $this->line("Ended between: {$range->oldest} and {$range->newest}");

        $this->newLine();
        $this->line('Top devices:');
        $this->table(['Id', 'Name', 'IP', 'Outages'], $deletable()
            ->join('devices', 'devices.id', '=', 'outages.device_id')
            ->groupBy('devices.id', 'devices.name', 'devices.mgmt_ip')
            ->orderByDesc('n')->limit(10)
            ->get(['devices.id', 'devices.name', 'devices.mgmt_ip', DB::raw('count(*) as n')])
            ->map(fn ($r) => [$r->id, $r->name, $r->mgmt_ip, number_format($r->n)])->all());

        $this->line('By device type:');
        $this->table(['Type', 'Outages'], $deletable()
            ->join('devices', 'devices.id', '=', 'outages.device_id')
            ->groupBy('devices.device_type')->orderByDesc('n')
            ->get(['devices.device_type', DB::raw('count(*) as n')])
            ->map(fn ($r) => [$r->device_type, number_format($r->n)])->all());
    }

    /** @return list<string>|null|false */
    private function resolveTypes(array &$filters): array|null|false
    {
        $given = array_map('strtolower', $this->listOption('device-type'));
        if ($given === []) {
            return null;
        }
        $known = array_map(static fn (DeviceType $t): string => $t->value, DeviceType::cases());
        $bad = array_diff($given, $known);
        if ($bad !== []) {
            $this->error('Unknown device type: '.implode(', ', $bad).'. Use one of: '.implode(', ', $known).'.');

            return false;
        }
        $filters[] = 'device type: '.implode(', ', $given);

        return array_values($given);
    }

    /** @return list<int>|null|false */
    private function resolveMaps(array &$filters): array|null|false
    {
        $needles = $this->listOption('map');
        $withSubmaps = (bool) $this->option('include-submaps');
        if ($needles === []) {
            if ($withSubmaps) {
                $this->error('--include-submaps only works with --map.');

                return false;
            }

            return null;
        }

        $ids = [];
        $labels = [];
        foreach ($needles as $needle) {
            $map = $this->findMap($needle);
            if ($map === null) {
                return false;
            }
            $ids[] = $map->id;
            $labels[] = "{$map->name} (#{$map->id})";
        }
        if ($withSubmaps) {
            $ids = $this->withDescendants($ids);
        }
        $filters[] = 'map: '.implode(', ', $labels).($withSubmaps ? ' and sub-maps' : '');

        return array_values(array_unique($ids));
    }

    /** A map by id, else exact name (any case), else a unique partial name. */
    private function findMap(string $needle): ?Map
    {
        $maps = Map::query();
        $map = ctype_digit($needle) ? (clone $maps)->find((int) $needle) : null;
        if ($map !== null) {
            return $map;
        }
        $matches = (clone $maps)->whereRaw('lower(name) = ?', [mb_strtolower($needle)])->get();
        if ($matches->isEmpty()) {
            $matches = (clone $maps)->where('name', 'ilike', '%'.addcslashes($needle, '%_\\').'%')->orderBy('name')->limit(20)->get();
        }
        if ($matches->count() === 1) {
            return $matches->first();
        }
        if ($matches->isEmpty()) {
            $this->error("No map matches \"{$needle}\".");
        } else {
            $this->error("\"{$needle}\" matches several maps - use the id:");
            $this->table(['Id', 'Name'], $matches->map(fn (Map $m) => [$m->id, $m->name])->all());
        }

        return null;
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> the maps and every map below them
     */
    private function withDescendants(array $ids): array
    {
        $children = [];
        foreach (Map::query()->whereNotNull('parent_map_id')->get(['id', 'parent_map_id']) as $m) {
            $children[$m->parent_map_id][] = $m->id;
        }
        $out = [];
        $queue = $ids;
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($out[$id])) {
                continue; // guards against a cycle in bad data
            }
            $out[$id] = true;
            array_push($queue, ...($children[$id] ?? []));
        }

        return array_keys($out);
    }

    /** @return int|null|false seconds */
    private function resolveShorterThan(array &$filters): int|null|false
    {
        $value = $this->option('shorter-than');
        if ($value === null) {
            return null;
        }
        if (! preg_match('/^\s*(\d+)\s*([smh]?)\s*$/i', (string) $value, $m) || (int) $m[1] < 1) {
            $this->error('--shorter-than must be a duration like 60s, 5m or 1h.');

            return false;
        }
        $seconds = (int) $m[1] * match (strtolower($m[2])) {
            'm' => 60,
            'h' => 3600,
            default => 1,
        };
        $filters[] = "shorter than: {$seconds}s";

        return $seconds;
    }

    /** @return list<string>|null lower-cased; "none" = no cause */
    private function resolveCauses(array &$filters): ?array
    {
        $causes = array_values(array_unique(array_map('mb_strtolower', $this->listOption('cause'))));
        if ($causes === []) {
            return null;
        }
        $filters[] = 'cause: '.implode(', ', $causes);

        return $causes;
    }
}

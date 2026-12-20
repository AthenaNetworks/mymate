<?php

namespace App\Console\Commands\Concerns;

use App\Support\EngineLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The parts mymate:outages:prune-resolved and mymate:alerts:prune-resolved share: the age cutoff
 * (--days / --before / the retention setting), the confirmation (--force, --dry-run), batched
 * deletes and the logged summary. Each command brings its own query and filters.
 *
 * The cutoff rules: --days and --before are alternatives; without either the setting applies;
 * with the setting at 0 (keep forever) a filtered run must give one, so a filter on its own never
 * means "delete everything", and an unfiltered run just says retention is off.
 */
trait PrunesResolved
{
    /** Rows per delete, so a big first run never holds a long lock. */
    private int $batchSize = 5000;

    /**
     * The cutoff to delete before, or an exit code to stop with (SUCCESS when retention is off and
     * there's nothing to do, FAILURE on a bad option).
     */
    private function resolveCutoff(int $settingDays, string $settingEnv, bool $filtered): CarbonImmutable|int
    {
        $days = $this->option('days');
        $before = $this->option('before');

        if ($days !== null && $before !== null) {
            $this->error('Give --days or --before, not both.');

            return self::FAILURE;
        }
        if ($days !== null) {
            if (! ctype_digit((string) $days) || (int) $days < 1) {
                $this->error('--days must be a whole number of 1 or more.');

                return self::FAILURE;
            }

            return CarbonImmutable::now()->subDays((int) $days);
        }
        if ($before !== null) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $before);
            if ($date === null || $date->format('Y-m-d') !== $before) {
                $this->error('--before must be a date as YYYY-MM-DD, for example 2025-12-31.');

                return self::FAILURE;
            }
            if ($date->isAfter(CarbonImmutable::today())) {
                $this->error('--before can\'t be in the future.');

                return self::FAILURE;
            }

            return $date;
        }
        if ($settingDays > 0) {
            return CarbonImmutable::now()->subDays($settingDays);
        }
        if ($filtered) {
            $this->error("Retention is off ({$settingEnv}=0), so a filtered run needs --days or --before.");

            return self::FAILURE;
        }
        $this->info("Retention is off ({$settingEnv}=0): nothing to prune.");

        return self::SUCCESS;
    }

    /** Ask before deleting, unless --force or the run isn't interactive (the scheduler). */
    private function confirmDeletion(string $question): bool
    {
        if ($this->option('force') || ! $this->input->isInteractive()) {
            return true;
        }

        return $this->confirm($question, false);
    }

    /**
     * Delete the rows the query matches, by id, a batch at a time. The query is rebuilt for each
     * batch, so rows a batch removes simply drop out of the next.
     *
     * @param  callable(): Builder  $query
     */
    private function deleteInBatches(string $table, callable $query): int
    {
        $deleted = 0;
        do {
            $ids = $query()->orderBy("{$table}.id")->limit($this->batchSize)->pluck("{$table}.id");
            if ($ids->isNotEmpty()) {
                $deleted += DB::table($table)->whereIn('id', $ids->all())->delete();
            }
        } while ($ids->count() === $this->batchSize);

        return $deleted;
    }

    /** "Filters: ..." for the confirmation, dry run and summary; "none" when there are none. */
    private function describeFilters(array $filters): string
    {
        return $filters === [] ? 'none' : implode('; ', $filters);
    }

    /** The summary, printed and written to the engine log so a manual purge leaves a record. */
    private function summarise(string $message, array $context): void
    {
        $this->info($message);
        EngineLog::info("{$this->getName()}: {$message}", $context);
    }

    /**
     * A repeatable option's values, trimmed and de-duplicated. Not split on commas: device, map
     * and policy names can contain them, so several values mean repeating the option.
     *
     * @return list<string>
     */
    private function listOption(string $name): array
    {
        $values = array_map(static fn ($v): string => trim((string) $v), (array) $this->option($name));

        return array_values(array_unique(array_filter($values, static fn (string $v): bool => $v !== '')));
    }

    /**
     * --device values resolved to ids (FindsDevice: id, management IP or name), adding a label to
     * $filters. Null = no filter; false = no match or several (already reported).
     *
     * @return list<int>|null|false
     */
    private function resolveDevices(array &$filters): array|null|false
    {
        $needles = $this->listOption('device');
        if ($needles === []) {
            return null;
        }
        $ids = [];
        $labels = [];
        foreach ($needles as $needle) {
            $device = $this->findDevice($needle);
            if ($device === null) {
                return false;
            }
            $ids[] = $device->id;
            $labels[] = "{$device->name} (#{$device->id})";
        }
        $filters[] = 'device: '.implode(', ', $labels);

        return array_values(array_unique($ids));
    }
}

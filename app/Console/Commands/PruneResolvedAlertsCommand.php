<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsDevice;
use App\Console\Commands\Concerns\PrunesResolved;
use App\Enums\AlertCondition;
use App\Models\AlertPolicy;
use App\Support\RetentionSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Delete resolved alert events that resolved before a cutoff. Pending, firing and resolving events
 * are never touched (the evaluator's dedupe only reads those, so a resolved event is history).
 *
 * Scheduled daily with the retention setting only (MYMATE_ALERT_EVENTS_RETENTION_DAYS, 0 = keep
 * forever = do nothing). Run by hand it can be aimed by alert type, policy and device: filters AND
 * together, and repeating an option ORs its values, e.g.
 *
 *   php artisan mymate:alerts:prune-resolved --dry-run --days=365
 *   php artisan mymate:alerts:prune-resolved --alert-type=new_discovery --days=30
 */
class PruneResolvedAlertsCommand extends Command
{
    use FindsDevice;
    use PrunesResolved;

    private const SIGNATURE = 'mymate:alerts:prune-resolved
        {--days= : Delete events resolved more than this many days ago (overrides MYMATE_ALERT_EVENTS_RETENTION_DAYS)}
        {--before= : Delete events resolved before this date, YYYY-MM-DD (instead of --days)}
        {--alert-type=* : Only events from policies with this condition: %s. Repeatable}
        {--policy=* : Only events from this alert policy, by id or name. Repeatable}
        {--device=* : Only events about this device (id, management IP or name). Agent-down and new-discovery events have no device, so this never matches them. Repeatable}
        {--dry-run : Show what would be deleted, and delete nothing}
        {--force : Don\'t ask before deleting}';

    protected $description = 'Delete resolved alert events older than the retention period (active alerts are never touched)';

    public function __construct()
    {
        $types = implode(', ', array_map(static fn (AlertCondition $c): string => $c->value, AlertCondition::cases()));
        $this->signature = sprintf(self::SIGNATURE, $types);
        parent::__construct();
    }

    public function handle(RetentionSettings $retention): int
    {
        $filters = [];
        $conditions = $this->resolveConditions($filters);
        $policyIds = $this->resolvePolicies($filters);
        $deviceIds = $this->resolveDevices($filters);
        if ($conditions === false || $policyIds === false || $deviceIds === false) {
            return self::FAILURE;
        }

        $cutoff = $this->resolveCutoff($retention->alertEventsDays(), 'MYMATE_ALERT_EVENTS_RETENTION_DAYS', $filters !== []);
        if (is_int($cutoff)) {
            return $cutoff;
        }

        $deletable = function () use ($cutoff, $conditions, $policyIds, $deviceIds): Builder {
            $q = DB::table('alert_events')
                ->where('alert_events.status', 'resolved')
                ->whereNotNull('alert_events.resolved_at')
                ->where('alert_events.resolved_at', '<', $cutoff);
            if ($conditions !== null) {
                $q->whereIn('alert_events.alert_policy_id', fn ($s) => $s->select('id')->from('alert_policies')->whereIn('condition', $conditions));
            }
            if ($policyIds !== null) {
                $q->whereIn('alert_events.alert_policy_id', $policyIds);
            }
            if ($deviceIds !== null) {
                // The device's events are keyed device:{id} or device:{id}:... (GetDeviceEvents uses
                // the same convention). The trailing colon keeps device:1 from matching device:12.
                $q->where(function (Builder $w) use ($deviceIds): void {
                    foreach ($deviceIds as $id) {
                        $w->orWhere('alert_events.dedupe_key', "device:{$id}")
                            ->orWhere('alert_events.dedupe_key', 'like', "device:{$id}:%");
                    }
                });
            }

            return $q;
        };

        $count = $deletable()->count();
        $cutoffText = $cutoff->toDateTimeString();

        if ($this->option('dry-run')) {
            $this->dryRun($deletable, $count, $cutoffText, $filters);

            return self::SUCCESS;
        }
        if ($count === 0) {
            $this->info("Nothing to delete: no alert events resolved before {$cutoffText} (filters: {$this->describeFilters($filters)}).");

            return self::SUCCESS;
        }
        $question = 'Delete '.number_format($count)." resolved alert events that resolved before {$cutoffText}? (filters: {$this->describeFilters($filters)})";
        if (! $this->confirmDeletion($question)) {
            $this->info('Nothing deleted.');

            return self::SUCCESS;
        }

        $deleted = $this->deleteInBatches('alert_events', $deletable);
        $this->summarise(
            'Deleted '.number_format($deleted)." resolved alert events that resolved before {$cutoffText} (filters: {$this->describeFilters($filters)}).",
            ['deleted' => $deleted, 'cutoff' => $cutoffText, 'filters' => $this->describeFilters($filters)],
        );

        return self::SUCCESS;
    }

    /** @param  callable(): Builder  $deletable */
    private function dryRun(callable $deletable, int $count, string $cutoffText, array $filters): void
    {
        $this->info('Dry run: nothing is deleted.');
        $this->line("Cutoff: resolved before {$cutoffText}");
        $this->line("Filters: {$this->describeFilters($filters)}");
        $this->line('Would delete: '.number_format($count).' resolved alert events');
        if ($count === 0) {
            return;
        }

        $range = $deletable()->selectRaw('min(alert_events.resolved_at) as oldest, max(alert_events.resolved_at) as newest')->first();
        $this->line("Resolved between: {$range->oldest} and {$range->newest}");

        $this->newLine();
        $this->line('By alert type:');
        $this->table(['Type', 'Events'], $deletable()
            ->join('alert_policies', 'alert_policies.id', '=', 'alert_events.alert_policy_id')
            ->groupBy('alert_policies.condition')->orderByDesc('n')
            ->get(['alert_policies.condition', DB::raw('count(*) as n')])
            ->map(fn ($r) => [$r->condition, number_format($r->n)])->all());

        $this->line('Top policies:');
        $this->table(['Id', 'Policy', 'Events'], $deletable()
            ->join('alert_policies', 'alert_policies.id', '=', 'alert_events.alert_policy_id')
            ->groupBy('alert_policies.id', 'alert_policies.name')->orderByDesc('n')->limit(10)
            ->get(['alert_policies.id', 'alert_policies.name', DB::raw('count(*) as n')])
            ->map(fn ($r) => [$r->id, $r->name, number_format($r->n)])->all());
    }

    /** @return list<string>|null|false  null = no filter, false = a bad value (already reported) */
    private function resolveConditions(array &$filters): array|null|false
    {
        $given = array_map('strtolower', $this->listOption('alert-type'));
        if ($given === []) {
            return null;
        }
        $known = array_map(static fn (AlertCondition $c): string => $c->value, AlertCondition::cases());
        $bad = array_diff($given, $known);
        if ($bad !== []) {
            $this->error('Unknown alert type: '.implode(', ', $bad).'. Use one of: '.implode(', ', $known).'.');

            return false;
        }
        $filters[] = 'alert type: '.implode(', ', $given);

        return array_values($given);
    }

    /** @return list<int>|null|false */
    private function resolvePolicies(array &$filters): array|null|false
    {
        $needles = $this->listOption('policy');
        if ($needles === []) {
            return null;
        }
        $ids = [];
        $labels = [];
        foreach ($needles as $needle) {
            $policy = ctype_digit($needle) ? AlertPolicy::find((int) $needle) : null;
            if ($policy === null) {
                $matches = AlertPolicy::whereRaw('lower(name) = ?', [mb_strtolower($needle)])->get();
                if ($matches->isEmpty()) {
                    $matches = AlertPolicy::where('name', 'ilike', '%'.addcslashes($needle, '%_\\').'%')->orderBy('name')->limit(20)->get();
                }
                if ($matches->count() !== 1) {
                    if ($matches->isEmpty()) {
                        $this->error("No alert policy matches \"{$needle}\".");
                    } else {
                        $this->error("\"{$needle}\" matches several alert policies - use the id:");
                        $this->table(['Id', 'Name', 'Type'], $matches->map(fn (AlertPolicy $p) => [$p->id, $p->name, $p->condition->value])->all());
                    }

                    return false;
                }
                $policy = $matches->first();
            }
            $ids[] = $policy->id;
            $labels[] = "{$policy->name} (#{$policy->id})";
        }
        $filters[] = 'policy: '.implode(', ', $labels);

        return array_values(array_unique($ids));
    }
}

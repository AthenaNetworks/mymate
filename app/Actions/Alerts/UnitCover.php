<?php

namespace App\Actions\Alerts;

use App\Enums\AlertCondition;
use App\Models\AlertPolicy;
use App\Models\DeviceUnit;
use App\Models\NetworkInterface;
use App\Services\Units\UnitCables;
use App\Services\Units\UnitsState;
use App\Support\MaintenanceGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The ports whose trouble a unit alert already speaks for. When a chassis dies, every port on it and
 * at the far end of its cables goes down with it; that is one problem, so trunk and port alerts for
 * them wait while a policy that sends unit alerts has the unit covered.
 */
class UnitCover
{
    /** @var array<int, true> interface ids taken in right now */
    private array $taken = [];

    /** @var array<int, true> interface ids that would be, should their unit go down */
    private array $watched = [];

    /**
     * @param  Collection<int, AlertPolicy>  $policies  the enabled ones
     * @param  \Closure(AlertPolicy, Builder, string): void  $scoped  limits a query to one policy's devices
     * @param  \Closure(AlertPolicy, int): bool  $claimed  whether a narrower policy has the device instead
     */
    public static function build(Collection $policies, \Closure $scoped, \Closure $claimed, MaintenanceGuard $guard): self
    {
        $cover = new self;
        $cables = app(UnitCables::class);
        foreach ($policies as $policy) {
            // Only a policy that really tells someone may take others' alerts in.
            if ($policy->condition !== AlertCondition::DeviceUnits || ($policy->params['shadow'] ?? false) || ! $policy->transports->contains('enabled', true)) {
                continue;
            }
            foreach (UnitAlerts::states(fn (Builder $q, string $column) => $scoped($policy, $q, $column)) as $id => $state) {
                if (! $guard->covers($id) && ! $claimed($policy, $id)) {
                    $cover->add($state, $policy->params ?? [], $cables);
                }
            }
        }

        $cover->taken += self::wholeTrunks($cover->taken);
        $cover->watched += self::wholeTrunks($cover->watched);

        return $cover;
    }

    /**
     * The trunks with every member port among these: they go down along with them.
     *
     * @param  array<int, true>  $ports
     * @return array<int, true>
     */
    private static function wholeTrunks(array $ports): array
    {
        if ($ports === []) {
            return [];
        }

        return NetworkInterface::whereNotNull('aggregate_interface_id')
            ->whereIn('aggregate_interface_id', NetworkInterface::whereIntegerInRaw('id', array_keys($ports))->whereNotNull('aggregate_interface_id')->select('aggregate_interface_id'))
            ->get(['id', 'aggregate_interface_id'])->groupBy('aggregate_interface_id')
            ->filter(fn (Collection $members) => $members->every(fn (NetworkInterface $m) => isset($ports[$m->id])))
            ->map(fn () => true)->all();
    }

    /** @param  array<string, mixed>  $params */
    private function add(UnitsState $state, array $params, UnitCables $cables): void
    {
        $down = UnitAlerts::watches($params, 'down');
        if ($down || ($state->isHa() && UnitAlerts::watches($params, 'standby'))) {
            foreach ($state->units as $unit) {
                $ports = self::portsOf($state, $unit, $cables);
                $this->watched += $ports;
                if ($down && $unit->down_since !== null) {
                    $this->taken += $ports;
                }
            }
        }
        // A trunk the standby lost altogether is why it isn't ready.
        if (UnitAlerts::watches($params, 'standby')) {
            foreach ($state->units as $unit) {
                $lost = $state->lostTrunks($unit);
                if ($lost !== []) {
                    $this->taken += array_fill_keys(array_keys($cables->farEnds($unit, true, array_merge(...array_values($lost)))), true);
                }
            }
        }
        // The surviving side of the link between chassis goes down with the other one.
        if (! $state->isHa() && ($down || UnitAlerts::watches($params, 'link'))) {
            $links = array_fill_keys($cables->linkPorts($state->device->id), true);
            $this->watched += $links;
            if (UnitAlerts::watches($params, 'link') || $state->down()->isNotEmpty()) {
                $this->taken += $links;
            }
        }
    }

    /** @return array<int, true> interface ids on a unit and at the far end of its cables */
    public static function portsOf(UnitsState $state, DeviceUnit $unit, UnitCables $cables): array
    {
        $ids = array_keys($cables->farEnds($unit, $state->isHa()));

        return array_fill_keys($state->isHa() ? $ids : [...$ids, ...$cables->ownPorts($unit)], true);
    }

    public function takes(int $interfaceId): bool
    {
        return isset($this->taken[$interfaceId]);
    }

    /**
     * Whether a unit alert could still take this port in. The port is usually read first, so its own
     * alert gives the units' reading a moment to catch up.
     */
    public function watches(int $interfaceId): bool
    {
        return isset($this->watched[$interfaceId]);
    }
}

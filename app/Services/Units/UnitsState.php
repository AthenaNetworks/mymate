<?php

namespace App\Services\Units;

use App\Models\Device;
use App\Models\DeviceFailover;
use App\Models\DeviceUnit;
use App\Models\DeviceUnitPort;
use App\Models\NetworkInterface;
use Illuminate\Support\Collection;

/**
 * How the units of one device are doing: what the Units tab shows and unit alerts fire on.
 *
 * A port counts against a standby unit only when it was up there before, is down now, and is still
 * up on the active unit: a cable that was never plugged in isn't a fault, and one that is dead on
 * both isn't the standby's.
 */
final class UnitsState
{
    /** @param  Collection<int, DeviceUnit>  $units  with their ports */
    public function __construct(
        public readonly Device $device,
        public readonly Collection $units,
        public readonly ?DeviceFailover $failover,
        /** @var array<int, string> ifIndex => the trunk it's in */
        private readonly array $trunks = [],
    ) {}

    public static function of(Device $device): self
    {
        return self::ofMany(new Collection([$device]))[$device->id];
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @return array<int, self> by device id
     */
    public static function ofMany(Collection $devices): array
    {
        $ids = $devices->pluck('id');
        $units = DeviceUnit::with('ports')->whereIntegerInRaw('device_id', $ids)->orderBy('position')->orderBy('id')->get()->groupBy('device_id');
        $failovers = DeviceFailover::whereIntegerInRaw('device_id', $ids)->orderBy('at')->orderBy('id')->get()->keyBy('device_id');
        $trunks = NetworkInterface::query()->join('interfaces as t', 't.id', '=', 'interfaces.aggregate_interface_id')
            ->whereIntegerInRaw('interfaces.device_id', $ids)
            ->get(['interfaces.device_id', 'interfaces.if_index', 't.name as trunk_name'])->groupBy('device_id');

        return $devices->keyBy('id')->map(fn (Device $d) => new self(
            $d, $units->get($d->id, new Collection), $failovers->get($d->id),
            $trunks->get($d->id)?->pluck('trunk_name', 'if_index')->all() ?? [],
        ))->all();
    }

    public function isHa(): bool
    {
        return $this->device->units_kind === 'ha';
    }

    public function unit(?int $id): ?DeviceUnit
    {
        return $id === null ? null : $this->units->firstWhere('id', $id);
    }

    public function active(): ?DeviceUnit
    {
        return $this->unit($this->device->active_unit_id);
    }

    /** @return Collection<int, DeviceUnit> units that are down, or haven't settled since */
    public function down(): Collection
    {
        return $this->units->filter(fn (DeviceUnit $u) => $u->down_since !== null)->values();
    }

    /** "is not answering", "is starting", "is not in sync yet": what's wrong with a unit that went down. */
    public function downText(DeviceUnit $unit): string
    {
        return match ($unit->state) {
            'up' => 'is back, but not in sync yet',
            'starting' => 'is starting',
            'missing' => $this->isHa() ? 'is not answering' : 'is missing',
            default => 'is down',
        };
    }

    /**
     * Ports a unit that isn't active lost, trunk members left out: the trunk speaks for those.
     *
     * @return Collection<int, DeviceUnitPort>
     */
    public function lostPorts(DeviceUnit $unit): Collection
    {
        return $this->lost($unit)->reject(fn (DeviceUnitPort $p) => isset($this->trunks[$p->if_index]))->values();
    }

    /**
     * Trunks with every port lost on a unit that isn't active. One that lost only some still works,
     * and is a trunk alert's business.
     *
     * @return array<string, list<string>> trunk => its ports
     */
    public function lostTrunks(DeviceUnit $unit): array
    {
        $out = [];
        foreach ($this->lost($unit)->groupBy(fn (DeviceUnitPort $p) => $this->trunks[$p->if_index] ?? '') as $trunk => $ports) {
            $up = $unit->ports->contains(fn (DeviceUnitPort $p) => $p->up && ($this->trunks[$p->if_index] ?? null) === $trunk);
            if ($trunk !== '' && ! $up) {
                $out[$trunk] = $ports->pluck('name')->all();
            }
        }

        return $out;
    }

    /** @return Collection<int, DeviceUnitPort> */
    private function lost(DeviceUnit $unit): Collection
    {
        $active = $this->active();
        if (! $this->isHa() || $active === null || $active->id === $unit->id) {
            return new Collection;
        }
        $working = $active->ports->where('up', true)->keyBy('if_index');

        return $unit->ports->filter(fn (DeviceUnitPort $p) => ! $p->up && $p->seen_up_at !== null && $working->has($p->if_index))->values();
    }

    /**
     * Why a unit that is up couldn't take over properly.
     *
     * @return list<string> "is out of sync", "lost port15 (WAN2)"
     */
    public function notReady(DeviceUnit $unit): array
    {
        if ($unit->down_since !== null) {
            return [];
        }
        $out = $unit->synced === false ? ['is out of sync'] : [];
        foreach ($this->lostTrunks($unit) as $trunk => $ports) {
            $out[] = "lost its trunk {$trunk} (".implode(', ', $ports).')';
        }
        $lost = $this->lostPorts($unit);
        if ($lost->isNotEmpty()) {
            $labels = $this->labels();
            $out[] = 'lost '.$lost->map(fn (DeviceUnitPort $p) => $p->name.(($labels[$p->if_index] ?? '') !== '' ? " ({$labels[$p->if_index]})" : ''))->implode(', ');
        }

        return $out;
    }

    /** @return array<int, string> ifIndex => the port's comment */
    private function labels(): array
    {
        return NetworkInterface::where('device_id', $this->device->id)->whereNotNull('description')
            ->whereIn('if_index', $this->units->flatMap(fn (DeviceUnit $u) => $u->ports->pluck('if_index'))->unique())
            ->pluck('description', 'if_index')->map(trim(...))->all();
    }

    /**
     * The link between chassis, as the side with the fewest ports up sees it. Null while a chassis is
     * down: its ports went with it.
     *
     * @return array{up: int, total: int, down: list<string>}|null
     */
    public function link(): ?array
    {
        if ($this->down()->isNotEmpty()) {
            return null;
        }
        $sides = $this->units->map(fn (DeviceUnit $u) => $u->ports->filter(fn (DeviceUnitPort $p) => $p->is_link && $p->seen_up_at !== null))
            ->filter(fn (Collection $ports) => $ports->isNotEmpty());
        $worst = $sides->sortBy(fn (Collection $ports) => $ports->where('up', true)->count())->first();

        return $worst === null ? null : [
            'up' => $worst->where('up', true)->count(),
            'total' => $worst->count(),
            'down' => $sides->flatten(1)->where('up', false)->pluck('name')->values()->all(),
        ];
    }

    /**
     * Whether a failover is still open. With minutes, until every unit has been ready that long
     * without a break; without, until the unit that was active before is active again.
     */
    public function failoverOpen(?int $closeMinutes): bool
    {
        if ($this->failover === null) {
            return false;
        }

        return $closeMinutes === null
            ? $this->failover->origin_unit_id !== null && $this->failover->origin_unit_id !== $this->device->active_unit_id
            : $this->failover->healthy_seconds < $closeMinutes * 60;
    }

    /** Whether a unit's trouble is part of the last failover, rather than something new since. */
    public function sinceFailover(DeviceUnit $unit): bool
    {
        return $this->failover !== null && ! $unit->ready
            && ($unit->ready_changed_at === null || $unit->ready_changed_at->lte($this->failover->at->copy()->addMinutes(10)));
    }

    /** How a unit is doing in a few words: "is active", "is on standby and in sync", "is not answering". */
    public function describe(DeviceUnit $unit): string
    {
        if ($unit->down_since !== null) {
            return $this->downText($unit);
        }
        $wrong = $this->notReady($unit);
        $role = match ($unit->role) {
            'active' => 'is active',
            'standby' => 'is on standby',
            default => 'is up',
        };

        return match (true) {
            $wrong !== [] => $role.' but '.implode(' and ', $wrong),
            $unit->role !== 'active' && $unit->synced === true => $role.' and in sync',
            default => $role,
        };
    }

    /** Every unit in one line, the active one first. */
    public function summary(): string
    {
        return $this->units->sortBy(fn (DeviceUnit $u) => $u->id === $this->device->active_unit_id ? 0 : 1)
            ->map(fn (DeviceUnit $u) => "{$u->name} {$this->describe($u)}")->implode('. ').'.';
    }
}

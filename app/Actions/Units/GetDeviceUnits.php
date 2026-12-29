<?php

namespace App\Actions\Units;

use App\Models\Device;
use App\Models\DeviceUnit;
use App\Models\DeviceUnitPort;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Services\Trunks\TrunkState;
use App\Services\Units\UnitCables;
use App\Services\Units\UnitReader;
use App\Services\Units\UnitsState;
use Illuminate\Support\Collection;

/** Everything the Units tab shows about one device. */
class GetDeviceUnits
{
    public function __construct(private UnitCables $cables) {}

    /** @return array<string, mixed>|null null when the device is one box */
    public function __invoke(Device $device): ?array
    {
        if ($device->units_kind === null) {
            return null;
        }
        $state = UnitsState::of($device);
        $far = $state->isHa()
            ? $state->units->mapWithKeys(fn (DeviceUnit $u) => [$u->id => $this->farPorts($u)])->all() : [];
        $f = $state->failover;

        return [
            'kind' => $device->units_kind,
            'mode' => $device->units_mode,
            'read_at' => $device->units_at,
            'status' => $this->status($state),
            'units' => $state->units->map(fn (DeviceUnit $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'serial' => $u->serial,
                'model' => $u->model,
                'role' => $u->role,
                'state' => $u->state,
                'ready' => $u->ready,
                'text' => ucfirst((string) preg_replace('/^is /', '', $u->down_since !== null ? $state->downText($u) : (implode(', ', $state->notReady($u)) ?: 'up'))),
                'synced' => $u->synced,
                'uptime_seconds' => $u->uptime_seconds,
                'seen_at' => $u->seen_at,
                'down_since' => $u->down_since,
                'trunks' => $this->trunks($far[$u->id] ?? []),
            ])->all(),
            'cables' => $state->isHa() ? $this->haCables($state, $far) : [],
            'chassis' => $state->isHa() ? null : $this->chassis($state),
            'failover' => $f === null ? null : ['from' => $f->from_name, 'to' => $f->to_name, 'at' => $f->at],
        ];
    }

    /** @return array{level: 'ok'|'warning'|'critical', title: string, text: string} */
    private function status(UnitsState $state): array
    {
        $down = $state->down();
        $wrong = $state->units->filter(fn (DeviceUnit $u) => $state->notReady($u) !== []);
        $link = $state->isHa() ? null : $state->link();
        $rest = $state->units->count() - $down->count();
        $linkText = $link === null ? '' : ($link['up'] === $link['total'] ? "The link between them has all {$link['total']} ports up." : "The link between them has {$link['up']} of {$link['total']} ports up.");

        return match (true) {
            $state->isHa() && $state->units->count() < 2 => ['level' => 'critical', 'title' => 'No standby', 'text' => $state->summary()],
            $down->isNotEmpty() => ['level' => 'critical', 'title' => $rest <= 1 ? ($state->isHa() ? 'No standby' : 'Running on one chassis') : 'A unit is down', 'text' => $state->summary()],
            $wrong->isNotEmpty() => ['level' => 'warning', 'title' => 'Standby not ready', 'text' => $state->summary()],
            $link !== null && $link['up'] < $link['total'] => ['level' => $link['up'] === 0 ? 'critical' : 'warning', 'title' => 'The chassis link lost ports', 'text' => $linkText.' Down: '.implode(', ', $link['down']).'.'],
            $state->isHa() => ['level' => 'ok', 'title' => 'Ready to fail over', 'text' => $state->summary()],
            default => ['level' => 'ok', 'title' => $state->units->count() === 2 ? 'Both chassis up' : "All {$state->units->count()} chassis up", 'text' => $linkText],
        };
    }

    /**
     * What a unit's ports are plugged into, by the unit's port name.
     *
     * @return array<string, NetworkInterface>
     */
    private function farPorts(DeviceUnit $unit): array
    {
        $ends = $this->cables->farEnds($unit, true);
        $ports = NetworkInterface::with('device:id,name')->whereIntegerInRaw('id', array_keys($ends))->get()
            ->filter(fn (NetworkInterface $p) => $p->device !== null); // one this user may see

        return $ports->mapWithKeys(fn (NetworkInterface $p) => [strtolower($ends[$p->id]) => $p])->all();
    }

    /**
     * The trunks on other devices that a unit's cables end in.
     *
     * @param  array<string, NetworkInterface>  $far
     * @return list<array<string, mixed>>
     */
    private function trunks(array $far): array
    {
        $ids = collect($far)->pluck('aggregate_interface_id')->filter()->unique();
        $members = NetworkInterface::whereIntegerInRaw('aggregate_interface_id', $ids)->get()->groupBy('aggregate_interface_id');

        return NetworkInterface::with('device:id,name')->whereIntegerInRaw('id', $ids)->orderBy('id')->get()->map(function (NetworkInterface $t) use ($members) {
            $s = new TrunkState($t, $members->get($t->id, new Collection));

            return ['id' => $t->id, 'name' => $t->name, 'device_id' => $t->device_id, 'device_name' => $t->device?->name, 'up' => $s->up, 'total' => $s->total];
        })->all();
    }

    /**
     * One row per port that any unit has had up, with how it is on each.
     *
     * @param  array<int, array<string, NetworkInterface>>  $far  by unit id
     * @return list<array<string, mixed>>
     */
    private function haCables(UnitsState $state, array $far): array
    {
        $used = $state->units->flatMap(fn (DeviceUnit $u) => $u->ports)->filter(fn (DeviceUnitPort $p) => $p->seen_up_at !== null)
            ->unique('if_index')->sortBy('if_index');
        $own = NetworkInterface::where('device_id', $state->device->id)->whereIn('if_index', $used->pluck('if_index'))->get()->keyBy('if_index');
        $links = $this->linkedTo($state->device->id);

        return $used->map(fn (DeviceUnitPort $p) => [
            'port' => $p->name,
            'label' => $own->get($p->if_index)?->description ?: null,
            'to' => $links[$own->get($p->if_index)?->id ?? 0] ?? null,
            'units' => $state->units->map(function (DeviceUnit $u) use ($p, $far) {
                $mine = $u->ports->firstWhere('if_index', $p->if_index);
                $end = $far[$u->id][strtolower($p->name)] ?? null;

                return [
                    'unit_id' => $u->id,
                    // A unit that is down can't say; its last word about its ports is out of date.
                    'state' => match (true) {
                        $u->down_since !== null, $mine === null => 'unknown',
                        $mine->up => 'up',
                        $mine->seen_up_at !== null => 'down',
                        default => 'unused',
                    },
                    'far' => $end === null ? null : ['port' => $end->name, 'port_id' => $end->id, 'device_id' => $end->device_id, 'device_name' => $end->device?->name],
                ];
            })->all(),
        ])->values()->all();
    }

    /** @return array<int, string> our interface id => the device a map link takes it to */
    private function linkedTo(int $deviceId): array
    {
        $out = [];
        foreach (Link::with(['aDevice:id,name', 'bDevice:id,name'])->where('a_device_id', $deviceId)->orWhere('b_device_id', $deviceId)->get() as $l) {
            [$port, $other] = $l->a_device_id === $deviceId ? [$l->a_interface_id, $l->bDevice] : [$l->b_interface_id, $l->aDevice];
            if ($port !== null && $other !== null) {
                $out[$port] = $other->name;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> the ports joining the chassis, and what goes down with each one */
    private function chassis(UnitsState $state): array
    {
        $ports = NetworkInterface::where('device_id', $state->device->id)->orderBy('if_index')->get();
        $members = $ports->whereNotNull('aggregate_interface_id')->groupBy('aggregate_interface_id');
        $trunks = $ports->where('is_aggregate', true)->map(fn (NetworkInterface $t) => new TrunkState($t, $members->get($t->id, new Collection)))
            ->filter(fn (TrunkState $t) => $t->inUse && $t->total > 0);
        $upOn = fn (TrunkState $t): Collection => $t->members->where('oper_status', 'up')->map(fn (NetworkInterface $m) => UnitReader::chassisOf($m->name));

        return [
            'trunks' => $trunks->count(),
            'units' => $state->units->map(function (DeviceUnit $u) use ($trunks, $upOn) {
                $here = $trunks->filter(fn (TrunkState $t) => $upOn($t)->contains($u->position));
                $lost = $here->filter(fn (TrunkState $t) => $upOn($t)->every(fn (?int $c) => $c === $u->position));

                return [
                    'unit_id' => $u->id,
                    'here' => $here->count(),
                    'keep' => $here->count() - $lost->count(),
                    'lost' => $lost->map(fn (TrunkState $t) => [
                        'id' => $t->trunk->id, 'name' => $t->trunk->name, 'description' => $t->trunk->description,
                        'ports' => $t->members->where('oper_status', 'up')->pluck('name')->values()->all(),
                    ])->values()->all(),
                    'link_ports' => $u->ports->where('is_link', true)->map(fn (DeviceUnitPort $p) => ['name' => $p->name, 'up' => $p->up])->values()->all(),
                ];
            })->all(),
        ];
    }
}

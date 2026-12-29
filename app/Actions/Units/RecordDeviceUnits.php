<?php

namespace App\Actions\Units;

use App\Models\Device;
use App\Models\DeviceFailover;
use App\Models\DeviceUnit;
use App\Services\Units\UnitReader;
use App\Services\Units\UnitReading;
use App\Services\Units\UnitRow;
use App\Services\Units\UnitsState;
use App\Support\EngineLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Read a device's units and keep them, with every change of the active one.
 *
 * A unit is remembered once seen, so one that drops out of the device's list is shown as missing
 * rather than forgotten. A read that fails changes nothing.
 */
class RecordDeviceUnits
{
    public function __construct(private UnitReader $reader) {}

    /** With discovery: find out whether the device has units at all. */
    public function detect(Device $device): void
    {
        $this->guarded($device, $device->units_kind ?? $this->reader->kindFor($device));
    }

    /** With the metrics poll: devices known to have units. */
    public function refresh(Device $device): void
    {
        $this->guarded($device, $device->units_kind);
    }

    private function guarded(Device $device, ?string $kind): void
    {
        if ($kind === null) {
            return;
        }
        try {
            $reading = $this->reader->read($device, $kind);
            if ($reading !== null) {
                $this->store($device, $reading, now());
            }
        } catch (\Throwable $e) {
            // Extra detail only: never let it fail the poll it rides on.
            EngineLog::warning('units: not recorded', ['device_id' => $device->id, 'error' => $e->getMessage()]);
        }
    }

    public function store(Device $device, UnitReading $reading, CarbonInterface $now): void
    {
        DB::transaction(function () use ($device, $reading, $now): void {
            // Discovery and the metrics poll can both be here.
            $row = Device::withoutGlobalScopes()->lockForUpdate()->find($device->id, ['id', 'active_unit_id', 'units_kind']);
            if ($row === null) {
                return;
            }
            $known = DeviceUnit::where('device_id', $device->id)->get()->keyBy('key');

            if ($reading->units === []) {
                if ($known->isNotEmpty()) {
                    DeviceUnit::where('device_id', $device->id)->delete();
                    DeviceFailover::where('device_id', $device->id)->delete();
                }
                $this->keep($device, ['units_kind' => null, 'units_mode' => null, 'units_at' => null, 'active_unit_id' => null, 'counters_unit' => null]);

                return;
            }
            if ($known->isEmpty() && count($reading->units) < 2) {
                return; // one box so far
            }

            $ids = [];
            foreach ($reading->units as $unit) {
                $ids[$unit->key] = $this->unit($device, $known->get($unit->key), $unit, $now);
            }
            foreach ($known->diffKeys($ids) as $gone) {
                $gone->fill(['state' => 'missing', 'role' => null, 'synced' => null, 'uptime_seconds' => null, 'down_since' => $gone->down_since ?? $now])->save();
            }

            $active = $ids[$reading->active ?? ''] ?? null;
            if ($active !== null && $row->active_unit_id !== null && $active !== $row->active_unit_id) {
                $this->failover($device, $row->active_unit_id, $active, $now);
            }
            $this->keep($device, [
                'units_kind' => $reading->kind,
                'units_mode' => $reading->mode,
                'units_at' => $now,
                'active_unit_id' => $active ?? $row->active_unit_id,
            ]);
            $this->settle($device, $now);
        });
    }

    private function unit(Device $device, ?DeviceUnit $known, UnitRow $row, CarbonInterface $now): int
    {
        $unit = $known ?? new DeviceUnit(['device_id' => $device->id, 'key' => $row->key]);
        $unit->fill(['position' => $row->position, 'name' => $row->name, 'serial' => $row->serial ?? $unit->serial, 'model' => $row->model ?? $unit->model]);
        if ($row->state !== 'unknown' || $known === null) {
            $unit->fill(['state' => $row->state, 'role' => $row->role, 'synced' => $row->synced, 'uptime_seconds' => $row->uptime]);
            if ($row->state === 'up') {
                $unit->seen_at = $now;
                // One that was down is back once it's in sync again, not while it's catching up.
                if ($row->synced !== false) {
                    $unit->down_since = null;
                }
            } elseif ($row->state !== 'unknown') {
                $unit->down_since ??= $now;
            }
        }
        $unit->save();

        if ($row->ports !== null) {
            $seen = $unit->ports()->pluck('seen_up_at', 'if_index');
            $unit->ports()->whereNotIn('if_index', array_keys($row->ports))->delete();
            $rows = [];
            foreach ($row->ports as $ifIndex => $p) {
                $rows[] = [
                    'device_unit_id' => $unit->id, 'if_index' => $ifIndex, 'name' => $p['name'], 'is_link' => $p['link'], 'up' => $p['up'],
                    'seen_up_at' => $seen->get($ifIndex) ?? ($p['up'] ? $now : null),
                ];
            }
            DB::table('device_unit_ports')->upsert($rows, ['device_unit_id', 'if_index'], ['name', 'is_link', 'up', 'seen_up_at']);
        }

        return $unit->id;
    }

    private function failover(Device $device, int $from, int $to, CarbonInterface $now): void
    {
        $last = DeviceFailover::where('device_id', $device->id)->orderByDesc('at')->orderByDesc('id')->first();
        $names = DeviceUnit::whereIntegerInRaw('id', [$from, $to])->pluck('name', 'id');
        DeviceFailover::create([
            'device_id' => $device->id,
            'from_unit_id' => $from,
            'to_unit_id' => $to,
            'origin_unit_id' => $last !== null && $last->to_unit_id === $from ? ($last->origin_unit_id ?? $from) : $from,
            'from_name' => $names[$from] ?? 'unknown',
            'to_name' => $names[$to] ?? 'unknown',
            'at' => $now,
        ]);
        EngineLog::info('units: active unit changed', ['device_id' => $device->id, 'device' => $device->name, 'from' => $names[$from] ?? null, 'to' => $names[$to] ?? null]);
    }

    /** Note which units are ready, and how long they all have been since the last failover. */
    private function settle(Device $device, CarbonInterface $now): void
    {
        $state = UnitsState::of($device);
        foreach ($state->units as $unit) {
            $ready = $unit->down_since === null && $state->notReady($unit) === [];
            if ($ready !== $unit->ready || $unit->ready_changed_at === null) {
                $unit->fill(['ready' => $ready, 'ready_changed_at' => $now])->save();
            }
        }
        if ($state->failover !== null && $state->units->every('ready', true)) {
            $since = $state->units->max('ready_changed_at')->max($state->failover->at);
            $healthy = (int) $since->diffInSeconds($now, true);
            if ($healthy > $state->failover->healthy_seconds) {
                $state->failover->update(['healthy_seconds' => $healthy]);
            }
        }
    }

    /** Onto the row and the model in hand, without saving whatever else the caller changed on it. */
    private function keep(Device $device, array $values): void
    {
        DB::table('devices')->where('id', $device->id)->update($values);
        $device->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }
}

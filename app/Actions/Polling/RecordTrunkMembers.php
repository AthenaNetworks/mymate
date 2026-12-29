<?php

namespace App\Actions\Polling;

use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Trunks\TrunkReader;
use App\Services\Trunks\TrunkTable;
use App\Support\EngineLog;
use Illuminate\Support\Collection;

/**
 * Store which ports belong to which trunk, after a discovery has saved the ports themselves.
 *
 * A complete list replaces what was stored. An incomplete one (see TrunkReader) can't tell "left
 * the trunk" from "is down", so a member it no longer mentions stays, until the device reports the
 * port in another trunk or in none. A failed read changes nothing. MLAG comes from the RouterOS API
 * only, so a read that fell back to SNMP leaves what's stored.
 */
class RecordTrunkMembers
{
    public function __construct(private TrunkReader $reader) {}

    public function __invoke(Device $device): void
    {
        try {
            $ports = NetworkInterface::where('device_id', $device->id)
                ->get(['id', 'if_index', 'name', 'oper_status', 'trunk_seen_up_at', 'is_aggregate', 'members_complete', 'aggregate_interface_id', 'mlag_id', 'mlag_peer_port'])
                ->keyBy('if_index');
            $table = $this->reader->read($device, $ports->map(fn (NetworkInterface $p) => $p->name)->all());
            if ($table !== null) {
                $this->store($ports, $table);
            }
        } catch (\Throwable $e) {
            // Extra detail only: never let it fail the discovery it rides on.
            EngineLog::warning('trunks: not recorded', ['device_id' => $device->id, 'error' => $e->getMessage()]);
        }
    }

    /** @param Collection<int, NetworkInterface> $ports by ifIndex */
    private function store(Collection $ports, TrunkTable $table): void
    {
        $trunkOf = [];
        foreach ($table->members as $trunk => $members) {
            foreach ($members as $port) {
                $trunkOf[$port] = $trunk;
            }
        }
        $byId = $ports->keyBy('id');

        foreach ($ports as $ifIndex => $port) {
            $isTrunk = isset($table->members[$ifIndex]);
            $trunk = $isTrunk ? null : ($trunkOf[$ifIndex] ?? null);

            if ($trunk === null && ! $isTrunk && $port->aggregate_interface_id !== null) {
                $was = $byId->get($port->aggregate_interface_id)?->if_index;
                $stillThere = $was !== null && isset($table->members[$was]);
                if ($stillThere && ! $table->complete[$was] && ! in_array($ifIndex, $table->loose, true)) {
                    $trunk = $was;
                }
            }

            $port->is_aggregate = $isTrunk;
            $port->members_complete = $isTrunk ? $table->complete[$ifIndex] : null;
            $port->aggregate_interface_id = $trunk === null ? null : $ports->get($trunk)?->id;
            if (! $isTrunk) {
                $port->mlag_id = null;
            } elseif ($table->mlagIds !== null) {
                $port->mlag_id = $table->mlagIds[$ifIndex] ?? null;
            }
            if ($table->mlagPeerPorts !== null) {
                $port->mlag_peer_port = in_array($ifIndex, $table->mlagPeerPorts, true);
            }
            if ($isTrunk && $port->trunk_seen_up_at === null && $port->oper_status === 'up') {
                $port->trunk_seen_up_at = now();
            }
            if ($port->isDirty()) {
                $port->save();
            }
        }
    }
}

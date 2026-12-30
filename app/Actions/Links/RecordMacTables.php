<?php

namespace App\Actions\Links;

use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Neighbors\NeighborTables;
use Illuminate\Support\Facades\DB;

/**
 * Store one device's bridge forwarding table and ARP cache (#106), replacing what it reported
 * last time. A forwarding entry on a port My Mate doesn't know is dropped: it can't be suggested.
 * SuggestHostLinks reads these across the whole fleet.
 *
 * A table that couldn't be read this pass (#121), or was skipped on a slow device, keeps last pass's rows instead of being emptied:
 * a timeout says nothing about what's plugged in. SuggestHostLinks only trusts recent rows, so
 * they stop counting once they're old.
 */
class RecordMacTables
{
    /** Keep a big core's tables from becoming one huge insert. */
    private const CHUNK = 1000;

    public function __invoke(Device $device, NeighborTables $tables): void
    {
        $now = now();
        $ifaces = NetworkInterface::where('device_id', $device->id)->get(['id', 'if_index', 'name']);
        $byIndex = $ifaces->pluck('id', 'if_index');
        $byName = $ifaces->groupBy(fn (NetworkInterface $i) => strtolower($i->name))
            ->filter(fn ($g) => $g->count() === 1)->map(fn ($g) => $g->first()->id);

        $fdb = [];
        foreach ($tables->fdb() as $e) {
            $id = $e['if_index'] !== null ? $byIndex->get($e['if_index']) : $byName->get(strtolower((string) $e['if_name']));
            if ($id !== null) {
                $fdb[$id.'|'.$e['mac']] = ['device_id' => $device->id, 'interface_id' => $id, 'mac' => $e['mac'], 'vlan' => $e['vlan'], 'seen_at' => $now];
            }
        }
        $arp = [];
        foreach ($tables->arp() as $ip => $mac) {
            $arp[] = ['device_id' => $device->id, 'ip' => $ip, 'mac' => $mac, 'seen_at' => $now];
        }

        $replace = array_filter([
            'fdb_entries' => $tables->notRead('fdb') ? null : array_values($fdb),
            'arp_entries' => $tables->notRead('arp') ? null : $arp,
        ], fn (?array $rows) => $rows !== null);

        DB::transaction(function () use ($device, $replace) {
            foreach ($replace as $table => $rows) {
                DB::table($table)->where('device_id', $device->id)->delete();
                foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }
        });
    }
}

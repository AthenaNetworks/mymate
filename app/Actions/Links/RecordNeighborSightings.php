<?php

namespace App\Actions\Links;

use App\Models\Device;
use App\Services\Neighbors\Neighbor;
use App\Services\Neighbors\NeighborTables;
use Illuminate\Support\Facades\DB;

/**
 * Keep one device's neighbours as history for the device page's Neighbors tab. Link suggestions
 * only hold the neighbours that are My Mate devices, and only while they're current; this keeps
 * every one the device reports (phones, cameras, unmanaged switches...) with when it was first and
 * last seen.
 *
 * A row is one neighbour on one of our ports, heard over one protocol: its identity is protocol +
 * our port + the far end + the far port. A neighbour that's still there just has its last seen
 * moved on; one that's re-patched to another port gets a new row and the old one stops moving, so
 * the move stays visible. Nothing is deleted because a read didn't report it - a read can fail or
 * come back short - only rows unseen for longer than `mymate.neighbors.history_days`.
 *
 * Also stamps the device with when its neighbour tables were last read in full, which is what the
 * tab's "current" means. A pass where LLDP or CDP couldn't be read (#121's neighbor_error says
 * which and why) leaves the stamp alone, so the neighbours it missed don't all look gone.
 */
class RecordNeighborSightings
{
    /**
     * @param  list<array{neighbor: Neighbor, interface_id: ?int, remote_device_id: ?int}>  $seen
     */
    public function __invoke(Device $device, array $seen, NeighborTables $tables): void
    {
        $now = now();

        $rows = [];
        foreach ($seen as $s) {
            $nb = $s['neighbor'];
            $identity = sha1(implode('|', [$nb->protocol, self::localKey($nb), self::remoteKey($nb)]));
            // The same neighbour twice in one read (a table listing it on two rows) is one row.
            $rows[$identity] = [
                'device_id' => $device->id,
                'identity' => $identity,
                'protocol' => $nb->protocol,
                'interface_id' => $s['interface_id'],
                'local_port' => self::cut(self::localLabel($nb), 255),
                'remote_chassis_id' => self::cut($nb->remoteChassis, 64),
                'remote_name' => self::cut($nb->remoteName, 255),
                'remote_ports' => $nb->remotePorts === [] ? null : json_encode(array_values($nb->remotePorts)),
                'remote_ip' => $nb->remoteIp,
                'remote_device_id' => $s['remote_device_id'],
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ];
        }

        if ($rows !== []) {
            // first_seen_at only goes in with a new row; everything else follows the latest read.
            DB::table('neighbor_sightings')->upsert(
                array_values($rows),
                ['device_id', 'identity'],
                ['protocol', 'interface_id', 'local_port', 'remote_chassis_id', 'remote_name', 'remote_ports', 'remote_ip', 'remote_device_id', 'last_seen_at'],
            );
        }

        $days = (int) config('mymate.neighbors.history_days', 30);
        if ($days > 0) {
            DB::table('neighbor_sightings')->where('device_id', $device->id)
                ->where('last_seen_at', '<', $now->copy()->subDays($days))->delete();
        }

        if (! $tables->readFailed('lldp') && ! $tables->readFailed('cdp')) {
            $device->forceFill(['neighbors_read_at' => $now])->save();
        }
    }

    /** Our port as reported: CDP's ifIndex, else LLDP / RouterOS's port name, else LLDP's port number. */
    private static function localKey(Neighbor $nb): string
    {
        return match (true) {
            $nb->localIfIndex !== null => "if:{$nb->localIfIndex}",
            ($nb->localPorts[0] ?? null) !== null => 'port:'.strtolower($nb->localPorts[0]),
            $nb->localPortNum !== null => "num:{$nb->localPortNum}",
            default => '',
        };
    }

    /** The far end (chassis id, else name, else address) and its port. */
    private static function remoteKey(Neighbor $nb): string
    {
        $who = $nb->remoteChassis ?? $nb->remoteName ?? $nb->remoteIp ?? '';

        return strtolower($who).'|'.strtolower($nb->remotePorts[0] ?? '');
    }

    /** What to call our port when it isn't matched to one of the device's interfaces. */
    private static function localLabel(Neighbor $nb): ?string
    {
        return $nb->localPorts[0]
            ?? ($nb->localIfIndex !== null ? "ifIndex {$nb->localIfIndex}" : null)
            ?? ($nb->localPortNum !== null ? "port {$nb->localPortNum}" : null);
    }

    private static function cut(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max);
    }
}

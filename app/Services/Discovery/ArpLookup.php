<?php

namespace App\Services\Discovery;

use Illuminate\Support\Facades\DB;

/**
 * The MAC a host's IP was last seen at in the routers' ARP caches (`arp_entries`, read on each
 * discovery pass), so a ping-only candidate can show more than its address. Only caches read by
 * devices in the same poll scope count: another agent's site can reuse the same private range.
 */
class ArpLookup
{
    /**
     * @param  list<string>  $ips
     * @return array<string, string> ip => MAC, for the IPs some cache knows (the newest entry wins)
     */
    public function macs(array $ips, ?int $agentId): array
    {
        if ($ips === []) {
            return [];
        }

        $rows = DB::table('arp_entries as a')
            ->join('devices as d', 'd.id', '=', 'a.device_id')
            ->whereIn('a.ip', $ips)
            ->when($agentId === null, fn ($q) => $q->whereNull('d.agent_id'), fn ($q) => $q->where('d.agent_id', $agentId))
            ->orderBy('a.seen_at')
            ->get(['a.ip', 'a.mac']);

        $out = [];
        foreach ($rows as $row) {
            $out[$row->ip] = $row->mac; // ordered oldest first, so the newest overwrites
        }

        return $out;
    }
}

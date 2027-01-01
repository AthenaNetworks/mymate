<?php

namespace App\Services\Topology;

use App\Actions\Topology\CheckTopology;
use App\Models\Device;
use App\Models\TopologyChange;
use Illuminate\Support\Collection;

/**
 * Finds accepted changes by what the Changes tab shows of them: the device's name, address or MAC, the
 * old and new places with their ports and addresses, and who made or undid the change. The same rules
 * as the page's own search (resources/js/features/topologies/lib/search.ts).
 */
class ChangeSearch
{
    private readonly string $text;

    public function __construct(string $text)
    {
        $this->text = mb_strtolower(trim($text));
    }

    /**
     * @param  list<int>  $ids  the devices whose changes to look through
     * @return Collection<int, TopologyChange> the matching rows
     */
    public function matches(array $ids, CheckTopology $check): Collection
    {
        $rows = TopologyChange::query()->with(['device:id,name,alias,mgmt_ip', 'user:id,name', 'undoneBy:id,name'])
            ->whereIn('device_id', $ids)->get(['id', 'batch', 'device_id', 'user_id', 'undone_by', 'changes']);
        $ends = $rows->flatMap(fn (TopologyChange $r) => $r->changes)->flatMap(fn (array $c) => [$c['before']['device']['id'] ?? null, $c['after']['device']['id'] ?? null]);
        $ips = Device::query()->whereIn('id', $ends->filter()->unique()->values())->pluck('mgmt_ip', 'id');
        $byMac = $this->byMac($rows->pluck('device_id')->unique()->values()->all(), $check);

        return $rows->filter(function (TopologyChange $r) use ($ips, $byMac): bool {
            $texts = [$r->device->alias ?: $r->device->name, $r->device->mgmt_ip, $r->user?->name, $r->undoneBy?->name];
            foreach ($r->changes as $c) {
                $own = $c['kind'] === 'link_add' || ($c['before']['own_port'] ?? null) !== ($c['after']['own_port'] ?? null);
                foreach (array_filter([$c['before'], $c['after']]) as $end) {
                    array_push($texts, self::place($end, $own), $ips[$end['device']['id'] ?? 0] ?? null);
                }
            }

            return isset($byMac[$r->device_id]) || array_any($texts, fn (?string $t) => $t !== null && str_contains(mb_strtolower($t), $this->text));
        })->values();
    }

    /**
     * The devices with this in their MAC, when it looks like one. That takes a check, so only then.
     *
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function byMac(array $ids, CheckTopology $check): array
    {
        $mac = self::macPart($this->text);
        if ($mac === null || $ids === []) {
            return [];
        }
        $has = array_filter($check->forDevices($ids)['devices'], fn (array $d) => array_any($d['macs'], fn (string $m) => str_contains(str_replace(':', '', $m), $mac)));

        return array_fill_keys(array_column($has, 'id'), true);
    }

    /** The hex digits of what could be (part of) a MAC, however it's written. Nothing for a name, a port or an IP. */
    public static function macPart(string $text): ?string
    {
        $isMac = preg_match('/^([0-9a-f]{2}[:-])+[0-9a-f]{0,2}$|^[0-9a-f]{4}\.[0-9a-f]{0,4}(\.[0-9a-f]{0,4})?$|^[0-9a-f]{6,12}$/', $text) === 1;

        return $isMac ? preg_replace('/[^0-9a-f]/', '', $text) : null;
    }

    /**
     * A place as the page writes it: "Bay 2 port 49 to eth0".
     *
     * @param  array<string, mixed>  $end
     */
    private static function place(array $end, bool $own): string
    {
        $port = fn (string $p) => preg_match('/^\d/', $p) === 1 ? "port {$p}" : $p;

        return ($end['device']['name'] ?? '').(($end['port'] ?? null) !== null ? ' '.$port($end['port']) : '').($own && ($end['own_port'] ?? null) !== null ? ' to '.$port($end['own_port']) : '');
    }
}

<?php

namespace App\Actions\Topology;

use App\Enums\PollMethod;
use App\Models\Device;
use App\Models\TopologyMark;
use App\Services\Topology\TopologyCheck;
use App\Support\SiteGroups;
use App\Support\Upstreams;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Runs the topology check (TopologyCheck) for a site, a map, everything below a device, or the
 * whole fleet, from tables discovery already keeps: fdb_entries, arp_entries and
 * neighbor_sightings. It polls nothing and changes nothing, except record() which counts reads.
 *
 * Devices are checked with the rest of their site, whatever was asked for: what's on a map is only
 * a part of the network that says where its devices are.
 */
class CheckTopology
{
    private ?SiteGroups $groups = null;

    private ?Upstreams $upstreams = null;

    /** @var ?array<string, list<int>> */
    private ?array $members = null;

    /** @var ?Collection<int, object> */
    private ?Collection $devices = null;

    /**
     * The check for the given devices, and nothing else in the answer.
     *
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    public function forDevices(array $ids): array
    {
        $want = array_flip($ids);

        return $this->combine($ids, fn (array $rows) => array_filter($rows, fn (array $r) => isset($want[$r['id']])));
    }

    /**
     * The check for a device and everything below it, by what's recorded or by what was found.
     *
     * @return array<string, mixed>
     */
    public function below(int $root): array
    {
        $children = [];
        foreach ($this->devices()->keys() as $id) {
            foreach ($this->upstreams()->of((int) $id) as $up) {
                $children[$up][] = (int) $id;
            }
        }
        $recorded = self::reach($root, $children);

        return $this->combine(array_keys($recorded), function (array $rows) use ($root, $recorded) {
            $found = [];
            foreach ($rows as $r) {
                if ($r['tree_parent_id'] !== null) {
                    $found[$r['tree_parent_id']][] = $r['id'];
                }
            }
            $keep = $recorded + self::reach($root, $found);

            return array_filter($rows, fn (array $r) => isset($keep[$r['id']]));
        });
    }

    /**
     * The other MACs on the port a device was found on, or null when it wasn't found.
     *
     * @return ?array<string, mixed>
     */
    public function portMacs(int $id): ?array
    {
        if (($key = $this->groups()->of($id)) === null) {
            return null;
        }
        $check = $this->group($key);
        $check->run();
        $out = $check->portMacs($id);

        return $out === null ? null : ['at' => $out['at'] !== null ? Carbon::parse($out['at'])->toIso8601String() : null] + $out;
    }

    /**
     * What's recorded and found for these devices, for the marks made on them.
     *
     * @param  list<int>  $ids
     * @return array<int, array{record: array<string, mixed>, found: ?array{key: string, text: string}, result: string}>
     */
    public function snapshots(array $ids): array
    {
        $out = $byGroup = [];
        foreach ($ids as $id) {
            if (($key = $this->groups()->of($id)) !== null) {
                $byGroup[$key][] = $id;
            }
        }
        foreach ($byGroup as $key => $list) {
            $check = $this->group((string) $key);
            $check->run();
            foreach ($list as $id) {
                $out[$id] = $check->snapshot($id);
            }
        }

        return array_filter($out);
    }

    /**
     * Every device's result, for the lists of sites and maps.
     *
     * @param  ?list<int>  $near  only for these devices and the rest of their sites
     * @return array<int, array{result: string, extra: int, read_at: ?string, parent: ?int, port: ?string}>
     */
    public function resultsByDevice(?array $near = null): array
    {
        $out = [];
        $keys = $near === null ? null : array_flip(array_filter(array_map(fn (int $id) => $this->groups()->of($id), $near), fn (?string $k) => $k !== null));
        foreach ($this->members() as $key => $ids) {
            if ($keys !== null && ! isset($keys[$key])) {
                continue;
            }
            $check = $this->group($key)->run();
            foreach ($check['devices'] as $r) {
                $extra = count(array_filter(array_column($r['recorded']['links'], 'extra')));
                $out[$r['id']] = [
                    'result' => $r['result'], 'extra' => $extra, 'read_at' => $check['read_to'],
                    // Its place in the tree, for Smokeshow's order (App\Support\SmokeTree).
                    'parent' => $r['tree_parent_id'],
                    'port' => $r['tree_parent_id'] !== null && $r['tree_parent_id'] === ($r['found']['device']['id'] ?? null) ? $r['found']['port'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * Check every group and count how many reads in a row put each device in the same place.
     * Reading the same tables twice counts once.
     *
     * @return array<int, array{result: string, extra: int, read_at: ?string, parent: ?int, port: ?string}> device => its result
     */
    public function record(): array
    {
        $start = now();
        $before = DB::table('topology_reads')->get()->keyBy('device_id');
        $rows = $lapsed = [];
        foreach (array_keys($this->members()) as $key) {
            $check = $this->group($key);
            $check->run();
            array_push($lapsed, ...$check->lapsed());
            foreach ($check->signatures() as $id => $s) {
                $was = $before[$id] ?? null;
                $same = $was !== null && $was->signature === $s['signature'];
                $newer = $was === null || Carbon::parse($s['at'])->gt(Carbon::parse($was->last_seen_at));
                if ($was !== null && ! $newer) {
                    continue;
                }
                $rows[] = [
                    'device_id' => $id,
                    'signature' => $s['signature'],
                    'reads' => $same ? min(1000, $was->reads + 1) : 1,
                    'first_seen_at' => $same ? $was->first_seen_at : $s['at'],
                    'last_seen_at' => $s['at'],
                ];
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('topology_reads')->upsert($chunk, ['device_id'], ['signature', 'reads', 'first_seen_at', 'last_seen_at']);
        }

        // Marks about something no longer recorded; not one made while this ran, on newer records than these.
        TopologyMark::query()->whereIn('device_id', $lapsed)->where('marked_at', '<', $start)->delete();

        return $this->resultsByDevice();
    }

    /** How old a MAC table may be and still count: as in SuggestHostLinks. */
    private static function since(): Carbon
    {
        $passes = 3 * (int) config('mymate.poll.discover_interval', 600);

        return now()->subSeconds(max(3600, $passes + max(0, (int) config('mymate.neighbors.slow_interval', 3600))));
    }

    /**
     * @param  list<int>  $ids  the devices whose groups to check
     * @param  callable(list<array<string, mixed>>): array<int, array<string, mixed>>  $filter
     * @return array<string, mixed>
     */
    private function combine(array $ids, callable $filter): array
    {
        $keys = [];
        foreach ($ids as $id) {
            if (($key = $this->groups()->of($id)) !== null) {
                $keys[$key] = true;
            }
        }
        $rows = [];
        $limits = [];
        $from = $to = null;
        foreach (array_keys($keys) as $key) {
            $check = $this->group((string) $key)->run();
            $kept = array_values($filter($check['devices']));
            $here = array_flip(array_column($kept, 'id'));
            // A limit about one switch only matters where that switch, or something on it, is shown.
            foreach ($check['limits'] as $l) {
                if ($l['device'] === null || isset($here[$l['device']['id']]) || in_array($l['device']['id'], array_column($kept, 'tree_parent_id'), true)) {
                    $limits[] = $l;
                }
            }
            array_push($rows, ...$kept);
            if ($check['read_from'] !== null) {
                $from = $from === null ? $check['read_from'] : min($from, $check['read_from']);
                $to = $to === null ? $check['read_to'] : max($to, $check['read_to']);
            }
        }

        $iso = fn (?string $t) => $t !== null ? Carbon::parse($t)->toIso8601String() : null;
        foreach ($rows as &$r) {
            $r['facts'] = $this->facts($r['id'], $iso);
            $r['evidence'] = array_map(fn (array $e) => [...$e, 'at' => $iso($e['at'])], $r['evidence']);
        }
        unset($r);
        $rows = $this->withMaps($rows);

        return ['devices' => $rows, 'limits' => $limits, 'counts' => TopologyCheck::tally(array_column($rows, 'result')), 'read_from' => $iso($from), 'read_to' => $iso($to)];
    }

    /**
     * The maps a device with an extra link is on: that's where the link can be deleted.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function withMaps(array $rows): array
    {
        $extra = array_filter($rows, fn (array $r) => in_array(true, array_column($r['recorded']['links'], 'extra'), true));
        $maps = $extra === [] ? collect() : DB::table('device_map_positions as p')->join('maps as m', 'm.id', '=', 'p.map_id')
            ->whereIn('p.device_id', array_column($extra, 'id'))->orderBy('m.name')->orderBy('m.id')->distinct()
            ->get(['p.device_id', 'm.id', 'm.name'])->groupBy('device_id');

        return array_map(fn (array $r) => $r + [
            'maps' => ($maps[$r['id']] ?? collect())->map(fn (object $m) => ['id' => $m->id, 'name' => $m->name])->values()->all(),
        ], $rows);
    }

    /**
     * What else My Mate knows about a device, for the diagram's hover card.
     *
     * @param  callable(?string): ?string  $iso
     * @return array<string, mixed>
     */
    private function facts(int $id, callable $iso): array
    {
        $d = $this->devices()[$id];

        return [
            'vendor' => $d->vendor,
            'model' => $d->model,
            'os_version' => $d->os_version,
            'rtt_ms' => $d->rtt_ms,
            'loss_pct' => $d->loss_pct,
            'cpu_pct' => $d->cpu_pct,
            'mem_used_pct' => $d->mem_used_pct,
            'temp_c' => $d->temp_c,
            'uptime_seconds' => $d->uptime_seconds,
            'uptime_at' => $iso($d->uptime_at),
            'last_change' => $iso($d->last_change),
            'paused_at' => $iso($d->paused_at),
        ];
    }

    private function group(string $key): TopologyCheck
    {
        $ids = $this->members()[$key] ?? [];
        $devices = [];
        foreach ($ids as $id) {
            $devices[$id] = $this->device($id, $key);
        }

        $links = DB::table('links')->where(fn ($q) => $q->whereIn('a_device_id', $ids)->orWhereIn('b_device_id', $ids))
            ->orderBy('id')->get(['id', 'a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id']);
        // Parents and link ends in other groups are named too, so they can be shown.
        $outside = $links->flatMap(fn ($l) => [$l->a_device_id, $l->b_device_id])
            ->merge(array_filter(array_map(fn (object $d) => $d->parent_id, $devices)))->unique();
        foreach ($outside as $id) {
            $id = (int) $id;
            if (! isset($devices[$id]) && isset($this->devices()[$id])) {
                $devices[$id] = $this->device($id, $this->groups()->of($id) ?? '');
            }
        }

        $since = self::since();
        $all = array_keys($devices);

        return new TopologyCheck(
            devices: $devices,
            group: $key,
            fdb: DB::table('fdb_entries')->whereIn('device_id', $ids)->where('seen_at', '>=', $since)->get(['device_id', 'interface_id', 'mac', 'seen_at']),
            arp: DB::table('arp_entries')->whereIn('device_id', $ids)->where('seen_at', '>=', $since)->get(['device_id', 'ip', 'mac']),
            ports: DB::table('interfaces')->whereIn('device_id', $all)->orderBy('if_index')->get(['id', 'device_id', 'if_index', 'name', 'description', 'oper_status', 'speed_mbps', 'bps_in', 'bps_out', 'is_aggregate', 'members_complete', 'aggregate_interface_id',
                'trunk_seen_up_at', 'mlag_id', 'mlag_peer_port'])->keyBy('id')->all(),
            links: $links,
            // Only what the latest read reported: an unplugged cable's row stays behind as history.
            neighbors: DB::table('neighbor_sightings as n')->join('devices as d', 'd.id', '=', 'n.device_id')
                ->whereIn('n.device_id', $ids)->whereNotNull('n.remote_device_id')->where('n.protocol', 'lldp')
                ->where('n.last_seen_at', '>=', $since)->whereColumn('n.last_seen_at', '>=', 'd.neighbors_read_at')
                ->orderBy('n.id')
                ->get(['n.device_id', 'n.interface_id', 'n.remote_device_id', 'n.remote_ports', 'n.last_seen_at as seen_at']),
            reads: DB::table('topology_reads')->whereIn('device_id', $ids)->get(['device_id', 'signature', 'reads'])->keyBy('device_id')->all(),
            marks: $this->marks($ids),
        );
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    private function marks(array $ids): array
    {
        return TopologyMark::query()->whereIn('device_id', $ids)->leftJoin('users as u', 'u.id', '=', 'topology_marks.user_id')
            ->get(['topology_marks.*', 'u.name as user_name'])
            ->mapWithKeys(fn (TopologyMark $m) => [$m->device_id => (object) [
                'kind' => $m->kind, 'note' => $m->note, 'place' => $m->place, 'snapshot' => $m->snapshot,
                'user' => $m->user_id !== null ? ['id' => $m->user_id, 'name' => $m->user_name] : null, 'at' => $m->marked_at->toIso8601String(),
            ]])->all();
    }

    private function device(int $id, string $group): object
    {
        $d = $this->devices()[$id];

        return (object) [
            'id' => $id,
            'name' => $d->alias ?: $d->name,
            'type' => (string) $d->device_type,
            'status' => (string) $d->status,
            'paused' => ! $d->monitored,
            'polled' => $d->agent_id !== null || $d->poll_method !== PollMethod::None->value,
            'ip' => $d->mgmt_ip,
            'parent_id' => $d->parent_device_id !== null ? (int) $d->parent_device_id : null,
            'chassis' => $d->lldp_chassis_id,
            'group' => $group,
        ];
    }

    /**
     * @param  array<int, list<int>>  $children
     * @return array<int, true> the root and everything below it
     */
    private static function reach(int $root, array $children): array
    {
        $seen = [$root => true];
        $queue = [$root];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($children[$queue[$i]] ?? [] as $c) {
                if (! isset($seen[$c])) {
                    $seen[$c] = true;
                    $queue[] = $c;
                }
            }
        }

        return $seen;
    }

    private function upstreams(): Upstreams
    {
        return $this->upstreams ??= Upstreams::build();
    }

    private function groups(): SiteGroups
    {
        return $this->groups ??= SiteGroups::build($this->upstreams());
    }

    /** @return array<string, list<int>> */
    private function members(): array
    {
        return $this->members ??= $this->groups()->members();
    }

    /** @return Collection<int, object> */
    private function devices(): Collection
    {
        return $this->devices ??= Device::withoutGlobalScopes()->toBase()
            ->get(['id', 'name', 'alias', 'mgmt_ip', 'device_type', 'status', 'monitored', 'poll_method', 'agent_id', 'parent_device_id', 'lldp_chassis_id',
                'vendor', 'model', 'os_version', 'rtt_ms', 'loss_pct', 'cpu_pct', 'mem_used_pct', 'temp_c', 'uptime_seconds', 'uptime_at', 'last_change', 'paused_at'])->keyBy('id');
    }
}

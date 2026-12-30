<?php

namespace App\Http\Controllers\Api;

use App\Actions\Topology\ChangeTopology;
use App\Actions\Topology\CheckTopology;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\TopologyChange;
use App\Models\User;
use App\Services\Topology\ChangeSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Accepting what the topology check found, and undoing it. The writes are admin-only
 * (RestrictWritesToAdmins); like the check itself, none of it is open to restricted operators.
 */
class TopologyChangeController extends Controller
{
    /** The newest batches shown. */
    private const BATCHES = 50;

    /** What was accepted for the devices of one site, one map, or a device and everything below it. */
    public function index(Request $request, CheckTopology $check, ChangeTopology $change): JsonResponse
    {
        $in = $request->validate([
            'site' => ['required_without_all:map,device', 'integer', 'exists:sites,id'],
            'map' => ['required_without_all:site,device', 'integer', 'exists:maps,id'],
            'device' => ['required_without_all:site,map', 'integer', 'exists:devices,id'],
            // A name, address, MAC or port, or who changed it. Looks through all batches, not only the newest.
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $ids = match (true) {
            isset($in['device']) => array_column($check->below((int) $in['device'])['devices'], 'id'),
            isset($in['map']) => DB::table('device_map_positions')->where('map_id', $in['map'])->distinct()->pluck('device_id')->all(),
            default => Device::query()->where('site_id', $in['site'])->pluck('id')->all(),
        };

        $search = trim((string) ($in['search'] ?? ''));
        $sizes = TopologyChange::query()->whereIn('device_id', $ids)->groupBy('batch')->orderByRaw('max(id) desc')->selectRaw('batch, count(*) as n')->pluck('n', 'batch');
        $matches = $search !== '' ? (new ChangeSearch($search))->matches($ids, $check) : null;
        $batches = $matches === null ? $sizes->keys() : $sizes->keys()->intersect($matches->pluck('batch'))->values();
        $rows = TopologyChange::query()->with(['device:id,name,alias,device_type,mgmt_ip', 'user:id,name', 'undoneBy:id,name'])
            ->whereIn('batch', $batches->take(self::BATCHES))->whereIn('device_id', $ids)
            ->when($matches !== null, fn ($q) => $q->whereIn('id', $matches->pluck('id')))->orderBy('id')->get();
        $blocked = $change->blocked($rows);
        $who = fn (?User $u) => $u !== null ? ['id' => $u->id, 'name' => $u->name] : null;
        $byBatch = $rows->groupBy('batch');
        // The names are as they were when it was accepted; the addresses are today's, to reach the device by.
        $ends = $rows->flatMap(fn (TopologyChange $c) => $c->changes)->flatMap(fn (array $x) => [$x['before']['device']['id'] ?? null, $x['after']['device']['id'] ?? null]);
        $ips = Device::query()->whereIn('id', $ends->filter()->unique()->values())->pluck('mgmt_ip', 'id');
        $end = function (?array $e) use ($ips): ?array {
            if (isset($e['device'])) {
                $e['device']['mgmt_ip'] = $ips[$e['device']['id']] ?? null;
            }

            return $e;
        };

        return response()->json([
            'data' => $batches->take(self::BATCHES)->map(fn (string $b) => [
                'batch' => $b,
                'user' => $who($byBatch[$b]->first()->user),
                'at' => $byBatch[$b]->first()->created_at->toIso8601String(),
                'device_count' => $sizes[$b],
                'devices' => $byBatch[$b]->map(fn (TopologyChange $c) => [
                    'id' => $c->id,
                    'device' => ChangeTopology::ref($c->device),
                    'changes' => array_map(fn (array $x) => ['key' => $x['key'], 'kind' => $x['kind'], 'link_id' => $x['link_id'], 'before' => $end($x['before']), 'after' => $end($x['after'])], $c->changes),
                    'undone' => $c->undone_at !== null ? ['at' => $c->undone_at->toIso8601String(), 'user' => $who($c->undoneBy)] : null,
                    'blocked' => $blocked[$c->id] ?? null,
                ])->values(),
            ])->values(),
            'meta' => ['more' => $batches->count() > self::BATCHES, 'batches' => $sizes->count(), 'matched' => $matches === null ? null : ['devices' => $matches->count(), 'batches' => $batches->count()]],
        ]);
    }

    public function preview(Request $request, ChangeTopology $change): JsonResponse
    {
        return response()->json(['data' => $change->preview($this->items($request))]);
    }

    public function store(Request $request, ChangeTopology $change): JsonResponse
    {
        return response()->json(['data' => $change->accept($this->items($request), $request->user())]);
    }

    public function undo(Request $request, ChangeTopology $change): JsonResponse
    {
        $ids = $request->validate([
            'changes' => ['required', 'array', 'min:1', 'max:1000'],
            'changes.*' => ['integer', 'distinct'],
        ])['changes'];

        return response()->json(['data' => $change->undo(array_map(intval(...), $ids), $request->user())]);
    }

    /** @return list<array{device: int, token: string, keys?: list<string>, host?: ?int}> */
    private function items(Request $request): array
    {
        $items = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.device' => ['required', 'integer', 'distinct'],
            // From the check: what the operator was looking at.
            'items.*.token' => ['required', 'string', 'max:64'],
            // Which of the device's changes; all of them when left out.
            'items.*.keys' => ['sometimes', 'array', 'min:1', 'max:50'],
            'items.*.keys.*' => ['string', 'max:40'],
            // The host or cluster a virtual machine runs on.
            'items.*.host' => ['sometimes', 'nullable', 'integer'],
        ])['items'];

        return array_map(fn (array $i) => ['device' => (int) $i['device']] + $i, array_values($items));
    }
}

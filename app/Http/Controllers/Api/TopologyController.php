<?php

namespace App\Http\Controllers\Api;

use App\Actions\Topology\CheckTopology;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Map;
use App\Models\Site;
use App\Services\Topology\TopologyCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The Topologies page: how well the recorded parents and links match what the network reports.
 * Read-only. Not open to restricted operators (RestrictedAccess): a check names devices from the
 * whole site, not only the ones on their maps.
 */
class TopologyController extends Controller
{
    /** The scheduled check leaves every device's result here for the lists. Renamed when their shape changes. */
    public const CACHE_KEY = 'topology:results:3';

    public const CACHE_SECONDS = 1500;

    /** Every site, or every map, with how many of its devices got each result, and their extra links. */
    public function index(Request $request, CheckTopology $check): JsonResponse
    {
        $by = $request->validate(['by' => ['sometimes', 'in:sites,maps']])['by'] ?? 'sites';
        $results = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $check->resultsByDevice());

        if ($by === 'maps') {
            $names = Map::query()->orderBy('name')->pluck('name', 'id');
            $pairs = DB::table('device_map_positions')->get(['map_id as list_id', 'device_id']);
        } else {
            $names = Site::query()->orderBy('name')->pluck('name', 'id');
            $pairs = Device::query()->toBase()->whereNotNull('site_id')->get(['site_id as list_id', 'id as device_id']);
        }
        $idsOf = $pairs->groupBy('list_id');

        $rows = $names->map(function (string $name, int $id) use ($idsOf, $results) {
            $counts = array_fill_keys([TopologyCheck::TOP, TopologyCheck::VERIFIED, TopologyCheck::WRONG, TopologyCheck::INCOMPLETE, TopologyCheck::UNVERIFIED], 0);
            $extra = 0;
            $readAt = null;
            foreach ($idsOf[$id] ?? [] as $p) {
                if (($r = $results[$p->device_id] ?? null) !== null) {
                    $counts[$r['result']]++;
                    $extra += $r['extra'];
                    $readAt = max($readAt, $r['read_at']);
                }
            }

            return [
                'id' => $id,
                'name' => $name,
                'device_count' => count($idsOf[$id] ?? []),
                'counts' => $counts,
                'extra_links' => $extra,
                'read_at' => $readAt !== null ? Carbon::parse($readAt)->toIso8601String() : null,
            ];
        });

        return response()->json(['data' => $rows->values()]);
    }

    /** The check for one site, one map, or a device and everything below it. */
    public function show(Request $request, CheckTopology $check): JsonResponse
    {
        $in = $request->validate([
            'site' => ['required_without_all:map,device', 'integer', 'exists:sites,id'],
            'map' => ['required_without_all:site,device', 'integer', 'exists:maps,id'],
            'device' => ['required_without_all:site,map', 'integer', 'exists:devices,id'],
            // The wider checks this one was narrowed from, outermost first: "site.3,device.41".
            'trail' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:/^(site|map|device)\.\d{1,18}(,(site|map|device)\.\d{1,18}){0,9}$/'],
        ]);
        $trail = $this->trail($in['trail'] ?? null);

        if (isset($in['device'])) {
            $device = Device::query()->findOrFail($in['device']);

            return response()->json(['data' => ['name' => $device->alias ?: $device->name, 'trail' => $trail] + $check->below($device->id)]);
        }
        if (isset($in['map'])) {
            $name = Map::query()->findOrFail($in['map'])->name;
            $ids = DB::table('device_map_positions')->where('map_id', $in['map'])->distinct()->pluck('device_id');
        } else {
            $name = Site::query()->findOrFail($in['site'])->name;
            $ids = Device::query()->where('site_id', $in['site'])->pluck('id');
        }

        return response()->json(['data' => ['name' => $name, 'trail' => $trail] + $check->forDevices($ids->map(fn ($id) => (int) $id)->all())]);
    }

    /** Whose the other MACs are on the port a device was found on. */
    public function portMacs(int $device, CheckTopology $check): JsonResponse
    {
        return response()->json(['data' => $check->portMacs(Device::query()->findOrFail($device)->id)]);
    }

    /**
     * The trail's steps with their names. One that has been deleted is left out.
     *
     * @return list<array{kind: string, id: int, name: string}>
     */
    private function trail(?string $trail): array
    {
        $out = [];
        foreach ($trail ? explode(',', $trail) : [] as $step) {
            [$kind, $id] = explode('.', $step);
            $at = match ($kind) {
                'site' => Site::query()->find((int) $id),
                'map' => Map::query()->find((int) $id),
                default => Device::query()->find((int) $id),
            };
            if ($at !== null) {
                $out[] = ['kind' => $kind, 'id' => (int) $id, 'name' => $at instanceof Device ? ($at->alias ?: $at->name) : $at->name];
            }
        }

        return $out;
    }
}

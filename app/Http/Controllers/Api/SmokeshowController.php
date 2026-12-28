<?php

namespace App\Http\Controllers\Api;

use App\Actions\History\GetGroupPingHistory;
use App\Actions\History\HistoryTiers;
use App\Enums\DeviceType;
use App\Http\Controllers\Controller;
use App\Http\Resources\DeviceSummaryResource;
use App\Models\Device;
use App\Models\Map;
use App\Models\Site;
use App\Models\SiteKind;
use App\Support\DeviceScope;
use App\Support\SmokeTree;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Smokeshow's menu, and the devices of what's picked in it with their place in the topology.
 *
 * Every read goes through Device and Map, whose visibility scopes keep a restricted operator to
 * their own maps' devices. They get no sites: a site's name and counts cover devices beyond those.
 */
class SmokeshowController extends Controller
{
    private const QUICK = ['worst', 'worst-infrastructure', 'worst-routers', 'worst-access', 'worst-other', 'internet', 'routers'];

    /** What each "Worst right now" list ranks. `worst` is every device, and `worst-other` what's not infrastructure. */
    private const WORST_OF = [
        'worst-infrastructure' => [DeviceType::Internet, DeviceType::Router, DeviceType::Switch, DeviceType::Ap],
        'worst-routers' => [DeviceType::Internet, DeviceType::Router],
        'worst-access' => [DeviceType::Switch, DeviceType::Ap],
    ];

    /** "Worst right now": how many devices, and over how many minutes. */
    private const WORST = 30;

    private const WORST_MINUTES = 30;

    private const FOUND = 20;

    /** GET /api/smokeshow/menu - maps, sites by kind and quick views, with how many devices have graphs. */
    public function menu(): JsonResponse
    {
        $devices = $this->pinged()->toBase()->get(['id', 'site_id', 'device_type', 'status', 'monitored'])->keyBy('id');
        $isDown = fn (object $d) => $d->status === 'down' && Device::countsAsLive((bool) $d->monitored);
        $count = fn (iterable $rows) => ['count' => collect($rows)->count(), 'down' => collect($rows)->filter($isDown)->count()];
        $type = fn (DeviceType $t) => $devices->where('device_type', $t->value)->count();

        $onMap = DB::table('device_map_positions')->distinct()->get(['map_id', 'device_id'])->groupBy('map_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => $devices[$r->device_id] ?? null)->filter()->values());
        $maps = Map::query()->orderBy('position')->orderBy('name')->get(['id', 'name', 'parent_map_id']);
        // A map of maps stands for the devices on the maps under it, as opening it does.
        $under = $maps->groupBy('parent_map_id');
        $all = function (int $id, array $seen = []) use (&$all, $under, $onMap) {
            $rows = $onMap[$id] ?? collect();
            foreach (isset($seen[$id]) ? [] : $under[$id] ?? [] as $child) {
                $rows = $rows->concat($all($child->id, $seen + [$id => true]));
            }

            return $rows->unique('id');
        };
        $maps = $maps->map(fn (Map $m) => [$m, $all($m->id)])->filter(fn (array $m) => $m[1]->isNotEmpty())
            ->map(fn (array $m) => ['id' => $m[0]->id, 'name' => $m[0]->name, 'parent_map_id' => $m[0]->parent_map_id]
                + $count(isset($onMap[$m[0]->id]) ? $onMap[$m[0]->id] : $m[1]));

        $sites = [];
        if (Visibility::restrictedUser() === null) {
            $labels = SiteKind::query()->orderBy('sort')->orderBy('label')->pluck('label', 'key');
            $order = array_flip($labels->keys()->all());
            $atSite = $devices->whereNotNull('site_id')->groupBy('site_id');
            $sites = Site::query()->orderBy('name')->get(['id', 'name', 'kind'])->filter(fn (Site $s) => isset($atSite[$s->id]))
                ->groupBy(fn (Site $s) => (string) $s->kind)
                ->sortBy(fn ($_, string $kind) => $order[$kind] ?? PHP_INT_MAX)
                ->map(fn ($group, string $kind) => [
                    'key' => $kind,
                    'label' => $labels[$kind] ?? $kind,
                    'sites' => $group->map(fn (Site $s) => ['id' => $s->id, 'name' => $s->name] + $count($atSite[$s->id]))->values(),
                ])->values();
        }

        return response()->json(['data' => [
            'quick' => ['worst' => null, 'internet' => $type(DeviceType::Internet), 'routers' => $type(DeviceType::Router)],
            'maps' => $maps->values(),
            'kinds' => $sites,
        ]]);
    }

    /**
     * GET /api/smokeshow/devices?site=|map=|device=|quick=|scope= - its devices, each with the
     * nearest one above it that's also in the list (`tree_parent_id`) and the port it's on there.
     */
    public function devices(Request $request): JsonResponse
    {
        $of = ['site', 'map', 'device', 'quick', 'scope'];
        $rules = fn (string $key, array $more) => [$key => ['required_without_all:'.implode(',', array_diff($of, [$key])), ...$more]];
        $in = $request->validate(
            $rules('site', ['integer']) + $rules('map', ['integer']) + $rules('device', ['integer'])
            + $rules('quick', [Rule::in(self::QUICK)]) + $rules('scope', ['string', 'json', 'max:20000']),
        );

        $tree = SmokeTree::build();
        $query = $this->pinged();
        $name = null;
        $rank = null;
        if (isset($in['site'])) {
            abort_if(Visibility::restrictedUser() !== null, 403, 'Your account is limited to the maps you have been granted.');
            $name = Site::query()->findOrFail($in['site'])->name;
            $query->where('site_id', $in['site']);
        } elseif (isset($in['map'])) {
            $map = Map::query()->withCount('positions')->findOrFail($in['map']);
            $name = $map->name;
            // A map of maps has no devices of its own, so it's the ones on the maps under it.
            $scope = ['type' => 'combination', 'include' => ['map_ids' => [$map->id], 'submaps' => $map->positions_count === 0]];
            $query->whereIntegerInRaw('devices.id', DeviceScope::resolve($scope) ?? []);
        } elseif (isset($in['device'])) {
            $name = Device::query()->findOrFail($in['device'])->name;
            $all = Device::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $query->whereIntegerInRaw('devices.id', $tree->below((int) $in['device'], $all));
        } elseif (isset($in['quick'])) {
            if (str_starts_with($in['quick'], 'worst')) {
                $rank = $this->worst($in['quick']);
                $query->whereIntegerInRaw('devices.id', $rank);
            } else {
                $query->where('device_type', $in['quick'] === 'internet' ? DeviceType::Internet : DeviceType::Router);
            }
        } else {
            // A saved filter shows all it matches, as its editor counts them.
            $query = Device::query();
            $scope = json_decode($in['scope'], true);
            $ids = DeviceScope::resolve(DeviceScope::normalize(is_array($scope) ? $scope : null));
            if ($ids !== null) {
                $query->whereIntegerInRaw('devices.id', $ids);
            }
        }

        $devices = $query->with('parent:id,name')->orderBy('name')->orderBy('id')->get();
        if ($rank !== null) {
            $at = array_flip($rank);
            $devices = $devices->sortBy(fn (Device $d) => $at[$d->id])->values();
        }
        $parents = $tree->within($devices->pluck('id')->all());

        return response()->json(['data' => [
            'name' => $name,
            'devices' => $devices->map(fn (Device $d) => (new DeviceSummaryResource($d))->resolve($request) + [
                'tree_parent_id' => $parents[$d->id],
                'tree_port' => $parents[$d->id] !== null && $parents[$d->id] === $tree->parentOf($d->id) ? $tree->portOf($d->id) : null,
            ]),
        ]]);
    }

    /** GET /api/smokeshow/search?q= - devices by name or address, with the site to open them in. */
    public function search(Request $request): JsonResponse
    {
        $q = trim($request->validate(['q' => ['required', 'string', 'max:200']])['q']);
        $like = '%'.addcslashes($q, '\\%_').'%';
        $rows = $this->pinged()->where(fn (Builder $w) => $w->where('name', 'ilike', $like)->orWhere('mgmt_ip', 'ilike', $like))
            ->with('site:id,name')->orderBy('name')->orderBy('id')->limit(self::FOUND + 1)->get();
        $sites = Visibility::restrictedUser() === null;

        return response()->json(['data' => $rows->take(self::FOUND)->map(fn (Device $d) => [
            'id' => $d->id,
            'name' => $d->name,
            'device_type' => $d->device_type?->value ?? 'unknown',
            'site' => $sites && $d->site ? ['id' => $d->site->id, 'name' => $d->site->name] : null,
        ])->values(), 'meta' => ['more' => $rows->count() > self::FOUND]]);
    }

    /** GET /api/smokeshow/group-history?ids=1,2,3&from=&to=&points= - alike devices as one graph. */
    public function groupHistory(Request $request, GetGroupPingHistory $get, HistoryTiers $tiers): JsonResponse
    {
        $in = $request->validate([
            'ids' => ['required', 'string', 'max:4000', 'regex:/^\d{1,18}(,\d{1,18})*$/'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
            'points' => ['sometimes', 'integer', 'min:10', 'max:2000'],
        ]);
        // Samples are stored in app time, so bring the browser's times onto it.
        $at = fn (string $v) => Carbon::parse($v)->setTimezone(config('app.timezone'));
        $from = $at($in['from'])->max(now()->subDays($tiers->maxDays() + 1));
        $to = $at($in['to']);
        abort_if($to->lessThanOrEqualTo($from), 422, 'That is further back than history is kept.');

        $ids = Device::query()->whereIntegerInRaw('id', explode(',', $in['ids']))->orderBy('id')->pluck('id')->all();
        abort_if($ids === [], 404);

        return response()->json(['data' => $get($ids, $from, $to, isset($in['points']) ? (int) $in['points'] : null)]);
    }

    /** Devices that are pinged, or were until they were paused. */
    private function pinged(): Builder
    {
        return Device::query()->whereNotNull('mgmt_ip')->where('mgmt_ip', '!=', '');
    }

    /**
     * A list's devices losing the most packets over the last half hour, then the slowest. One that's
     * fully down is left out: it has nothing to draw, and it's already on the Outages page.
     *
     * @return list<int>
     */
    private function worst(string $list): array
    {
        $of = $this->pinged();
        if (isset(self::WORST_OF[$list])) {
            $of->whereIn('device_type', self::WORST_OF[$list]);
        } elseif ($list === 'worst-other') {
            $of->where(fn (Builder $w) => $w->whereNotIn('device_type', self::WORST_OF['worst-infrastructure'])->orWhereNull('device_type'));
        }
        $live = $of->toBase()->get(['id', 'monitored'])->filter(fn ($d) => Device::countsAsLive((bool) $d->monitored))->pluck('id')->flip();

        return DB::table('ping_samples')->where('ts', '>=', now()->subMinutes(self::WORST_MINUTES)->format('Y-m-d H:i:s'))
            ->groupBy('device_id')->havingRaw('count(rtt_ms) > 0')
            ->orderByRaw('avg(loss_pct) DESC NULLS LAST, avg(rtt_ms) DESC, device_id')
            ->pluck('device_id')->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => isset($live[$id]))->take(self::WORST)->values()->all();
    }
}

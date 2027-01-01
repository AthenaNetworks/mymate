<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Map;
use App\Support\PlaceMenu;
use App\Support\ViewPlace;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The picker on the Availability and Outages pages: what there is to look at (ViewPlace).
 *
 * Counts are of every device this viewer can see, monitored or not. The routes are named under
 * `outages.`, as the pages they serve.
 */
class PlaceController extends Controller
{
    private const FOUND = 5;

    private const FOUND_MAX = 200;

    /** Names listed for a device's "With everything below it". */
    private const BELOW = 3;

    /** GET /api/places - everything, sites (null for a restricted operator) and maps, with how many devices. */
    public function index(): JsonResponse
    {
        $devices = Device::query()->toBase()->get(PlaceMenu::COLUMNS)->keyBy('id');
        $menu = new PlaceMenu($devices);

        return response()->json(['data' => [
            'everything' => $menu->count($devices),
            'sites' => $menu->sites(),
            'maps' => $menu->maps(),
        ]]);
    }

    /** GET /api/places/search?q=&limit= - devices by name, alias or address, with how many match. */
    public function search(Request $request): JsonResponse
    {
        $v = $request->validate(['q' => ['required', 'string', 'max:100'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::FOUND_MAX]]);
        $like = '%'.addcslashes(trim($v['q']), '\\%_').'%';
        $query = Device::query()->where(fn (Builder $w) => $w->where('name', 'ilike', $like)->orWhere('alias', 'ilike', $like)->orWhere('mgmt_ip', 'ilike', $like));
        $total = (clone $query)->count();
        $rows = $query->orderByRaw("lower(coalesce(nullif(alias, ''), name))")->orderBy('id')->limit((int) ($v['limit'] ?? self::FOUND))->get();

        return response()->json(['data' => $rows->map(fn (Device $d) => self::device($d))->all(), 'meta' => ['total' => $total]]);
    }

    /**
     * GET /api/places/show?view=device:34 - what a link names, for the picker and the page's title.
     * A device also says what's below it, and the site and maps it's on.
     */
    public function show(Request $request): JsonResponse
    {
        $request->validate(['view' => ['required']]);
        $place = ViewPlace::fromRequest($request) ?? abort(422);
        $data = $place->toArray();
        if ($place->model instanceof Device) {
            $d = $place->model;
            $ids = array_slice(ViewPlace::find($place->key())->deviceIds(), 1);
            $names = Device::query()->whereIntegerInRaw('id', array_slice($ids, 0, self::BELOW))->get()->keyBy('id');
            $site = Visibility::restrictedUser() === null ? $d->site : null;
            $data['device'] = self::device($d) + [
                'below' => count($ids),
                'below_names' => array_values(array_filter(array_map(fn (int $id) => isset($names[$id]) ? self::shown($names[$id]) : null, array_slice($ids, 0, self::BELOW)))),
                'site' => $site ? ['id' => $site->id, 'name' => $site->name] : null,
                'maps' => Map::query()->whereIn('id', $d->mapPositions()->pluck('map_id'))->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Map $m) => ['id' => $m->id, 'name' => $m->name])->all(),
            ];
        }

        return response()->json(['data' => $data]);
    }

    /** @return array<string, mixed> */
    private static function device(Device $d): array
    {
        return [
            'id' => $d->id,
            'name' => self::shown($d),
            'device_type' => $d->device_type?->value ?? 'unknown',
            'mgmt_ip' => $d->mgmt_ip,
            'down' => PlaceMenu::isDown($d),
        ];
    }

    private static function shown(Device $d): string
    {
        return trim((string) $d->alias) !== '' ? trim((string) $d->alias) : (string) $d->name;
    }
}

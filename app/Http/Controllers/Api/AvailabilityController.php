<?php

namespace App\Http\Controllers\Api;

use App\Actions\Availability\GetAvailability;
use App\Actions\Maps\GetMapAvailability;
use App\Http\Controllers\Controller;
use App\Http\Requests\ScopeRules;
use App\Models\Device;
use App\Models\Map;
use App\Support\DeviceEventRange;
use App\Support\DeviceScope;
use App\Support\ViewPlace;
use App\Support\Visibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Availability page: every map's or site's uptime at once (GetAvailability), or one place's
 * devices (ViewPlace).
 *
 *  - GET /api/availability?range=7d&list=maps|sites&scope={...}: the page's figures and lanes.
 *  - GET /api/availability/report?view=site:12&range=7d&scope={...}: one site, map or device, as the
 *    map availability report. A map takes `submaps`, a device `only`.
 *  - GET /api/availability/preview?scope={...}: how many devices a filter matches, of those this
 *    viewer can see, for the filter dialog's "Matches N devices" line. With `view`, of those there.
 *
 * `scope` is the alert include / except shape as JSON (ScopeRules::fromQuery). Both routes are
 * named under `outages.`, so a restricted operator needs the Outages grant, and everything is read
 * through the Device and Map visibility scopes, so a filter can only narrow what they already see.
 */
class AvailabilityController extends Controller
{
    /** Names shown with the match count. */
    private const SAMPLE = 8;

    public function index(Request $request, GetAvailability $get): JsonResponse
    {
        $v = $request->validate([
            'range' => ['sometimes', 'string', Rule::in(array_keys(DeviceEventRange::RANGES))],
            'list' => ['sometimes', 'string', Rule::in(['maps', 'sites'])],
        ]);
        $sites = ($v['list'] ?? 'maps') === 'sites';
        // A site's name and figures cover devices beyond a restricted operator's maps.
        abort_if($sites && Visibility::restrictedUser() !== null, 403, 'Your account is limited to the maps you have been granted.');

        return response()->json(['data' => $get($v['range'] ?? DeviceEventRange::DEFAULT, ScopeRules::fromQuery($request), null, $sites)]);
    }

    public function report(Request $request, GetMapAvailability $get): JsonResponse
    {
        $v = $request->validate([
            'view' => ['required'],
            'range' => ['sometimes', 'string', Rule::in(array_keys(DeviceEventRange::RANGES))],
            'submaps' => ['sometimes', 'boolean'],
        ]);
        $range = $v['range'] ?? DeviceEventRange::DEFAULT;
        $place = ViewPlace::fromRequest($request) ?? abort(422);
        $scope = ScopeRules::fromQuery($request);
        $data = $place->model instanceof Map
            ? $get($place->model, $range, (bool) ($v['submaps'] ?? true), null, $scope)
            : $get->forDevices(DeviceScope::filter($place->deviceIds(), $scope), $range);

        return response()->json(['data' => ['place' => $place->toArray()] + $data]);
    }

    public function preview(Request $request): JsonResponse
    {
        $submaps = (bool) ($request->validate(['submaps' => ['sometimes', 'boolean']])['submaps'] ?? true);
        $visible = ViewPlace::fromRequest($request)?->deviceIds($submaps)
            ?? Device::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $scope = ScopeRules::fromQuery($request);
        $ids = DeviceScope::filter($visible, $scope);

        return response()->json(['data' => [
            'all' => $scope === null,
            'count' => count($ids),
            'total' => count($visible),
            'sample' => Device::query()->whereIntegerInRaw('id', $ids)->orderBy('name')->limit(self::SAMPLE)->get(['id', 'name'])
                ->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->name])->all(),
        ]]);
    }
}

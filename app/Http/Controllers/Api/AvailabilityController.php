<?php

namespace App\Http\Controllers\Api;

use App\Actions\Availability\GetAvailability;
use App\Http\Controllers\Controller;
use App\Http\Requests\ScopeRules;
use App\Models\Device;
use App\Support\DeviceEventRange;
use App\Support\DeviceScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Availability page: every map's uptime at once (GetAvailability).
 *
 *  - GET /api/availability?range=7d&scope={...}: the page's figures and lanes.
 *  - GET /api/availability/preview?scope={...}: how many devices a filter matches, of those this
 *    viewer can see, for the filter dialog's "Matches N devices" line.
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
        ]);

        return response()->json(['data' => $get($v['range'] ?? DeviceEventRange::DEFAULT, ScopeRules::fromQuery($request))]);
    }

    public function preview(Request $request): JsonResponse
    {
        $visible = Device::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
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

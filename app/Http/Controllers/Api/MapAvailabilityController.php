<?php

namespace App\Http\Controllers\Api;

use App\Actions\Maps\GetMapAvailability;
use App\Http\Controllers\Controller;
use App\Http\Requests\ScopeRules;
use App\Models\Map;
use App\Support\DeviceEventRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /api/maps/{map}/availability?range=7d&submaps=0 - the availability report for a map's
 * devices (GetMapAvailability). An optional `scope` (the alert include / except shape, as JSON)
 * narrows the devices: the Availability page sends its device filter when it opens a map.
 *
 * It shows the same outage data as the Outages page, so the route is named under `outages.`: a
 * restricted operator needs the Outages grant (RestrictedPermissions) as well as the map. {map}
 * binds through the Map visibility scope, so a map they haven't been granted 404s, and the devices
 * are read through the Device scope.
 */
class MapAvailabilityController extends Controller
{
    public function __invoke(Request $request, Map $map, GetMapAvailability $get): JsonResponse
    {
        $v = $request->validate([
            'range' => ['sometimes', 'string', Rule::in(array_keys(DeviceEventRange::RANGES))],
            'submaps' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $get($map, $v['range'] ?? DeviceEventRange::DEFAULT, $request->boolean('submaps'), null, ScopeRules::fromQuery($request))]);
    }
}

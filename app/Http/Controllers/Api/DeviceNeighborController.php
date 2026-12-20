<?php

namespace App\Http\Controllers\Api;

use App\Actions\Links\GetDeviceNeighbors;
use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/devices/{device}/neighbors - the device page's Neighbors tab: the device's LLDP / CDP /
 * MNDP neighbours (with history under `?history=1`), the MACs its ports have learned, its ARP
 * cache, and when its tables were last read.
 *
 * Not for restricted operators (RestrictedAccess denies `devices.neighbors`): it names devices,
 * addresses and MACs well beyond the maps they were granted.
 */
class DeviceNeighborController extends Controller
{
    public function show(Request $request, Device $device, GetDeviceNeighbors $get): JsonResponse
    {
        return response()->json(['data' => $get($device, $request->boolean('history'))]);
    }
}

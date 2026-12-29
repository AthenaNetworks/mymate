<?php

namespace App\Http\Controllers\Api;

use App\Actions\Units\GetDeviceUnits;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceUnit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The boxes behind a device that is several: a firewall pair, or switch chassis run as one. */
class DeviceUnitController extends Controller
{
    /** GET /api/devices/{device}/units - `data` is null for a device that is one box. */
    public function index(Device $device, GetDeviceUnits $units): JsonResponse
    {
        return response()->json(['data' => $units($device)]);
    }

    /**
     * DELETE /api/devices/{device}/units/{unit} - forget a unit that was taken out or replaced, which
     * would otherwise be missing for good. One the device still lists comes straight back, so only a
     * missing one can go.
     */
    public function destroy(Device $device, DeviceUnit $unit): Response
    {
        abort_unless($unit->device_id === $device->id, 404);
        abort_unless($unit->state === 'missing', 422, 'Only a unit the device no longer lists can be removed.');
        $unit->delete();

        return response()->noContent();
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PausedDeviceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Whether paused devices show on the Geo page and on shared wallboards. Admin-only (the `admin` route group). */
class PausedDeviceSettingController extends Controller
{
    public function show(PausedDeviceSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->all()]);
    }

    public function update(Request $request, PausedDeviceSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'geo_map' => ['sometimes', 'boolean'],
            'wallboards' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $settings->update($data)]);
    }
}

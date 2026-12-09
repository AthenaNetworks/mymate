<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\MapTilesSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings > Geo map > Map tiles: the default look of the Geo map tiles for everyone (auto, light
 * or dark), over MYMATE_MAP_TILES. Admin-only (the route sits in the `admin` group). A null
 * `tiles` goes back to the environment default.
 */
class MapTilesSettingController extends Controller
{
    public function show(MapTilesSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->view()]);
    }

    public function update(Request $request, MapTilesSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'tiles' => ['present', 'nullable', 'string', Rule::in(MapTilesSettings::MODES)],
        ]);

        $settings->set($data['tiles']);

        return response()->json(['data' => $settings->view()]);
    }
}

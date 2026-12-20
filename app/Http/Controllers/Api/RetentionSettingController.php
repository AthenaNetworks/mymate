<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\RetentionSettings;
use Illuminate\Http\JsonResponse;

/**
 * Outage and alert event retention, for read-only rows in Settings > Engine. They're set by
 * environment variable only (no PUT), so they can't be changed casually from the app.
 */
class RetentionSettingController extends Controller
{
    public function show(RetentionSettings $retention): JsonResponse
    {
        return response()->json(['data' => $retention->rows()]);
    }
}

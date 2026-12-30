<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PollingLoad;
use Illuminate\Http\JsonResponse;

/**
 * Read-only polling load for Settings > Engine (admin): worker limits and live queue figures,
 * the shard spread and recent batch times. See PollingLoad.
 */
class PollingLoadController extends Controller
{
    public function __invoke(PollingLoad $load): JsonResponse
    {
        return response()->json(['data' => $load->report()]);
    }
}

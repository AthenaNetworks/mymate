<?php

namespace App\Http\Controllers\Api;

use App\Actions\Alerts\SiteHealth;
use App\Http\Controllers\Controller;
use App\Support\Visibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Site health's "slow to answer" list: devices slower than the rest of their site that the
 * site_health condition didn't alert on, either because nothing around them was slow too (their own
 * reply delay, most likely) or because the site's WAN was full. Kept from the condition's last run
 * (every minute while a site_health policy is enabled); empty when none is.
 */
class SiteHealthController extends Controller
{
    public function slow(): JsonResponse
    {
        $cached = Cache::get(SiteHealth::SLOW_CACHE_KEY);
        $devices = is_array($cached) ? ($cached['devices'] ?? []) : [];

        // A restricted operator sees only their own devices.
        if ($user = Visibility::restrictedUser()) {
            $visible = array_flip($user->visibleDeviceIds());
            $devices = array_values(array_filter($devices, fn (array $d) => isset($visible[$d['device_id']])));
        }

        return response()->json(['data' => [
            'at' => is_array($cached) ? ($cached['at'] ?? null) : null,
            'devices' => $devices,
        ]]);
    }
}

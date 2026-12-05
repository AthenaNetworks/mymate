<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\SiteLink;
use App\Support\DeviceGeo;
use App\Support\Settings;
use App\Support\SiteLinkLiveness;
use App\Support\Visibility;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Geo-overlay support (GitHub #11): the tile/map config the SPA needs, and a server-side
 * geocoder proxy (address -> lat/lng) so the browser never talks to a third party directly.
 */
class GeoController extends Controller
{
    /** Tile URL + attribution for the Leaflet overlay; geo is disabled when tile_url is empty. */
    public function config(Settings $settings): JsonResponse
    {
        $tileUrl = (string) config('mymate.map.tile_url', '');

        return response()->json(['data' => [
            'enabled' => $tileUrl !== '',
            'tile_url' => $tileUrl,
            'attribution' => (string) config('mymate.map.tile_attribution', ''),
            'geocoder_enabled' => (string) config('mymate.map.geocoder_url', '') !== '',
            // The Geo page's backup refresh of its device feed, in seconds; 0 = off (live updates only).
            'geo_refresh_seconds' => $settings->getInt('geomap.refresh_interval', 180),
            // How long the Geo page's status pulse lasts (ms); 0 = pulses off for everyone.
            'geo_pulse_ms' => self::pulseMs(),
            // The closest the Geo page zooms by itself (search, cluster clicks, coordinates).
            'geo_auto_zoom_max' => max(10, min(19, (int) config('mymate.geomap.auto_zoom_max', 16))),
        ]]);
    }

    /** MYMATE_GEOMAP_ALERT_PULSE_MS, kept to 300-6000 ms so a typo can't make it invisible or endless; 0 = off. */
    private static function pulseMs(): int
    {
        $ms = (int) config('mymate.geomap.alert_pulse_ms', 2100);

        return $ms <= 0 ? 0 : max(300, min(6000, $ms));
    }

    /**
     * Compact placed-device feed for the geo map. Just what the map draws - id, name, status,
     * site, effective coordinates, and how long a down device has been down - so the map doesn't
     * have to pull the full multi-megabyte device resource just to plot dots and colour sites.
     *
     * Coordinates come from DeviceGeo, the same resolver the device resource uses (own pin, else
     * the site's, else the uplink chain) - the fleet is hydrated slim (the handful of columns
     * below) so resolving in one place stays affordable at large fleet sizes. Every device is
     * loaded so uplink inheritance can pass through unmonitored/unplaced parents, but only
     * monitored, placed devices are emitted (a paused device isn't on the live map).
     *
     * `down_since` is the still-open outage's `started_at` (the precise "went down" moment; a
     * device's `last_change` is overwritten on recovery too, so it can't answer this). Joined from
     * open outages grouped per device, so a racing poller that briefly leaves two open outages
     * can't emit the device twice. MIN() picks the earliest start, which is the honest answer for
     * how long the thing has actually been dark.
     *
     * A restricted operator (GitHub #28) gets only the devices they can see, but positions are
     * resolved over the whole fleet: a customer device on their map often takes its position from
     * an uplink on a map they can't see, and dropping that uplink would silently drop the device
     * off their Geo map. The hidden uplink lends its coordinates and is never emitted.
     */
    public function devices(Request $request): JsonResponse
    {
        // Plain rows, not models: this reads the whole fleet, and 25k hydrated devices cost about
        // 270 MB (GitHub #22). Unscoped on purpose so uplink inheritance sees every device; what a
        // restricted operator may see is filtered on the way out.
        $restricted = Visibility::restrictedUser();
        $visible = $restricted !== null ? array_flip($restricted->visibleDeviceIds()) : null;

        $rows = Device::withoutGlobalScope('visibility')
            ->leftJoinSub(
                DB::table('outages')->whereNull('ended_at')
                    ->selectRaw('device_id, MIN(started_at) AS down_since')->groupBy('device_id'),
                'open', 'open.device_id', '=', 'devices.id',
            )
            ->toBase()
            ->get(['devices.id', 'devices.name', 'devices.alias', 'devices.mgmt_ip', 'devices.device_type', 'devices.status', 'devices.monitored', 'devices.site_id',
                'devices.parent_device_id', 'devices.latitude', 'devices.longitude', 'open.down_since']);

        $sites = DB::table('sites')->whereNotNull('latitude')->whereNotNull('longitude')
            ->get(['id', 'latitude', 'longitude'])
            ->mapWithKeys(fn ($s) => [(int) $s->id => [(float) $s->latitude, (float) $s->longitude]])
            ->all();

        $nodes = [];
        foreach ($rows as $r) {
            $nodes[(int) $r->id] = [$r->latitude, $r->longitude, $r->site_id !== null ? (int) $r->site_id : null,
                $r->parent_device_id !== null ? (int) $r->parent_device_id : null];
        }
        $geo = DeviceGeo::resolveAll($nodes, $sites);

        $out = [];
        foreach ($rows as $r) {
            [$lat, $lng] = $geo[(int) $r->id];
            if ($lat === null || ! Device::countsAsLive((bool) $r->monitored)
                || ($visible !== null && ! isset($visible[(int) $r->id]))) {
                continue;
            }
            $out[] = [
                'id' => (int) $r->id,
                'name' => $r->name,
                'alias' => $r->alias,
                // The cluster menu lists and sorts a cluster's devices by address, and the
                // device menu copies it, without a request per device.
                'mgmt_ip' => $r->mgmt_ip,
                'status' => $r->status,
                // For the Geo page's filter by type; a device never classified counts as unknown.
                'device_type' => $r->device_type ?? 'unknown',
                'site_id' => $r->site_id !== null ? (int) $r->site_id : null,
                'lat' => $lat,
                'lng' => $lng,
                'down_since' => $r->down_since !== null ? Carbon::parse($r->down_since)->toIso8601String() : null,
            ];
        }

        return response()->json(['data' => $out, 'meta' => ['movable' => $this->movable($request, $out)]]);
    }

    /**
     * Which of these pins the caller may drag (GitHub #122): true for all of them, false for none, or
     * the ids allowed by the map-limited roles giving them `devices.location`.
     *
     * @param  list<array<string, mixed>>  $out
     * @return bool|list<int>
     */
    private function movable(Request $request, array $out): bool|array
    {
        $user = $request->user();
        $maps = $user->permissionMapIds('devices.location');
        if ($maps === null) {
            return true;
        }
        if ($maps === []) {
            return false;
        }

        $onMaps = array_flip(DB::table('device_map_positions')->whereIn('map_id', $maps)->pluck('device_id')->map(fn ($id) => (int) $id)->all());

        return array_values(array_filter(array_column($out, 'id'), fn (int $id) => isset($onMaps[$id])));
    }

    /**
     * Site-to-site backhaul links as coordinate pairs, for the geo map, with their binding and
     * live state (GitHub #94). Only links whose sites are both placed are returned; the map colours
     * an edge from `state`/`util` as it does for device links.
     *
     * A restricted operator (GitHub #28) gets only the links whose two sites each hold at least
     * one device they can see, so the rest of the backbone isn't revealed. Of those, the bound
     * interfaces and live numbers are only filled in when they can see the device at every bound
     * end; otherwise those fields are null. The bound devices are loaded without the visibility
     * scope so a hidden end still counts towards the state, but nothing from it is returned.
     */
    public function backhauls(): JsonResponse
    {
        $restricted = Visibility::restrictedUser();
        // The Device visibility scope narrows this to the operator's own devices.
        $sites = $restricted !== null
            ? Device::query()->whereNotNull('site_id')->distinct()->pluck('site_id')->all()
            : null;
        $visible = $restricted !== null ? array_flip($restricted->visibleDeviceIds()) : null;

        $rows = SiteLink::query()
            ->with(SiteLink::livenessRelations())
            ->when($sites !== null, fn ($q) => $q->whereIn('site_a_id', $sites)->whereIn('site_b_id', $sites))
            ->get()
            ->filter(fn (SiteLink $l): bool => $l->siteA?->isPlaced() && $l->siteB?->isPlaced())
            ->map(function (SiteLink $l) use ($visible): array {
                $row = [
                    'id' => $l->id,
                    'media_type' => $l->media_type,
                    'role' => $l->role,
                    'a' => [$l->siteA->longitude, $l->siteA->latitude],
                    'b' => [$l->siteB->longitude, $l->siteB->latitude],
                    'binding_source' => $l->binding_source,
                    'a_interface_id' => $l->a_interface_id,
                    'b_interface_id' => $l->b_interface_id,
                ] + SiteLinkLiveness::evaluate($l);

                return $visible === null || $l->endsVisibleTo($visible) ? $row : SiteLinkLiveness::withheld($row);
            })
            ->values();

        return response()->json(['data' => $rows]);
    }

    /** Geocode an address to coordinates via the configured provider (proxied + best-effort). */
    public function geocode(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $url = (string) config('mymate.map.geocoder_url', '');
        if ($q === '' || $url === '') {
            return response()->json(['data' => null]);
        }

        try {
            // Fixed, trusted host (like the update check) - a valid User-Agent is required by
            // Nominatim's policy. Any failure just yields "no result", never an error.
            $res = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'my-mate-geocoder'])
                ->acceptJson()
                ->get($url, ['q' => $q, 'format' => 'json', 'limit' => 1]);

            $hit = $res->successful() ? ($res->json()[0] ?? null) : null;
            if ($hit === null || ! isset($hit['lat'], $hit['lon'])) {
                return response()->json(['data' => null]);
            }

            return response()->json(['data' => [
                'lat' => (float) $hit['lat'],
                'lng' => (float) $hit['lon'],
                'label' => (string) ($hit['display_name'] ?? $q),
            ]]);
        } catch (\Throwable) {
            return response()->json(['data' => null]);
        }
    }
}

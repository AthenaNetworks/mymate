<?php

namespace App\Http\Controllers\Api;

use App\Enums\DeviceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Site\StoreSiteRequest;
use App\Http\Requests\Site\UpdateSiteRequest;
use App\Http\Resources\SiteResource;
use App\Models\Device;
use App\Models\Site;
use App\Models\Subnet;
use App\Support\SiteGroups;
use App\Support\Upstreams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Sites: the physical locations gear lives at. Read is open to any operator; writes are
 * gated to admins by the global RestrictWritesToAdmins middleware.
 *
 * The index carries a device count and a down-count per site so the geo map can size and
 * colour a whole tower from one payload, without pulling every device down with it.
 */
class SiteController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        // A paused device's "down" is a leftover from before it was paused, so it's counted apart, not as
        // down. A demo install pauses its devices on purpose: there nothing counts as paused.
        $pausing = ! Device::countsAsLive(false);
        $sites = Site::query()
            ->withCount('devices')
            ->withCount(['devices as devices_down_count' => fn ($q) => $q->where('status', 'down')->when($pausing, fn ($q) => $q->where('monitored', true))])
            ->when($pausing, fn ($q) => $q->withCount(['devices as devices_paused_count' => fn ($q) => $q->where('monitored', false)]))
            ->orderBy('name')
            ->get();

        // For the Sites page: the address blocks each site's devices are in, and how they got
        // there (by hand, a suggestion, the CSV import, nearest site). One pass over the devices.
        $blocks = [];
        $sources = [];
        foreach (Device::query()->whereNotNull('site_id')->toBase()->get(['site_id', 'mgmt_ip', 'site_source']) as $d) {
            if (($b = SiteGroups::block((string) $d->mgmt_ip, 'auto')) !== null) {
                $blocks[$d->site_id][$b] = ($blocks[$d->site_id][$b] ?? 0) + 1;
            }
            $src = $d->site_source ?? 'unknown';
            $sources[$d->site_id][$src] = ($sources[$d->site_id][$src] ?? 0) + 1;
        }
        // ...and the discovery ranges that put new devices at each site.
        $ranges = Subnet::query()->whereNotNull('site_id')->orderBy('cidr')->get(['id', 'cidr', 'label', 'site_id'])->groupBy('site_id');
        foreach ($sites as $site) {
            $site->setAttribute('range_summary', ($ranges[$site->id] ?? collect())->map(fn (Subnet $s) => ['id' => $s->id, 'cidr' => $s->cidr, 'label' => $s->label])->values()->all());
            $b = $blocks[$site->id] ?? [];
            arsort($b);
            $site->setAttribute('block_summary', array_map(fn (string $k) => $k.'.x', array_slice(array_keys($b), 0, 3)));
            $site->setAttribute('source_summary', (object) ($sources[$site->id] ?? []));
        }

        return SiteResource::collection($sites);
    }

    public function store(StoreSiteRequest $request): SiteResource
    {
        $site = Site::create($request->validated());

        return (new SiteResource($site))->additional(['created' => true]);
    }

    public function show(Site $site): SiteResource
    {
        return new SiteResource($site->loadCount('devices'));
    }

    public function update(UpdateSiteRequest $request, Site $site): SiteResource
    {
        $site->update($request->validated());

        return new SiteResource($site->loadCount('devices'));
    }

    /** Give several sites one kind, from the Sites list's selection. */
    public function setKind(Request $request): JsonResponse
    {
        $data = $request->validate([
            'site_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'site_ids.*' => ['integer'],
            'kind' => ['required', 'string', Rule::exists('site_kinds', 'key')],
        ]);
        $n = Site::query()->whereIn('id', $data['site_ids'])->update(['kind' => $data['kind'], 'updated_at' => now()]);

        return response()->json(['data' => ['updated' => $n]]);
    }

    /**
     * Devices at no site, for the Sites page. Each carries the grouping Site health puts it in
     * (behind a router, an address block, or leaning towards a site it isn't at yet) and the maps
     * it's on. Devices taken off a site by hand come too, flagged manual, so the page can show
     * them on request. Admin only, like the suggestions: it lists the whole fleet.
     */
    public function unsited(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $devices = Device::query()->whereNull('site_id')->where('device_type', '!=', DeviceType::Internet->value)
            ->orderBy('name')->get(['id', 'name', 'alias', 'mgmt_ip', 'device_type', 'status', 'monitored', 'paused_at', 'site_source']);
        $maps = [];
        foreach (DB::table('device_map_positions as p')->join('maps as m', 'm.id', '=', 'p.map_id')
            ->join('devices as d', 'd.id', '=', 'p.device_id')->whereNull('d.site_id')
            ->orderBy('m.name')->get(['p.device_id', 'm.id', 'm.name']) as $row) {
            $maps[$row->device_id][] = ['id' => (int) $row->id, 'name' => (string) $row->name];
        }
        $groups = SiteGroups::build(Upstreams::build(), 'auto');

        return response()->json(['data' => $devices->map(function (Device $d) use ($groups, $maps) {
            $key = $groups->of($d->id);
            $kind = $key !== null ? explode(':', $key, 2)[0] : null;

            return $this->deviceRow($d) + [
                'manual' => $d->site_source === 'manual',
                'group' => $key === null ? null : [
                    'key' => $key,
                    'kind' => $kind, // router | block | site
                    'label' => $groups->label($key),
                    // How a device leans towards a site: behind something there, or its block mostly is.
                    'via' => $groups->sourceOf($d->id),
                    'site_id' => $kind === 'site' ? (int) substr($key, 5) : null,
                ],
                'block' => ($b = SiteGroups::block((string) $d->mgmt_ip, 'auto')) !== null ? $b.'.x' : null,
                'maps' => $maps[$d->id] ?? [],
            ];
        })]);
    }

    /** The devices at a site, compact, for its page. Restricted operators see only their own. */
    public function devices(Site $site): JsonResponse
    {
        return response()->json(['data' => Device::query()->where('site_id', $site->id)->orderBy('name')
            ->get(['id', 'name', 'alias', 'mgmt_ip', 'device_type', 'status', 'monitored', 'paused_at', 'site_source'])
            ->map(fn (Device $d) => $this->deviceRow($d))]);
    }

    /**
     * Put devices at this site by hand. They're marked manual, so a CSV import, the nearest-site
     * pass or a suggestion never moves them again.
     */
    public function addDevices(Request $request, Site $site): JsonResponse
    {
        $ids = $request->validate(['device_ids' => ['required', 'array', 'min:1', 'max:2000'], 'device_ids.*' => ['integer']])['device_ids'];
        $n = Device::query()->whereIn('id', $ids)->update(['site_id' => $site->id, 'site_source' => 'manual']);

        return response()->json(['data' => ['assigned' => $n]]);
    }

    /**
     * Take devices off this site by hand. They keep site_source manual with no site, which is how
     * "this device is at no site" is remembered: nothing automatic puts them back.
     */
    public function removeDevices(Request $request, Site $site): JsonResponse
    {
        $ids = $request->validate(['device_ids' => ['required', 'array', 'min:1', 'max:2000'], 'device_ids.*' => ['integer']])['device_ids'];
        $n = Device::query()->whereIn('id', $ids)->where('site_id', $site->id)->update(['site_id' => null, 'site_source' => 'manual']);

        return response()->json(['data' => ['removed' => $n]]);
    }

    /**
     * Devices to add to a site: by search (name, alias or address), everything behind a device
     * (topology, the device included), or an IPv4 range. At most 200, each with the site it's at
     * now and the grouping Site health puts it in.
     */
    public function candidates(Request $request, Site $site): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'behind' => ['nullable', 'integer'],
            'cidr' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,3}){3}\/(8|9|[12]\d|3[0-2])$/'],
        ]);
        $query = Device::query()->with('site:id,name')->orderBy('name')
            ->where('device_type', '!=', 'internet');
        $up = null;
        if (! empty($data['behind'])) {
            $up = Upstreams::build();
            $behind = (int) $data['behind'];
            $ids = [$behind];
            foreach (Device::query()->pluck('id') as $id) {
                if (in_array($behind, $up->ancestors((int) $id), true)) {
                    $ids[] = (int) $id;
                }
            }
            $query->whereIn('id', $ids);
        } elseif (! empty($data['cidr'])) {
            [$net, $len] = explode('/', $data['cidr']);
            $mask = -1 << (32 - (int) $len);
            $base = ip2long($net) & $mask;
            $ids = Device::query()->toBase()->get(['id', 'mgmt_ip'])
                ->filter(fn ($d) => ($ip = ip2long((string) $d->mgmt_ip)) !== false && ($ip & $mask) === $base)
                ->pluck('id');
            $query->whereIn('id', $ids);
        } elseif (trim((string) ($data['q'] ?? '')) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($data['q'])).'%';
            $query->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('alias', 'ilike', $like)->orWhere('mgmt_ip', 'ilike', $like));
        } else {
            return response()->json(['data' => [], 'meta' => ['total' => 0]]);
        }
        $total = (clone $query)->count();
        $devices = $query->limit(200)->get(['id', 'name', 'alias', 'mgmt_ip', 'device_type', 'status', 'site_id', 'site_source']);
        $groups = SiteGroups::build($up ?? Upstreams::build(), 'auto');

        return response()->json([
            'data' => $devices->map(function (Device $d) use ($groups, $site) {
                $key = $groups->of($d->id);

                return $this->deviceRow($d) + [
                    'site' => $d->site ? ['id' => $d->site->id, 'name' => $d->site->name] : null,
                    'here' => $d->site_id === $site->id,
                    'grouping' => $key !== null && ! str_starts_with($key, 'site:') ? $groups->label($key) : null,
                ];
            }),
            'meta' => ['total' => $total],
        ]);
    }

    /** @return array<string, mixed> */
    private function deviceRow(Device $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'alias' => $d->alias,
            'mgmt_ip' => $d->mgmt_ip,
            'device_type' => $d->device_type?->value ?? $d->device_type,
            'status' => $d->status?->value ?? $d->status,
            'paused' => $d->displaysAsPaused(),
            'paused_at' => $d->paused_at?->toIso8601String(),
            'site_source' => $d->site_source,
        ];
    }

    /**
     * Deleting a site nulls its devices' site_id (FK nullOnDelete) rather than removing them -
     * losing a tower record must never take the gear monitoring with it.
     */
    public function destroy(Site $site): Response
    {
        $site->delete();

        return response()->noContent();
    }
}

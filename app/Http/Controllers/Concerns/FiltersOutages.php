<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\DeviceType;
use App\Http\Requests\ScopeRules;
use App\Models\Device;
use App\Models\Outage;
use App\Support\DeviceScope;
use App\Support\MapTree;
use App\Support\OutageWindow;
use App\Support\ViewPlace;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Outages page's filters, shared by the controllers that answer it (OutageController for the
 * list and charts, OutageInsightController for the tiles, By device, Incidents and CSV), so every
 * view of the page counts the same outages. See OutageController for what each filter does.
 */
trait FiltersOutages
{
    /** long_down: an outage must have started at least this long ago to count as long-term down. */
    private const LONG_DOWN_AFTER = 86400;

    /**
     * The scopes resolved so far in this request (applyScope()).
     *
     * @var array<string, array{ids: array<int>|null, except: array<int>|null}>
     */
    private array $scopeParts = [];

    /**
     * The places resolved so far, by what was asked for (place()), and their devices.
     *
     * @var array<string, ViewPlace>
     */
    private array $places = [];

    /** @var array<string, list<int>> */
    private array $placeIds = [];

    /**
     * Validate the request and add its device filter (`scope`, as JSON in the query) as `scope`.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        $v = $request->validate($rules);
        $v['scope'] = ScopeRules::fromQuery($request);

        return $v;
    }

    /**
     * Narrow a query to the devices a scope covers, on $column (a device id). The scope is resolved
     * once per request; an "everything except" scope filters by the short list it leaves out.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  array<string, mixed>|null  $scope
     */
    private function applyScope(Builder $query, ?array $scope, string $column): void
    {
        if ($scope === null) {
            return;
        }
        $key = (string) json_encode($scope);
        ['ids' => $ids, 'except' => $except] = $this->scopeParts[$key] ??= DeviceScope::resolveParts($scope);
        if ($except !== null) {
            if ($except !== []) {
                $query->whereIntegerNotInRaw($column, $except);
            }
        } elseif ($ids !== null) {
            $query->whereIntegerInRaw($column, $ids);
        }
    }

    /**
     * What the page is looking at (`view`, `only`), resolved once per request: its device ids, or
     * null for everything. `submaps` belongs to `map_id` when that's sent too (a lane picked inside
     * a map), so it only narrows a `view=map:` on its own.
     *
     * @param  array<string, mixed>  $v
     * @return list<int>|null
     */
    private function placeDevices(array $v): ?array
    {
        $place = $this->place($v);
        if ($place === null) {
            return null;
        }
        $submaps = isset($v['map_id']) || (bool) ($v['submaps'] ?? true);

        return $this->placeIds[$place->key().'|'.(int) $place->only.(int) $submaps.'|'.auth()->id()] ??= $place->deviceIds($submaps);
    }

    /** @param  array<string, mixed>  $v */
    private function place(array $v): ?ViewPlace
    {
        if (empty($v['view'])) {
            return null;
        }
        $only = (bool) ($v['only'] ?? false);

        return $this->places[$v['view'].'|'.(int) $only.'|'.auth()->id()] ??= ViewPlace::find($v['view'], $only);
    }

    /**
     * Every device the page's place, map, device-type and scope filters let in (whether or not it had an
     * outage), through the Device visibility scope.
     *
     * @param  array<string, mixed>  $v
     * @return list<int>
     */
    private function candidateDevices(array $v): array
    {
        $query = Device::query();
        $here = $this->placeDevices($v);
        if ($here !== null) {
            $query->whereIntegerInRaw('id', $here);
        }
        if (isset($v['map_id'])) {
            $mapIds = $this->mapAndDescendants((int) $v['map_id'], (bool) ($v['submaps'] ?? true));
            $query->whereHas('mapPositions', fn (Builder $p) => $p->whereIn('map_id', $mapIds));
        }
        if (! empty($v['device_types'])) {
            $query->whereIn('device_type', array_values(array_unique($v['device_types'])));
        }
        $this->applyScope($query, $v['scope'] ?? null, 'id');
        // Long-term down devices hidden: out of the lanes' sizes too. Shown alone: only them.
        $longDown = $v['long_down'] ?? null;
        if ($longDown !== null && isset($v['range'])) {
            $ids = $this->longDownDevices(['long_down' => 'only'] + $v);
            $longDown === 'only' ? $query->whereIn('id', $ids) : $query->whereNotIn('id', $ids);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<string, list<mixed>> */
    private function filterRules(): array
    {
        return [
            ...ViewPlace::rules(),
            'state' => ['sometimes', 'nullable', 'string'],
            'map_id' => ['sometimes', 'integer'],
            'submaps' => ['sometimes', 'boolean'],
            'device_types' => ['sometimes', 'array'],
            'device_types.*' => ['string', Rule::enum(DeviceType::class)],
            'min_duration' => ['sometimes', 'integer', 'min:0', 'max:86400'],
            'range' => ['sometimes', 'string', Rule::in(array_keys(OutageWindow::RANGES))],
            'tz' => ['sometimes', 'string', 'max:64'],
            'long_down' => ['sometimes', 'nullable', 'string', Rule::in(['hide', 'only'])],
            'long_down_after' => ['sometimes', 'integer', 'min:0', 'max:7776000'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * The outage query with every filter the list and the histogram share.
     *
     * @param  array<string, mixed>  $v
     * @return Builder<Outage>
     */
    private function filtered(array $v): Builder
    {
        $query = Outage::query();

        if (Visibility::restrictedUser()) {
            $query->whereHas('device');
        }

        $state = $v['state'] ?? null;
        if ($state === 'open') {
            // Still down: a paused device's open outage stopped counting at the pause.
            $query->whereNull('ended_at');
            if (! Device::countsAsLive(false)) {
                $query->whereHas('device', fn (Builder $d) => $d->where('monitored', true));
            }
        } elseif ($state === 'closed') {
            $query->whereNotNull('ended_at');
        }

        $here = $this->placeDevices($v);
        if ($here !== null) {
            $query->whereIntegerInRaw('device_id', $here);
        }

        if (isset($v['map_id'])) {
            $mapIds = $this->mapAndDescendants((int) $v['map_id'], (bool) ($v['submaps'] ?? true));
            $query->whereHas('device.mapPositions', fn (Builder $p) => $p->whereIn('map_id', $mapIds));
        }

        if (! empty($v['device_types'])) {
            $query->whereHas('device', fn (Builder $d) => $d->whereIn('device_type', array_values(array_unique($v['device_types']))));
        }

        $this->applyScope($query, $v['scope'] ?? null, 'device_id');

        // Search: the device's name, alias or management address, or the outage's cause.
        $search = trim((string) ($v['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
            $query->where(fn (Builder $q) => $q->whereRaw('lower(cause) like ?', [$like])
                ->orWhereHas('device', fn (Builder $d) => $d->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw("lower(coalesce(alias, '')) like ?", [$like])
                    ->orWhereRaw("coalesce(mgmt_ip, '') like ?", [$like])));
        }

        $minDuration = (int) ($v['min_duration'] ?? 0);
        if ($minDuration > 0) {
            // Ongoing outages always show - they haven't had the chance to be short yet.
            $query->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('duration_s', '>=', $minDuration));
        }

        $longDown = $v['long_down'] ?? null;
        if ($longDown !== null && isset($v['range'])) {
            $condition = $this->longDownClause($v);
            $longDown === 'only' ? $query->where($condition) : $query->whereNot($condition);
        }

        return $query;
    }

    /**
     * Long-term down, as a where-clause on outages: down for the whole range (started at or before
     * its start, and still down, or ended at or after its end - now, for a range that ends now) and
     * started at least `long_down_after` seconds ago. The age keeps a short range from hiding a
     * fresh outage: on "last hour", a router down for 90 minutes is news, not noise.
     *
     * @param  array<string, mixed>  $v  with a `range`
     */
    private function longDownClause(array $v): \Closure
    {
        $window = OutageWindow::for($v['range'], $v['tz'] ?? 'UTC');
        $now = CarbonImmutable::now();
        $after = (int) ($v['long_down_after'] ?? self::LONG_DOWN_AFTER);
        $startedBy = $window->from->min($now->subSeconds($after));
        $downUntil = $window->to->min($now);

        return fn (Builder $q) => $q->where('started_at', '<=', $startedBy)
            ->where(fn (Builder $e) => $e->whereNull('ended_at')->orWhere('ended_at', '>=', $downUntil));
    }

    /**
     * The devices long-term down (see longDownClause()) within the page's other filters.
     *
     * @param  array<string, mixed>  $v  with a `range`
     * @return list<int>
     */
    private function longDownDevices(array $v): array
    {
        $only = $this->filtered(['long_down' => 'only'] + $v);

        return $only->distinct()->pluck('device_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The map plus, when asked, every map below it. Read through the Map visibility scope, so a
     * restricted operator naming a map they can't see gets nothing back (an empty list), never
     * another map's outages.
     *
     * @return list<int>
     */
    private function mapAndDescendants(int $mapId, bool $withChildren): array
    {
        return MapTree::withDescendants($mapId, $withChildren);
    }
}

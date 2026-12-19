<?php

namespace App\Actions\Sites;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Site;
use App\Support\SiteGroups;
use App\Support\Upstreams;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sites to create, from the groupings Site health already makes (SiteGroups): everything behind
 * one router, then the address block, for devices that have no site yet. A grouping whose devices
 * lean towards an existing site (a block most of whose placed devices are at it, or devices behind
 * a router that has a site) is offered as "add these to that site" instead.
 *
 * Devices an operator took off a site by hand (site_source manual, no site) are left out, so a
 * suggestion never puts back what someone removed.
 */
class SiteSuggestions
{
    /** Types listed first in a suggestion's sample, so it names the gear and not the printers. */
    private const SAMPLE_ORDER = ['router' => 0, 'switch' => 1, 'ap' => 2, 'server' => 3];

    /**
     * @return list<array{key:string, found_by:string, name:?string, site:?array{id:int,name:string},
     *     router:?array{id:int,name:string}, blocks:list<string>, device_count:int, devices_down:int,
     *     types:array<string,int>, sample:list<string>, devices:list<array<string,mixed>>}>
     */
    public function list(): array
    {
        [$groups, $devices] = $this->groups();
        $siteNames = Site::query()->pluck('name', 'id');
        $out = [];
        foreach ($groups as $key => $ids) {
            [$kind, $ref] = explode(':', $key, 2);
            $members = array_map(fn (int $id) => $devices[$id], $ids);
            $types = [];
            $blocks = [];
            $down = 0;
            foreach ($members as $d) {
                $types[$d->device_type] = ($types[$d->device_type] ?? 0) + 1;
                $down += $d->status === 'down' && Device::countsAsLive((bool) $d->monitored) ? 1 : 0; // a paused device's down is stale
                if (($b = SiteGroups::block((string) $d->mgmt_ip, 'auto')) !== null) {
                    $blocks[$b] = ($blocks[$b] ?? 0) + 1;
                }
            }
            arsort($types);
            arsort($blocks);
            $named = array_values(array_filter($members, fn ($d) => $d->name !== '' && $d->name !== $d->mgmt_ip));
            usort($named, fn ($a, $b) => [self::SAMPLE_ORDER[$a->device_type] ?? 9, $a->name] <=> [self::SAMPLE_ORDER[$b->device_type] ?? 9, $b->name]);
            $router = $kind === 'router' ? ($devices[(int) $ref] ?? Device::query()->withoutGlobalScopes()->toBase()->find((int) $ref, ['id', 'name'])) : null;

            $out[] = [
                'key' => $key,
                'found_by' => $kind, // router | block | site
                'name' => match ($kind) {
                    'router' => self::nameFrom((string) ($router->name ?? '')),
                    'site' => (string) ($siteNames[(int) $ref] ?? ''),
                    default => null,
                },
                'site' => $kind === 'site' ? ['id' => (int) $ref, 'name' => (string) ($siteNames[(int) $ref] ?? '')] : null,
                'router' => $router !== null ? ['id' => (int) $router->id, 'name' => (string) $router->name] : null,
                'blocks' => array_map(fn (string $b) => $b.'.x', array_slice(array_keys($blocks), 0, 3)),
                'device_count' => count($members),
                'devices_down' => $down,
                'types' => $types,
                'sample' => array_slice(array_map(fn ($d) => (string) $d->name, $named), 0, 3),
                'devices' => array_map(fn ($d) => [
                    'id' => (int) $d->id, 'name' => (string) $d->name, 'mgmt_ip' => $d->mgmt_ip,
                    'device_type' => $d->device_type, 'status' => $d->status, 'paused' => ! Device::countsAsLive((bool) $d->monitored),
                ], $members),
            ];
        }
        usort($out, fn ($a, $b) => [$b['device_count'], $a['key']] <=> [$a['device_count'], $b['key']]);

        return $out;
    }

    /**
     * Create sites from suggestions, or add a suggestion's devices to the site it leans towards.
     * Each item names one or more suggestion keys: several are merged into one site. An item with
     * a site:{id} key adds everything to that site, and its name and kind are ignored.
     * Devices are marked site_source "suggested", which a later CSV mapping may still correct.
     *
     * @param  list<array{name?:?string, kind?:?string, keys:list<string>}>  $items
     * @return array{created:int, assigned:int, sites:list<int>}
     */
    public function apply(array $items): array
    {
        [$groups] = $this->groups();

        return DB::transaction(function () use ($items, $groups) {
            $created = 0;
            $assigned = 0;
            $sites = [];
            foreach ($items as $item) {
                $keys = array_values(array_unique($item['keys']));
                $ids = [];
                foreach ($keys as $key) {
                    array_push($ids, ...($groups[$key] ?? []));
                }
                if ($ids === []) {
                    continue; // already taken, or gone since the list was loaded
                }
                $existing = null;
                foreach ($keys as $key) {
                    if (str_starts_with($key, 'site:')) {
                        $existing = Site::query()->find((int) substr($key, 5));
                        break;
                    }
                }
                if ($existing === null) {
                    $name = trim((string) ($item['name'] ?? ''));
                    if ($name === '') {
                        throw new InvalidArgumentException('Every new site needs a name.');
                    }
                    $existing = Site::query()->create(['name' => $name, 'kind' => $item['kind'] ?? 'other']);
                    $created++;
                }
                // Only devices still without a site: another item in this batch may have taken some.
                $assigned += Device::query()->withoutGlobalScopes()->whereIn('id', $ids)->whereNull('site_id')
                    ->update(['site_id' => $existing->id, 'site_source' => 'suggested']);
                $sites[] = $existing->id;
            }

            return ['created' => $created, 'assigned' => $assigned, 'sites' => $sites];
        });
    }

    /**
     * A site name from a router's name: the address prefix ("ngi-10.17.1-") and words like CPE,
     * LAN or Router taken off, dashes as spaces. "ngi-10.17.1-TH-25948-AMF-Bldg2 LAN" gives
     * "TH 25948 AMF Bldg2".
     */
    public static function nameFrom(string $router): string
    {
        $name = preg_replace('/^[a-z]{1,8}-\d{1,3}(?:\.\d{1,3}){1,3}-/i', '', trim($router)) ?? $router;
        $name = preg_replace('/[\s_]*-+[\s_]*|_+/', ' ', $name) ?? $name;
        $name = preg_replace('/(?:\s+(?:cpe|lan|wan|router|rtr|gw|gateway|edge|core|tmp))+$/i', '', $name) ?? $name;
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);

        return $name !== '' ? mb_substr($name, 0, 255) : trim($router);
    }

    /**
     * The groupings, keyed like SiteGroups, holding only devices that can still be placed: no site,
     * not removed from one by hand, not an internet device.
     *
     * @return array{0: array<string, list<int>>, 1: Collection<int, object>}
     */
    private function groups(): array
    {
        $g = SiteGroups::build(Upstreams::build(), 'auto');
        $devices = Device::query()->withoutGlobalScopes()->toBase()
            ->get(['id', 'name', 'mgmt_ip', 'device_type', 'status', 'monitored', 'site_id', 'site_source'])->keyBy('id');
        $groups = [];
        foreach ($devices as $id => $d) {
            if ($d->site_id !== null || $d->site_source === 'manual' || $d->device_type === DeviceType::Internet->value) {
                continue;
            }
            if (($key = $g->of((int) $id)) !== null) {
                $groups[$key][] = (int) $id;
            }
        }

        return [$groups, $devices];
    }
}

<?php

namespace App\Support;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Site;

/**
 * Which devices are at the same site, for the checks that compare a device with the rest of its
 * site (site_health). In order:
 *
 * 1. the device's own Site (`devices.site_id`);
 * 2. topology: walking up from the device (Upstreams), the first device that has a Site gives it,
 *    else the first router: everything behind one router is one site ("router:{id}");
 * 3. an address block guess, for devices topology doesn't place: the block (10.N.x.x for 10/8,
 *    a.b.c.x otherwise, or a fixed prefix; `mymate.site_health.block`) joins the site most of the
 *    block's placed devices are at, or is a site of its own when none of them is placed.
 *
 * Internet devices belong to no site: they stand for the provider, upstream of the site's router.
 */
final class SiteGroups
{
    /** @var array<int, string> device id => site key */
    private array $site = [];

    /** @var array<string, string> site key => label */
    private array $labels = [];

    /** @var array<int, string> device id => how it was placed: site | topology | block */
    private array $source = [];

    public static function build(Upstreams $up, ?string $blockMode = null): self
    {
        $self = new self;
        $blockMode ??= (string) config('mymate.site_health.block', 'auto');
        // Plain rows, the whole fleet: hydrating ~1,000 models doubled the build time.
        $devices = Device::query()->withoutGlobalScopes()->toBase()->get(['id', 'name', 'mgmt_ip', 'device_type', 'site_id'])->keyBy('id');
        $internet = DeviceType::Internet->value;
        $router = DeviceType::Router->value;
        $siteNames = Site::query()->pluck('name', 'id');

        $siteKey = function (object $d) use ($self, $siteNames): string {
            $key = "site:{$d->site_id}";
            $self->labels[$key] ??= (string) ($siteNames[$d->site_id] ?? "site {$d->site_id}");

            return $key;
        };
        $routerKey = function (object $d) use ($self): string {
            $key = "router:{$d->id}";
            $self->labels[$key] ??= (string) ($d->name ?: "router {$d->id}");

            return $key;
        };

        foreach ($devices as $id => $d) {
            if ($d->device_type === $internet) {
                continue;
            }
            if ($d->site_id !== null) {
                $self->place($id, $siteKey($d), 'site');

                continue;
            }
            if ($d->device_type === $router) {
                $self->place($id, $routerKey($d), 'topology');

                continue;
            }
            foreach ($up->ancestors($id) as $a) {
                $anc = $devices[$a] ?? null;
                if ($anc === null || $anc->device_type === $internet) {
                    continue;
                }
                if ($anc->site_id !== null) {
                    $self->place($id, $siteKey($anc), 'topology');

                    break;
                }
                if ($anc->device_type === $router) {
                    $self->place($id, $routerKey($anc), 'topology');

                    break;
                }
            }
        }

        // The address block guess, for what's left. Placed devices vote for their block's site.
        if ($blockMode === 'off') {
            return $self;
        }
        $blockOf = [];
        $votes = [];
        foreach ($devices as $id => $d) {
            if ($d->device_type === $internet || ($block = self::block((string) $d->mgmt_ip, $blockMode)) === null) {
                continue;
            }
            $blockOf[$id] = $block;
            if (isset($self->site[$id])) {
                $votes[$block][$self->site[$id]] = ($votes[$block][$self->site[$id]] ?? 0) + 1;
            }
        }
        foreach ($blockOf as $id => $block) {
            if (isset($self->site[$id])) {
                continue;
            }
            if (isset($votes[$block])) {
                arsort($votes[$block]);
                $self->place($id, (string) array_key_first($votes[$block]), 'block');

                continue;
            }
            $key = "block:{$block}";
            $self->labels[$key] ??= str_contains($block, '/') ? $block : $block.'.x';
            $self->place($id, $key, 'block');
        }

        return $self;
    }

    /**
     * The block an IPv4 address is in: "10.4" for 10.4.x.x and "172.19.11" for 172.19.11.x in
     * auto mode, or "a.b.c.d/len" for a fixed prefix length. Null for anything else.
     */
    public static function block(string $ip, string $mode): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }
        $o = explode('.', $ip);
        if ($mode === 'auto') {
            return $o[0] === '10' ? "{$o[0]}.{$o[1]}" : "{$o[0]}.{$o[1]}.{$o[2]}";
        }
        $len = (int) $mode;
        if ($len < 8 || $len > 30) {
            return null;
        }
        $net = ip2long($ip) & (-1 << (32 - $len));

        return long2ip($net)."/{$len}";
    }

    private function place(int $id, string $key, string $source): void
    {
        $this->site[$id] = $key;
        $this->source[$id] = $source;
    }

    public function of(int $id): ?string
    {
        return $this->site[$id] ?? null;
    }

    public function sourceOf(int $id): ?string
    {
        return $this->source[$id] ?? null;
    }

    public function label(string $key): string
    {
        return $this->labels[$key] ?? $key;
    }

    /** @return array<string, list<int>> site key => device ids */
    public function members(): array
    {
        $out = [];
        foreach ($this->site as $id => $key) {
            $out[$key][] = $id;
        }

        return $out;
    }
}

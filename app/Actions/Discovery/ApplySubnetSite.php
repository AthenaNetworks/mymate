<?php

namespace App\Actions\Discovery;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Subnet;
use App\Services\Discovery\Scanner;

/**
 * Put the devices already in a scan range at the range's site: the ones added before the range had
 * a site, or added by hand. Only devices at no site move, and never one taken off a site by hand
 * (site_source manual), the same rule the CSV import follows. A device whose more specific range
 * sets a different site goes there instead, so it's left for that range. Moved devices are marked
 * "discovery", like a device added from the range.
 */
class ApplySubnetSite
{
    /**
     * would_move: at no site and would go here (moved: how many did, when $apply). elsewhere: in
     * the range but already at another site. by_hand: taken off a site by hand. Both left alone.
     *
     * @return array{site_id: int|null, would_move: int, moved: int, elsewhere: int, by_hand: int}
     */
    public function __invoke(Subnet $subnet, bool $apply): array
    {
        $out = ['site_id' => $subnet->site_id, 'would_move' => 0, 'moved' => 0, 'elsewhere' => 0, 'by_hand' => 0];
        if ($subnet->site_id === null) {
            return $out;
        }

        $sited = Subnet::query()->whereNotNull('site_id')->get();
        $move = [];
        Device::query()
            ->where('device_type', '!=', DeviceType::Internet->value)
            ->whereNotNull('mgmt_ip')
            ->when($subnet->agent_id === null, fn ($q) => $q->whereNull('agent_id'), fn ($q) => $q->where('agent_id', $subnet->agent_id))
            ->select(['id', 'mgmt_ip', 'agent_id', 'site_id', 'site_source'])
            ->chunkById(1000, function ($devices) use ($subnet, $sited, &$move, &$out): void {
                foreach ($devices as $d) {
                    $ip = (string) $d->mgmt_ip;
                    if (Scanner::prefixContaining($subnet->cidr, $ip) === null) {
                        continue;
                    }
                    if ($d->site_id !== null) {
                        $out['elsewhere'] += $d->site_id === $subnet->site_id ? 0 : 1;
                    } elseif ($d->site_source === 'manual') {
                        $out['by_hand']++;
                    } elseif (Subnet::siteFor($ip, $d->agent_id, $sited) === $subnet->site_id) {
                        $move[] = $d->id;
                    }
                }
            });

        $out['would_move'] = count($move);
        if ($apply) {
            foreach (array_chunk($move, 1000) as $ids) {
                $out['moved'] += Device::query()->whereIn('id', $ids)->whereNull('site_id')
                    ->update(['site_id' => $subnet->site_id, 'site_source' => 'discovery', 'updated_at' => now()]);
            }
        }

        return $out;
    }
}

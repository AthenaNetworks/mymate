<?php

namespace App\Actions\Alerts;

use App\Enums\DeviceStatus;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\DeviceUnit;
use App\Services\Units\UnitsState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Trouble with one box of a device that is several (alert condition device_units): the device still
 * answers, so nothing else notices.
 *
 * Keys, all under `device:{id}:units:`
 *  - `failover`     the active unit changed. Open until things have settled (see UnitsState).
 *  - `down:{unit}`  a unit is down or missing.
 *  - `ready:{unit}` a unit is up but couldn't take over properly.
 *  - `link`         the chassis are joined by fewer ports than before.
 *
 * A unit's trouble that came with a failover is grouped under it: one message, "HA2 took over from
 * HA1. HA1 is not answering", and one recovery.
 */
class UnitAlerts
{
    public const KINDS = ['down', 'change', 'standby', 'link'];

    public const CLOSE_MINUTES = 60;

    /**
     * @param  \Closure(Builder, string): void  $scoped  limits a query's device column to the policy's devices
     * @return array<string, ActiveAlert>
     */
    public function __invoke(AlertPolicy $policy, \Closure $scoped): array
    {
        $out = [];
        foreach (self::states($scoped) as $state) {
            $out += $this->problems($state, $policy->params ?? []);
        }

        return $out;
    }

    /** What a policy watches; everything unless it was switched off. */
    public static function watches(?array $params, string $kind): bool
    {
        return (bool) ($params['units'][$kind] ?? true);
    }

    /** Minutes until a settled failover closes, null = when the first unit is active again. */
    public static function closeMinutes(?array $params): ?int
    {
        $minutes = (int) ($params['failover_close_minutes'] ?? self::CLOSE_MINUTES);

        return $minutes > 0 ? $minutes : null;
    }

    /**
     * Devices with units that are up and being watched.
     *
     * @param  \Closure(Builder, string): void  $scoped
     * @return array<int, UnitsState>
     */
    public static function states(\Closure $scoped): array
    {
        $query = Device::withoutGlobalScopes()->whereNotNull('units_kind')->where('status', DeviceStatus::Up)
            ->when(! Device::countsAsLive(false), fn ($q) => $q->where('monitored', true));
        $scoped($query, 'id');

        return UnitsState::ofMany(new Collection($query->orderBy('id')->get()->all()));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, ActiveAlert>
     */
    private function problems(UnitsState $state, array $params): array
    {
        $device = $state->device;
        $key = "device:{$device->id}:units";
        $on = ' on '.$device->name.($device->mgmt_ip ? " ({$device->mgmt_ip})" : '');
        $out = [];

        $root = null;
        if (self::watches($params, 'change') && $state->failoverOpen(self::closeMinutes($params))) {
            $f = $state->failover;
            $down = $state->down()->filter(fn (DeviceUnit $u) => $state->sinceFailover($u));
            $root = "{$key}:failover";
            $rest = $state->units->reject(fn (DeviceUnit $u) => $u->id === $device->active_unit_id)
                ->map(fn (DeviceUnit $u) => "{$u->name} {$state->describe($u)}.")->implode(' ');
            $out[$root] = new ActiveAlert(trim("{$f->to_name} took over from {$f->from_name}{$on}. {$rest}"), [
                'kind' => 'change', 'level' => $down->isNotEmpty() ? 'critical' : 'warning', 'failover' => $f->id, 'units' => $down->pluck('id')->all(),
            ]);
        }

        foreach ($state->units as $unit) {
            $under = $root !== null && $state->sinceFailover($unit) ? $root : null;
            if ($unit->down_since !== null) {
                if (self::watches($params, 'down')) {
                    $active = $state->active();
                    $running = $active !== null && $active->id !== $unit->id ? " It is running on {$active->name}." : '';
                    $out["{$key}:down:{$unit->id}"] = new ActiveAlert("{$unit->name} {$state->downText($unit)}{$on}.{$running}",
                        ['kind' => 'down', 'level' => 'critical', 'units' => [$unit->id]], rootKey: $under);
                }

                continue;
            }
            $wrong = $state->notReady($unit);
            if ($wrong !== [] && self::watches($params, 'standby')) {
                $out["{$key}:ready:{$unit->id}"] = new ActiveAlert("Standby not ready: {$unit->name} ".implode(' and ', $wrong).$on.'.',
                    ['kind' => 'standby', 'level' => 'warning', 'units' => [$unit->id]], rootKey: $under);
            }
        }

        $link = self::watches($params, 'link') ? $state->link() : null;
        if ($link !== null && $link['up'] < $link['total']) {
            $none = $link['up'] === 0;
            $out["{$key}:link"] = new ActiveAlert(
                ($none ? 'Critical: the link between the chassis is down' : "The link between the chassis lost ports: {$link['up']} of {$link['total']} up")
                    .$on.'. Down: '.implode(', ', $link['down']).'.',
                ['kind' => 'link', 'level' => $none ? 'critical' : 'warning', 'units' => []],
            );
        }

        return $out;
    }
}

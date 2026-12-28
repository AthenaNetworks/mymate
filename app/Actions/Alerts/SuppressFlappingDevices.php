<?php

namespace App\Actions\Alerts;

use App\Models\AlertPolicy;
use App\Models\AlertSuppression;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Outage;
use App\Support\AlertSuppressionSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Puts flapping devices on the alert suppressed list, when that's switched on. A device is flapping
 * when a connection_health policy's alert for it is firing and says so. Its entry lasts until the
 * device has gone a while without another drop. One that never does is reported again after a day,
 * and its entry starts over.
 *
 * What an admin did comes first: their own entry is left alone, and a device they took off the list
 * stays off for the rest of that flapping spell.
 */
class SuppressFlappingDevices
{
    public function __construct(private AlertSuppressionSettings $settings, private SendAlert $sender) {}

    /** Keep entries going for devices that dropped again. Run before the entries that are over are closed. */
    public function renew(): void
    {
        $s = $this->settings->all();
        if (! $s['flapping_enabled']) {
            return;
        }
        $entries = AlertSuppression::query()->whereNull('ended_at')->where('source', AlertSuppression::FLAPPING)
            ->with('device')->get()
            ->filter(fn (AlertSuppression $e) => $e->device !== null && Device::countsAsLive((bool) $e->device->monitored));
        if ($entries->isEmpty()) {
            return;
        }

        $drops = $this->lastDrops($entries->pluck('device_id')->all());
        $still = [];
        foreach ($entries as $entry) {
            $drop = $drops[$entry->device_id] ?? $entry->last_drop_at;
            $quietAt = $drop?->copy()->addMinutes($s['flapping_quiet_minutes']);
            $fullAt = $entry->starts_at->copy()->addHours($s['flapping_max_hours']);
            if ($quietAt !== null && $quietAt > now() && $fullAt <= now()) {
                $policies = $this->policies($entry->policy_ids ?? []);
                if ($policies === []) {
                    continue; // nobody left to tell, so it ends here
                }
                // Settled at once: its alerts stay held, by the entry that follows.
                DB::transaction(function () use ($entry, $drop, $quietAt, $s): void {
                    $entry->update(['ended_at' => now(), 'end_reason' => AlertSuppression::EXPIRED, 'settled_at' => now()]);
                    $this->add($entry->device_id, $entry->reason, $entry->policy_ids ?? [], $drop, $quietAt, $s['flapping_max_hours']);
                });
                $still[] = [$policies, $entry->device];
            } elseif ($drop !== null && ($entry->last_drop_at === null || $drop > $entry->last_drop_at)) {
                $entry->update(['last_drop_at' => $drop, 'expires_at' => $quietAt->min($fullAt)]);
            }
        }
        if ($still !== []) {
            $this->sender->sendFlapping($this->perTransport($still), $s, still: true);
        }
    }

    /**
     * Add the devices found flapping in this run, and tell whoever the policies that found them
     * notify: each transport once, however many policies share it.
     *
     * @param  array<int, array{policies: array<int, AlertPolicy>, drops: int}>  $found  by device id
     */
    public function __invoke(array $found): void
    {
        $s = $this->settings->all();
        if ($found === [] || ! $s['flapping_enabled']) {
            return;
        }

        $told = DB::transaction(function () use ($found, $s): array {
            // Locked in id order like SuppressDeviceAlerts, so an admin adding one of these takes turns with us.
            $devices = Device::whereIn('id', array_keys($found))->orderBy('id')->lockForUpdate()->get();
            AlertSuppression::closeExpired();
            $open = AlertSuppression::query()->active()->whereIn('device_id', $devices->modelKeys())->get()->keyBy('device_id');
            $drops = $this->lastDrops($devices->modelKeys());

            $told = [];
            foreach ($devices as $device) {
                $policies = $found[$device->id]['policies'];
                $entry = $open->get($device->id);
                if ($entry !== null) {
                    // A policy that waits longer has now seen it too: tell those it notifies.
                    $new = array_diff_key($policies, array_flip($entry->policy_ids ?? []));
                    if ($entry->isFlapping() && $new !== []) {
                        $told[] = [$new, $device, $this->policies($entry->policy_ids ?? [])];
                        $entry->update(['policy_ids' => [...($entry->policy_ids ?? []), ...array_keys($new)]]);
                    }

                    continue;
                }
                if ($device->isStatic() || ! Device::countsAsLive((bool) $device->monitored) || $this->takenOff($device->id, $s['flapping_quiet_minutes'])) {
                    continue;
                }
                $drop = $drops[$device->id] ?? now();
                $quietAt = $drop->copy()->addMinutes($s['flapping_quiet_minutes']);
                if ($quietAt <= now()) {
                    continue; // quiet for long enough already
                }
                $n = $found[$device->id]['drops'];
                $this->add($device->id, "Flapping: went down {$n} times in ".ConnectionHealth::FLAP_WINDOW_MIN.' minutes', array_keys($policies), $drop, $quietAt, $s['flapping_max_hours']);
                $told[] = [$policies, $device];
            }

            return $told;
        });

        if ($told !== []) {
            $this->sender->sendFlapping($this->perTransport($told), $s, still: false);
        }
    }

    /** @param  list<int>  $policyIds */
    private function add(int $deviceId, string $reason, array $policyIds, CarbonInterface $drop, CarbonInterface $quietAt, int $maxHours): void
    {
        AlertSuppression::create([
            'device_id' => $deviceId,
            'reason' => $reason,
            'source' => AlertSuppression::FLAPPING,
            'outage_alert' => true,
            'starts_at' => now(),
            'expires_at' => $quietAt->min(now()->addHours($maxHours)),
            'last_drop_at' => $drop,
            'policy_ids' => $policyIds,
        ]);
    }

    /** Whether an admin ended this device's last entry, and it hasn't stopped dropping since. */
    private function takenOff(int $deviceId, int $quietMinutes): bool
    {
        $last = AlertSuppression::query()->where('device_id', $deviceId)->whereNotNull('ended_at')->latest('ended_at')->latest('id')->first();
        if ($last?->end_reason !== AlertSuppression::STOPPED) {
            return false;
        }
        $previous = $last->ended_at;
        $drops = Outage::where('device_id', $deviceId)->where('started_at', '>', $previous)->orderBy('started_at')->pluck('started_at');
        foreach ([...$drops, now()] as $at) {
            if ($previous->copy()->addMinutes($quietMinutes) <= $at) {
                return false; // it was quiet in between, so this is a new spell
            }
            $previous = $at;
        }

        return true;
    }

    /**
     * @param  list<int>  $deviceIds
     * @return array<int, Carbon>
     */
    private function lastDrops(array $deviceIds): array
    {
        return Outage::query()->toBase()->whereIn('device_id', $deviceIds)
            ->groupBy('device_id')->selectRaw('device_id, max(started_at) AS at')->pluck('at', 'device_id')
            ->map(fn (string $at) => Carbon::parse($at))->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, AlertPolicy>
     */
    private function policies(array $ids): array
    {
        return AlertPolicy::whereKey($ids)->where('enabled', true)->with('transports')->get()->keyBy('id')->all();
    }

    /**
     * Who to tell about which devices: every enabled transport of the policies, each once.
     *
     * @param  list<array{0: array<int, AlertPolicy>, 1: Device, 2?: array<int, AlertPolicy>}>  $items  policies, device, policies whose transports know already
     * @return array<int, array{0: AlertTransport, 1: list<Device>}>
     */
    private function perTransport(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $known = collect($item[2] ?? [])->flatMap(fn (AlertPolicy $p) => $p->transports->modelKeys())->flip();
            foreach (collect($item[0])->flatMap(fn (AlertPolicy $p) => $p->transports)->where('enabled', true)->unique('id') as $transport) {
                if (! $known->has($transport->id)) {
                    $out[$transport->id] ??= [$transport, []];
                    $out[$transport->id][1][] = $item[1];
                }
            }
        }

        return $out;
    }
}

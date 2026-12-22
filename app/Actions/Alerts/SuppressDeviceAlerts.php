<?php

namespace App\Actions\Alerts;

use App\Models\AlertSuppression;
use App\Models\Device;
use Illuminate\Support\Facades\DB;

/**
 * Put devices on the alert suppressed list. One that's already there keeps its place and start
 * time and takes the new duration, reason and choices.
 */
class SuppressDeviceAlerts
{
    /**
     * @param  list<int>  $deviceIds
     * @param  array{minutes: int, reason: string, conditions?: list<string>|null, outage_alert?: bool}  $data
     * @return array{ids: list<int>, skipped: list<array{id: int, name: string}>} skipped = paused or no IP, so nothing to hold
     */
    public function __invoke(array $deviceIds, array $data, ?int $userId): array
    {
        return DB::transaction(function () use ($deviceIds, $data, $userId): array {
            // Locked in id order, so two people adding the same devices take turns.
            $devices = Device::whereIn('id', $deviceIds)->orderBy('id')->lockForUpdate()->get(['id', 'name', 'mgmt_ip', 'monitored']);
            AlertSuppression::closeExpired();
            $open = AlertSuppression::query()->active()->whereIn('device_id', $devices->modelKeys())->get()->keyBy('device_id');

            $values = [
                'reason' => $data['reason'],
                'source' => AlertSuppression::MANUAL, // takes over one added for flapping
                'last_drop_at' => null,
                'policy_ids' => null,
                'conditions' => $data['conditions'] ?? null,
                'outage_alert' => $data['outage_alert'] ?? true,
                'expires_at' => now()->addMinutes((int) $data['minutes']),
                'created_by' => $userId,
            ];
            $ids = [];
            $skipped = [];
            foreach ($devices as $device) {
                if ($device->isStatic() || ! Device::countsAsLive((bool) $device->monitored)) {
                    $skipped[] = ['id' => $device->id, 'name' => $device->name];

                    continue;
                }
                $entry = $open->get($device->id);
                if ($entry !== null) {
                    $entry->update($values);
                } else {
                    $entry = AlertSuppression::create($values + ['device_id' => $device->id, 'starts_at' => now()]);
                }
                $ids[] = $entry->id;
            }

            return ['ids' => $ids, 'skipped' => $skipped];
        });
    }
}

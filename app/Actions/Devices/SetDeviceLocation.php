<?php

namespace App\Actions\Devices;

use App\Actions\Audit\RecordAudit;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Pin a device at a point on the geo map (GitHub #122): the drag on the Geo page. Goes through
 * UpdateDevice, so the pin becomes manual exactly as an edit in the device editor does, and a
 * change made through a limited role is recorded.
 */
class SetDeviceLocation
{
    public function __construct(private UpdateDevice $updateDevice, private RecordAudit $audit) {}

    public function __invoke(Device $device, float $latitude, float $longitude, User $actor, ?string $ip = null): Device
    {
        return DB::transaction(function () use ($device, $latitude, $longitude, $actor, $ip): Device {
            $before = ['latitude' => $device->latitude, 'longitude' => $device->longitude];
            ($this->updateDevice)($device, ['latitude' => $latitude, 'longitude' => $longitude]);
            $device->refresh();
            ($this->audit)($actor, 'devices.location', $device,
                RecordAudit::diff($before, ['latitude' => $device->latitude, 'longitude' => $device->longitude]), $ip);

            return $device;
        });
    }
}

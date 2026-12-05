<?php

namespace App\Actions\Devices;

use App\Actions\Audit\RecordAudit;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Set (or clear) a device's free-text note (GitHub #122), recording a change made through a limited role. */
class SetDeviceNote
{
    public function __construct(private RecordAudit $audit) {}

    public function __invoke(Device $device, ?string $note, User $actor, ?string $ip = null): Device
    {
        return DB::transaction(function () use ($device, $note, $actor, $ip): Device {
            $before = ['note' => $device->note];
            $device->update(['note' => $note]);
            ($this->audit)($actor, 'devices.note', $device, RecordAudit::diff($before, ['note' => $device->note]), $ip);

            return $device;
        });
    }
}

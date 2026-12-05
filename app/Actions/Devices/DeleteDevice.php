<?php

namespace App\Actions\Devices;

use App\Actions\Backup\DeregisterBackupDevice;
use App\Models\Device;

class DeleteDevice
{
    public function __construct(private DeregisterBackupDevice $deregister) {}

    public function __invoke(Device $device): void
    {
        $device->delete();

        // The Rusted backup engine keeps the device's stored configs (and knows it by its id)
        // until told otherwise. After the delete, so a delete that fails removes nothing; and
        // best-effort, so the engine being down never blocks it. Not only for backup-enabled
        // devices: running an SSH command registers a device with the engine too.
        ($this->deregister)($device);
    }
}

<?php

namespace App\Actions\Backup;

use App\Models\Device;
use App\Services\Backup\RustedClient;
use App\Support\BackupSettings;
use App\Support\EngineLog;

/**
 * Remove a device from the Rusted engine - its registration and the config history stored for
 * it. Called when an operator turns backups off for a device, and when the device itself is
 * deleted (its stored configs can hold PPP secrets, Wi-Fi keys and the like, and must not
 * outlive it). Best-effort: a failure here (Rusted down, already gone) must never block the
 * My Mate-side change, so it's caught and logged, not thrown. With no engine configured there
 * is nothing to remove.
 *
 * Works from the device's id alone, so it is safe to call after the row has been deleted.
 */
class DeregisterBackupDevice
{
    public function __construct(private RustedClient $client, private BackupSettings $settings) {}

    public function __invoke(Device $device): void
    {
        if (! $this->settings->configured()) {
            return;
        }

        try {
            $this->client->deleteDevice(RegisterBackupDevice::rustedName($device));
        } catch (\Throwable $e) {
            EngineLog::warning('backup: deregister failed', [
                'device_id' => $device->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

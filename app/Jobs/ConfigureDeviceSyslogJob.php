<?php

namespace App\Jobs;

use App\Actions\Syslog\ConfigureDeviceSyslog;
use App\Models\Device;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Push (or remove) syslog config on one MikroTik (FR-43). One attempt: a router that refuses
 * says why on the device page, and the operator retries from there. Not unique: enabling and
 * disabling are both idempotent, and a later request must never be dropped behind an earlier one.
 */
class ConfigureDeviceSyslogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $deviceId, public bool $enable)
    {
        $this->onQueue('default');
    }

    public function handle(ConfigureDeviceSyslog $configure): void
    {
        $device = Device::withoutGlobalScopes()->find($this->deviceId);
        if ($device !== null) {
            $configure($device, $this->enable);
        }
    }
}

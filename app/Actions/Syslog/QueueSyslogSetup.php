<?php

namespace App\Actions\Syslog;

use App\Jobs\ConfigureDeviceSyslogJob;
use App\Models\Device;
use App\Support\SyslogSettings;

/**
 * Queues syslog setup (or removal) for devices (FR-43): marks each eligible one pending and
 * dispatches its job, and says why the rest were skipped. Also the "set up syslog on new
 * devices" hook CreateDevice calls.
 */
class QueueSyslogSetup
{
    public function __construct(private SyslogSettings $settings) {}

    /**
     * @param  iterable<Device>  $devices
     * @return array{queued: list<int>, skipped: list<array{id:int, name:string, reason:string}>}
     */
    public function __invoke(iterable $devices, bool $enable): array
    {
        $settings = $this->settings->get();
        $queued = [];
        $skipped = [];
        foreach ($devices as $device) {
            // Removing needs only an API login; the syslog address doesn't matter.
            $reason = ConfigureDeviceSyslog::ineligibleReason($device, $enable ? $settings : ['advertise_address' => '-'] + $settings);
            if ($reason !== null) {
                $skipped[] = ['id' => $device->id, 'name' => $device->name, 'reason' => $reason];

                continue;
            }
            $device->forceFill(['syslog_setup_status' => 'pending', 'syslog_setup_message' => null, 'syslog_setup_at' => now()])->save();
            ConfigureDeviceSyslogJob::dispatch($device->id, $enable)->afterCommit();
            $queued[] = $device->id;
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }

    /** A device was just added: set it up if the operator turned that on and it can be. */
    public function onCreated(Device $device): void
    {
        $settings = $this->settings->get();
        if ($settings['auto_setup'] && ConfigureDeviceSyslog::ineligibleReason($device, $settings) === null) {
            ($this)([$device], true);
        }
    }
}

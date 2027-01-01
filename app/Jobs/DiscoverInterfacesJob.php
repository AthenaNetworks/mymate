<?php

namespace App\Jobs;

use App\Actions\Agent\DispatchAgentJobs;
use App\Actions\Devices\CaptureDeviceFacts;
use App\Actions\Polling\DiscoverInterfaces;
use App\Models\Device;
use App\Support\EngineLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Thin queue envelope: (re)discover one device's interfaces, on the `discover`
 * queue. Runs on a slow cadence / on demand - `tries=1` + per-device overlap
 * lock (a longer window than polling, discovery walks more of the MIB).
 */
class DiscoverInterfacesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** A routine pass rather than someone asking. Not promoted, so a job queued before an upgrade has it too. */
    public bool $scheduled = false;

    public function __construct(public int $deviceId, bool $scheduled = false)
    {
        $this->scheduled = $scheduled;
        $this->onQueue('discover'); // its own pool, so it never holds up the polls (config/horizon.php)
    }

    public function handle(DiscoverInterfaces $discover, CaptureDeviceFacts $facts): void
    {
        $device = Device::find($this->deviceId);
        if ($device?->agent_id !== null) {
            // Behind an agent: this server usually can't reach it (and walking it from here
            // would be the wrong source address anyway), so hand it to the agent (#54).
            DispatchAgentJobs::requestDiscovery($device->agent_id);

            return;
        }
        if ($device !== null) {
            $discover($device);
            $facts($device); // best-effort vendor/model/uptime/type - never throws
            // After the interfaces, so a neighbour can be matched to a port found just now (#85).
            // Its own job: the MAC table walks can take longer than this job may run (#121).
            ReadNeighborsJob::dispatch($device->id, $this->scheduled);
        }
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("discover-device-{$this->deviceId}"))->dontRelease()->expireAfter(120)];
    }

    public function failed(Throwable $e): void
    {
        EngineLog::error('discover: job failed', [
            'device_id' => $this->deviceId,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
    }
}

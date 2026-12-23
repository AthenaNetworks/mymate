<?php

namespace App\Jobs;

use App\Actions\Links\ReadNeighbors;
use App\Actions\Links\RecordNeighbors;
use App\Models\Device;
use App\Support\EngineLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Read and record one centrally polled device's neighbour and MAC tables (#85, #106), queued by
 * DiscoverInterfacesJob once the interfaces are in. Its own job because the MAC table walks get
 * a much longer SNMP timeout than polling (#121): inside the discovery job they could have pushed
 * it past its 60s. The read stops starting walks after mymate.neighbors.budget seconds, so the
 * worst case is that plus one failed slow walk; the timeout below covers it with room to spare.
 */
class ReadNeighborsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    /** A routine pass rather than someone asking. Not promoted, so a job queued before an upgrade has it too. */
    public bool $scheduled = false;

    public function __construct(public int $deviceId, bool $scheduled = false)
    {
        $this->scheduled = $scheduled;
        $this->onQueue('discover'); // its own pool, so it never holds up the polls (config/horizon.php)
        $this->timeout = self::timeoutSeconds();
    }

    /** The budget, one failed slow walk (timeout x tries), and 10s for writing it all down. */
    public static function timeoutSeconds(): int
    {
        $walk = max(1, (int) config('mymate.neighbors.mac_timeout', 15)) * (max(0, (int) config('mymate.neighbors.mac_retries', 1)) + 1);

        return max(1, (int) config('mymate.neighbors.budget', 45)) + $walk + 10;
    }

    public function handle(ReadNeighbors $read, RecordNeighbors $record): void
    {
        $device = Device::find($this->deviceId);
        if ($device === null || $device->agent_id !== null) {
            return; // gone, or moved behind an agent since discovery queued this
        }
        $record($device, $read($device, $this->scheduled));
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("neighbors-device-{$this->deviceId}"))->dontRelease()->expireAfter($this->timeout + 30)];
    }

    public function failed(Throwable $e): void
    {
        EngineLog::error('neighbors: job failed', [
            'device_id' => $this->deviceId,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
        // A timed-out read records nothing itself, so say so on the device.
        if ($device = Device::find($this->deviceId)) {
            app(RecordNeighbors::class)->recordError($device, 'read: '.$e->getMessage());
        }
    }
}

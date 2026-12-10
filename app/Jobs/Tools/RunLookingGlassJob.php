<?php

namespace App\Jobs\Tools;

use App\Models\Device;
use App\Services\LookingGlass\LookingGlass;
use App\Services\LookingGlass\LookingGlassException;
use App\Services\Tools\ToolRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One looking-glass command on a router (FR-45). The RouterOS API answers in one go, so the run
 * goes straight from "running" to done or failed. Holds the router's looking-glass lock (taken by
 * the controller) and always gives it back, so the next command can run.
 */
class RunLookingGlassJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    public function __construct(
        public string $runId,
        public int $deviceId,
        public string $command,
        public ?string $target,
        public int $count,
        public string $lockOwner,
    ) {
        $this->onQueue('trace'); // the interactive tools queue, beside ping and traceroute
    }

    public static function lockName(int $deviceId): string
    {
        return "looking-glass:device:{$deviceId}";
    }

    public function handle(LookingGlass $lg): void
    {
        $label = $this->target ?? $this->command;
        try {
            $device = Device::withoutGlobalScopes()->findOrFail($this->deviceId);
            $result = $lg->run($device, $this->command, $this->target, $this->count);
            ToolRun::put($this->runId, 'looking-glass', $label, 'done', $result + ['router' => $device->name]);
        } catch (LookingGlassException $e) {
            ToolRun::put($this->runId, 'looking-glass', $label, 'failed', ['command' => $this->command], $e->getMessage());
        } catch (Throwable $e) {
            ToolRun::put($this->runId, 'looking-glass', $label, 'failed', ['command' => $this->command], 'The command failed unexpectedly.');

            throw $e;
        } finally {
            Cache::restoreLock(self::lockName($this->deviceId), $this->lockOwner)->release();
        }
    }

    public function failed(Throwable $e): void
    {
        // A timeout kills handle() before its finally: still free the router and close the run.
        Cache::restoreLock(self::lockName($this->deviceId), $this->lockOwner)->release();
        $snapshot = ToolRun::get($this->runId);
        if (($snapshot['status'] ?? null) === 'running') {
            ToolRun::put($this->runId, 'looking-glass', $this->target ?? $this->command, 'failed', ['command' => $this->command], 'The router took too long to answer.');
        }
    }
}

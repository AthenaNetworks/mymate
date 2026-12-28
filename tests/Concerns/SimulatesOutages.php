<?php

namespace Tests\Concerns;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\Outages\RecordOutage;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\AlertEvent;
use App\Models\Device;
use Illuminate\Support\Carbon;

/** Plays an outage through the alert evaluator, second by second on a fixed clock. */
trait SimulatesOutages
{
    private Carbon $start;

    private function startClock(): void
    {
        $this->start = Carbon::parse('2026-01-10 09:00:00');
        Carbon::setTestNow($this->start);
    }

    private function device(string $name, ?Device $parent = null, ?DeviceType $type = null): Device
    {
        return Device::factory()->create(array_filter([
            'name' => $name, 'status' => DeviceStatus::Up, 'parent_device_id' => $parent?->id, 'device_type' => $type,
        ]));
    }

    /** Take devices down or bring them back as the ping sweep does: status and outage together. */
    private function down(Device ...$devices): void
    {
        foreach ($devices as $d) {
            $d->update(['status' => DeviceStatus::Down, 'last_change' => now()]);
            app(RecordOutage::class)->open($d);
        }
    }

    private function up(Device ...$devices): void
    {
        foreach ($devices as $d) {
            $d->update(['status' => DeviceStatus::Up, 'last_change' => now()]);
            app(RecordOutage::class)->close($d);
        }
    }

    /** Evaluate every 12 seconds, like the loop, until this many seconds after the start. */
    private function runUntil(int $seconds): void
    {
        while (now()->lt($this->start->copy()->addSeconds($seconds))) {
            app(EvaluateAlerts::class)();
            Carbon::setTestNow(now()->addSeconds(12));
        }
        Carbon::setTestNow($this->start->copy()->addSeconds($seconds));
        app(EvaluateAlerts::class)();
    }

    private function eventFor(Device $d): ?AlertEvent
    {
        return AlertEvent::where('dedupe_key', "device:{$d->id}")->latest('id')->first();
    }
}

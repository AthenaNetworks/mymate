<?php

namespace App\Support;

use App\Enums\AlertCondition;
use App\Models\AlertSuppression;
use App\Models\Device;

/**
 * The alert suppressed devices, read once per alert-evaluation run (like MaintenanceGuard). Also
 * closes entries that are over: their time is up, or their device was paused, since a paused
 * device isn't monitored and has nothing to hold.
 */
class SuppressionGuard
{
    public readonly int $outageMinutes;

    /** @var list<string> */
    private array $defaults;

    /** @var array<int, AlertSuppression> */
    private array $byDevice = [];

    public function __construct()
    {
        AlertSuppression::closeExpired();
        if (! config('mymate.demo.enabled')) { // the demo's devices are all unmonitored
            AlertSuppression::query()->whereNull('ended_at')
                ->whereIn('device_id', Device::withoutGlobalScope('visibility')->where('monitored', false)->select('id'))
                ->update(['ended_at' => now(), 'end_reason' => AlertSuppression::PAUSED]);
        }

        $settings = app(AlertSuppressionSettings::class)->all();
        $this->defaults = $settings['conditions'];
        $this->outageMinutes = $settings['outage_minutes'];
        foreach (AlertSuppression::query()->active()->get() as $entry) {
            $this->byDevice[$entry->device_id] = $entry;
        }
    }

    /** The entry holding this alert, or null when it should be sent. */
    public function holding(string $dedupeKey, AlertCondition $condition): ?AlertSuppression
    {
        if ($this->byDevice === [] || preg_match('/^device:(\d+)/', $dedupeKey, $m) !== 1) {
            return null;
        }
        $entry = $this->byDevice[(int) $m[1]] ?? null;

        return $entry?->holds($condition, $this->defaults) ? $entry : null;
    }
}

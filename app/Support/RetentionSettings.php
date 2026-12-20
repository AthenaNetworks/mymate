<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * The environment-only retention settings for resolved outages and alert events
 * (MYMATE_OUTAGES_RETENTION_DAYS / MYMATE_ALERT_EVENTS_RETENTION_DAYS). Not operator-editable on
 * purpose; Settings > Engine shows them read-only, and the prune commands read them here.
 */
class RetentionSettings
{
    public function __construct(private readonly Settings $settings) {}

    /** Days to keep resolved outages; 0 = forever. */
    public function outagesDays(): int
    {
        return max(0, (int) config('mymate.outages.retention_days', 0));
    }

    /** Days to keep resolved alert events; 0 = forever. */
    public function alertEventsDays(): int
    {
        return max(0, (int) config('mymate.alerts.events_retention_days', 0));
    }

    /** How far back map playback reaches: the hourly rollups (editable in Settings > Engine). */
    public function playbackDays(): int
    {
        return $this->settings->getInt('history.rollup_1h_days', (int) config('mymate.history.rollup_1h_days', 400));
    }

    /**
     * The warning for an outage cutoff that's newer than the oldest map playback, or null. Playback
     * reads outages to show who was down, so it would show those devices as up before the cutoff.
     */
    public function playbackWarning(CarbonInterface $cutoff): ?string
    {
        $playback = $this->playbackDays();
        if ($cutoff->lessThanOrEqualTo(now()->subDays($playback))) {
            return null;
        }

        return "Map playback keeps {$playback} days of history. Outages that ended before {$cutoff->toDateString()} "
            .'will be gone, so playback before then shows those devices as up.';
    }

    /**
     * Both settings for the read-only rows in Settings > Engine.
     *
     * @return list<array{key:string, env:string, label:string, value:int, note:string, warning:string|null}>
     */
    public function rows(): array
    {
        $outages = $this->outagesDays();
        $playback = $this->playbackDays();

        return [
            [
                'key' => 'outages.retention_days',
                'env' => 'MYMATE_OUTAGES_RETENTION_DAYS',
                'label' => 'Resolved outage retention (days)',
                'value' => $outages,
                'note' => "Pruned daily by mymate:outages:prune-resolved, which keeps each device's latest outage. "
                    ."Keep it at least {$playback} days, the hourly rollup retention, so map playback stays accurate.",
                'warning' => $outages > 0 ? $this->playbackWarning(now()->subDays($outages)) : null,
            ],
            [
                'key' => 'alerts.events_retention_days',
                'env' => 'MYMATE_ALERT_EVENTS_RETENTION_DAYS',
                'label' => 'Resolved alert event retention (days)',
                'value' => $this->alertEventsDays(),
                'note' => 'Pruned daily by mymate:alerts:prune-resolved. Pending and firing alerts are never removed.',
                'warning' => null,
            ],
        ];
    }
}

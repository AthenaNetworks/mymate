<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Engine settings: a thin repository that reads operator overrides
 * from the `settings` table, falling back to `config/mymate.php`. The loop + history
 * maintenance read through this each cycle, so a change applies without a restart.
 *
 * Only the keys in SCHEMA are operator-editable - each is genuinely read live below.
 */
class Settings
{
    /**
     * Editable tunables: config-key => [min, max, label]. Default = config("mymate.$key").
     * `section` is the Settings tab that shows it ('engine' when not given).
     */
    public const SCHEMA = [
        'ping.interval' => ['min' => 1, 'max' => 3600, 'label' => 'Up/down ping interval (seconds)'],
        'poll.interval' => ['min' => 1, 'max' => 3600, 'label' => 'Throughput poll interval (seconds)'],
        'poll.discover_interval' => ['min' => 60, 'max' => 86400, 'label' => 'Interface re-discovery interval (seconds)'],
        'discovery.check_interval' => ['min' => 5, 'max' => 3600, 'label' => 'Discovery scan-check interval (seconds)'],
        'history.retention_days' => ['min' => 1, 'max' => 365, 'label' => 'Recent-history retention (days)'],
        // Long-term rollups (GitHub #28). 5m is the source the hourly tier is built from, so it
        // has to outlive a day or two of the rollup job being down.
        'history.rollup_5m_days' => ['min' => 2, 'max' => 365, 'label' => '5-minute rollup retention (days)'],
        'history.rollup_1h_days' => ['min' => 1, 'max' => 3650, 'label' => 'Hourly rollup retention (days)'],
        'syslog.retention_days' => ['min' => 1, 'max' => 365, 'label' => 'Syslog retention (days)'],
        // The Geo page's backup refresh (read by the browser through /api/map-config). 0 is
        // allowed outside the range and means off: live updates still carry status.
        'geomap.refresh_interval' => [
            'min' => 30, 'max' => 3600, 'zero_off' => true, 'section' => 'geomap',
            'label' => 'Geo map backup refresh interval (seconds)',
            'hint' => "0 turns it off. Device status updates live either way; this catches new devices and other people's edits.",
        ],
    ];

    /** DB override if present, else the config/mymate.php default. */
    public function get(string $key, mixed $default = null): mixed
    {
        $row = Setting::where('key', $key)->first();

        return $row !== null ? $row->value : config("mymate.$key", $default);
    }

    public function getInt(string $key, int $default): int
    {
        return (int) $this->get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * Effective value (override or default) + meta for every editable key - the UI form.
     *
     * `zero_off`: 0 is also accepted, outside min..max, and means off. `hint`: a line shown under
     * the field, or null. `section`: the Settings tab it belongs on.
     *
     * @return list<array{key:string, value:int, label:string, min:int, max:int, zero_off:bool, hint:?string, section:string}>
     */
    public function effective(): array
    {
        $out = [];
        foreach (self::SCHEMA as $key => $meta) {
            $out[] = [
                'key' => $key,
                'value' => (int) $this->get($key, 0),
                'label' => $meta['label'],
                'min' => $meta['min'],
                'max' => $meta['max'],
                'zero_off' => $meta['zero_off'] ?? false,
                'hint' => $meta['hint'] ?? null,
                'section' => $meta['section'] ?? 'engine',
            ];
        }

        return $out;
    }
}

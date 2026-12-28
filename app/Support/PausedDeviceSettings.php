<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Where paused devices (polling off, so their status is a frozen leftover) appear. App-wide, set by
 * an admin in Settings > Geo map and stored in one `settings` row (key {@see self::KEY}).
 *
 * The defaults keep what each view did before the setting existed: the Geo page leaves paused
 * devices off, and shared wallboards show them (now drawn as paused).
 */
class PausedDeviceSettings
{
    private const KEY = 'display.paused_devices';

    private const DEFAULTS = ['geo_map' => false, 'wallboards' => true];

    public function showOnGeoMap(): bool
    {
        return $this->all()['geo_map'];
    }

    public function showOnWallboards(): bool
    {
        return $this->all()['wallboards'];
    }

    /** @return array{geo_map: bool, wallboards: bool} */
    public function all(): array
    {
        $raw = Setting::where('key', self::KEY)->first()?->value;
        $raw = is_array($raw) ? $raw : [];

        return [
            'geo_map' => (bool) ($raw['geo_map'] ?? self::DEFAULTS['geo_map']),
            'wallboards' => (bool) ($raw['wallboards'] ?? self::DEFAULTS['wallboards']),
        ];
    }

    /**
     * @param  array{geo_map?: bool, wallboards?: bool}  $changes  only the keys given change
     * @return array{geo_map: bool, wallboards: bool}
     */
    public function update(array $changes): array
    {
        $next = array_merge($this->all(), array_map('boolval', array_intersect_key($changes, self::DEFAULTS)));
        Setting::updateOrCreate(['key' => self::KEY], ['value' => $next, 'type' => 'json']);

        return $next;
    }
}

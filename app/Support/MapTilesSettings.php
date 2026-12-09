<?php

namespace App\Support;

use App\Models\Setting;

/**
 * How the Geo map tiles look by default, for everyone: `auto` (darkened in the dark theme),
 * `light` or `dark`. Used by the Geo page, geographic mode and wallboards.
 *
 * Three layers, the last one set wins:
 *  1. MYMATE_MAP_TILES (`mymate.map.tiles`), the environment default;
 *  2. an admin's choice in Settings > Geo map, stored in one `settings` row ({@see self::KEY});
 *  3. a browser's own pick from the map's settings button, kept in that browser (never here).
 */
class MapTilesSettings
{
    public const KEY = 'geomap.tiles';

    public const MODES = ['auto', 'light', 'dark'];

    /** The environment default; anything unrecognised is `auto`. */
    public function environmentDefault(): string
    {
        return self::normalise(config('mymate.map.tiles')) ?? 'auto';
    }

    /** The admin's choice, or null when they haven't made one (or it's no longer valid). */
    public function saved(): ?string
    {
        return self::normalise(Setting::where('key', self::KEY)->first()?->value);
    }

    /** What everyone gets: the admin's choice, else the environment default. */
    public function current(): string
    {
        return $this->saved() ?? $this->environmentDefault();
    }

    /** Save the admin's choice; null goes back to the environment default. */
    public function set(?string $mode): void
    {
        $mode = self::normalise($mode);
        if ($mode === null) {
            Setting::where('key', self::KEY)->delete();

            return;
        }
        Setting::updateOrCreate(['key' => self::KEY], ['value' => $mode, 'type' => 'string']);
    }

    /** @return array{tiles: string, environment_default: string, overridden: bool} */
    public function view(): array
    {
        return [
            'tiles' => $this->current(),
            'environment_default' => $this->environmentDefault(),
            'overridden' => $this->saved() !== null,
        ];
    }

    private static function normalise(mixed $mode): ?string
    {
        $mode = is_string($mode) ? strtolower(trim($mode)) : null;

        return in_array($mode, self::MODES, true) ? $mode : null;
    }
}

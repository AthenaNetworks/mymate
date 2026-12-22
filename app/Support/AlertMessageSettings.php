<?php

namespace App\Support;

use App\Models\Setting;

/**
 * App-wide settings for formatted alert messages. For now one value: the time zone that times in
 * messages are written in (the server runs in UTC, and the people reading an email aren't in the
 * browser that shows the app). Kept in one `settings` row like {@see MailSettings}.
 */
class AlertMessageSettings
{
    private const KEY = 'alerts.messages';

    public function timezone(): string
    {
        $tz = $this->raw()['timezone'] ?? null;

        return is_string($tz) && self::validTimezone($tz) ? $tz : (string) config('app.timezone', 'UTC');
    }

    /** @return array{timezone: string} */
    public function publicView(): array
    {
        return ['timezone' => $this->timezone()];
    }

    public function save(string $timezone): void
    {
        Setting::updateOrCreate(['key' => self::KEY], ['value' => ['timezone' => $timezone]]);
    }

    public static function validTimezone(string $tz): bool
    {
        // With the older aliases: browsers still list some (Asia/Calcutta, Africa/Asmera).
        return in_array($tz, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    /** @return array<string, mixed> */
    private function raw(): array
    {
        $value = Setting::where('key', self::KEY)->first()?->value;

        return is_array($value) ? $value : [];
    }
}

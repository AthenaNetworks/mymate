<?php

namespace App\Support;

use App\Enums\AlertCondition;
use App\Models\Setting;

/**
 * Defaults for alert suppressed devices, one set for the whole app: which alert types are held
 * (unless an entry has its own list), how long a device has to stay down before it's reported
 * anyway, and whether flapping devices are added by themselves.
 */
class AlertSuppressionSettings
{
    private const KEY = 'alert.suppression';

    /**
     * The types to choose from. Only alerts about one device can be held: a link's belongs to two,
     * and an agent's or a new discovery's to none.
     */
    public const CONDITIONS = [
        AlertCondition::DeviceDown, AlertCondition::InterfaceDown, AlertCondition::ProbeDown,
        AlertCondition::ProbeSlow, AlertCondition::PollFailed, AlertCondition::HighMetric,
        AlertCondition::OpticalPower, AlertCondition::SyslogMatch, AlertCondition::BackupFailed,
        AlertCondition::UpgradeFailed, AlertCondition::ConnectionHealth, AlertCondition::SiteHealth,
    ];

    private const DEFAULT_CONDITIONS = ['device_down', 'interface_down', 'probe_down', 'probe_slow', 'poll_failed'];

    private const DEFAULT_OUTAGE_MINUTES = 15;

    /** A flapping device's entry ends after this long without another drop. */
    private const DEFAULT_QUIET_MINUTES = 120;

    /** One that keeps flapping is reported again after this long, and its entry starts over. */
    private const DEFAULT_MAX_HOURS = 24;

    /** @return list<string> */
    public static function choices(): array
    {
        return array_map(fn (AlertCondition $c) => $c->value, self::CONDITIONS);
    }

    /** @return array{conditions: list<string>, outage_minutes: int, flapping_enabled: bool, flapping_quiet_minutes: int, flapping_max_hours: int} */
    public function all(): array
    {
        $saved = Setting::where('key', self::KEY)->first()?->value ?? [];

        return [
            'conditions' => array_values(array_intersect(self::choices(), $saved['conditions'] ?? self::DEFAULT_CONDITIONS)),
            'outage_minutes' => max(1, (int) ($saved['outage_minutes'] ?? self::DEFAULT_OUTAGE_MINUTES)),
            'flapping_enabled' => (bool) ($saved['flapping_enabled'] ?? false),
            'flapping_quiet_minutes' => max(1, (int) ($saved['flapping_quiet_minutes'] ?? self::DEFAULT_QUIET_MINUTES)),
            'flapping_max_hours' => max(1, (int) ($saved['flapping_max_hours'] ?? self::DEFAULT_MAX_HOURS)),
        ];
    }

    /** @return list<string> */
    public function conditions(): array
    {
        return $this->all()['conditions'];
    }

    /**
     * What isn't given keeps its value.
     *
     * @param  array{conditions?: list<string>, outage_minutes?: int, flapping_enabled?: bool, flapping_quiet_minutes?: int, flapping_max_hours?: int}  $value
     * @return array{conditions: list<string>, outage_minutes: int, flapping_enabled: bool, flapping_quiet_minutes: int, flapping_max_hours: int}
     */
    public function save(array $value): array
    {
        $value += $this->all();
        Setting::updateOrCreate(['key' => self::KEY], ['value' => [
            'conditions' => array_values($value['conditions']),
            'outage_minutes' => (int) $value['outage_minutes'],
            'flapping_enabled' => (bool) $value['flapping_enabled'],
            'flapping_quiet_minutes' => (int) $value['flapping_quiet_minutes'],
            'flapping_max_hours' => (int) $value['flapping_max_hours'],
        ], 'type' => 'json']);

        return $this->all();
    }
}

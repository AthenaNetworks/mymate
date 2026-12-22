<?php

namespace App\Support;

use App\Enums\AlertCondition;
use App\Models\Setting;

/**
 * Defaults for alert suppressed devices, one set for the whole app: which alert types are held
 * (unless an entry has its own list), and how long a device has to stay down before it's reported
 * anyway.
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

    /** @return list<string> */
    public static function choices(): array
    {
        return array_map(fn (AlertCondition $c) => $c->value, self::CONDITIONS);
    }

    /** @return array{conditions: list<string>, outage_minutes: int} */
    public function all(): array
    {
        $saved = Setting::where('key', self::KEY)->first()?->value ?? [];

        return [
            'conditions' => array_values(array_intersect(self::choices(), $saved['conditions'] ?? self::DEFAULT_CONDITIONS)),
            'outage_minutes' => max(1, (int) ($saved['outage_minutes'] ?? self::DEFAULT_OUTAGE_MINUTES)),
        ];
    }

    /** @return list<string> */
    public function conditions(): array
    {
        return $this->all()['conditions'];
    }

    /**
     * @param  array{conditions: list<string>, outage_minutes: int}  $value
     * @return array{conditions: list<string>, outage_minutes: int}
     */
    public function save(array $value): array
    {
        Setting::updateOrCreate(['key' => self::KEY], ['value' => [
            'conditions' => array_values($value['conditions']),
            'outage_minutes' => (int) $value['outage_minutes'],
        ], 'type' => 'json']);

        return $this->all();
    }
}

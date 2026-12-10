<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Settings for pushing syslog config to devices (FR-43), stored as one `settings` row like the
 * mail and backup settings:
 *  - advertise_address: the IP devices should send syslog to. The server can't work this out
 *    (NAT, VPNs, cloud private addresses), so without it automatic setup is off.
 *  - advertise_port: the port they send to, 514 unless the operator says otherwise.
 *  - auto_setup: set up syslog on each RouterOS device as it's added (by hand or from discovery).
 */
class SyslogSettings
{
    public const KEY = 'syslog.setup';

    /** @return array{advertise_address:?string, advertise_port:int, auto_setup:bool} */
    public function get(): array
    {
        $raw = Setting::where('key', self::KEY)->value('value');
        $v = is_array($raw) ? $raw : [];

        return [
            'advertise_address' => isset($v['advertise_address']) && $v['advertise_address'] !== '' ? (string) $v['advertise_address'] : null,
            'advertise_port' => (int) ($v['advertise_port'] ?? 514),
            'auto_setup' => (bool) ($v['auto_setup'] ?? false),
        ];
    }

    /** @param  array{advertise_address:?string, advertise_port:int, auto_setup:bool}  $values */
    public function save(array $values): void
    {
        Setting::updateOrCreate(['key' => self::KEY], ['value' => $values]);
    }
}

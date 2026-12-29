<?php

namespace App\Actions\Polling;

use App\Models\InterfaceSpeedChange;
use App\Models\NetworkInterface;
use App\Support\EngineLog;

/**
 * Keep the port speed history (interface_speed_changes) as discovery and agents write
 * interfaces.speed_mbps. Hooked on the model, so every path that saves a port is covered.
 *
 * A port that is down often reads as 0 or no speed at all. Those readings are ignored: they say
 * nothing about what the port negotiates, and recording them would log every flap. Each real
 * speed is compared with the last real speed in the history instead, so 1000 -> down -> 100 is
 * recorded as one change from 1000 to 100.
 */
class RecordSpeedChange
{
    public function __invoke(NetworkInterface $interface): void
    {
        $new = self::known($interface->speed_mbps);
        if ($new === null) {
            return;
        }

        $last = InterfaceSpeedChange::query()
            ->where('interface_id', $interface->id)
            ->orderByDesc('changed_at')
            ->orderByDesc('id')
            ->value('new_speed_mbps');
        // A port saved before the history existed and missed by the seed: fall back to what it
        // held before this save.
        $last ??= $interface->wasRecentlyCreated ? null : self::known($interface->getOriginal('speed_mbps'));

        if ($last !== null && (int) $last === $new) {
            return;
        }

        InterfaceSpeedChange::create([
            'interface_id' => $interface->id,
            'device_id' => $interface->device_id,
            'old_speed_mbps' => $last,
            'new_speed_mbps' => $new,
            'changed_at' => now(),
        ]);

        if ($last !== null) {
            EngineLog::info('interface: speed changed', [
                'device_id' => $interface->device_id,
                'interface_id' => $interface->id,
                'interface' => $interface->name,
                'from_mbps' => (int) $last,
                'to_mbps' => $new,
            ]);
        }
    }

    private static function known(mixed $speed): ?int
    {
        return is_numeric($speed) && (int) $speed > 0 ? (int) $speed : null;
    }
}

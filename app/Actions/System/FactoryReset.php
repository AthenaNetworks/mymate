<?php

namespace App\Actions\System;

use App\Actions\History\HistoryFamilies;
use App\Actions\History\HistoryTiers;
use App\Http\Controllers\Api\MapBackgroundController;
use App\Models\Map;
use App\Models\User;
use App\Support\EngineLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Wipe every scrap of monitoring data - devices, interfaces, links, maps, credentials,
 * agents, alerting, sensors, history - and keep only the admin account(s), returning the
 * install to a fresh-out-of-the-box state. Infrastructure tables (migrations, cache, queue,
 * settings, sessions/tokens) are left intact so the app keeps running and the admin stays
 * logged in. Deliberately destructive: guard every caller behind an admin + confirmation.
 */
class FactoryReset
{
    /**
     * Operational tables cleared on reset. TRUNCATE ... CASCADE also empties any table with a
     * foreign key into one of these, so the list only needs the roots; RESTART IDENTITY resets
     * the id sequences so the fresh install counts from 1 again.
     */
    private const TABLES = [
        'agents',
        'alert_events',
        'alert_policies',
        'alert_policy_transport',
        'alert_transports',
        'audit_logs',
        'credentials',
        'device_map_positions',
        'device_metric_samples',
        'device_storages',
        'device_upgrades',
        'devices',
        'discovery_candidates',
        'import_runs',
        'interface_samples',
        'interfaces',
        'links',
        'maintenance_windows',
        'map_link_positions',
        'maps',
        'outages',
        'ping_samples',
        'routeros_packages',
        'sensor_readings',
        'sensor_samples',
        'sensors',
        'subnets',
    ];

    /** The long-term history tiers (GitHub #28) and their progress go with the raw samples. */
    private static function rollupTables(): array
    {
        // raw tables are listed too so a family added later (cpu, storage, optical) is never missed
        $tables = ['history_rollup_state', ...HistoryFamilies::rawTables()];
        foreach (array_keys(HistoryFamilies::FAMILIES) as $family) {
            foreach (array_keys(HistoryTiers::ROLLUPS) as $tier) {
                $tables[] = HistoryFamilies::rollupTable($family, $tier);
            }
        }

        return $tables;
    }

    public function __invoke(): void
    {
        DB::transaction(function (): void {
            DB::statement('TRUNCATE '.implode(', ', array_unique([...self::TABLES, ...self::rollupTables()])).' RESTART IDENTITY CASCADE');

            // Operators are wiped with everything else; only admin accounts survive so whoever
            // triggered the reset stays able to log in and rebuild the fleet.
            User::query()->where('is_admin', false)->delete();

            // Re-seed the default "Main" map (matches the install migration). The app assumes one
            // always exists - new devices are placed on it, and the map view targets it - so a
            // reset must leave a usable blank default rather than zero maps.
            Map::create(['name' => 'Main', 'is_default' => true, 'position' => 0]);
        });

        // Map background images (GitHub #37) live on disk, not in the tables above.
        Storage::disk('local')->deleteDirectory(MapBackgroundController::DIR);

        EngineLog::warning('factory reset: all monitoring data cleared, admin accounts retained');
    }
}

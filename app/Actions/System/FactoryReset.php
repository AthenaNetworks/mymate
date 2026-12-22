<?php

namespace App\Actions\System;

use App\Actions\Backup\PurgeBackupEngine;
use App\Actions\History\HistoryFamilies;
use App\Actions\History\HistoryTiers;
use App\Actions\Upgrade\FetchRouterosPackage;
use App\Http\Controllers\Api\MapBackgroundController;
use App\Models\ImageAsset;
use App\Models\Map;
use App\Models\User;
use App\Support\BackupSettings;
use App\Support\EngineLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Wipe every scrap of monitoring data - devices, interfaces, links, maps, sites, credentials,
 * agents, alerting, sensors, history - and keep only the admin account(s), returning the
 * install to a fresh-out-of-the-box state. Infrastructure tables (migrations, cache, queue,
 * settings, sessions/tokens) are left intact so the app keeps running and the admin stays
 * logged in. Deliberately destructive: guard every caller behind an admin + confirmation.
 *
 * It reaches past the tables too: uploaded files, the default SSH login kept in Settings, and
 * what My Mate handed to the Rusted backup engine (device configs and the logins to fetch them).
 *
 * Deliberately kept: the `command_runs` audit trail (who ran which command), user groups (the
 * sign-in settings that survive point at them, and without a group a new SSO operator could see
 * more, not less), and the settings themselves.
 */
class FactoryReset
{
    /**
     * Operational tables cleared on reset. TRUNCATE ... CASCADE also empties any table with a
     * foreign key into one of these, so the list only needs the roots.
     *
     * The id sequences are NOT restarted. Ids are how the outside world knows a row - the backup
     * engine files a device's configs under "mymate-{id}" and keeps their history in git, the
     * agent hub keys live sockets by agent id, cache locks are keyed by device id - so counting
     * from 1 again handed a new device the stored configs of the old device with that id. A
     * reset that carries on counting can't, even when the engine was unreachable during the
     * reset and still holds the old entries.
     */
    private const TABLES = [
        'agents',
        'alert_events',
        'alert_policies',
        'alert_suppressions',
        'alert_policy_transport',
        'alert_transports',
        'credentials',
        'device_map_positions',
        'device_metric_samples',
        'device_storages',
        'device_upgrades',
        'devices',
        'discovery_candidates',
        'graphs',
        'image_assets',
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
        'sites',
        'subnets',
    ];

    /**
     * What those tables leave on the private disk: map backgrounds (GitHub #37), the image
     * library, cached RouterOS packages, and uploaded Dude databases with the CSVs extracted
     * from them (device logins in clear text).
     */
    private const DIRECTORIES = [
        MapBackgroundController::DIR,
        ImageAsset::DIR,
        FetchRouterosPackage::DIR,
        'imports',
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
            DB::statement('TRUNCATE '.implode(', ', array_unique([...self::TABLES, ...self::rollupTables()])).' CASCADE');

            // Saved SSH commands go too - row by row, because TRUNCATE ... CASCADE would take the
            // command_runs audit trail (which points at them) along. Soft-deleted ones included.
            DB::table('command_templates')->delete();

            // Operators are wiped with everything else; only admin accounts survive so whoever
            // triggered the reset stays able to log in and rebuild the fleet.
            User::query()->where('is_admin', false)->delete();

            // "Every credential" includes the default SSH login for backups, which lives in
            // Settings. The engine's own URL and token stay, like the rest of the settings.
            app(BackupSettings::class)->forgetDefaultSshCredential();

            // Re-seed the default "Main" map (matches the install migration). The app assumes one
            // always exists - new devices are placed on it, and the map view targets it - so a
            // reset must leave a usable blank default rather than zero maps.
            Map::create(['name' => 'Main', 'is_default' => true, 'position' => 0]);
        });

        // Files live on disk, not in the tables above, and a TRUNCATE fires no model events.
        foreach (self::DIRECTORIES as $directory) {
            Storage::disk('local')->deleteDirectory($directory);
        }

        // The backup engine holds the devices' stored configs and SSH logins. After the commit,
        // so a reset that fails removes nothing there; best-effort, so the engine being down
        // doesn't stop the reset (it logs what it could not remove).
        app(PurgeBackupEngine::class)->everything();

        EngineLog::warning('factory reset: all monitoring data cleared, admin accounts retained');
    }
}

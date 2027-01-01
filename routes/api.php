<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AlertEventController;
use App\Http\Controllers\Api\AlertPolicyController;
use App\Http\Controllers\Api\AlertTransportController;
use App\Http\Controllers\Api\ApiTokenController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AvailabilityController;
use App\Http\Controllers\Api\BackupSettingController;
use App\Http\Controllers\Api\CmrSettingController;
use App\Http\Controllers\Api\CommandRunController;
use App\Http\Controllers\Api\CommandTemplateController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\CredentialController;
use App\Http\Controllers\Api\DeviceBackupController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DeviceHealthController;
use App\Http\Controllers\Api\DeviceHistoryController;
use App\Http\Controllers\Api\DeviceIconController;
use App\Http\Controllers\Api\DeviceNeighborController;
use App\Http\Controllers\Api\DiscoverDeviceController;
use App\Http\Controllers\Api\DiscoveryCandidateController;
use App\Http\Controllers\Api\FactoryResetController;
use App\Http\Controllers\Api\GeoController;
use App\Http\Controllers\Api\GraphController;
use App\Http\Controllers\Api\GraphSettingController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\ImageAssetController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\InterfaceController;
use App\Http\Controllers\Api\InterfaceSampleController;
use App\Http\Controllers\Api\LibreNmsImportController;
use App\Http\Controllers\Api\LinkController;
use App\Http\Controllers\Api\LinkSuggestionController;
use App\Http\Controllers\Api\MailSettingController;
use App\Http\Controllers\Api\MaintenanceWindowController;
use App\Http\Controllers\Api\MapAvailabilityController;
use App\Http\Controllers\Api\MapBackgroundController;
use App\Http\Controllers\Api\MapController;
use App\Http\Controllers\Api\MapPlaybackController;
use App\Http\Controllers\Api\MapShareController;
use App\Http\Controllers\Api\OutageController;
use App\Http\Controllers\Api\OutageInsightController;
use App\Http\Controllers\Api\PlaceController;
use App\Http\Controllers\Api\PasskeyController;
use App\Http\Controllers\Api\PollingLoadController;
use App\Http\Controllers\Api\ProbeController;
use App\Http\Controllers\Api\PublicWallController;
use App\Http\Controllers\Api\RouterosUpgradeController;
use App\Http\Controllers\Api\SecuritySettingController;
use App\Http\Controllers\Api\ScopePreviewController;
use App\Http\Controllers\Api\SensorController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\SiteKindController;
use App\Http\Controllers\Api\SiteSuggestionController;
use App\Http\Controllers\Api\SiteLinkController;
use App\Http\Controllers\Api\SsoSettingController;
use App\Http\Controllers\Api\SubnetController;
use App\Http\Controllers\Api\SyslogController;
use App\Http\Controllers\Api\SystemStatusController;
use App\Http\Controllers\Api\Tools\LookingGlassController;
use App\Http\Controllers\Api\Tools\ToolsController;
use App\Http\Controllers\Api\TopologyChangeController;
use App\Http\Controllers\Api\SmokeshowController;
use App\Http\Controllers\Api\TopologyController;
use App\Http\Controllers\Api\TopologyMarkController;
use App\Http\Controllers\Api\TraceController;
use App\Http\Controllers\Api\UpdateCheckController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserGroupController;
use App\Http\Controllers\Api\WallEmbedSettingController;
use App\Http\Controllers\Api\PausedDeviceSettingController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsurePasskeyVerified;
use App\Http\Middleware\RestrictedAccess;
use App\Http\Middleware\RestrictWritesToAdmins;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// --- Public ---------------------------------------------------------------
// Ops health probe (DB + Redis) - 200 healthy / 503 degraded. Stays
// public so a load-balancer can probe it without credentials.
Route::get('health', HealthController::class)->name('health');

// Public "contact sales" form (sales demo). No auth - an anonymous visitor may submit;
// rate-limited to deter abuse. The controller 404s unless demo mode is on.
Route::post('contact', [ContactController::class, 'store'])->middleware('throttle:5,1')->name('contact');

// Public wallboard (GitHub #15): an unguessable per-map share token grants a read-only,
// no-login view of one map. Token-gated, read-only, and rate-limited. The payload is a
// whitelist - no addresses or credentials cross this boundary (see PublicWallController).
// No Sanctum stateful layer here: these never need a session, and inside a third-party iframe the
// browser won't send the (SameSite=lax) session cookie anyway, so each 5s poll would otherwise
// mint a fresh throwaway session in Redis.
Route::middleware('throttle:120,1')->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->prefix('public/wall/{token}')
    ->where(['token' => '[A-Za-z0-9]+'])->group(function (): void {
        Route::get('map', [PublicWallController::class, 'map'])->name('public.wall.map');
        Route::get('devices', [PublicWallController::class, 'devices'])->name('public.wall.devices');
        Route::get('devices/{device}/icon', [PublicWallController::class, 'icon'])->name('public.wall.icon');
        Route::get('device-icons', [PublicWallController::class, 'iconByModel'])->name('public.wall.icon-by-model');
        Route::get('links', [PublicWallController::class, 'links'])->name('public.wall.links');
        Route::get('map-config', [PublicWallController::class, 'mapConfig'])->name('public.wall.map-config');
        Route::get('background', [PublicWallController::class, 'background'])->name('public.wall.background');
        Route::get('images/{imageAsset}', [PublicWallController::class, 'image'])->name('public.wall.image');
    });

// Login/logout live on the web group (session + CSRF) - see routes/web.php.

// --- Authenticated (everything else) --------------------------------------
// `RestrictWritesToAdmins` makes non-admin operators read-only across the whole API
// - GETs pass, any write from a non-admin is 403 (except their own password).
Route::middleware(['auth:sanctum', EnsureAccountActive::class, EnsurePasskeyVerified::class, RestrictWritesToAdmins::class, RestrictedAccess::class])->group(function (): void {
    Route::get('user', [AuthController::class, 'user'])->name('user');

    // Passkeys (WebAuthn): self-service second factor + management. Allowlisted in
    // EnsurePasskeyVerified (they're how a not-yet-verified operator gets verified) and exempt from
    // the read-only rule (every operator manages their own).
    Route::prefix('passkeys')->middleware('throttle:12,1')->group(function (): void {
        Route::post('register/options', [PasskeyController::class, 'registerOptions'])->name('passkeys.register.options');
        Route::post('register', [PasskeyController::class, 'register'])->name('passkeys.register');
        Route::post('verify/options', [PasskeyController::class, 'verifyOptions'])->name('passkeys.verify.options');
        Route::post('verify', [PasskeyController::class, 'verify'])->name('passkeys.verify');
        Route::get('/', [PasskeyController::class, 'index'])->name('passkeys.index');
        Route::delete('{passkey}', [PasskeyController::class, 'destroy'])->whereNumber('passkey')->name('passkeys.destroy');
        Route::post('recovery-codes', [PasskeyController::class, 'recoveryCodes'])->name('passkeys.recovery-codes');
        Route::post('recover', [PasskeyController::class, 'recover'])->name('passkeys.recover'); // own limiter, see the controller
    });

    // Authentication policy (admin): the mandatory-passkey toggle + affected-operator count.
    Route::middleware('admin')->group(function (): void {
        Route::get('settings/security', [SecuritySettingController::class, 'show'])->name('settings.security.show');
        Route::put('settings/security', [SecuritySettingController::class, 'update'])->name('settings.security.update');
        // Origins allowed to embed the public wallboard in an iframe (GitHub #15).
        Route::get('settings/wall-embed', [WallEmbedSettingController::class, 'show'])->name('settings.wall-embed.show');
        Route::put('settings/wall-embed', [WallEmbedSettingController::class, 'update'])->name('settings.wall-embed.update');
        // Whether paused devices show on the Geo page and on shared wallboards.
        Route::get('settings/paused-devices', [PausedDeviceSettingController::class, 'show'])->name('settings.paused-devices.show');
        Route::put('settings/paused-devices', [PausedDeviceSettingController::class, 'update'])->name('settings.paused-devices.update');
        // Single sign-on (OpenID Connect / Entra ID). The client secret is write-only.
        Route::get('settings/sso', [SsoSettingController::class, 'show'])->name('settings.sso.show');
        Route::put('settings/sso', [SsoSettingController::class, 'update'])->name('settings.sso.update');
        Route::post('settings/sso/test', [SsoSettingController::class, 'test'])->middleware('throttle:10,1')->name('settings.sso.test');
        // How busy the poll workers and shards are (read-only, Settings > Engine).
        Route::get('settings/polling-load', PollingLoadController::class)->middleware('throttle:60,1')->name('settings.polling-load');
    });

    // Is a newer release out? Cached; ?fresh=1 forces a re-check (rate-limited).
    Route::get('update-check', UpdateCheckController::class)
        ->middleware('throttle:20,1')->name('update-check');
    // Geo overlay: tile config + a server-side geocoder proxy (GitHub #11).
    Route::get('map-config', [GeoController::class, 'config'])->name('map.config');
    // Compact placed-device feed for the geo map (id/name/address/type/status/site/coords only).
    Route::get('geo/devices', [GeoController::class, 'devices'])->name('geo.devices');
    // Site-to-site backhaul links (coordinate pairs) for the geo map.
    Route::get('geo/backhauls', [GeoController::class, 'backhauls'])->name('geo.backhauls');
    Route::get('geocode', [GeoController::class, 'geocode'])
        ->middleware('throttle:30,1')->name('geocode');
    // System status board (db/redis/workers/polling/websockets/backups) for Settings.
    Route::get('system-status', SystemStatusController::class)
        ->middleware('throttle:60,1')->name('system-status');
    // Self-service password change.
    Route::put('account/password', [AuthController::class, 'updatePassword'])
        ->middleware('throttle:6,1')->name('account.password.update');

    // Personal API keys (self-service). A bearer token authenticates as its owner, so it's
    // scoped to that operator's own access - see ApiTokenController.
    Route::get('api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
    Route::post('api-tokens', [ApiTokenController::class, 'store'])
        ->middleware('throttle:10,1')->name('api-tokens.store');
    Route::delete('api-tokens/{id}', [ApiTokenController::class, 'destroy'])
        ->whereNumber('id')->name('api-tokens.destroy');

    // Operator accounts. Any authenticated operator can *view* the roster
    // (the controller shapes the payload by tier - non-admins get no sensitive fields);
    // creating/editing/deleting is admin-only.
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::middleware(['admin', 'throttle:10,1'])->group(function (): void {
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        // An operator who has lost their passkeys: remove them so they can set up new ones.
        Route::post('users/{user}/passkeys/reset', [UserController::class, 'resetPasskeys'])->name('users.passkeys.reset');
    });

    // Operator groups (GitHub #28). Admin-only end to end, reads included - membership and the
    // map set decide what people can see, so a non-admin has no business listing them either.
    Route::middleware(['admin', 'throttle:30,1'])->group(function (): void {
        Route::get('user-groups', [UserGroupController::class, 'index'])->name('user-groups.index');
        Route::post('user-groups', [UserGroupController::class, 'store'])->name('user-groups.store');
        Route::put('user-groups/{userGroup}', [UserGroupController::class, 'update'])->name('user-groups.update');
        Route::delete('user-groups/{userGroup}', [UserGroupController::class, 'destroy'])->name('user-groups.destroy');
    });

    // Danger zone: wipe all monitoring data, keep only admin accounts. Admin-only + password-
    // confirmed in the controller, and tightly rate-limited.
    Route::post('system/factory-reset', [FactoryResetController::class, 'store'])
        ->middleware(['admin', 'throttle:3,10'])->name('system.factory-reset');

    // Device CRUD + map position.
    Route::patch('devices/{device}/position', [DeviceController::class, 'updatePosition'])
        ->name('devices.position');
    // Take a device off every map at once (Devices list bulk action). A write, so
    // RestrictWritesToAdmins keeps it admin-only.
    Route::delete('devices/{device}/map-positions', [DeviceController::class, 'unplace'])
        ->name('devices.map-positions.destroy');
    // Hand a hand-placed device back to its SNMP location (GitHub #22). A write, so admin-only.
    Route::post('devices/{device}/use-snmp-location', [DeviceController::class, 'useSnmpLocation'])
        ->name('devices.use-snmp-location');
    // Bulk firmware upgrade - one isolated job per device. Before the
    // resource so `devices/upgrade` isn't shadowed by `devices/{device}`.
    // Dry-run the dependency checks first; both before the resource.
    Route::post('devices/upgrade/preflight', [DeviceController::class, 'upgradePreflight'])
        ->middleware('throttle:10,1')->name('devices.upgrade.preflight');
    Route::post('devices/upgrade', [DeviceController::class, 'upgrade'])
        ->middleware('throttle:10,1')->name('devices.upgrade');
    // One set of changes to many devices, all or nothing (Devices list + map multi-select).
    // A write, so admin-only. Before the resource so `devices/bulk` isn't read as a device id.
    Route::patch('devices/bulk', [DeviceController::class, 'bulkUpdate'])
        ->middleware('throttle:30,1')->name('devices.bulk-update');
    // Up/down/unknown tallies for the header (GitHub #22). Also before the resource.
    Route::get('devices/stats', [DeviceController::class, 'stats'])->name('devices.stats');
    Route::get('devices/versions', [DeviceController::class, 'versions'])->name('devices.versions');
    Route::apiResource('devices', DeviceController::class);

    // A device's interfaces (link binder picks each end from these).
    Route::get('devices/{device}/interfaces', [InterfaceController::class, 'index'])
        ->name('devices.interfaces');
    // On-demand interface (re)discovery - when a device shows no
    // interfaces, an operator can trigger discovery instead of waiting for the loop.
    Route::post('devices/{device}/discover', DiscoverDeviceController::class)
        ->middleware('throttle:10,1')->name('devices.discover');
    // Interface speed is read-only from SNMP - the bandwidth override
    // moved to the link (PUT /links/{link}); there's no longer an interface write path.

    // Device config backups - control plane for the Rusted engine.
    // Config (opt-in + driver) and "back up now" are writes (admin-only via the group);
    // history + the version list are read-through proxies any operator can view; the config text
    // itself (latest, an old version, a diff) is admin-only, since a device config can carry
    // secrets (v6 exports, community strings, hashes). `run` is rate-limited (each hit SSHes to the
    // device via Rusted).
    Route::put('devices/{device}/backup-config', [DeviceBackupController::class, 'config'])
        ->name('devices.backup.config');
    Route::post('devices/{device}/backups', [DeviceBackupController::class, 'run'])
        ->middleware('throttle:10,1')->name('devices.backups.run');
    // Bootstrap key-based SSH on a MikroTik over the API (installs a generated key).
    Route::post('devices/{device}/provision-ssh-key', [DeviceBackupController::class, 'provisionKey'])
        ->middleware('throttle:6,1')->name('devices.provision-ssh-key');
    Route::get('devices/{device}/backups', [DeviceBackupController::class, 'history'])
        ->name('devices.backups.history');
    // Git-backed version history + view an old version + diff between versions.
    Route::get('devices/{device}/backups/versions', [DeviceBackupController::class, 'versions'])
        ->name('devices.backups.versions');
    Route::middleware('admin')->group(function (): void {
        Route::get('devices/{device}/backups/latest', [DeviceBackupController::class, 'latest'])
            ->name('devices.backups.latest');
        Route::get('devices/{device}/backups/config', [DeviceBackupController::class, 'configAt'])
            ->name('devices.backups.config-at');
        Route::get('devices/{device}/backups/diff', [DeviceBackupController::class, 'diff'])
            ->name('devices.backups.diff');
    });

    // Admin-only SSH command runs. Each selected device receives its own queued job;
    // results live briefly in the same ToolRun cache used by diagnostics.
    Route::get('command-templates', [CommandTemplateController::class, 'index'])
        ->middleware('admin')->name('command-templates.index');
    Route::post('command-templates', [CommandTemplateController::class, 'store'])
        ->middleware('admin')->name('command-templates.store');
    Route::put('command-templates/{commandTemplate}', [CommandTemplateController::class, 'update'])
        ->middleware('admin')->name('command-templates.update');
    Route::delete('command-templates/{commandTemplate}', [CommandTemplateController::class, 'destroy'])
        ->middleware('admin')->name('command-templates.destroy');
    Route::post('command-runs', [CommandRunController::class, 'start'])
        ->middleware(['admin', 'throttle:10,1'])->name('command-runs.start');
    Route::get('command-runs/{runId}', [CommandRunController::class, 'show'])
        ->middleware('admin')->name('command-runs.show');
    Route::delete('command-runs/{runId}', [CommandRunController::class, 'stop'])
        ->middleware(['admin', 'throttle:20,1'])->name('command-runs.stop');

    // Recent history: a bucketed util/bps series for one interface, or the
    // whole device's total throughput (bps summed across its interfaces).
    Route::get('interfaces/{interface}/samples', [InterfaceSampleController::class, 'index'])
        ->name('interfaces.samples');
    Route::get('devices/{device}/samples', [InterfaceSampleController::class, 'device'])
        ->name('devices.samples');
    // Recent history: bucketed latency/loss/jitter series for one device (ping chart).
    Route::get('devices/{device}/ping-samples', [InterfaceSampleController::class, 'ping'])
        ->name('devices.ping-samples');
    // Live MTR trace from this server to a device's own mgmt IP. start/stop are
    // non-admin-safe (see RestrictWritesToAdmins::OPERATOR_ACTION_ROUTES) - the target
    // is locked to the device's own IP, so there's nothing here for an operator to break.
    // Throttled like the other operator actions (probes.test) so it can't be looped to flood
    // the trace queue / Redis with runs.
    Route::post('devices/{device}/trace', [TraceController::class, 'start'])
        ->middleware('throttle:20,1')->name('devices.trace.start');
    Route::get('devices/{device}/trace/{runId}', [TraceController::class, 'show'])
        ->name('devices.trace.show');
    Route::delete('devices/{device}/trace/{runId}', [TraceController::class, 'stop'])
        ->name('devices.trace.stop');
    // The Tools page: standalone network diagnostics aimed at an operator-typed target rather
    // than a monitored device. Each start kicks off a streaming job written to the tool-run
    // cache (same live pattern as the device trace) and returns a run id to poll via tools.show;
    // tools.stop cancels it. Starts are throttled so they can't be looped to flood the queue.
    // All are operator-safe (see RestrictWritesToAdmins::OPERATOR_ACTION_ROUTES 'tools.*').
    Route::prefix('tools')->controller(ToolsController::class)->group(function () {
        Route::post('ping', 'startPing')->middleware('throttle:30,1')->name('tools.ping.start');
        Route::post('trace', 'startTrace')->middleware('throttle:30,1')->name('tools.trace.start');
        Route::post('sweep', 'startSweep')->middleware('throttle:30,1')->name('tools.sweep.start');
        Route::post('portscan', 'startPortScan')->middleware('throttle:30,1')->name('tools.portscan.start');
        Route::post('bgp', 'bgp')->middleware('throttle:60,1')->name('tools.bgp');
        // FR-44: quick synchronous lookups, like bgp.
        Route::post('dns', 'dns')->middleware('throttle:30,1')->name('tools.dns');
        Route::post('whois', 'whois')->middleware('throttle:30,1')->name('tools.whois');
        Route::post('ntp', 'ntp')->middleware('throttle:30,1')->name('tools.ntp');
        Route::get('runs/{runId}', 'show')->name('tools.show');
        Route::delete('runs/{runId}', 'stop')->name('tools.stop');
    });
    // Router looking glass (FR-45): commands run on an opted-in MikroTik, polled at tools.show.
    // Operator actions (tools.*); opening a router to it is an admin write (devices.*).
    Route::get('tools/looking-glass/routers', [LookingGlassController::class, 'routers'])->name('tools.looking-glass.routers');
    Route::post('tools/looking-glass', [LookingGlassController::class, 'start'])->middleware('throttle:20,1')->name('tools.looking-glass.start');
    Route::put('devices/{device}/looking-glass', [LookingGlassController::class, 'setRouter'])->name('devices.looking-glass.update');
    // Device model icon (MikroTik product photo, fetched + cached on first sighting).
    // Same photo keyed by model, so a map full of one model shares one cached URL (GitHub #22).
    Route::get('device-icons', [DeviceIconController::class, 'byModel'])->name('devices.icon-by-model');
    Route::get('devices/{device}/icon', [DeviceIconController::class, 'show'])
        ->name('devices.icon');
    // Device page: current storage entries and per-processor load (history is the storage / cpu
    // families in App\Actions\History\HistoryFamilies).
    Route::get('devices/{device}/storage', [DeviceHealthController::class, 'storage'])
        ->name('devices.storage');
    Route::get('devices/{device}/processors', [DeviceHealthController::class, 'processors'])
        ->name('devices.processors');
    // "I have this device open": the device page / inspector ping it every minute so the live util
    // stream carries all of the device's ports, not just link ends (App\Support\LiveWatch).
    // Operator-safe, it only widens what they're already allowed to see.
    Route::post('devices/{device}/live', [DeviceHealthController::class, 'watch'])
        ->middleware('throttle:30,1')->name('devices.live.watch');
    // Custom SNMP sensors: current readings for a device + one sensor's history series.
    Route::get('devices/{device}/sensors', [SensorController::class, 'forDevice'])
        ->name('devices.sensors');
    // Face-sensor readings for every device (GitHub #40), so the map can label each card. Readable
    // by any operator; keyed by device id.
    Route::get('face-sensors', [SensorController::class, 'faceReadings'])->name('sensors.face');
    // Service probes (HTTP/TCP, GitHub #19): per-device list/create + edit/delete/run/history.
    Route::get('devices/{device}/probes', [ProbeController::class, 'index'])->name('devices.probes.index');
    Route::post('devices/{device}/probes', [ProbeController::class, 'store'])->name('devices.probes.store');
    Route::put('probes/{probe}', [ProbeController::class, 'update'])->name('probes.update');
    Route::delete('probes/{probe}', [ProbeController::class, 'destroy'])->name('probes.destroy');
    Route::post('probes/{probe}/test', [ProbeController::class, 'test'])
        ->middleware('throttle:20,1')->name('probes.test');
    Route::get('probes/{probe}/samples', [ProbeController::class, 'samples'])->name('probes.samples');

    // Custom graphs (GitHub #28): saved multi-interface charts + their time series.
    Route::get('graphs', [GraphController::class, 'index'])->name('graphs.index');
    Route::post('graphs', [GraphController::class, 'store'])->name('graphs.store');
    Route::put('graphs/{graph}', [GraphController::class, 'update'])->name('graphs.update');
    Route::delete('graphs/{graph}', [GraphController::class, 'destroy'])->name('graphs.destroy');
    Route::get('graphs/{graph}/data', [GraphController::class, 'data'])->name('graphs.data');
    Route::get('devices/{device}/sensors/{sensor}/samples', [InterfaceSampleController::class, 'sensor'])
        ->name('devices.sensor-samples');
    // Recent history: bucketed cpu/mem/temp series for one device (resource chart).
    Route::get('devices/{device}/metric-samples', [InterfaceSampleController::class, 'metrics'])
        ->name('devices.metric-samples');

    // Full device page (GitHub #28): history catalog + generic history read, port 95th
    // percentile billing, the merged event timeline and extra Overview facts.
    Route::get('devices/{device}/history/catalog', [DeviceHistoryController::class, 'catalog'])->name('devices.history.catalog');
    Route::get('devices/{device}/history', [DeviceHistoryController::class, 'history'])->name('devices.history');
    Route::get('devices/{device}/billing', [DeviceHistoryController::class, 'billing'])->name('devices.billing');
    Route::get('devices/{device}/events', [DeviceHistoryController::class, 'events'])->name('devices.events');
    Route::get('devices/{device}/availability', [DeviceHistoryController::class, 'availability'])->name('devices.availability');
    Route::get('devices/{device}/summary', [DeviceHistoryController::class, 'summary'])->name('devices.summary');
    // LLDP / CDP / MNDP neighbours (with history), MACs per port and ARP - the Neighbors tab. Not
    // for restricted operators (RestrictedAccess): it names devices beyond their maps.
    Route::get('devices/{device}/neighbors', [DeviceNeighborController::class, 'show'])->name('devices.neighbors');

    // Topology links (interface-to-interface). Update re-binds either end.
    Route::apiResource('links', LinkController::class)->only(['index', 'store', 'update', 'destroy']);

    // Site-to-site backhauls: bind an end / set the intended role, and the two-direction
    // throughput series behind the geo map's hover + click drill-down (GitHub #94).
    Route::patch('site-links/{siteLink}', [SiteLinkController::class, 'update'])->name('site-links.update');
    Route::get('site-links/{siteLink}/throughput', [SiteLinkController::class, 'throughput'])->name('site-links.throughput');

    // Multiple maps: tree + per-map device placements/positions + inter-map links.
    Route::apiResource('maps', MapController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
    Route::patch('maps/{map}/positions/{device}', [MapController::class, 'savePosition'])->name('maps.positions.save');
    // Bulk: every node moved in one gesture (group drag, Tidy) lands in one transaction (GitHub #44).
    Route::patch('maps/{map}/positions', [MapController::class, 'savePositions'])->name('maps.positions.save-many');
    Route::patch('maps/{map}/links/{link}/position', [MapController::class, 'saveLinkPosition'])->name('maps.links.position');
    // Forget a portal's saved spot, so it's drawn next to its device again and follows it.
    Route::delete('maps/{map}/links/{link}/position', [MapController::class, 'resetLinkPosition'])->name('maps.links.position.reset');
    // Every device placed on this map, full rows - what the canvas and inspector draw (GitHub #22).
    Route::get('maps/{map}/devices', [MapController::class, 'devices'])->name('maps.devices.index');
    // Historical playback for the geo map (GitHub #22): frames of link bps + device status/rtt.
    Route::get('maps/{map}/playback', MapPlaybackController::class)
        ->middleware('throttle:60,1')->name('maps.playback');
    Route::post('maps/{map}/devices', [MapController::class, 'addDevice'])->name('maps.devices.add');
    Route::delete('maps/{map}/devices/{device}', [MapController::class, 'removeDevice'])->name('maps.devices.remove');
    // Layout undo stack: snapshot before a tidy, roll back from any browser.
    Route::get('maps/{map}/layout-snapshots', [MapController::class, 'layoutSnapshotCount'])->name('maps.layout.count');
    Route::post('maps/{map}/layout-snapshots', [MapController::class, 'storeLayoutSnapshot'])->name('maps.layout.snapshot');
    Route::post('maps/{map}/layout-snapshots/undo', [MapController::class, 'undoLayout'])->name('maps.layout.undo');
    // Child-map nodes on an overview map + manual device-less links between them (GitHub #9).
    Route::get('maps/{map}/export', [MapController::class, 'export'])->name('maps.export');
    Route::post('maps/import', [MapController::class, 'import'])->name('maps.import');
    Route::post('maps/{map}/child-maps', [MapController::class, 'addChildMap'])->name('maps.children.add');
    Route::patch('maps/{map}/child-maps/{child}/position', [MapController::class, 'saveChildPosition'])->name('maps.children.position');
    Route::delete('maps/{map}/child-maps/{child}', [MapController::class, 'removeChildMap'])->name('maps.children.remove');
    Route::post('maps/{map}/map-links', [MapController::class, 'storeMapLink'])->name('maps.maplinks.store');
    Route::patch('maps/{map}/map-links/{mapLink}', [MapController::class, 'updateMapLink'])->name('maps.maplinks.update');
    Route::delete('maps/{map}/map-links/{mapLink}', [MapController::class, 'destroyMapLink'])->name('maps.maplinks.destroy');
    Route::post('maps/{map}/notes', [MapController::class, 'storeMapNote'])->name('maps.notes.store');
    Route::patch('maps/{map}/notes/{mapNote}', [MapController::class, 'updateMapNote'])->name('maps.notes.update');
    Route::delete('maps/{map}/notes/{mapNote}', [MapController::class, 'destroyMapNote'])->name('maps.notes.destroy');
    Route::post('maps/{map}/images', [MapController::class, 'storeMapImage'])->name('maps.images.store');
    Route::patch('maps/{map}/images/{mapImage}', [MapController::class, 'updateMapImage'])->name('maps.images.update');
    Route::delete('maps/{map}/images/{mapImage}', [MapController::class, 'destroyMapImage'])->name('maps.images.destroy');
    // Public read-only wallboard share links (GitHub #15). Admin-only end to end, reads included:
    // each listed URL carries its token, and a token is a no-login view of the map that anyone
    // can pass on, so a read-only operator mustn't be able to hand one out.
    Route::get('maps/{map}/shares', [MapShareController::class, 'index'])->middleware('admin')->name('maps.shares.index');
    Route::post('maps/{map}/shares', [MapShareController::class, 'store'])->name('maps.shares.store');
    Route::patch('maps/{map}/shares/{share}', [MapShareController::class, 'update'])->name('maps.shares.update');
    Route::delete('maps/{map}/shares/{share}', [MapShareController::class, 'destroy'])->name('maps.shares.destroy');
    // Custom background image per map (GitHub #37). Viewing follows map visibility ({map} binding
    // runs through the Map global scope, so an out-of-scope map 404s); changing it is admin-only.
    Route::get('maps/{map}/background', [MapBackgroundController::class, 'show'])->name('maps.background.show');
    Route::get('maps/{map}/background/image', [MapBackgroundController::class, 'image'])->name('maps.background.image');
    Route::middleware('admin')->group(function (): void {
        Route::post('maps/{map}/background', [MapBackgroundController::class, 'store'])
            ->middleware('throttle:20,1')->name('maps.background.store');
        Route::patch('maps/{map}/background', [MapBackgroundController::class, 'update'])->name('maps.background.update');
        Route::delete('maps/{map}/background', [MapBackgroundController::class, 'destroy'])->name('maps.background.destroy');
    });

    // Image library (GitHub #53): device icons and pictures placed on maps. Named under maps.* so a
    // restricted operator's map still draws them; changing the library is admin-only.
    Route::get('image-assets', [ImageAssetController::class, 'index'])->name('maps.image-assets.index');
    Route::get('image-assets/{imageAsset}/file', [ImageAssetController::class, 'file'])->name('maps.image-assets.file');
    Route::middleware('admin')->group(function (): void {
        Route::post('image-assets', [ImageAssetController::class, 'store'])
            ->middleware('throttle:30,1')->name('maps.image-assets.store');
        Route::delete('image-assets/{imageAsset}', [ImageAssetController::class, 'destroy'])->name('maps.image-assets.destroy');
    });

    // Outage timeline - ?device_id= , ?state=open|closed.
    Route::get('outages', [OutageController::class, 'index'])->name('outages.index');
    Route::get('outages/histogram', [OutageController::class, 'histogram'])->name('outages.histogram');
    // A map's availability report. Named under outages. so restricted operators need the Outages grant.
    Route::get('maps/{map}/availability', MapAvailabilityController::class)->name('outages.map-availability');
    Route::get('outages/lanes', [OutageController::class, 'lanes'])->name('outages.lanes');
    Route::get('outages/lanes/devices', [OutageController::class, 'laneDevices'])->name('outages.lane-devices');
    Route::get('outages/long-down', [OutageController::class, 'longDown'])->name('outages.long-down');
    Route::get('outages/summary', [OutageInsightController::class, 'summary'])->name('outages.summary');
    Route::get('outages/devices', [OutageInsightController::class, 'devices'])->name('outages.devices');
    Route::get('outages/incidents', [OutageInsightController::class, 'incidents'])->name('outages.incidents');
    Route::get('outages/export', [OutageController::class, 'export'])->middleware('throttle:20,1')->name('outages.export');
    // The Availability page: every map's uptime at once. Named under outages. (the Outages grant).
    Route::get('availability', [AvailabilityController::class, 'index'])->name('outages.availability');
    Route::get('availability/report', [AvailabilityController::class, 'report'])->name('outages.availability-report');
    // What both pages' picker offers: sites and maps, a device search, and what's chosen.
    Route::get('places', [PlaceController::class, 'index'])->name('outages.places');
    Route::get('places/search', [PlaceController::class, 'search'])->name('outages.places-search');
    Route::get('places/show', [PlaceController::class, 'show'])->name('outages.places-show');
    Route::get('availability/preview', [AvailabilityController::class, 'preview'])
        ->middleware('throttle:120,1')->name('outages.availability-preview');

    // Received syslog (FR-41). Not open to restricted operators (RestrictedAccess); assigning a
    // sender is a write, so admin-only (RestrictWritesToAdmins).
    Route::get('syslog', [SyslogController::class, 'index'])->name('syslog.index');
    Route::get('syslog/status', [SyslogController::class, 'status'])->name('syslog.status');
    Route::get('syslog/sources', [SyslogController::class, 'sources'])->name('syslog.sources.index');
    Route::patch('syslog/sources/{source}', [SyslogController::class, 'updateSource'])->name('syslog.sources.update');
    // Automatic syslog setup on MikroTik devices (FR-43): settings, and the per-device / bulk action.
    Route::get('syslog/settings', [SyslogController::class, 'settings'])->name('syslog.settings.show');
    Route::put('syslog/settings', [SyslogController::class, 'updateSettings'])->name('syslog.settings.update');
    Route::post('syslog/setup', [SyslogController::class, 'setup'])->middleware('throttle:30,1')->name('syslog.setup');
    // Syslog alert rules (FR-42): try a pattern on recent messages before saving the policy.
    Route::post('syslog/rule-test', [SyslogController::class, 'testRule'])->middleware('throttle:30,1')->name('syslog.rule-test');

    // MikroTik "The Dude" import (FR-Dude): upload a dude.db, then poll the run for
    // live stage/percent/ETA; cancel stops it cleanly.
    Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
    Route::post('imports', [ImportController::class, 'store'])->name('imports.store');
    Route::get('imports/{import}', [ImportController::class, 'show'])->name('imports.show');
    Route::post('imports/{import}/cancel', [ImportController::class, 'cancel'])->name('imports.cancel');
    // LibreNMS import: preview then import (MySQL or API).
    Route::post('imports/librenms/preview', [LibreNmsImportController::class, 'preview'])
        ->middleware('throttle:20,1')->name('imports.librenms.preview');
    Route::post('imports/librenms', [LibreNmsImportController::class, 'import'])
        ->middleware('throttle:10,1')->name('imports.librenms');

    // Settings: editable engine tunables + credential management.
    Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
    Route::put('settings', [SettingController::class, 'update'])->name('settings.update');
    // House default graph style. GET is open to every operator (the Graphs page resolves an
    // inheriting graph against it); the PUT is admin-only via RestrictWritesToAdmins.
    Route::get('settings/graph-style', [GraphSettingController::class, 'show'])->name('settings.graph-style.show');
    Route::put('settings/graph-style', [GraphSettingController::class, 'update'])->name('settings.graph-style.update');
    // Outgoing mail server: SMTP config + a test send.
    Route::get('settings/mail', [MailSettingController::class, 'show'])->name('settings.mail.show');
    Route::put('settings/mail', [MailSettingController::class, 'update'])->name('settings.mail.update');
    Route::post('settings/mail/test', [MailSettingController::class, 'test'])
        ->middleware('throttle:6,1')->name('settings.mail.test');
    // Config-backup engine: Rusted URL/token + default SSH login + a
    // reachability check. Token/password encrypted at rest, never returned.
    Route::get('settings/backup', [BackupSettingController::class, 'show'])->name('settings.backup.show');
    Route::put('settings/backup', [BackupSettingController::class, 'update'])->name('settings.backup.update');
    Route::get('settings/backup-schedule', [BackupSettingController::class, 'schedule'])->name('settings.backup.schedule.show');
    Route::put('settings/backup-schedule', [BackupSettingController::class, 'updateSchedule'])->name('settings.backup.schedule.update');
    Route::post('backups/run-all', [BackupSettingController::class, 'runAll'])
        ->middleware('throttle:6,1')->name('backups.run-all');
    Route::post('settings/backup/test', [BackupSettingController::class, 'test'])
        ->middleware('throttle:6,1')->name('settings.backup.test');
    // CMR controller (cmr-ctrl sidecar): URL/token + on/off, the fingerprint devices pin, and a
    // reachability check. Admin-only, reads included: it carries the controller's details.
    Route::middleware('admin')->group(function (): void {
        Route::get('settings/cmr', [CmrSettingController::class, 'show'])->name('settings.cmr.show');
        Route::put('settings/cmr', [CmrSettingController::class, 'update'])->name('settings.cmr.update');
        Route::post('settings/cmr/test', [CmrSettingController::class, 'test'])
            ->middleware('throttle:6,1')->name('settings.cmr.test');
    });
    Route::apiResource('credentials', CredentialController::class)->only(['index', 'store', 'update', 'destroy']);

    // Remote agents (probes): list is readable by any operator; enrol/delete are admin-only
    // (RestrictWritesToAdmins). Enrolment returns the token once.
    Route::apiResource('agents', AgentController::class)->only(['index', 'store', 'destroy']);
    Route::post('agents/{agent}/upgrade', [AgentController::class, 'upgrade'])
        ->middleware(['admin', 'throttle:20,1'])->name('agents.upgrade');

    // Alerting: policies, transports (test-send is rate-limited), event log.
    Route::apiResource('alert-policies', AlertPolicyController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::apiResource('alert-transports', AlertTransportController::class)->only(['index', 'store', 'update', 'destroy']);
    // Maintenance windows: scheduled alert suppression for planned work.
    Route::apiResource('maintenance-windows', MaintenanceWindowController::class)
        ->only(['index', 'store', 'update', 'destroy']);
    // How many devices a targeting scope covers (the scope editor's "Matches N devices"). A POST,
    // so admin-only like the editors that use it; nothing is saved.
    Route::post('scopes/preview', ScopePreviewController::class)
        ->middleware('throttle:120,1')->name('scopes.preview');
    // Custom SNMP sensors (user-defined OIDs). `test` reads an OID against a chosen device
    // without saving, so it sits before the resource routes and is throttled like probes.test.
    Route::post('sensors/test', [SensorController::class, 'test'])
        ->middleware('throttle:20,1')->name('sensors.test');
    Route::apiResource('sensors', SensorController::class)
        ->only(['index', 'store', 'update', 'destroy']);
    // RouterOS upgrade catalog + package mirror.
    Route::get('routeros/catalog', [RouterosUpgradeController::class, 'catalog'])->name('routeros.catalog');
    Route::post('routeros/packages', [RouterosUpgradeController::class, 'fetch'])->name('routeros.packages.fetch');
    Route::delete('routeros/packages/{package}', [RouterosUpgradeController::class, 'destroy'])->name('routeros.packages.destroy');
    Route::post('alert-transports/{transport}/test', [AlertTransportController::class, 'test'])
        ->middleware('throttle:6,1')->name('alert-transports.test');
    Route::get('alert-events', [AlertEventController::class, 'index'])->name('alert-events.index');
    Route::post('alert-events/{alertEvent}/ack', [AlertEventController::class, 'ack'])->name('alert-events.ack');

    // Sites: physical locations (towers, fiber cabinets, POPs) devices sit at. Devices
    // inherit their site's coordinates on the geo map, so a whole tower places at once.
    // Devices at no site, for the Sites page's third tab. Before the resource, so "unsited"
    // isn't read as a site id.
    Route::get('sites/unsited', [SiteController::class, 'unsited'])->name('sites.unsited');
    Route::apiResource('sites', SiteController::class)
        ->only(['index', 'show', 'store', 'update', 'destroy']);
    // The Sites page: several sites' kind at once, a site's devices, adding/removing them by
    // hand, and finding ones to add.
    Route::post('sites/kind', [SiteController::class, 'setKind'])->name('sites.kind');
    Route::get('sites/{site}/devices', [SiteController::class, 'devices'])->name('sites.devices');
    Route::post('sites/{site}/devices', [SiteController::class, 'addDevices'])->name('sites.devices.add');
    Route::post('sites/{site}/devices/remove', [SiteController::class, 'removeDevices'])->name('sites.devices.remove');
    Route::get('sites/{site}/candidates', [SiteController::class, 'candidates'])->name('sites.candidates');
    // The Topologies page: recorded parents and links checked against what the network reports.
    Route::get('topologies', [TopologyController::class, 'index'])->name('topologies.index');
    Route::get('topologies/check', [TopologyController::class, 'show'])->name('topologies.check');
    Route::get('topologies/devices/{device}/port-macs', [TopologyController::class, 'portMacs'])->whereNumber('device')->name('topologies.port-macs');
    // Accepting what it found (admin-only, like every write), and undoing that.
    Route::get('topologies/changes', [TopologyChangeController::class, 'index'])->name('topologies.changes.index');
    Route::post('topologies/changes/preview', [TopologyChangeController::class, 'preview'])->name('topologies.changes.preview');
    Route::post('topologies/changes', [TopologyChangeController::class, 'store'])->name('topologies.changes.store');
    Route::post('topologies/changes/undo', [TopologyChangeController::class, 'undo'])->name('topologies.changes.undo');
    // Settling by hand what it can't: confirmed, intended or dismissed.
    Route::post('topologies/marks/preview', [TopologyMarkController::class, 'preview'])->name('topologies.marks.preview');
    Route::post('topologies/marks', [TopologyMarkController::class, 'store'])->name('topologies.marks.store');
    Route::post('topologies/marks/reopen', [TopologyMarkController::class, 'reopen'])->name('topologies.marks.reopen');
    // The Smokeshow page: its menu, the devices of what's picked there in topology order, finding one,
    // and alike devices as one graph.
    Route::get('smokeshow/menu', [SmokeshowController::class, 'menu'])->name('smokeshow.menu');
    Route::get('smokeshow/devices', [SmokeshowController::class, 'devices'])->name('smokeshow.devices');
    Route::get('smokeshow/search', [SmokeshowController::class, 'search'])->name('smokeshow.search');
    Route::get('smokeshow/group-history', [SmokeshowController::class, 'groupHistory'])->name('smokeshow.group-history');
    // Sites to create from the groupings SiteGroups makes (admin-only, reads too).
    Route::get('site-suggestions', [SiteSuggestionController::class, 'index'])->name('site-suggestions.index');
    Route::post('site-suggestions/apply', [SiteSuggestionController::class, 'apply'])->name('site-suggestions.apply');
    // Site kinds, defined by admins in Settings.
    Route::post('site-kinds/order', [SiteKindController::class, 'order'])->name('site-kinds.order');
    Route::apiResource('site-kinds', SiteKindController::class)->only(['index', 'store', 'update', 'destroy']);

    // Auto-discovery: authorized scan ranges + the candidate review queue.
    Route::apiResource('subnets', SubnetController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('subnets/{subnet}/scan', [SubnetController::class, 'scan'])
        ->middleware('throttle:10,1')->name('subnets.scan');
    Route::get('subnets/{subnet}/site-devices', [SubnetController::class, 'siteDevices'])->name('subnets.site-devices');
    Route::post('subnets/{subnet}/site-devices', [SubnetController::class, 'applySite'])->name('subnets.site-devices.apply');
    Route::get('discovery-candidates', [DiscoveryCandidateController::class, 'index'])
        ->name('discovery-candidates.index');
    Route::post('discovery-candidates/{candidate}/approve', [DiscoveryCandidateController::class, 'approve'])
        ->name('discovery-candidates.approve');
    Route::post('discovery-candidates/{candidate}/ignore', [DiscoveryCandidateController::class, 'ignore'])
        ->name('discovery-candidates.ignore');
    Route::post('discovery-candidates/{candidate}/restore', [DiscoveryCandidateController::class, 'restore'])
        ->name('discovery-candidates.restore');

    // Suggested links from LLDP / CDP / MNDP neighbours (#85).
    Route::get('link-suggestions', [LinkSuggestionController::class, 'index'])->name('link-suggestions.index');
    Route::post('link-suggestions/accept-all', [LinkSuggestionController::class, 'acceptAll'])->name('link-suggestions.accept-all');
    Route::post('link-suggestions/{suggestion}/accept', [LinkSuggestionController::class, 'accept'])->name('link-suggestions.accept');
    Route::post('link-suggestions/{suggestion}/ignore', [LinkSuggestionController::class, 'ignore'])->name('link-suggestions.ignore');
    Route::post('link-suggestions/{suggestion}/restore', [LinkSuggestionController::class, 'restore'])->name('link-suggestions.restore');
});

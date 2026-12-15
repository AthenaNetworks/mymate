<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsDevice;
use App\Console\Commands\Concerns\FindsMaps;
use App\Console\Commands\Concerns\PrunesResolved;
use App\Enums\DeviceStatus;
use App\Events\DeviceStatusChanged;
use App\Models\Device;
use App\Support\LiveBroadcast;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Put devices back to a clean slate: status unknown, no outages and no alert events, whatever
 * their age or state (open outages and firing alerts too). For devices drawn on a map ahead of
 * being installed - placeholders that would otherwise sit "down" for months, piling up outages
 * and alerts - and for a device that's been replaced or re-addressed.
 *
 *   php artisan mymate:devices:reset-history --device=sw-new-01 --dry-run
 *   php artisan mymate:devices:reset-history --map="New site" --include-submaps --unmonitor
 *
 * --unmonitor also pauses monitoring (the same switch as the device's Monitored setting), so
 * the pinger leaves them alone until someone turns it back on. Without it a device that's still
 * monitored gets a status again on the next ping sweep, and one that's still unreachable opens a
 * new outage (and may alert) - the command says so.
 *
 * Deleting a firing alert sends no "resolved" notification. Reboot history (device_reboots) is
 * kept unless --with-reboots. Devices are chosen by --device and/or --map (never "every device").
 */
class ResetDeviceHistoryCommand extends Command
{
    use FindsDevice;
    use FindsMaps;
    use PrunesResolved;

    protected $signature = 'mymate:devices:reset-history
        {--device=* : A device: id, management IP or name. Repeatable}
        {--map=* : Every device placed on this map, by id or name. Repeatable}
        {--include-submaps : With --map, also devices on its sub-maps, all the way down}
        {--unmonitor : Also pause monitoring, so nothing polls them until it\'s turned back on}
        {--with-reboots : Also delete their reboot history}
        {--dry-run : Show what would be reset and deleted, and change nothing}
        {--force : Don\'t ask before resetting}';

    protected $description = 'Reset devices to status unknown and delete all their outages and alert events (open ones too)';

    /** Devices listed by name before asking; the rest are counted. */
    private const LIST_LIMIT = 40;

    public function handle(): int
    {
        $filters = [];
        $deviceIds = $this->resolveDevices($filters);
        $mapIds = $this->resolveMaps($filters);
        if ($deviceIds === false || $mapIds === false) {
            return self::FAILURE;
        }
        if ($deviceIds === null && $mapIds === null) {
            $this->error('Name the devices with --device and/or --map (it never resets every device).');

            return self::FAILURE;
        }

        $ids = collect($deviceIds ?? []);
        if ($mapIds !== null) {
            $ids = $ids->merge(DB::table('device_map_positions')->whereIn('map_id', $mapIds)->pluck('device_id'));
        }
        $ids = $ids->map(fn ($id) => (int) $id)->unique()->sort()->values();
        if ($ids->isEmpty()) {
            $this->info("No devices to reset (filters: {$this->describeFilters($filters)}).");

            return self::SUCCESS;
        }

        $devices = Device::query()->whereIn('id', $ids)->orderBy('name')->get();
        $outages = $this->outages($ids)->count();
        $alerts = $this->alertEvents($ids)->count();
        $reboots = $this->option('with-reboots') ? DB::table('device_reboots')->whereIn('device_id', $ids)->count() : null;

        $this->overview($devices, $ids, $filters, $outages, $alerts, $reboots);
        $stillMonitored = $devices->where('monitored', true)->count();
        if (! $this->option('unmonitor') && $stillMonitored > 0) {
            $this->warn("{$stillMonitored} of these are still monitored: the next ping sweep gives them a status again, and one that's still unreachable opens a new outage (and may alert). Add --unmonitor to pause them.");
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing changed.');

            return self::SUCCESS;
        }

        $what = 'Reset '.number_format($devices->count()).' device'.($devices->count() === 1 ? '' : 's').' to unknown'
            .($this->option('unmonitor') ? ', pause their monitoring,' : '')
            .' and delete '.number_format($outages).' outages and '.number_format($alerts).' alert events'
            .($reboots !== null ? ' and '.number_format($reboots).' reboots' : '').'?';
        if (! $this->confirmDeletion($what)) {
            $this->info('Nothing changed.');

            return self::SUCCESS;
        }

        // Pause and reset first, in one transaction with the deletes, so a ping sweep running
        // alongside can't open a fresh outage between the two.
        $changed = DB::transaction(function () use ($devices, $ids): Collection {
            $changed = collect();
            foreach ($devices as $device) {
                $device->status = DeviceStatus::Unknown;
                $device->fail_streak = 0;
                $device->last_change = null;
                if ($this->option('unmonitor')) {
                    $device->monitored = false;
                }
                if ($device->isDirty()) {
                    $device->save();
                    $changed->push($device);
                }
            }
            $this->deleteInBatches('outages', fn () => $this->outages($ids));
            $this->deleteInBatches('alert_events', fn () => $this->alertEvents($ids));
            if ($this->option('with-reboots')) {
                $this->deleteInBatches('device_reboots', fn () => DB::table('device_reboots')->whereIn('device_id', $ids));
            }

            return $changed;
        });

        // Open maps and the header counts update now rather than on the next reload.
        foreach ($changed as $device) {
            LiveBroadcast::send(new DeviceStatusChanged($device));
        }

        $this->summarise(
            'Reset '.number_format($devices->count()).' devices to unknown'.($this->option('unmonitor') ? ' and paused their monitoring' : '')
                .'; deleted '.number_format($outages).' outages, '.number_format($alerts).' alert events'
                .($reboots !== null ? ', '.number_format($reboots).' reboots' : '')
                ." (filters: {$this->describeFilters($filters)}).",
            [
                'devices' => $ids->all(),
                'outages' => $outages,
                'alert_events' => $alerts,
                'reboots' => $reboots,
                'unmonitored' => (bool) $this->option('unmonitor'),
            ],
        );

        return self::SUCCESS;
    }

    /** @param  Collection<int, int>  $ids */
    private function outages(Collection $ids): Builder
    {
        return DB::table('outages')->whereIn('outages.device_id', $ids->all());
    }

    /**
     * Every alert event about these devices, whatever its status. Keyed device:{id} or
     * device:{id}:... (as mymate:alerts:prune-resolved and GetDeviceEvents read them); the
     * trailing colon keeps device:1 from matching device:12.
     *
     * @param  Collection<int, int>  $ids
     */
    private function alertEvents(Collection $ids): Builder
    {
        return DB::table('alert_events')->where(function (Builder $w) use ($ids): void {
            foreach ($ids as $id) {
                $w->orWhere('alert_events.dedupe_key', "device:{$id}")
                    ->orWhere('alert_events.dedupe_key', 'like', "device:{$id}:%");
            }
        });
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @param  Collection<int, int>  $ids
     */
    private function overview(Collection $devices, Collection $ids, array $filters, int $outages, int $alerts, ?int $reboots): void
    {
        $this->line("Filters: {$this->describeFilters($filters)}");
        $outageCounts = DB::table('outages')->whereIn('device_id', $ids->all())
            ->selectRaw('device_id, count(*) as n')->groupBy('device_id')->pluck('n', 'device_id');
        $this->table(
            ['Id', 'Name', 'IP', 'Status', 'Monitored', 'Outages'],
            $devices->take(self::LIST_LIMIT)->map(fn (Device $d) => [
                $d->id, $d->name, $d->mgmt_ip ?? '-', $d->status?->value ?? '-', $d->monitored ? 'yes' : 'no', $outageCounts[$d->id] ?? 0,
            ])->all(),
        );
        if ($devices->count() > self::LIST_LIMIT) {
            $this->line('... and '.($devices->count() - self::LIST_LIMIT).' more.');
        }
        $this->line('Devices: '.number_format($devices->count()));
        $this->line('Outages to delete: '.number_format($outages).' (open ones included)');
        $this->line('Alert events to delete: '.number_format($alerts).' (firing ones included)');
        if ($reboots !== null) {
            $this->line('Reboots to delete: '.number_format($reboots));
        }
    }
}

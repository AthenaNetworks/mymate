<?php

namespace App\Actions\Polling;

use App\Actions\Units\RecordDeviceUnits;
use App\Enums\PollMethod;
use App\Events\DeviceMetricsUpdated;
use App\Models\Device;
use App\Services\Polling\DeviceMetricsDriverFactory;
use App\Services\Polling\LiveDeviceFrame;
use App\Services\Polling\OpticalPowerReader;
use App\Support\EngineLog;
use App\Support\LiveBroadcast;
use Illuminate\Support\Facades\DB;

/**
 * A device-metrics tick for one shard of the fleet - the cpu/mem/temp counterpart to
 * PollInterfaces. Polls each device (failures isolated), writes the latest values back
 * onto the device row (the fast path the map tile reads), appends a history sample per
 * device that produced any reading, and broadcasts the batch so tiles update live.
 *
 * Returns the number of devices that produced a reading.
 */
class PollDeviceMetrics
{
    public function __construct(
        private DeviceMetricsDriverFactory $drivers,
        private ReadOspf $ospf,
        private OpticalPowerReader $optical,
        private RecordOpticalPower $recordOptical,
        private RecordDeviceResources $recordResources,
        private RecordDeviceUnits $units,
    ) {}

    /** @param  list<int>  $deviceIds */
    public function __invoke(array $deviceIds): int
    {
        if ($deviceIds === []) {
            return 0;
        }

        $startedAt = microtime(true);
        $now = now()->format('Y-m-d H:i:s');
        $devices = Device::with(['credential', 'routerosCredential'])->whereIn('id', $deviceIds)->get();

        $frames = [];      // for the live broadcast
        $sampleRows = [];  // for history
        $resources = [];   // per-CPU / storage, written for the whole batch at the end
        $failed = 0;

        foreach ($devices as $device) {
            try {
                $metrics = $this->drivers->for($device)->sample($device);
            } catch (\Throwable $e) {
                // One black-holing/erroring device must not sink the batch. Driver
                // exceptions carry host + transport error only, never credentials.
                $failed++;
                EngineLog::warning('metrics: device poll failed', [
                    'device_id' => $device->id,
                    'device' => $device->name,
                    'ip' => $device->mgmt_ip,
                    'method' => $device->poll_method->value,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            // The boxes behind an HA pair or a chassis stack. Before the uptime is judged below: after a
            // failover it's another box's.
            $this->units->refresh($device);

            // OSPF (neighbours + per-interface cost) over the RouterOS API - SNMP can't expose
            // it at all. Use the device's own credential when it's routeros-polled, else the
            // optional RouterOS-API credential attached for exactly this.
            $ospf = null;
            $rosCred = $device->poll_method === PollMethod::RouterOs && $device->credential?->type === 'routeros'
                ? $device->credential
                : $device->routerosCredential;
            if ($rosCred !== null) {
                $read = ($this->ospf)($device->mgmt_ip, $rosCred);
                $ospf = $read['neighbors'];
                $this->writeOspfCosts($device, $read['costs']);
            }

            // SFP / fibre optical power per port (GitHub #11). Its own best-effort read - null
            // means optics aren't readable on this device, so leave any stored values alone.
            $optical = $this->optical->read($device);
            if ($optical !== null) {
                ($this->recordOptical)($device->id, $optical);
            }

            if ($metrics->isEmpty() && $ospf === null) {
                continue; // nothing readable - don't stamp metrics_at or write fake zeroes
            }

            // per-CPU loads + uptime (and the reboot check), for the device page
            $extras = RecordDeviceResources::deviceAttributes($device, $metrics, now());

            // Latest values onto the device row (individually so one persist keeps the
            // others - no bulk upsert here, the metrics fleet is device-count, not
            // interface-count, so per-device updates are cheap enough).
            $device->forceFill([
                'cpu_pct' => $metrics->cpuPct,
                'mem_used_pct' => $metrics->memUsedPct,
                'temp_c' => $metrics->tempC,
                'signal_dbm' => $metrics->signalDbm,
                'snr_db' => $metrics->snrDb,
                'ccq_pct' => $metrics->ccqPct,
                'wireless_clients' => $metrics->wirelessClients,
                'ospf_neighbors' => $ospf,
                'metrics_at' => now(),
                ...$extras,
            ])->save();
            $resources[] = [$device, $metrics];

            $frames[] = [
                'device_id' => $device->id,
                'cpu_pct' => $metrics->cpuPct,
                'mem_used_pct' => $metrics->memUsedPct,
                'temp_c' => $metrics->tempC,
                'signal_dbm' => $metrics->signalDbm,
                'snr_db' => $metrics->snrDb,
                'ccq_pct' => $metrics->ccqPct,
                'wireless_clients' => $metrics->wirelessClients,
                'ospf_neighbors' => $ospf,
                // uptime, per-CPU and a storage-read flag, only when read (device page)
                ...LiveDeviceFrame::resources($extras, $metrics),
            ];
            $sampleRows[] = [
                'device_id' => $device->id,
                'ts' => $now,
                'cpu_pct' => $metrics->cpuPct,
                'mem_used_pct' => $metrics->memUsedPct,
                'temp_c' => $metrics->tempC,
                'signal_dbm' => $metrics->signalDbm,
                'snr_db' => $metrics->snrDb,
                'ccq_pct' => $metrics->ccqPct,
                'wireless_clients' => $metrics->wirelessClients,
                'ospf_neighbors' => $ospf,
                'uptime_s' => $metrics->uptimeSeconds,
            ];
        }

        $this->recordHistory($sampleRows);
        ($this->recordResources)($resources, now());
        $this->broadcast($frames);

        EngineLog::debug('metrics: batch complete', [
            'devices' => $devices->count(),
            'polled' => count($frames),
            'failed' => $failed,
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return count($frames);
    }

    /**
     * Write each OSPF interface's cost onto the matching interface row (by name). Interfaces
     * not in the map (no OSPF) are left untouched; a device with OSPF but no cost map is a no-op.
     *
     * @param  array<string, int>  $costs
     */
    private function writeOspfCosts(Device $device, array $costs): void
    {
        foreach ($costs as $name => $cost) {
            DB::table('interfaces')->where('device_id', $device->id)->where('name', $name)->update(['ospf_cost' => $cost]);
        }
    }

    /**
     * Bulk-append history - one insert for the batch, best-effort (a DB hiccup or a
     * momentarily-missing partition just loses that tick's history, never breaks a poll).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function recordHistory(array $rows): void
    {
        if ($rows === [] || ! config('mymate.history.enabled', true)) {
            return;
        }

        try {
            DB::table('device_metric_samples')->insert($rows);
        } catch (\Throwable $e) {
            EngineLog::warning('metrics: history write failed', [
                'rows' => count($rows),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @param  list<array{device_id:int, cpu_pct:?float, mem_used_pct:?float, temp_c:?float}>  $frames */
    private function broadcast(array $frames): void
    {
        if ($frames === [] || ! config('mymate.device_metrics.broadcast', true)) {
            return;
        }

        LiveBroadcast::sendFrames(static fn (array $chunk) => new DeviceMetricsUpdated($chunk), $frames);
    }
}

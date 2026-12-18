<?php

namespace App\Actions\Discovery;

use App\Actions\Devices\CreateDevice;
use App\Enums\DiscoveryStatus;
use App\Enums\PollMethod;
use App\Jobs\DiscoverInterfacesJob;
use App\Jobs\PollInterfacesJob;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\DiscoveryCandidate;
use App\Models\Map;
use App\Models\Subnet;
use App\Support\MapPlacement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Approve a discovery candidate -> create the real `device` (carrying the matched
 * credential + detected poll_method) and kick a first discovery + poll so it
 * populates immediately. Marks the candidate `approved` so a re-scan won't re-offer
 * it (and its IP is now a device, which the scanner skips anyway).
 *
 * Idempotent on the device: if a device already exists at the candidate's IP we
 * reuse it rather than creating a duplicate. The "does a device exist?" check
 * below is inherently a check-then-act race under READ COMMITTED (a double-click
 * "Approve" could see no device twice before either commits) - the real guarantee
 * is the DB-level unique index on `devices.mgmt_ip` (migration
 * `2026_07_01_000003`, found via adversarial review); the loser's insert fails and
 * is caught here, re-fetching the winner's row instead of erroring.
 */
class PromoteCandidate
{
    public function __construct(private CreateDevice $createDevice, private MapPlacement $placement) {}

    /**
     * $placement overrides where a new device goes (the Add dialog's choices); anything left out
     * comes from the candidate's subnet, then the defaults. A site picked there is the operator's
     * own choice, so it's recorded as by hand; a null site_id there means "no site", whatever the
     * range says. A site that comes from the scan range is recorded as "discovery", which a later
     * CSV import may still correct.
     *
     * @param  array{map_id?: int|null, placement?: string|null, placement_fill?: string|null, site_id?: int|null}  $placement
     */
    public function __invoke(DiscoveryCandidate $candidate, array $placement = []): Device
    {
        $device = DB::transaction(function () use ($candidate, $placement): Device {
            if ($candidate->isCmr()) {
                return $this->promoteCmr($candidate);
            }

            // Same poll scope as the candidate: an agent-found host is looked up (and created)
            // behind that agent, so a same-IP device at another site is left alone (GitHub #49).
            $agentId = $candidate->agent_id;
            $device = Device::withoutGlobalScope('visibility')->inPollScope($agentId)->where('mgmt_ip', $candidate->ip)->first();

            if ($device === null) {
                // Discovery only queues hosts it matched at least one credential to. A candidate
                // with no poll method AND no SSH credential was never identified and has nothing
                // to link, so it must not become a device.
                if ($candidate->detected_method === null && $candidate->matched_ssh_credential_id === null) {
                    throw new \RuntimeException(
                        "Cannot promote discovery candidate {$candidate->ip}: it was never identified via SNMP, RouterOS or SSH."
                    );
                }

                $attributes = [
                    'name' => $candidate->sysname ?: $candidate->ip,
                    'mgmt_ip' => $candidate->ip,
                    // Polled by the agent that found it - the central server usually has no route there.
                    'agent_id' => $agentId,
                    // SSH-only match -> a ping-only device we can still back up over SSH.
                    'poll_method' => $candidate->detected_method ?? PollMethod::None,
                    'credential_id' => $candidate->matched_credential_id,
                    'ssh_credential_id' => $candidate->matched_ssh_credential_id,
                    'place_on_map' => false, // placed below, on its subnet's map
                ] + $this->site($candidate, $placement);

                try {
                    // A nested DB::transaction() becomes a SAVEPOINT - a unique-violation
                    // here only rolls back the insert attempt, not the outer transaction's
                    // candidate-status update below.
                    $device = DB::transaction(function () use ($attributes, $candidate, $placement): Device {
                        $device = ($this->createDevice)($attributes);
                        $this->place($device, $candidate, $placement);

                        return $device;
                    });
                } catch (QueryException $e) {
                    // getCode() is a string SQLSTATE ('23505') from a real PDO/Postgres
                    // error, but PHP's base Exception coerces a numeric code to int -
                    // compare as strings so either form is recognised.
                    if ((string) $e->getCode() !== '23505') { // Postgres unique_violation
                        throw $e;
                    }
                    // Another request won the race and already created it - reuse it.
                    $device = Device::withoutGlobalScope('visibility')->inPollScope($agentId)->where('mgmt_ip', $candidate->ip)->firstOrFail();
                }
            }

            $candidate->update(['status' => DiscoveryStatus::Approved]);

            return $device;
        });

        // After commit: populate the new device right away (interfaces, then a first tick).
        DiscoverInterfacesJob::dispatch($device->id);
        PollInterfacesJob::dispatch($device->id);

        return $device;
    }

    /**
     * The site a newly added device starts at: the Add dialog's choice, else the most specific scan
     * range with a site (Subnet::siteFor). Nothing at all when neither says.
     *
     * @param  array{site_id?: int|null}  $override
     * @return array{site_id?: int|null, site_source?: string|null}
     */
    private function site(DiscoveryCandidate $candidate, array $override): array
    {
        if (array_key_exists('site_id', $override)) {
            return $override['site_id'] === null
                ? []
                : ['site_id' => $override['site_id'], 'site_source' => 'manual'];
        }
        $siteId = Subnet::siteFor($candidate->ip, $candidate->agent_id);

        return $siteId === null ? [] : ['site_id' => $siteId, 'site_source' => 'discovery'];
    }

    /**
     * Put a newly added device on its subnet's map, at that subnet's chosen edge and fill mode,
     * unless the Add dialog chose otherwise. The subnet is the most specific one (same scanner -
     * this server or the same agent) that contains the device's IP, so a /24 inside a scanned /16
     * gets the /24's map. No subnet, or one with no map, means the default map, as before.
     *
     * The device keeps its stored position (devices.map_x/map_y, what CreateDevice places on) when
     * it has one and that spot is free; otherwise it takes the next free slot. A device created
     * here has no stored position yet (both are 0, the column default), so in practice it always
     * gets a slot. The map row is locked so two Adds at once don't take the same slot.
     *
     * @param  array{map_id?: int|null, placement?: string|null, placement_fill?: string|null}  $override
     */
    private function place(Device $device, DiscoveryCandidate $candidate, array $override): void
    {
        $subnet = Subnet::bestFor($candidate->ip, $candidate->agent_id);

        $mapId = $override['map_id'] ?? $subnet?->map_id ?? Map::default()?->id;
        if ($mapId === null) {
            return; // no maps at all
        }

        // Deleted since it was chosen (or since the request was validated): say so, don't 500.
        if (Map::withoutGlobalScopes()->whereKey($mapId)->lockForUpdate()->first() === null) {
            throw new TargetMapGone('That map was deleted while the device was being added. Choose another map and try again.');
        }

        $slot = $this->placement->positionFor(
            $mapId,
            (float) $device->map_x,
            (float) $device->map_y,
            $override['placement'] ?? $subnet?->placement ?? MapPlacement::DEFAULT,
            $override['placement_fill'] ?? $subnet?->placement_fill ?? MapPlacement::DEFAULT_FILL,
        );

        try {
            DeviceMapPosition::firstOrCreate(
                ['device_id' => $device->id, 'map_id' => $mapId],
                ['x' => $slot['x'], 'y' => $slot['y']],
            );
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23503') { // foreign_key_violation: the map just went
                throw new TargetMapGone('That map was deleted while the device was being added. Choose another map and try again.', 0, $e);
            }
            throw $e;
        }
    }

    /**
     * A device paired with the CMR controller. It's matched on its CMR device id first, then on
     * its address (the device may already be monitored by IP, and now gets linked to CMR). It's
     * added ping-only: CMR pairing needs no credential, and the operator assigns one (or fixes
     * the address of a device behind NAT) in the inspector like any other device.
     */
    private function promoteCmr(DiscoveryCandidate $candidate): Device
    {
        $cmr = [
            'cmr_device_id' => $candidate->cmr_device_id,
            'cmr_mac' => $candidate->mac,
            'cmr_board' => $candidate->board,
            'cmr_os' => $candidate->os,
            'cmr_remote_addr' => $candidate->ip,
            'cmr_first_seen' => $candidate->first_seen,
            'cmr_last_seen' => $candidate->last_seen,
        ];

        $devices = Device::withoutGlobalScope('visibility');
        $device = (clone $devices)->where('cmr_device_id', $candidate->cmr_device_id)->first()
            ?? (clone $devices)->inPollScope(null)->where('mgmt_ip', $candidate->ip)->first();

        if ($device !== null && $device->cmr_device_id !== null && $device->cmr_device_id !== $candidate->cmr_device_id) {
            // Two CMR devices behind one NAT address: the first one took the IP.
            throw new CmrAddressTaken(
                "{$device->name} already uses {$candidate->ip}. If these devices are behind NAT, give that one its real management IP first."
            );
        }

        if ($device === null) {
            $device = ($this->createDevice)([
                'name' => $candidate->sysname ?: ($candidate->mac ?: $candidate->ip),
                'mgmt_ip' => $candidate->ip,
                'poll_method' => PollMethod::None,
                'model' => $candidate->board,
            ] + $cmr);
        } else {
            $device->update($cmr);
        }

        $candidate->update(['status' => DiscoveryStatus::Approved]);

        return $device;
    }
}

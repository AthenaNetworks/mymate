<?php

namespace App\Actions\Discovery;

use App\Enums\DiscoveryStatus;
use App\Models\Credential;
use App\Models\Device;
use App\Models\DiscoveryCandidate;
use App\Models\Subnet;
use App\Services\Discovery\ArpLookup;
use App\Services\Discovery\HostProber;
use App\Services\Discovery\Scanner;
use App\Services\Ping\Pinger;
use App\Support\EngineLog;

/**
 * Sweep one subnet for new devices. CIDR -> batched fping sweep -> for each
 * responder that isn't already a device, probe the read-only credential pool and
 * queue it as a `discovery_candidate` (review queue - never auto-added).
 *
 * Safety (NFR-10): host count is capped by Scanner; only **genuinely new** IPs are
 * credential-probed (a re-scan just bumps `last_seen`), which keeps credential
 * trials minimal and never resurrects an ignored candidate. Returns new-candidate count.
 *
 * A responder that matches no credential is dropped, unless the subnet asks to queue ping-only
 * hosts (`queue_ping_only`, #106): then it's queued as a ping-only candidate, named by its IP and
 * carrying its MAC when a router's ARP cache knows it. A ping-only candidate still waiting in the
 * queue is probed again on each sweep, so a credential added later identifies it just as it would
 * a host that was never queued.
 */
class ScanSubnet
{
    public function __construct(
        private Scanner $scanner,
        private Pinger $pinger,
        private HostProber $prober,
        private ArpLookup $arp,
    ) {}

    public function __invoke(Subnet $subnet): int
    {
        $hosts = $this->scanner->hosts($subnet->cidr);
        if ($hosts === []) {
            EngineLog::warning('discovery: invalid or empty subnet', [
                'subnet_id' => $subnet->id,
                'cidr' => $subnet->cidr,
            ]);
            $subnet->update(['last_scanned_at' => now()]);

            return 0;
        }

        $usable = Scanner::usableCount($subnet->cidr);
        if (count($hosts) < $usable) {
            // No silent truncation: say what we dropped.
            EngineLog::warning('discovery: subnet host count capped', [
                'subnet_id' => $subnet->id,
                'cidr' => $subnet->cidr,
                'usable' => $usable,
                'scanned' => count($hosts),
            ]);
        }

        // Mark the sweep as running so the UI can show live progress; always cleared below.
        $subnet->update(['scanning_since' => now()]);

        try {
            return $this->sweep($subnet, $hosts);
        } finally {
            $subnet->update(['scanning_since' => null, 'last_scanned_at' => now()]);
        }
    }

    /** @param  list<string>  $hosts */
    private function sweep(Subnet $subnet, array $hosts): int
    {
        $reachable = $this->pinger->reachable($hosts);
        $now = now();

        $new = 0;
        $skipped = 0;   // responders that answered ping but matched no credential at all
        $deferred = 0;  // new responders left un-probed this run because the time budget ran out
        $identified = 0; // ping-only candidates a credential now matches
        $pingOnly = [];  // responders to queue as ping-only (the subnet asks for them)

        if ($reachable !== []) {
            // Read-only try-pool - secrets decrypted only inside the prober, never logged.
            $credentials = Credential::all();
            // IPs that are already devices (skip) and existing candidates (update, never dup). This
            // is a central scan, so only the central poll scope counts: an agent-polled device that
            // happens to share an IP is a different box on another site's network (GitHub #49).
            // Only this sweep's responders are looked up, which also leaves out static map objects
            // (mgmt_ip NULL) - a NULL can't be flipped into a key and would fail the whole scan.
            $deviceIps = Device::inPollScope(null)->whereIn('mgmt_ip', $reachable)->pluck('mgmt_ip')->flip();
            $existing = DiscoveryCandidate::whereNull('agent_id')->whereNull('cmr_device_id')->whereIn('ip', $reachable)->get()->keyBy('ip');

            // Probing tries SNMP + RouterOS + SSH per host, which is slow; cap the wall-clock so
            // the job can't blow past its queue timeout. Un-probed responders are just retried on
            // the next scan (found candidates are skipped, so successive sweeps make progress).
            $budget = (int) config('mymate.discovery.scan_probe_budget_s', 45);
            $deadline = $budget > 0 ? microtime(true) + $budget : null;

            // Sort responders: skip devices, bump last_seen on existing candidates, and pick out the
            // queued ping-only ones to re-probe. Never change status (so an ignored candidate stays
            // ignored), and only re-trial creds on a ping-only one still in the queue.
            $fresh = [];
            $retry = [];
            foreach ($reachable as $ip) {
                if ($deviceIps->has($ip)) {
                    continue;
                }
                $candidate = $existing->get($ip);
                if ($candidate === null) {
                    $fresh[] = $ip;

                    continue;
                }

                // A candidate queued before ping-only hosts existed, with nothing matched: now that
                // its range asks for ping-only hosts it becomes one, so it can be added (and retried).
                $legacy = $subnet->queue_ping_only && $candidate->status === DiscoveryStatus::New && ! $candidate->isPromotable();
                $candidate->update(['last_seen' => $now] + ($legacy ? ['ping_only' => true] : []));

                if ($candidate->ping_only && $candidate->status === DiscoveryStatus::New) {
                    $retry[] = $candidate;
                }
            }

            // New hosts first, so re-probing queued ping-only ones never uses up their budget; then
            // the queued ones least recently probed first, so a few slow hosts at the start of the
            // range can't use up the budget on every sweep and starve the rest.
            $retry = collect($retry)->sortBy(fn (DiscoveryCandidate $c) => $c->last_probed_at?->getTimestamp() ?? 0)->values()->all();
            $ordered = array_merge(array_map(fn (string $ip) => [$ip, null], $fresh), array_map(fn (DiscoveryCandidate $c) => [$c->ip, $c], $retry));

            foreach ($ordered as [$ip, $candidate]) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    $deferred++; // out of time - leave this host for the next sweep
                    continue;
                }

                $probe = $this->prober->probe($ip, $credentials);
                $probedAt = now();

                // Queue any host we linked at least one credential to - a poll credential
                // (SNMP/RouterOS) and/or an SSH credential for backups. A host that answers
                // ping but matches nothing is only queued (ping-only) when the subnet asks.
                if (! $probe->matchedAny()) {
                    if ($candidate !== null) {
                        $candidate->update(['last_probed_at' => $probedAt]); // still ping-only

                        continue;
                    }
                    if ($subnet->queue_ping_only) {
                        $pingOnly[$ip] = $probedAt;
                    } else {
                        $skipped++;
                    }

                    continue;
                }

                $match = [
                    'sysname' => $probe->sysname,
                    'detected_method' => $probe->method, // null when only SSH matched (ping-only device)
                    'matched_credential_id' => $probe->credentialId,
                    'matched_ssh_credential_id' => $probe->sshCredentialId,
                    'matched_credential_ids' => $probe->matchedCredentialIds, // all that worked (tags)
                ];

                if ($candidate !== null) {
                    $candidate->update($match + ['ping_only' => false, 'last_probed_at' => $probedAt]); // a credential matches now
                    $identified++;

                    continue;
                }

                DiscoveryCandidate::create($match + [
                    'ip' => $ip,
                    'status' => DiscoveryStatus::New,
                    'first_seen' => $now,
                    'last_seen' => $now,
                    'last_probed_at' => $probedAt,
                ]);
                $new++;
            }

            $macs = $this->arp->macs(array_keys($pingOnly), null);
            foreach ($pingOnly as $ip => $probedAt) {
                DiscoveryCandidate::create([
                    'ip' => $ip,
                    'status' => DiscoveryStatus::New,
                    'ping_only' => true,
                    'mac' => $macs[$ip] ?? null,
                    'first_seen' => $now,
                    'last_seen' => $now,
                    'last_probed_at' => $probedAt,
                ]);
                $new++;
            }
        }

        // last_scanned_at + scanning_since are cleared in the caller's finally.
        EngineLog::info('discovery: subnet scanned', [
            'subnet_id' => $subnet->id,
            'cidr' => $subnet->cidr,
            'hosts' => count($hosts),
            'reachable' => count($reachable),
            'new_candidates' => $new,
            'unidentified_skipped' => $skipped,  // pinged but no credential matched
            'ping_only_queued' => count($pingOnly), // ...queued anyway: the subnet asks for ping-only hosts
            'ping_only_identified' => $identified, // ping-only candidates a credential now matches
            'deferred_to_next_run' => $deferred, // responders un-probed (time budget) - not silent
        ]);

        return $new;
    }
}

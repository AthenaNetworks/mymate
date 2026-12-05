<?php

namespace App\Actions\Agent;

use App\Enums\DiscoveryStatus;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\Device;
use App\Models\DiscoveryCandidate;
use App\Models\Subnet;
use App\Services\Discovery\ArpLookup;
use App\Support\EngineLog;

/**
 * Takes a remote agent's scan results and drops them into the same review queue the central
 * scanner uses. New, identified responders become discovery_candidate rows (we never auto-add
 * a device), and we stamp last_scanned_at on each subnet so its cadence moves on.
 *
 * The agent already did the ping sweep + credential probing locally (inside the mgmt network),
 * so all we do here is apply the same queueing rules as {@see \App\Actions\Discovery\ScanSubnet}:
 * skip IPs that are already devices, bump last_seen for ones we've already got (don't re-trial,
 * don't bring back an ignored candidate), and only queue hosts we actually identified over
 * snmp/routeros. A host that just answers ping has nothing to poll, so it's dropped unless the
 * subnet asks to queue ping-only hosts (`queue_ping_only`, #106). Every agent, old or new, already
 * reports those responders (with no method), so this needs nothing new from the agent.
 *
 * Security: an agent can only report on subnets that are assigned to it. Anything else we drop.
 *
 * @phpstan-type ScanCandidate array{ip:string, sysname?:string, method?:string, credential_id?:int}
 */
class IngestAgentScan
{
    public function __construct(private ArpLookup $arp) {}

    /** @param array<string,mixed> $payload */
    public function __invoke(Agent $agent, array $payload): void
    {
        $subnetResults = $payload['subnets'] ?? [];
        if (! is_array($subnetResults) || $subnetResults === []) {
            return;
        }

        // Only this agent's subnets, indexed by id - a buggy/compromised agent can't scan
        // (or restamp) a subnet that isn't delegated to it.
        $wanted = array_filter(array_map(fn ($s) => $s['subnet_id'] ?? null, $subnetResults));
        $subnets = Subnet::where('agent_id', $agent->id)->whereIn('id', $wanted)->get()->keyBy('id');

        foreach ($subnetResults as $result) {
            $subnet = $subnets->get($result['subnet_id'] ?? 0);
            if ($subnet === null) {
                continue; // not this agent's subnet - ignore
            }
            $this->ingestSubnet($subnet, is_array($result['candidates'] ?? null) ? $result['candidates'] : []);
        }
    }

    /** @param list<array<string,mixed>> $candidates */
    private function ingestSubnet(Subnet $subnet, array $candidates): void
    {
        $now = now();
        $ips = array_values(array_filter(array_map(fn ($c) => $c['ip'] ?? null, $candidates)));

        // IPs that are already devices (skip) and candidates already queued (bump, never dup) -
        // within this agent's scope only. Another site can reuse the same private subnet, so a
        // central or other-agent device with the same IP is a different box (GitHub #49).
        $agentId = $subnet->agent_id;
        $deviceIps = Device::inPollScope($agentId)->whereIn('mgmt_ip', $ips)->pluck('mgmt_ip')->flip();
        $existing = DiscoveryCandidate::where('agent_id', $agentId)->whereNull('cmr_device_id')->whereIn('ip', $ips)->get()->keyBy('ip');

        $new = 0;
        $skipped = 0;
        $pingOnly = [];
        foreach ($candidates as $c) {
            $ip = (string) ($c['ip'] ?? '');
            if ($ip === '' || $deviceIps->has($ip)) {
                continue;
            }

            // The agent tried the credential pool; no method means it only answered ping.
            $method = PollMethod::tryFrom((string) ($c['method'] ?? ''));
            $match = $method === null ? [] : [
                'sysname' => $c['sysname'] ?? null,
                'detected_method' => $method,
                'matched_credential_id' => isset($c['credential_id']) ? (int) $c['credential_id'] : null,
            ];

            $candidate = $existing->get($ip);
            if ($candidate !== null) {
                // Seen again - never re-status (an ignored one stays ignored). The agent probes every
                // responder each sweep, so a ping-only candidate still in the queue picks up a
                // credential added since.
                $queued = $candidate->status === DiscoveryStatus::New;
                $upgrade = $match !== [] && $candidate->ping_only && $queued;
                // A candidate queued before ping-only hosts existed, with nothing matched: in a range
                // that asks for ping-only hosts it's identified if it matches now, else it becomes one.
                $legacy = $subnet->queue_ping_only && $queued && ! $candidate->isPromotable();
                $changes = match (true) {
                    $upgrade, $legacy && $match !== [] => $match + ['ping_only' => false],
                    $legacy => ['ping_only' => true],
                    default => [],
                };
                $candidate->update(['last_seen' => $now] + $changes);

                continue;
            }

            if ($match === []) {
                if ($subnet->queue_ping_only) {
                    $pingOnly[] = $ip;
                } else {
                    $skipped++;
                }

                continue;
            }

            DiscoveryCandidate::create($match + [
                'ip' => $ip,
                // Remember who found it, so promoting it makes an agent-polled device - previously it
                // became a central device the server had no route to.
                'agent_id' => $agentId,
                'status' => DiscoveryStatus::New,
                'first_seen' => $now,
                'last_seen' => $now,
            ]);
            $new++;
        }

        $macs = $this->arp->macs($pingOnly, $agentId);
        foreach ($pingOnly as $ip) {
            DiscoveryCandidate::create([
                'ip' => $ip,
                'agent_id' => $agentId,
                'status' => DiscoveryStatus::New,
                'ping_only' => true,
                'mac' => $macs[$ip] ?? null,
                'first_seen' => $now,
                'last_seen' => $now,
            ]);
            $new++;
        }

        // Results are in: the sweep is done - clear the live scan state + progress counters.
        $subnet->update([
            'last_scanned_at' => $now,
            'scanning_since' => null,
            'scan_total' => null,
            'scan_swept' => null,
            'scan_found' => null,
        ]);

        EngineLog::info('agent: subnet scanned', [
            'subnet_id' => $subnet->id,
            'cidr' => $subnet->cidr,
            'responders' => count($candidates),
            'new_candidates' => $new,
            'unidentified_skipped' => $skipped,
            'ping_only_queued' => count($pingOnly),
        ]);
    }
}

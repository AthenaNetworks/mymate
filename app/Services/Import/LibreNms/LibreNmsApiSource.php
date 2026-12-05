<?php

namespace App\Services\Import\LibreNms;

use App\Support\OutboundHostGuard;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * LibreNMS via its REST API (X-Auth-Token). Devices only - the API doesn't cleanly expose SNMP
 * credentials or custom maps, so an API import maps each device to an existing My Mate
 * credential instead. SSRF-guarded (LibreNMS is typically on an internal address, allowed);
 * redirects are not followed.
 */
class LibreNmsApiSource implements LibreNmsSource
{
    public function __construct(private string $baseUrl, private string $token) {}

    public function devices(): array
    {
        $url = rtrim($this->baseUrl, '/').'/api/v0/devices';
        $target = OutboundHostGuard::inspectUrl($url);
        if ($target->isUnresolved()) {
            throw new RuntimeException('The LibreNMS host name could not be resolved.');
        }
        if (! $target->isSafe()) {
            throw new RuntimeException('The LibreNMS URL is not a safe destination.');
        }

        // Sent to the addresses that were checked, and never on through a redirect: only this
        // URL was checked, and the token header would travel to wherever a redirect points.
        $res = Http::withHeaders(['X-Auth-Token' => $this->token])->timeout(25)->acceptJson()
            ->withoutRedirecting()->withOptions($target->pinned())->get($url);
        if ($res->redirect()) {
            throw new RuntimeException("LibreNMS API answered with a redirect (HTTP {$res->status()}) - enter the address it redirects to.");
        }
        if (! $res->successful()) {
            throw new RuntimeException("LibreNMS API returned HTTP {$res->status()} (check the URL + token).");
        }

        return array_map(static fn (array $d): array => [
            'hostname' => (string) ($d['hostname'] ?? $d['sysName'] ?? ''),
            'ip' => isset($d['ip']) ? (string) $d['ip'] : null,
            'snmp_community' => isset($d['community']) ? (string) $d['community'] : null,
            'snmp_version' => isset($d['snmpver']) ? (string) $d['snmpver'] : null,
            'os' => isset($d['os']) ? (string) $d['os'] : null,
            'hardware' => isset($d['hardware']) ? (string) $d['hardware'] : null,
            'serial' => isset($d['serial']) ? (string) $d['serial'] : null,
            'sysname' => isset($d['sysName']) ? (string) $d['sysName'] : null,
            'disabled' => (bool) ($d['disabled'] ?? false),
        ], array_values((array) $res->json('devices', [])));
    }

    public function maps(): array
    {
        return []; // not available over the API
    }
}

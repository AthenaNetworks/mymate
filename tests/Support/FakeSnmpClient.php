<?php

namespace Tests\Support;

use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpClientException;
use App\Services\Snmp\SnmpCredential;

/**
 * In-memory SnmpClient for tests - no hardware.
 *
 * - `$walks[$oid]` scripts a table walk -> [ifIndex => value].
 * - `$getsByCommunity[$community]` scripts a scalar GET -> [oid => value] (used by
 *   discovery to identify a host by sysName). An unscripted community returns []
 *   by default, or throws (wrong community / timeout) when `$throwOnUnknownGet`.
 */
class FakeSnmpClient implements SnmpClient
{
    /** @var array<string, array<int|string, string>> */
    public array $walks = [];

    /** @var array<string, array<string, string>> community => [oid => value] */
    public array $getsByCommunity = [];

    /** When true, a GET with an unscripted community throws (simulates no response). */
    public bool $throwOnUnknownGet = false;

    /** When true, a table walk throws (simulates an SNMP timeout / filtered port). */
    public bool $throwOnWalk = false;

    /** @var array<string, true> walks of these OIDs throw, the rest answer */
    public array $throwOnWalkOf = [];

    /** @var list<array{oid: string, timeout_us: ?int, retries: ?int}> every walk asked for, in order */
    public array $walkCalls = [];

    /**
     * When set, GETs answer from this [oid => value] table and only for the OIDs asked for (an
     * absent one is just missing, like PhpSnmpClient), and every request lands in $getCalls.
     *
     * @var array<string, string>|null
     */
    public ?array $values = null;

    /** @var list<list<string>> */
    public array $getCalls = [];

    public function get(string $host, SnmpCredential $cred, array $oids): array
    {
        if ($this->values !== null) {
            $this->getCalls[] = $oids;

            return array_intersect_key($this->values, array_flip($oids));
        }

        // Discovery scripts responses by the identity that answered - the community for v1/v2c,
        // the USM user for v3.
        $key = $cred->version === '3' ? $cred->secName : $cred->community;
        if (array_key_exists($key, $this->getsByCommunity)) {
            return $this->getsByCommunity[$key];
        }

        if ($this->throwOnUnknownGet) {
            throw new SnmpClientException("SNMP get failed for {$host}: no response");
        }

        return [];
    }

    public function walk(string $host, SnmpCredential $cred, string $baseOid, ?int $timeoutUs = null, ?int $retries = null): array
    {
        $this->walkCalls[] = ['oid' => $baseOid, 'timeout_us' => $timeoutUs, 'retries' => $retries];
        if ($this->throwOnWalk || isset($this->throwOnWalkOf[$baseOid])) {
            throw new SnmpClientException("SNMP walk failed for {$host}: no response");
        }

        return $this->walks[$baseOid] ?? [];
    }
}

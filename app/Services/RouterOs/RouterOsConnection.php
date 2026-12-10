<?php

namespace App\Services\RouterOs;

/**
 * An open RouterOS API session (one device). Returned by RouterOsClient::open;
 * close() when done. Callers depend on this, not the underlying package.
 */
interface RouterOsConnection
{
    /**
     * Run one command and return its replies as plain associative rows
     * (e.g. `/interface/print` -> list of {.id, name, type, ...}).
     *
     * `$where` adds query words (`?key=value`, as a list of [key, value] pairs since a key may
     * repeat) and `$or` combines all of them with OR (RouterOS's `?#|` operation) instead of the
     * default AND - eg every covering prefix of an address in one route lookup.
     *
     * @param  array<string, string>  $params  attributes, e.g. ['interface' => 'ether1', 'once' => '']
     * @param  list<array{0: string, 1: string}>  $where
     * @return list<array<string, string>>
     *
     * @throws RouterOsClientException
     */
    public function query(string $command, array $params = [], array $where = [], bool $or = false): array;

    public function close(): void;
}

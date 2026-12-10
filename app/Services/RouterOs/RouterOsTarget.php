<?php

namespace App\Services\RouterOs;

use App\Enums\PollMethod;
use App\Models\Device;

/**
 * Connection details for one RouterOS device. Holds the decrypted password in
 * memory only for the duration of a poll - never log this object.
 */
final readonly class RouterOsTarget
{
    public function __construct(
        public string $host,
        public int $port,
        public string $username,
        public string $password,
        public int $timeout,
        public bool $ssl,
        // How long to wait for a command's reply (the package's socket_timeout). Null keeps the
        // package default (30s); the looking glass raises it for a slow traceroute.
        public ?int $readTimeout = null,
    ) {}

    /** The same target, waiting up to $seconds for a command's reply. */
    public function withReadTimeout(int $seconds): self
    {
        return new self($this->host, $this->port, $this->username, $this->password, $this->timeout, $this->ssl, $seconds);
    }

    /**
     * Build a target from a device's RouterOS credential (the one place this
     * resolution lives - used by the throughput driver and the upgrade path).
     * Port 8729 => TLS. Decrypts the credential in memory only.
     *
     * @throws RouterOsClientException when the device has no usable RouterOS credential.
     */
    public static function fromDevice(Device $device): self
    {
        $device->loadMissing('credential');
        $credential = $device->credential;

        if ($credential === null
            || $credential->type !== PollMethod::RouterOs->value
            || ! $credential->username) {
            throw new RouterOsClientException("Device {$device->id} ({$device->name}) has no RouterOS credential.");
        }

        $port = $credential->api_port ?: 8728;

        return new self(
            host: $device->mgmt_ip,
            port: $port,
            username: (string) $credential->username,
            password: (string) $credential->password,
            timeout: max(1, (int) config('mymate.routeros.timeout', 3)),
            ssl: $port === 8729,
        );
    }

    /**
     * For changing a device's config over the API (FR-43): the poll credential when it's a
     * RouterOS one, else the device's separate RouterOS credential (an SNMP-polled MikroTik keeps
     * its API login there). Null when it has neither.
     */
    public static function forConfig(Device $device): ?self
    {
        $device->loadMissing(['credential', 'routerosCredential']);
        foreach ([$device->credential, $device->routerosCredential] as $credential) {
            if ($credential !== null && $credential->type === PollMethod::RouterOs->value && $credential->username) {
                $port = $credential->api_port ?: 8728;

                return new self(
                    host: (string) $device->mgmt_ip,
                    port: $port,
                    username: (string) $credential->username,
                    password: (string) $credential->password,
                    timeout: max(1, (int) config('mymate.routeros.timeout', 3)),
                    ssl: $port === 8729,
                );
            }
        }

        return null;
    }
}

<?php

namespace App\Services\Backup;

use App\Rules\SidecarUrl;
use App\Support\BackupSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin server-side client for the **Rusted** backup engine's HTTP API.
 * Mirrors the shipped LibreNMS relay (`AthenaNetworks\RustedLibrenms\Support\RustedClient`)
 * but on My Mate's conventions: the bearer token stays server-side (never reaches the
 * browser), Rusted binds to loopback, and My Mate proxies the browser's needs.
 *
 * Rusted's API surface (README): bearer-auth on every `/api/*` route, `/healthz` open.
 *   GET  /api/drivers - GET/POST /api/credentials - DELETE /api/credentials/{name}
 *   GET  /api/devices - POST /api/devices (upsert) - GET/DELETE /api/devices/{name}
 *   GET  /api/devices/{name}/history - GET /api/devices/{name}/config (text)
 *   POST /api/devices/{name}/backup (run now)
 *
 * The Rusted URL is trusted admin-only infra pointing at loopback, so - unlike operator-
 * supplied webhooks - calls here are NOT run through OutboundHostGuard's loopback/private
 * checks (see BackupSettings). It does have to be a plain address that isn't link-local or a
 * cloud metadata service ({@see SidecarUrl}), and that is checked on every call.
 */
class RustedClient
{
    /**
     * Ceiling (s) on the housekeeping calls - listing and removing devices/credentials. They are
     * quick local operations in Rusted, and they run inside a device delete or a factory reset,
     * which must not hang for the full backup timeout if the engine is stuck.
     */
    private const CLEANUP_TIMEOUT = 15;

    public function __construct(private BackupSettings $settings) {}

    /** Configured base client: base URL + bearer token + JSON + timeout, no redirects. */
    private function client(): PendingRequest
    {
        if (! $this->settings->configured()) {
            throw new RuntimeException('The backup engine (Rusted) is not configured - set its URL and token in Settings.');
        }

        return Http::baseUrl($this->settings->apiUrl())
            ->withOptions($this->connection())
            ->withToken($this->settings->apiToken())
            ->acceptJson()
            ->withoutRedirecting()
            ->timeout($this->settings->timeout());
    }

    /** The same client with the short housekeeping timeout ({@see self::CLEANUP_TIMEOUT}). */
    private function cleanupClient(): PendingRequest
    {
        return $this->client()->timeout(min(self::CLEANUP_TIMEOUT, $this->settings->timeout()));
    }

    /**
     * The engine's URL is checked here rather than trusted because the settings form checks
     * it: the value can also come from the environment, or from a row saved before the form
     * did. A URL that isn't a plain address is never requested - with a "?" on the end every
     * path below would become a query string and the reply would be shown as a device config.
     * What comes back are the client options that send the request to the addresses the
     * check saw. Throws with the reason only, never the URL: it may hold credentials.
     *
     * @return array<string, mixed>
     */
    private function connection(): array
    {
        return SidecarUrl::pinned($this->settings->apiUrl(), 'backup engine (Rusted)');
    }

    /** Reachability probe - true if Rusted answers `/healthz`. Never throws. */
    public function healthy(): bool
    {
        try {
            return Http::baseUrl($this->settings->apiUrl())
                ->withOptions($this->connection())
                ->timeout(min(10, $this->settings->timeout()))
                ->get('/healthz')
                ->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<int, array<string,mixed>> */
    public function drivers(): array
    {
        return $this->client()->get('/api/drivers')->throw()->json() ?? [];
    }

    /**
     * Install a generated SSH key on a RouterOS device over its API and get the private key
     * back, so the device can be backed up over SSH (RouterOS won't export over the API).
     *
     * @return array{user:string, private_key:string, ssh_port:int, ssh_enabled:bool, ssh_enabled_by:bool}
     */
    public function provisionMikrotikSshKey(string $host, int $port, string $username, string $password): array
    {
        return $this->client()
            ->post('/api/provision/mikrotik-ssh-key', [
                'host' => $host,
                'port' => $port,
                'username' => $username,
                'password' => $password,
            ])
            ->throw()
            ->json();
    }

    /** Upsert a Rusted credential (name-keyed). @param array<string,mixed> $payload */
    public function putCredential(array $payload): void
    {
        $this->client()->post('/api/credentials', $payload)->throw();
    }

    /** Upsert a Rusted device (name-keyed). @param array<string,mixed> $payload */
    public function putDevice(array $payload): void
    {
        $this->client()->post('/api/devices', $payload)->throw();
    }

    /**
     * Remove a Rusted device: its registration, its run history and its stored config file.
     * (Rusted keeps earlier versions in its git repository's history.) A missing device (404)
     * is treated as already gone.
     */
    public function deleteDevice(string $name): void
    {
        $res = $this->cleanupClient()->delete('/api/devices/'.rawurlencode($name));
        if ($res->status() !== 404) {
            $res->throw();
        }
    }

    /**
     * Remove a Rusted credential. A missing one (404) is already gone. Rusted refuses (400) while
     * one of its devices still points at the credential - then this returns false and the caller
     * decides what to do about the secret ({@see blankCredential()}).
     */
    public function deleteCredential(string $name): bool
    {
        $res = $this->cleanupClient()->delete('/api/credentials/'.rawurlencode($name));
        if ($res->status() === 400) {
            return false;
        }
        if ($res->status() !== 404) {
            $res->throw();
        }

        return true;
    }

    /**
     * Overwrite a Rusted credential with an empty login, for one Rusted won't delete yet: the
     * name stays (its devices still reference it) but the password and key are gone. Rusted
     * requires a username, so it gets a placeholder.
     */
    public function blankCredential(string $name): void
    {
        $this->cleanupClient()->post('/api/credentials', [
            'name' => $name, 'username' => 'removed', 'password' => '', 'enable' => '', 'private_key' => '',
        ])->throw();
    }

    /** The name of every device Rusted holds. @return list<string> */
    public function deviceNames(): array
    {
        return $this->names($this->cleanupClient()->get('/api/devices')->throw()->json());
    }

    /** The name of every credential Rusted holds (it never returns the secrets). @return list<string> */
    public function credentialNames(): array
    {
        return $this->names($this->cleanupClient()->get('/api/credentials')->throw()->json());
    }

    /** @return list<string> */
    private function names(mixed $rows): array
    {
        $names = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_string($row['name'] ?? null) && $row['name'] !== '') {
                $names[] = $row['name'];
            }
        }

        return $names;
    }

    /**
     * Backup history for one device, newest first as Rusted returns it. Each row:
     * {started_at, finished_at, status, message, bytes, commit}. A device Rusted doesn't
     * know yet (404) has no history -> [].
     *
     * @return array<int, array<string,mixed>>
     */
    public function history(string $name): array
    {
        $res = $this->client()->get('/api/devices/'.rawurlencode($name).'/history');
        if ($res->status() === 404) {
            return [];
        }

        return $res->throw()->json() ?? [];
    }

    /** Latest stored config text for a device, or null if none is stored yet (404). */
    public function latestConfig(string $name): ?string
    {
        $res = $this->client()->get('/api/devices/'.rawurlencode($name).'/config');
        if ($res->status() === 404) {
            return null;
        }

        return $res->throw()->body();
    }

    /**
     * Config version history (git log of the device's config file), newest first.
     *
     * @return array<int, array{commit:string, date:string, subject:string}>
     */
    public function versions(string $name): array
    {
        $res = $this->client()->get('/api/devices/'.rawurlencode($name).'/versions');
        if ($res->status() === 404) {
            return [];
        }

        return $res->throw()->json() ?? [];
    }

    /** Config text at a specific commit, or null if not found (404). */
    public function configAt(string $name, string $commit): ?string
    {
        $res = $this->client()->get('/api/devices/'.rawurlencode($name).'/config', ['commit' => $commit]);
        if ($res->status() === 404) {
            return null;
        }

        return $res->throw()->body();
    }

    /** Unified diff of a device's config. `from` alone shows what that backup changed. */
    public function diff(string $name, string $from, string $to = ''): ?string
    {
        $res = $this->client()->get('/api/devices/'.rawurlencode($name).'/diff', array_filter(['from' => $from, 'to' => $to]));
        if ($res->status() === 404) {
            return null;
        }

        return $res->throw()->body();
    }

    /**
     * Execute one non-interactive SSH command on a registered device.
     *
     * @return array{device:string,status:string,output:string,duration_ms:int}
     */
    public function execute(string $name, string $command, int $timeout = 30): array
    {
        $res = $this->client()
            ->timeout(max(15, $timeout + 15))
            ->post('/api/devices/'.rawurlencode($name).'/execute', [
                'command' => $command,
                'timeout' => $timeout,
            ]);
        $body = $res->json();
        if (is_array($body) && isset($body['status'])) {
            return $body;
        }
        // Refusals (execution switched off, unknown device) carry the reason in `error`.
        if (is_array($body) && is_string($body['error'] ?? null)) {
            throw new RuntimeException('Rusted: '.$body['error']);
        }

        $res->throw();

        return is_array($body) ? $body : [];
    }

    /**
     * Trigger a backup now and return Rusted's result ({status, message, commit, bytes, ...}).
     * Synchronous - Rusted SSHes to the device and captures the config before responding,
     * which is why callers run this on the isolated `backup` queue with a long timeout.
     *
     * @return array<string,mixed>
     */
    public function backup(string $name): array
    {
        $res = $this->client()->post('/api/devices/'.rawurlencode($name).'/backup');
        $body = $res->json();

        // A failed backup can come back as HTTP 200 with {status:"failed", message:...} or as an
        // error status carrying the same body. Either way, prefer Rusted's own structured result so
        // the device surfaces *why* it failed (e.g. "captured empty configuration") instead of a
        // generic HTTP error. Only when there's no structured result do we let the transport error
        // propagate for the caller ({@see RunDeviceBackup}) to record as the failure message.
        if (is_array($body) && isset($body['status'])) {
            return $body;
        }
        // Refusals (execution switched off, unknown device) carry the reason in `error`.
        if (is_array($body) && is_string($body['error'] ?? null)) {
            throw new RuntimeException('Rusted: '.$body['error']);
        }

        $res->throw();

        return is_array($body) ? $body : [];
    }
}

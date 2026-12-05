<?php

namespace App\Actions\Backup;

use App\Models\Device;
use App\Services\Backup\RustedClient;
use App\Support\BackupSettings;
use App\Support\RustedDrivers;
use RuntimeException;

/**
 * Push (upsert) a device - and the SSH credential it should be backed up with - into the
 * Rusted engine. Idempotent: called before every backup run so Rusted's
 * inventory always matches My Mate's (name, host, driver, enabled flag, credential).
 *
 * Credential resolution (device-specific first, then a Settings fallback):
 *  1. the device's dedicated SSH credential if set - pushed as `mymate-cred-{id}`;
 *  2. else the device's own poll credential if it carries an SSH-usable username/password
 *     (RouterOS-API logins double as SSH logins) - pushed as `mymate-cred-{id}`;
 *  3. else the default SSH credential from Settings - pushed as `mymate-default`;
 *  4. else fail loudly - a backup can't run without a login.
 *
 * Secrets are only ever sent onward to the (localhost, trusted) Rusted API - never logged.
 */
class RegisterBackupDevice
{
    /** The Rusted name of the default SSH login from Settings. */
    public const DEFAULT_CREDENTIAL = 'mymate-default';

    /** Rusted names of the credentials My Mate pushes are this + the credential id. */
    public const CREDENTIAL_PREFIX = 'mymate-cred-';

    public function __construct(
        private RustedClient $client,
        private BackupSettings $settings,
    ) {}

    public function __invoke(Device $device): void
    {
        $driver = $device->backup_driver ?: RustedDrivers::suggestFor($device);
        if ($driver === null) {
            throw new RuntimeException("No backup driver for '{$device->name}' - set one before backing it up.");
        }

        [$credentialName, $credentialPayload] = $this->resolveCredential($device);
        $this->client->putCredential($credentialPayload);

        $this->client->putDevice([
            'name' => self::rustedName($device),
            'host' => $device->mgmt_ip,
            'port' => (int) config('mymate.backup.ssh_port', 22),
            'driver' => $driver,
            'credential' => $credentialName,
            'group' => (string) config('mymate.backup.group', 'mymate'),
            'enabled' => (bool) $device->backup_enabled,
        ]);
    }

    /** The stable Rusted device name for a My Mate device ("{prefix}{id}"). */
    public static function rustedName(Device $device): string
    {
        return config('mymate.backup.device_prefix', 'mymate-').$device->id;
    }

    /** The Rusted credential name for a My Mate credential ("mymate-cred-{id}"). */
    public static function credentialName(int $credentialId): string
    {
        return self::CREDENTIAL_PREFIX.$credentialId;
    }

    /**
     * @return array{0: string, 1: array<string,mixed>} [credentialName, rustedCredentialPayload]
     */
    private function resolveCredential(Device $device): array
    {
        // 1. a dedicated SSH credential wins; 2. else the poll credential if SSH-usable.
        // Accessing username/password triggers the model's `encrypted` cast (decrypt).
        foreach ([$device->sshCredential, $device->credential] as $cred) {
            if ($cred !== null && (string) $cred->username !== '') {
                return [self::credentialName($cred->id), [
                    'name' => self::credentialName($cred->id),
                    'username' => (string) $cred->username,
                    'password' => (string) $cred->password,
                    'enable' => '',
                    // Key-based SSH (e.g. a key provisioned onto a MikroTik over the API).
                    'private_key' => (string) $cred->private_key,
                ]];
            }
        }

        $fallback = $this->settings->defaultSshCredential();
        if ($fallback !== null) {
            return [self::DEFAULT_CREDENTIAL, [
                'name' => self::DEFAULT_CREDENTIAL,
                'username' => $fallback['username'],
                'password' => $fallback['password'],
                'enable' => $fallback['enable'],
                'private_key' => '',
            ]];
        }

        throw new RuntimeException(
            "No SSH credential for '{$device->name}' - attach a RouterOS credential or set a default SSH login in Settings.",
        );
    }
}

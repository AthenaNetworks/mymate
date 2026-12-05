<?php

namespace App\Actions\Backup;

use App\Services\Backup\RustedClient;
use App\Support\BackupSettings;
use App\Support\EngineLog;
use Illuminate\Http\Client\ConnectionException;

/**
 * Remove from the Rusted engine what My Mate put there, for the paths that delete devices and
 * credentials wholesale (a factory reset, a "fresh" Dude import) and so have no rows left to
 * walk: the devices it registered ("mymate-{id}" - their run history and stored config go with
 * them) and the SSH logins it pushed ("mymate-cred-{id}", "mymate-default").
 *
 * It asks Rusted what it holds rather than trusting the database, which also sweeps up entries
 * whose device was deleted before deletes cleaned up after themselves. Only names in My Mate's
 * own namespace are ever touched - anything else in the engine belongs to someone else.
 *
 * Best-effort like {@see DeregisterBackupDevice}: Rusted being down, slow or not configured
 * must never fail the reset or import that called it. What couldn't be removed is logged.
 * Device and credential ids are never handed out twice (see FactoryReset), so an entry left
 * behind can't be picked up by a later device.
 */
class PurgeBackupEngine
{
    /** Give up after this long (s), so a large fleet can't hold a web request open. */
    private const BUDGET_SECONDS = 30;

    public function __construct(
        private RustedClient $client,
        private BackupSettings $settings,
        private ForgetBackupCredential $forgetCredential,
    ) {}

    /** Every device and login My Mate ever registered, the default SSH login included. */
    public function everything(): void
    {
        $this->purge(fn (int $id): bool => true, fn (int $id): bool => true, withDefaultLogin: true);
    }

    /**
     * Just these devices and credentials (by My Mate id).
     *
     * @param  list<int>  $deviceIds
     * @param  list<int>  $credentialIds
     */
    public function only(array $deviceIds, array $credentialIds): void
    {
        if ($deviceIds === [] && $credentialIds === []) {
            return;
        }

        $devices = array_flip($deviceIds);
        $credentials = array_flip($credentialIds);

        $this->purge(fn (int $id): bool => isset($devices[$id]), fn (int $id): bool => isset($credentials[$id]), withDefaultLogin: false);
    }

    /**
     * @param  callable(int): bool  $wantsDevice
     * @param  callable(int): bool  $wantsCredential
     */
    private function purge(callable $wantsDevice, callable $wantsCredential, bool $withDefaultLogin): void
    {
        if (! $this->settings->configured()) {
            return;
        }

        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $removed = 0;
        $left = 0;

        try {
            $devicePrefix = (string) config('mymate.backup.device_prefix', 'mymate-');
            foreach ($this->client->deviceNames() as $name) {
                $id = self::idFrom($name, $devicePrefix);
                if ($id === null || ! $wantsDevice($id)) {
                    continue;
                }
                if (microtime(true) > $deadline) {
                    $left++;

                    continue;
                }
                try {
                    $this->client->deleteDevice($name);
                    $removed++;
                } catch (ConnectionException $e) {
                    throw $e; // the engine has gone away - no point trying the rest one by one
                } catch (\Throwable $e) {
                    $left++;
                    EngineLog::warning('backup: purge could not remove a device', ['name' => $name, 'error' => $e->getMessage()]);
                }
            }

            // Logins after devices: Rusted won't delete one a device still points at.
            foreach ($this->client->credentialNames() as $name) {
                $id = self::idFrom($name, RegisterBackupDevice::CREDENTIAL_PREFIX);
                $wanted = $id !== null ? $wantsCredential($id) : ($withDefaultLogin && $name === RegisterBackupDevice::DEFAULT_CREDENTIAL);
                if (! $wanted) {
                    continue;
                }
                if (microtime(true) > $deadline) {
                    $left++;

                    continue;
                }
                ($this->forgetCredential)($name); // logs its own failures
            }
        } catch (\Throwable $e) {
            EngineLog::warning('backup: purge failed - entries may remain in the backup engine', ['error' => $e->getMessage()]);

            return;
        }

        if ($left > 0) {
            EngineLog::warning('backup: purge incomplete - entries remain in the backup engine', ['removed_devices' => $removed, 'left' => $left]);
        } elseif ($removed > 0) {
            EngineLog::info('backup: purged devices from the backup engine', ['removed_devices' => $removed]);
        }
    }

    /** The My Mate id in a Rusted name of the form "{prefix}{digits}", else null. */
    private static function idFrom(string $name, string $prefix): ?int
    {
        $suffix = substr($name, strlen($prefix));

        return $prefix !== '' && str_starts_with($name, $prefix) && ctype_digit($suffix) ? (int) $suffix : null;
    }
}

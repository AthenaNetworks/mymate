<?php

namespace App\Actions\Backup;

use App\Services\Backup\RustedClient;
use App\Support\BackupSettings;
use App\Support\EngineLog;

/**
 * Remove an SSH login My Mate pushed to the Rusted engine ("mymate-cred-{id}", or the default
 * one) - called when the credential is deleted here, so its username, password and private key
 * don't stay in the engine's store.
 *
 * Rusted refuses to delete a credential while one of its devices still points at it, which is
 * the case until that device is next registered with another login. Then the credential is
 * blanked instead: the name stays, the secret goes.
 *
 * Best-effort like {@see DeregisterBackupDevice}: never blocks the delete that called it.
 */
class ForgetBackupCredential
{
    public function __construct(private RustedClient $client, private BackupSettings $settings) {}

    /** @param  int|string  $credential  a My Mate credential id, or a Rusted credential name */
    public function __invoke(int|string $credential): void
    {
        if (! $this->settings->configured()) {
            return;
        }

        $name = is_int($credential) ? RegisterBackupDevice::credentialName($credential) : $credential;

        try {
            if (! $this->client->deleteCredential($name)) {
                $this->client->blankCredential($name);
            }
        } catch (\Throwable $e) {
            EngineLog::warning('backup: credential removal failed', [
                'credential' => $name,
                'error' => $e->getMessage(),
            ]);
        }
    }
}

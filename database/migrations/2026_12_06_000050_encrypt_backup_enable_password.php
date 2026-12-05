<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The default backup login's enable (privileged-mode) password used to sit in the
 * `backup.rusted` settings row as typed, beside an encrypted API token and SSH password.
 * It is a secret like them and is now stored the same way, so encrypt the value an older
 * version left behind. Done here rather than on the next save so it doesn't stay readable
 * in the database (and its dumps) until somebody happens to save the backup settings.
 */
return new class extends Migration
{
    private const KEY = 'backup.rusted';

    public function up(): void
    {
        $this->rewrite(function (string $stored): string {
            // Already encrypted (this migration being retried) - leave it alone.
            return $this->decrypt($stored) !== null ? $stored : Crypt::encryptString($stored);
        });
    }

    /** Back to the plain value, which is the only form the older code can read. */
    public function down(): void
    {
        $this->rewrite(fn (string $stored): string => $this->decrypt($stored) ?? $stored);
    }

    /** @param callable(string): string $change */
    private function rewrite(callable $change): void
    {
        $row = DB::table('settings')->where('key', self::KEY)->first();
        $value = $row === null ? null : json_decode((string) $row->value, true);
        if (! is_array($value) || ! is_string($value['ssh_enable'] ?? null) || $value['ssh_enable'] === '') {
            return; // nothing stored
        }

        $value['ssh_enable'] = $change($value['ssh_enable']);
        DB::table('settings')->where('id', $row->id)->update(['value' => json_encode($value)]);
    }

    private function decrypt(string $stored): ?string
    {
        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return null;
        }
    }
};

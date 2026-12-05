<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The LibreNMS import used to name each credential it created "LibreNMS: <community>". The
 * community is a secret - encrypted in its own column and never returned by the API - but the
 * name is stored in clear and shown to every operator, so the secret leaked through it. New
 * imports use "LibreNMS SNMP 1", "LibreNMS SNMP 2", ...; this renames the rows left behind.
 *
 * Only a row whose name is still exactly "LibreNMS: " + its own community is renamed, so a
 * credential the operator has since renamed (or whose name merely starts the same way) is left
 * alone. A row that can't be decrypted (APP_KEY changed) is skipped rather than failing the
 * migration - we can't tell what its community was.
 */
return new class extends Migration
{
    private const OLD_PREFIX = 'LibreNMS: ';

    private const NEW_PREFIX = 'LibreNMS SNMP ';

    public function up(): void
    {
        $leaky = [];
        foreach (DB::table('credentials')->where('type', 'snmp')->where('name', 'like', self::OLD_PREFIX.'%')->orderBy('id')->get(['id', 'name', 'snmp_community']) as $row) {
            if ($row->snmp_community === null || $row->snmp_community === '') {
                continue;
            }
            try {
                $community = Crypt::decryptString($row->snmp_community);
            } catch (Throwable) {
                continue;
            }
            if ($row->name === self::OLD_PREFIX.$community) {
                $leaky[] = $row->id;
            }
        }

        if ($leaky === []) {
            return;
        }

        // Carry on numbering after any "LibreNMS SNMP n" a newer import has already created.
        $number = 0;
        foreach (DB::table('credentials')->where('name', 'like', self::NEW_PREFIX.'%')->pluck('name') as $name) {
            $suffix = substr($name, strlen(self::NEW_PREFIX));
            if (ctype_digit($suffix)) {
                $number = max($number, (int) $suffix);
            }
        }

        foreach ($leaky as $id) {
            DB::table('credentials')->where('id', $id)->update(['name' => self::NEW_PREFIX.(++$number)]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the old names exposed the community, so they are not put back.
    }
};

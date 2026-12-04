<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two indexes on outages:
 *
 *  - (started_at): the Outages page's time range and histogram read outages by start time across
 *    every device; the only index so far is (device_id, started_at), which can't serve that.
 *  - (started_at) WHERE ended_at IS NULL: the outages still open. The nav badge asks for these
 *    every 15 seconds for every signed-in operator, and the list always includes them; without it
 *    that's a full scan of the table each time.
 *
 * Built CONCURRENTLY so a large outages table stays writable (the pollers record outages) while
 * they build, which can't run inside a transaction. A concurrent build that fails part-way leaves
 * an invalid index behind under the same name, so a leftover is dropped and rebuilt, and a valid
 * one (an operator built it by hand first) is kept.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'outages_started_at_index' => '(started_at)',
        'outages_open_started_at_index' => '(started_at) WHERE ended_at IS NULL',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $state = $this->indexState($name);
            if ($state === true) {
                continue;
            }
            if ($state === false) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
            }
            DB::statement("CREATE INDEX CONCURRENTLY {$name} ON outages {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }

    /** null when absent, true when live, false when an invalid leftover of an interrupted build. */
    private function indexState(string $name): ?bool
    {
        $row = DB::selectOne(
            'select i.indisvalid from pg_index i '
            .'join pg_class ic on ic.oid = i.indexrelid '
            .'join pg_class tc on tc.oid = i.indrelid '
            .'join pg_namespace tn on tn.oid = tc.relnamespace '
            .'where ic.relname = ? and tc.relname = ? and tn.nspname = current_schema()',
            [$name, 'outages']
        );

        return $row === null ? null : (bool) $row->indisvalid;
    }
};

<?php

namespace App\Actions\Syslog;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes the receiver's syslog rule matches (FR-42) as one row per policy and subject, holding the
 * current burst: matches that arrive within the rule's quiet period of the previous one add to
 * it; a match after a longer gap starts a new burst (count and first match reset). The alert
 * evaluator reads these rows; see EvaluateAlerts::syslogMatches().
 */
class RecordSyslogHits
{
    /** @param  array<string, array{alert_policy_id:int, subject_key:string, device_id:?int, source_ip:string, first:\DateTimeInterface, last:\DateTimeInterface, count:int, last_message:string, quiet_minutes:int}>  $hits */
    public function __invoke(array $hits): void
    {
        if ($hits === []) {
            return;
        }

        $now = now()->format('Y-m-d H:i:s');
        foreach ($hits as $h) {
            $first = Carbon::instance($h['first'])->utc()->format('Y-m-d H:i:s.v');
            $last = Carbon::instance($h['last'])->utc()->format('Y-m-d H:i:s.v');
            try {
                // Its own transaction (a savepoint if one is already open), so a failed row
                // can't leave an enclosing transaction aborted.
                DB::transaction(fn () => $this->upsert($h, $first, $last, $now));
            } catch (QueryException) {
                // The policy or device was deleted since the receiver loaded its rules (a foreign
                // key fails). Skip that one; the next reload drops the rule.
            }
        }
    }

    /** @param  array{alert_policy_id:int, subject_key:string, device_id:?int, source_ip:string, count:int, last_message:string, quiet_minutes:int}  $h */
    private function upsert(array $h, string $first, string $last, string $now): void
    {
        DB::statement(
            'INSERT INTO syslog_alert_hits (alert_policy_id, subject_key, device_id, source_ip, first_match_at, last_match_at, match_count, last_message, created_at, updated_at)'
            .' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            .' ON CONFLICT (alert_policy_id, subject_key) DO UPDATE SET'
            // A gap longer than the quiet period ended the last burst: start a new one.
            .' match_count = CASE WHEN syslog_alert_hits.last_match_at < EXCLUDED.first_match_at - make_interval(mins => ?)'
            .' THEN EXCLUDED.match_count ELSE syslog_alert_hits.match_count + EXCLUDED.match_count END,'
            .' first_match_at = CASE WHEN syslog_alert_hits.last_match_at < EXCLUDED.first_match_at - make_interval(mins => ?)'
            .' THEN EXCLUDED.first_match_at ELSE syslog_alert_hits.first_match_at END,'
            .' last_match_at = GREATEST(syslog_alert_hits.last_match_at, EXCLUDED.last_match_at),'
            .' last_message = EXCLUDED.last_message,'
            .' device_id = EXCLUDED.device_id,'
            .' source_ip = EXCLUDED.source_ip,'
            .' updated_at = EXCLUDED.updated_at',
            [
                $h['alert_policy_id'], $h['subject_key'], $h['device_id'], $h['source_ip'],
                $first, $last, $h['count'], $h['last_message'],
                $now, $now, $h['quiet_minutes'], $h['quiet_minutes'],
            ],
        );
    }
}

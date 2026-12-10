<?php

namespace App\Actions\Syslog;

use App\Actions\History\ManageHistoryPartitions;
use App\Services\Syslog\SourceResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes one batch of received syslog messages (FR-41): the messages in bulk, and one upsert per
 * sender IP for the Senders tab. Called by the receiver about once a second, never per message.
 *
 * Messages from senders that aren't a device are kept (device_id null) unless
 * mymate.syslog.store_unmatched is off; the sender row is recorded either way, so the operator
 * can still see who is sending and assign them.
 */
class StoreSyslogBatch
{
    private const CHUNK = 500;

    public function __construct(private ManageHistoryPartitions $partitions) {}

    /**
     * @param  list<array{received_at:Carbon, source_ip:string, facility:int, severity:int, hostname:?string, program:?string, message:string}>  $messages
     * @return array{stored:int, latest_id:?int}
     */
    public function __invoke(array $messages, SourceResolver $resolver): array
    {
        if ($messages === []) {
            return ['stored' => 0, 'latest_id' => null];
        }

        $keepUnmatched = (bool) config('mymate.syslog.store_unmatched', true);
        $rows = [];
        $senders = [];
        foreach ($messages as $msg) {
            $ip = $msg['source_ip'];
            $at = $msg['received_at']->copy()->utc();
            $s = $senders[$ip] ?? ['count' => 0, 'first' => $at, 'last' => $at, 'hostname' => null];
            $s['count']++;
            $s['last'] = $at->greaterThan($s['last']) ? $at : $s['last'];
            $s['hostname'] = $msg['hostname'] ?? $s['hostname'];
            $senders[$ip] = $s;

            $deviceId = $resolver->resolve($ip);
            if ($deviceId === null && ! $keepUnmatched) {
                continue;
            }
            $rows[] = [
                'received_at' => $at->format('Y-m-d H:i:s.v'),
                'source_ip' => $ip,
                'device_id' => $deviceId,
                'facility' => $msg['facility'],
                'severity' => $msg['severity'],
                'hostname' => $msg['hostname'],
                'program' => $msg['program'],
                'message' => $msg['message'],
            ];
        }

        $latestId = $rows === [] ? null : $this->insert($rows);
        $this->upsertSenders($senders);

        return ['stored' => count($rows), 'latest_id' => $latestId];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return int the last id handed out
     */
    private function insert(array $rows): int
    {
        try {
            $this->insertChunks($rows);
        } catch (QueryException $e) {
            // A day with no partition yet: partition maintenance hasn't run since a fresh install
            // or a long outage. Make the partition and try once more.
            if (! str_contains($e->getMessage(), 'no partition')) {
                throw $e;
            }
            foreach (array_unique(array_map(fn ($r) => substr((string) $r['received_at'], 0, 10), $rows)) as $day) {
                $this->partitions->ensure('syslog_messages', 'day', Carbon::parse($day));
            }
            $this->insertChunks($rows);
        }

        return (int) DB::selectOne("SELECT currval(pg_get_serial_sequence('syslog_messages', 'id')) AS id")->id;
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function insertChunks(array $rows): void
    {
        DB::transaction(function () use ($rows): void {
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                DB::table('syslog_messages')->insert($chunk);
            }
        });
    }

    /** @param  array<string, array{count:int, first:Carbon, last:Carbon, hostname:?string}>  $senders */
    private function upsertSenders(array $senders): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        foreach ($senders as $ip => $s) {
            $rows[] = [
                'source_ip' => $ip,
                'last_hostname' => $s['hostname'] !== null ? mb_substr($s['hostname'], 0, 255) : null,
                'message_count' => $s['count'],
                'first_seen_at' => $s['first']->format('Y-m-d H:i:s'),
                'last_seen_at' => $s['last']->format('Y-m-d H:i:s'),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $r) {
                $values[] = '(?, ?, ?, ?, ?, ?, ?)';
                array_push($bindings, ...array_values($r));
            }
            DB::statement(
                'INSERT INTO syslog_sources (source_ip, last_hostname, message_count, first_seen_at, last_seen_at, created_at, updated_at) VALUES '
                .implode(', ', $values)
                .' ON CONFLICT (source_ip) DO UPDATE SET'
                .' message_count = syslog_sources.message_count + EXCLUDED.message_count,'
                .' last_seen_at = GREATEST(syslog_sources.last_seen_at, EXCLUDED.last_seen_at),'
                .' last_hostname = COALESCE(EXCLUDED.last_hostname, syslog_sources.last_hostname),'
                .' updated_at = EXCLUDED.updated_at',
                $bindings,
            );
        }
    }
}

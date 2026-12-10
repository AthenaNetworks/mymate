<?php

namespace App\Services\Syslog;

use App\Actions\Syslog\RecordSyslogHits;
use App\Actions\Syslog\StoreSyslogBatch;
use App\Events\SyslogReceived;
use App\Support\EngineLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The socket-free core of the `mymate:syslog` daemon (FR-41), so it can be tested without a
 * network: accept() each raw message as it arrives, flush() to write the buffer, tick() once a
 * second for the timers. The command only wires sockets and timers to these.
 *
 * Buffers and bulk-writes (every FLUSH_SIZE messages or each tick), caps intake at max_rate
 * messages a second (the excess is dropped and counted), and publishes its health to the cache
 * for the Setup panel. A database error drops that batch and reconnects; it never kills the
 * daemon, since syslog is best effort by nature.
 *
 * After each stored batch it matches the messages against the syslog alert rules (FR-42) and
 * records the hits for the alert evaluator. The rules are reloaded every 10 seconds; a failure
 * there is logged and never affects receiving.
 */
class SyslogReceiver
{
    public const STATUS_KEY = 'syslog:status';

    public const FLUSH_SIZE = 500;

    /** A buffer this big means the database has stopped keeping up; drop rather than grow. */
    public const MAX_BUFFER = 20000;

    private const BROADCAST_EVERY = 2.0;

    private const STATUS_EVERY = 10.0;

    private const RESOLVER_EVERY = 60.0;

    /** @var list<array{received_at:Carbon, source_ip:string, facility:int, severity:int, hostname:?string, program:?string, message:string}> */
    private array $buffer = [];

    private int $windowStart = 0;

    private int $windowCount = 0;

    private int $received = 0;

    private int $stored = 0;

    private int $dropped = 0;

    /** @var array<int, int> unix second => messages received, for "last minute" */
    private array $perSecond = [];

    private ?string $lastMessageAt = null;

    private ?int $pendingLatestId = null;

    private int $pendingCount = 0;

    private float $lastBroadcast = 0.0;

    private float $lastStatus = 0.0;

    private float $lastResolver = 0.0;

    private ?string $resolverVersion = null;

    private string $startedAt;

    /** @param  array{host:string, port:int, tcp:bool}  $listen */
    public function __construct(
        private SyslogParser $parser,
        private SourceResolver $resolver,
        private StoreSyslogBatch $store,
        private array $listen,
        private int $maxRate,
        private ?SyslogRuleMatcher $rules = null,
        private ?RecordSyslogHits $recordHits = null,
    ) {
        $this->startedAt = now()->toIso8601String();
        $this->reloadResolver();
        $this->reloadRules();
    }

    /** One message off the wire. Returns false when it was dropped by the rate cap. */
    public function accept(string $raw, string $sourceIp, ?Carbon $at = null): bool
    {
        $at ??= now();
        $second = $at->getTimestamp();
        if ($second !== $this->windowStart) {
            $this->windowStart = $second;
            $this->windowCount = 0;
        }
        $this->perSecond[$second] = ($this->perSecond[$second] ?? 0) + 1;
        $this->received++;

        if (++$this->windowCount > $this->maxRate || count($this->buffer) >= self::MAX_BUFFER) {
            $this->dropped++;

            return false;
        }

        $this->buffer[] = ['received_at' => $at, 'source_ip' => SourceResolver::normalise($sourceIp)] + $this->parser->parse($raw);
        $this->lastMessageAt = $at->toIso8601String();

        return true;
    }

    public function shouldFlush(): bool
    {
        return count($this->buffer) >= self::FLUSH_SIZE;
    }

    public function flush(): int
    {
        if ($this->buffer === []) {
            return 0;
        }
        $batch = $this->buffer;
        $this->buffer = [];

        try {
            $result = ($this->store)($batch, $this->resolver);
        } catch (\Throwable $e) {
            $this->dropped += count($batch);
            EngineLog::warning('syslog batch failed', ['messages' => count($batch), 'error' => $e->getMessage()]);
            DB::reconnect();

            return 0;
        }

        $this->stored += $result['stored'];
        $this->matchRules($batch);
        if ($result['latest_id'] !== null) {
            $this->pendingLatestId = $result['latest_id'];
            $this->pendingCount += $result['stored'];
        }

        return $result['stored'];
    }

    /** Once a second: write the buffer, then the throttled broadcast, status and resolver refresh. */
    public function tick(?float $now = null): void
    {
        $now ??= microtime(true);
        $this->flush();

        if ($this->pendingLatestId !== null && $now - $this->lastBroadcast >= self::BROADCAST_EVERY) {
            try {
                event(new SyslogReceived($this->pendingLatestId, $this->pendingCount));
            } catch (\Throwable $e) {
                EngineLog::warning('syslog broadcast failed', ['error' => $e->getMessage()]);
            }
            $this->pendingLatestId = null;
            $this->pendingCount = 0;
            $this->lastBroadcast = $now;
        }

        if ($now - $this->lastStatus >= self::STATUS_EVERY) {
            $this->lastStatus = $now;
            $this->publishStatus();
            $this->reloadRules();
            // An assignment changed on the Senders tab: pick it up now, not on the next minute.
            if (Cache::get(SourceResolver::VERSION_KEY) !== $this->resolverVersion) {
                $this->reloadResolver($now);
            }
        }

        if ($now - $this->lastResolver >= self::RESOLVER_EVERY) {
            $this->reloadResolver($now);
        }
    }

    public function publishStatus(): void
    {
        $cutoff = now()->getTimestamp() - 60;
        $this->perSecond = array_filter($this->perSecond, fn (int $second): bool => $second > $cutoff, ARRAY_FILTER_USE_KEY);

        Cache::put(self::STATUS_KEY, [
            'pid' => getmypid(),
            'started_at' => $this->startedAt,
            'updated_at' => now()->toIso8601String(),
            'host' => $this->listen['host'],
            'port' => $this->listen['port'],
            'tcp' => $this->listen['tcp'],
            'received' => $this->received,
            'stored' => $this->stored,
            'dropped' => $this->dropped,
            'last_minute' => array_sum($this->perSecond),
            'last_message_at' => $this->lastMessageAt,
        ], 120);
    }

    /** @return array{received:int, stored:int, dropped:int, buffered:int} */
    public function counters(): array
    {
        return ['received' => $this->received, 'stored' => $this->stored, 'dropped' => $this->dropped, 'buffered' => count($this->buffer)];
    }

    /**
     * Match a stored batch against the syslog alert rules and record the hits. Messages from
     * unmatched senders are skipped when they aren't kept (store_unmatched off).
     *
     * @param  list<array{received_at:Carbon, source_ip:string, facility:int, severity:int, hostname:?string, program:?string, message:string}>  $batch
     */
    private function matchRules(array $batch): void
    {
        if ($this->rules === null || $this->recordHits === null || ! $this->rules->hasRules()) {
            return;
        }
        $keepUnmatched = (bool) config('mymate.syslog.store_unmatched', true);

        try {
            $messages = [];
            foreach ($batch as $msg) {
                $deviceId = $this->resolver->resolve($msg['source_ip']);
                if ($deviceId === null && ! $keepUnmatched) {
                    continue;
                }
                $messages[] = $msg + ['device_id' => $deviceId];
            }
            ($this->recordHits)($this->rules->match($messages));
        } catch (\Throwable $e) {
            EngineLog::warning('syslog rule matching failed', ['error' => $e->getMessage()]);
        }
    }

    private function reloadRules(): void
    {
        if ($this->rules === null) {
            return;
        }
        try {
            $this->rules->load();
        } catch (\Throwable $e) {
            // Keep the rules we had; the next reload tries again.
            EngineLog::warning('syslog rule reload failed', ['error' => $e->getMessage()]);
        }
    }

    private function reloadResolver(?float $now = null): void
    {
        try {
            $this->resolverVersion = Cache::get(SourceResolver::VERSION_KEY);
            $this->resolver->refresh();
        } catch (\Throwable $e) {
            // Keep matching with what we had; the next refresh tries again.
            EngineLog::warning('syslog sender map refresh failed', ['error' => $e->getMessage()]);
        }
        $this->lastResolver = $now ?? microtime(true);
    }
}

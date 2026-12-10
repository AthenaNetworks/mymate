<?php

namespace App\Http\Controllers\Api;

use App\Actions\Syslog\QueueSyslogSetup;
use App\Http\Controllers\Controller;
use App\Http\Requests\Syslog\TestSyslogRuleRequest;
use App\Models\Device;
use App\Models\SyslogSource;
use App\Services\Syslog\SourceResolver;
use App\Services\Syslog\SyslogReceiver;
use App\Services\Syslog\SyslogRule;
use App\Services\Syslog\SyslogRuleMatcher;
use App\Support\Settings;
use App\Support\SyslogSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Received syslog (FR-41): the message list behind the Syslog page and the device page tab, the
 * Senders tab (who's sending, matched to which device, with the operator's assignment), and the
 * receiver's status for the Setup panel.
 *
 * Restricted operators never reach this (RestrictedAccess doesn't allow `syslog.*`): a message
 * from an unassigned sender can't be scoped to their maps. Assigning a sender is a write, so
 * RestrictWritesToAdmins keeps it admin-only.
 */
class SyslogController extends Controller
{
    private const DEFAULT_LIMIT = 200;

    private const MAX_LIMIT = 500;

    /** How many of the latest messages Test pattern tries a rule on. */
    public const TEST_SCAN = 5000;

    /** Time presets the page offers; null means no time limit (paging by id still applies). */
    public const RANGES = ['15m' => 900, '1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    /**
     * Newest first. Filters: device_id, source_ip, unmatched, severity (this or worse, 0-7),
     * facility, program (contains), q (message contains), range or since/until. Paging:
     * before_id (older than) for "Load older", after_id (newer than) for live updates.
     */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'device_id' => ['sometimes', 'integer', 'min:1'],
            'source_ip' => ['sometimes', 'ip'],
            'unmatched' => ['sometimes', 'boolean'],
            'severity' => ['sometimes', 'integer', 'between:0,7'],
            'facility' => ['sometimes', 'integer', 'between:0,23'],
            'program' => ['sometimes', 'string', 'max:128'],
            'q' => ['sometimes', 'string', 'max:200'],
            'range' => ['sometimes', 'string', Rule::in(array_keys(self::RANGES))],
            'since' => ['sometimes', 'date'],
            'until' => ['sometimes', 'date'],
            'before_id' => ['sometimes', 'integer', 'min:1'],
            'after_id' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'between:1,'.self::MAX_LIMIT],
        ]);
        $limit = (int) ($v['limit'] ?? self::DEFAULT_LIMIT);

        $q = DB::table('syslog_messages as m')
            ->leftJoin('devices as d', 'd.id', '=', 'm.device_id')
            ->select(['m.id', 'm.received_at', 'm.source_ip', 'm.device_id', 'd.name as device_name',
                'm.facility', 'm.severity', 'm.hostname', 'm.program', 'm.message']);

        if (isset($v['device_id'])) {
            $q->where('m.device_id', (int) $v['device_id']);
        }
        if (isset($v['source_ip'])) {
            $q->where('m.source_ip', SourceResolver::normalise($v['source_ip']));
        }
        if ($request->boolean('unmatched')) {
            $q->whereNull('m.device_id');
        }
        if (isset($v['severity'])) {
            $q->where('m.severity', '<=', (int) $v['severity']);
        }
        if (isset($v['facility'])) {
            $q->where('m.facility', (int) $v['facility']);
        }
        if (($v['program'] ?? '') !== '') {
            $q->where('m.program', 'ilike', '%'.self::escapeLike($v['program']).'%');
        }
        if (($v['q'] ?? '') !== '') {
            $q->where('m.message', 'ilike', '%'.self::escapeLike($v['q']).'%');
        }

        // Always bound by time when we can: it lets Postgres skip whole day partitions.
        if (isset($v['range'])) {
            $q->where('m.received_at', '>=', now()->utc()->subSeconds(self::RANGES[$v['range']]));
        }
        if (isset($v['since'])) {
            $q->where('m.received_at', '>=', Carbon::parse($v['since'])->utc());
        }
        if (isset($v['until'])) {
            $q->where('m.received_at', '<', Carbon::parse($v['until'])->utc());
        }

        if (isset($v['after_id'])) {
            // Live updates: what's arrived since, oldest first so a burst bigger than the limit
            // is fetched in order on the next call; returned newest first like the rest.
            $rows = $q->where('m.id', '>', (int) $v['after_id'])->orderBy('m.id')->limit($limit)->get()->reverse()->values();
        } else {
            if (isset($v['before_id'])) {
                $q->where('m.id', '<', (int) $v['before_id']);
            }
            $rows = $q->orderByDesc('m.id')->limit($limit)->get();
        }

        return response()->json([
            'data' => $rows->map(fn (object $r): array => self::row($r))->all(),
            // Full page => there may be more ("Load older").
            'has_more' => $rows->count() === $limit,
        ]);
    }

    /**
     * Try a syslog alert rule (FR-42) on the most recent stored messages, for the policy form's
     * Test pattern: how many of them it matches and the newest few. Runs the same matcher as the
     * receiver, under the same backtrack limit.
     */
    public function testRule(TestSyslogRuleRequest $request): JsonResponse
    {
        $rule = SyslogRule::fromParams(0, $request->validated());
        abort_if($rule === null, 422, 'That pattern is not usable.');

        $rows = DB::table('syslog_messages as m')
            ->leftJoin('devices as d', 'd.id', '=', 'm.device_id')
            ->select(['m.id', 'm.received_at', 'm.source_ip', 'm.device_id', 'd.name as device_name',
                'm.facility', 'm.severity', 'm.hostname', 'm.program', 'm.message'])
            ->orderByDesc('m.id')->limit(self::TEST_SCAN)->get();

        $matcher = new SyslogRuleMatcher;
        $matcher->setRules([$rule]);
        $matched = 0;
        $examples = [];
        foreach ($rows as $r) {
            $hit = $matcher->match([[
                'received_at' => Carbon::parse($r->received_at, 'UTC'),
                'source_ip' => $r->source_ip,
                'device_id' => $r->device_id !== null ? (int) $r->device_id : null,
                'severity' => (int) $r->severity,
                'program' => $r->program,
                'message' => $r->message,
            ]]);
            if ($hit !== []) {
                $matched++;
                if (count($examples) < 5) {
                    $examples[] = self::row($r);
                }
            }
        }

        return response()->json(['data' => ['scanned' => $rows->count(), 'matched' => $matched, 'examples' => $examples]]);
    }

    /** @return array<string, mixed> one message as the API returns it */
    private static function row(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'received_at' => Carbon::parse($r->received_at, 'UTC')->toIso8601ZuluString('millisecond'),
            'source_ip' => $r->source_ip,
            'device_id' => $r->device_id !== null ? (int) $r->device_id : null,
            'device_name' => $r->device_name,
            'facility' => (int) $r->facility,
            'severity' => (int) $r->severity,
            'hostname' => $r->hostname,
            'program' => $r->program,
            'message' => $r->message,
        ];
    }

    /** Everyone who has sent us syslog, most recent first, with the device it's matched to. */
    public function sources(): JsonResponse
    {
        $resolver = new SourceResolver;
        $resolver->refresh();
        $sources = SyslogSource::query()->orderByDesc('last_seen_at')->limit(2000)->get();
        $ids = $sources->map(fn (SyslogSource $s): ?int => $resolver->resolve($s->source_ip))->filter()->unique()->values();
        $names = Device::withoutGlobalScopes()->whereIn('id', $ids)->pluck('name', 'id');

        return response()->json([
            'data' => $sources->map(function (SyslogSource $s) use ($resolver, $names): array {
                $deviceId = $resolver->resolve($s->source_ip);

                return [
                    'id' => $s->id,
                    'source_ip' => $s->source_ip,
                    'last_hostname' => $s->last_hostname,
                    'message_count' => $s->message_count,
                    'first_seen_at' => $s->first_seen_at?->toIso8601String(),
                    'last_seen_at' => $s->last_seen_at?->toIso8601String(),
                    'assigned_device_id' => $s->device_id,
                    'device_id' => $deviceId,
                    'device_name' => $deviceId !== null ? $names[$deviceId] ?? null : null,
                    'matched_by' => $resolver->matchedBy($s->source_ip),
                ];
            })->all(),
        ]);
    }

    /**
     * Assign a sender to a device (or clear it with null). Messages already stored from that IP
     * are moved to the device it now resolves to, so the device's tab shows its history too.
     */
    public function updateSource(Request $request, SyslogSource $source): JsonResponse
    {
        $v = $request->validate([
            'device_id' => ['present', 'nullable', 'integer', Rule::exists('devices', 'id')],
        ]);

        $source->update(['device_id' => $v['device_id']]);
        SourceResolver::bumpVersion();

        $resolver = new SourceResolver;
        $resolver->refresh();
        $deviceId = $resolver->resolve($source->source_ip);
        $moved = DB::table('syslog_messages')
            ->where('source_ip', $source->source_ip)
            ->whereRaw('device_id IS DISTINCT FROM ?', [$deviceId])
            ->update(['device_id' => $deviceId]);

        return response()->json([
            'id' => $source->id,
            'assigned_device_id' => $source->device_id,
            'device_id' => $deviceId,
            'matched_by' => $resolver->matchedBy($source->source_ip),
            'messages_moved' => $moved,
        ]);
    }

    /** The receiver's health (from its heartbeat) and listen settings, for the Setup panel. */
    public function status(): JsonResponse
    {
        /** @var array<string, mixed>|null $hb */
        $hb = Cache::get(SyslogReceiver::STATUS_KEY);
        $fresh = is_array($hb) && isset($hb['updated_at'])
            && Carbon::parse((string) $hb['updated_at'])->greaterThan(now()->subSeconds(30));

        return response()->json([
            'running' => $fresh,
            'last_heartbeat_at' => $hb['updated_at'] ?? null,
            'port' => (int) ($hb['port'] ?? config('mymate.syslog.port', 5514)),
            'tcp' => (bool) ($hb['tcp'] ?? config('mymate.syslog.tcp', true)),
            'store_unmatched' => (bool) config('mymate.syslog.store_unmatched', true),
            'max_rate' => (int) config('mymate.syslog.max_rate', 2000),
            'retention_days' => max(1, app(Settings::class)->getInt('syslog.retention_days', 30)),
            'last_minute' => $fresh ? (int) ($hb['last_minute'] ?? 0) : 0,
            'received' => (int) ($hb['received'] ?? 0),
            'dropped' => (int) ($hb['dropped'] ?? 0),
            'last_message_at' => $hb['last_message_at'] ?? null,
            'sources' => SyslogSource::count(),
            'unmatched_sources' => $this->unmatchedSourceCount(),
        ]);
    }

    /** Automatic setup settings (FR-43): the address devices send to, its port, setup on add. */
    public function settings(SyslogSettings $settings): JsonResponse
    {
        return response()->json($settings->get());
    }

    public function updateSettings(Request $request, SyslogSettings $settings): JsonResponse
    {
        $v = $request->validate([
            // RouterOS's remote= takes an address, not a name.
            'advertise_address' => ['present', 'nullable', 'ip'],
            'advertise_port' => ['required', 'integer', 'between:1,65535'],
            'auto_setup' => ['required', 'boolean'],
        ]);
        $values = [
            'advertise_address' => $v['advertise_address'] !== null ? SourceResolver::normalise($v['advertise_address']) : null,
            'advertise_port' => (int) $v['advertise_port'],
            'auto_setup' => (bool) $v['auto_setup'],
        ];
        $settings->save($values);

        return response()->json($values);
    }

    /**
     * Set up (or remove) syslog on MikroTik devices over the RouterOS API (FR-43). Queues a job
     * per eligible device and answers which were queued and why the rest weren't.
     */
    public function setup(Request $request, QueueSyslogSetup $queue): JsonResponse
    {
        $v = $request->validate([
            'device_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'device_ids.*' => ['integer', 'distinct'],
            'action' => ['required', Rule::in(['enable', 'disable'])],
        ]);
        $devices = Device::query()->whereIn('id', $v['device_ids'])->with(['credential', 'routerosCredential'])->get();

        return response()->json($queue($devices, $v['action'] === 'enable'), 202);
    }

    private function unmatchedSourceCount(): int
    {
        $resolver = new SourceResolver;
        $resolver->refresh();

        return SyslogSource::query()->pluck('source_ip')
            ->filter(fn (string $ip): bool => $resolver->resolve($ip) === null)
            ->count();
    }

    private static function escapeLike(string $s): string
    {
        return addcslashes($s, '\\%_');
    }
}

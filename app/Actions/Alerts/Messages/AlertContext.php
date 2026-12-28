<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\Link;
use App\Support\AlertMessageSettings;
use App\Support\Upstreams;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The variables a message template can use for one alert, as plain arrays (no models, so a
 * template can only read what is put here). Built for any transport: the email formats now,
 * chat transports later. The variable list in the template editor describes these keys.
 *
 * Times are Carbon values (mutable: Liquid's `date` filter only takes a DateTime) in the message time zone, so Liquid's `date` filter formats
 * them there. Values are raw; {@see MarkdownSafe} escapes them for the Markdown body.
 */
class AlertContext
{
    /** The most dependents listed; the counts still cover them all. */
    public const DEPENDENTS_LIMIT = 100;

    public function __construct(private AlertMessageSettings $settings) {}

    /** @return array<string, mixed> */
    public function forEvent(AlertPolicy $policy, AlertEvent $event, bool $recovery, ?RecoveryProgress $progress = null): array
    {
        $tz = $this->settings->timezone();
        $condition = $policy->condition instanceof AlertCondition ? $policy->condition : AlertCondition::tryFrom((string) $policy->condition);
        $device = $this->deviceFor($event->dedupe_key);

        $started = $event->breach_started_at ?? $event->fired_at ?? now();
        $ended = $recovery ? ($event->recovery_started_at ?? $event->resolved_at ?? now()) : now();
        $minutes = max(0, (int) $started->diffInMinutes($ended));

        $context = $this->base($tz) + [
            'alert' => [
                'id' => $event->id,
                'kind' => $condition?->value,
                'kind_label' => $condition?->label(),
                'label' => match (true) {
                    $recovery => $progress?->label() ?? 'RESOLVED',
                    $event->still_down => 'STILL DOWN',
                    default => self::label($condition),
                },
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
                'update' => $recovery && $progress?->isUpdate() === true,
                'follow_up' => $recovery && $progress?->followUp === true,
                'message' => (string) $event->message,
                'subject' => $device !== null ? self::nameAndIp($device->name, $device->mgmt_ip) : (string) $event->message,
                'started_at' => $this->time($started, $tz),
                'fired_at' => $this->time($event->fired_at, $tz),
                'resolved_at' => $recovery ? $this->time($ended, $tz) : null,
                'duration_minutes' => $minutes,
                'duration' => $minutes > 0 ? self::duration($minutes) : null,
                'sustained_minutes' => $event->breach_started_at !== null ? (int) $event->breach_started_at->diffInMinutes($event->fired_at ?? now()) : 0,
                'url' => $this->url('/alerts'),
            ],
            'policy' => ['id' => $policy->id, 'name' => (string) $policy->name, 'threshold' => $policy->params['threshold'] ?? null],
        ];

        $context['device'] = $device !== null ? $this->device($device, $tz) : null;
        $context['interface'] = $device !== null ? $this->interface($device, $event->dedupe_key) : null;

        $context['link'] = $this->link($event->dedupe_key);

        $suppressing = $condition === AlertCondition::DeviceDown && (bool) ($policy->params['suppress_dependent'] ?? true);

        if ($suppressing && $device !== null && ($progress !== null || $event->dependents !== null)) {
            return $context + $this->counted($progress, $event->dependents ?? []);
        }

        return $context + $this->dependents($suppressing ? $device : null, (bool) ($policy->params['use_links'] ?? false));
    }

    /**
     * Made-up data in the same shape, for the editor's preview and a transport's test message
     * when no real device is picked. With a device, its real details are used around a made-up
     * outage that started 14 minutes ago.
     *
     * @return array<string, mixed>
     */
    public function sample(?AlertCondition $condition, bool $recovery, ?Device $device = null): array
    {
        $tz = $this->settings->timezone();
        $condition ??= AlertCondition::DeviceDown;
        $now = Carbon::now($tz);
        $started = $now->copy()->subMinutes($recovery ? 26 : 14);
        $minutes = $recovery ? 12 : 14;

        $devices = $device !== null
            ? $this->device($device, $tz)
            : [
                'id' => 0, 'name' => 'core-sw-01', 'ip' => '10.20.0.2', 'type' => 'switch', 'vendor' => 'MikroTik', 'model' => 'CRS326',
                'site' => 'North Yard', 'status' => $recovery ? 'up' : 'down', 'last_rtt_ms' => 3.2, 'last_ping_at' => $started->copy()->subMinute(),
                'parent' => ['name' => 'gw-01', 'ip' => '10.20.0.1', 'status' => 'up'], 'agent' => 'agent-north',
                'url' => $this->url('/devices/0'), 'events_url' => $this->url('/devices/0?tab=events'),
                'maps' => [['name' => 'North Yard', 'url' => $this->url('/maps/1-north-yard')]],
            ];
        $deps = [];
        foreach (range(1, 6) as $i) {
            $deps[] = ['name' => "ap-0{$i}", 'ip' => "10.20.0.2{$i}", 'down' => $recovery ? $i === 6 : true, 'separate' => false];
        }
        $name = $devices['name'];

        return $this->base($tz) + [
            'alert' => [
                'id' => 0,
                'kind' => $condition->value,
                'kind_label' => $condition->label(),
                'label' => $recovery ? 'RESOLVED' : self::label($condition),
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
                'update' => false,
                'follow_up' => false,
                'message' => $condition === AlertCondition::DeviceDown ? "{$name} (".($devices['ip'] ?? '').') is down.' : "{$name}: ".$condition->label(),
                'subject' => self::nameAndIp($name, $devices['ip'] ?? null),
                'started_at' => $started,
                'fired_at' => $started->copy()->addMinutes(3),
                'resolved_at' => $recovery ? $started->copy()->addMinutes($minutes) : null,
                'duration_minutes' => $minutes,
                'duration' => self::duration($minutes),
                'sustained_minutes' => 3,
                'url' => $this->url('/alerts'),
            ],
            'policy' => ['id' => 0, 'name' => 'Device down', 'threshold' => $condition === AlertCondition::HighUtil ? 90 : null],
            'link' => null,
            'device' => $devices,
            'interface' => in_array($condition, [AlertCondition::InterfaceDown, AlertCondition::OpticalPower, AlertCondition::LowThroughput], true) ? ['id' => 0, 'name' => 'ether2'] : null,
            'dependents' => $condition === AlertCondition::DeviceDown ? $deps : [],
            'dependents_count' => $condition === AlertCondition::DeviceDown ? count($deps) : 0,
            'dependents_down' => $condition === AlertCondition::DeviceDown ? count(array_filter($deps, fn ($d) => $d['down'])) : 0,
            'dependents_up' => $condition === AlertCondition::DeviceDown ? count(array_filter($deps, fn ($d) => ! $d['down'])) : 0,
            'suppressing' => $condition === AlertCondition::DeviceDown,
        ];
    }

    /** "12 min", "2 h 5 min", "3 d 4 h". */
    public static function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return "{$minutes} min";
        }
        if ($minutes < 1440) {
            $m = $minutes % 60;

            return intdiv($minutes, 60).' h'.($m > 0 ? " {$m} min" : '');
        }
        $h = intdiv($minutes % 1440, 60);

        return intdiv($minutes, 1440).' d'.($h > 0 ? " {$h} h" : '');
    }

    /** The short word a subject starts with: DOWN for a device, else a few words for the condition. */
    public static function label(?AlertCondition $condition): string
    {
        return match ($condition) {
            AlertCondition::DeviceDown => 'DOWN',
            AlertCondition::HighUtil => 'HIGH UTILISATION',
            AlertCondition::LowThroughput => 'LOW THROUGHPUT',
            AlertCondition::InterfaceDown => 'INTERFACE DOWN',
            AlertCondition::UpgradeFailed => 'UPGRADE FAILED',
            AlertCondition::NewDiscovery => 'NEW DEVICE',
            AlertCondition::BackupFailed => 'BACKUP FAILED',
            AlertCondition::HighMetric => 'HIGH METRIC',
            AlertCondition::ProbeDown => 'PROBE DOWN',
            AlertCondition::ProbeSlow => 'PROBE SLOW',
            AlertCondition::AgentDown => 'AGENT DOWN',
            AlertCondition::OpticalPower => 'OPTICAL POWER',
            AlertCondition::PollFailed => 'POLLING FAILED',
            AlertCondition::SyslogMatch => 'SYSLOG',
            null => 'ALERT',
        };
    }

    /** @return array<string, mixed> */
    private function base(string $tz): array
    {
        return [
            'app' => ['name' => 'My Mate', 'url' => $this->url('')],
            'links' => ['alerts' => $this->url('/alerts')],
            'timezone' => $tz,
        ];
    }

    /** The device an alert is about, read off its dedupe key (`device:12`, `device:12:iface:40`, ...). */
    private function deviceFor(string $dedupeKey): ?Device
    {
        if (! preg_match('/^device:(\d+)/', $dedupeKey, $m)) {
            return null;
        }

        return Device::with(['site', 'parent', 'agent'])->find((int) $m[1]);
    }

    /** @return array<string, mixed> */
    private function device(Device $device, string $tz): array
    {
        $device->loadMissing(['site', 'parent', 'agent']);
        $maps = DB::table('device_map_positions')
            ->join('maps', 'maps.id', '=', 'device_map_positions.map_id')
            ->where('device_map_positions.device_id', $device->id)
            ->orderBy('maps.name')
            ->get(['maps.id', 'maps.name']);

        return [
            'id' => $device->id,
            'name' => (string) $device->name,
            'ip' => $device->mgmt_ip,
            'type' => $device->device_type?->value,
            'vendor' => $device->vendor,
            'model' => $device->model,
            'site' => $device->site?->name,
            'status' => $device->status instanceof \BackedEnum ? $device->status->value : $device->status,
            'last_rtt_ms' => $device->rtt_ms !== null ? round((float) $device->rtt_ms, 1) : null,
            'last_ping_at' => $this->time($device->ping_at, $tz),
            'parent' => $device->parent !== null ? [
                'name' => (string) $device->parent->name,
                'ip' => $device->parent->mgmt_ip,
                'status' => $device->parent->status instanceof \BackedEnum ? $device->parent->status->value : $device->parent->status,
            ] : null,
            'agent' => $device->agent?->name,
            'url' => $this->url("/devices/{$device->id}"),
            'events_url' => $this->url("/devices/{$device->id}?tab=events"),
            'maps' => $maps->map(fn ($m) => ['name' => (string) $m->name, 'url' => $this->url(self::mapPath((int) $m->id, (string) $m->name))])->all(),
        ];
    }

    /** @return array{id:int, name:string}|null */
    private function interface(Device $device, string $dedupeKey): ?array
    {
        if (! preg_match('/:iface:(\d+)/', $dedupeKey, $i)) {
            return null;
        }
        $name = $device->interfaces()->whereKey((int) $i[1])->value('name');

        return $name !== null ? ['id' => (int) $i[1], 'name' => (string) $name] : null;
    }

    /** The link an alert is about (`link:7`), named by its two ends. @return array{id:int, name:string}|null */
    private function link(string $dedupeKey): ?array
    {
        $link = preg_match('/^link:(\d+)/', $dedupeKey, $m) ? Link::with(['aDevice', 'bDevice'])->find((int) $m[1]) : null;

        return $link === null ? null : ['id' => $link->id, 'name' => $link->aDevice?->name.' to '.$link->bDevice?->name];
    }

    /**
     * The devices an alert counts, as decided when it was sent: the policy's own only, and for a
     * recovery the ones still down as of the message before.
     *
     * @param  list<int>  $ids  what its DOWN counted, when there's no $progress
     * @return array<string, mixed>
     */
    private function counted(?RecoveryProgress $progress, array $ids): array
    {
        $rows = Device::whereIntegerInRaw('id', $progress->counted ?? $ids)->orderBy('name')->get(['id', 'name', 'mgmt_ip', 'status']);
        $list = $rows->map(fn (Device $d) => [
            'name' => (string) $d->name, 'ip' => $d->mgmt_ip,
            'down' => $progress === null ? self::isDown($d) : ! in_array($d->id, $progress->back, true),
            'separate' => $progress !== null && in_array($d->id, $progress->separate, true),
        ]);
        $down = $list->where('down', true)->count();

        return [
            'dependents' => $list->take(self::DEPENDENTS_LIMIT)->values()->all(),
            'dependents_count' => $list->count(),
            'dependents_down' => $down,
            'dependents_up' => $list->count() - $down,
            'suppressing' => true,
        ];
    }

    /**
     * For an alert from before the list was kept with it, or one that was never sent.
     *
     * The devices a device-down policy holds back while this one is down: those behind it on the
     * parent chain, and with the policy's use_links also those cut off through map links (see
     * {@see Upstreams}, which the alert evaluator uses for the same decision).
     *
     * @return array<string, mixed>
     */
    private function dependents(?Device $device, bool $useLinks = false): array
    {
        $empty = ['dependents' => [], 'dependents_count' => 0, 'dependents_down' => 0, 'dependents_up' => 0, 'suppressing' => false];
        if ($device === null) {
            return $empty;
        }
        $ids = $useLinks
            ? Upstreams::build()->heldBackBy($device->id, self::downIds())
            : $this->descendants($device->id);
        if ($ids === []) {
            return ['suppressing' => true] + $empty;
        }
        // A paused device never alerts, so there's nothing of it to hold back: only live ones count.
        $rows = Device::whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'mgmt_ip', 'status', 'monitored'])
            ->filter(fn (Device $d) => Device::countsAsLive($d->monitored))->values();
        $down = $rows->filter(fn (Device $d) => self::isDown($d))->count();

        return [
            'dependents' => $rows->take(self::DEPENDENTS_LIMIT)->map(fn (Device $d) => [
                'name' => (string) $d->name, 'ip' => $d->mgmt_ip, 'down' => self::isDown($d), 'separate' => false,
            ])->values()->all(),
            'dependents_count' => $rows->count(),
            'dependents_down' => $down,
            'dependents_up' => $rows->count() - $down,
            'suppressing' => true,
        ];
    }

    /**
     * What's down now, as keys. Not the paused ones: their status is only the last thing they read
     * before they were paused, so they don't cut anything off.
     *
     * @return array<int, mixed>
     */
    private static function downIds(): array
    {
        return Device::where('status', DeviceStatus::Down)->get(['id', 'monitored'])
            ->filter(fn (Device $d) => Device::countsAsLive($d->monitored))->pluck('id')->flip()->all();
    }

    /** Every device below this one on the parent chain, cycle-guarded. @return list<int> */
    private function descendants(int $id): array
    {
        $children = [];
        foreach (Device::whereNotNull('parent_device_id')->toBase()->get(['id', 'parent_device_id']) as $d) {
            $children[$d->parent_device_id][] = (int) $d->id;
        }
        $seen = [$id => true];
        $queue = $children[$id] ?? [];
        $ids = [];
        for ($i = 0; $i < count($queue); $i++) {
            if (isset($seen[$queue[$i]])) {
                continue; // a parent cycle
            }
            $seen[$queue[$i]] = true;
            $ids[] = $queue[$i];
            array_push($queue, ...($children[$queue[$i]] ?? []));
        }

        return $ids;
    }

    private static function isDown(Device $d): bool
    {
        $status = $d->status instanceof \BackedEnum ? $d->status->value : $d->status;

        return $status === 'down';
    }

    private function time(?CarbonInterface $at, string $tz): ?Carbon
    {
        return $at !== null ? Carbon::instance($at)->copy()->setTimezone($tz) : null;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    private static function nameAndIp(string $name, ?string $ip): string
    {
        return $ip !== null && $ip !== '' ? "{$name} ({$ip})" : $name;
    }

    /** The map page path, as the app builds it (resources/js/lib/shellStore.ts mapPath). */
    public static function mapPath(int $id, string $name): string
    {
        $slug = strtolower((string) preg_replace('/\p{Mn}/u', '', (string) \Normalizer::normalize($name, \Normalizer::FORM_KD)));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        $slug = rtrim(substr($slug, 0, 60), '-');

        return $slug !== '' ? "/maps/{$id}-{$slug}" : "/maps/{$id}";
    }
}

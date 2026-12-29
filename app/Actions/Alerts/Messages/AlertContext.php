<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\AlertCondition;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\Link;
use App\Support\AlertMessageSettings;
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
    public function forEvent(AlertPolicy $policy, AlertEvent $event, bool $recovery): array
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
                'label' => $recovery ? 'RESOLVED' : self::label($condition),
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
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

        $context['trunk'] = $condition === AlertCondition::TrunkPorts && preg_match('/:iface:(\d+):trunk/', $event->dedupe_key, $m) === 1
            ? TrunkContext::for((int) $m[1], $event->evidence['level'] ?? null) : null;
        if ($context['trunk'] !== null) {
            $context['trunk']['far_seen_at'] = $this->time($context['trunk']['far_seen_at'], $tz);
            $context['alert']['subject'] = TrunkContext::subject($context['trunk']);
            $context['alert']['label'] = $recovery ? 'RESOLVED' : TrunkContext::label($context['trunk']);
        }

        $context['units'] = $condition === AlertCondition::DeviceUnits && $device !== null ? UnitContext::for($device, $event->evidence ?? []) : null;
        if ($context['units'] !== null) {
            $context['units']['failover_at'] = $this->time($context['units']['failover_at'], $tz);
            $context['alert']['subject'] = UnitContext::subject($context['units'], $context['device'], $recovery);
            $context['alert']['label'] = $recovery ? 'RESOLVED' : UnitContext::label($context['units']);
        }

        $suppressing = $condition === AlertCondition::DeviceDown && (bool) ($policy->params['suppress_dependent'] ?? true);

        return $context + $this->dependents($suppressing ? $device : null);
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
            $deps[] = ['name' => "ap-0{$i}", 'ip' => "10.20.0.2{$i}", 'down' => $recovery ? $i === 6 : true];
        }
        $name = $devices['name'];
        $trunk = $condition === AlertCondition::TrunkPorts ? TrunkContext::sample($devices, $recovery) : null;
        $units = $condition === AlertCondition::DeviceUnits ? UnitContext::sample($recovery, $started->copy()) : null;

        return $this->base($tz) + [
            'alert' => [
                'id' => 0,
                'kind' => $condition->value,
                'kind_label' => $condition->label(),
                'label' => $recovery ? 'RESOLVED' : ($units !== null ? UnitContext::label($units) : self::label($condition)),
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
                'message' => $units !== null ? "{$units['headline']} on {$name}." : ($condition === AlertCondition::DeviceDown ? "{$name} (".($devices['ip'] ?? '').') is down.' : "{$name}: ".$condition->label()),
                'subject' => $units !== null ? UnitContext::subject($units, $devices, $recovery) : ($trunk !== null ? TrunkContext::subject($trunk) : self::nameAndIp($name, $devices['ip'] ?? null)),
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
            'trunk' => $trunk,
            'units' => $units,
            'device' => $devices,
            'interface' => in_array($condition, [AlertCondition::InterfaceDown, AlertCondition::OpticalPower, AlertCondition::LowThroughput], true) ? ['id' => 0, 'name' => 'ether2'] : ($trunk !== null ? ['id' => 0, 'name' => $trunk['name']] : null),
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
            AlertCondition::TrunkPorts => 'TRUNK LOST A PORT',
            AlertCondition::DeviceUnits => 'UNIT PROBLEM',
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
            AlertCondition::ConnectionHealth => 'CONNECTION HEALTH',
            AlertCondition::SiteHealth => 'SITE HEALTH',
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
            'maps' => self::maps([$device->id])[$device->id] ?? [],
        ];
    }

    /**
     * The maps each device is on, by name.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{name: string, url: string}>> by device id
     */
    public static function maps(array $deviceIds): array
    {
        return DB::table('device_map_positions')
            ->join('maps', 'maps.id', '=', 'device_map_positions.map_id')
            ->whereIntegerInRaw('device_map_positions.device_id', $deviceIds)
            ->orderBy('maps.name')
            ->get(['device_map_positions.device_id', 'maps.id', 'maps.name'])
            ->groupBy('device_id')
            ->map(fn ($maps) => $maps->map(fn ($m) => [
                'name' => (string) $m->name,
                'url' => rtrim((string) config('app.url'), '/').self::mapPath((int) $m->id, (string) $m->name),
            ])->values()->all())->all();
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
     * The devices behind this one on the parent chain (children, their children, ...), which a
     * device-down policy suppresses while it's down.
     *
     * @return array<string, mixed>
     */
    private function dependents(?Device $device): array
    {
        $empty = ['dependents' => [], 'dependents_count' => 0, 'dependents_down' => 0, 'dependents_up' => 0, 'suppressing' => false];
        if ($device === null) {
            return $empty;
        }
        $children = [];
        foreach (Device::whereNotNull('parent_device_id')->get(['id', 'parent_device_id']) as $d) {
            $children[$d->parent_device_id][] = $d->id;
        }
        $seen = [$device->id => true];
        $queue = $children[$device->id] ?? [];
        $ids = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue; // a parent cycle
            }
            $seen[$id] = true;
            $ids[] = $id;
            array_push($queue, ...($children[$id] ?? []));
        }
        if ($ids === []) {
            return ['suppressing' => true] + $empty;
        }
        // A paused device never alerts, so there's nothing of it to hold back: only live ones count.
        $rows = Device::whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'mgmt_ip', 'status', 'monitored'])
            ->filter(fn (Device $d) => Device::countsAsLive($d->monitored))->values();
        $down = $rows->filter(fn (Device $d) => self::isDown($d))->count();

        return [
            'dependents' => $rows->take(self::DEPENDENTS_LIMIT)->map(fn (Device $d) => [
                'name' => (string) $d->name, 'ip' => $d->mgmt_ip, 'down' => self::isDown($d),
            ])->values()->all(),
            'dependents_count' => $rows->count(),
            'dependents_down' => $down,
            'dependents_up' => $rows->count() - $down,
            'suppressing' => true,
        ];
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

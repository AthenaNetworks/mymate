<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\AlertCondition;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\Link;
use App\Models\Probe;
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
                ...self::words($condition, $recovery),
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
                'message' => (string) $event->message,
                'subject' => '', // below, once the port is known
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

        $context['alert']['subject'] = $device !== null
            ? trim(self::nameAndIp($device->name, $device->mgmt_ip).' '.$this->part($event, $context['interface']['name'] ?? null, $recovery))
            : self::withoutDevice((string) $event->message, $recovery);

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
                'site' => 'North Yard', ...$this->siteLinks(0), 'status' => $recovery ? 'up' : 'down', 'last_rtt_ms' => 3.2, 'last_ping_at' => $started->copy()->subMinute(),
                'parent' => ['name' => 'gw-01', 'ip' => '10.20.0.1', 'status' => 'up', 'url' => $this->url('/devices/0')], 'agent' => 'agent-north',
                'url' => $this->url('/devices/0'), 'events_url' => $this->url('/devices/0?tab=events'),
                'maps' => [self::mapLinks(1, 'North Yard')],
            ];
        $deps = [];
        foreach (range(1, 6) as $i) {
            $deps[] = ['name' => "ap-0{$i}", 'ip' => "10.20.0.2{$i}", 'down' => $recovery ? $i === 6 : true];
        }
        $name = $devices['name'];

        return $this->base($tz) + [
            'alert' => [
                'id' => 0,
                'kind' => $condition->value,
                'kind_label' => $condition->label(),
                ...self::words($condition, $recovery),
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
                'message' => $condition === AlertCondition::DeviceDown ? "{$name} (".($devices['ip'] ?? '').') is down.' : "{$name}: ".$condition->label(),
                'subject' => trim(self::nameAndIp($name, $devices['ip'] ?? null).' '.self::samplePart($condition, $recovery)),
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

    /**
     * How a message names its state and its kind. The emoji and `state` say whether it's new or over;
     * the labels only say what it's about.
     *
     * @return array{emoji: string, state: string, label: string, label_short: string}
     */
    private static function words(?AlertCondition $condition, bool $recovery): array
    {
        return [
            'emoji' => $recovery ? '✅' : '⚠️',
            'state' => $recovery ? 'RESOLVED' : 'ALERT',
            'label' => self::label($condition, $recovery),
            'label_short' => self::shortLabel($condition, $recovery),
        ];
    }

    /**
     * What an alert is about, in a few words for a subject. Once it's over the words no longer say
     * something is wrong: "✅ [DOWN]" would read as an outage.
     */
    public static function label(?AlertCondition $condition, bool $recovery = false): string
    {
        return match ($condition) {
            AlertCondition::DeviceDown => $recovery ? 'UP' : 'DOWN',
            AlertCondition::HighUtil => $recovery ? 'UTILISATION' : 'HIGH UTILISATION',
            AlertCondition::LowThroughput => $recovery ? 'THROUGHPUT' : 'LOW THROUGHPUT',
            AlertCondition::InterfaceDown => $recovery ? 'INTERFACE UP' : 'INTERFACE DOWN',
            AlertCondition::UpgradeFailed => $recovery ? 'UPGRADE' : 'UPGRADE FAILED',
            AlertCondition::NewDiscovery => 'NEW DEVICE',
            AlertCondition::BackupFailed => $recovery ? 'BACKUP' : 'BACKUP FAILED',
            AlertCondition::HighMetric => $recovery ? 'METRIC' : 'HIGH METRIC',
            AlertCondition::ProbeDown => $recovery ? 'PROBE UP' : 'PROBE DOWN',
            AlertCondition::ProbeSlow => $recovery ? 'PROBE SPEED' : 'PROBE SLOW',
            AlertCondition::AgentDown => $recovery ? 'AGENT UP' : 'AGENT DOWN',
            AlertCondition::OpticalPower => 'OPTICAL POWER',
            AlertCondition::PollFailed => $recovery ? 'POLLING' : 'POLLING FAILED',
            AlertCondition::SyslogMatch => 'SYSLOG',
            null => 'ALERT',
        };
    }

    /** The same in one short word, for a text message or a phone's list of emails. */
    public static function shortLabel(?AlertCondition $condition, bool $recovery = false): string
    {
        return match ($condition) {
            AlertCondition::DeviceDown => $recovery ? 'UP' : 'DOWN',
            AlertCondition::HighUtil => 'UTIL',
            AlertCondition::LowThroughput => 'TPUT',
            AlertCondition::InterfaceDown => 'PORT',
            AlertCondition::UpgradeFailed => 'UPGR',
            AlertCondition::NewDiscovery => 'NEW',
            AlertCondition::BackupFailed => 'BKUP',
            AlertCondition::HighMetric => 'METRIC',
            AlertCondition::ProbeDown, AlertCondition::ProbeSlow => 'PROBE',
            AlertCondition::AgentDown => 'AGENT',
            AlertCondition::OpticalPower => 'SFP',
            AlertCondition::PollFailed => 'POLL',
            AlertCondition::SyslogMatch => 'LOG',
            null => 'ALERT',
        };
    }

    /** Which part of the device an alert is about: "ether2", "sfp1 Rx", a probe's name, "CPU 95%". Empty for the device itself. */
    private function part(AlertEvent $event, ?string $interface, bool $recovery): string
    {
        if ($interface !== null) {
            return $interface.(preg_match('/:optical:(rx|tx)$/', $event->dedupe_key, $m) === 1 ? ' '.ucfirst($m[1]) : '');
        }
        if (preg_match('/:probe:(\d+)/', $event->dedupe_key, $m) === 1) {
            return (string) Probe::whereKey((int) $m[1])->value('name');
        }
        // The reading is only in the message: "High CPU 95% on core-sw-01 (10.20.0.2)." It's old news once it's over.
        if (str_contains($event->dedupe_key, ':metric:') && preg_match('/^High (.+?) (\S+) on /', (string) $event->message, $m) === 1) {
            return $recovery ? $m[1] : "{$m[1]} {$m[2]}";
        }

        return '';
    }

    private static function samplePart(AlertCondition $condition, bool $recovery): string
    {
        return match ($condition) {
            AlertCondition::InterfaceDown, AlertCondition::LowThroughput => 'ether2',
            AlertCondition::OpticalPower => 'ether2 Rx',
            AlertCondition::ProbeDown, AlertCondition::ProbeSlow => 'Web check',
            AlertCondition::HighMetric => $recovery ? 'CPU' : 'CPU 95%',
            default => '',
        };
    }

    /**
     * The subject of an alert that isn't about one device: its message, or once it's over only what it
     * was about, since "Agent north is offline" is no longer true.
     */
    private static function withoutDevice(string $message, bool $recovery): string
    {
        if (! $recovery) {
            return $message;
        }
        foreach (['/ on link (.+?)\.?$/', '/^Agent "(.+)" is offline\./', '/^New device discovered: (.+?)\.?$/', '/^Device (.+) is down\.$/'] as $about) {
            if (preg_match($about, $message, $m) === 1) {
                return $m[1];
            }
        }

        return rtrim($message, '.');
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
            ...$this->siteLinks($device->site?->id),
            'status' => $device->status instanceof \BackedEnum ? $device->status->value : $device->status,
            'last_rtt_ms' => $device->rtt_ms !== null ? round((float) $device->rtt_ms, 1) : null,
            'last_ping_at' => $this->time($device->ping_at, $tz),
            'parent' => $device->parent !== null ? [
                'name' => (string) $device->parent->name,
                'ip' => $device->parent->mgmt_ip,
                'status' => $device->parent->status instanceof \BackedEnum ? $device->parent->status->value : $device->parent->status,
                'url' => $this->url("/devices/{$device->parent->id}"),
            ] : null,
            'agent' => $device->agent?->name,
            'url' => $this->url("/devices/{$device->id}"),
            'events_url' => $this->url("/devices/{$device->id}?tab=events"),
            'maps' => $maps->map(fn ($m) => self::mapLinks((int) $m->id, (string) $m->name))->all(),
        ];
    }

    /**
     * The site's page and its devices in Smokeshow (resources/js/features/smokeshow/lib/place.ts), null without a site.
     *
     * @return array{site_url: ?string, site_smokeshow_url: ?string}
     */
    private function siteLinks(?int $id): array
    {
        return [
            'site_url' => $id !== null ? $this->url("/sites/{$id}") : null,
            'site_smokeshow_url' => $id !== null ? $this->url("/smokeshow?view=site:{$id}") : null,
        ];
    }

    /**
     * A map, its availability report and its devices in Smokeshow.
     *
     * @return array{name: string, url: string, availability_url: string, smokeshow_url: string}
     */
    private static function mapLinks(int $id, string $name): array
    {
        $app = rtrim((string) config('app.url'), '/');
        $url = $app.self::mapPath($id, $name);

        return ['name' => $name, 'url' => $url, 'availability_url' => "{$url}/availability", 'smokeshow_url' => "{$app}/smokeshow?view=map:{$id}"];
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

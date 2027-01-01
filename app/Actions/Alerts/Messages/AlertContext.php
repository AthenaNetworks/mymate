<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Models\Probe;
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
    /** The top of a recovery when the alert ended without the problem being seen to end. */
    public const CLOSED = 'This alert is closed.';

    /** The most dependents listed; the counts still cover them all. */
    public const DEPENDENTS_LIMIT = 100;

    public function __construct(private AlertMessageSettings $settings) {}

    /**
     * @param  bool  $together  the message speaks for every device of a shared STILL DOWN (a recovery says so itself, in $progress)
     * @return array<string, mixed>
     */
    public function forEvent(AlertPolicy $policy, AlertEvent $event, bool $recovery, ?RecoveryProgress $progress = null, bool $together = false): array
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
                ...self::words($condition, $recovery, $progress),
                ...($event->still_down && ! $recovery ? ['label' => 'STILL DOWN'] : []),
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
                'update' => $recovery && $progress?->isUpdate() === true,
                'follow_up' => $recovery && $progress?->followUp === true,
                'message' => (string) $event->message,
                'resolved_message' => null, // below, in a recovery
                'still_down' => $event->still_down && ! $recovery,
                'original' => $recovery ? (string) $event->message : null,
                'restarted' => null, // below, for a device that was down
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

        if ($recovery) {
            $context['alert']['resolved_message'] = $this->resolution($condition, $event, $device, $context['interface']['name'] ?? null);
        }

        $context['alert']['subject'] = $device !== null
            ? trim(self::nameAndIp($device->name, $device->mgmt_ip).' '.$this->part($event, $context['interface']['name'] ?? null, $recovery))
            : self::withoutDevice((string) $event->message, $recovery);

        $suppressing = $condition === AlertCondition::DeviceDown && (bool) ($policy->params['suppress_dependent'] ?? true);

        $context += $suppressing && $device !== null && ($progress !== null || $event->dependents !== null)
            ? $this->counted($progress, $event->dependents ?? [])
            : $this->dependents($suppressing ? $device : null, (bool) ($policy->params['use_links'] ?? false));
        $context += $this->places($context['device'] !== null ? [$context['device']] : []) + ['group' => null, 'known' => []];

        return $condition === AlertCondition::DeviceDown && $device !== null
            ? $this->outage($context, $event, $device, $recovery, $progress, $together, $tz)
            : $context;
    }

    /**
     * What only a device-down message has: what is known about the outage, and for devices that share
     * a STILL DOWN, all of them in place of the one the alert is on.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function outage(array $context, AlertEvent $event, Device $device, bool $recovery, ?RecoveryProgress $progress, bool $together, string $tz): array
    {
        $root = $event->counted_by_event_id !== null ? AlertEvent::find($event->counted_by_event_id) : null;
        $context['alert']['original'] = $recovery ? (string) ($root?->message ?? $event->message) : $root?->message;
        $update = $progress?->isUpdate() === true;

        $shared = count($event->sent_with ?? []) > 1 && ($recovery ? $progress?->shared($device->id) === true : $together);
        if (! $shared) {
            $member = [['device' => $device, 'name' => (string) $device->name, 'start' => $context['alert']['started_at'], 'end' => $context['alert']['resolved_at']]];
            $ids = $event->dependents ?? [];
            if (! $recovery) {
                $facts = [...OutageFacts::down($member, Carbon::now($tz)), ...OutageFacts::dependentsDown($context['dependents_count'], $context['dependents_down'])];
            } elseif ($progress === null && $context['alert']['resolved_message'] === self::CLOSED) {
                $facts = [OutageFacts::fact('down', 'The alert was open for '.OutageFacts::words($context['alert']['duration_minutes']).'.')]; // not because it's back
            } else {
                $facts = [...OutageFacts::back($member), ...OutageFacts::dependentsBack(count($ids), $this->stillDown($ids, $progress), $update)];
            }

            return $this->know($context, $facts);
        }

        /** @var \Illuminate\Support\Collection<int, AlertEvent> $events by device id */
        $events = $event->together()->get()->keyBy(fn (AlertEvent $e) => (int) substr($e->dedupe_key, strlen('device:')));
        $ids = $recovery ? array_values(array_intersect($event->sent_with, $progress->back)) : $event->sent_with;
        $devices = Device::with(['site', 'parent', 'agent'])->whereIntegerInRaw('id', $ids)->orderBy('name')->get()->filter(fn (Device $d) => $events->has($d->id));
        $members = $devices->map(fn (Device $d) => [
            'device' => $d, 'name' => (string) $d->name,
            'start' => $this->time($events[$d->id]->breach_started_at ?? $events[$d->id]->fired_at, $tz),
            'end' => $recovery ? $this->time($events[$d->id]->recovery_started_at ?? now(), $tz) : null,
        ])->values()->all();

        // Everything the outage took down, as its first alert counted it.
        $outage = $root->dependents ?? [];
        $outage = $outage !== [] ? $outage : ($progress->counted ?? $event->sent_with);
        $down = $this->stillDown($outage, $progress);
        $top = $root !== null ? $this->deviceFor($root->dedupe_key) : null;
        $topName = $top?->name ?? 'the device above them';
        $n = count($outage);
        $are = fn (int $n): string => $n === 1 ? 'is' : 'are';

        $context['group'] = [
            'count' => count($ids), 'total' => $n, 'down' => $down, 'up' => $n - $down, 'upstream' => $topName,
            'url' => $top !== null ? $this->url("/devices/{$top->id}") : null,
            'list' => $this->entries($outage, $progress, withParent: true),
        ];
        $behind = 'behind '.($top !== null ? self::nameAndIp($topName, $top->mgmt_ip) : $topName);
        if ($recovery) {
            $back = count($progress->back);
            $of = count($progress->counted);
            $context['alert']['subject'] = ($update ? "{$back} of {$of}" : $back).' '.($of === 1 ? 'device' : 'devices')." {$behind}";
            $context['alert']['resolved_message'] = match (true) {
                $progress->followUp => "{$back} more ".($back === 1 ? 'device' : 'devices')." behind {$topName} {$are($back)} back.",
                $update => "{$back} of the {$of} devices behind {$topName} that were still down {$are($back)} back.",
                default => "The {$back} devices behind {$topName} that were still down are back.",
            };
            $facts = [...($members !== [] ? OutageFacts::back($members, named: true) : []), ...OutageFacts::dependentsBack($n, $down, $update)];
            if ($members !== []) {
                $minutes = (int) collect($members)->min('start')->diffInMinutes(collect($members)->max('end'));
                $context['alert'] = ['duration_minutes' => $minutes, 'duration' => $minutes > 0 ? self::duration($minutes) : null,
                    'started_at' => collect($members)->min('start'), 'resolved_at' => collect($members)->max('end')] + $context['alert'];
            }
        } else {
            $returned = $root?->recovery_started_at ?? $root?->resolved_at;
            $ago = $returned !== null ? max(1, (int) $returned->diffInMinutes($event->fired_at ?? now())) : null;
            $context['alert']['subject'] = "{$down} of {$n} devices {$behind}";
            $context['alert']['message'] = "{$down} of the {$n} devices behind {$topName} {$are($down)} still down"
                .($ago !== null ? ", {$ago} ".($ago === 1 ? 'minute' : 'minutes').' after it came back.' : '.');
            $facts = OutageFacts::down($members, Carbon::now($tz));
            if ($returned !== null) {
                $facts[] = OutageFacts::fact('upstream', "{$topName} has been back up since ".OutageFacts::clock($this->time($returned, $tz), Carbon::now($tz)).'.');
            }
            // The list of the outage has them, and the others are no longer held back.
            $context = ['dependents' => [], 'dependents_count' => 0, 'dependents_down' => 0, 'dependents_up' => 0] + $context;
        }

        return $this->know($this->places($devices->map(fn (Device $d) => $this->device($d, $tz))->values()->all()) + $context, $facts);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $facts
     * @return array<string, mixed>
     */
    private function know(array $context, array $facts): array
    {
        $restart = collect($facts)->firstWhere('key', 'restart');
        $context['known'] = $facts;
        $context['alert']['restarted'] = $restart === null ? null : str_contains((string) $restart['strong'], 'restarted at');

        return $context;
    }

    /** How many of these are down, as of the message: a queued one is written later. @param list<int> $ids */
    private function stillDown(array $ids, ?RecoveryProgress $progress): int
    {
        $decided = $progress->counted ?? [];

        return count(array_intersect($ids, array_diff($decided, $progress->back ?? [])))
            + Device::whereIntegerInRaw('id', array_diff($ids, $decided))->where('status', DeviceStatus::Down)->get(['id', 'monitored'])
                ->filter(fn (Device $d) => Device::countsAsLive($d->monitored))->count();
    }

    /**
     * The devices a message is about with their links, and the maps and sites they're on, each once.
     *
     * @param  list<array<string, mixed>>  $devices  as {@see device()} writes them
     * @return array<string, mixed>
     */
    private function places(array $devices): array
    {
        $parents = array_column($devices, 'parent');
        $sites = array_filter($devices, fn (array $d) => ($d['site'] ?? null) !== null);

        return [
            'devices' => $devices,
            'parent' => $parents !== [] && count(array_unique(array_map(fn (?array $p) => $p['url'] ?? null, $parents))) === 1 ? $parents[0] : null,
            'maps' => collect($devices)->pluck('maps')->flatten(1)->unique('url')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'sites' => collect($sites)->unique('site_url')->map(fn (array $d) => [
                'name' => $d['site'], 'url' => $d['site_url'], 'availability_url' => $d['site_availability_url'],
                'outages_url' => $d['site_outages_url'], 'smokeshow_url' => $d['site_smokeshow_url'], 'topology_url' => $d['site_topology_url'],
            ])->values()->all(),
        ];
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
                'url' => $this->url('/devices/0'), ...$this->deviceLinks(0),
                'maps' => [self::mapLinks(1, 'North Yard')],
            ];
        $deps = [];
        foreach (range(1, 6) as $i) {
            $deps[] = ['name' => "ap-0{$i}", 'ip' => "10.20.0.2{$i}", 'down' => $recovery ? $i === 6 : true, 'separate' => false, 'uptime' => $recovery && $i < 6 ? ($i === 5 ? 'SNMP off' : '3 min') : null, 'parent' => null];
        }
        $name = $devices['name'];
        $down = $condition === AlertCondition::DeviceDown;
        $known = match (true) {
            ! $down => [],
            $recovery => [
                OutageFacts::fact('down', 'The device was down for 12 minutes from '.$started->format('H:i').' to '.$started->copy()->addMinutes(12)->format('H:i T').'.'),
                OutageFacts::fact('restart', 'It had been up 16 days 23 hours.', strong: 'The device restarted at '.$started->copy()->addMinutes(10)->format('H:i T').'.'),
                OutageFacts::fact('cause', 'it was silent for 10 minutes before it started up again.', cause: 'The device may have lost power:'),
                ...OutageFacts::dependentsBack(6, 1, false),
            ],
            default => [
                OutageFacts::fact('down', 'Down since '.$started->format('H:i T, j M').' (14 min).'),
                OutageFacts::fact('last_reply', 'Last reply at '.$started->copy()->subMinute()->format('H:i T').' with 3.2 ms latency.'),
                ...OutageFacts::dependentsDown(6, 6),
            ],
        };

        return $this->base($tz) + [
            'alert' => [
                'id' => 0,
                'kind' => $condition->value,
                'kind_label' => $condition->label(),
                ...self::words($condition, $recovery),
                'status' => $recovery ? 'resolved' : 'firing',
                'resolved' => $recovery,
                'update' => false,
                'follow_up' => false,
                'message' => $condition === AlertCondition::DeviceDown ? "{$name} (".($devices['ip'] ?? '').') is down.' : "{$name}: ".$condition->label(),
                'resolved_message' => $recovery ? self::resolvedLine($condition, self::nameAndIp($name, $devices['ip'] ?? null), self::samplePart($condition, true)) : null,
                'still_down' => false,
                'original' => $recovery ? "{$name} (".($devices['ip'] ?? '').') is down.' : null,
                'restarted' => $down && $recovery ? true : null,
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
            'group' => null,
            'known' => $known,
        ] + $this->places([$devices]);
    }

    /**
     * Where a chat card's one button goes: the device's page, or for several that share a message, the
     * page of the one above them, which the title names. Null for an alert that isn't about a device.
     *
     * @param  array<string, mixed>  $context
     */
    public static function overviewUrl(array $context): ?string
    {
        return $context['group']['url'] ?? $context['device']['url'] ?? null;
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
     * How a message names its state and its kind. The emoji and `state` say whether it's new, partly over or over;
     * the labels only say what it's about.
     *
     * @return array{emoji: string, state: string, label: string, label_short: string}
     */
    private static function words(?AlertCondition $condition, bool $recovery, ?RecoveryProgress $progress = null): array
    {
        return [
            'emoji' => $recovery ? ($progress?->isUpdate() ? '🔄' : '✅') : '⚠️',
            'state' => $recovery ? ($progress?->label() ?? 'RESOLVED') : 'ALERT',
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
        return $recovery ? (self::about($message) ?? rtrim($message, '.')) : $message;
    }

    /** The link, agent, new device or deleted device a message names, or null. */
    private static function about(string $message): ?string
    {
        foreach (['/ on link (.+?)\.?$/', '/^Agent "(.+)" is offline\./', '/^New device discovered: (.+?)\.?$/', '/^Device (.+) is down\.$/', '/ on unmatched sender (\S+): /'] as $about) {
            if (preg_match($about, $message, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * How things are now that an alert is over, for the top of a recovery. An alert also closes when
     * its device leaves the policy, or its port or probe is deleted: then nothing is said to be back.
     */
    private function resolution(?AlertCondition $condition, AlertEvent $event, ?Device $device, ?string $interface): string
    {
        $who = $device !== null ? self::nameAndIp($device->name, $device->mgmt_ip) : self::about((string) $event->message);
        if ($who === null || $condition === null || $this->stillWrong($condition, $event, $device)) {
            return self::CLOSED;
        }

        return self::resolvedLine($condition, $who, $this->part($event, $interface, true), $device !== null) ?? self::CLOSED;
    }

    /** Whether the problem is still there, or can't be known to be over. */
    private function stillWrong(AlertCondition $condition, AlertEvent $event, ?Device $device): bool
    {
        $id = fn (string $what): int => preg_match("/(?:^|:){$what}:(\\d+)/", $event->dedupe_key, $m) === 1 ? (int) $m[1] : 0;

        return match ($condition) {
            AlertCondition::InterfaceDown => $device?->status === DeviceStatus::Down
                || NetworkInterface::whereKey($id('iface'))->value('oper_status') === 'down',
            // A probe can work on a device that doesn't answer ping.
            AlertCondition::ProbeDown, AlertCondition::ProbeSlow => Probe::find($id('probe'))?->status === DeviceStatus::Down,
            AlertCondition::AgentDown => Agent::find($id('agent'))?->isDown() === true,
            AlertCondition::BackupFailed, AlertCondition::UpgradeFailed, AlertCondition::SyslogMatch => false,
            // Most alerts also end when their device goes down: there are no readings to say it's better.
            default => $device?->status === DeviceStatus::Down,
        };
    }

    /**
     * "core-sw-01 (10.20.0.2) is back up." Null when the port or probe it was about is gone.
     *
     * @param  string  $part  what {@see part()} says
     */
    private static function resolvedLine(AlertCondition $condition, string $who, string $part, bool $onDevice = true): ?string
    {
        $needsPart = match ($condition) {
            AlertCondition::InterfaceDown, AlertCondition::OpticalPower, AlertCondition::ProbeDown, AlertCondition::ProbeSlow, AlertCondition::HighMetric => true,
            AlertCondition::LowThroughput => $onDevice,
            default => false,
        };
        if ($needsPart && $part === '') {
            return null;
        }

        return match ($condition) {
            AlertCondition::DeviceDown => "{$who} is back up.",
            AlertCondition::HighUtil => "Utilisation on {$who} is back below the limit.",
            AlertCondition::LowThroughput => 'Traffic on '.($onDevice ? "{$part} of {$who}" : $who).' is back above the minimum.',
            AlertCondition::InterfaceDown => "{$part} on {$who} is back up.",
            AlertCondition::UpgradeFailed => "The upgrade on {$who} is no longer marked as failed.",
            AlertCondition::NewDiscovery => "{$who} is no longer waiting for review.",
            AlertCondition::BackupFailed => "The config backup on {$who} is no longer failing.",
            AlertCondition::HighMetric => ucfirst($part)." on {$who} is back below the limit.",
            AlertCondition::ProbeDown => "{$part} on {$who} is working again.",
            AlertCondition::ProbeSlow => "{$part} on {$who} is back to a normal speed.",
            AlertCondition::AgentDown => "Agent {$who} is back online.",
            AlertCondition::OpticalPower => 'Optical '.(string) preg_replace('/^(.+) (Rx|Tx)$/', '$2 power on $1', $part)." of {$who} is back within the limit.",
            AlertCondition::PollFailed => "Polling is working again on {$who}.",
            AlertCondition::SyslogMatch => "No more matching syslog messages from {$who}.",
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
            ...$this->deviceLinks($device->id),
            'maps' => $maps->map(fn ($m) => self::mapLinks((int) $m->id, (string) $m->name))->all(),
        ];
    }

    /**
     * The device page's tabs, the device in Smokeshow and its topology check.
     *
     * @return array<string, string>
     */
    private function deviceLinks(int $id): array
    {
        return [
            'events_url' => $this->url("/devices/{$id}?tab=events"),
            'graphs_url' => $this->url("/devices/{$id}?tab=graphs"),
            'neighbors_url' => $this->url("/devices/{$id}?tab=neighbors"),
            'smokeshow_url' => $this->url("/smokeshow?view=device:{$id}"),
            'topology_url' => $this->url("/topologies/device/{$id}"),
        ];
    }

    /**
     * The site's page, reports, devices in Smokeshow (resources/js/features/smokeshow/lib/place.ts) and topology check, null without a site.
     *
     * @return array<string, ?string>
     */
    private function siteLinks(?int $id): array
    {
        return [
            'site_url' => $id !== null ? $this->url("/sites/{$id}") : null,
            'site_availability_url' => $id !== null ? $this->url("/sites/{$id}/availability") : null,
            'site_outages_url' => $id !== null ? $this->url("/sites/{$id}/outages") : null,
            'site_smokeshow_url' => $id !== null ? $this->url("/smokeshow?view=site:{$id}") : null,
            'site_topology_url' => $id !== null ? $this->url("/topologies/site/{$id}") : null,
        ];
    }

    /**
     * A map, its availability report, its outages, its devices in Smokeshow and its topology check.
     *
     * @return array<string, string>
     */
    private static function mapLinks(int $id, string $name): array
    {
        $app = rtrim((string) config('app.url'), '/');
        $url = $app.self::mapPath($id, $name);

        return [
            'name' => $name, 'url' => $url, 'availability_url' => "{$url}/availability",
            'outages_url' => "{$app}/outages?scope=".rawurlencode((string) json_encode(['type' => 'map', 'map_id' => $id])),
            'smokeshow_url' => "{$app}/smokeshow?view=map:{$id}", 'topology_url' => "{$app}/topologies/map/{$id}",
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
        $list = collect($this->entries($progress->counted ?? $ids, $progress));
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
     * Devices as a message lists them. `uptime` is for one that's back: a reading from after its
     * outage, or why there is none.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function entries(array $ids, ?RecoveryProgress $progress, bool $withParent = false): array
    {
        $rows = Device::whereIntegerInRaw('id', $ids)->orderBy('name')->when($withParent, fn ($q) => $q->with('parent:id,name,mgmt_ip'))
            ->get(['id', 'name', 'mgmt_ip', 'status', 'poll_method', 'credential_id', 'uptime_seconds', 'uptime_at', 'parent_device_id']);
        $ended = DB::table('outages')->whereIntegerInRaw('device_id', $rows->modelKeys())->whereNotNull('ended_at')->groupBy('device_id')
            ->selectRaw('device_id, max(ended_at) as ended_at')->pluck('ended_at', 'device_id');

        return $rows->map(function (Device $d) use ($progress, $ended, $withParent): array {
            $down = $progress !== null && in_array($d->id, $progress->counted, true) ? ! in_array($d->id, $progress->back, true) : self::isDown($d);

            return [
                'name' => (string) $d->name, 'ip' => $d->mgmt_ip, 'down' => $down,
                'separate' => $progress !== null && in_array($d->id, $progress->separate, true),
                'uptime' => $down ? null : self::uptime($d, isset($ended[$d->id]) ? Carbon::parse($ended[$d->id], 'UTC') : null),
                'parent' => $withParent && $d->parent !== null ? self::nameAndIp((string) $d->parent->name, $d->parent->mgmt_ip) : null,
            ];
        })->all();
    }

    /** "3 min", or why it isn't known. */
    private static function uptime(Device $d, ?CarbonInterface $back): string
    {
        if ($d->poll_method === PollMethod::None || $d->credential_id === null) {
            return 'SNMP off';
        }
        if ($d->uptime_seconds === null || $d->uptime_at === null || ($back !== null && $d->uptime_at->lt($back))) {
            return 'no reading yet';
        }
        $minutes = intdiv($d->uptime_seconds + (int) $d->uptime_at->diffInSeconds(now(), true), 60);

        return $minutes < 1 ? 'under 1 min' : self::duration($minutes);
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
            'dependents' => $this->entries($rows->take(self::DEPENDENTS_LIMIT)->modelKeys(), null),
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

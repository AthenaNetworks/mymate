<?php

namespace App\Actions\Alerts;

use App\Enums\AlertCondition;
use App\Enums\BackupStatus;
use App\Enums\DeviceStatus;
use App\Enums\DiscoveryStatus;
use App\Enums\PollMethod;
use App\Enums\UpgradeStatus;
use App\Models\Agent;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertSuppression;
use App\Models\Device;
use App\Models\DiscoveryCandidate;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Services\Syslog\SyslogRule;
use App\Support\DeviceScope;
use App\Support\InterfaceFilter;
use App\Support\MaintenanceGuard;
use App\Support\SuppressionGuard;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Evaluate every enabled alert policy. For each policy we compute
 * the set of currently-active conditions (keyed for dedupe) and reconcile against
 * its open `alert_events`: fire+notify the new ones, resolve the gone ones. The
 * "one firing event per dedupe_key" invariant is the anti-spam - a flapping device
 * won't re-notify while its event is still firing.
 */
class EvaluateAlerts
{
    /**
     * Dedupe keys of devices that are down but suppressed as collateral (behind a down parent
     * or a down agent) in the policy being reconciled. Suppression only stops a *new* alert:
     * an event that is already open for one of these stays open, so the parent failing doesn't
     * send a false recovery for the child and then a second down once the parent comes back
     * (GitHub #86).
     *
     * @var array<string, true>
     */
    private array $stillDown = [];

    /**
     * For the policy being reconciled, when its scope is every device except some: the excluded
     * ids, so the database queries filter on that short list rather than on nearly every device
     * id (see scopeQuery()). Null otherwise.
     *
     * @var array<int>|null
     */
    private ?array $scopeExcept = null;

    /** The alert suppressed devices for this run. */
    private SuppressionGuard $suppressed;

    /**
     * Held alerts to report after all, gathered over every policy so each transport gets one
     * message for the run instead of one per device.
     *
     * @var list<array{0: AlertPolicy, 1: AlertEvent}>
     */
    private array $outages = [];

    /** @var list<array{0: AlertPolicy, 1: AlertEvent}> */
    private array $ended = [];

    /** @var array<int, array{policies: array<int, AlertPolicy>, drops: int}> devices found flapping in this run */
    private array $flapping = [];

    public function __construct(private SendAlert $sender, private SuppressFlappingDevices $suppressFlapping) {}

    public function __invoke(): void
    {
        $guard = new MaintenanceGuard;
        $this->suppressFlapping->renew();
        $this->suppressed = new SuppressionGuard;
        $this->outages = $this->ended = $this->flapping = [];
        $policies = AlertPolicy::where('enabled', true)->with('transports')->get();

        // Resolve each policy's targeting once (a map scope hits the DB); reconcile() reuses it.
        $scopes = [];
        foreach ($policies as $policy) {
            $scopes[$policy->id] = DeviceScope::resolveParts($policy->scope);
        }

        // Specific-over-general (GitHub #32): a device covered by a narrower policy (map /
        // device / device-type scope) must not also alert from the fleet-wide policy for the
        // same condition, or the operator gets two notifications for one event. Build, per
        // condition, the set of device ids any narrower policy claims; a fleet-wide policy then
        // skips those devices. Two narrower policies never suppress each other, so several
        // map-specific policies on the same map all still fire. Whether a scoped policy claims
        // is its overrides_fleet_wide setting: by default one with include rules does, while one
        // that only excludes ("everything except access points") doesn't - it would otherwise
        // take nearly the whole fleet from the fleet-wide policy (AlertPolicy::claimsDevices()).
        $claimed = [];
        foreach ($policies as $policy) {
            $ids = $scopes[$policy->id]['ids'];
            if ($ids === null || ! $policy->claimsDevices()) {
                continue; // fleet-wide, or set not to take devices over
            }
            $cond = self::claimBucket($policy);
            $claimed[$cond] ??= [];
            foreach ($ids as $id) {
                $claimed[$cond][$id] = true;
            }
        }

        foreach ($policies as $policy) {
            $suppress = $scopes[$policy->id]['ids'] === null
                ? ($claimed[self::claimBucket($policy)] ?? [])
                : [];
            $this->reconcile($policy, $guard, $scopes[$policy->id], $suppress);
        }

        $this->releaseHeld();
        // Last, so the alert that says it's flapping is on its way first.
        ($this->suppressFlapping)($this->flapping);
    }

    /** Remember a device whose connection health alert is firing and says it's flapping. */
    private function noteFlapping(AlertPolicy $policy, AlertEvent $event, ActiveAlert $alert): void
    {
        // Read from the check, not the event: an alert already firing for latency isn't rewritten
        // when the device starts flapping.
        if ($policy->condition !== AlertCondition::ConnectionHealth || $event->shadow
            || ! in_array('flapping', $alert->evidence['signals'] ?? [], true)
            || preg_match('/^device:(\d+):health$/', $event->dedupe_key, $m) !== 1) {
            return;
        }
        $this->flapping[(int) $m[1]]['policies'][$policy->id] = $policy;
        $this->flapping[(int) $m[1]]['drops'] = (int) ($alert->evidence['drops'] ?? 0);
    }

    /**
     * Send what the suppression held but should be known now: a device that has stayed down, and
     * whatever is still wrong once a device's suppression is over. From here on such an alert is
     * an ordinary one, so its recovery is sent too.
     */
    private function releaseHeld(): void
    {
        // Entries that ended since the last run. Marked before anything is sent: a transport that
        // hangs or fails mustn't have them counted again.
        $endedDevices = AlertSuppression::query()->whereNotNull('ended_at')->whereNull('settled_at')
            ->get(['id', 'device_id', 'end_reason']);
        AlertSuppression::query()->whereKey($endedDevices->modelKeys())->update(['settled_at' => now()]);

        foreach ([...$this->outages, ...$this->ended] as [, $event]) {
            $event->update(['released_at' => now()]);
        }
        if ($this->outages !== []) {
            $this->sender->sendSustainedOutages($this->outages, $this->suppressed->outageMinutes);
        }
        if ($this->ended !== []) {
            $count = $endedDevices->where('end_reason', '!=', AlertSuppression::PAUSED)->unique('device_id')->count();
            $this->sender->sendSuppressionEnded($this->ended, $count);
        }
    }

    /** Whether a held alert that's still true has to be sent now, and in which message. */
    private function checkHeld(AlertPolicy $policy, AlertEvent $event, bool $grouped): void
    {
        if (! $event->isHeld() || preg_match('/^device:(\d+)/', $event->dedupe_key, $m) !== 1) {
            return;
        }
        $entry = $this->suppressed->holding($event->dedupe_key, $policy->condition);
        if ($entry !== null && ($policy->condition !== AlertCondition::DeviceDown || ! $entry->outage_alert)) {
            return;
        }
        $device = Device::find((int) $m[1], ['id', 'monitored', 'last_change']);
        if ($device === null || ! Device::countsAsLive((bool) $device->monitored)) {
            return; // paused: its last status says nothing about now
        }
        if ($entry === null && $grouped) {
            $event->update(['released_at' => now()]); // the alert upstream speaks for it, as usual

            return;
        }
        if ($entry === null) {
            $this->ended[] = [$policy, $event];

            return;
        }
        // Down in one stretch, so not counting from the alert: that can span several short
        // outages. One already going on when an admin added the entry was known then, so it waits
        // for the next. A flapping device is often down when it's added, and nobody has seen that.
        $since = $device->last_change ?? $event->breach_started_at;
        if ($since !== null && ($entry->isFlapping() || $since >= $entry->starts_at)
            && $since->copy()->addMinutes($this->suppressed->outageMinutes) <= now()) {
            $this->outages[] = [$policy, $event];
        }
    }

    /**
     * Which policies compete for the same device under specific-over-general. Normally just the
     * condition, but low_throughput has two targets that watch different things (a link vs a
     * single interface like a VLAN) so a map-scoped link policy mustn't swallow a fleet-wide
     * VLAN policy's alerts, or the other way round.
     */
    private static function claimBucket(AlertPolicy $policy): string
    {
        $cond = $policy->condition->value;
        if ($policy->condition === AlertCondition::LowThroughput) {
            return $cond.':'.self::throughputTarget($policy);
        }
        // Syslog rules with different patterns are different alerts, so they never take devices
        // over from each other: each is a bucket of its own.
        if ($policy->condition === AlertCondition::SyslogMatch) {
            return $cond.':'.$policy->id;
        }

        return $cond;
    }

    /** 'links' (the original behaviour) or 'interfaces' for a per-interface low_throughput. */
    private static function throughputTarget(AlertPolicy $policy): string
    {
        return ($policy->params['target'] ?? 'links') === 'interfaces' ? 'interfaces' : 'links';
    }

    /**
     * @param  array{ids: array<int>|null, except: array<int>|null}  $scope  the policy's resolved scope (DeviceScope::resolveParts())
     * @param  array<int, bool>  $suppressDeviceIds  device ids a narrower policy already owns
     */
    private function reconcile(AlertPolicy $policy, MaintenanceGuard $guard, array $scope, array $suppressDeviceIds = []): void
    {
        $this->stillDown = [];
        $this->scopeExcept = $scope['except'];
        $active = $this->activeConditions($policy, $scope['ids']);
        if ($suppressDeviceIds !== []) {
            $active = $this->dropClaimedDevices($active, $suppressDeviceIds);
        }
        // Sustained-duration gate: a
        // breach must hold for this many minutes before it fires, AND a recovery must hold
        // for the same window before it resolves+notifies. 0 (default) = instant both ways -
        // the original behaviour.
        $durationMin = max(0, (int) ($policy->params['duration_minutes'] ?? 0));
        $notifyRecovery = (bool) ($policy->params['notify_recovery'] ?? true);
        // A policy on trial records its events as shadow events: same lifecycle, never delivered,
        // announced or listed with the real alerts. An event keeps the mode it started in.
        $shadow = (bool) ($policy->params['shadow'] ?? false);
        if ($policy->condition === AlertCondition::SyslogMatch) {
            // A syslog rule has its own burst settings (min_count, quiet_minutes) instead of the
            // sustained gate, and a log line going quiet isn't news unless asked for.
            $durationMin = 0;
            $notifyRecovery = (bool) ($policy->params['notify_recovery'] ?? false);
        }

        // Open events: `pending` = breaching but not yet sustained; `firing` = notified and
        // still (or recently) active; `resolving` = condition cleared, waiting out the
        // recovery window before it's treated as a real recovery.
        $open = AlertEvent::withShadow()->where('alert_policy_id', $policy->id)
            ->whereIn('status', ['pending', 'firing', 'resolving'])->get()->keyBy('dedupe_key');

        // An alert grouped under a bigger one upstream (connection_health) is recorded and linked
        // to it, but not sent on its own: the root alert speaks for it. Roots are handled first so
        // their events exist by the time the alerts under them look for them.
        $active = array_map(ActiveAlert::from(...), $active);
        $roots = array_filter($active, fn (ActiveAlert $a) => $a->rootKey === null);
        $active = $roots + array_diff_key($active, $roots);

        foreach ($active as $key => $alert) {
            $message = $alert->message;
            $evidence = $alert->evidenceOrNull();
            $cause = $alert->cause;
            // Maintenance window: freeze this device's alerts - don't fire or promote while
            // it's suppressed (its existing events, if any, stay as they are).
            if ($this->coveredByMaintenance($key, $guard)) {
                continue;
            }

            $event = $open->get($key);
            $rootId = $alert->rootKey === null ? null : $open->get($alert->rootKey)?->id;
            $grouped = $rootId !== null;
            $hold = max($durationMin, $alert->holdMinutes);
            // Alert suppressed device: recorded like any other alert, just not sent. One from a
            // policy on trial never is anyway, so it isn't counted as held.
            $heldBy = ($event?->shadow ?? $shadow) ? null : $this->suppressed->holding($key, $policy->condition)?->id;

            if ($event === null) {
                // First sighting of this breach.
                if ($hold === 0) {
                    $fired = AlertEvent::create([
                        'alert_policy_id' => $policy->id,
                        'dedupe_key' => $key,
                        'status' => 'firing',
                        'message' => $message,
                        'evidence' => $evidence,
                        'cause' => $cause,
                        'root_event_id' => $rootId,
                        'shadow' => $shadow,
                        'breach_started_at' => now(),
                        'fired_at' => now(),
                        'alert_suppression_id' => $heldBy,
                    ]);
                    if (! $grouped && $heldBy === null) {
                        $this->sender->send($policy, $fired);
                    }
                    $open->put($key, $fired);
                    $this->noteFlapping($policy, $fired, $alert);
                } else {
                    // Start the clock - don't notify yet.
                    $open->put($key, AlertEvent::create([
                        'alert_policy_id' => $policy->id,
                        'dedupe_key' => $key,
                        'status' => 'pending',
                        'message' => $message,
                        'evidence' => $evidence,
                        'cause' => $cause,
                        'root_event_id' => $rootId,
                        'shadow' => $shadow,
                        'breach_started_at' => now(),
                    ]));
                }

                continue;
            }

            // The alert upstream cleared (or never fired) while this one goes on: it's news now.
            $detached = $event->root_event_id !== null && ! $grouped;
            if ($event->root_event_id !== $rootId) {
                $event->update(['root_event_id' => $rootId]);
            }

            // Sustained long enough -> promote pending to firing + notify.
            if ($event->status === 'pending'
                && $event->breach_started_at !== null
                && $event->breach_started_at->copy()->addMinutes($hold)->isPast()) {
                // The numbers as they are when it fires are the ones the notification states.
                $event->update(['status' => 'firing', 'message' => $message, 'evidence' => $evidence, 'cause' => $cause, 'fired_at' => now(), 'alert_suppression_id' => $heldBy]);
                if (! $grouped && $heldBy === null) {
                    $this->sender->send($policy, $event);
                }
            } elseif ($event->status === 'resolving') {
                // Re-breached before the recovery window elapsed - it never really recovered.
                // Revert to firing; no new down notification (dedupe - same ongoing outage)
                // and no recovery notification (it didn't actually resolve).
                $event->update(['status' => 'firing', 'message' => $message, 'evidence' => $evidence, 'cause' => $cause, 'recovery_started_at' => null]);
            } elseif ($event->status === 'firing' && $detached && ! $event->delivered && ! $event->isHeld()) {
                $event->update(['message' => $message, 'evidence' => $evidence, 'cause' => $cause, 'alert_suppression_id' => $heldBy, 'released_at' => null]);
                if ($heldBy === null) {
                    $this->sender->send($policy, $event);
                }
            }
            // Already firing -> keep (dedupe; no re-notify while the condition holds).

            if ($event->status === 'firing') {
                $this->checkHeld($policy, $event, $grouped);
                $this->noteFlapping($policy, $event, $alert);
            }
        }

        $unreadable = $this->downAndUnjudged($policy, $open->diffKeys($active)->keys()->all(), $scope['ids'], $suppressDeviceIds);

        // Conditions that cleared. A `pending` event never fired, so it's just dropped -
        // no down message, no recovery message for a blip that was too short to count.
        foreach ($open as $key => $event) {
            if (array_key_exists($key, $active)) {
                continue;
            }
            // Under maintenance: leave the event frozen rather than resolving it (a recovery
            // that lands during planned work isn't a real recovery yet, and mustn't notify).
            if ($this->coveredByMaintenance($key, $guard)) {
                continue;
            }
            // Still down, just suppressed behind its parent or agent: not a recovery.
            if (isset($this->stillDown[$key])) {
                if ($event->status === 'resolving') {
                    $event->update(['status' => 'firing', 'recovery_started_at' => null]);
                }

                continue;
            }
            if ($event->status === 'pending') {
                $event->delete();

                continue;
            }
            // Its device is down, so the check has nothing to go on: not a recovery. The recovery
            // window starts once the device is back.
            if (isset($unreadable[$key])) {
                if ($event->status === 'resolving') {
                    $event->update(['status' => 'firing', 'recovery_started_at' => null]);
                }

                continue;
            }
            if ($event->status === 'firing') {
                if ($durationMin === 0) {
                    $event->update(['status' => 'resolved', 'resolved_at' => now()]);
                    if ($notifyRecovery && self::wasSentAlone($event)) {
                        $this->sender->sendRecovery($policy, $event);
                    }
                } else {
                    // Start the recovery clock - don't notify yet.
                    $event->update(['status' => 'resolving', 'recovery_started_at' => now()]);
                }

                continue;
            }
            // status === 'resolving': sustained clear long enough -> resolve + notify.
            if ($event->recovery_started_at !== null
                && $event->recovery_started_at->copy()->addMinutes($durationMin)->isPast()) {
                $event->update(['status' => 'resolved', 'resolved_at' => now()]);
                if ($notifyRecovery && self::wasSentAlone($event)) {
                    $this->sender->sendRecovery($policy, $event);
                }
            }
            // Else still within the recovery window - keep waiting.
        }
    }

    /**
     * Of these cleared alerts, the ones that only cleared because their device is down. The health
     * conditions don't judge a down device's latency, loss, port speeds or restarts, so silence from
     * them means "can't tell", not "recovered". A paused device, or one the policy no longer covers,
     * isn't held: nothing would ever close its alert.
     *
     * @param  list<string>  $keys  dedupe keys of the open events that aren't active any more
     * @param  array<int>|null  $scope  the in-scope device ids, null = every device
     * @param  array<int, bool>  $claimed  device ids a narrower policy owns
     * @return array<string, true>
     */
    private function downAndUnjudged(AlertPolicy $policy, array $keys, ?array $scope, array $claimed): array
    {
        if (! in_array($policy->condition, [AlertCondition::ConnectionHealth, AlertCondition::SiteHealth], true)) {
            return [];
        }
        $inScope = $scope === null ? null : array_flip($scope);
        $deviceIds = [];
        foreach ($keys as $key) {
            if (preg_match('/^device:(\d+):/', $key, $m) !== 1) {
                continue;
            }
            $id = (int) $m[1];
            if (! isset($claimed[$id]) && ($inScope === null || isset($inScope[$id]))) {
                $deviceIds[$key] = $id;
            }
        }
        if ($deviceIds === []) {
            return [];
        }
        $down = Device::query()->toBase()
            ->whereIntegerInRaw('id', array_unique($deviceIds))
            ->where('status', DeviceStatus::Down->value)
            ->get(['id', 'monitored'])
            ->filter(fn ($d) => Device::countsAsLive((bool) $d->monitored))
            ->pluck('id')->flip();

        return array_map(fn () => true, array_filter($deviceIds, fn (int $id) => $down->has($id)));
    }

    /**
     * Whether an event was announced on its own, so its recovery should be too. One that only ever
     * sat under an upstream alert was never sent, and its recovery isn't news either. Nor is that of
     * one held for an alert suppressed device.
     */
    private static function wasSentAlone(AlertEvent $event): bool
    {
        return ! $event->isHeld() && ($event->root_event_id === null || $event->delivered);
    }

    /**
     * @param  array<int>|null  $scope  targeting: null = fleet-wide, else the in-scope device ids
     * @return array<string, string|ActiveAlert> dedupe_key => human message, or message + evidence + cause
     */
    private function activeConditions(AlertPolicy $policy, ?array $scope): array
    {
        return match ($policy->condition) {
            // Dependency suppression is on by default - opt out per policy.
            AlertCondition::DeviceDown => $this->downDevices((bool) ($policy->params['suppress_dependent'] ?? true), $scope),
            AlertCondition::HighUtil => $this->highUtil((float) ($policy->params['threshold'] ?? 90), $scope),
            AlertCondition::LowThroughput => self::throughputTarget($policy) === 'interfaces'
                ? $this->lowThroughputInterfaces((float) ($policy->params['threshold'] ?? 1), $scope, InterfaceFilter::fromParams($policy->params ?? []))
                : $this->lowThroughput((float) ($policy->params['threshold'] ?? 1), $scope),
            AlertCondition::InterfaceDown => $this->interfacesDown($scope, InterfaceFilter::fromParams($policy->params ?? [])),
            AlertCondition::UpgradeFailed => $this->failedUpgrades($scope),
            // Discovery candidates aren't devices yet -> device-scope doesn't apply; always fleet-wide.
            AlertCondition::NewDiscovery => $this->newCandidates(),
            AlertCondition::BackupFailed => $this->failedBackups($scope),
            AlertCondition::HighMetric => $this->highMetric(
                (string) ($policy->params['metric'] ?? 'cpu'),
                (float) ($policy->params['threshold'] ?? 90),
                $scope,
            ),
            AlertCondition::ProbeDown => $this->probesDown($scope),
            AlertCondition::ProbeSlow => $this->slowProbes((float) ($policy->params['threshold'] ?? 1000), $scope),
            // Agents aren't devices, so the device-scope bag doesn't apply - always fleet-wide,
            // one event per agent.
            AlertCondition::AgentDown => $this->downAgents(),
            AlertCondition::OpticalPower => $this->opticalPower($policy->params ?? [], $scope),
            AlertCondition::PollFailed => $this->failedPolls($scope),
            AlertCondition::SyslogMatch => $this->syslogMatches($policy, $scope),
            AlertCondition::ConnectionHealth => app(ConnectionHealth::class)(
                $policy->params ?? [],
                fn (Builder $query, string $column) => $this->scopeQuery($query, $column, $scope),
            ),
            AlertCondition::SiteHealth => app(SiteHealth::class)(
                $policy->params ?? [],
                fn (Builder $query, string $column) => $this->scopeQuery($query, $column, $scope),
            ),
        };
    }

    /**
     * SFP ports whose optical power has crossed a dBm threshold (GitHub #11) - by default Rx
     * below -25 dBm (a dirty/failing fibre), or "above" for an overloaded receiver. Only fresh
     * readings on up devices count: a device that's down or stopped reporting keeps its last
     * level, and device-down covers that. Keyed per port + direction so an Rx and a Tx policy
     * on the same port don't collide, and `device:` first so maintenance windows apply.
     *
     * @param  array<string, mixed>  $params
     * @param  list<int>|null  $scope
     * @return array<string, string>
     */
    private function opticalPower(array $params, ?array $scope): array
    {
        $dir = ($params['optical'] ?? 'rx') === 'tx' ? 'tx' : 'rx';
        $above = ($params['bound'] ?? 'below') === 'above';
        $dbm = (float) ($params['dbm'] ?? -25);
        $col = "optical_{$dir}_dbm";

        $cadence = max(5, (int) config('mymate.device_metrics.interval', 30));
        $freshAfter = now()->subSeconds(max(600, $cadence * 10));

        $query = NetworkInterface::query()
            ->whereNotNull($col)
            ->where($col, $above ? '>' : '<', $dbm)
            ->where('optical_at', '>=', $freshAfter)
            ->whereIn('device_id', Device::where('status', '!=', DeviceStatus::Down)->select('id'))
            ->with('device:id,name,mgmt_ip');
        $this->scopeQuery($query, 'device_id', $scope);

        $out = [];
        $label = $dir === 'tx' ? 'Tx' : 'Rx';
        $cmp = $above ? 'above' : 'below';
        foreach ($query->get(['id', 'device_id', 'name', $col]) as $if) {
            $dev = self::label($if->device?->name ?? "device {$if->device_id}", $if->device?->mgmt_ip);
            $val = number_format((float) $if->{$col}, 2);
            $out["device:{$if->device_id}:iface:{$if->id}:optical:{$dir}"] =
                "Optical {$label} power {$val} dBm on {$if->name} of {$dev} ({$cmp} {$dbm} dBm).";
        }

        return $out;
    }

    /**
     * Remote agents that have gone offline (stopped heart-beating past the threshold). One
     * event per agent, keyed `agent:{id}` so it can't collide with device/link/probe keys and
     * so the device-scoped maintenance + fleet-vs-scoped suppression (both `device:` only)
     * never touch it. The message carries how many devices sit behind the agent, because those
     * devices go dark the moment the agent does - the agent-down alert is the umbrella signal
     * for all of them (see downDevices()).
     *
     * @return array<string, string>
     */
    private function downAgents(): array
    {
        $out = [];
        // Only agents that have connected at least once can be "down" - isDown() ignores a
        // never-seen enrolment.
        $agents = Agent::whereNotNull('last_seen_at')->withCount('devices')->get();

        foreach ($agents as $agent) {
            if (! $agent->isDown()) {
                continue;
            }
            $n = (int) $agent->devices_count;
            $behind = $n === 1 ? '1 device' : "{$n} devices";
            $out["agent:{$agent->id}"] = "Agent \"{$agent->name}\" is offline. {$behind} behind it can't be polled.";
        }

        return $out;
    }

    /**
     * Service probes whose latest response time is at/over the threshold (ms). Only up probes -
     * a down one is the ProbeDown condition's job. Maintenance-aware key.
     *
     * @param  list<int>|null  $scope
     * @return array<string, string>
     */
    private function slowProbes(float $thresholdMs, ?array $scope): array
    {
        $out = [];
        $inScope = $scope === null ? null : array_flip($scope);

        $probes = \App\Models\Probe::where('enabled', true)
            ->where('status', DeviceStatus::Up)
            ->whereNotNull('latency_ms')
            ->where('latency_ms', '>=', $thresholdMs)
            ->with('device:id,name,mgmt_ip')
            ->get();

        foreach ($probes as $probe) {
            if ($inScope !== null && ! isset($inScope[$probe->device_id])) {
                continue;
            }
            $dev = self::label($probe->device?->name ?? "device {$probe->device_id}", $probe->device?->mgmt_ip);
            $ms = round((float) $probe->latency_ms);
            $out["device:{$probe->device_id}:probe:{$probe->id}:slow"] = "Probe \"{$probe->name}\" response time {$ms}ms on {$dev} (over ".round($thresholdMs)."ms).";
        }

        return $out;
    }

    /**
     * Service probes (GitHub #19) currently down. Keyed as `device:{id}:probe:{id}` so a
     * maintenance window on the device suppresses its probe alerts too.
     *
     * @param  list<int>|null  $scope
     * @return array<string, string>
     */
    private function probesDown(?array $scope): array
    {
        $out = [];
        $inScope = $scope === null ? null : array_flip($scope);

        $probes = \App\Models\Probe::where('enabled', true)
            ->where('status', DeviceStatus::Down)
            ->with('device:id,name,mgmt_ip')
            ->get();

        foreach ($probes as $probe) {
            if ($inScope !== null && ! isset($inScope[$probe->device_id])) {
                continue;
            }
            $dev = self::label($probe->device?->name ?? "device {$probe->device_id}", $probe->device?->mgmt_ip);
            $why = $probe->message ? " ({$probe->message})" : '';
            $out["device:{$probe->device_id}:probe:{$probe->id}"] = "Probe \"{$probe->name}\" is down on {$dev}{$why}.";
        }

        return $out;
    }

    /**
     * Syslog rule bursts that are live (FR-42): a subject whose latest match is within the rule's
     * quiet period and whose burst has reached min_count. The receiver keeps the hit rows
     * (RecordSyslogHits); this only reads them. Device-scoped rules see only devices in scope;
     * unmatched senders (no device) only reach fleet-wide rules, keyed by sender IP.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function syslogMatches(AlertPolicy $policy, ?array $scope): array
    {
        $params = $policy->params ?? [];
        $query = DB::table('syslog_alert_hits as h')
            ->leftJoin('devices as d', 'd.id', '=', 'h.device_id')
            ->where('h.alert_policy_id', $policy->id)
            ->where('h.last_match_at', '>=', now()->subMinutes(SyslogRule::quietMinutes($params)))
            ->where('h.match_count', '>=', SyslogRule::minCount($params))
            ->select(['h.device_id', 'h.source_ip', 'h.match_count', 'h.last_message', 'd.name', 'd.mgmt_ip']);
        if ($scope !== null) {
            $query->whereNotNull('h.device_id');
            $this->scopeQuery($query, 'h.device_id', $scope);
        }

        $active = [];
        foreach ($query->get() as $hit) {
            $line = mb_strimwidth(preg_replace('/\s+/', ' ', (string) $hit->last_message) ?? '', 0, 300, '...');
            $count = (int) $hit->match_count;
            $tail = $count > 1 ? " ({$count} matching messages)" : '';
            if ($hit->device_id !== null) {
                $key = "device:{$hit->device_id}:syslog";
                $who = self::label($hit->name, $hit->mgmt_ip);
            } else {
                $key = "syslog-sender:{$hit->source_ip}";
                $who = "unmatched sender {$hit->source_ip}";
            }
            $active[$key] = "Syslog \"{$policy->name}\" on {$who}: {$line}{$tail}";
        }

        return $active;
    }

    /**
     * Limit a query to the policy's scope (null = fleet-wide, no limit). The ids are inlined as
     * integers rather than bound one parameter each, so a scope of many thousands of devices
     * can't run into Postgres's 65535 bound-parameter limit; and an "every device except" scope
     * filters on its excluded ids instead of the long list of the rest.
     *
     * @param  array<int>|null  $scope
     */
    private function scopeQuery(Builder|QueryBuilder $query, string $column, ?array $scope): void
    {
        if ($scope === null) {
            return;
        }
        if ($this->scopeExcept !== null) {
            if ($this->scopeExcept !== []) {
                $query->whereIntegerNotInRaw($column, $this->scopeExcept);
            }

            return;
        }
        $query->whereIntegerInRaw($column, $scope);
    }

    /**
     * Drop active conditions whose device is already owned by a narrower policy of the same
     * condition, so a fleet-wide policy doesn't double-notify (GitHub #32). Only device-keyed
     * entries (`device:{id}...`) are affected; link/discovery keys have no single owning device
     * and are left untouched.
     *
     * @param  array<string, string|ActiveAlert>  $active
     * @param  array<int, bool>  $claimed
     * @return array<string, string|ActiveAlert>
     */
    private function dropClaimedDevices(array $active, array $claimed): array
    {
        foreach ($active as $key => $_message) {
            if (preg_match('/^device:(\d+)/', $key, $m) === 1 && isset($claimed[(int) $m[1]])) {
                unset($active[$key]);
            }
        }

        return $active;
    }

    /** A device label carrying its management IP alongside the hostname (GitHub #32): "name
     *  (1.2.3.4)" when an IP is known, else just the name. */
    private static function label(?string $name, ?string $ip): string
    {
        $name = ($name === null || $name === '') ? 'device' : $name;

        return ($ip !== null && $ip !== '') ? "{$name} ({$ip})" : $name;
    }

    /**
     * Is this dedupe key's device under a maintenance window? Device-based conditions key as
     * `device:{id}...`; link/discovery keys don't reference a single device, so they're never
     * suppressed by maintenance.
     */
    private function coveredByMaintenance(string $key, MaintenanceGuard $guard): bool
    {
        if (! $guard->any()) {
            return false;
        }

        return preg_match('/^device:(\d+)/', $key, $m) === 1 && $guard->covers((int) $m[1]);
    }

    /**
     * Down devices, with optional dependency-aware suppression. When
     * `$suppressDependent`, a device that is down *behind a down ancestor* (parent chain)
     * is treated as collateral and not alerted - only the root-cause devices (the highest
     * down node on each branch) fire. This is The Dude's anti-storm behaviour: one upstream
     * failure raises one alert, not hundreds for everything behind it.
     *
     * A remote agent going offline is the same shape of dependency: every device behind a
     * down agent (`agent_id`) can no longer be polled, so its device-down alerts are collateral
     * and get rolled up into the single agent-down alert instead. Gated by the same
     * `$suppressDependent` knob as the parent-chain suppression - opt out and each device alerts
     * on its own. A device NOT behind a down agent is untouched, so a genuine unrelated outage
     * still fires.
     *
     * Targeting: `$scope` (null = all) limits which devices may alert,
     * but ancestor status is still read fleet-wide so an out-of-scope down parent still
     * suppresses an in-scope child.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function downDevices(bool $suppressDependent, ?array $scope): array
    {
        $devices = Device::get(['id', 'name', 'mgmt_ip', 'parent_device_id', 'status', 'agent_id']);
        $inScope = $scope === null ? null : array_flip($scope);
        // Devices bound to one of these agents are dark - the agent can't reach them - so a
        // down reading is unreliable and belongs to the agent-down alert. Only computed when
        // suppression is on.
        $downAgentIds = $suppressDependent ? $this->downAgentIds() : [];

        /** @var array<int, DeviceStatus> $statusById */
        $statusById = [];
        /** @var array<int, int|null> $parentById */
        $parentById = [];
        foreach ($devices as $d) {
            $statusById[$d->id] = $d->status;
            $parentById[$d->id] = $d->parent_device_id;
        }

        // True if any ancestor up the parent chain is down (cycle-guarded).
        $hasDownAncestor = function (int $id) use ($parentById, $statusById): bool {
            $seen = [];
            $p = $parentById[$id] ?? null;
            while ($p !== null && ! isset($seen[$p])) {
                $seen[$p] = true;
                if (($statusById[$p] ?? null) === DeviceStatus::Down) {
                    return true;
                }
                $p = $parentById[$p] ?? null;
            }

            return false;
        };

        $out = [];
        foreach ($devices as $d) {
            if ($inScope !== null && ! isset($inScope[$d->id])) {
                continue;
            }
            if ($statusById[$d->id] !== DeviceStatus::Down) {
                continue;
            }
            if ($suppressDependent && $hasDownAncestor($d->id)) {
                $this->stillDown["device:{$d->id}"] = true;

                continue;
            }
            if ($suppressDependent && $d->agent_id !== null && isset($downAgentIds[$d->agent_id])) {
                $this->stillDown["device:{$d->id}"] = true;

                continue; // rolled up into the agent-down alert
            }
            $out["device:{$d->id}"] = 'Device '.self::label($d->name, $d->mgmt_ip).' is down.';
        }

        return $out;
    }

    /**
     * Set of agent ids currently down (heartbeat stale past the threshold), as an
     * isset()-friendly map. Used to suppress device-down alerts for devices those agents
     * poll - one agent-down alert stands in for the storm.
     *
     * @return array<int, true>
     */
    private function downAgentIds(): array
    {
        $ids = [];
        foreach (Agent::whereNotNull('last_seen_at')->get(['id', 'last_seen_at', 'status']) as $agent) {
            if ($agent->isDown()) {
                $ids[$agent->id] = true;
            }
        }

        return $ids;
    }

    /**
     * Links whose utilisation is at/over the threshold.
     * Link util = the busier direction's raw bps / the link's effective speed (override,
     * else the slower end). Links without a known speed can't breach (util null).
     *
     * Targeting: with a `$scope`, only links with at least one endpoint
     * device in scope are considered.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function highUtil(float $threshold, ?array $scope): array
    {
        $out = [];
        $inScope = $scope === null ? null : array_flip($scope);
        $links = Link::with(['aInterface', 'bInterface', 'aDevice:id,name', 'bDevice:id,name'])->get();
        foreach ($links as $l) {
            if ($inScope !== null && ! isset($inScope[$l->a_device_id]) && ! isset($inScope[$l->b_device_id])) {
                continue;
            }
            $u = $l->util();
            if ($u === null || $u < $threshold) {
                continue;
            }
            $a = $l->aDevice?->name ?? "device {$l->a_device_id}";
            $b = $l->bDevice?->name ?? "device {$l->b_device_id}";
            $out["link:{$l->id}"] = 'High utilisation '.((int) round($u))."% on link {$a} <-> {$b}.";
        }

        return $out;
    }

    /**
     * Links whose live throughput has fallen below a floor (Mbps) - e.g. a customer circuit
     * that should always carry traffic going quiet. Skips a link with a down end (device-down
     * covers that, and a dead link is 0 by definition) and one with no measurement yet (can't
     * judge). The busiest direction is what's compared, so a link is only "low" when BOTH
     * directions are below the floor.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function lowThroughput(float $thresholdMbps, ?array $scope): array
    {
        $out = [];
        $inScope = $scope === null ? null : array_flip($scope);
        $floorBps = $thresholdMbps * 1_000_000;
        $links = Link::with(['aInterface', 'bInterface', 'aDevice:id,name,status', 'bDevice:id,name,status'])->get();
        foreach ($links as $l) {
            if ($inScope !== null && ! isset($inScope[$l->a_device_id]) && ! isset($inScope[$l->b_device_id])) {
                continue;
            }
            if ($l->aDevice?->status === DeviceStatus::Down || $l->bDevice?->status === DeviceStatus::Down) {
                continue; // a down end can't be judged for "low" traffic
            }
            $bps = $this->linkBps($l);
            if ($bps === null || $bps >= $floorBps) {
                continue; // no reading, or above the floor
            }
            $a = $l->aDevice?->name ?? "device {$l->a_device_id}";
            $b = $l->bDevice?->name ?? "device {$l->b_device_id}";
            $out["link:{$l->id}"] = 'Low throughput '.$this->fmtBps($bps).' (below '.$this->fmtBps($floorBps).") on link {$a} <-> {$b}.";
        }

        return $out;
    }

    /**
     * Per-interface low throughput (GitHub #11) - the same floor as the link version but judged
     * on one interface's own counters, so a VLAN or any port that isn't one end of a map link
     * can be watched. The interface filter decides which ports count (a policy can't target
     * every port, see the request validation, that would page for every idle access port).
     * Ports on a down device are skipped like the link version, and a port with no reading
     * yet can't be judged. Keyed `device:{id}:iface:{id}:low` so maintenance applies and it
     * can't collide with an interface_down event for the same port.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function lowThroughputInterfaces(float $thresholdMbps, ?array $scope, InterfaceFilter $filter): array
    {
        $out = [];
        // Belt and braces: validation already refuses a per-interface policy on every port,
        // but if one sneaks in (hand edited row, old API client) don't page for the whole fleet.
        if ($filter->isAll()) {
            return $out;
        }
        $floorBps = $thresholdMbps * 1_000_000;

        $query = NetworkInterface::query()
            ->whereHas('device', fn ($q) => $q->where('status', '!=', DeviceStatus::Down))
            ->where(fn ($q) => $q->whereNotNull('bps_in')->orWhereNotNull('bps_out'))
            ->with('device:id,name,mgmt_ip');
        $this->scopeQuery($query, 'device_id', $scope);
        $ifaces = $filter->narrow($query)->get(['id', 'device_id', 'name', 'bps_in', 'bps_out']);

        foreach ($ifaces as $if) {
            $bps = max((int) $if->bps_in, (int) $if->bps_out);
            if ($bps >= $floorBps) {
                continue;
            }
            $dev = self::label($if->device?->name ?? "device {$if->device_id}", $if->device?->mgmt_ip);
            $out["device:{$if->device_id}:iface:{$if->id}:low"] = 'Low throughput '.$this->fmtBps($bps).' (below '.$this->fmtBps($floorBps).") on interface {$if->name} on {$dev}.";
        }

        return $out;
    }

    /**
     * Interfaces that are operationally down while their device is up - a customer/edge port
     * dropping even though the box (and its uplink) stay reachable. Device-down is handled
     * separately, so a down device's ports are skipped (its ports are moot, and it avoids an
     * alert storm). Only ports the poller marked 'down' fire; a null (unknown/not polled) port
     * never does. Keyed `device:{id}:iface:{id}` so maintenance windows suppress it.
     *
     * The policy's interface filter (GitHub #22) narrows which ports count, eg only the
     * uplinks. Left at 'all' it's every port, same as it always was.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function interfacesDown(?array $scope, InterfaceFilter $filter): array
    {
        $out = [];
        $inScope = $scope === null ? null : array_flip($scope);

        // Only ports on UP devices - a down device is the device-down policy's job.
        $upDevices = Device::where('status', DeviceStatus::Up)->get(['id', 'name', 'mgmt_ip'])->keyBy('id');
        if ($upDevices->isEmpty()) {
            return $out;
        }

        $query = NetworkInterface::where('oper_status', 'down')
            ->whereIn('device_id', $upDevices->keys());
        $ifaces = $filter->narrow($query)->get(['id', 'device_id', 'name']);

        foreach ($ifaces as $if) {
            if ($inScope !== null && ! isset($inScope[$if->device_id])) {
                continue;
            }
            $device = $upDevices->get($if->device_id);
            $dev = self::label($device?->name ?? "device {$if->device_id}", $device?->mgmt_ip);
            $out["device:{$if->device_id}:iface:{$if->id}"] = "Interface {$if->name} is down on {$dev}.";
        }

        return $out;
    }

    /** Busiest measured throughput (bps) across a link's two ends; null when neither reported. */
    private function linkBps(Link $l): ?int
    {
        $vals = [];
        foreach ([$l->aInterface, $l->bInterface] as $if) {
            if ($if === null) {
                continue;
            }
            foreach ([$if->bps_in, $if->bps_out] as $b) {
                if ($b !== null) {
                    $vals[] = (int) $b;
                }
            }
        }

        return $vals === [] ? null : max($vals);
    }

    /** "6.1G" / "730M" / "12k" / "0" - compact bits-per-second for an alert message. */
    private function fmtBps(float $bps): string
    {
        if ($bps >= 1e9) {
            return round($bps / 1e9, 1).'G';
        }
        if ($bps >= 1e6) {
            return round($bps / 1e6, $bps < 1e7 ? 1 : 0).'M';
        }
        if ($bps >= 1e3) {
            return round($bps / 1e3).'k';
        }

        return (string) (int) $bps;
    }

    /**
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function failedUpgrades(?array $scope): array
    {
        $out = [];
        $query = Device::where('upgrade_status', UpgradeStatus::Failed);
        $this->scopeQuery($query, 'id', $scope);
        foreach ($query->get(['id', 'name', 'mgmt_ip', 'upgrade_at', 'upgrade_message']) as $d) {
            // Key by the failure timestamp so a *new* failure re-fires after resolve.
            $stamp = $d->upgrade_at?->timestamp ?? 0;
            $out["device:{$d->id}:upgrade:{$stamp}"] = 'Upgrade failed on '.self::label($d->name, $d->mgmt_ip).': '.($d->upgrade_message ?? 'unknown error').'.';
        }

        return $out;
    }

    /**
     * Devices whose last config backup failed. One event per device (dedupe on device id),
     * so a device that keeps failing its scheduled backup alerts once and resolves when a
     * backup next succeeds - not on every scheduled run.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function failedBackups(?array $scope): array
    {
        $out = [];
        $query = Device::where('backup_status', BackupStatus::Failed);
        $this->scopeQuery($query, 'id', $scope);
        foreach ($query->get(['id', 'name', 'mgmt_ip', 'backup_message']) as $d) {
            $out["device:{$d->id}:backup"] = 'Config backup failed on '.self::label($d->name, $d->mgmt_ip).': '.($d->backup_message ?: 'unknown error').'.';
        }

        return $out;
    }

    /**
     * Devices that answer ping but whose SNMP / RouterOS API polling has stopped working (#106),
     * eg a credential that no longer works: the device stays green while its ports freeze. It
     * counts once the last good poll (the newest `last_ts` on its ports) is older than ten poll
     * intervals (at least 10 minutes), or when it has never polled and the poller has an error
     * for it. Agent devices count by age alone, as agents don't report poll errors. Devices with
     * no ports aren't polled for traffic, so they never fire.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function failedPolls(?array $scope): array
    {
        $staleAfter = now()->subSeconds(max(600, max(5, (int) config('mymate.poll.interval', 12)) * 10));
        $query = Device::pollable()
            ->where('status', DeviceStatus::Up)
            ->whereIn('poll_method', PollMethod::throughputMethods())
            ->whereExists(fn ($q) => $q->from('interfaces')->whereColumn('interfaces.device_id', 'devices.id'))
            ->select(['id', 'name', 'mgmt_ip', 'poll_error'])
            ->selectSub(fn ($q) => $q->from('interfaces')->whereColumn('interfaces.device_id', 'devices.id')->selectRaw('MAX(last_ts)'), 'polled_at');
        $this->scopeQuery($query, 'id', $scope);

        $out = [];
        foreach ($query->get() as $d) {
            $polledAt = $d->polled_at !== null ? Carbon::parse($d->polled_at) : null;
            if ($polledAt === null ? $d->poll_error === null : $polledAt->gte($staleAfter)) {
                continue;
            }
            $why = $d->poll_error !== null ? ': '.$d->poll_error : '';
            $out["device:{$d->id}:poll"] = 'Polling has stopped working on '.self::label($d->name, $d->mgmt_ip).', though it still answers ping'.$why.'.';
        }

        return $out;
    }

    /**
     * Devices whose chosen resource metric (cpu/mem/temp) is at/over the threshold. A stale
     * reading is ignored: a device that stopped reporting keeps its last value, and alerting
     * on a frozen number would be wrong - DeviceDown covers unreachable gear. One event per
     * device+metric so CPU and temperature policies don't collide.
     *
     * @param  array<int>|null  $scope
     * @return array<string, string>
     */
    private function highMetric(string $metric, float $threshold, ?array $scope): array
    {
        // column, human label, unit, freshness column (cpu/mem/temp ride the metrics poll;
        // latency/loss ride the ping sweep, so each is judged fresh against its own stamp).
        [$col, $label, $unit, $stamp] = match ($metric) {
            'mem' => ['mem_used_pct', 'memory', '%', 'metrics_at'],
            'temp' => ['temp_c', 'temperature', '°C', 'metrics_at'],
            'latency' => ['rtt_ms', 'latency', 'ms', 'ping_at'],
            'loss' => ['loss_pct', 'packet loss', '%', 'ping_at'],
            default => ['cpu_pct', 'CPU', '%', 'metrics_at'], // 'cpu'
        };

        // Freshness: ignore readings older than ~10x their cadence (floor 10 min) so a device
        // that stopped reporting doesn't alert on a frozen value.
        $cadence = $stamp === 'ping_at'
            ? max(5, (int) config('mymate.ping.history_interval', 60))
            : max(5, (int) config('mymate.device_metrics.interval', 30));
        $freshAfter = now()->subSeconds(max(600, $cadence * 10));

        $query = Device::whereNotNull($col)
            ->where($col, '>=', $threshold)
            ->where($stamp, '>=', $freshAfter);
        $this->scopeQuery($query, 'id', $scope);

        $out = [];
        foreach ($query->get(['id', 'name', 'mgmt_ip', $col]) as $d) {
            $val = (int) round((float) $d->{$col});
            $out["device:{$d->id}:metric:{$metric}"] = "High {$label} {$val}{$unit} on ".self::label($d->name, $d->mgmt_ip).'.';
        }

        return $out;
    }

    /** @return array<string, string> */
    private function newCandidates(): array
    {
        $out = [];
        foreach (DiscoveryCandidate::where('status', DiscoveryStatus::New)->get(['id', 'ip', 'sysname']) as $c) {
            $out["candidate:{$c->id}"] = 'New device discovered: '.($c->sysname ?: $c->ip)." ({$c->ip}).";
        }

        return $out;
    }
}

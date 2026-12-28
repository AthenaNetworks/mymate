<?php

namespace App\Actions\Alerts;

use App\Actions\Alerts\Messages\RecoveryProgress;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Support\Upstreams;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Device-down alerts where one message speaks for the top device, whatever it is, and everything
 * cut off behind it. When it comes back, its recovery message counts the devices behind it that
 * are back too, and with updates on, more messages follow as the rest return: at most one a minute,
 * each counting from what the last one left.
 *
 * A device is reported by one alert only. One that sent its own DOWN before its upstream went down
 * is counted in the upstream's recovery and sends none itself. One that outlasts its wait sends its
 * own DOWN and is no longer waited for, and nor is anything behind it.
 *
 * Built for one policy in one run of EvaluateAlerts.
 */
final class RecoveryUpdates
{
    private const EVERY_SECONDS = 60;

    /** @var Collection<int, AlertEvent>|null recovered devices with others still to report */
    private ?Collection $running = null;

    /**
     * @param  array<int, mixed>  $down  ids of the devices that are down, as keys
     * @param  \Closure(int): bool  $covers  whether this policy would alert for a device
     * @param  bool  $on  the policy sends updates
     * @param  bool  $notify  the policy sends recoveries at all
     */
    public function __construct(
        private SendAlert $sender,
        private AlertPolicy $policy,
        private Upstreams $upstreams,
        private array $down,
        private \Closure $covers,
        public readonly bool $on,
        private bool $notify,
    ) {}

    /**
     * The devices this one speaks for while it's down, that the policy covers.
     *
     * @return list<int>
     */
    public function behind(int $id): array
    {
        return array_values(array_filter($this->upstreams->heldBackBy($id, $this->down), $this->covers));
    }

    /** Whether a DOWN sent in this device's outage already counted it. */
    public function alreadyCounted(int $id, CarbonInterface $since): bool
    {
        return AlertEvent::where('alert_policy_id', $this->policy->id)
            ->whereIn('status', ['firing', 'resolving', 'resolved'])
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>=', $since))
            ->whereJsonContains('dependents', $id)
            ->exists();
    }

    /**
     * Whether a recovered device's own message has to wait, because an alert upstream is about to
     * report it: that one is confirming its own recovery, or is sending updates and waits for it.
     *
     * @param  Collection<string, AlertEvent>  $open
     */
    public function reportedUpstream(AlertEvent $event, Collection $open): bool
    {
        if (! $this->notify) {
            return false;
        }
        $id = self::deviceId($event);
        if (! ($this->covers)($id)) {
            return false;
        }

        return $open->contains(fn (AlertEvent $e) => $e->status === 'resolving' && $e->id !== $event->id
                && self::firedSince($e, $event) && in_array($id, $e->dependents ?? [], true) && ($this->covers)(self::deviceId($e)))
            || ($this->on && $this->running()->contains(fn (AlertEvent $e) => self::firedSince($e, $event) && in_array($id, $e->recovery_waiting ?? [], true)));
    }

    /**
     * The device itself is back: send its recovery, with how many of those behind it are.
     *
     * @param  Collection<string, AlertEvent>  $open
     */
    public function recovered(AlertEvent $event, Collection $open): void
    {
        $id = self::deviceId($event);
        // What its DOWN counted, and anything that has ended up behind it since. (An alert from before
        // the list was kept has none.)
        $behind = $this->behind($id);
        $counted = $event->dependents === null
            ? $behind
            : array_values(array_unique([...array_filter($event->dependents, $this->covers), ...array_filter($behind, $this->isDown(...))]));
        [$waiting, $back] = $this->split($counted);

        $event->update([
            'dependents' => $counted,
            'recovery_waiting' => $this->on && $this->notify && $waiting !== [] ? $waiting : null,
            'recovery_updated_at' => now(),
        ]);
        if (! $this->notify) {
            return;
        }
        if ($event->recovery_waiting !== null && $this->running !== null) {
            $this->running->push($event);
        }
        $this->sender->sendRecovery($this->policy, $event, new RecoveryProgress($counted, $back, updates: $this->on));
        $this->fold($back, $event, $open);
        if ($this->on) {
            $this->takeFromOthers($counted, $event, $open);
        }
    }

    /**
     * Send the updates that are due.
     *
     * @param  Collection<string, AlertEvent>  $open
     */
    public function send(Collection $open): void
    {
        $running = $this->running();
        if ($running->isEmpty()) {
            return;
        }
        if (! $this->on || ! $this->notify) {
            $running->each(fn (AlertEvent $e) => $e->update(['recovery_waiting' => null])); // switched off meanwhile

            return;
        }
        $later = AlertEvent::where('alert_policy_id', $this->policy->id)
            ->whereIn('status', ['firing', 'resolving', 'resolved'])
            ->where('fired_at', '>', $running->min('fired_at'))
            ->get(['id', 'dedupe_key', 'fired_at', 'dependents']);
        $cutOff = $this->upstreams->cutOff($this->down);

        foreach ($running as $event) {
            $id = self::deviceId($event);
            // Newer alerts speak for themselves and for what's behind them. (All of them, not only the open
            // ones: a device that alerted separately and recovered has already said so.)
            $taken = [];
            foreach ($later as $e) {
                if ($e->fired_at > $event->fired_at) {
                    $taken += array_fill_keys([self::deviceId($e), ...($e->dependents ?? [])], true);
                }
            }
            if (isset($taken[$id]) || ! ($this->covers)($id)) {
                // Down again or behind something that is, or paused, deleted or under maintenance: a device
                // waiting to be reported here then reports itself.
                $event->update(['recovery_waiting' => null]);

                continue;
            }
            // Not (yet) an alert, so it may be a blip: the updates carry on after it.
            if ($this->isDown($id) || $cutOff($id) || $event->recovery_updated_at->copy()->addSeconds(self::EVERY_SECONDS)->isFuture()) {
                continue;
            }

            $waiting = array_values(array_filter($event->recovery_waiting, $this->covers));
            $own = array_values(array_filter($waiting, fn (int $d) => ! isset($taken[$d])));
            if ($own === []) {
                $event->update(['recovery_waiting' => null]);

                continue;
            }
            [$stillDown, $back] = $this->split($own);
            if ($back === []) {
                continue;
            }
            // Named once, as still down with an alert of its own, then no longer waited for.
            $separate = array_values(array_filter($waiting, fn (int $d) => isset($taken[$d]) && $this->isDown($d)));

            $event->update(['recovery_waiting' => $stillDown !== [] ? $stillDown : null, 'recovery_updated_at' => now()]);
            $this->sender->sendRecoveryUpdate($this->policy, $event, new RecoveryProgress([...$own, ...$separate], $back, $separate, followUp: true, updates: true));
            $this->fold($back, $event, $open);
        }
    }

    /**
     * Close the alerts of devices just counted as back that went down before the one reporting them.
     * Closed here rather than after their own hold, so one that drops again is a new alert. Only
     * the transports that don't say who came back hear of it, or their incident would stay open.
     *
     * @param  list<int>  $back
     * @param  Collection<string, AlertEvent>  $open
     */
    private function fold(array $back, AlertEvent $by, Collection $open): void
    {
        foreach ($back as $id) {
            $event = $open->get("device:{$id}");
            if ($event === null || ! in_array($event->status, ['firing', 'resolving'], true) || ! self::firedSince($by, $event)) {
                continue;
            }
            $event->update(['status' => 'resolved', 'recovery_started_at' => $event->recovery_started_at ?? now(), 'resolved_at' => now()]);
            $this->sender->sendRecoveryReportedUpstream($this->policy, $event);
        }
    }

    /**
     * A device behind two upstreams that are both down belongs to the one that came back first: the
     * other's recovery doesn't count it again. Not so for an alert that is itself among those
     * counted, or that this one is behind.
     *
     * @param  list<int>  $ids
     * @param  Collection<string, AlertEvent>  $open
     */
    private function takeFromOthers(array $ids, AlertEvent $by, Collection $open): void
    {
        foreach ($open as $e) {
            if ($e->id === $by->id || ! in_array($e->status, ['firing', 'resolving'], true) || ($e->dependents ?? []) === []
                || in_array(self::deviceId($e), $ids, true) || in_array(self::deviceId($by), $e->dependents, true)) {
                continue;
            }
            $left = array_values(array_diff($e->dependents, $ids));
            if (count($left) < count($e->dependents)) {
                $e->update(['dependents' => $left]);
            }
        }
    }

    /** @return Collection<int, AlertEvent> */
    private function running(): Collection
    {
        return $this->running ??= AlertEvent::where('alert_policy_id', $this->policy->id)
            ->where('status', 'resolved')->whereNotNull('recovery_waiting')->orderBy('id')->get();
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: list<int>, 1: list<int>} those down, and those up
     */
    private function split(array $ids): array
    {
        return [array_values(array_filter($ids, $this->isDown(...))), array_values(array_filter($ids, fn (int $id) => ! $this->isDown($id)))];
    }

    private function isDown(int $id): bool
    {
        return isset($this->down[$id]);
    }

    private static function firedSince(AlertEvent $e, AlertEvent $other): bool
    {
        return $e->fired_at !== null && $other->fired_at !== null && $e->fired_at >= $other->fired_at;
    }

    private static function deviceId(AlertEvent $event): int
    {
        return (int) substr($event->dedupe_key, strlen('device:'));
    }
}

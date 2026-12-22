<?php

namespace App\Models;

use App\Events\AlertStateChanged;
use App\Support\LiveBroadcast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fired alert. One open event per `dedupe_key` provides dedupe.
 * Lifecycle: `pending` ->
 * `firing` (notified) -> `resolved` (condition cleared). Instant policies skip `pending`.
 *
 * Shadow events come from a policy being tried out (params.shadow). They go through the same
 * lifecycle but are never delivered or announced, and a global scope keeps them out of every
 * ordinary query, so no list, badge, device page or report can show them by accident. Code that
 * needs them asks for them: {@see scopeWithShadow()} (the evaluator) or {@see scopeShadowOnly()}
 * (reviewing a trial).
 */
class AlertEvent extends Model
{
    public const SCOPE_LIVE = 'live';

    protected $fillable = ['alert_policy_id', 'dedupe_key', 'status', 'message', 'evidence', 'cause', 'root_event_id', 'shadow', 'delivered', 'breach_started_at', 'fired_at', 'recovery_started_at', 'resolved_at', 'acknowledged_at', 'acknowledged_by', 'alert_suppression_id', 'released_at'];

    protected $casts = [
        'delivered' => 'boolean',
        'evidence' => 'array',
        'root_event_id' => 'integer',
        'shadow' => 'boolean',
        'breach_started_at' => 'datetime',
        'fired_at' => 'datetime',
        'recovery_started_at' => 'datetime',
        'resolved_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    /**
     * Push a live notice when an alert starts firing or a firing one resolves (GitHub #22), so the
     * map screen can pop up a port going down like it does a device outage. Hooked on the model
     * rather than in the evaluator so every path that fires or resolves an alert is covered. A breach
     * that resolves while still pending was never notified, so it stays quiet here too, and so does
     * an alert held for an alert suppressed device - until it's released.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(self::SCOPE_LIVE, function (Builder $query): void {
            $query->where($query->getModel()->qualifyColumn('shadow'), false);
        });

        // Separate hooks on purpose: wasRecentlyCreated stays true on the instance, so a later save
        // of the same model (marking it delivered) would look like a fresh fire under `saved`.
        static::created(function (AlertEvent $event): void {
            if ($event->status === 'firing' && ! $event->isHeld()) {
                $event->announce('firing');
            }
        });
        static::updated(function (AlertEvent $event): void {
            if ($event->isHeld() || ! $event->wasChanged(['status', 'released_at'])) {
                return;
            }
            if ($event->status === 'firing') {
                $event->announce('firing');
            } elseif ($event->status === 'resolved' && $event->getOriginal('status') === 'firing') {
                $event->announce('resolved');
            }
        });
    }

    /** Raised for an alert suppressed device and not sent. */
    public function isHeld(): bool
    {
        return $this->alert_suppression_id !== null && $this->released_at === null;
    }

    /** Alerts that were sent, or would have been: everything except the held ones. */
    public function scopeNotHeld(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('alert_suppression_id')->orWhereNotNull('released_at'));
    }

    public function suppression(): BelongsTo
    {
        return $this->belongsTo(AlertSuppression::class, 'alert_suppression_id');
    }

    /** @param  'firing'|'resolved'  $state */
    private function announce(string $state): void
    {
        if ($this->shadow) {
            return; // a policy on trial stays silent
        }
        $condition = $this->policy()->value('condition');
        LiveBroadcast::send(new AlertStateChanged($this, $state, $condition instanceof \BackedEnum ? $condition->value : $condition));
    }

    /** Shadow events too: for the evaluator, which has to see every open event of a policy. */
    public function scopeWithShadow(Builder $query): void
    {
        $query->withoutGlobalScope(self::SCOPE_LIVE);
    }

    /** Only the events of policies on trial. */
    public function scopeShadowOnly(Builder $query): void
    {
        $query->withoutGlobalScope(self::SCOPE_LIVE)->where($query->getModel()->qualifyColumn('shadow'), true);
    }

    /** The upstream alert this one is grouped under. */
    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_event_id');
    }

    /** Alerts grouped under this one. */
    public function grouped(): HasMany
    {
        return $this->hasMany(self::class, 'root_event_id');
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(AlertPolicy::class, 'alert_policy_id');
    }

    /** Who acknowledged it (soft ref - no FK, users may be pruned). */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}

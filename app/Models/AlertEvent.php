<?php

namespace App\Models;

use App\Events\AlertStateChanged;
use App\Support\LiveBroadcast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A fired alert. One open event per `dedupe_key` provides dedupe.
 * Lifecycle: `pending` ->
 * `firing` (notified) -> `resolved` (condition cleared). Instant policies skip `pending`.
 */
class AlertEvent extends Model
{
    protected $fillable = ['alert_policy_id', 'dedupe_key', 'status', 'message', 'delivered', 'breach_started_at', 'fired_at', 'recovery_started_at', 'resolved_at', 'acknowledged_at', 'acknowledged_by', 'alert_suppression_id', 'released_at'];

    protected $casts = [
        'delivered' => 'boolean',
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
        $condition = $this->policy()->value('condition');
        LiveBroadcast::send(new AlertStateChanged($this, $state, $condition instanceof \BackedEnum ? $condition->value : $condition));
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

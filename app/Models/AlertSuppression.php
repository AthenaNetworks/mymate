<?php

namespace App\Models;

use App\Enums\AlertCondition;
use App\Support\AlertSuppressionSettings;
use Database\Factories\AlertSuppressionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * An alert suppressed device: still monitored, but alerts of the chosen types aren't sent until
 * the entry ends. Not the same as a paused device, which isn't monitored at all.
 */
class AlertSuppression extends Model
{
    /** @use HasFactory<AlertSuppressionFactory> */
    use HasFactory;

    public const EXPIRED = 'expired';

    public const STOPPED = 'stopped';

    public const PAUSED = 'paused';

    /** Suppressing flapping devices was switched off. */
    public const SWITCHED_OFF = 'switched_off';

    /** What added an entry. */
    public const MANUAL = 'manual';

    public const FLAPPING = 'flapping';

    protected $fillable = [
        'device_id', 'reason', 'source', 'conditions', 'outage_alert', 'starts_at', 'expires_at',
        'ended_at', 'end_reason', 'settled_at', 'created_by', 'ended_by',
        'last_drop_at', 'policy_ids',
    ];

    protected $casts = [
        'conditions' => 'array',
        'outage_alert' => 'boolean',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'ended_at' => 'datetime',
        'settled_at' => 'datetime',
        'last_drop_at' => 'datetime',
        'policy_ids' => 'array',
    ];

    /** Entries in effect right now. One past its time counts as over even before it's been closed. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where('expires_at', '>', now());
    }

    /** Close entries whose time is up, as of the moment it was up. */
    public static function closeExpired(): void
    {
        static::query()->whereNull('ended_at')->where('expires_at', '<=', now())
            ->update(['ended_at' => DB::raw('expires_at'), 'end_reason' => self::EXPIRED]);
    }

    /** Added because the device was flapping, and not taken over by an admin since. */
    public function isFlapping(): bool
    {
        return $this->source === self::FLAPPING;
    }

    /** @param  list<string>  $defaults  the default list, for an entry that has none of its own */
    public function holds(AlertCondition $condition, array $defaults): bool
    {
        return in_array($condition->value, $this->conditions ?? $defaults, true);
    }

    /** Whether alerts of one type are being held for a device right now. */
    public static function holding(int $deviceId, AlertCondition $condition): bool
    {
        $entry = static::query()->active()->where('device_id', $deviceId)->first();

        return $entry !== null && $entry->holds($condition, app(AlertSuppressionSettings::class)->conditions());
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** Alerts raised while it was in effect, sent later or not. */
    public function events(): HasMany
    {
        return $this->hasMany(AlertEvent::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }
}

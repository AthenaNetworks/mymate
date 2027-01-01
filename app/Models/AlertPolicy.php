<?php

namespace App\Models;

use App\Casts\TargetScope;
use App\Enums\AlertCondition;
use App\Support\DeviceScope;
use Database\Factories\AlertPolicyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An alert policy: fire on a `condition` (with optional `params`)
 * and deliver via the attached transports.
 */
class AlertPolicy extends Model
{
    /** @use HasFactory<AlertPolicyFactory> */
    use HasFactory;

    protected $fillable = ['name', 'condition', 'params', 'scope', 'overrides_fleet_wide', 'enabled'];

    /**
     * What the scope covers right now (ScopeCoverage), set by the policy list for its rows. Not a
     * column: a plain property, so it's never saved or serialised with the model.
     *
     * @var array{matched: int, total: int, sample: list<string>, device_names: array<int, string>}|null
     */
    public ?array $coverage = null;

    /**
     * Whether this policy takes its devices over from a fleet-wide policy for the same condition,
     * so they don't alert twice (GitHub #32). `overrides_fleet_wide` null = automatic: a scope
     * with include rules does, one that only excludes doesn't; true / false force it. A
     * policy whose scope resolves to every device is fleet-wide itself, and the evaluator never
     * lets it claim anything whatever this says.
     */
    public function claimsDevices(): bool
    {
        return $this->overrides_fleet_wide ?? DeviceScope::hasIncludeRules($this->scope);
    }

    protected $casts = [
        'condition' => AlertCondition::class,
        'params' => 'array',
        'scope' => TargetScope::class, // targeting bag; null = all devices
        'overrides_fleet_wide' => 'boolean', // null = automatic (see claimsDevices())
        'enabled' => 'boolean',
    ];

    public function transports(): BelongsToMany
    {
        return $this->belongsToMany(AlertTransport::class, 'alert_policy_transport');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AlertEvent::class);
    }
}

<?php

namespace App\Models;

use App\Enums\MessageFormat;
use App\Enums\TransportType;
use Database\Factories\AlertTransportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A delivery channel for alerts. `config` (email address / webhook
 * URL) is encrypted at rest and `$hidden`, so it's never serialised to the API.
 * An Email, Teams or Discord transport may also have a `format` and a template (see the 2026_12_21 migration);
 * `message_options` is not secret.
 */
class AlertTransport extends Model
{
    /** @use HasFactory<AlertTransportFactory> */
    use HasFactory;

    protected $fillable = ['name', 'type', 'format', 'alert_template_id', 'message_options', 'config', 'enabled'];

    protected $casts = [
        'type' => TransportType::class,
        'format' => MessageFormat::class,
        'message_options' => 'array',
        'config' => 'encrypted:array',
        'enabled' => 'boolean',
    ];

    protected $hidden = ['config'];

    /** Whether it writes alerts with a template (otherwise it sends the one-line message). */
    public function isFormatted(): bool
    {
        return in_array($this->format, MessageFormat::for($this->type), true);
    }

    /**
     * Whether it gets a message each time more devices come back after an outage. Not a text message
     * (one per outage is enough), nor what programs read: they pair one recovery with one alert.
     */
    public function getsRecoveryUpdates(): bool
    {
        return match ($this->type) {
            TransportType::Email => $this->format !== MessageFormat::Short,
            TransportType::Teams, TransportType::Discord, TransportType::Telegram => true,
            default => false,
        };
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(AlertTemplate::class, 'alert_template_id');
    }

    public function policies(): BelongsToMany
    {
        return $this->belongsToMany(AlertPolicy::class, 'alert_policy_transport');
    }
}

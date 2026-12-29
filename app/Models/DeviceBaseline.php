<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A device's usual latency and loss over the last few days, rebuilt nightly by
 * App\Actions\Baselines\BuildBaselines.
 *
 * @property int $device_id
 * @property float $rtt_p10
 * @property float $rtt_p50
 * @property float $rtt_p90
 * @property float $floor_p50
 * @property float $floor_p95
 * @property float $floor_mad
 * @property float $loss_pct
 */
class DeviceBaseline extends Model
{
    protected $primaryKey = 'device_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'window_from' => 'datetime',
            'window_to' => 'datetime',
            'computed_at' => 'datetime',
            'samples' => 'integer',
            'down_samples' => 'integer',
            'windows' => 'integer',
            'rtt_p10' => 'float',
            'rtt_p50' => 'float',
            'rtt_p90' => 'float',
            'floor_p50' => 'float',
            'floor_p95' => 'float',
            'floor_mad' => 'float',
            'loss_pct' => 'float',
            'jitter_p50' => 'float',
        ];
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}

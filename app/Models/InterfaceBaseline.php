<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A WAN port's usual speed and daily traffic peak, rebuilt nightly by
 * App\Actions\Baselines\BuildBaselines.
 *
 * @property int $interface_id
 * @property int $device_id
 * @property int|null $speed_mbps
 * @property int $days
 * @property float $peak_bps_p50
 * @property float $peak_bps_max
 */
class InterfaceBaseline extends Model
{
    protected $primaryKey = 'interface_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'computed_at' => 'datetime',
            'speed_mbps' => 'integer',
            'days' => 'integer',
            'peak_bps_p50' => 'float',
            'peak_bps_max' => 'float',
        ];
    }

    /** @return BelongsTo<NetworkInterface, $this> */
    public function networkInterface(): BelongsTo
    {
        return $this->belongsTo(NetworkInterface::class, 'interface_id');
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}

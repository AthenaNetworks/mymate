<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A negotiated speed a port moved to, written by App\Actions\Polling\RecordSpeedChange. A null
 * old speed marks the first speed seen for the port rather than a change.
 *
 * @property int $id
 * @property int $interface_id
 * @property int $device_id
 * @property int|null $old_speed_mbps
 * @property int $new_speed_mbps
 * @property Carbon $changed_at
 */
class InterfaceSpeedChange extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'old_speed_mbps' => 'integer',
            'new_speed_mbps' => 'integer',
            'changed_at' => 'datetime',
        ];
    }

    /** A real change, as opposed to the first speed seen for the port. */
    public function isChange(): bool
    {
        return $this->old_speed_mbps !== null;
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

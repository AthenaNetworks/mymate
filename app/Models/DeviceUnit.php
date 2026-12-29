<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One box of a device that is several: a firewall of an HA pair, or a chassis of a switch. */
class DeviceUnit extends Model
{
    protected $guarded = [];

    protected $casts = [
        'synced' => 'boolean',
        'ready' => 'boolean',
        'seen_at' => 'datetime',
        'down_since' => 'datetime',
        'ready_changed_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function ports(): HasMany
    {
        return $this->hasMany(DeviceUnitPort::class)->orderBy('if_index');
    }
}

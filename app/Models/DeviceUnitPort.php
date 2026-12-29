<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A port as one unit has it. The device's own port list only shows the active unit's. */
class DeviceUnitPort extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['is_link' => 'boolean', 'up' => 'boolean', 'seen_up_at' => 'datetime'];
}

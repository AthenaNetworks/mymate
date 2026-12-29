<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A device's active unit changed. */
class DeviceFailover extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['at' => 'datetime'];
}

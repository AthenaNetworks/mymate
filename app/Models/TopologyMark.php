<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A device settled by hand on the Topologies page. See App\Actions\Topology\SettleTopology. */
class TopologyMark extends Model
{
    public $timestamps = false;

    protected $fillable = ['device_id', 'kind', 'note', 'place', 'snapshot', 'user_id', 'marked_at'];

    protected $casts = ['place' => 'array', 'snapshot' => 'array', 'marked_at' => 'datetime'];
}

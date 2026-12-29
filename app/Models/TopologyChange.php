<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What accepting a finding on the Topologies page changed for one device. Each entry of `changes` is
 * as the check offered it (see TopologyCheck::changes()), with the link's row before and after, or
 * the parent's id.
 */
class TopologyChange extends Model
{
    protected $fillable = ['batch', 'device_id', 'user_id', 'changes', 'undone_at', 'undone_by'];

    protected $casts = ['changes' => 'array', 'undone_at' => 'datetime'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }
}

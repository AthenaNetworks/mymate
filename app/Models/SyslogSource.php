<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One IP address that has sent us syslog (FR-41). `device_id` is the operator's manual
 * assignment; without one, messages from this IP go to the device whose management IP it is.
 *
 * @property int $id
 * @property string $source_ip
 * @property int|null $device_id
 * @property string|null $last_hostname
 * @property int $message_count
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_seen_at
 */
class SyslogSource extends Model
{
    use HasFactory;

    protected $fillable = ['source_ip', 'device_id', 'last_hostname', 'message_count', 'first_seen_at', 'last_seen_at'];

    protected $casts = [
        'device_id' => 'integer',
        'message_count' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}

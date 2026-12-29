<?php

namespace App\Models;

use App\Actions\Polling\RecordSpeedChange;
use Database\Factories\NetworkInterfaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NetworkInterface extends Model
{
    /** @use HasFactory<NetworkInterfaceFactory> */
    use HasFactory;

    // The class cannot be named "Interface" (reserved PHP word); pin the table explicitly.
    protected $table = 'interfaces';

    protected $fillable = [
        'device_id', 'if_index', 'name', 'description', 'speed_mbps', 'oper_status',
        'last_in', 'last_out', 'last_ts', 'last_counter32', 'util_in', 'util_out', 'bps_in', 'bps_out',
        'optical_rx_dbm', 'optical_tx_dbm', 'optical_at',
        'pkts_in', 'pkts_out', 'errors_in', 'errors_out', 'discards_in', 'discards_out', 'port_counters',
        'is_aggregate', 'members_complete', 'aggregate_interface_id', 'trunk_seen_up_at', 'expected_members',
    ];

    protected $casts = [
        'if_index' => 'integer',
        'speed_mbps' => 'integer',
        'last_in' => 'integer',
        'last_out' => 'integer',
        'last_ts' => 'datetime',
        'last_counter32' => 'boolean',
        'util_in' => 'float',
        'util_out' => 'float',
        'bps_in' => 'integer',
        'bps_out' => 'integer',
        'optical_rx_dbm' => 'float',
        'optical_tx_dbm' => 'float',
        'optical_at' => 'datetime',
        // latest port rates, per second (see App\Services\Polling\PortStats)
        'pkts_in' => 'float',
        'pkts_out' => 'float',
        'errors_in' => 'float',
        'errors_out' => 'float',
        'discards_in' => 'float',
        'discards_out' => 'float',
        // raw counters from the last read, {"ts": unix, "c": {name: value}}
        'port_counters' => 'array',
        // trunks (see App\Actions\Polling\RecordTrunkMembers)
        'is_aggregate' => 'boolean',
        'members_complete' => 'boolean',
        'aggregate_interface_id' => 'integer',
        'trunk_seen_up_at' => 'datetime',
        'expected_members' => 'integer',
    ];

    /**
     * Port speed history: hooked on the model so discovery, agent results and imports are all
     * covered. Only a save that touches speed_mbps costs a query.
     */
    protected static function booted(): void
    {
        static::created(function (NetworkInterface $interface): void {
            app(RecordSpeedChange::class)($interface);
        });
        static::updated(function (NetworkInterface $interface): void {
            if ($interface->wasChanged('speed_mbps')) {
                app(RecordSpeedChange::class)($interface);
            }
        });
    }

    /** A trunk's member ports. */
    public function members(): HasMany
    {
        return $this->hasMany(self::class, 'aggregate_interface_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** @return HasMany<InterfaceSpeedChange, $this> */
    public function speedChanges(): HasMany
    {
        return $this->hasMany(InterfaceSpeedChange::class, 'interface_id');
    }
}

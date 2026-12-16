<?php

namespace App\Http\Resources;

use App\Models\Subnet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Subnet */
class SubnetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cidr' => $this->cidr,
            'label' => $this->label,
            'enabled' => $this->enabled,
            'scan_interval_s' => $this->scan_interval_s,
            'agent_id' => $this->agent_id,
            'map_id' => $this->map_id, // devices added from here go on this map (null = the default map)
            'placement' => $this->placement,
            'placement_fill' => $this->placement_fill, // gaps = fill the outer column/row; new = start another
            'queue_ping_only' => $this->queue_ping_only, // hosts matching no credential are queued as ping-only
            'last_scanned_at' => $this->last_scanned_at,
            // A sweep is running right now. Guarded by age so a worker killed mid-sweep (which
            // couldn't clear the flag) doesn't leave it "scanning" forever - well past any real
            // sweep, which is bounded by the probe budget + a 300s overlap lock.
            'scanning' => $this->scanning_since !== null && $this->scanning_since->diffInSeconds(now()) < 300,
            // Live sweep progress (agent scans stream it); null when not scanning / no counts yet.
            'scan_total' => $this->scan_total,
            'scan_swept' => $this->scan_swept,
            'scan_found' => $this->scan_found,
        ];
    }
}

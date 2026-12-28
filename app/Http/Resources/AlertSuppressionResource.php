<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AlertSuppressionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'device_id' => $this->device_id,
            'device_name' => $this->device?->name,
            'device_ip' => $this->device?->mgmt_ip,
            'device_status' => $this->device?->status->value,
            'reason' => $this->reason,
            'source' => $this->source,
            'conditions' => $this->conditions, // null = the default list
            'outage_alert' => $this->outage_alert,
            'starts_at' => $this->starts_at,
            'expires_at' => $this->expires_at,
            // Past its time counts as ended, even in the seconds before the evaluator closes it.
            'ended_at' => $this->ended_at ?? ($this->expires_at <= now() ? $this->expires_at : null),
            'end_reason' => $this->end_reason ?? ($this->expires_at <= now() ? 'expired' : null),
            'created_by_name' => $this->creator?->name,
            'ended_by_name' => $this->ender?->name,
            'held_count' => (int) $this->held_count,
        ];
    }
}

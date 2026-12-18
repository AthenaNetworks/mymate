<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AlertEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'policy_id' => $this->alert_policy_id,
            'policy_name' => $this->policy?->name,
            'condition' => $this->policy?->condition?->value,
            'status' => $this->status,
            // The device an alert is about, from its key ("device:{id}:..."); null for agents, probes...
            'device_id' => preg_match('/^device:(\d+)(?::|$)/', (string) $this->dedupe_key, $m) ? (int) $m[1] : null,
            'message' => $this->message,
            'cause' => $this->cause,
            'evidence' => $this->evidence,
            'root_event_id' => $this->root_event_id,
            'shadow' => (bool) $this->shadow,
            'delivered' => $this->delivered,
            'breach_started_at' => $this->breach_started_at,
            'fired_at' => $this->fired_at,
            'resolved_at' => $this->resolved_at,
            'acknowledged_at' => $this->acknowledged_at,
            'acknowledged_by_name' => $this->whenLoaded('acknowledgedBy', fn () => $this->acknowledgedBy?->name),
        ];
    }
}

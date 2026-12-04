<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AlertPolicyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'condition' => $this->condition->value,
            'condition_label' => $this->condition->label(),
            'params' => $this->params ?? [],
            'scope' => $this->scope ?? ['type' => 'all'], // targeting
            // Take devices over from a fleet-wide policy: null = automatic, true / false = forced.
            'overrides_fleet_wide' => $this->overrides_fleet_wide,
            'enabled' => $this->enabled,
            // Only on the list: matched devices, a few names, and the names of listed devices.
            'coverage' => $this->when($this->resource->coverage !== null, fn () => [
                'matched' => $this->resource->coverage['matched'],
                'total' => $this->resource->coverage['total'],
                'sample' => $this->resource->coverage['sample'],
                // An object keyed by device id (JSON would turn an empty array into []).
                'device_names' => (object) $this->resource->coverage['device_names'],
            ]),
            // Only on the list: how many of its alerts are firing now.
            'firing_count' => $this->when($this->resource->firing_count !== null, fn () => (int) $this->resource->firing_count),
            'transport_ids' => $this->whenLoaded('transports', fn () => $this->transports->pluck('id')->all()),
        ];
    }
}

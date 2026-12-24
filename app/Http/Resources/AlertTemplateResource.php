<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A message template, with how many transports use it. */
class AlertTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'content' => $this->content,
            'transports_count' => (int) ($this->transports_count ?? $this->transports()->count()),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

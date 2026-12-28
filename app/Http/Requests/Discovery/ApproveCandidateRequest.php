<?php

namespace App\Http\Requests\Discovery;

use App\Support\MapPlacement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add a discovery candidate as a device. Every field is optional: each overrides where the new
 * device goes (map, edge, fill, site), and anything left out comes from the candidate's scan range (then the defaults).
 */
class ApproveCandidateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null; // authenticated operators only
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'map_id' => ['nullable', 'integer', 'exists:maps,id'],
            'placement' => ['nullable', 'string', Rule::in(MapPlacement::EDGES)],
            'placement_fill' => ['nullable', 'string', Rule::in(MapPlacement::FILLS)],
            // A site chosen in the Add dialog: null = no site. Left out = the scan range's site.
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
        ];
    }
}

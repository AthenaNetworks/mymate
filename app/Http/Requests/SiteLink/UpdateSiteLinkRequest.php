<?php

namespace App\Http\Requests\SiteLink;

use App\Models\SiteLink;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Re-bind one end of a site-to-site backhaul, or set its intended role, capacity or media type
 * (GitHub #94). That a bound port is at the right site and not already used by another backhaul
 * is checked by UpdateSiteLink, under a lock, rather than here.
 */
class UpdateSiteLinkRequest extends FormRequest
{
    /** Writes are gated to admins by the global RestrictWritesToAdmins middleware. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'a_interface_id' => ['sometimes', 'nullable', 'integer', 'exists:interfaces,id'],
            'b_interface_id' => ['sometimes', 'nullable', 'integer', 'exists:interfaces,id'],
            'role' => ['sometimes', Rule::in(SiteLink::ROLES)],
            'media_type' => ['sometimes', 'nullable', Rule::in(['fiber', 'wireless', 'other'])],
            'capacity_ab_mbps' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'capacity_ba_mbps' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}

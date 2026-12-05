<?php

namespace App\Http\Requests\Role;

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create or edit a custom role (GitHub #122). Admin-only via the route middleware. On an edit every
 * field is optional so the SPA can send just what changed; permissions, maps and assignments are
 * applied explicitly in the controller, never mass-assigned.
 */
class SaveRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route is behind auth:sanctum + admin
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $role = $this->route('role');
        $sometimes = $role ? ['sometimes'] : [];

        return [
            'name' => [...$sometimes, 'required', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($role?->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(Permissions::keys())],
            'map_scoped' => ['sometimes', 'boolean'],
            'map_ids' => ['sometimes', 'array'],
            'map_ids.*' => ['integer', 'exists:maps,id'],
            'user_ids' => ['sometimes', 'array'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'group_ids' => ['sometimes', 'array'],
            'group_ids.*' => ['integer', 'exists:user_groups,id'],
        ];
    }

    /** Admins already have every permission, so giving one a role would only be misleading. */
    public function after(): array
    {
        return [
            function (Validator $v): void {
                $ids = array_map('intval', (array) $this->input('user_ids', []));
                if ($ids !== [] && User::query()->whereIn('id', $ids)->where('is_admin', true)->exists()) {
                    $v->errors()->add('user_ids', 'Administrators already have every permission and can\'t be given a role.');
                }
            },
        ];
    }
}

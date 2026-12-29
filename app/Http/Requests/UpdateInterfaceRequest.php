<?php

namespace App\Http\Requests;

use App\Models\NetworkInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The settings an operator can make on a port; everything else about it comes from the device. */
class UpdateInterfaceRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['expected_members' => ['present', 'nullable', 'integer', 'min:1']];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var NetworkInterface $interface */
            $interface = $this->route('interface');
            if ($validator->errors()->isNotEmpty() || $this->input('expected_members') === null) {
                return;
            }
            if (! $interface->is_aggregate) {
                $validator->errors()->add('expected_members', 'Only a trunk has expected ports.');
            } elseif ((int) $this->input('expected_members') > ($total = $interface->members()->count())) {
                $validator->errors()->add('expected_members', $total === 0 ? "My Mate doesn't know this trunk's member ports." : "This trunk has {$total} member ports.");
            }
        }];
    }
}

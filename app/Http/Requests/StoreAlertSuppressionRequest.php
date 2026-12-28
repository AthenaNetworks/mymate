<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAlertSuppressionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'device_ids' => ['required', 'array', 'min:1', 'max:'.AlertSuppressionRules::MAX_AT_ONCE],
            'device_ids.*' => ['integer'],
            ...AlertSuppressionRules::rules(creating: true),
        ];
    }
}

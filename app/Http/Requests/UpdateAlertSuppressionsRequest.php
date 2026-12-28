<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAlertSuppressionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.AlertSuppressionRules::MAX_AT_ONCE],
            'ids.*' => ['integer'],
            ...AlertSuppressionRules::rules(creating: false),
        ];
    }
}

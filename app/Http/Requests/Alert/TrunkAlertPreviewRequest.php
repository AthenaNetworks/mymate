<?php

namespace App\Http\Requests\Alert;

use App\Http\Requests\ScopeRules;
use Illuminate\Foundation\Http\FormRequest;

/** The parts of a policy that decide which trunks it watches. */
class TrunkAlertPreviewRequest extends FormRequest
{
    use ValidatesInterfaceTargeting;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['params' => ['nullable', 'array'], ...$this->interfaceTargetingRules(), ...ScopeRules::rules()];
    }
}

<?php

namespace App\Http\Requests\Syslog;

use App\Http\Requests\Alert\ValidatesSyslogRule;
use Illuminate\Foundation\Http\FormRequest;

/** A syslog alert rule to try against recent messages (FR-42, the policy form's Test pattern). */
class TestSyslogRuleRequest extends FormRequest
{
    use ValidatesSyslogRule;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->syslogRuleRules('', patternRequired: true);
    }
}

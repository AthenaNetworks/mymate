<?php

namespace App\Http\Requests\Alert;

use App\Services\Syslog\SyslogRule;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Rules for a syslog alert rule's params (FR-42), shared by the alert policy requests and the
 * Test pattern endpoint. See App\Services\Syslog\SyslogRule for what each one means.
 */
trait ValidatesSyslogRule
{
    /**
     * @param  string  $prefix  where the params sit in the request ("params." for a policy)
     * @return array<string, mixed>
     */
    protected function syslogRuleRules(string $prefix = 'params.', bool $patternRequired = false): array
    {
        return [
            $prefix.'pattern' => [
                $patternRequired ? 'required' : 'nullable',
                ...($patternRequired ? [] : ['required_if:condition,syslog_match']),
                'string',
                'max:'.SyslogRule::MAX_PATTERN,
                function (string $attribute, mixed $value, Closure $fail) use ($prefix): void {
                    if ($this->input($prefix.'match') === 'regex' && is_string($value) && SyslogRule::compile(trim($value)) === null) {
                        $fail('That regular expression is not valid.');
                    }
                },
            ],
            $prefix.'match' => ['nullable', Rule::in(['text', 'regex'])],
            $prefix.'severity' => ['nullable', 'integer', 'between:0,7'],
            $prefix.'program' => ['nullable', 'string', 'max:100'],
            $prefix.'min_count' => ['nullable', 'integer', 'between:1,10000'],
            $prefix.'quiet_minutes' => ['nullable', 'integer', 'between:1,1440'],
            $prefix.'notify_recovery' => ['nullable', 'boolean'],
        ];
    }
}

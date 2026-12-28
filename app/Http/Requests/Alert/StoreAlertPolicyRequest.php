<?php

namespace App\Http\Requests\Alert;

use App\Enums\AlertCondition;
use App\Http\Requests\ScopeRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAlertPolicyRequest extends FormRequest
{
    use ValidatesInterfaceTargeting;
    use ValidatesSyslogRule;

    public function authorize(): bool
    {
        return $this->user() !== null; // authenticated operators only
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'condition' => ['required', Rule::enum(AlertCondition::class)],
            'params' => ['nullable', 'array'],
            // Threshold: % (util / cpu / mem / loss), °C (temp) or ms (latency). One wide
            // ceiling covers them all - an out-of-range value for a given metric just never fires.
            'params.threshold' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            // Which device metric high_metric watches.
            'params.metric' => ['nullable', Rule::in(['cpu', 'mem', 'temp', 'latency', 'loss'])],
            // Sustained-duration gate, honoured by every condition, in minutes. 0 = instant.
            'params.duration_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            // Dependency-aware suppression for device_down. Default true.
            'params.suppress_dependent' => ['nullable', 'boolean'],
            'params.use_links' => ['nullable', 'boolean'],
            // With suppress_dependent: minutes a held back device gets once its upstream is back. 0 = off.
            'params.recovery_wait_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            // And whether its recovery is followed by updates as the devices behind it come back. Default false.
            'params.recovery_updates' => ['nullable', 'boolean'],
            // Which interfaces interface_down / per-interface low_throughput watch.
            ...$this->interfaceTargetingRules(),
            // optical_power: which power, which side of the line, and the line itself in dBm
            // (negative, so it can't share params.threshold's min:0).
            'params.optical' => ['nullable', Rule::in(['rx', 'tx'])],
            'params.bound' => ['nullable', Rule::in(['below', 'above'])],
            'params.dbm' => ['nullable', 'numeric', 'between:-60,30'],
            // syslog_match (FR-42): the pattern and its filters.
            ...$this->syslogRuleRules(),
            // Targeting - limit the policy to a device subset. null/all = fleet-wide.
            // Targeting, in either scope shape (shared with the other scoped features).
            ...ScopeRules::rules(),
            // Whether a scoped policy takes its devices over from a fleet-wide policy for the
            // same condition (GitHub #32): null = automatic, true / false = always / never.
            'overrides_fleet_wide' => ['nullable', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
            'transport_ids' => ['nullable', 'array'],
            'transport_ids.*' => ['integer', 'exists:alert_transports,id'],
        ];
    }
}

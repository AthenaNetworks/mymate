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
            // Try a policy out: record its alerts as shadow events, deliver nothing.
            'params.shadow' => ['nullable', 'boolean'],
            // connection_health: how far above usual counts (see ConnectionHealth::DEFAULTS).
            'params.latency_margin_ms' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'params.latency_margin_pct' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'params.latency_ratio' => ['nullable', 'numeric', 'min:1', 'max:20'],
            'params.loss_pct' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
            'params.loss_critical_pct' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
            'params.loss_ratio' => ['nullable', 'numeric', 'min:1', 'max:1000'],
            'params.flap_drops' => ['nullable', 'integer', 'min:2', 'max:30'],
            'params.upstream_grace_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            // site_health: restarts that count, and how far slower than the rest of the site (see SiteHealth::DEFAULTS).
            'params.restart_count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'params.restart_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'params.segment_margin_ms' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'params.segment_margin_pct' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            // device_units: what to tell about, and how long both units must be fine before a failover
            // closes (0 = not until the first unit is active again).
            'params.units' => ['nullable', 'array:down,change,standby,link'],
            'params.units.*' => ['boolean'],
            'params.failover_close_minutes' => ['nullable', 'integer', 'min:0', 'max:10080'],
            // Dependency-aware suppression for device_down. Default true.
            'params.suppress_dependent' => ['nullable', 'boolean'],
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

<?php

namespace App\Services\Syslog;

use App\Enums\AlertCondition;
use App\Models\AlertPolicy;

/**
 * Matches received syslog against the enabled syslog alert rules (FR-42). Runs in the receiver
 * after each batch is stored; the result goes to RecordSyslogHits, and the alert evaluator turns
 * the hits into alerts. Nothing here touches alert events or notifications.
 */
class SyslogRuleMatcher
{
    /** Low enough that a catastrophic pattern gives up in milliseconds on an 8 KB line. */
    public const BACKTRACK_LIMIT = 20000;

    /** @var list<SyslogRule> */
    private array $rules = [];

    /** Reload the enabled `syslog_match` policies. Invalid ones are skipped. */
    public function load(): void
    {
        $rules = [];
        $policies = AlertPolicy::where('enabled', true)
            ->where('condition', AlertCondition::SyslogMatch->value)
            ->get(['id', 'condition', 'params']);
        foreach ($policies as $policy) {
            $rule = SyslogRule::fromPolicy($policy);
            if ($rule !== null) {
                $rules[] = $rule;
            }
        }
        $this->rules = $rules;
    }

    /** @param  list<SyslogRule>  $rules */
    public function setRules(array $rules): void
    {
        $this->rules = $rules;
    }

    public function hasRules(): bool
    {
        return $this->rules !== [];
    }

    /**
     * @param  iterable<array{received_at:\DateTimeInterface, source_ip:string, device_id:?int, severity:int, program:?string, message:string}>  $messages
     * @return array<string, array{alert_policy_id:int, subject_key:string, device_id:?int, source_ip:string, first:\DateTimeInterface, last:\DateTimeInterface, count:int, last_message:string, quiet_minutes:int}>
     *                                                                                                                                                                                                               keyed "{policy}|{subject}"
     */
    public function match(iterable $messages): array
    {
        if ($this->rules === []) {
            return [];
        }

        $hits = [];
        $backtrack = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);
        try {
            foreach ($messages as $msg) {
                foreach ($this->rules as $rule) {
                    if (! $rule->matches($msg)) {
                        continue;
                    }
                    $subject = $msg['device_id'] !== null ? 'device:'.$msg['device_id'] : 'sender:'.$msg['source_ip'];
                    $key = $rule->policyId.'|'.$subject;
                    $at = $msg['received_at'];
                    if (! isset($hits[$key])) {
                        $hits[$key] = [
                            'alert_policy_id' => $rule->policyId,
                            'subject_key' => $subject,
                            'device_id' => $msg['device_id'],
                            'source_ip' => $msg['source_ip'],
                            'first' => $at,
                            'last' => $at,
                            'count' => 0,
                            'last_message' => $msg['message'],
                            'quiet_minutes' => $rule->quietMinutes,
                        ];
                    }
                    $hits[$key]['count']++;
                    if ($at >= $hits[$key]['last']) {
                        $hits[$key]['last'] = $at;
                        $hits[$key]['last_message'] = $msg['message'];
                    }
                }
            }
        } finally {
            ini_set('pcre.backtrack_limit', $backtrack === false ? '1000000' : $backtrack);
        }

        return $hits;
    }
}

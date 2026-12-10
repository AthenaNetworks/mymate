<?php

namespace App\Services\Syslog;

use App\Enums\AlertCondition;
use App\Models\AlertPolicy;

/**
 * One syslog alert rule (FR-42): the match part of a `syslog_match` alert policy's params.
 *
 * - pattern: required. With match=text (the default) a case-insensitive "contains"; with
 *   match=regex a PCRE pattern written without delimiters, case-insensitive.
 * - severity: 0-7, the message's severity must be this or worse (a lower number). Default 7, any.
 * - program: optional case-insensitive "contains" on the program / RouterOS topics.
 * - min_count / quiet_minutes: the burst settings, read by the evaluator and the hit recorder.
 *
 * Regexes run under a low PCRE backtrack limit (see SyslogRuleMatcher), so a pathological pattern
 * fails to match instead of stalling the receiver.
 */
final class SyslogRule
{
    public const MAX_PATTERN = 500;

    public const DEFAULT_QUIET_MINUTES = 10;

    private function __construct(
        public readonly int $policyId,
        public readonly string $pattern,
        public readonly ?string $regex,
        public readonly int $severity,
        public readonly ?string $program,
        public readonly int $quietMinutes,
    ) {}

    /** Null when the params don't make a usable rule (no pattern, or a regex that won't compile). */
    public static function fromParams(int $policyId, ?array $params): ?self
    {
        $params ??= [];
        $pattern = trim((string) ($params['pattern'] ?? ''));
        if ($pattern === '') {
            return null;
        }
        $regex = null;
        if (($params['match'] ?? 'text') === 'regex') {
            $regex = self::compile($pattern);
            if ($regex === null) {
                return null;
            }
        }
        $program = trim((string) ($params['program'] ?? ''));

        return new self(
            $policyId,
            $pattern,
            $regex,
            max(0, min(7, (int) ($params['severity'] ?? 7))),
            $program === '' ? null : $program,
            self::quietMinutes($params),
        );
    }

    public static function fromPolicy(AlertPolicy $policy): ?self
    {
        if ($policy->condition !== AlertCondition::SyslogMatch) {
            return null;
        }

        return self::fromParams($policy->id, $policy->params);
    }

    /** @param  array<string, mixed>|null  $params */
    public static function quietMinutes(?array $params): int
    {
        return max(1, min(1440, (int) ($params['quiet_minutes'] ?? self::DEFAULT_QUIET_MINUTES)));
    }

    /** @param  array<string, mixed>|null  $params */
    public static function minCount(?array $params): int
    {
        return max(1, min(10000, (int) ($params['min_count'] ?? 1)));
    }

    /**
     * The operator's pattern as a delimited, case-insensitive PCRE, or null if it doesn't compile.
     * `~` is the delimiter; any unescaped `~` in the pattern is escaped so it can't end it early.
     */
    public static function compile(string $pattern): ?string
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_PATTERN) {
            return null;
        }
        $escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $pattern);
        $regex = '~'.$escaped.'~iu';

        return @preg_match($regex, '') === false ? null : $regex;
    }

    /** @param  array{severity:int, program:?string, message:string}  $msg */
    public function matches(array $msg): bool
    {
        if ($msg['severity'] > $this->severity) {
            return false;
        }
        if ($this->program !== null && ($msg['program'] === null || stripos($msg['program'], $this->program) === false)) {
            return false;
        }
        if ($this->regex !== null) {
            return preg_match($this->regex, $msg['message']) === 1; // false (limit hit) = no match
        }

        return stripos($msg['message'], $this->pattern) !== false;
    }
}

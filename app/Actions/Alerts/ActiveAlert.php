<?php

namespace App\Actions\Alerts;

/**
 * One active condition with more than a message: the numbers behind it (stored as the event's
 * `evidence`, for the alert detail and its small graphs) and the likely cause. Conditions that
 * only have a message keep returning a plain string; EvaluateAlerts accepts either.
 */
final class ActiveAlert
{
    /** @param  array<string, mixed>  $evidence */
    public function __construct(
        public readonly string $message,
        public readonly array $evidence = [],
        public readonly ?string $cause = null,
    ) {}

    /** @return array{0: string, 1: array<string, mixed>|null, 2: string|null} message, evidence, cause */
    public static function split(string|self $active): array
    {
        return is_string($active)
            ? [$active, null, null]
            : [$active->message, $active->evidence === [] ? null : $active->evidence, $active->cause];
    }
}

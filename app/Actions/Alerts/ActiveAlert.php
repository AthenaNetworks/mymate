<?php

namespace App\Actions\Alerts;

/**
 * One active condition with more than a message: the numbers behind it (stored as the event's
 * `evidence`, for the alert detail and its small graphs), the likely cause, and for an alert that
 * belongs to a bigger one upstream, the dedupe key of that root alert. Conditions that only have a
 * message keep returning a plain string; EvaluateAlerts accepts either.
 */
final class ActiveAlert
{
    /**
     * @param  array<string, mixed>  $evidence
     * @param  string|null  $rootKey  dedupe key of the alert this one is grouped under (same policy, active this pass)
     * @param  int  $holdMinutes  the least it must hold before it fires alone, whatever the policy's own hold: time
     *                            for an upstream alert to show up and take it in
     */
    public function __construct(
        public readonly string $message,
        public readonly array $evidence = [],
        public readonly ?string $cause = null,
        public readonly ?string $rootKey = null,
        public readonly int $holdMinutes = 0,
    ) {}

    public static function from(string|self $active): self
    {
        return is_string($active) ? new self($active) : $active;
    }

    /** @return array<string, mixed>|null the evidence column's value */
    public function evidenceOrNull(): ?array
    {
        return $this->evidence === [] ? null : $this->evidence;
    }

    /** @param  array<string, mixed>  $changes */
    public function with(array $changes): self
    {
        return new self(
            $changes['message'] ?? $this->message,
            $changes['evidence'] ?? $this->evidence,
            array_key_exists('cause', $changes) ? $changes['cause'] : $this->cause,
            array_key_exists('rootKey', $changes) ? $changes['rootKey'] : $this->rootKey,
            $changes['holdMinutes'] ?? $this->holdMinutes,
        );
    }
}

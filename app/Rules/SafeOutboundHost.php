<?php

namespace App\Rules;

use App\Support\OutboundHostGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects a bare host that resolves to loopback/link-local/reserved - or doesn't resolve at
 * all, which gets a message of its own: nothing can be said about where such a name leads.
 */
class SafeOutboundHost implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return; // let required/string rules handle emptiness
        }

        $target = OutboundHostGuard::inspect($value);
        if ($target->isUnresolved()) {
            $fail('The :attribute name could not be resolved. Check the name, or try again if DNS was unavailable.');
        } elseif (! $target->isSafe()) {
            $fail('The :attribute must be a host name or IP address, and not a loopback, link-local, or reserved one.');
        }
    }
}

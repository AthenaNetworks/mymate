<?php

namespace App\Rules;

use App\Support\OutboundHostGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects a URL whose host resolves to loopback/link-local/reserved - or doesn't resolve at
 * all, which gets a message of its own: nothing can be said about where such a name leads.
 */
class SafeOutboundUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return; // let required/url rules handle emptiness
        }

        $target = OutboundHostGuard::inspectUrl($value);
        if ($target->isUnresolved()) {
            $fail('The :attribute host name could not be resolved. Check the name, or try again if DNS was unavailable.');
        } elseif (! $target->isSafe()) {
            $fail('The :attribute must not point at a loopback, link-local, or reserved address.');
        }
    }
}

<?php

namespace App\Support;

/**
 * What {@see OutboundHostGuard} made of a destination. One of three things:
 *
 *  - safe: every address it leads to may be contacted;
 *  - blocked: it leads to (or is) an address that may not be, or isn't a host at all;
 *  - unresolved: the name gave no address just now. That says nothing about where it leads,
 *    so it is not safe to send to - but it is a lookup failure, not a bad destination, and a
 *    caller should say so and try again later rather than write the configuration off.
 */
final class OutboundTarget
{
    private const SAFE = 'safe';

    private const BLOCKED = 'blocked';

    private const UNRESOLVED = 'unresolved';

    /** @param list<string> $pins curl "host:port:address[,address]" entries for the checked addresses */
    private function __construct(private readonly string $verdict, private readonly array $pins = []) {}

    /** @param list<string> $pins */
    public static function safe(array $pins = []): self
    {
        return new self(self::SAFE, $pins);
    }

    public static function blocked(): self
    {
        return new self(self::BLOCKED);
    }

    public static function unresolved(): self
    {
        return new self(self::UNRESOLVED);
    }

    public function isSafe(): bool
    {
        return $this->verdict === self::SAFE;
    }

    public function isBlocked(): bool
    {
        return $this->verdict === self::BLOCKED;
    }

    public function isUnresolved(): bool
    {
        return $this->verdict === self::UNRESOLVED;
    }

    /**
     * HTTP client options (`Http::withOptions()`) that make curl connect to the addresses that
     * were checked instead of resolving the name again. Without them a name whose answer
     * changes between the two lookups (DNS rebinding) is checked on one address and contacted
     * on another. Empty when there is nothing to pin: the host is an address already, no port
     * is known (a bare mail host), the target isn't safe, or PHP has no curl extension.
     *
     * @return array<string, mixed>
     */
    public function pinned(): array
    {
        if ($this->pins === [] || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }

        return ['curl' => [CURLOPT_RESOLVE => $this->pins]];
    }
}

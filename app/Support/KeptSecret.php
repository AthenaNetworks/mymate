<?php

namespace App\Support;

/**
 * A write-only secret is kept when its field is left blank - which is only safe while it
 * would still go to the same place. Without this check anyone holding an admin session (a
 * hijacked one included) could repoint an integration at a host of their own and have the
 * server deliver a secret they never knew: the Rusted or CMR token, the NOCgenie token, the
 * SMTP password, the SSO client secret. So when what identifies the destination changes, the
 * secret has to be entered again in the same request; it is never silently cleared or sent.
 */
class KeptSecret
{
    /**
     * Would this save carry a kept secret over to a different destination? True when there is
     * one on file, the request neither replaces nor clears it, and the destination differs.
     *
     * @param  mixed  $replacement  the secret's field as validated - null (or absent) means "keep"
     * @param  string|array<int|string, scalar|null>  $from  what identifies the destination now
     * @param  string|array<int|string, scalar|null>  $to  the same, as it would be after this save
     */
    public static function wouldMove(bool $onFile, mixed $replacement, string|array $from, string|array $to): bool
    {
        return $onFile && $replacement === null && self::key($from) !== self::key($to);
    }

    /**
     * Where requests to a URL go: its scheme, host and port, with the scheme's usual port
     * filled in. Another path on the same server is the same destination; http and https are
     * not. '' when the value isn't an absolute URL.
     */
    public static function origin(?string $url): string
    {
        $parts = parse_url(trim((string) $url));
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => 0,
        };

        return $scheme.'://'.self::host($parts['host']).':'.$port;
    }

    /** A host name as compared here: case and a trailing dot don't make it a different host. */
    public static function host(?string $host): string
    {
        return strtolower(rtrim(trim((string) $host), '.'));
    }

    /** The validation message for the secret's field, e.g. message('API token', 'the address stays the same'). */
    public static function message(string $secret, string $while): string
    {
        return "Enter the {$secret} again: the stored one is only kept while {$while}.";
    }

    /** @param string|array<int|string, scalar|null> $destination */
    private static function key(string|array $destination): string
    {
        return implode("\n", array_map(static fn ($part): string => trim((string) $part), (array) $destination));
    }
}

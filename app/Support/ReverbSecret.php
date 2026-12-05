<?php

namespace App\Support;

/**
 * The secret Reverb and the broadcaster share. It signs every private-channel subscription
 * (`/broadcasting/auth`) and every event the server publishes, so whoever knows it can subscribe
 * to the live fleet feed without a login, or push their own events to every open console.
 *
 * `.env.example` used to ship a fixed value, and an install made by copying that file kept it:
 * a "secret" anyone can read in the repository. So the configured value is only used when it is a
 * real one. An empty value or a shipped placeholder is replaced by a secret derived from APP_KEY,
 * which every install generates for itself and every process of an install already shares.
 *
 * config/reverb.php (what the Reverb server verifies against) and config/broadcasting.php (what
 * the web tier, the queue workers and the loop sign with) both call this with the same two
 * environment values, so the two sides can't drift apart.
 */
class ReverbSecret
{
    /**
     * Values that have shipped in this repository and are therefore public: `.env.example`'s
     * old default, and the `change-me` of older docker-compose.yml files.
     */
    public const PLACEHOLDERS = ['local-reverb-secret', 'change-me'];

    /** One per process, for an install with no APP_KEY to derive from. See effective(). */
    private static ?string $unguessable = null;

    /** The secret to actually use, given REVERB_APP_SECRET and APP_KEY as set in the environment. */
    public static function effective(?string $configured, ?string $appKey): string
    {
        if ($configured !== null && $configured !== '' && ! in_array($configured, self::PLACEHOLDERS, true)) {
            return $configured;
        }

        if ($appKey === null || $appKey === '') {
            // No APP_KEY (a fresh checkout before `key:generate`) means nothing private to derive
            // from. Config still has to load, or artisan couldn't even generate the key, so hand
            // out a random secret instead: nobody can sign with it, and that includes our own
            // other processes, so live updates stay off until APP_KEY is set. Never the placeholder.
            return self::$unguessable ??= bin2hex(random_bytes(32));
        }

        return hash_hmac('sha256', 'reverb-app-secret', $appKey);
    }
}

<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The "this session has passed the second factor" mark that EnsurePasskeyVerified looks for.
 *
 * It records WHO passed it, not just that someone did: a session keeps its contents when another
 * account signs in over the top of it (signing in only swaps the user and the session id), so a
 * plain yes/no flag set by one operator would carry over to the next one and wave them through
 * without their passkey. Tying the mark to the user id means it only ever counts for the account
 * that earned it.
 */
class PasskeySession
{
    private const KEY = 'passkey_verified_user';

    /** Session entries a second-factor ceremony leaves behind; none may outlive a change of user. */
    private const CEREMONY_KEYS = [
        self::KEY,
        'passkey_verified', // the pre-user-bound flag, in case an older session still carries it
        'passkey.registration_options',
        'passkey.verification_options',
        'auth.password_confirmed_at',
    ];

    /** The signed-in operator has completed the second factor in this session. */
    public static function mark(Request $request): void
    {
        $user = $request->user();
        if ($user === null || ! $request->hasSession()) {
            return;
        }

        $request->session()->put(self::KEY, $user->getAuthIdentifier());
    }

    /** Has the operator this request is signed in as completed the second factor this session? */
    public static function verified(Request $request): bool
    {
        $user = $request->user();
        if ($user === null || ! $request->hasSession()) {
            return false;
        }

        $marked = $request->session()->get(self::KEY);

        return $marked !== null && (string) $marked === (string) $user->getAuthIdentifier();
    }

    /** Drop every trace of an earlier ceremony. Called whenever the session changes hands. */
    public static function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::CEREMONY_KEYS);
        }
    }

    /**
     * Session contents that make `$userId` count as verified - for tests, which can't run a real
     * WebAuthn ceremony.
     *
     * @return array<string, int|string>
     */
    public static function sessionFor(int|string $userId): array
    {
        return [self::KEY => $userId];
    }
}

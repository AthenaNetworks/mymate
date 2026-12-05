<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Models\User;
use App\Support\AuthSettings;
use App\Support\EngineLog;
use App\Support\PasskeyRecovery;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sanctum SPA (session/cookie) authentication. The same-origin React app
 * fetches `/sanctum/csrf-cookie`, then POSTs `/api/login`; the session cookie that
 * results authenticates the rest of `/api` and the private `map` channel.
 */
class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->only('email', 'password');

        // No password login for an account without one (created by SSO - it signs in with SSO), nor
        // for a disabled account. Same generic failure as a wrong password: nothing to enumerate.
        $account = User::where('email', $credentials['email'])->first();
        if ($account !== null && (! $account->hasPassword() || $account->disabled_at !== null)) {
            // Spend the same bcrypt time a wrong password would, so the refusal can't be told
            // apart by timing (which would reveal SSO-only and disabled accounts).
            $account->hasPassword()
                ? Hash::check((string) $credentials['password'], (string) $account->password)
                : Hash::make((string) $credentials['password']);
            EngineLog::warning('auth: password login refused', [
                'user_id' => $account->id,
                'reason' => $account->disabled_at !== null ? 'disabled' : 'no_password',
                'ip' => $request->ip(),
            ]);
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            EngineLog::warning('auth: failed login', ['email' => $request->input('email'), 'ip' => $request->ip()]);

            // No "user not found" leak - generic message on the email field.
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        $request->session()->regenerate(); // prevent session fixation

        return response()->json($this->me($request));
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /** The current operator (drives the SPA auth guard + top-bar identity). */
    public function user(Request $request): JsonResponse
    {
        return response()->json($this->me($request));
    }

    /** Self-service password change - `current_password:web` already verified it. */
    public function updatePassword(UpdatePasswordRequest $request): Response
    {
        $user = $request->user();
        $user->update(['password' => $request->validated('password')]); // 'hashed' cast hashes it

        EngineLog::warning('auth: password changed', ['user_id' => $user->id, 'ip' => $request->ip()]);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function me(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'is_admin' => $user->isAdmin(),
            // SSO-linked, and whether there's a password to change (SSO-created accounts have none).
            'sso' => $user->usesSso(),
            'has_password' => $user->hasPassword(),
            'restricted' => $user->isRestricted(), // GitHub #28: confined to granted maps
            // Built-in role (the access level) - admin / operator / restricted (GitHub #122).
            'level' => $user->level(),
            // Permissions they hold (App\Support\Permissions keys): their level's plus their roles'.
            'permissions' => $user->permissionKeys(),
            // Where each held write applies: null = every device they can see, else map ids (sub-maps
            // included) - so the UI only offers a drag or an edit the API will take.
            'permission_maps' => (object) collect(Permissions::writeKeys())
                ->filter(fn (string $k) => $user->hasPermission($k))
                ->mapWithKeys(fn (string $k) => [$k => $user->permissionMapIds($k)])->all(),
            'can_view_outages' => $user->hasPermission('outages'),
            // Passkey state drives the SPA's post-login gate (enrol / 2FA challenge / straight in).
            'passkey_required' => app(AuthSettings::class)->passkeyRequired(),
            'has_passkey' => $user->passkeys()->exists(),
            'passkey_exempt' => (bool) $user->passkey_exempt,
            'passkey_stage' => $this->passkeyStage($request),
            // How many one-time recovery codes are left for a lost passkey (0 = none saved).
            'passkey_recovery_codes_left' => app(PasskeyRecovery::class)->remaining($user),
        ];
    }

    /**
     * What the SPA must do about passkeys after a password login:
     *  - verified: token auth, exempt, or already completed the ceremony this session -> into the app.
     *  - challenge: has a passkey but hasn't tapped it yet this session -> 2FA step.
     *  - enrol: passkeys are required and they have none -> forced to set one up.
     *  - none: no passkey and not required -> nothing to do.
     */
    private function passkeyStage(Request $request): string
    {
        $user = $request->user();

        // A real API key (not Sanctum's session TransientToken), an exempt account, or a session
        // that already completed the ceremony - all count as done.
        if ($user->currentAccessToken() instanceof PersonalAccessToken
            || $user->passkey_exempt
            || ($request->hasSession() && $request->session()->get('passkey_verified', false))) {
            return 'verified';
        }
        if ($user->passkeys()->exists()) {
            return 'challenge';
        }
        if (app(AuthSettings::class)->passkeyRequired()) {
            return 'enrol';
        }

        return 'none';
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AuthSettings;
use App\Support\PasskeySession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The passkey enforcement gate (EnsurePasskeyVerified) + the me() stage flags. The WebAuthn
 * ceremony itself needs a real browser, so these fake the "verified" session flag and focus on
 * the policy: who is gated, who isn't (API keys, exempt accounts), and what the SPA is told to do.
 */
class PasskeyGateTest extends TestCase
{
    use RefreshDatabase;

    private function requirePasskeys(): void
    {
        app(AuthSettings::class)->setPasskeyRequired(true);
    }

    public function test_a_session_login_without_a_passkey_is_gated_when_required(): void
    {
        $this->requirePasskeys();
        $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/devices')
            ->assertStatus(423)
            ->assertJsonPath('code', 'passkey_required');
    }

    public function test_an_operator_with_a_passkey_is_gated_for_the_2fa_step(): void
    {
        // No fleet-wide requirement, but this operator has registered a passkey -> opt-in 2FA,
        // so they're gated until they tap it this session. (The "verified" unlock needs a real
        // WebAuthn ceremony + session, exercised in manual HTTPS testing.)
        $user = User::factory()->admin()->create();
        $user->passkeys()->create([
            'name' => 'Yubikey',
            'credential_id' => 'test-credential-1',
            'credential' => ['type' => 'public-key'], // opaque to the gate; it only checks existence
        ]);

        $this->actingAs($user)->getJson('/api/devices')->assertStatus(423);
    }

    /** Look like the SPA, so Sanctum gives API requests a session (the verified mark lives there). */
    private function asTheSpa(): void
    {
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function withPasskey(User $user): void
    {
        $user->passkeys()->create([
            'name' => 'Victim key',
            // A valid base64 (no padding) id - the verify-options action base64-decodes it.
            'credential_id' => rtrim(base64_encode('victim-credential'), '='),
            'credential' => ['type' => 'public-key'],
        ]);
    }

    // --- GitHub #42: a password-only session must not be able to satisfy the gate itself ---------

    public function test_a_password_only_session_cannot_self_enrol_a_passkey_when_one_exists(): void
    {
        // The bypass: an attacker with the victim's password logs in (unverified) and tries to mint
        // their OWN authenticator to get a verified session. The victim already has a passkey, so
        // both register + register-options must be gated - they can only VERIFY the existing one.
        $user = User::factory()->admin()->create();
        $this->withPasskey($user);

        $this->actingAs($user)->postJson('/api/passkeys/register')->assertStatus(423);
        $this->actingAs($user)->postJson('/api/passkeys/register/options')->assertStatus(423);
    }

    public function test_a_password_only_session_cannot_delete_a_passkey(): void
    {
        // The second half of the attack: deleting the victim's credential to lock them out.
        $user = User::factory()->admin()->create();
        $this->withPasskey($user);
        $passkey = $user->passkeys()->first();

        $this->actingAs($user)->deleteJson("/api/passkeys/{$passkey->id}")->assertStatus(423);
    }

    // --- The second factor belongs to the account that passed it, not to the browser session ------

    public function test_a_second_factor_passed_by_one_account_does_not_carry_over_to_the_next_login(): void
    {
        // Someone who knows a victim's password, and has any account of their own, signs in as
        // themselves, passes their own second factor, then signs in as the victim in the same
        // session. Signing in keeps the session's contents, so the victim's passkey must still be
        // asked for.
        $this->asTheSpa();
        $attacker = User::factory()->create(['email' => 'attacker@example.com', 'password' => 'attacker-password-1']);
        $victim = User::factory()->admin()->create(['email' => 'victim@example.com', 'password' => 'victim-password-1']);
        $this->withPasskey($victim);

        $this->postJson('/login', ['email' => 'attacker@example.com', 'password' => 'attacker-password-1'])->assertOk();
        $this->withSession(PasskeySession::sessionFor($attacker->id)); // the attacker's own ceremony
        $this->getJson('/api/user')->assertOk()->assertJsonPath('passkey_stage', 'verified');
        // Each real request starts with a clean auth manager; the test harness reuses one
        // application, so put it back to how a fresh request finds it.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->postJson('/login', ['email' => 'victim@example.com', 'password' => 'victim-password-1'])
            ->assertOk()
            ->assertJsonPath('id', $victim->id)
            ->assertJsonPath('passkey_stage', 'challenge');

        $this->getJson('/api/devices')->assertStatus(423)->assertJsonPath('code', 'passkey_required');
        // Nor can the session mint itself a factor, or remove the victim's.
        $this->postJson('/api/passkeys/register/options')->assertStatus(423);
        $this->deleteJson('/api/passkeys/'.$victim->passkeys()->first()->id)->assertStatus(423);
    }

    public function test_a_verified_mark_only_counts_for_the_operator_who_earned_it(): void
    {
        $this->asTheSpa();
        $other = User::factory()->create();
        $user = User::factory()->admin()->create();
        $this->withPasskey($user);

        $this->actingAs($user)->withSession(PasskeySession::sessionFor($other->id))
            ->getJson('/api/devices')->assertStatus(423);
        // The flag older sessions carried (a bare yes/no, not tied to anyone) no longer counts.
        $this->actingAs($user)->withSession(['passkey_verified' => true])
            ->getJson('/api/devices')->assertStatus(423);

        $this->actingAs($user)->withSession(PasskeySession::sessionFor($user->id))
            ->getJson('/api/devices')->assertOk();
    }

    // --- The live channels sit behind the same gate as the API ----------------------------------

    public function test_a_password_only_session_cannot_authorise_a_live_channel(): void
    {
        $this->asTheSpa();
        $user = User::factory()->admin()->create();
        $this->withPasskey($user);
        $join = ['socket_id' => '1234.5678', 'channel_name' => 'private-map'];

        $this->actingAs($user)->postJson('/broadcasting/auth', $join)
            ->assertStatus(423)->assertJsonPath('code', 'passkey_required');

        // Once the passkey has been tapped the same request is let through to the channel check.
        $this->actingAs($user)->withSession(PasskeySession::sessionFor($user->id))
            ->postJson('/broadcasting/auth', $join)->assertOk();
    }

    public function test_the_live_channels_need_the_passkey_when_it_is_required_fleet_wide(): void
    {
        $this->requirePasskeys();

        $this->actingAs(User::factory()->admin()->create())
            ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-map'])
            ->assertStatus(423);
    }

    public function test_an_operator_without_passkeys_still_joins_the_live_channels(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-map'])
            ->assertOk();
    }

    // --- Only My Mate's own passkey endpoints exist ---------------------------------------------

    public function test_the_passkey_packages_own_routes_are_not_registered(): void
    {
        // laravel/passkeys would add a passkey-only sign-in and its own manage/confirm endpoints,
        // none of them behind the second-factor gate or the operator write restrictions.
        $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all();

        foreach (['passkeys/login', 'passkeys/login/options', 'passkeys/confirm', 'passkeys/confirm/options',
            'user/passkeys', 'user/passkeys/options', 'user/passkeys/{passkey}'] as $uri) {
            $this->assertNotContains($uri, $routes, "the package route {$uri} must not be live");
        }
        // The app's own are still there.
        $this->assertContains('api/passkeys/verify', $routes);
        $this->assertContains('api/passkeys/register', $routes);
    }

    public function test_the_verify_ceremony_stays_reachable_for_a_passkey_holder(): void
    {
        // The legitimate way to become verified must NOT be gated, or a 2FA user could never log in.
        $user = User::factory()->admin()->create();
        $this->withPasskey($user);

        // The gate must let the verification ceremony through - a 423 would strand a 2FA user with
        // no way to become verified. The options controller itself needs a real Sanctum session
        // (WebAuthn is browser-only, per this file's note), which the /api test harness doesn't
        // bind - so we assert only that the gate did NOT block it (anything but 423).
        $status = $this->actingAs($user)->postJson('/api/passkeys/verify/options')->getStatusCode();
        $this->assertNotSame(423, $status, 'the verify ceremony must not be gated');
    }

    public function test_first_enrolment_stays_reachable_when_required_without_a_passkey(): void
    {
        // A mandatory-enrol user with no passkey yet must still reach register/options to enrol.
        $this->requirePasskeys();
        $status = $this->actingAs(User::factory()->admin()->create())
            ->postJson('/api/passkeys/register/options')->getStatusCode();
        $this->assertNotSame(423, $status, 'first enrolment must not be gated');
    }

    public function test_an_exempt_operator_is_never_gated(): void
    {
        $this->requirePasskeys();
        $user = User::factory()->admin()->create();
        $user->forceFill(['passkey_exempt' => true])->save(); // privilege, not mass-assignable

        $this->actingAs($user)->getJson('/api/devices')->assertOk();
    }

    public function test_an_api_key_is_never_gated_even_when_required(): void
    {
        $this->requirePasskeys();
        $user = User::factory()->admin()->create();
        $token = $user->createToken('script')->plainTextToken;

        // A bearer token carries a currentAccessToken, so the gate skips it - scripts keep working.
        $this->withToken($token)->getJson('/api/devices')->assertOk();
    }

    public function test_with_no_requirement_and_no_passkey_it_passes(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/devices')
            ->assertOk();
    }

    public function test_only_an_admin_can_flip_the_requirement(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->putJson('/api/settings/security', ['passkey_required' => true])
            ->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->putJson('/api/settings/security', ['passkey_required' => true])
            ->assertOk()
            ->assertJsonPath('data.passkey_required', true);
    }

    public function test_me_reports_the_enrol_stage_when_required_without_a_passkey(): void
    {
        $this->requirePasskeys();
        // /user is allowlisted so it answers even for a not-yet-verified operator.
        $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('passkey_required', true)
            ->assertJsonPath('has_passkey', false)
            ->assertJsonPath('passkey_stage', 'enrol');
    }

    public function test_security_settings_shows_the_affected_operator_count(): void
    {
        User::factory()->admin()->create();          // no passkey -> affected
        $exempt = User::factory()->create(['is_admin' => false]);
        $exempt->forceFill(['passkey_exempt' => true])->save(); // not affected

        $this->actingAs(User::factory()->admin()->create()) // + this admin = 2 affected
            ->getJson('/api/settings/security')
            ->assertOk()
            ->assertJsonPath('data.affected_operators', 2);
    }
}

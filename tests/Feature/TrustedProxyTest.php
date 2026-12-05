<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * SSL facility: with TLS terminated by a Cloudflare Tunnel or reverse proxy (methods 1 & 2),
 * the request reaches nginx->fpm over http carrying X-Forwarded-Proto: https. Laravel must
 * trust that header so it detects HTTPS (secure cookies, https URL generation).
 *
 * The client ADDRESS (X-Forwarded-For) is held to a stricter rule: it is only believed from a
 * proxy listed in mymate.trusted_proxies, because the sign-in rate limit and the audit log go by it.
 */
class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    /** What the app thinks the client address is, for a request from `$peer` carrying `$headers`. */
    private function clientAddress(string $peer, array $headers = []): string
    {
        Route::get('api/_ip-probe', fn () => ['ip' => request()->ip()]);

        return (string) $this->withServerVariables(['REMOTE_ADDR' => $peer])
            ->getJson('/api/_ip-probe', $headers)->assertOk()->json('ip');
    }

    public function test_a_forwarded_client_address_is_ignored_from_a_peer_that_is_not_a_trusted_proxy(): void
    {
        $this->assertSame('203.0.113.9', $this->clientAddress('203.0.113.9', ['X-Forwarded-For' => '10.9.9.9']));
        // A chain doesn't help either: none of it came from a proxy we know.
        $this->assertSame('203.0.113.9', $this->clientAddress('203.0.113.9', ['X-Forwarded-For' => '10.9.9.9, 127.0.0.1']));
    }

    public function test_a_proxy_on_this_box_is_trusted_by_default(): void
    {
        // cloudflared or a local proxy connects over loopback.
        $this->assertSame('198.51.100.7', $this->clientAddress('127.0.0.1', ['X-Forwarded-For' => '198.51.100.7']));
        $this->assertSame('198.51.100.7', $this->clientAddress('::1', ['X-Forwarded-For' => '198.51.100.7']));
    }

    public function test_a_listed_proxy_is_trusted_by_address_or_range(): void
    {
        config(['mymate.trusted_proxies' => ['127.0.0.1', '10.0.0.5', '172.18.0.0/16']]);

        $this->assertSame('198.51.100.7', $this->clientAddress('10.0.0.5', ['X-Forwarded-For' => '198.51.100.7']));
        $this->assertSame('198.51.100.7', $this->clientAddress('172.18.3.4', ['X-Forwarded-For' => '198.51.100.7']));
        $this->assertSame('10.0.0.6', $this->clientAddress('10.0.0.6', ['X-Forwarded-For' => '198.51.100.7']));
    }

    public function test_a_wildcard_keeps_the_trust_everyone_behaviour_for_installs_that_ask_for_it(): void
    {
        config(['mymate.trusted_proxies' => ['*']]);

        $this->assertSame('198.51.100.7', $this->clientAddress('203.0.113.9', ['X-Forwarded-For' => '198.51.100.7']));
    }

    public function test_an_empty_list_trusts_no_one(): void
    {
        config(['mymate.trusted_proxies' => []]);

        $this->assertSame('127.0.0.1', $this->clientAddress('127.0.0.1', ['X-Forwarded-For' => '198.51.100.7']));
    }

    public function test_the_sign_in_limit_cannot_be_reset_by_sending_a_new_forwarded_address(): void
    {
        User::factory()->create(['email' => 'ops@example.com', 'password' => 'the-real-password-1']);

        $statuses = [];
        for ($i = 1; $i <= 8; $i++) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
                ->postJson('/login', ['email' => 'ops@example.com', 'password' => 'wrong-'.$i], ['X-Forwarded-For' => "10.0.0.{$i}"])
                ->getStatusCode();
        }

        // Six tries a minute per address (throttle:6,1); a made-up address must not buy more.
        $this->assertSame([422, 422, 422, 422, 422, 422, 429, 429], $statuses);
    }

    public function test_https_is_still_detected_behind_a_proxy_that_is_not_listed(): void
    {
        // An install behind a proxy on another host must keep working after an upgrade, before
        // anyone has set MYMATE_TRUSTED_PROXIES: only the client address is held back.
        Route::get('api/_ssl-probe-remote', fn () => ['secure' => request()->isSecure(), 'ip' => request()->ip()]);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->getJson('http://mon.example.com/api/_ssl-probe-remote', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '198.51.100.7'])
            ->assertJson(['secure' => true, 'ip' => '10.0.0.5']);
    }

    public function test_https_is_detected_from_the_forwarded_proto_header(): void
    {
        // An 'api/'-prefixed path so the SPA catch-all (^(?!api).*$) doesn't swallow it.
        Route::get('api/_ssl-probe', fn () => ['secure' => request()->isSecure()]);

        // Explicit http:// base so the assertion is independent of APP_URL: the forwarded
        // header alone must flip the request to secure (proving the proxy is trusted).
        $this->getJson('http://mon.example.com/api/_ssl-probe', ['X-Forwarded-Proto' => 'https'])
            ->assertJson(['secure' => true]);
        $this->getJson('http://mon.example.com/api/_ssl-probe')
            ->assertJson(['secure' => false]);
    }
}

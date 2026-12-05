<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * A container that isn't told otherwise has to come up in production mode, with a session cookie
 * that is Secure whenever it's served over HTTPS. Both used to be inherited from .env.example,
 * which is a development file (APP_ENV=local, APP_DEBUG=true, SESSION_SECURE_COOKIE=false): a
 * plain `docker run` then served Horizon's dashboard to anyone, and the cookie of the default
 * HTTPS deployment could be sent over plain HTTP.
 */
class DockerDefaultsTest extends TestCase
{
    public function test_the_entrypoint_defaults_to_production_with_debug_off(): void
    {
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));

        // Exported, so php-fpm and every supervisor program inherit them...
        $this->assertStringContainsString('export APP_ENV="${APP_ENV:-production}"', $entrypoint);
        $this->assertStringContainsString('export APP_DEBUG="${APP_DEBUG:-false}"', $entrypoint);
        // ...before anything boots the framework...
        $this->assertLessThan(
            strpos($entrypoint, 'php artisan'),
            strpos($entrypoint, 'export APP_DEBUG='),
            'APP_ENV/APP_DEBUG must be set before the first artisan call',
        );
        // ...and written to .env, which is all `docker exec ... php artisan` gets to see.
        $this->assertSame(1, preg_match('/^for k in ([A-Z_ ]+); do$/m', $entrypoint, $m), 'the .env sync loop');
        $synced = explode(' ', $m[1]);
        $this->assertContains('APP_ENV', $synced);
        $this->assertContains('APP_DEBUG', $synced);
    }

    /** Why the default matters: Horizon lets everyone in when the environment is "local". */
    public function test_horizon_is_closed_unless_the_environment_is_local(): void
    {
        $this->get('/horizon')->assertForbidden();

        $this->app['env'] = 'local';
        $this->get('/horizon')->assertOk();
    }

    public function test_nothing_shipped_turns_the_secure_cookie_off(): void
    {
        // Unset means "follow the request": see the next test. A shipped `false` would pin it off.
        foreach (['.env.example', 'docker-compose.yml', 'docker/entrypoint.sh', 'Dockerfile'] as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/^\s*(export\s+|ENV\s+)?SESSION_SECURE_COOKIE\s*[=:]/m',
                file_get_contents(base_path($file)),
                "$file must leave SESSION_SECURE_COOKIE unset",
            );
        }
        $this->assertStringContainsString("'secure' => env('SESSION_SECURE_COOKIE'),", file_get_contents(config_path('session.php')));
    }

    public function test_an_unset_secure_cookie_setting_follows_the_request_scheme(): void
    {
        config(['session.secure' => null]); // what an unset SESSION_SECURE_COOKIE gives

        $expect = fn (bool $secure) => [config('session.cookie') => $secure, 'XSRF-TOKEN' => $secure];

        $this->assertEquals($expect(true), $this->cookieSecureFlags('https://localhost/sanctum/csrf-cookie'));
        // Plain HTTP still gets cookies the browser will send back, so login keeps working.
        $this->assertEquals($expect(false), $this->cookieSecureFlags('http://localhost/sanctum/csrf-cookie'));
        // Behind a proxy that terminates TLS (the HTTP port + X-Forwarded-Proto) they're Secure too.
        $this->assertEquals($expect(true), $this->cookieSecureFlags('http://localhost/sanctum/csrf-cookie', ['X-Forwarded-Proto' => 'https']));
    }

    /**
     * The Secure flag of each cookie set by the request the SPA makes first (it starts the
     * session and hands out the CSRF cookie).
     *
     * @param  array<string, string>  $headers
     * @return array<string, bool> cookie name => Secure
     */
    private function cookieSecureFlags(string $url, array $headers = []): array
    {
        $flags = [];
        foreach ($this->get($url, $headers)->assertNoContent()->headers->getCookies() as $cookie) {
            $flags[$cookie->getName()] = $cookie->isSecure();
        }

        return $flags;
    }
}

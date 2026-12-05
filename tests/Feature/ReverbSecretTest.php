<?php

namespace Tests\Feature;

use App\Support\ReverbSecret;
use Tests\TestCase;

/**
 * The Reverb secret signs private-channel subscriptions and the server's own publishes. An install
 * made by copying .env.example used to keep that file's fixed value, which anyone can read in the
 * repository: enough to subscribe to the live fleet feed without a login. The placeholder (or an
 * empty value) must never be the effective secret, and the side that signs (broadcasting.php) and
 * the side that verifies (reverb.php) must always come out with the same one.
 */
class ReverbSecretTest extends TestCase
{
    private const KEY_A = 'base64:QUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUE=';

    private const KEY_B = 'base64:QkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkI=';

    /** @var array<string, array{mixed, mixed, string|false}> what the environment held before a test touched it */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$server, $env, $getenv]) {
            $this->writeEnv($name, $server, $env, $getenv);
        }
        $this->saved = [];

        parent::tearDown();
    }

    public function test_a_placeholder_or_empty_secret_is_replaced_by_one_derived_from_the_app_key(): void
    {
        foreach (['local-reverb-secret', 'change-me', '', null] as $shipped) {
            [$verifies, $signs] = $this->secretsWith($shipped, self::KEY_A);

            $label = var_export($shipped, true);
            $this->assertSame($verifies, $signs, "reverb.php and broadcasting.php disagree for $label");
            $this->assertNotContains($verifies, ReverbSecret::PLACEHOLDERS, "the placeholder is in use for $label");
            $this->assertSame(64, strlen($verifies));
            // Derived from APP_KEY, so it is the same in every process of one install and
            // different for the next install. The formula is pinned on purpose: worker hosts
            // running another release have to arrive at the same secret.
            $this->assertSame(hash_hmac('sha256', 'reverb-app-secret', self::KEY_A), $verifies);
            $this->assertNotSame($verifies, $this->secretsWith($shipped, self::KEY_B)[0]);
        }
    }

    public function test_a_real_secret_is_used_as_it_is(): void
    {
        $this->assertSame(['s3cret-of-my-own', 's3cret-of-my-own'], $this->secretsWith('s3cret-of-my-own', self::KEY_A));
        // Whatever APP_KEY is, and with none at all.
        $this->assertSame(['s3cret-of-my-own', 's3cret-of-my-own'], $this->secretsWith('s3cret-of-my-own', self::KEY_B));
        $this->assertSame(['s3cret-of-my-own', 's3cret-of-my-own'], $this->secretsWith('s3cret-of-my-own', ''));
    }

    /**
     * No APP_KEY means nothing private to derive from. Config must still load (or `artisan
     * key:generate` couldn't run), so the secret is a random one: unusable by anyone, never the
     * placeholder, and the two config files still agree within the process.
     */
    public function test_without_an_app_key_the_secret_is_random_and_never_the_placeholder(): void
    {
        foreach (['', null] as $noKey) {
            [$verifies, $signs] = $this->secretsWith('local-reverb-secret', $noKey);

            $this->assertSame($verifies, $signs);
            $this->assertNotContains($verifies, ReverbSecret::PLACEHOLDERS);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $verifies);
            $this->assertNotSame($verifies, hash_hmac('sha256', 'reverb-app-secret', ''));
        }
    }

    public function test_the_running_app_agrees_with_itself(): void
    {
        $verifies = config('reverb.apps.apps.0.secret');

        $this->assertIsString($verifies);
        $this->assertNotSame('', $verifies);
        $this->assertNotContains($verifies, ReverbSecret::PLACEHOLDERS);
        $this->assertSame($verifies, config('broadcasting.connections.reverb.secret'));
    }

    public function test_env_example_ships_no_secret(): void
    {
        $this->assertMatchesRegularExpression('/^REVERB_APP_SECRET=$/m', file_get_contents(base_path('.env.example')));
    }

    /**
     * Evaluate both config files as a process started with these two environment values would.
     *
     * @return array{string, string} [what Reverb verifies against, what the app signs with]
     */
    private function secretsWith(?string $secret, ?string $appKey): array
    {
        $this->setEnv('REVERB_APP_SECRET', $secret);
        $this->setEnv('APP_KEY', $appKey);

        return [
            (require config_path('reverb.php'))['apps']['apps'][0]['secret'],
            (require config_path('broadcasting.php'))['connections']['reverb']['secret'],
        ];
    }

    /** Set (or with null, remove) an environment variable everywhere env() looks; undone in tearDown. */
    private function setEnv(string $name, ?string $value): void
    {
        $this->saved[$name] ??= [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        $this->writeEnv($name, $value, $value, $value ?? false);
    }

    private function writeEnv(string $name, mixed $server, mixed $env, string|false $getenv): void
    {
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        putenv($getenv === false ? $name : "$name=$getenv");
    }
}

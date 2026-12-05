<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Reverb has two faces on one port: the WebSocket browsers connect to (/app/<key>) and an HTTP
 * API that publishes events and lists channels and connections (/apps/<id>/...). Only the first
 * belongs on the network. So Reverb itself listens on loopback, and nginx forwards /app/ and
 * nothing else to it: a bare `location /app` is a prefix match and forwarded /apps/ as well.
 */
class ReverbExposureTest extends TestCase
{
    private const NGINX_CONFIGS = [
        'docker/nginx.conf',
        'deploy/build/files/nginx-mymate.conf',
        'deploy/nginx/mymate.conf',
        'deploy/nginx/mymate-sales.conf',
        'deploy/ssl/nginx-tls.conf.tmpl',
    ];

    public function test_every_shipped_nginx_config_forwards_only_the_websocket_path_to_reverb(): void
    {
        foreach (self::NGINX_CONFIGS as $config) {
            $text = file_get_contents(base_path($config));

            // Everything nginx hands to Reverb (it's the only thing on 808x) and where from.
            preg_match_all('/^\s*location\s+([^{]+?)\s*\{[^}]*proxy_pass http:\/\/([^;]+:808\d);/m', $text, $m, PREG_SET_ORDER);

            $this->assertCount(1, $m, "$config should proxy to Reverb from exactly one location");
            $this->assertSame('/app/', $m[0][1], "$config must not forward /apps/ (Reverb's HTTP API)");
            $this->assertStringStartsWith('127.0.0.1:', $m[0][2], "$config must reach Reverb on loopback");
        }
    }

    public function test_the_socket_and_api_paths_are_the_ones_reverb_serves(): void
    {
        // If Reverb ever moves its routes, the nginx locations above have to follow.
        $this->assertStringContainsString("'/app/{appKey}'", file_get_contents(base_path('vendor/laravel/reverb/src/Servers/Reverb/Factory.php')));
        $this->assertStringContainsString("'/apps/{appId}/events'", file_get_contents(base_path('vendor/laravel/reverb/src/Servers/Reverb/Factory.php')));
    }

    public function test_reverb_listens_on_loopback_where_nginx_is_in_front_of_it(): void
    {
        // The from-source supervisor template and the packaged unit; both sit behind nginx-on-80/443.
        foreach (['deploy/supervisor/mymate.conf', 'deploy/build/files/systemd/mymate-reverb.service'] as $file) {
            $text = file_get_contents(base_path($file));

            $this->assertSame(1, preg_match('/reverb:start (.*)$/m', $text, $m), $file);
            $this->assertStringContainsString('--host=127.0.0.1', $m[1], "$file must not bind Reverb to every interface");
        }
    }
}

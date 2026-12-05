<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * nginx (and PHP behind it) spools a request body to disk before the app sees the request, so
 * before any login or throttle. The limit used to be 4096m for every URL, to let the Dude import
 * upload a big database: anyone could fill the disk through /login. Now every shipped config has
 * a small default, and the big limit only on the import upload.
 *
 * That takes a location of its own which passes the request to PHP itself. nginx checks the body
 * size once more after `try_files`' internal redirect to /index.php, against the limit of the
 * location it lands in, so a location that raised the limit and then fell through to
 * `location /` would still be cut off at the small one.
 */
class NginxBodyLimitTest extends TestCase
{
    /** The configs a real install serves the app from. */
    private const CONFIGS = [
        'docker/nginx.conf',
        'deploy/build/files/nginx-mymate.conf',
        'deploy/nginx/mymate.conf',
        'deploy/ssl/nginx-tls.conf.tmpl',
    ];

    public function test_the_default_body_limit_is_small_and_only_the_import_upload_gets_the_big_one(): void
    {
        foreach (self::CONFIGS as $config) {
            $text = file_get_contents(base_path($config));
            $import = $this->block($text, 'location = /api/imports', $config);

            $this->assertSame(['4096m'], $this->bodyLimits($import), "$config: the import upload's own limit");
            $this->assertSame(['20m'], $this->bodyLimits(str_replace($import, '', $text)), "$config: one small limit for everything else");
        }

        // The demo site takes no imports at all.
        $demo = file_get_contents(base_path('deploy/nginx/mymate-sales.conf'));
        $this->assertSame(['20m'], $this->bodyLimits($demo));
        $this->assertStringNotContainsString('/api/imports', $demo);
    }

    public function test_the_limits_fit_what_the_app_accepts(): void
    {
        // The default has to cover the largest ordinary upload (a map background, then library
        // images) with room for the multipart framing; the import limit has to cover the importer's.
        $this->assertGreaterThan((int) config('mymate.map.background_max_kb') + 1024, 20 * 1024);
        $this->assertGreaterThan((int) config('mymate.map.image_max_kb') + 1024, 20 * 1024);
        $this->assertGreaterThanOrEqual((int) config('mymate.import.max_upload_kb'), 4096 * 1024);
    }

    public function test_the_import_location_passes_the_request_to_php_itself(): void
    {
        foreach (self::CONFIGS as $config) {
            $text = file_get_contents(base_path($config));
            $import = $this->block($text, 'location = /api/imports', $config);
            $php = $this->block($text, 'location ~ \.php$', $config);

            // No falling through to `location /` -> /index.php: the small limit would apply again.
            $this->assertStringNotContainsString('try_files', $import, $config);
            $this->assertStringNotContainsString('rewrite', $import, $config);

            // Same php-fpm as every other request...
            $this->assertSame(1, preg_match('/^\s*fastcgi_pass ([^;]+);/m', $php, $main), $config);
            $this->assertSame(1, preg_match('/^\s*fastcgi_pass ([^;]+);/m', $import, $mine), $config);
            $this->assertSame($main[1], $mine[1], "$config: the import location must use the same php-fpm");

            // ...asked for the front controller, as the internal redirect would have...
            $params = $this->fastcgiParams($import);
            $this->assertSame('$realpath_root/index.php', $params['SCRIPT_FILENAME'] ?? null, $config);
            $this->assertSame('/index.php', $params['SCRIPT_NAME'] ?? null, $config);
            $this->assertSame('/index.php', $params['DOCUMENT_URI'] ?? null, $config);
            $this->assertMatchesRegularExpression('/include fastcgi_params;.*fastcgi_param SCRIPT_FILENAME/s', $import, "$config: overrides go after the include");

            // ...and with everything else the main PHP location sets (HTTP_HOST, HTTPS, ...).
            foreach ($this->fastcgiParams($php) as $name => $value) {
                if ($name !== 'SCRIPT_FILENAME') {
                    $this->assertSame($value, $params[$name] ?? null, "$config: the import location must also send $name");
                }
            }
        }
    }

    /** The body of the one `<head> { ... }` block in a config (none of ours nest another block). */
    private function block(string $text, string $head, string $config): string
    {
        $this->assertSame(1, preg_match('/^\s*'.preg_quote($head, '/').' \{.*?^\s*\}/ms', $text, $m), "$config: no `$head` block");

        return $m[0];
    }

    /** @return list<string> every client_max_body_size value set in the text, comments aside */
    private function bodyLimits(string $text): array
    {
        preg_match_all('/^\s*client_max_body_size\s+([^;]+);/m', $text, $m);

        return $m[1];
    }

    /** @return array<string, string> name => value of each fastcgi_param in a block (trailing comments dropped) */
    private function fastcgiParams(string $block): array
    {
        preg_match_all('/^\s*fastcgi_param\s+(\S+)\s+([^;]+);/m', $block, $m, PREG_SET_ORDER);

        return array_column($m, 2, 1);
    }
}

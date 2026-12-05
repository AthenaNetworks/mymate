<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * `mymate-ssl letsencrypt` has certbot write its HTTP-01 challenge files into a webroot, and the
 * HTTPS site's port-80 server has to serve them from that same directory. A fresh install is
 * already on the HTTPS site (self-signed), so if the two disagree the certificate can never be
 * issued or renewed.
 */
class LetsEncryptWebrootTest extends TestCase
{
    public function test_the_https_site_serves_acme_challenges_from_the_webroot_certbot_writes_to(): void
    {
        $script = (string) file_get_contents(base_path('deploy/ssl/mymate-ssl'));
        $template = (string) file_get_contents(base_path('deploy/ssl/nginx-tls.conf.tmpl'));

        $this->assertSame(1, preg_match('/^APP_DIR=(\S+)$/m', $script, $appDir), 'APP_DIR in mymate-ssl');
        $this->assertStringContainsString('certbot certonly --webroot -w "$APP_DIR/public"', $script);

        $this->assertSame(
            1,
            preg_match('#location /\.well-known/acme-challenge/ \{ root (\S+); \}#', $template, $served),
            'the ACME location in the HTTPS site template',
        );
        $this->assertSame($appDir[1].'/public', $served[1]);
    }
}

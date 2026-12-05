<?php

namespace Tests\Unit;

use App\Support\KeptSecret;
use PHPUnit\Framework\TestCase;

class KeptSecretTest extends TestCase
{
    public function test_origin_is_scheme_host_and_port_with_the_default_port_filled_in(): void
    {
        $this->assertSame('http://127.0.0.1:8410', KeptSecret::origin('http://127.0.0.1:8410'));
        $this->assertSame('http://127.0.0.1:8410', KeptSecret::origin(' http://127.0.0.1:8410/base/path?x=1#frag '));
        $this->assertSame('https://noc.example.test:443', KeptSecret::origin('HTTPS://NOC.Example.test./'));
        $this->assertSame('https://noc.example.test:443', KeptSecret::origin('https://noc.example.test:443/api'));
        $this->assertSame('http://noc.example.test:80', KeptSecret::origin('http://noc.example.test'));
        $this->assertSame('http://[fd00::10]:8410', KeptSecret::origin('http://[fd00::10]:8410'));
    }

    /** The host is whatever follows the last "@" - the part before it is only a user name. */
    public function test_origin_is_not_fooled_by_a_host_in_the_user_part(): void
    {
        $this->assertSame('http://attacker.example:80', KeptSecret::origin('http://127.0.0.1:8410@attacker.example/'));
        $this->assertSame('http://127.0.0.1:8410', KeptSecret::origin('http://127.0.0.1:8410#@attacker.example'));
    }

    public function test_origin_of_something_that_is_not_an_absolute_url_is_empty(): void
    {
        $this->assertSame('', KeptSecret::origin(null));
        $this->assertSame('', KeptSecret::origin(''));
        $this->assertSame('', KeptSecret::origin('rusted.internal:8410'));
        $this->assertSame('', KeptSecret::origin('/just/a/path'));
    }

    public function test_a_kept_secret_moves_only_when_the_destination_changes(): void
    {
        // On file, not replaced, destination changed: this is the case to refuse.
        $this->assertTrue(KeptSecret::wouldMove(true, null, 'http://a:80', 'http://b:80'));
        $this->assertTrue(KeptSecret::wouldMove(true, null, ['smtp.a', 587, 'tls', 'noc'], ['smtp.a', 2525, 'tls', 'noc']));

        $this->assertFalse(KeptSecret::wouldMove(true, null, 'http://a:80', 'http://a:80'));            // same place
        $this->assertFalse(KeptSecret::wouldMove(true, null, ['smtp.a', 587, 'tls', ''], ['smtp.a', '587', 'tls', null])); // same, typed loosely
        $this->assertFalse(KeptSecret::wouldMove(true, 'new-secret', 'http://a:80', 'http://b:80'));   // entered again
        $this->assertFalse(KeptSecret::wouldMove(true, '', 'http://a:80', 'http://b:80'));             // cleared, so nothing to send
        $this->assertFalse(KeptSecret::wouldMove(false, null, 'http://a:80', 'http://b:80'));          // nothing on file
    }

    public function test_the_message_names_the_secret_and_what_keeps_it(): void
    {
        $this->assertSame(
            'Enter the API token again: the stored one is only kept while the backup engine stays at the same address.',
            KeptSecret::message('API token', 'the backup engine stays at the same address'),
        );
    }
}

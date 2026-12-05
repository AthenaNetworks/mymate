<?php

namespace Tests\Unit;

use App\Rules\SidecarUrl;
use App\Support\OutboundHostGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Rusted / CMR base URL: an address and nothing else, anywhere but link-local space and
 * the cloud metadata services. Loopback and private addresses are the normal case.
 */
class SidecarUrlTest extends TestCase
{
    /** No real lookups: only this one name resolves, to the metadata service. */
    protected function setUp(): void
    {
        parent::setUp();
        OutboundHostGuard::resolveUsing(static fn (string $host): array => $host === 'metadata.internal' ? ['169.254.169.254'] : []);
    }

    protected function tearDown(): void
    {
        OutboundHostGuard::resolveUsing(null);
        parent::tearDown();
    }

    #[DataProvider('usable')]
    public function test_a_plain_address_is_usable(string $url): void
    {
        $this->assertNull(SidecarUrl::problem($url));
    }

    /** @return array<int, array{string}> */
    public static function usable(): array
    {
        return [
            ['http://127.0.0.1:8410'],
            ['http://127.0.0.1:8080'],
            ['http://[::1]:8410'],
            ['http://10.0.0.9:8410'],
            ['https://192.168.1.5'],
            ['http://rusted.internal:8080/base'],
            ['http://rusted.internal:8080/base/'],
            ['http://rusted_engine:8410/a/b-c/d.e~f/%20'],
            ['HTTP://RUSTED.internal:65535'],
        ];
    }

    #[DataProvider('notJustAnAddress')]
    public function test_anything_more_than_an_address_is_refused(string $url): void
    {
        $this->assertStringContainsString('must be an address and nothing else', (string) SidecarUrl::problem($url));
    }

    /** @return array<string, array{string}> */
    public static function notJustAnAddress(): array
    {
        return [
            'bare question mark' => ['http://127.0.0.1:8410?'],
            'question mark after a path' => ['http://127.0.0.1:8410/latest/meta-data/?'],
            'query string' => ['http://127.0.0.1:8410/?a=b'],
            'bare hash' => ['http://127.0.0.1:8410#'],
            'fragment' => ['http://127.0.0.1:8410/base#x'],
            'user and password' => ['http://user:pass@127.0.0.1:8410'],
            'user only' => ['http://user@127.0.0.1:8410'],
            'backslash before an @' => ['http://127.0.0.1:8410\\@evil.test/'],
            'space in the path' => ['http://127.0.0.1:8410/a b'],
            'trailing newline' => ["http://127.0.0.1:8410/\n"],
            'half a percent escape' => ['http://127.0.0.1:8410/%3'],
            'port zero' => ['http://127.0.0.1:0'],
            'port too high' => ['http://127.0.0.1:65536'],
            'not a port' => ['http://127.0.0.1:0x50'],
            'another scheme' => ['ftp://127.0.0.1'],
            'no scheme' => ['127.0.0.1:8410'],
            'no host' => ['http://:8410'],
            'zone id' => ['http://[fe80::1%25eth0]:8410'],
            'empty' => [''],
        ];
    }

    #[DataProvider('linkLocalOrMetadata')]
    public function test_link_local_and_cloud_metadata_addresses_are_refused(string $url): void
    {
        $this->assertSame('must not point at a link-local or cloud metadata address', SidecarUrl::problem($url));
    }

    /** @return array<string, array{string}> */
    public static function linkLocalOrMetadata(): array
    {
        return [
            'AWS/GCP/Azure metadata' => ['http://169.254.169.254'],
            'with a base path' => ['http://169.254.169.254/latest/meta-data'],
            'start of 169.254.0.0/16' => ['http://169.254.0.1:8410'],
            'end of 169.254.0.0/16' => ['http://169.254.255.254:8410'],
            'start of fe80::/10' => ['http://[fe80::1]:8410'],
            'end of fe80::/10' => ['http://[febf::1]:8410'],
            'AWS IPv6 metadata' => ['http://[fd00:ec2::254]'],
            'the same, written out' => ['http://[FD00:0EC2:0:0:0:0:0:254]'],
            'Alibaba Cloud metadata' => ['http://100.100.100.200'],
            'one decimal number' => ['http://2852039166'],
            'hex parts' => ['http://0xa9.0xfe.0xa9.0xfe'],
            'octal parts' => ['http://0251.0376.0251.0376'],
            'trailing dot' => ['http://169.254.169.254.'],
            'IPv4-mapped' => ['http://[::ffff:169.254.169.254]'],
            'IPv4-mapped, hex groups' => ['http://[::ffff:a9fe:a9fe]'],
            'IPv4-mapped Alibaba' => ['http://[::ffff:100.100.100.200]'],
            'a name that resolves there' => ['http://metadata.internal:8410'],
        ];
    }

    /** The check is only for those ranges: nothing else about the address matters here. */
    public function test_neighbouring_and_ordinary_addresses_are_not_flagged(): void
    {
        foreach (['127.0.0.1', '[::1]', '10.0.0.9', '192.168.1.5', '169.253.255.255', '169.255.0.1', '100.100.100.201', '100.64.0.1', '[fec0::1]', '[fd00:ec2::253]', '[fd00::1]', '8.8.8.8', '[2001:db8::1]'] as $host) {
            $this->assertNull(SidecarUrl::problem("http://{$host}:8410"), $host);
        }
    }

    /**
     * What the clients ask for: the options that send the request to the addresses that were
     * checked - or the reason the sidecar can't be called, without the URL in it.
     */
    public function test_a_client_gets_the_checked_addresses_or_a_reason(): void
    {
        OutboundHostGuard::resolveUsing(static fn (string $host): array => ['rusted.internal' => ['10.0.0.9'], 'metadata.internal' => ['169.254.169.254']][$host] ?? []);

        $this->assertSame([], SidecarUrl::pinned('http://127.0.0.1:8410', 'backup engine (Rusted)')); // an address needs no pin
        if (defined('CURLOPT_RESOLVE')) {
            $this->assertSame(
                ['curl' => [CURLOPT_RESOLVE => ['rusted.internal:8080:10.0.0.9', 'rusted.internal.:8080:10.0.0.9']]],
                SidecarUrl::pinned('http://rusted.internal:8080/base', 'backup engine (Rusted)'),
            );
        }

        $refusal = function (string $url): string {
            try {
                SidecarUrl::pinned($url, 'CMR controller');
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }

            return 'no refusal';
        };
        $this->assertSame("The CMR controller URL can't be used: it must not point at a link-local or cloud metadata address.", $refusal('http://metadata.internal:8411'));
        $this->assertStringStartsWith("The CMR controller URL can't be used: it must be an address and nothing else", $refusal('http://admin:hunter2@127.0.0.1:8411'));
        $this->assertStringNotContainsString('hunter2', $refusal('http://admin:hunter2@127.0.0.1:8411'));
        // Saving a name that doesn't resolve yet is fine; calling it is not - nothing was checked.
        $this->assertNull(SidecarUrl::problem('http://not-up-yet.internal:8411'));
        $this->assertSame('The CMR controller host name could not be resolved.', $refusal('http://not-up-yet.internal:8411'));
    }
}

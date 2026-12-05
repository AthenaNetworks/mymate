<?php

namespace Tests\Unit;

use App\Support\OutboundHostGuard;
use PHPUnit\Framework\TestCase;

class OutboundHostGuardTest extends TestCase
{
    /**
     * What each name resolves to in these tests - nothing here waits on, or depends on, real
     * DNS. A name that isn't listed doesn't resolve.
     *
     * @var array<string, list<string>>
     */
    private array $names = [
        'cafe.example.com' => ['203.0.113.10'],
        'hooks.slack.com' => ['203.0.113.20', '203.0.113.21'],
        'under_score.example.test' => ['203.0.113.10'],
        'relay.internal' => ['10.0.0.5'],
        // The kind of name only the hosts file knows, which a DNS-only lookup never sees.
        'localhost' => ['127.0.0.1'],
        'ip6-localhost' => ['::1'],
        'this-box' => ['127.0.1.1'],
        'rebound.example.test' => ['203.0.113.10', '127.0.0.1'],
        'metadata.example.test' => ['169.254.169.254'],
        'mapped.example.test' => ['::ffff:127.0.0.1'],
        'xn--bcher-kva.example' => ['203.0.113.10'],
        'xn--mnchen-3ya.example' => ['127.0.0.1'],
        'fass.example' => ['203.0.113.10'],
        'xn--fa-hia.example' => ['203.0.113.10'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        OutboundHostGuard::resolveUsing(fn (string $host): array => $this->names[$host] ?? []);
    }

    protected function tearDown(): void
    {
        OutboundHostGuard::resolveUsing(null);
        parent::tearDown();
    }

    /** All IP-literal cases - no DNS resolution, deterministic and offline-safe. */
    public function test_rejects_loopback_link_local_and_reserved_hosts(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeHost('127.0.0.1'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('169.254.169.254')); // cloud metadata
        $this->assertFalse(OutboundHostGuard::isSafeHost('0.0.0.0'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('224.0.0.1')); // multicast
        $this->assertFalse(OutboundHostGuard::isSafeHost('::1'));
    }

    /** A follow-up finding (2026-07-01): IPv6 multicast wasn't covered by the initial fix. */
    public function test_rejects_ipv6_link_local_and_multicast(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeHost('fe80::1'));  // link-local
        $this->assertFalse(OutboundHostGuard::isSafeHost('ff02::1'));  // multicast
        $this->assertFalse(OutboundHostGuard::isSafeHost('::ffff:127.0.0.1')); // v4-mapped loopback
    }

    public function test_allows_private_and_public_hosts(): void
    {
        // RFC1918 (and its IPv6 ULA equivalent) stay allowed - an internal Messenger
        // webhook / SMTP relay is legitimate.
        $this->assertTrue(OutboundHostGuard::isSafeHost('10.0.0.5'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('192.168.1.1'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('172.16.0.1'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('8.8.8.8'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('fc00::1'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('2001:4860:4860::8888'));
    }

    public function test_url_variant_extracts_the_host_before_checking(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://127.0.0.1/hook'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://169.254.169.254/latest/meta-data/'));
        $this->assertTrue(OutboundHostGuard::isSafeUrl('http://10.0.0.5:8000/hook'));
        $this->assertTrue(OutboundHostGuard::isSafeUrl('https://8.8.8.8/hook'));
    }

    public function test_a_url_with_no_host_is_not_safe(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeUrl('not-a-url'));
    }

    /**
     * A follow-up finding (2026-07-01): curl (which Guzzle wraps) resolves alternate
     * IPv4 notation to the real address - confirmed via `curl -v http://2130706433/`
     * connecting to 127.0.0.1 - but filter_var()/dns_get_record() didn't recognise
     * these as IPs, so they fell through the old fail-open "unresolvable" path.
     */
    public function test_rejects_obfuscated_loopback_notation(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://2130706433/x'));   // decimal
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://0177.0.0.1/x'));   // octal
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://0x7f.0.0.1/x'));   // hex
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://127.1/x'));        // short-form
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://0x7F000001/x'));   // hex, single-part
    }

    /** Bracket-wrapped IPv6 URL hosts (as parse_url() returns them) must still be checked. */
    public function test_rejects_bracketed_ipv6_url_hosts(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://[::1]/x'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://[::ffff:127.0.0.1]/x'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://[fe80::1]/x'));
        $this->assertTrue(OutboundHostGuard::isSafeUrl('http://[fc00::1]/x')); // ULA stays allowed
    }

    /** A real hostname that happens to look hex-ish must never be mistaken for a numeric IP. */
    public function test_does_not_misparse_a_real_hostname_as_numeric(): void
    {
        $this->assertTrue(OutboundHostGuard::isSafeHost('cafe.example.com'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('hooks.slack.com'));
    }

    /**
     * "Doesn't resolve" used to mean "safe", on the theory that the request would fail anyway.
     * It didn't: the lookup here was DNS-only, and the HTTP client also reads the hosts file.
     */
    public function test_a_name_that_does_not_resolve_is_not_safe_but_is_not_called_blocked_either(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeHost('nowhere.example.test'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('https://nowhere.example.test/hook'));

        $target = OutboundHostGuard::inspectUrl('https://nowhere.example.test/hook');
        $this->assertTrue($target->isUnresolved());
        $this->assertFalse($target->isBlocked());
        $this->assertSame([], $target->pinned());
    }

    public function test_names_that_only_the_hosts_file_knows_are_judged_by_where_they_lead(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://localhost:8080/x'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://ip6-localhost:8080/x'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://this-box:8080/x'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('LOCALHOST'));
        $this->assertTrue(OutboundHostGuard::inspect('localhost')->isBlocked());

        $this->assertTrue(OutboundHostGuard::isSafeUrl('http://relay.internal:8080/x')); // private stays allowed
    }

    /** No fake resolver: this is the lookup the HTTP client does, hosts file included. */
    public function test_the_real_lookup_sees_localhost(): void
    {
        OutboundHostGuard::resolveUsing(null);

        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://localhost:8080/x'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('localhost'));
    }

    public function test_one_unsafe_address_among_several_blocks_the_name(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeHost('rebound.example.test'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('metadata.example.test'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('mapped.example.test'));
    }

    /**
     * The HTTP client may run a non-ASCII host through IDNA, which folds lookalike digits to
     * plain ones - so the host is converted first and the result is what gets checked.
     */
    public function test_lookalike_digits_are_folded_before_the_check(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://①②⑦.⓪.⓪.①/x'));         // circled digits
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://①②⑦.⓪.⓪.①:8080/x'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://１２７.０.０.１/x'));       // full-width digits
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://127。0。0。1/x'));       // ideographic full stops
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://①⑥⑨.②⑤④.①⑥⑨.②⑤④/')); // metadata
        $this->assertFalse(OutboundHostGuard::isSafeHost('ｌｏｃａｌｈｏｓｔ'));

        $this->assertTrue(OutboundHostGuard::inspectUrl('http://①②⑦.⓪.⓪.①/x')->isBlocked()); // not "unresolved"
    }

    public function test_an_internationalised_name_is_checked_in_its_ascii_form(): void
    {
        if (! function_exists('idn_to_ascii')) {
            $this->markTestSkipped('Needs the intl extension.');
        }

        $this->assertTrue(OutboundHostGuard::isSafeHost('bücher.example'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('xn--bcher-kva.example'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('münchen.example')); // resolves to loopback

        // The two IDNA mappings in use send "faß" to different names; whichever one the client
        // would pick, it isn't necessarily the one that was checked - so it is refused.
        $this->assertTrue(OutboundHostGuard::isSafeHost('fass.example'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('xn--fa-hia.example'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('faß.example'));
    }

    public function test_a_host_that_is_not_a_plain_name_or_address_is_refused(): void
    {
        foreach (['', '.', 'a..b', 'exa mple.com', "cafe.example.com\0.evil.test", '%31%32%37.0.0.1', 'cafe.example.com%00', 'user@cafe.example.com', '[::1', '[cafe.example.com]', 'cafe.example.com:80', str_repeat('a', 64).'.example.com', "cafe.example.com\n"] as $host) {
            $this->assertTrue(OutboundHostGuard::inspect($host)->isBlocked(), json_encode($host));
        }

        // An underscore isn't strictly a host-name character, but internal names do carry one.
        $this->assertTrue(OutboundHostGuard::isSafeHost('under_score.example.test'));
    }

    public function test_a_trailing_dot_does_not_change_what_a_host_is(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://127.0.0.1./x'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://2130706433./x'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('localhost.'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('cafe.example.com.'));
    }

    /** Metadata services that are not in link-local space, so the reserved-range check misses them. */
    public function test_rejects_cloud_metadata_addresses_outside_link_local_space(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeHost('fd00:ec2::254'));             // AWS, IPv6
        $this->assertFalse(OutboundHostGuard::isSafeHost('FD00:EC2:0:0:0:0:0:254'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://[fd00:ec2::254]/latest/meta-data/'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('100.100.100.200'));           // Alibaba Cloud
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://100.100.100.200/latest/meta-data/'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('::ffff:100.100.100.200'));

        // Only those addresses: the rest of 100.64.0.0/10 (carrier-grade NAT, and what overlay
        // VPNs hand out) and of fc00::/7 are internal networks like RFC1918, which stay allowed.
        $this->assertTrue(OutboundHostGuard::isSafeHost('100.100.100.201'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('100.64.0.1'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('fd00:ec2::253'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('fd00::1'));
    }

    /**
     * ::ffff:a.b.c.d connects to a.b.c.d, so that is the address judged. Left to filter_var()
     * the answer depends on the PHP version: 8.3 calls ::ffff:127.0.0.1 unreserved, 8.4 calls
     * every mapped address reserved.
     */
    public function test_an_ipv4_mapped_address_is_judged_as_the_ipv4_address_inside_it(): void
    {
        $this->assertFalse(OutboundHostGuard::isSafeHost('::ffff:127.0.0.1'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('::ffff:7f00:1'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('0:0:0:0:0:ffff:7f00:1'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('::ffff:169.254.169.254'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('::ffff:0.0.0.0'));
        $this->assertFalse(OutboundHostGuard::isSafeHost('::ffff:224.0.0.1'));
        $this->assertFalse(OutboundHostGuard::isSafeUrl('http://[::ffff:7f00:1]/x'));

        $this->assertTrue(OutboundHostGuard::isSafeHost('::ffff:10.0.0.5'));
        $this->assertTrue(OutboundHostGuard::isSafeHost('::ffff:8.8.8.8'));
        $this->assertTrue(OutboundHostGuard::isSafeUrl('http://[::ffff:10.0.0.5]:8000/hook'));
    }

    /**
     * The addresses that were checked go with the verdict, as options that make curl connect
     * to exactly those - otherwise it resolves the name a second time and a name that answers
     * differently each time (DNS rebinding) is checked on one address and contacted on another.
     */
    public function test_a_safe_name_carries_its_checked_addresses_for_the_request_to_use(): void
    {
        if (! defined('CURLOPT_RESOLVE')) {
            $this->markTestSkipped('Needs the curl extension.');
        }

        // "host:port:addresses" as curl takes them - under both spellings of the name, since
        // curl looks a name written with a trailing dot up as written.
        $pins = fn (string $url): array => OutboundHostGuard::inspectUrl($url)->pinned()['curl'][CURLOPT_RESOLVE] ?? [];

        $this->assertSame(['cafe.example.com:443:203.0.113.10', 'cafe.example.com.:443:203.0.113.10'], $pins('https://cafe.example.com/hook'));
        $this->assertSame(['cafe.example.com:80:203.0.113.10', 'cafe.example.com.:80:203.0.113.10'], $pins('http://cafe.example.com/hook'));
        $this->assertSame(['cafe.example.com:8443:203.0.113.10', 'cafe.example.com.:8443:203.0.113.10'], $pins('https://CAFE.example.com.:8443/hook'));
        $this->assertSame(['hooks.slack.com:443:203.0.113.20,203.0.113.21', 'hooks.slack.com.:443:203.0.113.20,203.0.113.21'], $pins('https://hooks.slack.com/services/T/B/x'));

        // Nothing to pin for an address, or without a port (a bare mail host), or when not safe.
        $this->assertSame([], OutboundHostGuard::inspectUrl('https://8.8.8.8/hook')->pinned());
        $this->assertSame([], OutboundHostGuard::inspect('cafe.example.com')->pinned());
        $this->assertSame([], OutboundHostGuard::inspectUrl('http://localhost:8080/x')->pinned());
    }
}

<?php

namespace Tests\Feature\Tools;

use App\Models\User;
use App\Services\Tools\DnsLookup;
use App\Services\Tools\NtpCheck;
use App\Services\Tools\WhoisLookup;
use App\Support\OutboundHostGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use React\Dns\Model\Message;
use React\Dns\Model\Record;
use React\Dns\Protocol\BinaryDumper;
use React\Dns\Protocol\Parser;
use Tests\TestCase;

/** DNS lookup, WHOIS / RDAP and NTP check on the Tools page (FR-44, Phase 63). */
class LookupToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DnsLookup::fakeTransport(null);
        WhoisLookup::fakePort43(null);
        NtpCheck::fakeTransport(null);
        parent::tearDown();
    }

    /**
     * A fake resolver: answers each question from $zone ("name TYPE" => list of Records), NXDOMAIN
     * otherwise. Records every call as [server, type, tcp].
     *
     * @param  array<string, list<Record>>  $zone
     * @param  list<array{0:string,1:int,2:bool}>  $calls
     */
    private function fakeResolver(array $zone, array &$calls = [], bool $truncateUdp = false, bool $ad = false): void
    {
        DnsLookup::fakeTransport(function (string $server, string $packet, bool $tcp) use ($zone, &$calls, $truncateUdp, $ad): ?string {
            $req = (new Parser)->parseMessage($packet);
            $q = $req->questions[0];
            $calls[] = [$server, $q->type, $tcp];
            $answers = $zone[$q->name.' '.$q->type] ?? null;
            $res = Message::createResponseWithAnswersForQuery($q, $answers ?? []);
            $res->id = $req->id;
            $res->ra = true;
            $res->rcode = $answers === null ? Message::RCODE_NAME_ERROR : Message::RCODE_OK;
            if ($truncateUdp && ! $tcp) {
                $res->tc = true;
                $res->answers = [];
            }
            $bin = (new BinaryDumper)->toBinary($res);
            if ($ad) {
                $bin[3] = chr(ord($bin[3]) | 0x20);
            }

            return $bin;
        });
    }

    public function test_dns_lookup_returns_answers_flags_and_the_server_asked(): void
    {
        $calls = [];
        $this->fakeResolver([
            'example.com '.Message::TYPE_MX => [new Record('example.com', Message::TYPE_MX, Message::CLASS_IN, 300, ['priority' => 10, 'target' => 'mx.example.com'])],
        ], $calls, ad: true);
        $this->actingAsUser();

        $res = $this->postJson('/api/tools/dns', ['name' => 'Example.com.', 'type' => 'MX', 'server' => '9.9.9.9'])->assertOk();

        $this->assertSame('example.com', $res->json('name'));
        $this->assertSame('9.9.9.9', $res->json('server'));
        $q = $res->json('queries.0');
        $this->assertSame('NOERROR', $q['rcode']);
        $this->assertTrue($q['flags']['ad']);
        $this->assertTrue($q['flags']['ra']);
        $this->assertSame([['name' => 'example.com', 'type' => 'MX', 'ttl' => 300, 'data' => '10 mx.example.com']], $q['answers']);
        $this->assertSame([['9.9.9.9', Message::TYPE_MX, false]], $calls);
    }

    public function test_an_ip_is_looked_up_as_ptr_and_nxdomain_is_reported(): void
    {
        $calls = [];
        $this->fakeResolver([
            '1.1.1.1.in-addr.arpa '.Message::TYPE_PTR => [new Record('1.1.1.1.in-addr.arpa', Message::TYPE_PTR, Message::CLASS_IN, 60, 'one.one.one.one')],
        ], $calls);
        $this->actingAsUser();

        $res = $this->postJson('/api/tools/dns', ['name' => '1.1.1.1', 'type' => 'A', 'server' => '1.1.1.1'])->assertOk();
        $this->assertSame('PTR', $res->json('queries.0.type'));
        $this->assertSame('one.one.one.one', $res->json('queries.0.answers.0.data'));

        $this->assertSame('4.4.8.8.'.str_repeat('0.', 16).'0.6.8.4.0.6.8.4.1.0.0.2.ip6.arpa', DnsLookup::queryName('2001:4860:4860::8844'));

        $res = $this->postJson('/api/tools/dns', ['name' => 'nope.example', 'type' => 'A', 'server' => '1.1.1.1'])->assertOk();
        $this->assertSame('NXDOMAIN', $res->json('queries.0.rcode'));
        $this->assertSame([], $res->json('queries.0.answers'));
    }

    public function test_a_truncated_answer_is_retried_over_tcp(): void
    {
        $calls = [];
        $txt = new Record('big.example', Message::TYPE_TXT, Message::CLASS_IN, 30, ['v=spf1 -all', 'say "hi"']);
        $this->fakeResolver(['big.example '.Message::TYPE_TXT => [$txt]], $calls, truncateUdp: true);

        $q = (new DnsLookup)->lookup('big.example', 'TXT', '9.9.9.9')['queries'][0];

        $this->assertTrue($q['tcp']);
        $this->assertSame('"v=spf1 -all" "say \"hi\""', $q['answers'][0]['data']);
        $this->assertSame([false, true], array_column($calls, 2));
    }

    public function test_all_asks_the_common_types_and_stops_when_the_resolver_is_silent(): void
    {
        $calls = [];
        $this->fakeResolver([], $calls);
        $all = (new DnsLookup)->lookup('example.com', 'ALL', '9.9.9.9');
        $this->assertSame(DnsLookup::ALL, array_column($all['queries'], 'type'));

        $asked = 0;
        DnsLookup::fakeTransport(function () use (&$asked) {
            $asked++;

            return null; // never answers
        });
        $dead = (new DnsLookup)->lookup('example.com', 'ALL', '192.0.2.1');
        $this->assertCount(1, $dead['queries']);
        $this->assertFalse($dead['queries'][0]['ok']);
        $this->assertStringContainsString('No answer from 192.0.2.1', $dead['queries'][0]['error']);
        $this->assertSame(1, $asked); // UDP only: no TCP retry without a truncated answer
    }

    public function test_a_reply_to_someone_elses_query_is_ignored(): void
    {
        DnsLookup::fakeTransport(function (string $server, string $packet): string {
            $req = (new Parser)->parseMessage($packet);
            $res = Message::createResponseWithAnswersForQuery($req->questions[0], []);
            $res->id = ($req->id + 1) % 65536; // wrong id

            return (new BinaryDumper)->toBinary($res);
        });

        $this->assertFalse((new DnsLookup)->lookup('example.com', 'A', '9.9.9.9')['queries'][0]['ok']);
    }

    public function test_dns_validation(): void
    {
        $this->fakeResolver([]);
        $this->actingAsUser();

        $this->postJson('/api/tools/dns', ['name' => 'bad name;rm'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/tools/dns', ['name' => 'example.com', 'type' => 'AXFR'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->postJson('/api/tools/dns', ['name' => 'example.com', 'server' => 'dns.google'])->assertUnprocessable()->assertJsonValidationErrors('server');
        $this->postJson('/api/tools/dns', ['name' => '_dmarc.example.com', 'type' => 'TXT', 'server' => '9.9.9.9'])->assertOk();
    }

    private function fakeBootstrap(): void
    {
        Http::fake([
            'data.iana.org/rdap/dns.json' => Http::response(['services' => [
                [['com', 'net'], ['https://rdap.verisign.com/com/v1/']],
                [['au'], ['http://insecure.example/', 'https://rdap.cctld.au/rdap/']],
            ]]),
            'data.iana.org/rdap/ipv4.json' => Http::response(['services' => [
                [['1.0.0.0/8'], ['https://rdap.apnic.net/']],
                [['1.1.0.0/16'], ['https://rdap.narrow.example/']],
            ]]),
            'data.iana.org/rdap/asn.json' => Http::response(['services' => [
                [['1-1876', '13000-14000'], ['https://rdap.arin.net/registry/']],
            ]]),
            'rdap.verisign.com/com/v1/domain/example.com' => Http::response([
                'ldhName' => 'EXAMPLE.COM',
                'status' => ['client transfer prohibited'],
                'events' => [['eventAction' => 'registration', 'eventDate' => '1995-08-14T04:00:00Z'], ['eventAction' => 'expiration', 'eventDate' => '2027-08-13T04:00:00Z']],
                'nameservers' => [['ldhName' => 'A.IANA-SERVERS.NET'], ['ldhName' => 'B.IANA-SERVERS.NET']],
                'secureDNS' => ['delegationSigned' => true],
                'entities' => [[
                    'roles' => ['registrar'],
                    'vcardArray' => ['vcard', [['version', [], 'text', '4.0'], ['fn', [], 'text', 'RESERVED-Internet Assigned Numbers Authority']]],
                    'entities' => [['roles' => ['abuse'], 'vcardArray' => ['vcard', [['email', [], 'text', 'abuse@iana.org']]]]],
                ]],
            ]),
            'rdap.narrow.example/ip/1.1.1.1' => Http::response(null, 302, ['Location' => 'https://rdap.apnic.net/ip/1.1.1.1']),
            'rdap.apnic.net/ip/1.1.1.1' => Http::response([
                'handle' => '1.1.1.0 - 1.1.1.255', 'name' => 'APNIC-LABS', 'startAddress' => '1.1.1.0', 'endAddress' => '1.1.1.255',
                'country' => 'AU', 'cidr0_cidrs' => [['v4prefix' => '1.1.1.0', 'length' => 24]],
                'entities' => [['roles' => ['registrant'], 'vcardArray' => ['vcard', [['fn', [], 'text', 'APNIC Research and Development']]]]],
            ]),
            'rdap.arin.net/registry/autnum/13335' => Http::response(['handle' => 'AS13335', 'name' => 'CLOUDFLARENET', 'startAutnum' => 13335, 'endAutnum' => 13335]),
            'rdap.cctld.au/rdap/domain/missing.com.au' => Http::response(['errorCode' => 404], 404),
        ]);
    }

    public function test_whois_summarises_a_domain_over_rdap(): void
    {
        $this->fakeBootstrap();
        $this->actingAsUser();

        $res = $this->postJson('/api/tools/whois', ['query' => ' Example.COM '])->assertOk();

        $this->assertSame('rdap', $res->json('source'));
        $this->assertSame('rdap.verisign.com', $res->json('server'));
        $s = $res->json('summary');
        $this->assertSame('RESERVED-Internet Assigned Numbers Authority', $s['registrar']);
        $this->assertSame('2027-08-13T04:00:00Z', $s['expires']);
        $this->assertSame(['a.iana-servers.net', 'b.iana-servers.net'], $s['nameservers']);
        $this->assertTrue($s['dnssec']);
        $this->assertSame('abuse@iana.org', $s['abuse']); // found nested under the registrar
        $this->assertStringContainsString('"ldhName": "EXAMPLE.COM"', $res->json('raw'));
    }

    public function test_whois_picks_the_most_specific_registry_and_follows_a_redirect(): void
    {
        $this->fakeBootstrap();
        $this->actingAsUser();

        $ip = $this->postJson('/api/tools/whois', ['query' => '1.1.1.1'])->assertOk();
        $this->assertSame('rdap.apnic.net', $ip->json('server'));
        $this->assertSame('APNIC Research and Development', $ip->json('summary.organisation'));
        $this->assertSame(['1.1.1.0/24'], $ip->json('summary.cidr'));

        $asn = $this->postJson('/api/tools/whois', ['query' => 'as13335'])->assertOk();
        $this->assertSame('AS13335', $asn->json('summary.range'));

        Http::assertSent(fn ($r) => $r->url() === 'https://rdap.narrow.example/ip/1.1.1.1');
    }

    public function test_whois_reports_registry_errors_plainly(): void
    {
        $this->fakeBootstrap();
        $this->actingAsUser();

        // .au's https URL is used, never the http one listed first.
        $this->postJson('/api/tools/whois', ['query' => 'missing.com.au'])
            ->assertStatus(422)->assertJson(['message' => 'The registry (rdap.cctld.au) has no record of that.']);
        $this->postJson('/api/tools/whois', ['query' => 'AS99999'])
            ->assertStatus(422)->assertJson(['message' => 'No registry is listed for that AS number.']);
        $this->postJson('/api/tools/whois', ['query' => 'not a thing'])
            ->assertStatus(422)->assertJson(['message' => 'Enter a domain, IP address, prefix or AS number.']);
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'http://'));
    }

    public function test_whois_redirects_must_stay_https_and_pass_the_outbound_guard(): void
    {
        Http::fake([
            'data.iana.org/rdap/ipv4.json' => Http::response(['services' => [[['8.0.0.0/8'], ['https://rdap.one.example/']], [['9.0.0.0/8'], ['https://rdap.two.example/']]]]),
            'rdap.one.example/ip/8.8.8.8' => Http::response(null, 301, ['Location' => 'http://rdap.plain.example/ip/8.8.8.8']),
            'rdap.two.example/ip/9.9.9.9' => Http::response(null, 301, ['Location' => 'https://internal.example/ip/9.9.9.9']),
        ]);
        OutboundHostGuard::resolveUsing(fn (string $h): array => $h === 'internal.example' ? ['169.254.169.254'] : ['203.0.113.10']);
        $this->actingAsUser();

        $this->postJson('/api/tools/whois', ['query' => '8.8.8.8'])->assertStatus(422)
            ->assertJson(['message' => 'The registry sent us to a non-https address; not followed.']);
        $this->postJson('/api/tools/whois', ['query' => '9.9.9.9'])->assertStatus(422)
            ->assertJson(['message' => 'The registry address isn\'t one this server may contact.']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'internal.example') || str_contains($r->url(), 'rdap.plain.example'));
    }

    public function test_a_domain_without_rdap_falls_back_to_port_43_whois(): void
    {
        Http::fake(['data.iana.org/rdap/dns.json' => Http::response(['services' => [[['com'], ['https://rdap.verisign.com/com/v1/']]]])]);
        $asked = [];
        WhoisLookup::fakePort43(function (string $host, string $q) use (&$asked): ?string {
            $asked[] = "{$host} {$q}";

            return $host === 'whois.iana.org' ? "domain: IO\nrefer: whois.nic.io\n" : "Domain Name: nic.io\nRegistrar: Example\n";
        });
        $this->actingAsUser();

        $res = $this->postJson('/api/tools/whois', ['query' => 'nic.io'])->assertOk();

        $this->assertSame('whois', $res->json('source'));
        $this->assertSame('whois.nic.io', $res->json('server'));
        $this->assertStringContainsString('Registrar: Example', $res->json('raw'));
        $this->assertSame(['whois.iana.org io', 'whois.nic.io nic.io'], $asked);
    }

    public function test_a_port_43_referral_to_a_blocked_host_is_refused(): void
    {
        Http::fake(['data.iana.org/rdap/dns.json' => Http::response(['services' => []])]);
        WhoisLookup::fakePort43(fn (string $host): ?string => $host === 'whois.iana.org' ? "refer: localhost\n" : 'leaked');
        $this->actingAsUser();

        $this->postJson('/api/tools/whois', ['query' => 'thing.zz'])->assertStatus(422)
            ->assertJson(['message' => 'The WHOIS server for that domain isn\'t one this server may contact.']);
    }

    public function test_whois_classifies_input(): void
    {
        $this->assertSame(['asn', '13335'], WhoisLookup::classify('AS13335'));
        $this->assertSame(['asn', '64512'], WhoisLookup::classify('64512'));
        $this->assertSame(['ip', '2001:db8::1'], WhoisLookup::classify('2001:db8::1'));
        $this->assertSame(['ip', '10.0.0.0/8'], WhoisLookup::classify('10.0.0.0/8'));
        $this->assertNull(WhoisLookup::classify('10.0.0.0/33'));
        $this->assertSame(['domain', 'xn--bcher-kva.example'], WhoisLookup::classify('Bücher.example'));
        $this->assertNull(WhoisLookup::classify('localhost'));
    }

    /** A fake NTP server whose clock is $skew seconds ahead, or a Kiss-o'-Death sender. */
    private function fakeNtp(float $skew, int $stratum = 2, string $refId = "\xC0\x00\x02\x01"): void
    {
        NtpCheck::fakeTransport(function (string $host, string $packet) use ($skew, $stratum, $refId): string {
            $t1 = NtpCheck::fromNtp(substr($packet, 40, 8));
            $t2 = $t1 + $skew + 0.010; // 10 ms on the wire each way
            $t3 = $t2 + 0.001;

            return chr((0 << 6) | (4 << 3) | 4).chr($stratum).chr(6).chr(0xEC)
                .pack('nn', 0, 0x0CCD).pack('nn', 0, 0x0666).$refId
                .NtpCheck::toNtp($t2 - 30).substr($packet, 40, 8).NtpCheck::toNtp($t2).NtpCheck::toNtp($t3);
        });
    }

    public function test_ntp_check_reports_the_server_and_its_offset(): void
    {
        $this->fakeNtp(skew: 1.5);
        $this->actingAsUser();

        $res = $this->postJson('/api/tools/ntp', ['target' => '192.0.2.123'])->assertOk();

        $this->assertTrue($res->json('answered'));
        $this->assertCount(3, $res->json('samples'));
        $best = $res->json('best');
        $this->assertSame(2, $best['stratum']);
        $this->assertSame('192.0.2.1', $best['reference']);
        $this->assertSame('none', $best['leap']);
        $this->assertSame(4, $best['version']);
        $this->assertEqualsWithDelta(1500, $best['offset_ms'], 20);
        $this->assertEqualsWithDelta(50.0, $best['root_delay_ms'], 0.01); // 0x0CCD / 65536 s
        $this->assertSame(64, $best['poll_s']);
        $this->assertNull($best['kiss']);
    }

    public function test_ntp_stratum_one_reference_and_kiss_of_death(): void
    {
        $this->fakeNtp(skew: 0, stratum: 1, refId: "GPS\0");
        $this->assertSame('GPS', (new NtpCheck)->check('192.0.2.1')['best']['reference']);

        $this->fakeNtp(skew: 0, stratum: 0, refId: 'RATE');
        $r = (new NtpCheck)->check('192.0.2.1');
        $this->assertCount(1, $r['samples']); // it said stop, so we did
        $this->assertSame(['code' => 'RATE', 'meaning' => 'rate limited: asked too often'], $r['best']['kiss']);
    }

    public function test_ntp_no_answer_or_a_stray_packet_is_reported_plainly(): void
    {
        NtpCheck::fakeTransport(fn (): ?string => null);
        $r = (new NtpCheck)->check('192.0.2.1');
        $this->assertFalse($r['answered']);
        $this->assertStringContainsString('UDP 123', $r['error']);

        // A reply that doesn't echo our transmit time isn't an answer to us.
        NtpCheck::fakeTransport(fn (): string => chr(0x24).str_repeat("\1", 47));
        $this->assertFalse((new NtpCheck)->check('192.0.2.1')['answered']);
    }

    public function test_lookup_tools_are_for_signed_in_unrestricted_operators(): void
    {
        $this->postJson('/api/tools/dns', ['name' => 'example.com'])->assertUnauthorized();
        $this->postJson('/api/tools/whois', ['query' => 'example.com'])->assertUnauthorized();
        $this->postJson('/api/tools/ntp', ['target' => '192.0.2.1'])->assertUnauthorized();

        $this->fakeNtp(skew: 0);
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->postJson('/api/tools/ntp', ['target' => '192.0.2.1'])->assertOk(); // an operator action, not admin-only
        $this->postJson('/api/tools/ntp', ['target' => 'bad;host'])->assertUnprocessable();
    }
}

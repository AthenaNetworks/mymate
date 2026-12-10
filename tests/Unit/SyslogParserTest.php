<?php

namespace Tests\Unit;

use App\Console\Commands\SyslogCommand;
use App\Services\Syslog\SourceResolver;
use App\Services\Syslog\SyslogParser;
use App\Services\Syslog\TcpFramer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SyslogParserTest extends TestCase
{
    /** @return array<string, array{string, int, int, ?string, ?string, string}> */
    public static function samples(): array
    {
        return [
            'linux bsd' => ['<38>Dec 10 12:00:01 web1 sshd[4242]: Accepted password for root from 10.0.0.9', 4, 6, 'web1', 'sshd', 'Accepted password for root from 10.0.0.9'],
            'single-digit day' => ['<13>Dec  1 09:05:00 host1 cron: job done', 1, 5, 'host1', 'cron', 'job done'],
            'routeros topics, no header' => ['<30>system,info,account user admin logged in from 10.0.0.5 via winbox', 3, 6, null, 'system,info,account', 'user admin logged in from 10.0.0.5 via winbox'],
            'routeros bsd header' => ['<28>Dec 10 12:00:00 CoreRouter firewall,info input: in:ether1 out:(unknown 0)', 3, 4, 'CoreRouter', 'firewall,info', 'input: in:ether1 out:(unknown 0)'],
            'cisco ios' => ['<189>123: Dec 10 12:00:00.123: %LINK-3-UPDOWN: Interface Gi0/1, changed state to down', 23, 5, null, '%LINK-3-UPDOWN', 'Interface Gi0/1, changed state to down'],
            'cisco unsynced clock' => ['<187>45: *Mar  1 00:01:02.003: %SYS-5-CONFIG_I: Configured from console', 23, 3, null, '%SYS-5-CONFIG_I', 'Configured from console'],
            'rfc3339 in bsd' => ['<14>2026-12-10T12:00:00.123+10:00 nas01 kernel: eth0 link up', 1, 6, 'nas01', 'kernel', 'eth0 link up'],
            'rfc5424 with sd' => ['<165>1 2026-12-10T22:14:15.003Z sw1.example.net evntslog 123 ID47 [exampleSDID@32473 iut="3" eventSource="Appl\\]ication"] An application event', 20, 5, 'sw1.example.net', 'evntslog', 'An application event'],
            'rfc5424 nil values + bom' => ["<34>1 2026-12-10T22:14:15Z - - - - - \u{FEFF}su root failed", 4, 2, null, null, 'su root failed'],
            'no pri' => ['just some text', 1, 5, null, null, 'just some text'],
            'pri out of range' => ['<999>hello', 1, 5, null, null, '<999>hello'],
        ];
    }

    #[DataProvider('samples')]
    public function test_parses(string $raw, int $facility, int $severity, ?string $host, ?string $program, string $message): void
    {
        $p = (new SyslogParser)->parse($raw);

        $this->assertSame($facility, $p['facility'], 'facility');
        $this->assertSame($severity, $p['severity'], 'severity');
        $this->assertSame($host, $p['hostname'], 'hostname');
        $this->assertSame($program, $p['program'], 'program');
        $this->assertSame($message, $p['message'], 'message');
    }

    public function test_cleans_control_characters_invalid_utf8_and_trailing_newline(): void
    {
        $p = (new SyslogParser)->parse("<13>app: bad \xff byte\x07 here\n\0");

        $this->assertSame('app', $p['program']);
        $this->assertTrue(mb_check_encoding($p['message'], 'UTF-8'));
        $this->assertStringNotContainsString("\x07", $p['message']);
        $this->assertStringEndsWith('here', $p['message']);
    }

    public function test_caps_message_length(): void
    {
        $p = (new SyslogParser)->parse('<13>app: '.str_repeat('é', 10000));

        $this->assertLessThanOrEqual(SyslogParser::MAX_MESSAGE_BYTES, strlen($p['message']));
        $this->assertTrue(mb_check_encoding($p['message'], 'UTF-8'));
    }

    public function test_tcp_framer_handles_octet_counting_and_newlines_across_chunks(): void
    {
        $f = new TcpFramer;
        $a = '<13>1 - - app - - - first';
        $b = '<13>app: second';

        $out = $f->push(strlen($a).' '.substr($a, 0, 5));
        $this->assertSame([], $out);
        $out = $f->push(substr($a, 5).$b."\n<13>app: thi");
        $this->assertSame([$a, $b], $out);
        $this->assertSame([], $f->push('rd'));
        $this->assertSame(['<13>app: third'], $f->push("\r\n"));
        $this->assertNull($f->flush());
    }

    public function test_tcp_framer_cuts_a_frame_that_never_ends_and_returns_leftovers_on_close(): void
    {
        $f = new TcpFramer;
        $out = $f->push(str_repeat('x', TcpFramer::MAX_FRAME + 10));

        $this->assertCount(1, $out);
        $this->assertSame(TcpFramer::MAX_FRAME, strlen($out[0]));
        $this->assertSame(str_repeat('x', 10), $f->flush());
    }

    public function test_peer_addresses_and_ip_normalising(): void
    {
        $this->assertSame('10.0.0.1', SyslogCommand::peerIp('10.0.0.1:514'));
        $this->assertSame('10.0.0.1', SyslogCommand::peerIp('tcp://10.0.0.1:50123'));
        $this->assertSame('2001:db8::1', SyslogCommand::peerIp('[2001:0db8::0001]:514'));
        $this->assertSame('10.0.0.7', SyslogCommand::peerIp('[::ffff:10.0.0.7]:514'));
        $this->assertSame('10.0.0.7', SourceResolver::normalise('::ffff:10.0.0.7'));
    }
}

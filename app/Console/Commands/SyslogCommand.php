<?php

namespace App\Console\Commands;

use App\Actions\Syslog\RecordSyslogHits;
use App\Actions\Syslog\StoreSyslogBatch;
use App\Services\Syslog\SourceResolver;
use App\Services\Syslog\SyslogParser;
use App\Services\Syslog\SyslogReceiver;
use App\Services\Syslog\SyslogRuleMatcher;
use App\Services\Syslog\TcpFramer;
use App\Support\EngineLog;
use Illuminate\Console\Command;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;

/**
 * The syslog receiver daemon (FR-41, see SYSLOG.md). Listens on UDP (and TCP unless turned off)
 * and hands every message to SyslogReceiver, which buffers, matches senders to devices and
 * bulk-writes. A long-running ReactPHP process like the agent hub; run it under supervisor or
 * systemd, and restart it after a backend change.
 *
 * UDP is read with PHP's own stream sockets on the event loop (no extra package): each wake-up
 * drains everything waiting, up to a cap so a flood can't starve the timers.
 */
class SyslogCommand extends Command
{
    protected $signature = 'mymate:syslog {--host= : Address to listen on (default MYMATE_SYSLOG_HOST)} {--port= : UDP/TCP port (default MYMATE_SYSLOG_PORT)} {--no-tcp : UDP only}';

    protected $description = 'Run the syslog receiver (devices send their logs here).';

    /** Datagrams read per wake-up before giving the loop back. */
    private const UDP_DRAIN = 1000;

    /** TCP senders at once. Each is a device streaming logs, so this is generous. */
    private const MAX_TCP_CONNECTIONS = 1024;

    private int $tcpConnections = 0;

    public function handle(): int
    {
        $host = (string) ($this->option('host') ?: config('mymate.syslog.host', '0.0.0.0'));
        $port = (int) ($this->option('port') ?: config('mymate.syslog.port', 5514));
        $tcp = ! $this->option('no-tcp') && (bool) config('mymate.syslog.tcp', true);
        $bind = str_contains($host, ':') ? "[{$host}]:{$port}" : "{$host}:{$port}";

        $receiver = new SyslogReceiver(
            app(SyslogParser::class),
            new SourceResolver,
            app(StoreSyslogBatch::class),
            ['host' => $host, 'port' => $port, 'tcp' => $tcp],
            max(1, (int) config('mymate.syslog.max_rate', 2000)),
            new SyslogRuleMatcher,
            app(RecordSyslogHits::class),
        );
        $loop = Loop::get();

        $udp = @stream_socket_server("udp://{$bind}", $errno, $errstr, STREAM_SERVER_BIND);
        if ($udp === false) {
            $this->error("syslog: can't listen on udp://{$bind}: {$errstr}");
            EngineLog::error('syslog receiver could not bind', ['bind' => "udp://{$bind}", 'error' => $errstr]);

            return self::FAILURE;
        }
        stream_set_blocking($udp, false);
        $loop->addReadStream($udp, function ($sock) use ($receiver, $loop): void {
            for ($i = 0; $i < self::UDP_DRAIN; $i++) {
                $data = @stream_socket_recvfrom($sock, 65535, 0, $peer);
                if ($data === false || $data === '') {
                    break;
                }
                $receiver->accept($data, self::peerIp((string) $peer));
            }
            if ($receiver->shouldFlush()) {
                $loop->futureTick(fn () => $receiver->flush());
            }
        });

        if ($tcp) {
            try {
                $server = new SocketServer("tcp://{$bind}", [], $loop);
            } catch (\Throwable $e) {
                $this->error("syslog: can't listen on tcp://{$bind}: {$e->getMessage()}");
                EngineLog::error('syslog receiver could not bind', ['bind' => "tcp://{$bind}", 'error' => $e->getMessage()]);

                return self::FAILURE;
            }
            $server->on('connection', fn (ConnectionInterface $c) => $this->onTcp($c, $receiver));
        }

        $loop->addPeriodicTimer(1.0, fn () => $receiver->tick());
        $receiver->publishStatus();

        // Write what's buffered before a restart (supervisor/systemd stop with SIGTERM).
        if (function_exists('pcntl_signal')) {
            foreach ([SIGTERM, SIGINT] as $signal) {
                $loop->addSignal($signal, function () use ($receiver, $loop): void {
                    $receiver->flush();
                    $loop->stop();
                });
            }
        }

        $this->info("syslog receiver listening on udp://{$bind}".($tcp ? " and tcp://{$bind}" : ''));
        EngineLog::info('syslog receiver started', ['bind' => $bind, 'tcp' => $tcp]);
        $loop->run();

        return self::SUCCESS;
    }

    private function onTcp(ConnectionInterface $conn, SyslogReceiver $receiver): void
    {
        if ($this->tcpConnections >= self::MAX_TCP_CONNECTIONS) {
            $conn->close();

            return;
        }
        $this->tcpConnections++;
        $ip = self::peerIp((string) $conn->getRemoteAddress());
        $framer = new TcpFramer;

        $conn->on('data', function (string $data) use ($framer, $receiver, $ip): void {
            foreach ($framer->push($data) as $message) {
                $receiver->accept($message, $ip);
            }
        });
        $conn->on('close', function () use ($framer, $receiver, $ip): void {
            $this->tcpConnections--;
            if (($rest = $framer->flush()) !== null) {
                $receiver->accept($rest, $ip);
            }
        });
        $conn->on('error', fn () => $conn->close());
    }

    /** "10.0.0.1:514", "tcp://10.0.0.1:514", "[2001:db8::1]:514" => the bare IP. */
    public static function peerIp(string $peer): string
    {
        $peer = preg_replace('#^[a-z]+://#', '', $peer) ?? $peer;
        if (preg_match('/^\[([^\]]+)\]/', $peer, $m)) {
            return SourceResolver::normalise($m[1]);
        }
        $colon = strrpos($peer, ':');
        if ($colon !== false && substr_count($peer, ':') === 1) {
            $peer = substr($peer, 0, $colon);
        }

        return SourceResolver::normalise($peer);
    }
}

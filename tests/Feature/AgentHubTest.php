<?php

namespace Tests\Feature;

use App\Console\Commands\Agent\AgentHubCommand;
use App\Enums\AgentStatus;
use App\Jobs\IngestAgentPayloadJob;
use App\Models\Agent;
use App\Models\Subnet;
use App\Services\Agent\AgentReleases;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\Loop;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeAgentSocket;
use Tests\TestCase;

/**
 * The agent hub's handling of one connection, driven without sockets: a FakeAgentSocket is
 * handed to the hub's own connection handler, so the HTTP upgrade, the WebSocket deframing and
 * the message handlers all run for real.
 *
 * The hub is ONE process serving every agent, so the load-bearing rule is that nothing a single
 * agent sends may stop it: odd field values are tidied or ignored, and anything that still goes
 * wrong costs that agent its connection, never the hub.
 */
class AgentHubTest extends TestCase
{
    use RefreshDatabase;

    private AgentHubCommand $hub;

    protected function setUp(): void
    {
        parent::setUp();
        // handle() would bind a port and run the loop; the connection handler only needs this.
        $this->hub = $this->app->make(AgentHubCommand::class);
        (new ReflectionProperty($this->hub, 'negotiator'))
            ->setValue($this->hub, new ServerNegotiator(new RequestVerifier, new HttpFactory));
    }

    /**
     * An enrolled agent dials in and completes the WebSocket handshake.
     *
     * @return array{0: Agent, 1: FakeAgentSocket}
     */
    private function connect(string $name = 'Site A'): array
    {
        [$agent, $token] = Agent::enrol($name);
        $socket = new FakeAgentSocket;
        (new ReflectionMethod($this->hub, 'onConnection'))->invoke($this->hub, $socket);
        $socket->receive("GET /agent HTTP/1.1\r\nHost: hub.test\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n"
            ."Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\n"
            ."Authorization: Bearer {$token}\r\n\r\n");
        $this->assertStringStartsWith('HTTP/1.1 101', $socket->written);
        $socket->written = '';

        return [$agent, $socket];
    }

    /**
     * The start of a masked text frame that says $length bytes of payload follow, with only the
     * first few of them: what the hub sees when a huge frame starts to arrive.
     */
    private function startOfFrame(int $length, bool $final = true, int $opcode = Frame::OP_TEXT): string
    {
        return chr(($final ? 0x80 : 0) | $opcode).chr(0x80 | 127).pack('J', $length).'mask'.str_repeat('x', 200);
    }

    /** The close code and reason of the WebSocket close frame the hub wrote, or null. */
    private function closeSent(FakeAgentSocket $socket): ?array
    {
        if (strlen($socket->written) < 4 || ord($socket->written[0]) !== (0x80 | Frame::OP_CLOSE)) {
            return null;
        }

        return [unpack('n', substr($socket->written, 2, 2))[1], substr($socket->written, 4)];
    }

    /** Route the engine log channel to an in-memory Monolog handler for assertions. */
    private function captureEngineLog(): TestHandler
    {
        $handler = new TestHandler;
        Log::extend('mymate_capture', fn () => new Monolog('mymate', [$handler]));
        config(['logging.channels.mymate_capture' => ['driver' => 'mymate_capture']]);
        config(['mymate.log_channel' => 'mymate_capture']);

        return $handler;
    }

    // --- Well-formed messages are handled as they always were -------------------------------

    public function test_hello_and_upgrade_status_are_recorded(): void
    {
        [$agent, $socket] = $this->connect();
        $this->assertSame(AgentStatus::Online, $agent->fresh()->status);

        $socket->send(['type' => 'hello', 'version' => 'v1.10.0', 'platform' => 'linux/arm64', 'name' => 'Site A', 'capabilities' => ['neighbors', 'upgrade']]);
        $agent->refresh();
        $this->assertSame('v1.10.0', $agent->version);
        $this->assertSame('linux/arm64', $agent->platform);
        $this->assertSame(['neighbors', 'upgrade'], $agent->capabilities);

        $socket->send(['type' => 'upgrade_status', 'stage' => 'failed', 'version' => 'v1.11.0', 'message' => 'checksum mismatch']);
        $agent->refresh();
        $this->assertSame('failed', $agent->upgrade_status);
        $this->assertSame('v1.11.0', $agent->upgrade_version);
        $this->assertSame('checksum mismatch', $agent->upgrade_message);
        $this->assertNotNull($agent->upgrade_at);

        // A stage with nothing to say clears the message, as before.
        $socket->send(['type' => 'upgrade_status', 'stage' => 'done', 'version' => 'v1.11.0']);
        $agent->refresh();
        $this->assertSame('done', $agent->upgrade_status);
        $this->assertNull($agent->upgrade_message);

        $this->assertFalse($socket->closed);
    }

    // agent/COMPATIBILITY.md: an agent from before capabilities sends none, and unknown message
    // types and stages are ignored rather than fatal.
    public function test_an_older_agents_hello_and_unknown_messages_are_accepted(): void
    {
        [$agent, $socket] = $this->connect();

        $socket->send(['type' => 'hello', 'version' => 'v1.2.0', 'platform' => 'linux/amd64', 'name' => 'Site A']);
        $socket->send(['type' => 'something_newer', 'payload' => ['x' => 1]]);
        $socket->send(['type' => 'upgrade_status', 'stage' => 'a_stage_from_the_future', 'version' => 'v9']);
        $socket->receive(FakeAgentSocket::frame('not json at all'));

        $agent->refresh();
        $this->assertSame('v1.2.0', $agent->version);
        $this->assertSame([], $agent->capabilities);
        $this->assertNull($agent->upgrade_status);
        $this->assertFalse($socket->closed);
    }

    public function test_scan_progress_is_recorded_for_the_agents_own_subnet_only(): void
    {
        [$agent, $socket] = $this->connect();
        $own = Subnet::factory()->create(['agent_id' => $agent->id]);
        $other = Subnet::factory()->create(['agent_id' => Agent::factory()->create()->id]);

        $socket->send(['type' => 'scan_start', 'subnet_id' => $own->id, 'total' => 254]);
        $this->assertNotNull($own->fresh()->scanning_since);
        $this->assertSame([254, 0, 0], [$own->fresh()->scan_total, $own->fresh()->scan_swept, $own->fresh()->scan_found]);

        $socket->send(['type' => 'scan_progress', 'subnet_id' => $own->id, 'total' => 254, 'swept' => 100, 'found' => 3]);
        $socket->send(['type' => 'scan_progress', 'subnet_id' => $other->id, 'total' => 254, 'swept' => 100, 'found' => 3]);

        $this->assertSame([254, 100, 3], [$own->fresh()->scan_total, $own->fresh()->scan_swept, $own->fresh()->scan_found]);
        $this->assertNull($other->fresh()->scanning_since);
        $this->assertFalse($socket->closed);
    }

    // --- Odd field values are tidied or ignored, not fatal ----------------------------------

    public function test_an_overlong_version_or_platform_is_cut_to_fit_its_column(): void
    {
        [$agent, $socket] = $this->connect();

        $socket->send(['type' => 'hello', 'version' => str_repeat('v', 300), 'platform' => str_repeat('p', 300)]);

        $agent->refresh();
        $this->assertSame(str_repeat('v', 255), $agent->version);
        $this->assertSame(str_repeat('p', 255), $agent->platform);
        $this->assertFalse($socket->closed);
    }

    public function test_a_nul_byte_in_a_hello_is_dropped(): void
    {
        [$agent, $socket] = $this->connect();

        $socket->send(['type' => 'hello', 'version' => "v1.10.0\0", 'platform' => "linux\0/arm64", 'capabilities' => ['upgrade', "neigh\0bors"]]);

        $agent->refresh();
        $this->assertSame('v1.10.0', $agent->version);
        $this->assertSame('linux/arm64', $agent->platform);
        $this->assertSame(['upgrade'], $agent->capabilities);
        $this->assertFalse($socket->closed);
    }

    public function test_hello_fields_of_the_wrong_type_are_ignored(): void
    {
        [$agent, $socket] = $this->connect();

        $socket->send(['type' => 'hello', 'version' => ['v1.10.0'], 'platform' => ['os' => 'linux'], 'capabilities' => ['upgrade', ['nested'], 7]]);

        $agent->refresh();
        $this->assertNull($agent->version);
        $this->assertNull($agent->platform);
        $this->assertSame(['upgrade'], $agent->capabilities);
        $this->assertFalse($socket->closed);
    }

    public function test_an_endless_capability_list_is_cut_short(): void
    {
        [$agent, $socket] = $this->connect();

        $socket->send(['type' => 'hello', 'version' => 'v1.10.0', 'platform' => 'linux/arm64',
            'capabilities' => array_map(fn (int $i) => "cap{$i}", range(1, 500))]);

        $this->assertCount(32, $agent->fresh()->capabilities);
        $this->assertSame('cap1', $agent->fresh()->capabilities[0]);
        $this->assertFalse($socket->closed);
    }

    public function test_an_upgrade_status_with_fields_of_the_wrong_type_is_tolerated(): void
    {
        [$agent, $socket] = $this->connect();

        // Not a stage at all: nothing recorded.
        $socket->send(['type' => 'upgrade_status', 'stage' => ['x']]);
        $this->assertNull($agent->fresh()->upgrade_status);

        // A real stage with junk beside it: the stage counts, the junk doesn't.
        $socket->send(['type' => 'upgrade_status', 'stage' => 'failed', 'version' => ['x'], 'message' => ['why' => 'y']]);
        $agent->refresh();
        $this->assertSame('failed', $agent->upgrade_status);
        $this->assertNull($agent->upgrade_version);
        $this->assertNull($agent->upgrade_message);

        // Too long / with a NUL: cut to the column, NUL dropped.
        $socket->send(['type' => 'upgrade_status', 'stage' => 'rolled_back', 'version' => "v1.11.0\0", 'message' => str_repeat('m', 600)."\0"]);
        $agent->refresh();
        $this->assertSame('rolled_back', $agent->upgrade_status);
        $this->assertSame('v1.11.0', $agent->upgrade_version);
        $this->assertSame(str_repeat('m', 500), $agent->upgrade_message);

        $this->assertFalse($socket->closed);
    }

    public function test_an_snmp_test_reply_with_fields_of_the_wrong_type_is_tolerated(): void
    {
        [$agent, $socket] = $this->connect();

        $socket->send(['type' => 'snmp_test_result', 'request_id' => ['x']]);

        // A reply the server IS waiting for, with a junk error beside real values.
        Cache::put('agent:snmp-test:abc:agent', $agent->id, 60);
        $socket->send(['type' => 'snmp_test_result', 'request_id' => 'abc', 'error' => ['boom'], 'values' => ['1', 2, ['x']]]);

        $this->assertSame(['values' => ['1', '2']], Cache::get('agent:snmp-test:abc'));
        $this->assertFalse($socket->closed);
    }

    public function test_scan_progress_with_counters_that_are_not_numbers_is_tolerated(): void
    {
        [$agent, $socket] = $this->connect();
        $subnet = Subnet::factory()->create(['agent_id' => $agent->id]);
        $other = Subnet::factory()->create(['agent_id' => Agent::factory()->create()->id]);

        $socket->send(['type' => 'scan_start', 'subnet_id' => $subnet->id, 'total' => 'x']);
        $this->assertNotNull($subnet->fresh()->scanning_since);
        $this->assertNull($subnet->fresh()->scan_total);

        // Too big for the column, and not numbers at all.
        $socket->send(['type' => 'scan_progress', 'subnet_id' => $subnet->id, 'total' => 99999999999, 'swept' => 99999999999, 'found' => ['x']]);
        $this->assertSame([null, 0, 0], [$subnet->fresh()->scan_total, $subnet->fresh()->scan_swept, $subnet->fresh()->scan_found]);

        // Someone else's subnet, or no usable id: nothing happens (and nothing blows up).
        $socket->send(['type' => 'scan_progress', 'subnet_id' => $other->id, 'total' => 'x']);
        $socket->send(['type' => 'scan_progress', 'subnet_id' => ['x'], 'total' => 5]);
        $socket->send(['type' => 'scan_progress', 'subnet_id' => -1, 'total' => 5]);
        $this->assertNull($other->fresh()->scanning_since);
        $this->assertNull($subnet->fresh()->scan_total);

        // ...and the next well-formed one still lands.
        $socket->send(['type' => 'scan_progress', 'subnet_id' => $subnet->id, 'total' => '254', 'swept' => 100, 'found' => 3]);
        $this->assertSame([254, 100, 3], [$subnet->fresh()->scan_total, $subnet->fresh()->scan_swept, $subnet->fresh()->scan_found]);
        $this->assertFalse($socket->closed);
    }

    // --- Whatever still goes wrong costs one connection, not the hub -------------------------

    public function test_a_message_that_cannot_be_handled_drops_only_that_agents_connection(): void
    {
        [$bad, $badSocket] = $this->connect('Bad');
        [$good, $goodSocket] = $this->connect('Good');
        $log = $this->captureEngineLog();

        // Any failure will do - here the cache store is down when the reply is looked up.
        Cache::shouldReceive('get')->andThrow(new \RuntimeException('cache store is down'));
        // The second frame arrives in the same read as the one that fails: it isn't handled.
        $badSocket->receive(
            FakeAgentSocket::frame((string) json_encode(['type' => 'snmp_test_result', 'request_id' => 'PAYLOAD-MARKER-1234']))
            .FakeAgentSocket::frame((string) json_encode(['type' => 'hello', 'version' => 'v-after-the-failure']))
        );

        // That agent is disconnected and shown offline...
        $this->assertTrue($badSocket->closed);
        $this->assertSame(AgentStatus::Offline, $bad->fresh()->status);
        $this->assertNull($bad->fresh()->version);

        // ...the hub and everyone else carry on...
        $this->assertFalse($goodSocket->closed);
        $goodSocket->send(['type' => 'hello', 'version' => 'v1.10.0', 'platform' => 'linux/amd64']);
        $this->assertSame('v1.10.0', $good->fresh()->version);
        $this->assertSame(AgentStatus::Online, $good->fresh()->status);

        // ...and the log says who and what, without the message itself.
        $record = collect($log->getRecords())->map->toArray()->first(fn (array $r) => ($r['context']['exception'] ?? null) === \RuntimeException::class);
        $this->assertNotNull($record, 'expected the dropped connection to be logged');
        $this->assertSame($bad->id, $record['context']['id']);
        $this->assertSame('snmp_test_result', $record['context']['type']);
        $this->assertSame('cache store is down', $record['context']['error']);
        $this->assertStringNotContainsString('PAYLOAD-MARKER-1234', $record['message'].json_encode($record['context']));
    }

    public function test_a_keepalive_that_cannot_be_handled_drops_only_that_agents_connection(): void
    {
        [$bad, $badSocket] = $this->connect('Bad');
        [$good, $goodSocket] = $this->connect('Good');

        // The pong handler caches the link latency; make that fail.
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('cache store is down'));
        $badSocket->receive(FakeAgentSocket::frame('mm:'.((int) (microtime(true) * 1000) - 20), Frame::OP_PONG));

        $this->assertTrue($badSocket->closed);
        $this->assertSame(AgentStatus::Offline, $bad->fresh()->status);

        $this->assertFalse($goodSocket->closed);
        $goodSocket->send(['type' => 'hello', 'version' => 'v1.10.0', 'platform' => 'linux/amd64']);
        $this->assertSame('v1.10.0', $good->fresh()->version);
    }

    public function test_a_reconnect_after_being_dropped_works(): void
    {
        [$agent, $token] = Agent::enrol('Site A');
        $handshake = "GET /agent HTTP/1.1\r\nHost: hub.test\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n"
            ."Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\n"
            ."Authorization: Bearer {$token}\r\n\r\n";

        $first = new FakeAgentSocket;
        (new ReflectionMethod($this->hub, 'onConnection'))->invoke($this->hub, $first);
        $first->receive($handshake);

        Cache::shouldReceive('get')->once()->andThrow(new \RuntimeException('cache store is down'));
        $first->send(['type' => 'snmp_test_result', 'request_id' => 'abc']);
        $this->assertTrue($first->closed);
        $this->assertSame(AgentStatus::Offline, $agent->fresh()->status);

        $second = new FakeAgentSocket;
        (new ReflectionMethod($this->hub, 'onConnection'))->invoke($this->hub, $second);
        $second->receive($handshake);
        $second->send(['type' => 'hello', 'version' => 'v1.10.0', 'platform' => 'linux/amd64']);

        $this->assertFalse($second->closed);
        $this->assertSame(AgentStatus::Online, $agent->fresh()->status);
        $this->assertSame('v1.10.0', $agent->fresh()->version);
    }

    // --- Message size: explicit limits, never the library's "a quarter of memory_limit" ------

    public function test_a_frame_announced_over_the_limit_closes_that_connection_before_it_is_buffered(): void
    {
        config(['mymate.agents.max_message_mb' => 1]);
        [$big, $bigSocket] = $this->connect('Big');
        [$good, $goodSocket] = $this->connect('Good');
        $log = $this->captureEngineLog();

        // One byte over 1 MiB, of which only the first 200 bytes have arrived.
        $bigSocket->receive($this->startOfFrame(1024 * 1024 + 1));

        // Told why (1009 = message too big) and disconnected; nothing waits for the rest.
        $this->assertSame(Frame::CLOSE_TOO_BIG, $this->closeSent($bigSocket)[0] ?? null);
        $this->assertTrue($bigSocket->closed);
        $this->assertSame(AgentStatus::Offline, $big->fresh()->status);
        $this->assertTrue(collect($log->getRecords())->map->toArray()->contains(
            fn (array $r) => ($r['context']['id'] ?? null) === $big->id && ($r['context']['code'] ?? null) === Frame::CLOSE_TOO_BIG
        ), 'expected the refusal to be logged against the agent');

        // Everyone else carries on.
        $this->assertFalse($goodSocket->closed);
        $goodSocket->send(['type' => 'hello', 'version' => 'v1.10.0', 'platform' => 'linux/amd64']);
        $this->assertSame('v1.10.0', $good->fresh()->version);
    }

    public function test_the_limit_applies_to_a_message_split_over_several_frames(): void
    {
        config(['mymate.agents.max_message_mb' => 1]);
        [, $socket] = $this->connect();

        // 600 KiB is fine on its own...
        $socket->receive(FakeAgentSocket::frame(str_repeat('a', 600 * 1024), Frame::OP_TEXT, final: false));
        $this->assertFalse($socket->closed);

        // ...but a second 600 KiB of the same message takes it past 1 MiB.
        $socket->receive($this->startOfFrame(600 * 1024, final: true, opcode: Frame::OP_CONTINUE));
        $this->assertSame(Frame::CLOSE_TOO_BIG, $this->closeSent($socket)[0] ?? null);
        $this->assertTrue($socket->closed);
    }

    public function test_the_default_limit_is_32_mib(): void
    {
        $this->assertSame(32, config('mymate.agents.max_message_mb'));

        [, $atLimit] = $this->connect('At the limit');
        $atLimit->receive($this->startOfFrame(32 * 1024 * 1024));
        $this->assertFalse($atLimit->closed);

        [, $over] = $this->connect('Over it');
        $over->receive($this->startOfFrame(32 * 1024 * 1024 + 1));
        $this->assertTrue($over->closed);
    }

    // agent/COMPATIBILITY.md: an agent sends a whole result as ONE message, however big the site.
    // A few MiB of neighbour tables, in the ~4 KiB frames the agent's WebSocket library writes,
    // must arrive whole.
    public function test_a_large_result_under_the_limit_is_queued_whole(): void
    {
        Queue::fake();
        [$agent, $socket] = $this->connect();

        $hosts = [];
        for ($i = 0; $i < 20000; $i++) {
            $hosts[] = ['.id' => '*'.dechex($i), 'mac-address' => sprintf('D4:CA:6D:%06X', $i), 'on-interface' => 'sfp-sfpplus1', 'bridge' => 'bridge', 'dynamic' => 'true'];
        }
        $payload = ['pings' => [['device_id' => 1, 'up' => true]], 'discovery' => [['device_id' => 1, 'neighbors' => ['routeros_fdb' => $hosts]]]];
        $json = (string) json_encode(['type' => 'result', 'payload' => $payload]);
        $this->assertGreaterThan(2 * 1024 * 1024, strlen($json));

        $parts = str_split($json, 4096);
        $wire = '';
        foreach ($parts as $i => $part) {
            $wire .= FakeAgentSocket::frame($part, $i === 0 ? Frame::OP_TEXT : Frame::OP_CONTINUE, final: $i === count($parts) - 1);
        }
        foreach (str_split($wire, 65536) as $chunk) {
            $socket->receive($chunk);
        }

        $this->assertFalse($socket->closed);
        Queue::assertPushed(IngestAgentPayloadJob::class, fn (IngestAgentPayloadJob $job) => $job->agentId === $agent->id
            && $job->kind === IngestAgentPayloadJob::RESULTS && $job->payload === $payload);
    }

    // --- WebSocket closes: the agent's own, and ones the deframer raises ---------------------

    public function test_an_agents_close_frame_is_answered_and_ends_the_connection(): void
    {
        [$agent, $socket] = $this->connect();

        $socket->receive(FakeAgentSocket::frame(pack('n', Frame::CLOSE_NORMAL), Frame::OP_CLOSE));

        $this->assertSame(Frame::CLOSE_NORMAL, $this->closeSent($socket)[0] ?? null);
        $this->assertTrue($socket->closed);
        $this->assertSame(AgentStatus::Offline, $agent->fresh()->status);
    }

    public function test_a_frame_that_breaks_the_protocol_ends_the_connection(): void
    {
        [, $socket] = $this->connect();

        // Not masked, which a client's frames must be. The hello behind it is never handled.
        $socket->receive((new Frame('{"type":"hello","version":"v-unmasked"}', true, Frame::OP_TEXT))->getContents()
            .FakeAgentSocket::frame((string) json_encode(['type' => 'hello', 'version' => 'v-after'])));

        $this->assertSame(Frame::CLOSE_PROTOCOL, $this->closeSent($socket)[0] ?? null);
        $this->assertTrue($socket->closed);
        $this->assertDatabaseMissing('agents', ['version' => 'v-unmasked']);
        $this->assertDatabaseMissing('agents', ['version' => 'v-after']);
    }

    // --- The upgrade binary download on the same port ----------------------------------------

    public function test_a_binary_download_is_served_once_however_much_more_the_client_sends(): void
    {
        $storage = sys_get_temp_dir().'/agent-hub-test-'.uniqid();
        $this->app->useStoragePath($storage);
        try {
            $releases = app(AgentReleases::class);
            $binary = random_bytes(200_000);
            File::ensureDirectoryExists($releases->dir('v1.10.0', 'linux/amd64'));
            file_put_contents($releases->binaryPath('v1.10.0', 'linux/amd64'), $binary);

            [, $token] = Agent::enrol('Site A');
            $socket = new FakeAgentSocket;
            (new ReflectionMethod($this->hub, 'onConnection'))->invoke($this->hub, $socket);
            $lookups = 0;
            \DB::listen(function ($query) use (&$lookups) {
                $lookups += (int) str_contains($query->sql, '"token_hash"');
            });

            $socket->receive("GET /agent/binary/v1.10.0/linux_amd64 HTTP/1.1\r\nHost: hub.test\r\nAuthorization: Bearer {$token}\r\n\r\n");
            // The client keeps talking while the file is on its way.
            $socket->receive('more');
            $socket->receive("\r\n\r\n");
            $socket->receive(str_repeat('x', 70000));
            Loop::run(); // let the file stream out

            // One token check, one response, one copy of the file.
            $this->assertSame(1, $lookups);
            $this->assertSame(1, substr_count($socket->written, 'HTTP/1.1 200 OK'));
            [$head, $body] = explode("\r\n\r\n", $socket->written, 2);
            $this->assertStringContainsString('X-Content-SHA256: '.hash('sha256', $binary), $head);
            $this->assertTrue($body === $binary, 'expected exactly one copy of the binary');
            $this->assertTrue($socket->closed);
        } finally {
            File::deleteDirectory($storage);
        }
    }

    public function test_a_refused_request_is_answered_once(): void
    {
        $socket = new FakeAgentSocket;
        (new ReflectionMethod($this->hub, 'onConnection'))->invoke($this->hub, $socket);

        $socket->receive("GET /agent HTTP/1.1\r\nHost: hub.test\r\nAuthorization: Bearer mma_not-a-token\r\n\r\n");

        $this->assertStringStartsWith('HTTP/1.1 401', $socket->written);
        $this->assertTrue($socket->closed);
    }
}

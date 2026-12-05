<?php

namespace Tests\Feature;

use App\Console\Commands\Agent\AgentHubCommand;
use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\Subnet;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\RFC6455\Messaging\Frame;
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
}

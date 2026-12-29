<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\AlertMessages;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\MessageFormat;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Link;
use App\Models\MaintenanceWindow;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TrunkAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://mate.test']);
        Http::fake();
    }

    /** @param  list<string>  $ports */
    private function trunk(Device $device, string $name, array $ports, array $attrs = []): NetworkInterface
    {
        $index = (int) $device->interfaces()->max('if_index');
        $trunk = NetworkInterface::factory()->create([
            'device_id' => $device->id, 'name' => $name, 'description' => null, 'if_index' => ++$index, 'oper_status' => 'up',
            'speed_mbps' => 10_000 * count($ports), 'is_aggregate' => true, 'members_complete' => true, 'trunk_seen_up_at' => now()->subDay(), ...$attrs,
        ]);
        foreach ($ports as $port) {
            NetworkInterface::factory()->create([
                'device_id' => $device->id, 'name' => $port, 'description' => null, 'if_index' => ++$index, 'oper_status' => 'up',
                'speed_mbps' => 10_000, 'aggregate_interface_id' => $trunk->id,
            ]);
        }

        return $trunk;
    }

    private function port(Device $device, string $name): NetworkInterface
    {
        return $device->interfaces()->where('name', $name)->sole();
    }

    private function set(Device $device, string $name, string $status): void
    {
        $this->port($device, $name)->update(['oper_status' => $status]);
    }

    /** @param  list<string>  $ports */
    private function heard(Device $device, string $port, ?string $name, array $ports, ?Device $remote, ?string $key = null): void
    {
        DB::table('neighbor_sightings')->insert([
            'device_id' => $device->id, 'interface_id' => $this->port($device, $port)->id, 'local_port' => $port,
            'identity' => sha1($key ?? $port.$name.implode($ports)), 'protocol' => 'lldp', 'remote_name' => $name, 'remote_ports' => json_encode($ports),
            'remote_device_id' => $remote?->id, 'first_seen_at' => now()->subDay(), 'last_seen_at' => now(),
        ]);
    }

    /** Two switches with a two-cable trunk between them, each hearing the other. @return array{Device, Device} */
    private function pair(): array
    {
        $a = Device::factory()->create(['name' => 'core-1', 'mgmt_ip' => '10.0.0.1', 'status' => DeviceStatus::Up, 'monitored' => true]);
        $b = Device::factory()->create(['name' => 'tor-1', 'mgmt_ip' => '10.0.0.2', 'status' => DeviceStatus::Up, 'monitored' => true]);
        $this->trunk($a, 'Trk1', ['1/A1', '2/A1']);
        $this->trunk($b, 'bond1', ['sfp1', 'sfp2']);
        foreach ([['1/A1', 'sfp1'], ['2/A1', 'sfp2']] as [$p, $q]) {
            $this->heard($a, $p, 'tor-1', ["bridge/bond1/{$q}", $q], $b);
            $this->heard($b, $q, 'core-1', [$p], $a);
        }

        return [$a, $b];
    }

    private function unplug(Device $a, Device $b, int $cable): void
    {
        $this->set($a, "{$cable}/A1", 'down');
        $this->set($b, "sfp{$cable}", 'down');
    }

    private function plug(Device $a, Device $b, int $cable): void
    {
        $this->set($a, "{$cable}/A1", 'up');
        $this->set($b, "sfp{$cable}", 'up');
    }

    private function policy(array $params = [], ?array $scope = null, array $attrs = []): AlertPolicy
    {
        $policy = AlertPolicy::create(['name' => 'Trunks', 'condition' => AlertCondition::TrunkPorts, 'params' => $params, 'scope' => $scope, 'enabled' => true, ...$attrs]);
        $policy->transports()->attach(AlertTransport::first() ?? AlertTransport::factory()->create());

        return $policy;
    }

    private function evaluate(): void
    {
        app(EvaluateAlerts::class)();
    }

    /** @return array<string, string> open dedupe key => status */
    private function open(): array
    {
        return AlertEvent::whereIn('status', ['pending', 'firing', 'resolving'])->orderBy('id')->pluck('status', 'dedupe_key')->all();
    }

    private function key(Device $device, string $trunk): string
    {
        return "device:{$device->id}:iface:{$this->port($device, $trunk)->id}:trunk";
    }

    public function test_a_lost_cable_is_one_alert_naming_both_ends(): void
    {
        [$a, $b] = $this->pair();
        $this->policy();
        $this->evaluate();
        $this->assertSame([], $this->open());

        $this->unplug($a, $b, 2);
        $this->port($a, 'Trk1')->update(['speed_mbps' => 10_000]);
        $this->evaluate();

        $this->assertSame([$this->key($a, 'Trk1') => 'firing'], $this->open());
        $this->assertSame('Trunk Trk1 on core-1 (10.0.0.1) lost a port: 1 of 2 ports up, 10G of 20G. Down: 2/A1 to tor-1 bond1 sfp2.', AlertEvent::sole()->message);
        Http::assertSentCount(1);

        $this->plug($a, $b, 2);
        $this->evaluate();
        $this->assertSame([], $this->open());
        Http::assertSentCount(2);
    }

    public function test_losing_the_last_port_is_sent_as_critical_and_recovers_once(): void
    {
        [$a, $b] = $this->pair();
        $this->policy();
        $this->unplug($a, $b, 2);
        $this->evaluate();

        $this->unplug($a, $b, 1);
        $this->set($a, 'Trk1', 'down');
        $this->set($b, 'bond1', 'down');
        $this->evaluate();
        $key = $this->key($a, 'Trk1');
        $this->assertSame([$key => 'firing', "{$key}:down" => 'firing'], $this->open());
        $this->assertStringStartsWith('Critical: trunk Trk1 on core-1 (10.0.0.1) is down, 0 of 2 ports up.', AlertEvent::firstWhere('dedupe_key', "{$key}:down")->message);
        Http::assertSentCount(2);

        foreach ([1, 2] as $n) {
            $this->plug($a, $b, $n);
        }
        $this->set($a, 'Trk1', 'up');
        $this->set($b, 'bond1', 'up');
        $this->evaluate();
        $this->assertSame([], $this->open());
        Http::assertSentCount(3);
    }

    public function test_one_port_back_after_none_recovers_the_critical_and_keeps_the_warning(): void
    {
        [$a, $b] = $this->pair();
        $this->policy();
        foreach ([1, 2] as $n) {
            $this->unplug($a, $b, $n);
        }
        $this->evaluate();
        $key = $this->key($a, 'Trk1');
        $this->assertSame(["{$key}:down" => 'firing'], $this->open());

        $this->plug($a, $b, 1);
        $this->evaluate();
        $this->assertSame([$key => 'firing'], $this->open());
    }

    public function test_expected_ports_on_either_end_count_for_both(): void
    {
        [$a, $b] = $this->pair();
        $this->policy();
        $this->unplug($a, $b, 2);
        $this->port($b, 'bond1')->update(['expected_members' => 1]);
        $this->evaluate();
        $this->assertSame([], $this->open());

        // Below what was expected is still a problem.
        $this->unplug($a, $b, 1);
        $this->evaluate();
        $this->assertSame([$this->key($a, 'Trk1').':down' => 'firing'], $this->open());
    }

    public function test_a_trunk_never_seen_up_is_left_alone(): void
    {
        $sw = Device::factory()->create(['status' => DeviceStatus::Up, 'monitored' => true]);
        $trunk = $this->trunk($sw, 'Trk9', ['A1', 'A2'], ['oper_status' => 'down', 'trunk_seen_up_at' => null]);
        $trunk->members()->update(['oper_status' => 'down']);
        $this->policy();
        $this->evaluate();
        $this->assertSame([], $this->open());

        $trunk->update(['trunk_seen_up_at' => now()]);
        $this->evaluate();
        $this->assertSame([$this->key($sw, 'Trk9').':down' => 'firing'], $this->open());
    }

    public function test_the_other_end_speaks_when_the_first_cannot(): void
    {
        [$a, $b] = $this->pair();
        $this->unplug($a, $b, 2);

        // Paused.
        $policy = $this->policy();
        $a->update(['monitored' => false]);
        $this->evaluate();
        $this->assertSame([$this->key($b, 'bond1') => 'firing'], $this->open());

        // Back: the end that told someone keeps the alert.
        $a->update(['monitored' => true]);
        $this->evaluate();
        $this->assertSame([$this->key($b, 'bond1') => 'firing'], $this->open());
        Http::assertSentCount(1);
        $policy->delete();
        AlertEvent::query()->delete();

        // Outside the policy.
        $policy = $this->policy(scope: ['type' => 'devices', 'device_ids' => [$b->id]]);
        $this->evaluate();
        $this->assertSame([$this->key($b, 'bond1') => 'firing'], $this->open());
        $policy->delete();
        AlertEvent::query()->delete();

        // In maintenance.
        MaintenanceWindow::factory()->create(['scope' => ['type' => 'devices', 'device_ids' => [$a->id]], 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $this->policy();
        $this->evaluate();
        $this->assertSame([$this->key($b, 'bond1') => 'firing'], $this->open());
    }

    public function test_a_narrower_policy_on_one_end_is_the_only_one_to_report(): void
    {
        [$a, $b] = $this->pair();
        $this->unplug($a, $b, 2);
        $this->policy();
        $narrow = $this->policy(scope: ['type' => 'devices', 'device_ids' => [$b->id]]);
        $this->evaluate();
        $this->assertSame([$narrow->id], AlertEvent::pluck('alert_policy_id')->all());
    }

    public function test_the_alert_is_held_while_its_device_is_down(): void
    {
        [$a, $b] = $this->pair();
        $this->policy();
        $this->unplug($a, $b, 2);
        $this->evaluate();

        $a->update(['status' => DeviceStatus::Down]);
        $this->unplug($a, $b, 1);
        $this->evaluate();
        $this->assertSame([$this->key($a, 'Trk1') => 'firing'], $this->open());
        Http::assertSentCount(1);
    }

    public function test_it_says_when_the_far_device_is_down(): void
    {
        [$a, $b] = $this->pair();
        $this->policy();
        foreach ([1, 2] as $n) {
            $this->unplug($a, $b, $n);
        }
        $b->update(['status' => DeviceStatus::Down]);
        $this->evaluate();
        $this->assertStringEndsWith('tor-1 at the other end is down.', AlertEvent::sole()->message);
    }

    public function test_it_waits_out_the_policys_hold_time(): void
    {
        [$a, $b] = $this->pair();
        $this->policy(['duration_minutes' => 3]);
        $this->unplug($a, $b, 2);
        $this->evaluate();
        $this->assertSame([$this->key($a, 'Trk1') => 'pending'], $this->open());
        Http::assertNothingSent();
        $this->travel(4)->minutes();
        $this->evaluate();
        $this->assertSame([$this->key($a, 'Trk1') => 'firing'], $this->open());
    }

    public function test_a_port_filter_picks_a_trunk_by_its_member_ports_too(): void
    {
        [$a, $b] = $this->pair();
        $this->unplug($a, $b, 2);
        $this->port($a, '1/A1')->update(['description' => 'uplink tor']);
        $policy = $this->policy(['interfaces' => ['mode' => 'match', 'match' => 'server*']]);
        $this->evaluate();
        $this->assertSame([], $this->open());
        $policy->update(['params' => ['interfaces' => ['mode' => 'match', 'match' => 'uplink*']]]);
        $this->evaluate();
        $this->assertSame([$this->key($a, 'Trk1') => 'firing'], $this->open());
    }

    public function test_a_firewall_pairs_two_trunks_are_two_alerts_naming_the_unit(): void
    {
        $core = Device::factory()->create(['name' => 'core-1', 'mgmt_ip' => '10.0.0.1', 'status' => DeviceStatus::Up, 'monitored' => true]);
        $fw = Device::factory()->create(['name' => 'fw-pair', 'mgmt_ip' => '10.0.0.9', 'status' => DeviceStatus::Up, 'monitored' => true]);
        $this->trunk($core, 'Trk71', ['1/E21', '2/E21']);
        $this->trunk($core, 'Trk101', ['1/F21', '2/F21']);
        $this->trunk($fw, 'lag1', ['x3', 'x4']);
        // The units give names My Mate can't match; the pair heard the core from both.
        foreach (['1/E21' => ['fw-ha1', 'x3'], '2/E21' => ['fw-ha1', 'x4'], '1/F21' => ['fw-ha2', 'x3'], '2/F21' => ['fw-ha2', 'x4']] as $p => [$unit, $q]) {
            $this->heard($core, $p, $unit, [$q], null);
            $this->heard($fw, $q, 'core-1', [$p], $core);
        }
        $this->policy();
        $this->set($core, '2/F21', 'down');
        $this->set($core, '1/E21', 'down');
        $this->evaluate();
        $this->assertEqualsCanonicalizing([$this->key($core, 'Trk71'), $this->key($core, 'Trk101')], array_keys($this->open()));

        $event = AlertEvent::firstWhere('dedupe_key', $this->key($core, 'Trk101'));
        $trunk = app(AlertContext::class)->forEvent($event->policy, $event, false)['trunk'];
        $this->assertSame(['fw-pair', 'fw-ha2', 'lag1'], [$trunk['far']['name'], $trunk['far']['unit'], $trunk['far']['trunk']]);
        $this->assertSame("https://mate.test/devices/{$fw->id}", $trunk['far']['url']);
        $this->assertSame([false, true], array_column($trunk['links'], 'down'));
    }

    public function test_a_neighbour_my_mate_does_not_have_is_named_without_a_link(): void
    {
        $a = Device::factory()->create(['name' => 'core-1', 'status' => DeviceStatus::Up, 'monitored' => true]);
        $this->trunk($a, 'Trk1', ['1/A1', '2/A1']);
        $this->heard($a, '1/A1', 'nas', ['7', 'eth0'], null);
        $this->heard($a, '2/A1', 'nas', ['8', 'eth1'], null);
        $this->policy();
        $this->set($a, '2/A1', 'down');
        $this->evaluate();
        $trunk = app(AlertContext::class)->forEvent(AlertPolicy::sole(), AlertEvent::sole(), false)['trunk'];
        $this->assertSame(['nas', null, null], [$trunk['far']['name'], $trunk['far']['url'], $trunk['far']['trunk']]);
        $this->assertSame(['eth0', 'eth1'], array_column($trunk['links'], 'to'));
    }

    public function test_the_vlan_rows_a_mikrotik_sends_do_not_hide_its_port(): void
    {
        [$a, $b] = $this->pair();
        NetworkInterface::factory()->create(['device_id' => $b->id, 'name' => 'vlan10', 'if_index' => 90]);
        $this->heard($a, '1/A1', 'tor-1', ['vlan10'], $b, 'v10');
        $this->unplug($a, $b, 1);
        $this->policy();
        $this->evaluate();
        $this->assertStringContainsString('Down: 1/A1 to tor-1 bond1 sfp1.', AlertEvent::sole()->message);
    }

    public function test_a_map_link_names_the_far_end_when_nothing_was_heard(): void
    {
        $a = Device::factory()->create(['name' => 'core-1', 'status' => DeviceStatus::Up, 'monitored' => true]);
        $b = Device::factory()->create(['name' => 'nas', 'status' => DeviceStatus::Up, 'monitored' => true]);
        $trunk = $this->trunk($a, 'Trk1', ['1/A1', '2/A1']);
        $far = $this->trunk($b, 'bond0', ['eth0', 'eth1']);
        Link::create(['a_device_id' => $a->id, 'a_interface_id' => $trunk->id, 'b_device_id' => $b->id, 'b_interface_id' => $far->id]);
        $this->policy();
        $this->set($a, '2/A1', 'down');
        $this->set($b, 'eth1', 'down');
        $this->evaluate();
        $this->assertSame([$this->key($a, 'Trk1') => 'firing'], $this->open());
        $this->assertStringContainsString('2/A1 to nas bond0.', AlertEvent::sole()->message);
    }

    public function test_the_built_in_email_has_both_ends_as_links_and_every_cable(): void
    {
        [$a, $b] = $this->pair();
        $this->policy();
        $this->unplug($a, $b, 2);
        $this->evaluate();
        $event = AlertEvent::sole();
        [$yard, $wan] = [Map::factory()->create(['name' => 'North Yard']), Map::factory()->create(['name' => 'WAN'])];
        foreach ([[$a, $yard], [$b, $yard], [$b, $wan]] as [$device, $map]) {
            DB::table('device_map_positions')->insert(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }
        $context = app(AlertContext::class)->forEvent($event->policy, $event, false);
        $this->assertSame('TRUNK LOST A PORT', $context['alert']['label']);
        $this->assertSame('core-1 (10.0.0.1) Trk1 to tor-1 bond1: 1 of 2 ports up', $context['alert']['subject']);

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $transport = AlertTransport::factory()->create(['type' => 'email', 'config' => ['email' => 'ops@example.test']]);
        $messages = app(AlertMessages::class);
        $email = fn (MessageFormat $f, bool $recovery = false) => $messages->email($transport->fill(['format' => $f]), app(AlertContext::class)->forEvent($event->policy, $event, $recovery), $recovery);

        $rich = $email(MessageFormat::Rich);
        $this->assertStringContainsString('[TRUNK LOST A PORT] core-1 (10.0.0.1) Trk1 to tor-1 bond1: 1 of 2 ports up', $rich->subject);
        foreach ([[$a, 'Trk1'], [$b, 'bond1']] as [$device, $trunk]) {
            $this->assertMatchesRegularExpression("#<a[^>]+href=\"https://mate\.test/devices/{$device->id}\"[^>]*>{$device->name}</a>#", $rich->html);
            $this->assertMatchesRegularExpression("#<a[^>]+href=\"https://mate\.test/devices/{$device->id}/ports/{$this->port($device, $trunk)->id}\"[^>]*>{$trunk}</a>#", $rich->html);
        }
        $this->assertSame(1, substr_count($rich->html, '>Down</strong>'));
        $this->assertSame(2, substr_count($rich->html, "href=\"https://mate.test/maps/{$yard->id}-north-yard\""));
        $this->assertSame(1, substr_count($rich->html, "href=\"https://mate.test/maps/{$wan->id}-wan\""));
        $this->assertStringNotContainsString('On maps:', $rich->html);
        $this->assertStringNotContainsString('Open device', $rich->html);
        $text = $email(MessageFormat::Plain)->text;
        $this->assertStringContainsString("This end | Far end\nDevice | core-1: https://mate.test/devices/{$a->id} | tor-1: https://mate.test/devices/{$b->id}\n", $text);
        $this->assertStringContainsString("Link | This end | Far end | State\n1 | 1/A1 | sfp1 | Up\n2 | 2/A1 | sfp2 | Down\n", $text);

        $sms = $email(MessageFormat::Short);
        $this->assertStringContainsString('core-1 (10.0.0.1) Trk1 to tor-1 bond1: 1 of 2 ports up', $sms->text);
        $this->assertStringNotContainsString('http', $sms->text);

        foreach (['teams', 'discord'] as $card) {
            $preview = $this->postJson('/api/alert-templates/preview', ['condition' => 'trunk_ports', 'transport' => $card, 'format' => 'card'])
                ->assertOk()->assertJsonPath('data.errors', [])->assertJsonPath('data.warnings', []);
            $this->assertStringContainsString('This end · Far end', $preview->json('data.html'));
            $this->assertStringNotContainsString('** ·', $preview->json('data.html'));
        }
    }

    public function test_expected_ports_are_set_on_a_trunk_by_an_admin(): void
    {
        $sw = Device::factory()->create(['status' => DeviceStatus::Up]);
        $trunk = $this->trunk($sw, 'Trk1', ['A1', 'A2']);
        $url = "/api/interfaces/{$trunk->id}";
        $this->actingAs(User::factory()->create(['is_admin' => false]))->patchJson($url, ['expected_members' => 1])->assertForbidden();

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->patchJson($url, ['expected_members' => 1])->assertOk()->assertJsonPath('data.expected_members', 1);
        $this->patchJson($url, ['expected_members' => 3])->assertUnprocessable();
        $this->patchJson($url, ['expected_members' => 0])->assertUnprocessable();
        $this->patchJson($url, [])->assertUnprocessable();
        $this->patchJson($url, ['expected_members' => 2])->assertOk()->assertJsonPath('data.expected_members', null);
        $this->patchJson("/api/interfaces/{$this->port($sw, 'A1')->id}", ['expected_members' => 1])->assertUnprocessable();
    }

    public function test_the_preview_lists_what_would_fire_now(): void
    {
        [$a, $b] = $this->pair();
        $this->unplug($a, $b, 2);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->postJson('/api/alert-policies/trunk-preview', [])->assertOk()
            ->assertJsonPath('data.watched', 2)->assertJsonCount(1, 'data.faults')
            ->assertJsonPath('data.faults.0.name', 'Trk1')->assertJsonPath('data.faults.0.up', 1)->assertJsonPath('data.faults.0.level', 'warning');
        $this->postJson('/api/alert-policies/trunk-preview', ['params' => ['interfaces' => ['mode' => 'match', 'match' => 'none*']]])
            ->assertOk()->assertJsonPath('data', ['watched' => 0, 'faults' => []]);
        $this->assertSame(0, AlertEvent::count());
    }
}

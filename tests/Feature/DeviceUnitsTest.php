<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\TemplateRenderer;
use App\Actions\Links\RecordNeighbors;
use App\Actions\Polling\DiscoverInterfaces;
use App\Actions\Polling\PollDeviceInterfaces;
use App\Actions\Polling\PollDeviceMetrics;
use App\Actions\Units\RecordDeviceUnits;
use App\Enums\DeviceStatus;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Credential;
use App\Models\Device;
use App\Models\DeviceFailover;
use App\Models\DeviceUnit;
use App\Models\MaintenanceWindow;
use App\Models\NetworkInterface;
use App\Models\User;
use App\Services\Neighbors\Neighbor;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpClientException;
use App\Services\Snmp\SnmpCredential;
use App\Services\Units\UnitReading;
use App\Services\Units\UnitRow;
use App\Services\Units\UnitsState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeviceUnitsTest extends TestCase
{
    use RefreshDatabase;

    private const HA = '.1.3.6.1.4.1.12356.101.13';

    private const SERIAL = '.1.3.6.1.4.1.12356.100.1.1.1.0';

    private const VSF = '.1.3.6.1.4.1.11.2.14.11.5.1.116';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);
    }

    /** An SNMP client answering per community from [oid => value], walks included. */
    private function snmp(array $byCommunity): object
    {
        $fake = new class implements SnmpClient
        {
            /** @var array<string, array<string, string>> */
            public array $data = [];

            public function get(string $host, SnmpCredential $cred, array $oids): array
            {
                return array_intersect_key($this->of($cred), array_flip($oids));
            }

            public function walk(string $host, SnmpCredential $cred, string $baseOid, ?int $timeoutUs = null, ?int $retries = null): array
            {
                $out = [];
                foreach ($this->of($cred) as $oid => $value) {
                    if (str_starts_with($oid, $baseOid.'.')) {
                        $out[substr($oid, strlen($baseOid) + 1)] = $value;
                    }
                }

                return $out;
            }

            private function of(SnmpCredential $cred): array
            {
                return $this->data[$cred->community] ?? throw new SnmpClientException('no response');
            }
        };
        $fake->data = $byCommunity;
        $this->app->instance(SnmpClient::class, $fake);

        return $fake;
    }

    /** One firewall's own answers: its serial, uptime and ports (name => up). */
    private function firewall(string $serial, int $uptime, array $ports, int $octets = 0): array
    {
        $o = config('mymate.snmp.oids');
        $out = [self::SERIAL => $serial, $o['sys_uptime'] => (string) ($uptime * 100), $o['sys_object_id'] => '.1.3.6.1.4.1.12356.101.1.1'];
        $i = 0;
        foreach ($ports as $name => $up) {
            $i++;
            $out += [
                "{$o['if_name']}.{$i}" => $name, "{$o['if_descr']}.{$i}" => $name, "{$o['if_type']}.{$i}" => $name === 'tunnel' ? '131' : '6',
                "{$o['if_oper_status']}.{$i}" => $up ? '1' : '2', "{$o['if_high_speed']}.{$i}" => '1000',
                "{$o['if_hc_in_octets']}.{$i}" => (string) $octets, "{$o['if_hc_out_octets']}.{$i}" => (string) $octets,
            ];
        }

        return $out;
    }

    /** The cluster's table, as whichever unit is active answers it. @param array<string, array{0: string, 1: bool}> $units serial => [name, in sync] */
    private function cluster(array $units): array
    {
        $out = [self::HA.'.1.1.0' => '3'];
        foreach (array_keys($units) as $i => $serial) {
            $n = $i + 1;
            $out += [self::HA.".2.1.1.2.{$n}" => $serial, self::HA.".2.1.1.11.{$n}" => $units[$serial][0], self::HA.".2.1.1.12.{$n}" => $units[$serial][1] ? '1' : '0'];
        }

        return $out;
    }

    private function device(string $name, array $attrs = []): Device
    {
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_version' => '2c', 'snmp_community' => 'test']);

        return Device::factory()->create(['name' => $name, 'mgmt_ip' => '10.0.0.'.(Device::count() + 1), 'poll_method' => 'snmp', 'credential_id' => $cred->id, 'status' => DeviceStatus::Up] + $attrs);
    }

    private function port(Device $d, int $ifIndex, string $name, string $status = 'up', array $attrs = []): NetworkInterface
    {
        return NetworkInterface::factory()->create(['device_id' => $d->id, 'if_index' => $ifIndex, 'name' => $name, 'oper_status' => $status] + $attrs);
    }

    /** @param array<string, array{0: ?string, 1?: string, 2?: ?bool, 3?: array<string, bool>}> $units name => [role, state, synced, ports] */
    private function record(Device $d, string $kind, array $units): void
    {
        $rows = [];
        $active = null;
        foreach ($units as $name => $u) {
            $key = $kind === 'ha' ? "SN-{$name}" : (string) (count($rows) + 1);
            $active = $u[0] === 'active' ? $key : $active;
            $ports = [];
            foreach ($u[3] ?? [] as $port => $up) {
                $index = NetworkInterface::where('device_id', $d->id)->where('name', $port)->value('if_index') ?? 900 + count($ports);
                $ports[$index] = ['name' => $port, 'up' => $up, 'link' => $kind === 'chassis'];
            }
            $rows[] = new UnitRow($key, count($rows) + 1, $name, role: $u[0], state: $u[1] ?? 'up', synced: $u[2] ?? ($kind === 'ha' ? true : null), ports: isset($u[3]) ? $ports : null);
        }
        app(RecordDeviceUnits::class)->store($d, new UnitReading($kind, null, $rows, $active), now());
    }

    /** A firewall pair on a core switch: Trk1 goes to fw-a, Trk2 to fw-b. */
    private function pair(): array
    {
        $core = $this->device('core');
        $fw = $this->device('fw');
        $lag = $this->port($fw, 10, 'lag', 'up', ['is_aggregate' => true, 'members_complete' => true, 'trunk_seen_up_at' => now()]);
        $this->port($fw, 1, 'x1', 'up', ['aggregate_interface_id' => $lag->id]);
        $this->port($fw, 2, 'x2', 'up', ['aggregate_interface_id' => $lag->id]);
        $this->port($fw, 3, 'wan1', 'up', ['description' => 'Fibre']);
        $trunks = [];
        foreach (['fw-a', 'fw-b'] as $i => $unit) {
            $t = $this->port($core, 100 + $i, 'Trk'.($i + 1), 'up', ['is_aggregate' => true, 'members_complete' => true, 'trunk_seen_up_at' => now()]);
            foreach (['x1', 'x2'] as $j => $far) {
                $p = $this->port($core, 10 * $i + $j + 1, ($j + 1)."/A{$i}", 'up', ['aggregate_interface_id' => $t->id]);
                DB::table('neighbor_sightings')->insert([
                    'device_id' => $core->id, 'identity' => "{$unit}{$far}", 'protocol' => 'lldp', 'interface_id' => $p->id, 'local_port' => $p->name,
                    'remote_name' => $unit, 'remote_ports' => json_encode([$far]), 'remote_device_id' => $fw->id, 'first_seen_at' => now(), 'last_seen_at' => now(),
                ]);
            }
            $trunks[$unit] = $t;
        }
        $this->record($fw, 'ha', ['fw-a' => ['active', 'up', true, $this->up()], 'fw-b' => ['standby', 'up', true, $this->up()]]);

        return [$fw, $core, $trunks];
    }

    private function up(array $over = []): array
    {
        return $over + ['x1' => true, 'x2' => true, 'wan1' => true];
    }

    /** @return array{0: Device, 1: array<string, NetworkInterface>} two chassis with a trunk on both and one on chassis 2 alone */
    private function stack(): array
    {
        $core = $this->device('stack');
        $ports = [];
        foreach ([[8, '1/A8'], [200, '2/A8'], [9, '1/B8'], [201, '2/B8']] as [$i, $n]) {
            $ports[$n] = $this->port($core, $i, $n);
        }
        $ports['Trk1'] = $this->port($core, 500, 'Trk1', 'up', ['is_aggregate' => true, 'members_complete' => true, 'trunk_seen_up_at' => now()]);
        $ports['Trk2'] = $this->port($core, 501, 'Trk2', 'up', ['is_aggregate' => true, 'members_complete' => true, 'trunk_seen_up_at' => now()]);
        $ports['1/C1'] = $this->port($core, 20, '1/C1', 'up', ['aggregate_interface_id' => $ports['Trk1']->id]);
        $ports['2/C1'] = $this->port($core, 220, '2/C1', 'up', ['aggregate_interface_id' => $ports['Trk1']->id]);
        $ports['2/C2'] = $this->port($core, 221, '2/C2', 'up', ['aggregate_interface_id' => $ports['Trk2']->id]);
        $this->record($core, 'chassis', $this->chassis());

        return [$core, $ports];
    }

    private function chassis(array $one = [], array $two = []): array
    {
        return ['Chassis 1' => $one + ['active', 'up', null, ['1/A8' => true, '1/B8' => true]], 'Chassis 2' => $two + ['standby', 'up', null, ['2/A8' => true, '2/B8' => true]]];
    }

    private function policy(string $condition = 'device_units', array $params = [], bool $transport = true): AlertPolicy
    {
        $p = AlertPolicy::factory()->create(['condition' => $condition, 'params' => $params, 'scope' => null, 'enabled' => true]);
        if ($transport) {
            $p->transports()->attach(AlertTransport::first() ?? AlertTransport::factory()->create());
        }

        return $p;
    }

    private function evaluate(): void
    {
        app()->forgetInstance(EvaluateAlerts::class);
        app(EvaluateAlerts::class)();
    }

    /** @return array<string, string> dedupe key => message of a policy's open alerts */
    private function open(AlertPolicy $p): array
    {
        return AlertEvent::where('alert_policy_id', $p->id)->whereIn('status', ['firing', 'resolving'])->orderBy('id')->pluck('message', 'dedupe_key')->all();
    }

    private function unit(string $name): DeviceUnit
    {
        return DeviceUnit::where('name', $name)->firstOrFail();
    }

    public function test_it_reads_a_firewall_pair_and_the_standbys_own_ports(): void
    {
        $fw = $this->device('fw');
        $a = $this->firewall('SN-A', 5000, ['wan1' => true, 'x1' => true, 'tunnel' => true]);
        $b = $this->firewall('SN-B', 90, ['wan1' => false, 'x1' => true, 'tunnel' => true]);
        $this->snmp(['test' => $a + $this->cluster(['SN-A' => ['fw-a', true], 'SN-B' => ['fw-b', false]]), 'test-SN-A' => $a, 'test-SN-B' => $b]);

        app(DiscoverInterfaces::class)($fw);

        $fw->refresh();
        $this->assertSame(['ha', 'active-passive'], [$fw->units_kind, $fw->units_mode]);
        $this->assertSame($this->unit('fw-a')->id, $fw->active_unit_id);
        $standby = $this->unit('fw-b');
        $this->assertSame(['standby', false, 90], [$standby->role, $standby->synced, $standby->uptime_seconds]);
        $this->assertSame(['wan1' => false, 'x1' => true], $standby->ports->pluck('up', 'name')->all()); // no tunnel
    }

    public function test_a_pair_whose_units_cannot_be_asked_alone_still_shows_both(): void
    {
        $fw = $this->device('fw');
        $this->snmp(['test' => $this->firewall('SN-A', 1, ['x1' => true]) + $this->cluster(['SN-A' => ['fw-a', true], 'SN-B' => ['fw-b', true]])]);

        app(RecordDeviceUnits::class)->detect($fw);

        $this->assertSame(['up', 'up'], DeviceUnit::orderBy('position')->pluck('state')->all());
        $this->assertDatabaseCount('device_unit_ports', 0);
    }

    public function test_a_single_firewall_and_a_failed_read_leave_things_alone(): void
    {
        $fw = $this->device('fw');
        $snmp = $this->snmp(['test' => [self::HA.'.1.1.0' => '1'] + $this->firewall('SN-A', 1, ['x1' => true])]);
        app(RecordDeviceUnits::class)->detect($fw);
        $this->assertNull($fw->fresh()->units_kind);

        $snmp->data['test'] = $this->firewall('SN-A', 1, []) + $this->cluster(['SN-A' => ['fw-a', true], 'SN-B' => ['fw-b', true]]);
        app(RecordDeviceUnits::class)->detect($fw);
        $this->assertDatabaseCount('device_units', 2);
        $snmp->data = [];
        app(RecordDeviceUnits::class)->refresh($fw);
        $this->assertSame(['up', 'up'], DeviceUnit::pluck('state')->all());
    }

    public function test_it_reads_chassis_and_the_ports_between_them(): void
    {
        $core = $this->device('stack');
        $this->port($core, 8, '1/A8');
        $this->port($core, 200, '2/A8');
        $v = self::VSF;
        $data = [
            config('mymate.snmp.oids.sys_object_id') => '.1.3.6.1.4.1.11.2.3.7.8.5.99', "{$v}.1.1.4.0" => '1',
            "{$v}.1.3.1.9.1" => '4', "{$v}.1.3.1.9.2" => '3', "{$v}.1.3.1.9.3" => '2', // standby, commander, only provisioned
            "{$v}.1.3.1.10.1" => 'MODEL-X', "{$v}.1.3.1.11.1" => '(360000) 1:00:00.00', "{$v}.1.3.1.14.1" => 'SN-1', "{$v}.1.3.1.14.2" => 'SN-2',
            "{$v}.1.5.1.1.8" => '1', "{$v}.1.5.1.1.200" => '2',
        ];
        $snmp = $this->snmp(['test' => $data]);
        app(RecordDeviceUnits::class)->detect($core);

        $this->assertSame(['chassis', 'chain'], [$core->units_kind, $core->units_mode]);
        $this->assertSame(['Chassis 1' => 'standby', 'Chassis 2' => 'active'], DeviceUnit::orderBy('position')->pluck('role', 'name')->all());
        $this->assertSame(3600, $this->unit('Chassis 1')->uptime_seconds);
        $this->assertSame(['2/A8' => false], $this->unit('Chassis 2')->ports->pluck('up', 'name')->all());

        // The commander goes missing and the other one takes over.
        $snmp->data['test'] = ["{$v}.1.3.1.9.1" => '3', "{$v}.1.3.1.9.2" => '1'] + $data;
        app(RecordDeviceUnits::class)->refresh($core);
        $this->assertSame('missing', $this->unit('Chassis 2')->state);
        $this->assertSame('Chassis 1', DeviceFailover::firstOrFail()->to_name);
    }

    public function test_a_failover_is_not_a_reboot_and_puts_no_spike_in_the_traffic(): void
    {
        $fw = $this->device('fw');
        $units = ['SN-A' => ['fw-a', true], 'SN-B' => ['fw-b', true]];
        $a = fn (int $up, int $octets) => $this->firewall('SN-A', $up, ['x1' => true], $octets);
        $b = fn (int $up, int $octets) => $this->firewall('SN-B', $up, ['x1' => true], $octets);
        $snmp = $this->snmp(['test' => $a(9000, 1000) + $this->cluster($units), 'test-SN-A' => $a(9000, 1000), 'test-SN-B' => $b(50, 5)]);
        app(DiscoverInterfaces::class)($fw);
        $poll = function () use ($fw): ?int {
            $row = app(PollDeviceInterfaces::class)($fw->fresh())->upsertRows[0];
            DB::table('interfaces')->where('device_id', $fw->id)->update(['last_in' => $row['last_in'], 'last_out' => $row['last_out'], 'last_ts' => $row['last_ts'], 'last_counter32' => $row['last_counter32']]);

            return $row['bps_in'];
        };
        app(PollDeviceMetrics::class)([$fw->id]);
        $poll();
        $this->travel(10)->seconds();
        usleep(20_000);
        $snmp->data['test'] = $a(9010, 2000) + $this->cluster($units);
        $this->assertNotNull($poll());

        // fw-b takes over: lower uptime, far higher counters.
        $this->travel(30)->seconds();
        $snmp->data['test'] = $b(80, 900_000_000_000) + $this->cluster($units);
        $this->assertNull($poll());
        app(PollDeviceMetrics::class)([$fw->id]);
        $this->assertDatabaseCount('device_reboots', 0);
        $this->assertDatabaseHas('device_failovers', ['from_name' => 'fw-a', 'to_name' => 'fw-b']);
        usleep(20_000);
        $snmp->data['test'] = $b(81, 900_000_001_000) + $this->cluster($units);
        $this->assertNotNull($poll());

        // A real restart much later still counts.
        $this->travel(10)->minutes();
        app(PollDeviceMetrics::class)([$fw->id]);
        $snmp->data['test'] = $b(5, 1) + $this->cluster($units);
        app(PollDeviceMetrics::class)([$fw->id]);
        $this->assertDatabaseCount('device_reboots', 1);
    }

    public function test_a_failover_with_a_dead_unit_is_one_alert_and_one_recovery(): void
    {
        [$fw] = $this->pair();
        $p = $this->policy();
        $this->evaluate();
        $this->assertSame([], $this->open($p));

        $this->travel(1)->minutes();
        $this->record($fw, 'ha', ['fw-b' => ['active', 'up', true, $this->up()]]);
        $this->evaluate();
        $open = $this->open($p);
        $root = "device:{$fw->id}:units:failover";
        $this->assertSame("fw-b took over from fw-a on fw ({$fw->mgmt_ip}). fw-a is not answering.", $open[$root]);
        $this->assertCount(2, $open);
        Http::assertSentCount(1); // the dead unit is part of the failover

        // Back, but still catching up: not over yet.
        $this->travel(5)->minutes();
        $this->record($fw, 'ha', ['fw-a' => ['standby', 'up', false, $this->up()], 'fw-b' => ['active', 'up', true, $this->up()]]);
        $this->evaluate();
        $this->assertCount(2, $this->open($p));

        $healthy = ['fw-a' => ['standby', 'up', true, $this->up()], 'fw-b' => ['active', 'up', true, $this->up()]];
        $this->record($fw, 'ha', $healthy);
        $this->travel(50)->minutes();
        $this->record($fw, 'ha', $healthy);
        $this->evaluate();
        $this->assertSame([$root], array_keys($this->open($p)));
        Http::assertSentCount(1);

        $this->travel(11)->minutes();
        $this->record($fw, 'ha', $healthy);
        $this->evaluate();
        $this->assertSame([], $this->open($p));
        Http::assertSentCount(2);
    }

    public function test_a_unit_that_dies_again_later_is_news_while_the_failover_is_still_open(): void
    {
        [$fw] = $this->pair();
        $p = $this->policy(params: ['failover_close_minutes' => 0]);
        $healthy = ['fw-a' => ['standby', 'up', true, $this->up()], 'fw-b' => ['active', 'up', true, $this->up()]];
        $this->record($fw, 'ha', $healthy);
        $this->evaluate();
        $this->travel(3)->days();
        $this->record($fw, 'ha', $healthy);
        $this->evaluate();
        $this->assertCount(1, $this->open($p)); // never closes by itself

        $this->record($fw, 'ha', ['fw-b' => ['active', 'up', true, $this->up()]]);
        $this->evaluate();
        $this->assertCount(2, $this->open($p));
        Http::assertSentCount(2);

        // The first unit is active again: over.
        $this->record($fw, 'ha', ['fw-a' => ['active', 'up', true, $this->up()], 'fw-b' => ['standby', 'up', true, $this->up()]]);
        $this->evaluate();
        $this->assertSame([], $this->open($p));
    }

    public function test_the_standby_is_not_ready_without_a_cable_the_active_unit_has(): void
    {
        [$fw] = $this->pair();
        $p = $this->policy();
        $b = $this->unit('fw-b');

        // Dead on both: not the standby's problem. One port of its trunk: a trunk alert's.
        $this->record($fw, 'ha', ['fw-a' => ['active', 'up', true, $this->up(['wan1' => false])], 'fw-b' => ['standby', 'up', true, $this->up(['wan1' => false, 'x1' => false])]]);
        $this->evaluate();
        $this->assertSame([], $this->open($p));

        $this->record($fw, 'ha', ['fw-a' => ['active', 'up', true, $this->up()], 'fw-b' => ['standby', 'up', false, $this->up(['wan1' => false])]]);
        $this->evaluate();
        $this->assertSame(["device:{$fw->id}:units:ready:{$b->id}" => "Standby not ready: fw-b is out of sync and lost wan1 (Fibre) on fw ({$fw->mgmt_ip})."], $this->open($p));
    }

    public function test_a_port_the_standby_never_had_is_not_missing(): void
    {
        [$fw] = $this->pair();
        $this->port($fw, 4, 'mgmt');
        $this->record($fw, 'ha', ['fw-a' => ['active', 'up', true, $this->up(['mgmt' => true])], 'fw-b' => ['standby', 'up', true, $this->up(['mgmt' => false])]]);

        $this->assertSame([], UnitsState::of($fw)->notReady($this->unit('fw-b')));
    }

    public function test_the_cores_trunk_to_a_dead_firewall_is_part_of_the_unit_alert(): void
    {
        [$fw, , $trunks] = $this->pair();
        $units = $this->policy();
        $trunk = $this->policy('trunk_ports');
        NetworkInterface::where('aggregate_interface_id', $trunks['fw-a']->id)->orWhere('id', $trunks['fw-a']->id)->update(['oper_status' => 'down']);

        // The trunk is seen first, and waits a minute for the units to be read.
        $this->evaluate();
        $this->assertSame([], $this->open($trunk));
        $this->record($fw, 'ha', ['fw-b' => ['active', 'up', true, $this->up()]]);
        $this->evaluate();
        $this->travel(5)->minutes();
        $this->evaluate();
        $this->assertSame([], $this->open($trunk));
        $this->assertCount(2, $this->open($units));

        $event = AlertEvent::where('dedupe_key', 'like', '%:failover')->firstOrFail();
        $context = app(AlertContext::class)->forEvent($units->fresh(), $event, false);
        $this->assertSame([['Trk1', 'core', 'is down']], array_map(fn ($i) => [$i['name'], $i['device'], $i['text']], $context['units']['included']));
        $this->assertSame('FAILOVER, NO STANDBY', $context['alert']['label']);
        $this->assertSame("fw ({$fw->mgmt_ip}): fw-b took over from fw-a", $context['alert']['subject']);

        // The firewall is back and the trunk isn't: now it's a problem of its own.
        $this->record($fw, 'ha', ['fw-a' => ['standby', 'up', true, $this->up(['x1' => false])], 'fw-b' => ['active', 'up', true, $this->up()]]);
        $this->evaluate();
        $this->travel(2)->minutes();
        $this->evaluate();
        $this->assertCount(1, $this->open($trunk));
    }

    public function test_trunk_alerts_go_out_as_usual_when_no_unit_policy_would_tell(): void
    {
        foreach (['no transport', 'trial', 'maintenance', 'off'] as $case) {
            DB::table('alert_events')->delete();
            DB::table('alert_policies')->delete();
            Device::query()->delete();
            [$fw, $core, $trunks] = $this->pair();
            $trunk = $this->policy('trunk_ports');
            match ($case) {
                'no transport' => $this->policy(transport: false),
                'trial' => $this->policy(params: ['shadow' => true]),
                'off' => $this->policy(params: ['units' => ['down' => false]]),
                'maintenance' => [$this->policy(), MaintenanceWindow::factory()->create(['scope' => ['type' => 'devices', 'device_ids' => [$fw->id]], 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()])],
            };
            NetworkInterface::where('aggregate_interface_id', $trunks['fw-a']->id)->orWhere('id', $trunks['fw-a']->id)->update(['oper_status' => 'down']);
            $this->record($fw, 'ha', ['fw-b' => ['active', 'up', true, $this->up()]]);
            $this->evaluate();
            $this->travel(2)->minutes();
            $this->evaluate();
            $this->assertSame(["device:{$core->id}:iface:{$trunks['fw-a']->id}:trunk:down"], array_keys($this->open($trunk)), $case);
        }
    }

    public function test_a_dead_chassis_takes_in_its_ports_but_not_trouble_elsewhere(): void
    {
        [$core, $ports] = $this->stack();
        $units = $this->policy();
        $trunk = $this->policy('trunk_ports');
        $iface = $this->policy('interface_down');
        $other = $this->port($core, 30, '1/D1', 'down');
        NetworkInterface::whereIn('id', [$ports['2/C1']->id, $ports['2/C2']->id, $ports['Trk2']->id, $ports['2/A8']->id, $ports['1/A8']->id])->update(['oper_status' => 'down']);
        $this->record($core, 'chassis', $this->chassis(two: [null, 'missing']));
        $this->evaluate();

        $two = $this->unit('Chassis 2');
        $this->assertSame(["device:{$core->id}:units:down:{$two->id}" => "Chassis 2 is missing on stack ({$core->mgmt_ip}). It is running on Chassis 1."], $this->open($units));
        $this->assertSame([], $this->open($trunk));
        $this->assertSame([], $this->open($iface)); // a port on a stack gives the chassis a minute
        $this->travel(2)->minutes();
        $this->evaluate();
        $this->assertSame(["device:{$core->id}:iface:{$other->id}"], array_keys($this->open($iface)));

        $context = app(AlertContext::class)->forEvent($units->fresh(), AlertEvent::where('alert_policy_id', $units->id)->firstOrFail(), false);
        $this->assertSame(['Trk2 is down', 'Trk1 is on 1 of 2 ports'], array_map(fn ($i) => "{$i['name']} {$i['text']}", $context['units']['included']));

        // A port on the chassis that is still up is its own problem.
        $ports['1/C1']->update(['oper_status' => 'down']);
        $this->evaluate();
        $this->travel(2)->minutes();
        $this->evaluate();
        $this->assertCount(1, $this->open($trunk));
    }

    public function test_an_alert_already_sent_is_not_resolved_when_a_unit_alert_takes_over(): void
    {
        [$core, $ports] = $this->stack();
        $trunk = $this->policy('trunk_ports');
        $ports['2/C1']->update(['oper_status' => 'down']);
        $this->evaluate();
        $this->assertCount(1, $this->open($trunk));

        $this->policy();
        $this->record($core, 'chassis', $this->chassis(two: [null, 'missing']));
        $this->evaluate();
        $this->assertCount(1, $this->open($trunk));
        $this->assertSame(0, AlertEvent::where('status', 'resolved')->count());
    }

    public function test_the_link_between_chassis_losing_ports(): void
    {
        [$core] = $this->stack();
        $p = $this->policy();
        $this->record($core, 'chassis', $this->chassis([3 => ['1/A8' => false, '1/B8' => true]], [3 => ['2/A8' => false, '2/B8' => true]]));
        $this->evaluate();
        $this->assertSame(["The link between the chassis lost ports: 1 of 2 up on stack ({$core->mgmt_ip}). Down: 1/A8, 2/A8."], array_values($this->open($p)));
    }

    public function test_the_pair_going_down_altogether_does_not_resolve_a_unit_alert(): void
    {
        [$fw] = $this->pair();
        $p = $this->policy();
        $this->record($fw, 'ha', ['fw-a' => ['active', 'up', true, $this->up()]]);
        $this->evaluate();
        $this->assertCount(1, $this->open($p));
        $fw->update(['status' => DeviceStatus::Down]);
        $this->evaluate();
        $this->assertCount(1, $this->open($p));
        $this->assertSame(0, AlertEvent::where('status', 'resolved')->count());
    }

    public function test_every_message_renders(): void
    {
        [$fw] = $this->pair();
        $this->record($fw, 'ha', ['fw-b' => ['active', 'up', true, $this->up()]]);
        $p = $this->policy();
        $this->evaluate();
        $event = AlertEvent::where('dedupe_key', 'like', '%:failover')->firstOrFail();
        $render = app(TemplateRenderer::class);
        foreach ([false, true] as $recovery) {
            foreach ([app(AlertContext::class)->forEvent($p->fresh(), $event, $recovery), app(AlertContext::class)->sample($p->condition, $recovery)] as $context) {
                $m = $render->render(null, 'device_units', $recovery, $context);
                $this->assertFalse($m->fallback);
                $this->assertStringContainsString('| Unit | Role | State |', $m->markdown);
                $this->assertStringContainsString('tab=units', $m->markdown);
            }
        }
        $m = $render->render(null, 'device_units', false, app(AlertContext::class)->forEvent($p->fresh(), $event, false));
        $this->assertStringContainsString('| fw-a | None | **Not answering** |', $m->markdown);
        $this->assertStringContainsString('FAILOVER, NO STANDBY', $m->subject);
    }

    public function test_either_unit_is_recognised_as_a_neighbour_without_suggesting_a_link(): void
    {
        [$fw] = $this->pair();
        $sw = $this->device('sw');
        $this->port($sw, 1, 'Gi1');
        $ref = new \ReflectionMethod(RecordNeighbors::class, 'unitOf');
        $nb = fn (string $name) => new Neighbor(protocol: 'lldp', localIfIndex: 1, remoteName: $name, remotePorts: ['wan1']);
        $this->assertSame($fw->id, $ref->invoke(app(RecordNeighbors::class), $sw, $nb('FW-B')));
        $this->assertNull($ref->invoke(app(RecordNeighbors::class), $sw, $nb('other')));
    }

    public function test_the_api_shows_a_pair_and_a_stack(): void
    {
        [$fw, , $trunks] = $this->pair();
        [$core] = $this->stack();
        $this->actingAs(User::factory()->create());

        $ha = $this->getJson("/api/devices/{$fw->id}/units")->assertOk()->json('data');
        $this->assertSame('Ready to fail over', $ha['status']['title']);
        $this->assertSame([$trunks['fw-b']->id], array_column($ha['units'][1]['trunks'], 'id'));
        $wan = collect($ha['cables'])->firstWhere('port', 'wan1');
        $this->assertSame(['Fibre', ['up', 'up']], [$wan['label'], array_column($wan['units'], 'state')]);
        $this->assertSame('1/A1', collect($ha['cables'])->firstWhere('port', 'x1')['units'][1]['far']['port']);

        $vsf = $this->getJson("/api/devices/{$core->id}/units")->assertOk()->json('data');
        $this->assertSame('Both chassis up', $vsf['status']['title']);
        $this->assertSame([[], ['Trk2']], array_map(fn ($u) => array_column($u['lost'], 'name'), $vsf['chassis']['units']));
        $this->assertSame([1, 2], array_column($vsf['chassis']['units'], 'here'));

        $this->getJson('/api/devices/'.$this->device('plain')->id.'/units')->assertOk()->assertExactJson(['data' => null]);
    }

    public function test_only_a_missing_unit_can_be_removed(): void
    {
        [$fw] = $this->pair();
        $a = $this->unit('fw-a');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->deleteJson("/api/devices/{$fw->id}/units/{$a->id}")->assertStatus(422);
        $this->record($fw, 'ha', ['fw-b' => ['active', 'up', true, $this->up()]]);
        $this->deleteJson("/api/devices/{$fw->id}/units/{$a->id}")->assertNoContent();
        $this->assertSame('No standby', $this->getJson("/api/devices/{$fw->id}/units")->json('data.status.title'));
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->deleteJson("/api/devices/{$fw->id}/units/{$this->unit('fw-b')->id}")->assertForbidden();
    }

    public function test_the_policy_settings_are_validated(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $body = fn (array $params) => ['name' => 'Units', 'condition' => 'device_units', 'params' => $params];
        $this->postJson('/api/alert-policies', $body(['units' => ['link' => false], 'failover_close_minutes' => 0]))->assertCreated();
        $this->postJson('/api/alert-policies', $body(['units' => ['nope' => true]]))->assertStatus(422);
        $this->postJson('/api/alert-policies', $body(['failover_close_minutes' => 20000]))->assertStatus(422);
    }
}

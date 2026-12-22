<?php

namespace Tests\Feature;

use App\Actions\Polling\DiscoverInterfaces;
use App\Enums\PollMethod;
use App\Models\Credential;
use App\Models\Device;
use App\Models\InterfaceSpeedChange;
use App\Models\NetworkInterface;
use App\Services\Snmp\SnmpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

/** Port speed history: a port that renegotiates to a lower speed leaves a record. */
class InterfaceSpeedHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
        $credential = Credential::factory()->create(['snmp_community' => 'public-test']);
        $this->device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $credential->id]);
    }

    /** Run discovery with ether1 reporting $speed (ifHighSpeed) and ether2 at 1000. */
    private function discover(string $speed): void
    {
        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->walks[$oids['if_name']] = [1 => 'ether1', 2 => 'ether2'];
        $snmp->walks[$oids['if_high_speed']] = [1 => $speed, 2 => '1000'];
        $snmp->walks[$oids['if_alias']] = [1 => 'wan - isp1', 2 => 'lan'];
        $this->app->instance(SnmpClient::class, $snmp);

        app(DiscoverInterfaces::class)($this->device);
    }

    private function ether1(): NetworkInterface
    {
        return NetworkInterface::where('device_id', $this->device->id)->where('if_index', 1)->firstOrFail();
    }

    /** @return list<array{0: int|null, 1: int}> ether1's history as [old, new] pairs */
    private function history(): array
    {
        return $this->ether1()->speedChanges()->orderBy('id')->get()
            ->map(fn (InterfaceSpeedChange $c): array => [$c->old_speed_mbps, $c->new_speed_mbps])->all();
    }

    public function test_the_first_discovery_records_the_speed_first_seen(): void
    {
        $this->discover('1000');

        $this->assertSame([[null, 1000]], $this->history());
        $first = $this->ether1()->speedChanges()->first();
        $this->assertFalse($first->isChange());
        $this->assertSame($this->device->id, $first->device_id);
        $this->assertSame(2, InterfaceSpeedChange::count()); // ether2 too
    }

    public function test_rediscovery_at_the_same_speed_adds_nothing(): void
    {
        $this->discover('1000');
        $this->discover('1000');
        $this->discover('1000');

        $this->assertSame([[null, 1000]], $this->history());
    }

    public function test_a_renegotiation_is_recorded_with_both_speeds_and_the_time(): void
    {
        $this->discover('1000');
        $this->travel(3)->days();
        $this->discover('100');

        $this->assertSame([[null, 1000], [1000, 100]], $this->history());
        $change = $this->ether1()->speedChanges()->orderByDesc('id')->first();
        $this->assertTrue($change->isChange());
        $this->assertTrue($change->changed_at->equalTo(Carbon::parse('2026-12-21 12:00:00')));
        $this->assertSame(100, $this->ether1()->speed_mbps);
    }

    public function test_a_port_that_reads_zero_while_down_is_compared_with_its_last_real_speed(): void
    {
        $this->discover('1000');
        $this->discover('0');   // link down
        $this->discover('0');
        $this->discover('100'); // back up, slower

        $this->assertSame([[null, 1000], [1000, 100]], $this->history());

        $this->discover('0');
        $this->discover('1000'); // fixed

        $this->assertSame([[null, 1000], [1000, 100], [100, 1000]], $this->history());
    }

    public function test_a_flapping_port_that_comes_back_at_the_same_speed_adds_nothing(): void
    {
        $this->discover('1000');
        foreach (range(1, 5) as $i) {
            $this->discover('0');
            $this->discover('1000');
        }

        $this->assertSame([[null, 1000]], $this->history());
    }

    public function test_a_port_first_seen_without_a_speed_records_its_first_real_one(): void
    {
        $this->discover('0');
        $this->assertSame([], $this->history());

        $this->discover('1000');

        $this->assertSame([[null, 1000]], $this->history());
    }

    public function test_a_port_with_no_history_yet_falls_back_to_the_speed_it_held(): void
    {
        // a port saved before the history existed and missed by the migration's seed
        $iface = NetworkInterface::factory()->create(['device_id' => $this->device->id, 'speed_mbps' => 1000]);
        InterfaceSpeedChange::query()->delete();

        $iface = NetworkInterface::findOrFail($iface->id);
        $iface->speed_mbps = 100;
        $iface->save();

        $this->assertSame([[1000, 100]], $iface->speedChanges()->get()
            ->map(fn (InterfaceSpeedChange $c): array => [$c->old_speed_mbps, $c->new_speed_mbps])->all());
    }

    public function test_saving_other_columns_does_not_touch_the_history(): void
    {
        $this->discover('1000');
        $iface = $this->ether1();
        $iface->bps_in = 5_000_000;
        $iface->util_in = 0.5;
        $iface->save();

        $this->assertSame([[null, 1000]], $this->history());
    }

    public function test_the_migration_seeds_existing_ports_with_their_current_speed(): void
    {
        $fast = NetworkInterface::factory()->create(['device_id' => $this->device->id, 'speed_mbps' => 1000]);
        $unknown = NetworkInterface::factory()->create(['device_id' => $this->device->id, 'speed_mbps' => 0]);
        $migration = require database_path('migrations/2026_12_18_000002_create_interface_speed_changes_table.php');
        $migration->down();
        $migration->up();

        $rows = InterfaceSpeedChange::all();
        $this->assertCount(1, $rows);
        $this->assertSame($fast->id, $rows[0]->interface_id);
        $this->assertNull($rows[0]->old_speed_mbps);
        $this->assertSame(1000, $rows[0]->new_speed_mbps);
        $this->assertSame(0, InterfaceSpeedChange::where('interface_id', $unknown->id)->count());
    }

    public function test_deleting_a_port_deletes_its_history(): void
    {
        $this->discover('1000');
        $this->ether1()->delete();

        $this->assertSame(1, InterfaceSpeedChange::count()); // only ether2's row is left
    }
}

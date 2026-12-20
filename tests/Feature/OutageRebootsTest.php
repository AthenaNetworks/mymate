<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\MaintenanceWindow;
use App\Models\Map;
use App\Models\Outage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Reboot markers on the Outages page's charts: per bar on the histogram, per slice on each lane
 * (Kind adds a "Rebooted, not seen down" lane), and listed on an opened lane's devices.
 */
class OutageRebootsTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'America/Chicago';

    private Device $rtr;

    private Device $ap;

    private Device $sw;

    protected function setUp(): void
    {
        parent::setUp();
        // The 24h range is 2026-11-16 19:00Z to 2026-11-17 19:00Z: hourly bars, 15-minute slices.
        $this->travelTo(CarbonImmutable::parse('2026-11-17 18:30:00', 'UTC'));
    }

    private function boot(Device $d, string $atUtc): void
    {
        DB::table('device_reboots')->insert(['device_id' => $d->id, 'booted_at' => $atUtc, 'previous_uptime_s' => 1000, 'created_at' => now()]);
    }

    /**
     * rtr: down 10:00-10:30 (slices 60-61), rebooted at 10:20 (slice 61, outage) and 13:05 (72,
     * silent); its uptime says it last booted at 16:30, which the poller didn't record.
     * ap: never down, rebooted at 15:40 (82, silent).
     * sw: never down, rebooted at 08:30 (54) inside its maintenance window.
     */
    private function fleet(): void
    {
        $this->rtr = Device::factory()->create(['name' => 'rtr', 'device_type' => DeviceType::Router, 'uptime_seconds' => 7200, 'uptime_at' => CarbonImmutable::parse('2026-11-17 18:30:00', 'UTC')]);
        $this->ap = Device::factory()->create(['name' => 'ap', 'device_type' => DeviceType::Ap, 'uptime_seconds' => null, 'uptime_at' => null]);
        $this->sw = Device::factory()->create(['name' => 'sw', 'device_type' => DeviceType::Switch, 'uptime_seconds' => null, 'uptime_at' => null]);

        $start = CarbonImmutable::parse('2026-11-17 10:00:00', 'UTC');
        Outage::factory()->for($this->rtr)->create(['started_at' => $start, 'ended_at' => $start->addMinutes(30), 'duration_s' => 1800]);
        MaintenanceWindow::create(['name' => 'Patch', 'starts_at' => CarbonImmutable::parse('2026-11-17 08:00:00', 'UTC'), 'ends_at' => CarbonImmutable::parse('2026-11-17 09:00:00', 'UTC'), 'scope' => ['type' => 'devices', 'device_ids' => [$this->sw->id]], 'enabled' => true]);

        $this->boot($this->rtr, '2026-11-17 10:20:00');
        $this->boot($this->rtr, '2026-11-17 13:05:00');
        $this->boot($this->rtr, '2026-11-16 10:00:00'); // before the range
        $this->boot($this->ap, '2026-11-17 15:40:00');
        $this->boot($this->sw, '2026-11-17 08:30:00');
    }

    private function data(string $path, string $query): array
    {
        return $this->getJson("/api/outages/{$path}?tz=".urlencode(self::TZ).'&'.$query)->assertOk()->json('data');
    }

    public function test_the_histogram_counts_reboots_per_bar_and_which_were_silent(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $data = $this->data('histogram', 'range=24h&group_by=type');
        $this->assertSame(['total' => 4, 'silent' => 2], $data['reboots']);
        $boots = [];
        foreach ($data['buckets'] as $i => $b) {
            if ($b['reboots'] > 0) {
                $boots[$i] = [$b['reboots'], $b['reboots_silent']];
            }
        }
        $this->assertSame([13 => [1, 0], 15 => [1, 0], 18 => [1, 1], 20 => [1, 1]], $boots);

        // The type filter narrows reboots as it does outages.
        $this->assertSame(['total' => 1, 'silent' => 1], $this->data('histogram', 'range=24h&device_types[]=ap')['reboots']);
    }

    public function test_lanes_carry_their_groups_reboots_and_a_reboot_with_no_lane_only_counts_in_the_totals(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $data = $this->data('lanes', 'range=24h&group_by=type');
        $this->assertSame(['total' => 4, 'silent' => 2], $data['reboots']);
        $this->assertSame(['type:router'], array_column($data['lanes'], 'key'));
        $r = $this->rtr->id;
        $this->assertSame([[61, 1, 0, [$r]], [72, 1, 1, [$r]]], $data['lanes'][0]['reboots']);
        $this->assertSame(1, $data['lanes'][0]['devices']);
    }

    public function test_kind_lanes_put_a_reboot_on_its_kind_or_on_the_rebooted_lane(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $data = $this->data('lanes', 'range=24h&group_by=kind');
        $this->assertSame(['kind:down', 'kind:rebooted'], array_column($data['lanes'], 'key'));
        $lanes = collect($data['lanes'])->keyBy('key');
        $this->assertSame([[61, 1, 0, [$this->rtr->id]]], $lanes['kind:down']['reboots']);

        $rebooted = $lanes['kind:rebooted'];
        $this->assertSame(['Rebooted, not seen down', 'rebooted', 3, 0, []], [$rebooted['label'], $rebooted['kind'], $rebooted['devices'], $rebooted['peak'], $rebooted['cells']]);
        // sw's reboot was in maintenance: not seen down, but not silent either
        $this->assertSame([[54, 1, 0, [$this->sw->id]], [72, 1, 1, [$this->rtr->id]], [82, 1, 1, [$this->ap->id]]], $rebooted['reboots']);
        // devices that only rebooted are named for the tooltip too
        $this->assertSame('ap', $data['names'][$this->ap->id]);

        $opened = $this->data('lanes/devices', 'range=24h&group_by=kind&lane=kind:rebooted');
        $this->assertSame(3, $opened['total']);
        $this->assertSame(['rtr', 'ap', 'sw'], array_column($opened['devices'], 'name'));
        $this->assertSame([['2026-11-17T08:30:00Z', 'maintenance', false]], $opened['devices'][2]['reboots']);
    }

    public function test_an_opened_lanes_devices_list_their_reboots_with_the_worked_out_last_boot(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $opened = $this->data('lanes/devices', 'range=24h&group_by=type&lane=type:router');
        $this->assertSame([
            ['2026-11-17T10:20:00Z', 'outage', false],
            ['2026-11-17T13:05:00Z', 'silent', false],
            ['2026-11-17T16:30:00Z', 'silent', true],
        ], $opened['devices'][0]['reboots']);
    }

    public function test_a_restricted_operator_only_counts_reboots_they_can_see(): void
    {
        $mine = Map::factory()->create();
        $theirs = Map::factory()->create();
        $visible = Device::factory()->create();
        $hidden = Device::factory()->create();
        DeviceMapPosition::create(['device_id' => $visible->id, 'map_id' => $mine->id, 'x' => 0, 'y' => 0]);
        DeviceMapPosition::create(['device_id' => $hidden->id, 'map_id' => $theirs->id, 'x' => 0, 'y' => 0]);
        $this->boot($visible, '2026-11-17 12:00:00');
        $this->boot($hidden, '2026-11-17 12:00:00');

        $user = User::factory()->create(['is_admin' => false, 'restricted' => true, 'permissions' => ['outages']]);
        $user->maps()->attach($mine->id);
        $this->actingAs($user);

        $this->assertSame(['total' => 1, 'silent' => 1], $this->data('histogram', 'range=24h')['reboots']);
        $this->assertSame(['total' => 1, 'silent' => 1], $this->data('lanes', 'range=24h')['reboots']);
    }
}

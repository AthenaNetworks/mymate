<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\NetworkInterface;
use App\Models\Site;
use App\Models\SiteLink;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Site-link binding + derived liveness (GitHub #94): the geo backhaul feed carries the
 * binding and live numbers, the write validates that an end is at the right site, and a link
 * cannot read `up` on stale or missing data.
 */
class SiteLinkLivenessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsUser();
    }

    /**
     * A site with one router and one interface on it.
     *
     * @param  array<string, mixed>  $device
     * @param  array<string, mixed>  $interface
     * @return array{0: Site, 1: Device, 2: NetworkInterface}
     */
    private function end(float $lat, float $lng, array $device = [], array $interface = []): array
    {
        $site = Site::factory()->at($lat, $lng)->create();
        $router = Device::factory()->create(['site_id' => $site->id] + $device);
        $port = NetworkInterface::factory()->create(['device_id' => $router->id] + $interface);

        return [$site, $router, $port];
    }

    /** An interface that has just produced a healthy sample at a known speed. */
    private function freshPort(array $overrides = []): array
    {
        return array_merge([
            'oper_status' => 'up',
            'speed_mbps' => 1000,
            'bps_in' => 1_000_000,
            'bps_out' => 2_000_000,
            'util_in' => 0.1,
            'util_out' => 0.2,
            'last_ts' => now(),
        ], $overrides);
    }

    public function test_backhauls_report_binding_role_and_live_throughput(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0, [], $this->freshPort());
        [$bSite, , $bPort] = $this->end(41.0, -101.0, [], $this->freshPort(['bps_in' => 9_000_000, 'bps_out' => 3_000_000]));

        $link = SiteLink::create([
            'site_a_id' => $aSite->id,
            'site_b_id' => $bSite->id,
            'media_type' => 'wireless',
            'a_interface_id' => $aPort->id,
            'b_interface_id' => $bPort->id,
            'role' => 'primary',
        ]);

        $row = $this->getJson('/api/geo/backhauls')->assertOk()->json('data.0');

        $this->assertSame($link->id, $row['id']);
        $this->assertSame('primary', $row['role']);
        $this->assertSame('up', $row['state']);
        // A->B is the busier of A's out and B's in; B->A the reverse.
        $this->assertSame(9_000_000, $row['bps_ab']);
        $this->assertSame(3_000_000, $row['bps_ba']);
        $this->assertEqualsWithDelta(0.9, $row['util_ab'], 0.01);
        $this->assertSame(1000, $row['capacity_ab_mbps']);
        $this->assertSame($aPort->id, $row['a_interface_id']);
    }

    public function test_a_link_with_no_bound_ends_still_renders_but_is_unknown(): void
    {
        $a = Site::factory()->at(40.0, -100.0)->create();
        $b = Site::factory()->at(41.0, -101.0)->create();
        SiteLink::create(['site_a_id' => $a->id, 'site_b_id' => $b->id, 'media_type' => 'fiber']);

        $row = $this->getJson('/api/geo/backhauls')->assertOk()->json('data.0');

        $this->assertSame('unknown', $row['role']);
        $this->assertSame('unknown', $row['state']);
        $this->assertSame('unbound', $row['reason']);
        $this->assertNull($row['util']);
    }

    public function test_patch_binds_an_end_and_records_the_verification(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        $bSite = Site::factory()->at(41.0, -101.0)->create();
        $link = SiteLink::create([
            'site_a_id' => $aSite->id,
            'site_b_id' => $bSite->id,
            'media_type' => 'fiber',
        ]);

        $row = $this->patchJson("/api/site-links/{$link->id}", [
            'a_interface_id' => $aPort->id,
            'role' => 'backup',
            'capacity_ab_mbps' => 10_000,
        ])->assertOk()->json('data');

        $this->assertSame($aPort->id, $row['a_interface_id']);
        $this->assertSame('backup', $row['role']);
        $this->assertSame('manual', $row['binding_source']);
        $this->assertSame(10_000, $row['capacity_ab_mbps']);
        $this->assertNotNull($row['verified_at']);

        $fresh = $link->fresh();
        $this->assertSame($aPort->id, $fresh->a_interface_id);
        $this->assertNotNull($fresh->verified_at);
    }

    public function test_an_interface_at_another_site_is_rejected(): void
    {
        [$aSite] = $this->end(40.0, -100.0);
        $bSite = Site::factory()->at(41.0, -101.0)->create();
        // The port belongs to a device at *b*, not at this link's a-end.
        [, , $wrongPort] = $this->end(42.0, -102.0);

        $link = SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $bSite->id]);

        $this->patchJson("/api/site-links/{$link->id}", ['a_interface_id' => $wrongPort->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('a_interface_id');

        $this->assertNull($link->fresh()->a_interface_id);
    }

    public function test_one_interface_cannot_be_bound_to_two_site_links(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        $bSite = Site::factory()->at(41.0, -101.0)->create();
        $cSite = Site::factory()->at(42.0, -102.0)->create();

        $first = SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $bSite->id, 'a_interface_id' => $aPort->id]);
        $second = SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $cSite->id]);

        $this->patchJson("/api/site-links/{$second->id}", ['a_interface_id' => $aPort->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('a_interface_id');

        $this->assertSame($aPort->id, $first->fresh()->a_interface_id);
    }

    public function test_a_down_router_reads_down_even_with_fresh_counters(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        [$bSite, , $bPort] = $this->end(41.0, -101.0, ['status' => DeviceStatus::Down], $this->freshPort());
        $link = SiteLink::create([
            'site_a_id' => $aSite->id, 'site_b_id' => $bSite->id,
            'a_interface_id' => $aPort->id, 'b_interface_id' => $bPort->id,
        ]);

        $row = $this->getJson('/api/geo/backhauls')->assertOk()->json('data.0');

        $this->assertSame('down', $row['state']);
        $this->assertSame('device_down', $row['reason']);
    }

    public function test_a_stale_link_is_unknown_rather_than_up(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0, [], $this->freshPort(['last_ts' => now()->subMinutes(10)]));
        [$bSite, , $bPort] = $this->end(41.0, -101.0, [], $this->freshPort(['last_ts' => now()->subMinutes(10)]));
        SiteLink::create([
            'site_a_id' => $aSite->id, 'site_b_id' => $bSite->id,
            'a_interface_id' => $aPort->id, 'b_interface_id' => $bPort->id,
        ]);

        $row = $this->getJson('/api/geo/backhauls')->assertOk()->json('data.0');

        $this->assertSame('unknown', $row['state']);
        $this->assertSame('no_data', $row['reason']);
    }

    public function test_a_saturated_link_reads_degraded(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0, [], $this->freshPort(['bps_out' => 900_000_000]));
        [$bSite, , $bPort] = $this->end(41.0, -101.0, [], $this->freshPort(['bps_in' => 900_000_000]));
        SiteLink::create([
            'site_a_id' => $aSite->id, 'site_b_id' => $bSite->id,
            'a_interface_id' => $aPort->id, 'b_interface_id' => $bPort->id,
        ]);

        $row = $this->getJson('/api/geo/backhauls')->assertOk()->json('data.0');

        $this->assertSame('degraded', $row['state']);
        $this->assertSame('saturated', $row['reason']);
    }

    public function test_throughput_composites_both_directions_from_the_bound_ends(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        [$bSite, , $bPort] = $this->end(41.0, -101.0);
        $link = SiteLink::create([
            'site_a_id' => $aSite->id, 'site_b_id' => $bSite->id,
            'a_interface_id' => $aPort->id, 'b_interface_id' => $bPort->id,
        ]);

        $ts = now()->subMinutes(2)->startOfMinute();
        foreach ([[$aPort->id, 1_000_000, 5_000_000], [$bPort->id, 5_000_000, 1_000_000]] as [$id, $in, $out]) {
            DB::table('interface_samples')->insert([
                'interface_id' => $id,
                'ts' => $ts->format('Y-m-d H:i:s'),
                'bps_in' => $in,
                'bps_out' => $out,
                'util_in' => null,
                'util_out' => null,
            ]);
        }

        $response = $this->getJson(
            "/api/site-links/{$link->id}/throughput?from=".now()->subMinutes(10)->format('Y-m-d\TH:i:s')
            .'&to='.now()->format('Y-m-d\TH:i:s')
        )->assertOk();

        // Buckets are floored to the window grid, so match on the values rather than the raw ts.
        $row = collect($response->json('data'))->first(fn (array $r) => $r['bps_ab'] === 5_000_000);

        $this->assertNotNull($row);
        $this->assertSame(5_000_000, $row['bps_ab']);
        $this->assertSame(1_000_000, $row['bps_ba']);
        $this->assertEqualsWithDelta(0.5, $row['util_ab'], 0.001);
        $this->assertSame($aPort->id, $response->json('meta.a_interface_id'));
    }

    public function test_an_interface_bound_at_one_end_of_a_link_cannot_be_the_other_end_of_another(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        $bSite = Site::factory()->at(41.0, -101.0)->create();
        $cSite = Site::factory()->at(42.0, -102.0)->create();

        // The port is the A end of a-b; c-a has site a at its B end.
        SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $bSite->id, 'a_interface_id' => $aPort->id]);
        $other = SiteLink::create(['site_a_id' => $cSite->id, 'site_b_id' => $aSite->id]);

        $this->patchJson("/api/site-links/{$other->id}", ['b_interface_id' => $aPort->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('b_interface_id');

        $this->assertNull($other->fresh()->b_interface_id);
    }

    public function test_the_database_refuses_one_port_on_two_links_in_the_same_column(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        $bSite = Site::factory()->at(41.0, -101.0)->create();
        $cSite = Site::factory()->at(42.0, -102.0)->create();
        SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $bSite->id, 'a_interface_id' => $aPort->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $cSite->id, 'a_interface_id' => $aPort->id]);
    }

    public function test_unbinding_the_last_end_clears_the_verification(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        [$bSite, , $bPort] = $this->end(41.0, -101.0);
        $link = SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $bSite->id]);

        $this->patchJson("/api/site-links/{$link->id}", ['a_interface_id' => $aPort->id, 'b_interface_id' => $bPort->id])->assertOk();
        $verifiedAt = $link->fresh()->verified_at;

        // One end still bound: still a manual, verified binding, and unbinding doesn't re-verify it.
        $this->travel(5)->minutes();
        $row = $this->patchJson("/api/site-links/{$link->id}", ['a_interface_id' => null])->assertOk()->json('data');
        $this->assertNull($row['a_interface_id']);
        $this->assertSame('manual', $row['binding_source']);
        $this->assertTrue($link->fresh()->verified_at->equalTo($verifiedAt));

        $row = $this->patchJson("/api/site-links/{$link->id}", ['b_interface_id' => null])->assertOk()->json('data');
        $this->assertSame('import', $row['binding_source']);
        $this->assertNull($row['verified_at']);
        $this->assertSame('unbound', $row['reason']);
    }

    public function test_an_unbind_on_an_unbound_link_does_not_claim_a_verification(): void
    {
        $a = Site::factory()->at(40.0, -100.0)->create();
        $b = Site::factory()->at(41.0, -101.0)->create();
        $link = SiteLink::create(['site_a_id' => $a->id, 'site_b_id' => $b->id]);

        $row = $this->patchJson("/api/site-links/{$link->id}", ['a_interface_id' => null, 'role' => 'backup'])
            ->assertOk()->json('data');

        $this->assertSame('import', $row['binding_source']);
        $this->assertNull($row['verified_at']);
        $this->assertSame('backup', $row['role']);
    }

    public function test_a_non_admin_cannot_edit_a_site_link(): void
    {
        [$aSite, , $aPort] = $this->end(40.0, -100.0);
        $bSite = Site::factory()->at(41.0, -101.0)->create();
        $link = SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $bSite->id]);

        $this->actingAs(User::factory()->create(['is_admin' => false, 'restricted' => false]));

        $this->patchJson("/api/site-links/{$link->id}", ['a_interface_id' => $aPort->id, 'role' => 'primary'])
            ->assertForbidden();

        $fresh = $link->fresh();
        $this->assertNull($fresh->a_interface_id);
        $this->assertSame('unknown', $fresh->role);
    }

    public function test_a_device_that_moved_site_no_longer_carries_the_link(): void
    {
        [$aSite, $aRouter, $aPort] = $this->end(40.0, -100.0, [], $this->freshPort());
        $bSite = Site::factory()->at(41.0, -101.0)->create();
        SiteLink::create(['site_a_id' => $aSite->id, 'site_b_id' => $bSite->id, 'a_interface_id' => $aPort->id]);

        // A bulk site assignment doesn't fire model events, so this is what the read path sees.
        Device::whereKey($aRouter->id)->update(['site_id' => Site::factory()->create()->id]);

        $row = $this->getJson('/api/geo/backhauls')->assertOk()->json('data.0');

        $this->assertSame('unknown', $row['state']);
        $this->assertSame('unbound', $row['reason']);
        $this->assertNull($row['capacity_ab_mbps']);
    }

    public function test_a_device_that_refreshes_its_counters_slowly_does_not_flicker_to_unknown(): void
    {
        config(['mymate.poll.interval' => 12, 'mymate.poll.counter_stale_window' => 60]);
        // 50s old: past three 12s polls, but inside the window a slow-refreshing device is allowed.
        [$aSite, , $aPort] = $this->end(40.0, -100.0, [], $this->freshPort(['last_ts' => now()->subSeconds(50)]));
        [$bSite, , $bPort] = $this->end(41.0, -101.0, [], $this->freshPort(['last_ts' => now()->subSeconds(50)]));
        SiteLink::create([
            'site_a_id' => $aSite->id, 'site_b_id' => $bSite->id,
            'a_interface_id' => $aPort->id, 'b_interface_id' => $bPort->id,
        ]);

        $this->assertSame('up', $this->getJson('/api/geo/backhauls')->assertOk()->json('data.0.state'));
    }
}

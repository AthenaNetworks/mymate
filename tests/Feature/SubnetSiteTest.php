<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Enums\DiscoveryStatus;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\Device;
use App\Models\DiscoveryCandidate;
use App\Models\Site;
use App\Models\Subnet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** A discovery range's site: devices added from the range land there, and existing ones can follow. */
class SubnetSiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // promoting kicks discovery + poll jobs
    }

    private function candidate(string $ip, ?int $agentId = null): DiscoveryCandidate
    {
        return DiscoveryCandidate::factory()->create([
            'ip' => $ip,
            'agent_id' => $agentId,
            'detected_method' => PollMethod::Snmp,
            'status' => DiscoveryStatus::New,
        ]);
    }

    private function approve(DiscoveryCandidate $c, array $body = []): Device
    {
        $id = $this->postJson("/api/discovery-candidates/{$c->id}/approve", $body)->assertCreated()->json('data.id');

        return Device::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_a_range_stores_its_site_and_validates_it(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();

        $id = $this->postJson('/api/subnets', ['cidr' => '10.40.0.0/16', 'site_id' => $site->id])
            ->assertCreated()->assertJsonPath('data.site_id', $site->id)->json('data.id');
        $this->patchJson("/api/subnets/{$id}", ['site_id' => null])->assertOk()->assertJsonPath('data.site_id', null);
        $this->patchJson("/api/subnets/{$id}", ['site_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('site_id');
    }

    public function test_a_device_added_from_a_range_lands_at_its_site(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();
        Subnet::factory()->create(['cidr' => '10.41.0.0/16', 'site_id' => $site->id]);

        $c = $this->candidate('10.41.3.9');
        $this->getJson('/api/discovery-candidates')->assertOk()
            ->assertJsonFragment(['target_site' => ['id' => $site->id, 'name' => $site->name]]);

        $device = $this->approve($c);
        $this->assertSame($site->id, $device->site_id);
        $this->assertSame('discovery', $device->site_source);
    }

    public function test_the_most_specific_range_with_a_site_wins_even_past_one_with_only_a_map(): void
    {
        $this->actingAsUser();
        $region = Site::factory()->create();
        $tower = Site::factory()->create();
        Subnet::factory()->create(['cidr' => '10.42.0.0/16', 'site_id' => $region->id]);
        Subnet::factory()->create(['cidr' => '10.42.7.0/24', 'site_id' => $tower->id]);
        // A /24 that sets only a map doesn't hide the /16's site.
        Subnet::factory()->create(['cidr' => '10.42.8.0/24', 'site_id' => null]);

        $this->assertSame($tower->id, $this->approve($this->candidate('10.42.7.5'))->site_id);
        $this->assertSame($region->id, $this->approve($this->candidate('10.42.8.5'))->site_id);
    }

    public function test_a_range_scanned_by_an_agent_only_sites_that_agents_devices(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();
        $agent = Agent::factory()->create();
        Subnet::factory()->create(['cidr' => '10.43.0.0/16', 'site_id' => $site->id, 'agent_id' => $agent->id]);

        $this->assertNull($this->approve($this->candidate('10.43.1.1'))->site_id);
        $this->assertSame($site->id, $this->approve($this->candidate('10.43.1.1', $agent->id))->site_id);
    }

    public function test_the_add_dialog_can_pick_another_site_or_none(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();
        $other = Site::factory()->create();
        Subnet::factory()->create(['cidr' => '10.44.0.0/16', 'site_id' => $site->id]);

        $picked = $this->approve($this->candidate('10.44.0.1'), ['site_id' => $other->id]);
        $this->assertSame([$other->id, 'manual'], [$picked->site_id, $picked->site_source]);

        $none = $this->approve($this->candidate('10.44.0.2'), ['site_id' => null]);
        $this->assertSame([null, null], [$none->site_id, $none->site_source]);

        $url = "/api/discovery-candidates/{$this->candidate('10.44.0.3')->id}/approve";
        $this->postJson($url, ['site_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('site_id');
    }

    public function test_no_range_site_leaves_the_device_at_no_site(): void
    {
        $this->actingAsUser();
        Subnet::factory()->create(['cidr' => '10.45.0.0/16']);

        $device = $this->approve($this->candidate('10.45.0.1'));
        $this->assertSame([null, null], [$device->site_id, $device->site_source]);
    }

    public function test_devices_already_in_a_range_can_be_put_at_its_site(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();
        $tower = Site::factory()->create();
        $subnet = Subnet::factory()->create(['cidr' => '10.46.0.0/16', 'site_id' => $site->id]);
        Subnet::factory()->create(['cidr' => '10.46.9.0/24', 'site_id' => $tower->id]);

        $free = Device::factory()->create(['mgmt_ip' => '10.46.1.1']);
        $suggested = Device::factory()->create(['mgmt_ip' => '10.46.1.2', 'site_source' => 'nearest']);
        $elsewhere = Device::factory()->create(['mgmt_ip' => '10.46.1.3', 'site_id' => $tower->id, 'site_source' => 'import']);
        $byHand = Device::factory()->create(['mgmt_ip' => '10.46.1.4', 'site_source' => 'manual']);
        $inner = Device::factory()->create(['mgmt_ip' => '10.46.9.1']); // its /24 sets another site
        $outside = Device::factory()->create(['mgmt_ip' => '10.47.0.1']);
        $internet = Device::factory()->create(['mgmt_ip' => '10.46.1.5', 'device_type' => DeviceType::Internet]);
        $agented = Device::factory()->create(['mgmt_ip' => '10.46.1.6', 'agent_id' => Agent::factory()->create()->id]);

        $this->getJson("/api/subnets/{$subnet->id}/site-devices")->assertOk()
            ->assertJsonPath('data.would_move', 2)->assertJsonPath('data.moved', 0)
            ->assertJsonPath('data.elsewhere', 1)->assertJsonPath('data.by_hand', 1);
        $this->assertNull($free->fresh()->site_id); // counting moves nothing

        $this->postJson("/api/subnets/{$subnet->id}/site-devices")->assertOk()->assertJsonPath('data.moved', 2);

        foreach ([$free, $suggested] as $d) {
            $this->assertSame([$site->id, 'discovery'], [$d->fresh()->site_id, $d->fresh()->site_source]);
        }
        $this->assertSame($tower->id, $elsewhere->fresh()->site_id);
        foreach ([$byHand, $inner, $outside, $internet, $agented] as $d) {
            $this->assertNull($d->fresh()->site_id);
        }
    }

    public function test_putting_devices_at_a_site_needs_a_site_and_an_admin(): void
    {
        $this->actingAsUser();
        $bare = Subnet::factory()->create(['cidr' => '10.48.0.0/16']);
        $this->postJson("/api/subnets/{$bare->id}/site-devices")->assertUnprocessable();

        $sited = Subnet::factory()->create(['cidr' => '10.49.0.0/16', 'site_id' => Site::factory()->create()->id]);
        $this->actingAs(User::factory()->create());
        $this->getJson("/api/subnets/{$sited->id}/site-devices")->assertForbidden();
        $this->postJson("/api/subnets/{$sited->id}/site-devices")->assertForbidden();
    }

    public function test_the_sites_list_shows_each_sites_ranges_and_deleting_a_site_keeps_the_range(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();
        $subnet = Subnet::factory()->create(['cidr' => '10.50.0.0/16', 'label' => 'North', 'site_id' => $site->id]);

        $row = collect($this->getJson('/api/sites')->assertOk()->json('data'))->firstWhere('id', $site->id);
        $this->assertSame([['id' => $subnet->id, 'cidr' => '10.50.0.0/16', 'label' => 'North']], $row['ranges']);

        $this->deleteJson("/api/sites/{$site->id}")->assertNoContent();
        $this->assertNull($subnet->fresh()->site_id);
    }
}

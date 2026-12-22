<?php

namespace Tests\Feature;

use App\Actions\Sites\SiteSuggestions;
use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Suggested sites: the groupings SiteGroups makes, for devices that have no site yet. */
class SiteSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $name, DeviceType $type, string $ip, ?Device $parent = null, array $extra = []): Device
    {
        return Device::factory()->create([
            'name' => $name, 'device_type' => $type, 'mgmt_ip' => $ip, 'parent_device_id' => $parent?->id,
        ] + $extra);
    }

    /** @return array<string, array<string, mixed>> suggestions by key */
    private function suggestions(): array
    {
        return collect($this->getJson('/api/site-suggestions')->assertOk()->json('data'))->keyBy('key')->all();
    }

    public function test_routers_and_address_blocks_become_suggestions_largest_first(): void
    {
        $this->actingAsUser();
        $isp = $this->device('ISP', DeviceType::Internet, '203.0.113.1');
        $router = $this->device('rtr-10.17.1-ACME-401-Bldg2 LAN', DeviceType::Router, '10.17.1.1', $isp);
        $sw = $this->device('Bldg2 SW1', DeviceType::Switch, '10.17.0.71', $router);
        $this->device('Bldg2 AP1', DeviceType::Ap, '10.17.0.81', $sw, ['status' => 'down']);
        $this->device('10.17.7.12', DeviceType::Unknown, '10.17.7.12'); // no topology: joins by its block
        $this->device('Display adapter', DeviceType::Unknown, '172.31.5.26');
        $this->device('Room panel', DeviceType::Unknown, '172.31.5.51');

        $res = $this->getJson('/api/site-suggestions')->assertOk();
        $this->assertSame(["router:{$router->id}", 'block:172.31.5'], array_column($res->json('data'), 'key'));

        $s = $res->json('data.0');
        $this->assertSame('router', $s['found_by']);
        $this->assertSame('ACME 401 Bldg2', $s['name']);
        $this->assertSame(['id' => $router->id, 'name' => $router->name], $s['router']);
        $this->assertSame(4, $s['device_count']);
        $this->assertSame(1, $s['devices_down']);
        $this->assertSame(['10.17.x'], $s['blocks']);
        $this->assertSame(['rtr-10.17.1-ACME-401-Bldg2 LAN', 'Bldg2 SW1', 'Bldg2 AP1'], $s['sample']); // by type; bare addresses left out
        $this->assertCount(4, $s['devices']);
        $this->assertSame(['id', 'name', 'mgmt_ip', 'device_type', 'status', 'paused'], array_keys($s['devices'][0]));

        $b = $res->json('data.1');
        $this->assertSame('block', $b['found_by']);
        $this->assertNull($b['name']);
        $this->assertSame(['172.31.5.x'], $b['blocks']);
    }

    public function test_devices_with_a_site_or_removed_by_hand_are_left_out_and_leaners_join_their_site(): void
    {
        $this->actingAsUser();
        $site = Site::create(['name' => 'Lakeside']);
        $router = $this->device('LS Lakeside CPE', DeviceType::Router, '10.27.0.1', null, ['site_id' => $site->id]);
        $this->device('Lakeside SW1', DeviceType::Switch, '10.27.0.71', $router, ['site_id' => $site->id]);
        $new = $this->device('Lakeside AP9', DeviceType::Ap, '10.27.0.89', $router); // behind a sited router
        $this->device('Lakeside printer', DeviceType::Unknown, '10.27.7.20', null, ['site_source' => 'manual']); // taken off by hand

        $s = $this->suggestions();
        $this->assertSame(["site:{$site->id}"], array_keys($s));
        $this->assertSame('site', $s["site:{$site->id}"]['found_by']);
        $this->assertSame(['id' => $site->id, 'name' => 'Lakeside'], $s["site:{$site->id}"]['site']);
        $this->assertSame(1, $s["site:{$site->id}"]['device_count']);

        $this->postJson('/api/site-suggestions/apply', ['sites' => [['keys' => ["site:{$site->id}"]]]])
            ->assertOk()->assertJsonPath('data.created', 0)->assertJsonPath('data.assigned', 1);
        $this->assertSame([$site->id, 'suggested'], [$new->fresh()->site_id, $new->fresh()->site_source]);
    }

    public function test_applying_creates_sites_and_can_merge_suggestions_into_one(): void
    {
        $this->actingAsUser();
        $router = $this->device('BMT DNSResponder', DeviceType::Router, '10.4.0.1');
        $sw = $this->device('BMT Mainstack 1', DeviceType::Switch, '10.4.10.86', $router);
        $host = $this->device('BMT-NTX-A', DeviceType::Server, '10.13.0.11');
        $fernley = $this->device('Fernley CPE', DeviceType::Router, '10.209.1.1');

        $res = $this->postJson('/api/site-suggestions/apply', ['sites' => [
            ['name' => 'BMT', 'kind' => 'office', 'keys' => ["router:{$router->id}", 'block:10.13']],
            ['name' => 'Fernley Warehouse', 'keys' => ["router:{$fernley->id}"]],
        ]])->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.assigned', 4);

        $bmt = Site::query()->where('name', 'BMT')->firstOrFail();
        $this->assertSame('office', $bmt->kind);
        $this->assertEqualsCanonicalizing([$router->id, $sw->id, $host->id], Device::query()->where('site_id', $bmt->id)->pluck('id')->all());
        $this->assertSame('other', Site::query()->where('name', 'Fernley Warehouse')->value('kind'));
        $this->assertSame('suggested', $host->fresh()->site_source);
        $this->assertSame($res->json('data.sites'), [$bmt->id, Site::query()->where('name', 'Fernley Warehouse')->value('id')]);
        $this->assertSame([], $this->suggestions()); // all placed now
    }

    public function test_a_new_site_needs_a_name_and_nothing_is_kept_when_one_has_none(): void
    {
        $this->actingAsUser();
        $a = $this->device('Router A', DeviceType::Router, '10.1.0.1');
        $this->device('Loose', DeviceType::Server, '172.16.5.5');

        $this->postJson('/api/site-suggestions/apply', ['sites' => [
            ['name' => 'A', 'keys' => ["router:{$a->id}"]],
            ['name' => '', 'keys' => ['block:172.16.5']],
        ]])->assertStatus(422);
        $this->assertSame(0, Site::query()->count());
        $this->assertNull($a->fresh()->site_id);
    }

    public function test_suggestions_are_for_admins_only(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/site-suggestions')->assertForbidden();
        $this->postJson('/api/site-suggestions/apply', ['sites' => [['name' => 'X', 'keys' => ['block:10.1']]]])->assertForbidden();
    }

    public function test_names_come_from_the_router_without_the_address_prefix_or_trailing_words(): void
    {
        $this->assertSame('ACME 401 Bldg2', SiteSuggestions::nameFrom('rtr-10.17.1-ACME-401-Bldg2 LAN'));
        $this->assertSame('NR 38089 MT FernleyWarehouse', SiteSuggestions::nameFrom('NR 38089 MT - FernleyWarehouse CPE'));
        $this->assertSame('BTR AL1', SiteSuggestions::nameFrom('BTR-AL1-Edge-Tmp'));
        $this->assertSame('Deer Park', SiteSuggestions::nameFrom('Deer Park CPE LAN'));
        $this->assertSame('BMT DNSResponder 240304', SiteSuggestions::nameFrom('BMT DNSResponder 240304'));
        $this->assertSame('CPE', SiteSuggestions::nameFrom('CPE'));
    }
}

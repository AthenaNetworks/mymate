<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Link;
use App\Models\Map;
use App\Models\MapShare;
use App\Models\NetworkInterface;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Public wallboard share links (GitHub #15). The security-critical properties: the token gates
 * access, the payload never leaks secrets, disabled/unknown tokens 404, and only admins can mint.
 */
class PublicWallboardTest extends TestCase
{
    use RefreshDatabase;

    private function mapWithDevice(): array
    {
        $map = Map::factory()->create(['name' => 'NOC']);
        $device = Device::factory()->create([
            'name' => 'core1',
            'mgmt_ip' => '10.9.9.9',
        ]);
        DeviceMapPosition::create(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 12, 'y' => 34]);

        return [$map, $device];
    }

    public function test_admin_can_mint_and_a_valid_token_serves_the_map(): void
    {
        $this->actingAsUser();
        [$map, $device] = $this->mapWithDevice();

        $share = $this->postJson("/api/maps/{$map->id}/shares", ['label' => 'Lobby TV'])
            ->assertCreated()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.label', 'Lobby TV');

        $url = $share->json('data.url');
        $this->assertStringContainsString('/wall/', $url);
        $token = str($url)->afterLast('/wall/')->toString();

        // The public endpoints work with no authentication at all.
        app('auth')->forgetGuards();
        $this->getJson("/api/public/wall/{$token}/map")->assertOk()->assertJsonPath('data.name', 'NOC');
        $this->getJson("/api/public/wall/{$token}/devices")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'core1');
    }

    public function test_public_device_payload_never_leaks_secrets(): void
    {
        [$map, $device] = $this->mapWithDevice();
        $token = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true])->token;

        $res = $this->getJson("/api/public/wall/{$token}/devices")->assertOk();

        // The management address must be nulled, and no credential/agent fields present.
        $res->assertJsonPath('data.0.mgmt_ip', null);
        $body = $res->json('data.0');
        foreach (['credential_id', 'ssh_credential_id', 'routeros_credential_id', 'agent_id', 'serial', 'poll_method'] as $secret) {
            $this->assertArrayNotHasKey($secret, $body, "public payload leaked {$secret}");
        }
        // The raw IP string must not appear anywhere in the response.
        $this->assertStringNotContainsString('10.9.9.9', $res->getContent());
    }

    public function test_wallboard_is_not_told_about_parents_on_other_maps(): void
    {
        [$map, $device] = $this->mapWithDevice();
        $device->update(['parent_device_id' => Device::factory()->create(['name' => 'secret-core'])->id]);
        $token = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true])->token;

        $res = $this->getJson("/api/public/wall/{$token}/map")->assertOk();
        $this->assertArrayNotHasKey('outside_parents', $res->json('data'));
        $this->assertStringNotContainsString('secret-core', $res->getContent());
    }

    public function test_wallboard_omits_links_to_devices_on_no_map(): void
    {
        [$map, $device] = $this->mapWithDevice();
        $hidden = Device::factory()->create(['mgmt_ip' => '10.9.9.10']); // linked, but on no map
        $ifA = NetworkInterface::factory()->create(['device_id' => $device->id]);
        $ifB = NetworkInterface::factory()->create(['device_id' => $hidden->id]);
        Link::create(['a_device_id' => $device->id, 'a_interface_id' => $ifA->id, 'b_device_id' => $hidden->id, 'b_interface_id' => $ifB->id]);
        $token = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true])->token;

        // Same builder as the authenticated map: no dead portal stub on the NOC screen either.
        $this->getJson("/api/public/wall/{$token}/map")
            ->assertOk()
            ->assertJsonCount(1, 'data.positions')
            ->assertJsonCount(0, 'data.inter_map_links');
    }

    public function test_links_endpoint_only_returns_links_with_both_ends_on_the_map(): void
    {
        [$map, $device] = $this->mapWithDevice();
        $peer = Device::factory()->create(['mgmt_ip' => '10.9.9.11']);
        DeviceMapPosition::create(['device_id' => $peer->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        $offMap = Device::factory()->create(['mgmt_ip' => '10.9.9.12']); // on no map this share covers
        $ifA = NetworkInterface::factory()->create(['device_id' => $device->id]);
        $ifB = NetworkInterface::factory()->create(['device_id' => $peer->id]);
        $ifC = NetworkInterface::factory()->create(['device_id' => $offMap->id, 'name' => 'secret-uplink']);
        $onMap = Link::create(['a_device_id' => $device->id, 'a_interface_id' => $ifA->id, 'b_device_id' => $peer->id, 'b_interface_id' => $ifB->id]);
        Link::create(['a_device_id' => $offMap->id, 'a_interface_id' => $ifC->id, 'b_device_id' => $device->id, 'b_interface_id' => $ifA->id]);
        $token = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true])->token;

        $res = $this->getJson("/api/public/wall/{$token}/links")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $onMap->id);
        $this->assertStringNotContainsString('secret-uplink', $res->getContent());
    }

    public function test_disabled_and_unknown_tokens_404(): void
    {
        [$map] = $this->mapWithDevice();
        $disabled = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => false]);

        $this->getJson("/api/public/wall/{$disabled->token}/map")->assertNotFound();
        $this->getJson('/api/public/wall/deadbeefdeadbeef/map')->assertNotFound();
        $this->get("/wall/{$disabled->token}")->assertNotFound();
    }

    public function test_non_admin_cannot_mint_a_share(): void
    {
        $viewer = User::factory()->create(['is_admin' => false]);
        [$map] = $this->mapWithDevice();

        $this->actingAs($viewer)
            ->postJson("/api/maps/{$map->id}/shares", ['label' => 'nope'])
            ->assertForbidden();
    }

    public function test_non_admin_cannot_list_share_links(): void
    {
        // Each listed URL carries its token: a no-login view of the map a viewer could pass on.
        [$map] = $this->mapWithDevice();
        MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true]);

        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->getJson("/api/maps/{$map->id}/shares")->assertForbidden();
    }

    public function test_revoking_a_share_kills_the_link(): void
    {
        $this->actingAsUser();
        [$map] = $this->mapWithDevice();
        $share = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true]);

        $this->getJson("/api/public/wall/{$share->token}/map")->assertOk();
        $this->deleteJson("/api/maps/{$map->id}/shares/{$share->id}")->assertNoContent();
        $this->getJson("/api/public/wall/{$share->token}/map")->assertNotFound();
    }
}

<?php

namespace Tests\Feature;

use App\Actions\Sites\ImportSiteLinks;
use App\Models\Device;
use App\Models\NetworkInterface;
use App\Models\Site;
use App\Models\SiteLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The OSS re-import of site links against what an operator set on them (GitHub #94): bindings,
 * role, capacity and a hand-picked media type survive, a pair listed the other way round keeps
 * its orientation, and a binding whose device moved site is dropped instead of failing the import.
 */
class SiteLinkImportTest extends TestCase
{
    use RefreshDatabase;

    private Site $north;

    private Site $south;

    private NetworkInterface $northPort;

    private NetworkInterface $southPort;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsUser();

        $this->north = Site::factory()->at(40.0, -100.0)->create(['external_ref' => 'oss:north']);
        $this->south = Site::factory()->at(41.0, -101.0)->create(['external_ref' => 'oss:south']);
        $this->northPort = NetworkInterface::factory()->create([
            'device_id' => Device::factory()->create(['site_id' => $this->north->id])->id,
        ]);
        $this->southPort = NetworkInterface::factory()->create([
            'device_id' => Device::factory()->create(['site_id' => $this->south->id])->id,
        ]);
    }

    private function import(string $rows): array
    {
        $path = tempnam(sys_get_temp_dir(), 'mmcsv').'.csv';
        file_put_contents($path, "site_a_ref,site_b_ref,media_type\n".$rows);

        try {
            return app(ImportSiteLinks::class)($path);
        } finally {
            @unlink($path);
        }
    }

    /** Import north-south, then bind both ends and set the operator's fields through the API. */
    private function boundLink(): SiteLink
    {
        $this->import("oss:north,oss:south,fiber\n");
        $link = SiteLink::sole();

        $this->patchJson("/api/site-links/{$link->id}", [
            'a_interface_id' => $this->northPort->id,
            'b_interface_id' => $this->southPort->id,
            'role' => 'primary',
            'capacity_ab_mbps' => 500,
        ])->assertOk();

        return $link;
    }

    public function test_a_pair_listed_the_other_way_round_keeps_its_orientation_and_binding(): void
    {
        $link = $this->boundLink();

        $summary = $this->import("oss:south,oss:north,fiber\n");

        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0], $summary);
        $fresh = $link->fresh();
        $this->assertSame($this->north->id, $fresh->site_a_id);
        $this->assertSame($this->south->id, $fresh->site_b_id);
        $this->assertSame($this->northPort->id, $fresh->a_interface_id);
        $this->assertSame($this->southPort->id, $fresh->b_interface_id);
        $this->assertSame('primary', $fresh->role);
        $this->assertSame(500, $fresh->capacity_ab_mbps);
        $this->assertSame('manual', $fresh->binding_source);
    }

    public function test_a_binding_whose_device_moved_site_is_dropped_and_the_import_still_runs(): void
    {
        $link = $this->boundLink();
        $elsewhere = Site::factory()->create();
        Device::whereKey($this->southPort->device_id)->update(['site_id' => $elsewhere->id]);

        $summary = $this->import("oss:north,oss:south,fiber\n");

        $this->assertSame(1, $summary['updated']);
        $fresh = $link->fresh();
        $this->assertSame($this->northPort->id, $fresh->a_interface_id);
        $this->assertNull($fresh->b_interface_id);
        $this->assertSame('manual', $fresh->binding_source);
    }

    public function test_dropping_the_last_moved_binding_clears_the_verification(): void
    {
        $link = $this->boundLink();
        $elsewhere = Site::factory()->create();
        Device::query()->whereKey([$this->northPort->device_id, $this->southPort->device_id])
            ->update(['site_id' => $elsewhere->id]);

        $this->import("oss:north,oss:south,fiber\n");

        $fresh = $link->fresh();
        $this->assertNull($fresh->a_interface_id);
        $this->assertNull($fresh->b_interface_id);
        $this->assertSame('import', $fresh->binding_source);
        $this->assertNull($fresh->verified_at);
    }

    public function test_a_media_type_picked_by_hand_survives_the_import(): void
    {
        $this->import("oss:north,oss:south,fiber\n");
        $link = SiteLink::sole();
        $this->assertSame('fiber', $link->media_type);

        $this->patchJson("/api/site-links/{$link->id}", ['media_type' => 'wireless'])->assertOk();
        $this->import("oss:north,oss:south,fiber\n");
        $this->assertSame('wireless', $link->fresh()->media_type);

        // Clearing it hands the field back to the import.
        $this->patchJson("/api/site-links/{$link->id}", ['media_type' => null])->assertOk();
        $this->import("oss:north,oss:south,other\n");
        $this->assertSame('other', $link->fresh()->media_type);
    }
}

<?php

namespace Tests\Feature;

use App\Actions\Sites\ImportSites;
use App\Models\Site;
use App\Models\SiteKind;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Site kinds admins define in Settings, in place of the fixed list that was in code. */
class SiteKindApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeded_kinds_are_listed_in_order_with_how_many_sites_use_them(): void
    {
        $this->actingAsUser();
        Site::factory()->create(['kind' => 'tower']);

        $res = $this->getJson('/api/site-kinds')->assertOk();
        $this->assertSame(['tower', 'cabinet', 'pop', 'office', 'data_center', 'other'], array_column($res->json('data'), 'key'));
        $this->assertSame('Data center', $res->json('data.4.label'));
        $this->assertSame(1, $res->json('data.0.site_count'));
    }

    public function test_an_admin_adds_renames_and_reorders_kinds(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/site-kinds', ['label' => 'Job site'])->assertCreated()
            ->assertJsonPath('data.key', 'job_site')->assertJsonPath('data.sort', 70);
        $this->postJson('/api/site-kinds', ['label' => 'job site'])->assertStatus(422); // labels are unique, ignoring case
        $id = SiteKind::query()->where('key', 'job_site')->value('id');

        $this->patchJson("/api/site-kinds/{$id}", ['label' => 'Jobsite'])->assertOk()
            ->assertJsonPath('data.label', 'Jobsite')->assertJsonPath('data.key', 'job_site');

        $this->postJson('/api/site-kinds/order', ['keys' => ['job_site', 'office', 'tower']])->assertNoContent();
        $this->assertSame(['job_site', 'office', 'tower'], array_slice(array_column($this->getJson('/api/site-kinds')->json('data'), 'key'), 0, 3));
    }

    public function test_a_long_or_repeated_label_still_gets_a_short_unused_key(): void
    {
        $this->assertSame('a_very_long_name', SiteKind::keyFor('A very long name for a kind'));
        SiteKind::query()->create(['key' => 'a_very_long_name', 'label' => 'x']);
        $this->assertSame('a_very_long_na_2', SiteKind::keyFor('A very long name for a kind'));
    }

    public function test_a_kind_in_use_and_other_cannot_be_removed(): void
    {
        $this->actingAsUser();
        Site::factory()->create(['kind' => 'office']);
        $office = SiteKind::query()->where('key', 'office')->value('id');
        $other = SiteKind::query()->where('key', 'other')->value('id');
        $cabinet = SiteKind::query()->where('key', 'cabinet')->value('id');

        $this->deleteJson("/api/site-kinds/{$office}")->assertStatus(422)->assertJsonPath('message', '1 site is this kind. Give them another kind first.');
        $this->deleteJson("/api/site-kinds/{$other}")->assertStatus(422);
        $this->deleteJson("/api/site-kinds/{$cabinet}")->assertNoContent();
        $this->assertDatabaseMissing('site_kinds', ['key' => 'cabinet']);
    }

    public function test_only_admins_change_kinds(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/site-kinds')->assertOk();
        $this->postJson('/api/site-kinds', ['label' => 'Nope'])->assertForbidden();
    }

    public function test_a_site_takes_only_a_defined_kind(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/sites', ['name' => 'HQ', 'kind' => 'office'])->assertCreated()->assertJsonPath('data.kind', 'office');
        $this->postJson('/api/sites', ['name' => 'Moon', 'kind' => 'moonbase'])->assertStatus(422)->assertJsonValidationErrors(['kind']);
    }

    public function test_the_csv_import_reads_a_kind_by_key_or_label_and_falls_back_to_other(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sites');
        file_put_contents($path, "name,external_ref,kind\nA,r1,Data Center\nB,r2,pop\nC,r3,moonbase\n");
        app(ImportSites::class)($path);
        unlink($path);

        $this->assertSame(['r1' => 'data_center', 'r2' => 'pop', 'r3' => 'other'], Site::query()->orderBy('external_ref')->pluck('kind', 'external_ref')->all());
    }
}

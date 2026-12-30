<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TopologyController;
use App\Models\Device;
use App\Models\Link;
use App\Models\TopologyChange;
use App\Models\TopologyMark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsWarehouse;
use Tests\TestCase;

/** Settling by hand what the topology check can't: confirmed, intended or dismissed. */
class TopologyMarkTest extends TestCase
{
    use BuildsWarehouse, RefreshDatabase;

    private User $admin;

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin ??= User::factory()->admin()->create(['name' => 'Sam Rivera']));
    }

    /**
     * @param  ?array<string, mixed>  $place
     * @return array<string, mixed>
     */
    private function item(Device $d, ?array $place = null): array
    {
        return ['device' => $d->id, 'state' => $this->check($d)['state']] + ($place !== null ? ['place' => $place] : []);
    }

    /**
     * @param  array<string, mixed>  ...$items
     * @return array<string, mixed>
     */
    private function settle(string $kind, ?string $note, array ...$items): array
    {
        return $this->asAdmin()->postJson('/api/topologies/marks', ['kind' => $kind, 'note' => $note, 'items' => $items])->assertOk()->json('data');
    }

    /** A camera the network never sees, linked to the MDF, with a parent or without. */
    private function silent(string $name, string $port, bool $parent = true): Device
    {
        $d = $this->device($name, 'unknown', $parent ? ['parent_device_id' => $this->mdf->id] : []);
        $this->link($this->mdf, $port, $d, null);

        return $d;
    }

    /** Bay 3's record says the MDF, and it's found on Bay 2 port 49. */
    private function moved(): Device
    {
        $bay3 = $this->device('Bay 3', 'switch', ['parent_device_id' => $this->mdf->id]);
        $bay2 = $this->bay('Bay 2', '25', $bay3);
        $this->learns($bay2, '49', $bay3);
        $this->learns($bay3, '49', self::GATEWAY);
        $this->port($this->mdf, '26', 'down');
        $this->link($this->mdf, '26', $bay3, '49');

        return $bay3;
    }

    /** @return array{0: string, 1: ?bool} the result, and whether a mark stands */
    private function state(Device $d): array
    {
        $r = $this->check($d);

        return [$r['result'], $r['mark']['stands'] ?? null];
    }

    public function test_a_record_the_network_cannot_show_is_confirmed(): void
    {
        $cam = $this->silent('Camera', '7');
        $this->twoReads();
        $this->assertSame(['unverified', null], $this->state($cam));

        $done = $this->settle('confirmed', ' checked on site ', $this->item($cam));
        $this->assertSame([[$cam->id], [], [], []], [$done['settled'], $done['changed'], $done['disputed'], $done['skipped']]);
        $r = $this->check($cam);
        $this->assertSame(['confirmed', 'checked on site', 'Sam Rivera', true], [$r['result'], $r['mark']['note'], $r['mark']['user']['name'], $r['mark']['stands']]);
        $this->assertSame([], $r['changes']);

        // Still there after the scheduled check, and counted apart from the rest, here and in the list.
        $this->twoReads();
        $this->assertSame(['confirmed', true], $this->state($cam));
        $counts = $this->getJson('/api/topologies/check?site='.$this->site->id)->assertOk()->json('data.counts');
        $this->assertSame([1, 0], [$counts['settled'], $counts['unverified']]);
        $row = collect($this->getJson('/api/topologies')->assertOk()->json('data'))->firstWhere('id', $this->site->id);
        $this->assertEquals($counts, $row['counts']);
    }

    public function test_confirming_takes_a_missing_parent_from_the_link_and_can_be_undone(): void
    {
        $cam = $this->silent('Camera', '7', false);
        $this->twoReads();
        $item = $this->item($cam);

        $preview = $this->asAdmin()->postJson('/api/topologies/marks/preview', ['kind' => 'confirmed', 'items' => [$item]])->assertOk()->json('data');
        $this->assertSame(['parent'], array_column($preview['devices'][0]['changes'], 'kind'));
        $this->assertSame([$this->mdf->id, $cam->id], [$preview['alerts'][0]['parent']['id'], $preview['alerts'][0]['devices'][0]['id']]);
        $this->assertNull($cam->refresh()->parent_device_id);
        $this->assertSame(0, TopologyMark::count());

        $done = $this->settle('confirmed', null, $item);
        $this->assertSame($this->mdf->id, $cam->refresh()->parent_device_id);
        $this->assertSame(['confirmed', true], $this->state($cam));
        $this->assertCount(1, $this->getJson('/api/topologies/changes?site='.$this->site->id)->assertOk()->json('data'));

        // Undoing the parent leaves nothing that was confirmed.
        $this->postJson('/api/topologies/changes/undo', ['changes' => $done['changed']])->assertOk()->assertJsonPath('data.undone', $done['changed']);
        $this->assertNull($cam->refresh()->parent_device_id);
        $this->assertSame(['unverified', null], $this->state($cam));
        $this->travel(1)->minutes();
        $this->artisan('mymate:topology:check')->assertSuccessful();
        $this->assertSame(0, TopologyMark::count());
    }

    public function test_nothing_recorded_or_several_links_cannot_be_confirmed_as_they_are(): void
    {
        $bare = $this->device('Sensor', 'unknown');
        $two = $this->device('Recorder', 'unknown');
        foreach (['Bay 2' => '25', 'Bay 4' => '26'] as $name => $port) {
            $bay = $this->bay($name, $port);
            $this->link($this->mdf, $port, $bay, '50');
            $this->link($bay, '9', $two, null);
        }
        $fine = $this->silent('Camera', '7');
        $this->twoReads();

        $done = $this->settle('confirmed', null, $this->item($bare), $this->item($two), $this->item($fine));
        $this->assertSame([$fine->id], $done['settled']);
        $this->assertEqualsCanonicalizing([$bare->id, $two->id], array_column(array_column($done['skipped'], 'device'), 'id'));
    }

    public function test_saying_where_a_device_is_sets_the_parent_and_keeps_the_port(): void
    {
        $sensor = $this->device('Sensor', 'unknown');
        $port = $this->port($this->mdf, '5');
        $this->twoReads();

        $done = $this->settle('confirmed', null, $this->item($sensor, ['on' => $this->mdf->id, 'port' => $port]));
        $this->assertSame([$sensor->id], $done['settled']);
        $r = $this->check($sensor);
        $this->assertSame(['confirmed', $this->mdf->id, []], [$r['result'], $r['recorded']['parent']['id'], $r['recorded']['links']]);
        $this->assertSame(['MDF', '5', null], [$r['mark']['place']['device']['name'], $r['mark']['place']['port'], $r['mark']['place']['own_port']]);
    }

    public function test_saying_where_a_device_is_adds_or_corrects_its_link(): void
    {
        $server = $this->device('Server', 'server');
        $cam = $this->silent('Camera', '7');
        $link = Link::where('b_device_id', $cam->id)->sole();
        $bay = $this->bay('Bay 2', '25');
        $this->twoReads();

        $done = $this->settle('confirmed', null,
            $this->item($server, ['on' => $bay->id, 'port' => $this->port($bay, '3'), 'own_port' => $this->port($server, 'eth0'), 'link' => true]),
            $this->item($cam, ['on' => $bay->id, 'port' => $this->port($bay, '4'), 'link' => true]),
        );
        $this->assertCount(2, $done['changed']);
        $new = Link::where('a_device_id', $server->id)->sole();
        $this->assertSame([$this->port($server, 'eth0'), $bay->id, $this->port($bay, '3')], [$new->a_interface_id, $new->b_device_id, $new->b_interface_id]);
        // The camera's own link moved: no second one.
        $this->assertSame([$bay->id, $this->port($bay, '4'), $cam->id], [$link->refresh()->a_device_id, $link->a_interface_id, $link->b_device_id]);
        $this->assertSame($bay->id, $cam->refresh()->parent_device_id);
        $this->assertSame(1, TopologyChange::distinct()->count('batch'));
    }

    public function test_a_place_has_to_make_sense(): void
    {
        $sensor = $this->device('Sensor', 'unknown');
        $behind = $this->device('Probe', 'unknown', ['parent_device_id' => $sensor->id]);
        $this->twoReads();
        $item = $this->item($sensor);
        $post = fn (array $place, string $kind = 'confirmed') => $this->asAdmin()->postJson('/api/topologies/marks', ['kind' => $kind, 'items' => [$item + ['place' => $place]]]);

        $post(['on' => $sensor->id])->assertUnprocessable();
        $post(['on' => 999999])->assertUnprocessable();
        $post(['on' => $this->mdf->id, 'port' => $this->port($this->router, 'ether1')])->assertUnprocessable();
        $post(['on' => $this->mdf->id], 'dismissed')->assertUnprocessable();
        // Something behind it can't be its parent.
        $this->assertStringContainsString('loop', $post(['on' => $behind->id])->assertOk()->json('data.skipped.0.reason'));
        $this->assertSame([0, null], [TopologyMark::count(), $sensor->refresh()->parent_device_id]);
    }

    public function test_a_confirmed_device_found_somewhere_else_comes_back(): void
    {
        $cam = $this->silent('Camera', '7');
        $this->twoReads();
        $this->settle('confirmed', 'checked on site', $this->item($cam));
        $bay = $this->bay('Bay 2', '25', $cam);
        $this->learns($bay, '9', $cam);

        // Once isn't enough.
        $this->artisan('mymate:topology:check')->assertSuccessful();
        $this->assertSame(['confirmed', true], $this->state($cam));
        $this->twoReads();
        $r = $this->check($cam);
        $this->assertSame(['wrong', 'confirmed', false, 'checked on site'], [$r['result'], $r['mark']['kind'], $r['mark']['stands'], $r['mark']['note']]);
        $this->assertNotSame([], $r['changes']);
    }

    public function test_a_confirmed_device_found_where_it_was_said_to_be_is_verified(): void
    {
        $cam = $this->silent('Camera', '7');
        $this->twoReads();
        $this->settle('confirmed', null, $this->item($cam));
        $this->learns($this->mdf, '7', $cam);
        $this->twoReads();
        $this->assertSame(['verified', null], $this->state($cam));
    }

    public function test_an_intended_difference_stays_until_it_is_found_somewhere_new(): void
    {
        $bay3 = $this->moved();
        $this->twoReads();
        $this->assertSame(['wrong', null], $this->state($bay3));

        $this->settle('intended', 'temporary cable', $this->item($bay3));
        $r = $this->check($bay3);
        $this->assertSame(['intended', [], 'Bay 2 port 49'], [$r['result'], $r['changes'], $r['mark']['found']]);
        $this->assertNull($r['token']);
        $this->twoReads();
        $this->assertSame(['intended', true], $this->state($bay3));

        // Moved to another port.
        $bay2 = Device::where('name', 'Bay 2')->sole();
        DB::table('fdb_entries')->where('device_id', $bay2->id)->where('interface_id', $this->port($bay2, '49'))->delete();
        $this->learns($bay2, '48', $bay3);
        $this->artisan('mymate:topology:check')->assertSuccessful();
        $this->assertSame(['intended', true], $this->state($bay3));
        $this->travel(10)->minutes();
        $this->twoReads();
        $this->twoReads();
        $r = $this->check($bay3);
        $this->assertSame(['wrong', false, 'temporary cable', 'Bay 2 port 49'], [$r['result'], $r['mark']['stands'], $r['mark']['note'], $r['mark']['found']]);
    }

    public function test_a_dismissed_device_comes_back_with_a_finding(): void
    {
        $cam = $this->silent('Camera', '7');
        $bay3 = $this->moved();
        $this->twoReads();
        $this->settle('dismissed', 'later', $this->item($cam), $this->item($bay3));
        $this->twoReads();
        $this->assertSame([['dismissed', true], ['dismissed', true]], [$this->state($cam), $this->state($bay3)]);

        $bay2 = Device::where('name', 'Bay 2')->sole();
        $this->learns($this->mdf, '25', $cam);
        $this->learns($bay2, '9', $cam);
        $this->twoReads();
        $this->assertSame([['wrong', false], ['dismissed', true]], [$this->state($cam), $this->state($bay3)]);
    }

    public function test_changing_the_record_ends_it(): void
    {
        $cam = $this->silent('Camera', '7');
        $bay3 = $this->moved();
        $this->twoReads();
        $this->settle('confirmed', null, $this->item($cam));
        $this->settle('intended', null, $this->item($bay3));

        // A link to something behind it says nothing about where it is.
        $this->link($bay3, '1', $this->device('Printer', 'unknown', ['parent_device_id' => $bay3->id]), null);
        $this->assertSame(['intended', true], $this->state($bay3));

        $cam->update(['parent_device_id' => $this->router->id]);
        Link::where('b_device_id', $bay3->id)->sole()->update(['a_interface_id' => $this->port($this->mdf, '27', 'down')]);
        $this->assertSame([['unverified', null], ['wrong', null]], [$this->state($cam), $this->state($bay3)]);
        $this->twoReads();
        $this->assertSame(0, TopologyMark::count());
    }

    public function test_a_dismissed_device_whose_record_changes_comes_back_with_its_note(): void
    {
        $cam = $this->silent('Camera', '7');
        $this->twoReads();
        $this->settle('dismissed', 'in the stock room', $this->item($cam));
        $cam->update(['parent_device_id' => $this->router->id]);
        $this->twoReads();
        $r = $this->check($cam);
        $this->assertSame(['unverified', false, 'in the stock room'], [$r['result'], $r['mark']['stands'], $r['mark']['note']]);

        // Settled again, it's about the record as it is now.
        $this->settle('confirmed', null, $this->item($cam));
        $this->assertSame(['confirmed', true], $this->state($cam));
    }

    public function test_reopening(): void
    {
        $cam = $this->silent('Camera', '7');
        $bay3 = $this->moved();
        $this->twoReads();
        $this->settle('dismissed', null, $this->item($cam), $this->item($bay3));
        $this->assertSame('dismissed', Cache::get(TopologyController::CACHE_KEY)[$cam->id]['result']);

        $this->asAdmin()->postJson('/api/topologies/marks/reopen', ['devices' => [$cam->id, $this->mdf->id]])->assertOk()->assertJsonPath('data.reopened', [$cam->id]);
        $this->assertSame([['unverified', null], ['dismissed', true]], [$this->state($cam), $this->state($bay3)]);
        $this->assertSame('unverified', Cache::get(TopologyController::CACHE_KEY)[$cam->id]['result']);
    }

    public function test_only_what_was_looked_at_is_settled_and_each_kind_has_its_results(): void
    {
        $cam = $this->silent('Camera', '7');
        $bay3 = $this->moved();
        $this->twoReads();
        $stale = $this->item($cam);
        $cam->update(['parent_device_id' => $this->router->id]);
        $this->assertCount(1, $this->settle('confirmed', null, $stale)['skipped']);
        // The network shows Bay 3, so there's something to accept or to call intended; the other way round for the camera.
        $this->assertCount(1, $this->settle('confirmed', null, $this->item($bay3))['skipped']);
        $this->assertCount(1, $this->settle('intended', null, $this->item($cam))['skipped']);
        $this->assertCount(1, $this->settle('dismissed', null, $this->item($this->mdf))['skipped']);
        $this->assertSame(0, TopologyMark::count());
    }

    public function test_an_extra_link_can_still_be_removed_from_a_settled_device(): void
    {
        $bay3 = $this->moved();
        $this->link($this->mdf, '26', $bay3, '48');
        $this->twoReads();
        $this->settle('intended', null, $this->item($bay3));
        $r = $this->check($bay3);
        $this->assertSame('intended', $r['result']);
        foreach ($r['changes'] as $c) {
            $this->assertSame('link_remove', $c['kind']);
        }
    }

    public function test_only_admins_settle_and_others_see_it(): void
    {
        $cam = $this->silent('Camera', '7');
        $this->twoReads();
        $item = $this->item($cam);
        $this->settle('confirmed', 'checked on site', $item);

        $this->actingAs(User::factory()->create());
        $this->postJson('/api/topologies/marks', ['kind' => 'dismissed', 'items' => [$item]])->assertForbidden();
        $this->postJson('/api/topologies/marks/preview', ['kind' => 'dismissed', 'items' => [$item]])->assertForbidden();
        $this->postJson('/api/topologies/marks/reopen', ['devices' => [$cam->id]])->assertForbidden();
        $devices = $this->getJson('/api/topologies/check?site='.$this->site->id)->assertOk()->json('data.devices');
        $this->assertSame('checked on site', collect($devices)->firstWhere('id', $cam->id)['mark']['note']);
    }
}

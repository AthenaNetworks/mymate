<?php

namespace Tests\Feature;

use App\Actions\Links\RecordNeighbors;
use App\Http\Controllers\Api\TopologyController;
use App\Models\Device;
use App\Models\Link;
use App\Models\LinkSuggestion;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\TopologyChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsWarehouse;
use Tests\TestCase;

/** Accepting what the topology check found, and undoing it. */
class TopologyChangeTest extends TestCase
{
    use BuildsWarehouse, RefreshDatabase;

    private User $admin;

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin ??= User::factory()->admin()->create());
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function item(Device $d, array $more = []): array
    {
        return ['device' => $d->id, 'token' => $this->check($d)['token'] ?? 'none'] + $more;
    }

    /**
     * @param  array<string, mixed>  ...$items
     * @return array<string, mixed>
     */
    private function accept(array ...$items): array
    {
        return $this->asAdmin()->postJson('/api/topologies/changes', ['items' => $items])->assertOk()->json('data');
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function undo(array $ids): array
    {
        return $this->asAdmin()->postJson('/api/topologies/changes/undo', ['changes' => $ids])->assertOk()->json('data');
    }

    /** @return array<string, mixed> every link and parent, to compare before with after */
    private function records(): array
    {
        return [
            'links' => DB::table('links')->orderBy('id')->get()->map(fn ($l) => array_diff_key((array) $l, ['updated_at' => 0]))->all(),
            'positions' => DB::table('map_link_positions')->orderBy('link_id')->get(['map_id', 'link_id', 'x', 'y'])->map(fn ($p) => (array) $p)->all(),
            'parents' => DB::table('devices')->orderBy('id')->pluck('parent_device_id', 'id')->all(),
        ];
    }

    /**
     * Accepting everything offered for a device makes it verified, and undoing that leaves no trace.
     *
     * @param  list<string>  $kinds
     */
    private function assertFixes(Device $d, array $kinds, string $because = ''): void
    {
        $before = $this->records();
        $this->assertSame($kinds, array_column($this->check($d)['changes'], 'kind'), $because);

        $done = $this->accept($this->item($d));
        $this->assertSame([], $done['skipped'], $because);
        $r = $this->check($d);
        $this->assertSame(['verified', []], [$r['result'], $r['changes']], $because);

        $undone = $this->undo($done['changed']);
        $this->assertSame([$done['changed'], []], [$undone['undone'], $undone['skipped']], $because);
        $this->assertEquals($before, $this->records(), $because);
    }

    /** Bay 3 is on Bay 2 port 49, but linked to a dead port of the MDF. */
    private function movedBay(): array
    {
        $bay3 = $this->device('Bay 3', 'switch', ['parent_device_id' => $this->mdf->id]);
        $bay2 = $this->bay('Bay 2', '25', $bay3);
        $this->learns($bay2, '49', $bay3);
        $this->learns($bay3, '49', self::GATEWAY);
        $this->port($this->mdf, '26', 'down');
        $link = $this->link($this->mdf, '26', $bay3, '49');
        $link->update(['media_type' => 'fiber', 'bw_ab_mbps' => 500, 'a_handle' => 's-top']);

        return [$bay3, $bay2, $link];
    }

    public function test_a_moved_device_gets_its_link_and_parent_corrected(): void
    {
        [$bay3, $bay2, $link] = $this->movedBay();
        $this->twoReads();
        $this->assertFixes($bay3, ['link_set', 'parent']);

        $this->accept($this->item($bay3));
        $link->refresh();
        $this->assertSame([$bay2->id, $this->port($bay2, '49'), $bay3->id, $this->port($bay3, '49')], array_values($link->only(['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id'])));
        // The link was corrected, not replaced.
        $this->assertSame(['fiber', 500, 's-top'], [$link->media_type, $link->bw_ab_mbps, $link->a_handle]);
        $this->assertSame($bay2->id, $bay3->refresh()->parent_device_id);
    }

    public function test_one_of_a_devices_changes_can_be_left_out(): void
    {
        [$bay3, , $link] = $this->movedBay();
        $this->twoReads();
        $this->accept($this->item($bay3, ['keys' => ['parent']]));
        $this->assertSame('Bay 2', $bay3->refresh()->parent()->first()->name);
        $this->assertSame($this->port($this->mdf, '26'), $link->refresh()->a_interface_id);
    }

    public function test_missing_records_and_ports_are_filled_in(): void
    {
        $ap = $this->device('AP 1', 'ap');
        $printer = $this->device('Printer', 'unknown');
        $wrong = $this->device('Camera', 'unknown', ['parent_device_id' => $this->router->id]);
        $bay = $this->bay('Bay 1', '19', $ap, $printer, $wrong);
        $this->learns($bay, '1', $ap);
        $this->learns($bay, '2', $printer);
        $this->learns($bay, '3', $wrong);
        $stub = NetworkInterface::factory()->create(['device_id' => $bay->id, 'name' => '-> MDF', 'if_index' => 1_000_000]);
        Link::create(['a_device_id' => $bay->id, 'a_interface_id' => $stub->id, 'b_device_id' => $this->mdf->id]);
        $this->twoReads();

        $this->assertFixes($ap, ['link_add', 'parent']);
        $this->assertFixes($printer, ['parent']); // a printer doesn't need a link
        $this->assertFixes($wrong, ['parent']);
        $this->assertFixes($bay, ['link_set', 'parent']);
    }

    public function test_a_blank_parent_is_filled_in_whatever_else_is_accepted(): void
    {
        [$bay3, $bay2, $link] = $this->movedBay();
        $bay3->update(['parent_device_id' => null]);
        $this->twoReads();
        $this->assertSame(['link', 'no_parent'], $this->check($bay3)['problems']);
        $this->assertFixes($bay3, ['link_set', 'parent'], 'wrong link');

        $link->update(['a_device_id' => $bay2->id, 'a_interface_id' => $this->port($bay2, '2', 'down')]);
        $this->assertFixes($bay3, ['link_set', 'parent'], 'wrong port');
        $link->update(['a_interface_id' => null]);
        $this->assertFixes($bay3, ['link_set', 'parent'], 'no port');
        $link->update(['a_interface_id' => $this->port($bay2, '49')]);
        $this->assertSame(['no_parent'], $this->check($bay3)['problems']);
        $this->assertFixes($bay3, ['parent'], 'only the parent');
        $this->accept($this->item($bay3));
        $this->assertSame($bay2->id, $bay3->refresh()->parent_device_id);
    }

    public function test_a_parent_is_filled_in_beside_an_mlag_link(): void
    {
        [$a, $b] = $this->pair();
        $server = $this->device('Files', 'server');
        $this->learns($a, 'bond1', $server);
        $this->learns($b, 'bond1', $server);
        $this->link($server, null, $a, 'bond1');
        $this->twoReads();
        $this->assertSame(['leg', 'no_parent'], $this->check($server)['problems']);
        $this->assertFixes($server, ['link_add', 'parent']);
    }

    public function test_a_parent_goes_with_the_link_that_is_recorded(): void
    {
        // LLDP has it on two cables, and the link is the one that isn't its way to the router.
        $bay = $this->bay('Bay 1', '20');
        $this->lldp($bay, '50', $this->mdf, '20');
        $this->lldp($bay, '49', $this->router, 'ether1');
        $this->link($bay, '49', $this->router, 'ether1');
        $this->twoReads();
        $this->assertSame('MDF', $this->check($bay)['found']['device']['name']);
        $this->assertFixes($bay, ['parent']);
        $this->accept($this->item($bay));
        $this->assertSame($this->router->id, $bay->refresh()->parent_device_id);
    }

    public function test_a_wrong_port_a_member_port_and_a_leftover_link_are_corrected(): void
    {
        $bay = $this->trunkedBay();
        $bay->update(['parent_device_id' => $this->mdf->id]);
        $link = $this->link($bay, 'sfp1', $this->mdf, '1/B1');
        $this->twoReads();
        $this->assertFixes($bay, ['link_set'], 'member');

        $link->update(['a_interface_id' => $this->port($bay, 'bond1'), 'b_interface_id' => $this->port($this->mdf, '9', 'down')]);
        $this->assertSame(['wrong', ['port']], [$this->check($bay)['result'], $this->check($bay)['problems']]);
        $this->assertFixes($bay, ['link_set'], 'port');

        // One without a port beside it is left over once the other matches, so it goes in the same step.
        $extra = $this->link($this->mdf, null, $bay, null);
        $map = Map::factory()->create();
        DB::table('map_link_positions')->insert(['map_id' => $map->id, 'link_id' => $extra->id, 'x' => 12.5, 'y' => 40]);
        $link->update(['b_interface_id' => $this->port($this->mdf, 'Trk5')]);
        $this->assertSame('verified', $this->check($bay)['result']);
        $this->assertFixes($bay, ['link_remove'], 'extra');
        $link->update(['b_interface_id' => $this->port($this->mdf, '1/B1')]);
        $this->assertFixes($bay, ['link_set', 'link_remove'], 'member and extra');
    }

    public function test_a_device_on_an_mlag_pair_gets_a_link_to_each_switch(): void
    {
        [$a, $b] = $this->pair();
        $server = $this->device('Files', 'server');
        $this->learns($this->mdf, '31', $server);
        $this->learns($a, 'bond1', $server);
        $this->learns($b, 'bond1', $server);
        $this->twoReads();
        $this->assertSame(['mlag', true], [$this->check($server)['found']['by'], $this->check($server)['found']['strong']]);
        $this->assertFixes($server, ['link_add', 'link_add', 'parent']);

        $this->link($server, null, $b, 'bond1');
        $server->update(['parent_device_id' => $b->id]);
        $this->assertSame(['leg'], $this->check($server)['problems']);
        $this->assertFixes($server, ['link_add']);
        // Its own port, where the first link says it, goes on the second one too.
        Link::query()->where('a_device_id', $server->id)->update(['a_interface_id' => $this->port($server, 'team0')]);
        $this->assertSame(['bond1', 'team0'], array_values(array_intersect_key($this->check($server)['changes'][0]['after'], ['port' => 0, 'own_port' => 0])));
        $this->assertFixes($server, ['link_add']);
        $alerts = $this->asAdmin()->postJson('/api/topologies/changes/preview', ['items' => [$this->item($server)]])->assertOk()->json('data.alerts');
        $this->assertSame([], $alerts); // no parent is set here
    }

    public function test_how_good_the_evidence_is(): void
    {
        $alone = $this->device('Camera', 'unknown');
        $shared = $this->device('Printer', 'unknown');
        $told = $this->device('AP 1', 'ap');
        $bay = $this->bay('Bay 1', '19', $alone, $shared, $told);
        $this->learns($bay, '1', $alone);
        $this->learns($bay, '2', $shared, '02:00:00:09:00:01', '02:00:00:09:00:02');
        $this->learns($bay, '3', $told, '02:00:00:09:00:03');
        $this->lldp($told, 'eth0', $bay, '3');

        $by = fn (Device $d) => array_values(array_intersect_key($this->check($d)['found'], ['by' => 0, 'strong' => 0, 'others' => 0]));
        $this->assertSame(['once', false, 0], $by($alone));
        $this->twoReads();
        $this->assertSame(['only_mac', true, 0], $by($alone));
        $this->assertSame(['shared', false, 2], $by($shared));
        $this->assertSame(['lldp', true, 0], $by($told));
        // The bay switch shows four devices and strangers behind it, so those on its port aren't beside it.
        $this->assertSame(['only_mac', true, 0], $by($bay));
        $this->learns($this->mdf, '19', '02:00:00:09:00:09'); // this one it doesn't know
        $this->assertSame(['shared', false, 1], $by($bay));
    }

    public function test_a_device_changed_since_it_was_looked_at_is_skipped(): void
    {
        [$bay3, $bay2, $link] = $this->movedBay();
        $printer = $this->device('Printer', 'unknown');
        $this->learns($this->mdf, '30', $printer);
        $this->twoReads();
        $items = [$this->item($bay3), $this->item($printer)];
        $link->update(['a_interface_id' => $this->port($this->mdf, '27', 'down')]);

        foreach (['/preview', ''] as $path) {
            $data = $this->asAdmin()->postJson("/api/topologies/changes{$path}", ['items' => $items])->assertOk()->json('data');
            $this->assertSame([$bay3->id], array_column(array_column($data['skipped'], 'device'), 'id'));
            $this->assertStringContainsString('changed since you looked', $data['skipped'][0]['reason']);
        }
        $this->assertSame($this->mdf->id, $printer->refresh()->parent_device_id); // the other one is saved
        $this->assertSame($this->mdf->id, $bay3->refresh()->parent_device_id);
    }

    public function test_the_preview_changes_nothing_and_says_whose_alerts_are_held_back(): void
    {
        [$bay3, $bay2] = $this->movedBay();
        $this->device('Door', 'unknown', ['parent_device_id' => $bay3->id]);
        $this->twoReads();
        $before = $this->records();
        $data = $this->asAdmin()->postJson('/api/topologies/changes/preview', ['items' => [$this->item($bay3)]])->assertOk()->json('data');

        $this->assertEquals($before, $this->records());
        $this->assertSame(0, TopologyChange::count());
        $this->assertSame(['link_set', 'parent'], array_column($data['devices'][0]['changes'], 'kind'));
        $this->assertSame('MDF', $data['devices'][0]['changes'][0]['before']['device']['name']);
        $this->assertSame(['26', '49'], [$data['devices'][0]['changes'][0]['before']['port'], $data['devices'][0]['changes'][0]['after']['port']]);
        $this->assertSame([[
            'parent' => ['id' => $bay2->id, 'name' => 'Bay 2', 'device_type' => 'switch', 'mgmt_ip' => $bay2->mgmt_ip],
            'devices' => [['id' => $bay3->id, 'name' => 'Bay 3', 'behind' => 1, 'other_way' => null]],
        ]], $data['alerts']);
    }

    public function test_two_devices_recorded_the_wrong_way_round_swap_but_a_loop_is_refused(): void
    {
        // Bay 3 is behind Bay 2, and recorded the other way round.
        [$bay3, $bay2, $link] = $this->movedBay();
        $link->delete();
        $bay3->update(['parent_device_id' => $this->mdf->id]);
        $bay2->update(['parent_device_id' => $bay3->id]);
        $bay3->update(['parent_device_id' => null]);
        $this->lldp($bay2, '50', $this->mdf, '25'); // by MACs alone it could be behind Bay 3
        $this->twoReads();

        $done = $this->accept($this->item($bay3));
        $this->assertSame([[], $bay3->id], [$done['changed'], $done['skipped'][0]['device']['id']]);
        $this->assertStringContainsString('would create a loop', $done['skipped'][0]['reason']);

        $done = $this->accept($this->item($bay3), $this->item($bay2));
        $this->assertSame([], $done['skipped']);
        $this->assertSame([$bay2->id, $this->mdf->id], [$bay3->refresh()->parent_device_id, $bay2->refresh()->parent_device_id]);

        // Undoing one alone would make the loop; both together are fine.
        $ids = TopologyChange::query()->orderBy('id')->pluck('id', 'device_id');
        $this->assertStringContainsString('would create a loop', $this->undo([$ids[$bay2->id]])['skipped'][0]['reason']);
        $this->assertCount(2, $this->undo($ids->values()->all())['undone']);
        $this->assertSame([null, $bay3->id], [$bay3->refresh()->parent_device_id, $bay2->refresh()->parent_device_id]);
    }

    public function test_virtual_machines_on_one_port_get_the_host_that_is_picked(): void
    {
        $host = $this->device('Host', 'server', ['parent_device_id' => $this->mdf->id]);
        $cluster = $this->device('Cluster', 'server');
        $known = $this->device('VM 1', 'server', ['parent_device_id' => $cluster->id], '00:50:56:00:00:10');
        $new = $this->device('VM 2', 'server', [], '00:50:56:00:00:11');
        $misplaced = $this->device('VM 3', 'server', ['parent_device_id' => $this->mdf->id], '00:50:56:00:00:12');
        $this->learns($this->mdf, '15', $host, $known, $new, $misplaced);
        $this->twoReads();

        $this->assertNull($this->check($known)['needs_host']);
        $r = $this->check($new);
        $this->assertSame([], $r['changes']); // the port doesn't say which host, so there's nothing to accept
        $this->assertSame(['Cluster', 'Host'], array_column($r['needs_host']['hosts'], 'name'));
        $this->assertSame($r['needs_host']['place'], $this->check($misplaced)['needs_host']['place']);

        $done = $this->accept($this->item($new, ['host' => $cluster->id]), $this->item($misplaced, ['host' => $cluster->id]));
        $this->assertSame([], $done['skipped']);
        $this->assertSame([$cluster->id, $cluster->id], [$new->refresh()->parent_device_id, $misplaced->refresh()->parent_device_id]);
        $this->undo($done['changed']);
        $this->assertSame([null, $this->mdf->id], [$new->refresh()->parent_device_id, $misplaced->refresh()->parent_device_id]);

        // One of them can't be the host, and a device that isn't a virtual machine takes none.
        $done = $this->accept($this->item($new, ['host' => $misplaced->id]), $this->item($misplaced, ['host' => $cluster->id]));
        $this->assertCount(1, $done['changed']);
        $this->assertStringContainsString("can't run on another", $done['skipped'][0]['reason']);
        $this->assertCount(1, $this->accept($this->item($host, ['host' => $cluster->id]))['skipped']);
    }

    public function test_undo_is_refused_once_something_else_has_changed(): void
    {
        [$bay3, $bay2, $link] = $this->movedBay();
        $printer = $this->device('Printer', 'unknown');
        $this->learns($this->mdf, '30', $printer);
        $this->twoReads();
        $done = $this->accept($this->item($bay3), $this->item($printer));
        $link->refresh()->update(['media_type' => 'ethernet']); // its look isn't what was changed
        $list = $this->asAdmin()->getJson("/api/topologies/changes?site={$this->site->id}")->assertOk()->json('data');
        $this->assertSame([null, null], array_column($list[0]['devices'], 'blocked'));

        $link->update(['a_interface_id' => $this->port($bay2, '12')]);
        $list = $this->getJson("/api/topologies/changes?site={$this->site->id}")->assertOk()->json('data');
        $this->assertStringContainsString('changed since', $list[0]['devices'][0]['blocked']);

        $undone = $this->undo($done['changed']);
        $this->assertCount(1, $undone['undone']);
        $this->assertSame('Bay 3', $undone['skipped'][0]['device']['name']);
        $this->assertSame($bay2->id, $bay3->refresh()->parent_device_id); // as a whole or not at all
        $this->assertNull($printer->refresh()->parent_device_id);
        $this->assertSame([], $this->undo($done['changed'])['undone']); // nothing twice
    }

    public function test_undo_says_so_when_the_old_place_is_gone(): void
    {
        [$bay3] = $this->movedBay();
        $printer = $this->device('Printer', 'unknown', ['parent_device_id' => $this->router->id]);
        $old = $this->device('Old switch', 'switch');
        $camera = $this->device('Camera', 'unknown', ['parent_device_id' => $old->id]);
        $this->learns($this->mdf, '30', $printer);
        $this->learns($this->mdf, '33', $old);
        $this->learns($old, '50', self::GATEWAY);
        $this->learns($this->mdf, '31', $camera);
        $this->twoReads();
        $done = $this->accept($this->item($bay3), $this->item($camera));
        $this->assertSame([], $done['skipped']);
        NetworkInterface::whereKey($this->port($this->mdf, '26'))->delete();
        $old->delete();

        $reasons = array_column($this->undo($done['changed'])['skipped'], 'reason');
        $this->assertSame(['Its old parent, Old switch, has been deleted.', 'A port the link was on before is gone.'], $reasons);
    }

    public function test_the_list_shows_batches_for_the_devices_asked_for(): void
    {
        [$bay3] = $this->movedBay();
        $printer = $this->device('Printer', 'unknown');
        $this->learns($this->mdf, '30', $printer);
        $this->twoReads();
        $this->accept($this->item($bay3), $this->item($printer));
        $map = Map::factory()->create();
        DB::table('device_map_positions')->insert(['map_id' => $map->id, 'device_id' => $printer->id, 'x' => 0, 'y' => 0]);

        $this->asAdmin();
        $names = fn (string $q) => array_map(fn (array $b) => array_column(array_column($b['devices'], 'device'), 'name'), $this->getJson("/api/topologies/changes?{$q}")->assertOk()->json('data'));
        $this->assertSame([['Bay 3', 'Printer']], $names("site={$this->site->id}"));
        $this->assertSame([['Printer']], $names("map={$map->id}"));
        $this->assertSame([['Bay 3']], $names("device={$bay3->id}"));
        $row = $this->getJson("/api/topologies/changes?site={$this->site->id}")->json('data.0');
        $this->assertSame([$this->admin->id, null], [$row['user']['id'], $row['devices'][0]['undone']]);
        $this->assertArrayNotHasKey('was', $row['devices'][0]['changes'][0]);

        $this->undo([$row['devices'][0]['id']]);
        $this->assertSame($this->admin->id, $this->getJson("/api/topologies/changes?site={$this->site->id}")->json('data.0.devices.0.undone.user.id'));
        $bay3->delete();
        $this->assertSame([['Printer']], $names("site={$this->site->id}"));
    }

    public function test_changes_are_searched_by_what_is_shown_of_them(): void
    {
        [$bay3, $bay2] = $this->movedBay();
        $printer = $this->device('Printer', 'unknown', [], '02:00:00:00:07:0a');
        $this->learns($this->mdf, '30', $printer);
        $this->twoReads();
        $this->accept($this->item($bay3), $this->item($printer));
        $sam = User::factory()->admin()->create(['name' => 'Sam Rivers']);
        foreach (range(1, 60) as $i) { // more batches than the list shows
            $camera ??= $this->device('Lobby Camera', 'unknown');
            $to = ['id' => $this->mdf->id, 'name' => 'MDF', 'device_type' => 'switch'];
            TopologyChange::create(['batch' => Str::uuid(), 'device_id' => $camera->id, 'user_id' => $sam->id, 'undone_at' => now(), 'changes' => [['key' => 'parent', 'kind' => 'parent', 'link_id' => null, 'before' => null, 'after' => ['device' => $to], 'was' => null, 'now' => null]]]);
        }

        $this->asAdmin();
        $get = fn (string $q) => $this->getJson('/api/topologies/changes?'.http_build_query(['site' => $this->site->id, 'search' => $q]))->assertOk()->json();
        $names = fn (string $q) => array_values(array_unique(array_column(array_column(array_merge(...array_column($get($q)['data'], 'devices')), 'device'), 'name')));
        foreach ([
            'bay 3' => ['Bay 3'], 'BAY 2 port 49' => ['Bay 3'], 'mdf port 26' => ['Bay 3'], $bay2->mgmt_ip => ['Bay 3'], $printer->mgmt_ip => ['Printer'],
            '07:0a' => ['Printer'], '0200.0000.070a' => ['Printer'], '00000070' => ['Printer'], 'sam riv' => ['Lobby Camera'], 'no such' => [], 'link_set' => [], '%' => [],
        ] as $q => $expected) {
            $this->assertSame($expected, $names((string) $q), (string) $q);
        }

        // The oldest batch is found although the list alone stops before it, and says what it leaves out.
        $r = $get('printer');
        $this->assertSame([2, 1], [$r['data'][0]['device_count'], count($r['data'][0]['devices'])]);
        $this->assertSame(['more' => false, 'batches' => 61, 'matched' => ['devices' => 1, 'batches' => 1]], $r['meta']);
        $this->assertSame(['more' => true, 'batches' => 61, 'matched' => ['devices' => 60, 'batches' => 60]], $get('lobby')['meta']);
        $this->assertSame(['more' => true, 'batches' => 61, 'matched' => null], $get(' ')['meta']);
        $this->getJson("/api/topologies/changes?site={$this->site->id}&search=".str_repeat('a', 101))->assertUnprocessable();
    }

    public function test_every_device_named_comes_with_its_address(): void
    {
        [$bay3, $bay2] = $this->movedBay();
        $this->twoReads();
        $row = collect($this->asAdmin()->getJson("/api/topologies/check?site={$this->site->id}")->assertOk()->json('data.devices'))->firstWhere('id', $bay3->id);
        $this->assertSame(
            [$bay3->mgmt_ip, $this->mdf->mgmt_ip, $this->mdf->mgmt_ip, $bay2->mgmt_ip],
            [$row['mgmt_ip'], $row['recorded']['parent']['mgmt_ip'], $row['recorded']['links'][0]['device']['mgmt_ip'], $row['found']['device']['mgmt_ip']],
        );
        $item = $this->item($bay3);
        $preview = $this->postJson('/api/topologies/changes/preview', ['items' => [$item]])->json('data.devices.0');
        $this->assertSame([$bay3->mgmt_ip, $bay2->mgmt_ip], [$preview['mgmt_ip'], $preview['changes'][0]['after']['device']['mgmt_ip']]);

        // The list shows the address a device has now, not the one it had then.
        $this->accept($item);
        $bay2->update(['mgmt_ip' => '10.50.9.9']);
        $change = $this->getJson("/api/topologies/changes?site={$this->site->id}")->json('data.0.devices.0');
        $this->assertSame($bay3->mgmt_ip, $change['device']['mgmt_ip']);
        $this->assertSame([$this->mdf->mgmt_ip, '10.50.9.9'], [$change['changes'][0]['before']['device']['mgmt_ip'], $change['changes'][0]['after']['device']['mgmt_ip']]);
    }

    public function test_the_lists_of_sites_are_up_to_date_after_a_change(): void
    {
        [$bay3] = $this->movedBay();
        $this->twoReads();
        $wrong = fn () => Cache::get(TopologyController::CACHE_KEY)[$bay3->id]['result'];
        $this->assertSame('wrong', $wrong());
        $done = $this->accept($this->item($bay3));
        $this->assertSame('verified', $wrong());
        $this->undo($done['changed']);
        $this->assertSame('wrong', $wrong());
    }

    public function test_link_suggestions_the_new_link_covers_go_away(): void
    {
        $bay = $this->trunkedBay();
        $suggest = fn (string $mdf, string $own, string $key) => LinkSuggestion::create([
            'a_device_id' => $this->mdf->id, 'a_interface_id' => $this->port($this->mdf, $mdf), 'b_device_id' => $bay->id, 'b_interface_id' => $this->port($bay, $own),
            'pair_key' => $key, 'protocol' => 'lldp', 'status' => 'new', 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        $suggest('1/B1', 'sfp1', 'one'); // both members of the trunk that gets the link
        $suggest('2/B1', 'sfp2', 'two');
        $other = $suggest('40', 'sfp9', 'other');
        $this->twoReads();
        $this->accept($this->item($bay));
        $this->assertSame([$other->id], LinkSuggestion::query()->pluck('id')->all());

        $covered = fn (string $mdf, string $own) => app(RecordNeighbors::class)->covered($this->mdf->id, $this->port($this->mdf, $mdf), $bay->id, $this->port($bay, $own));
        $this->assertSame([true, true, false], [$covered('2/B1', 'sfp2'), $covered('Trk5', 'bond1'), $covered('40', 'sfp9')]);
    }

    public function test_only_admins_accept_and_restricted_operators_see_nothing(): void
    {
        [$bay3] = $this->movedBay();
        $this->twoReads();
        $items = ['items' => [$this->item($bay3)]];
        $this->actingAs(User::factory()->create());
        $this->getJson("/api/topologies/changes?site={$this->site->id}")->assertOk()->assertJsonPath('data', []);
        $this->postJson('/api/topologies/changes', $items)->assertForbidden();
        $this->postJson('/api/topologies/changes/preview', $items)->assertForbidden();
        $this->postJson('/api/topologies/changes/undo', ['changes' => [1]])->assertForbidden();

        $restricted = User::factory()->create();
        $restricted->forceFill(['restricted' => true])->save();
        $this->actingAs($restricted);
        $this->getJson("/api/topologies/changes?site={$this->site->id}")->assertForbidden();

        $this->asAdmin()->postJson('/api/topologies/changes', ['items' => []])->assertUnprocessable();
        $this->getJson('/api/topologies/changes')->assertUnprocessable();
    }
}

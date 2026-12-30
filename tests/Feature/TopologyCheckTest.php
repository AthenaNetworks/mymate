<?php

namespace Tests\Feature;

use App\Actions\Topology\CheckTopology;
use App\Http\Controllers\Api\TopologyController;
use App\Models\Device;
use App\Models\Link;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsWarehouse;
use Tests\TestCase;

/**
 * The topology check, on a made-up warehouse: a router, an MDF switch on it, and bay switches
 * behind that. Shapes come from real sites; every name, address and MAC is invented.
 */
class TopologyCheckTest extends TestCase
{
    use BuildsWarehouse, RefreshDatabase;

    public function test_a_link_the_network_agrees_with_is_verified(): void
    {
        $bay = $this->bay('Bay 1', '19');
        $this->link($bay, '50', $this->mdf, '19');
        $bay->update(['parent_device_id' => $this->mdf->id]);

        $r = $this->check($bay);
        $this->assertSame('verified', $r['result']);
        $this->assertSame(['MDF', '19', '50'], [$r['found']['device']['name'], $r['found']['port'], $r['found']['own_port']]);
        $this->assertSame($this->mdf->id, $r['tree_parent_id']);
        $this->assertSame('verified', $this->check($this->mdf)['result']);
        $this->assertSame('top', $this->check($this->router)['result']);
    }

    public function test_a_link_to_the_wrong_switch_is_wrong_only_after_two_reads(): void
    {
        $bay3 = $this->device('Bay 3', 'switch');
        $bay2 = $this->bay('Bay 2', '25', $bay3);
        $this->learns($bay2, '49', $bay3);
        $this->learns($bay3, '49', self::GATEWAY);
        $this->port($this->mdf, '26', 'down');
        $this->link($bay3, '49', $this->mdf, '26');

        $this->artisan('mymate:topology:check')->assertSuccessful();
        $r = $this->check($bay3);
        $this->assertSame('unverified', $r['result']);
        $this->assertStringContainsString('only been read once', $r['reason']);

        // Checking the same tables again isn't a second read.
        $this->artisan('mymate:topology:check')->assertSuccessful();
        $this->assertSame('unverified', $this->check($bay3)['result']);

        $this->twoReads();
        $r = $this->check($bay3);
        $this->assertSame(['wrong', ['link', 'no_parent']], [$r['result'], $r['problems']]);
        $this->assertSame(['Bay 2', '49', '49'], [$r['found']['device']['name'], $r['found']['port'], $r['found']['own_port']]);
        $this->assertSame($bay2->id, $r['tree_parent_id']);
        $titles = array_column($r['evidence'], 'title');
        $this->assertContains('Bay 2 sees its MAC on port 49', $titles);
        $this->assertContains('MDF port 26 has learned no MACs', $titles);
    }

    public function test_a_parent_set_to_the_site_router_is_wrong_when_a_switch_is_in_between(): void
    {
        $printer = $this->device('Printer', 'unknown', ['parent_device_id' => $this->router->id]);
        $bay = $this->bay('Bay 1', '19', $printer);
        $this->learns($bay, '12', $printer);
        $this->twoReads();

        $r = $this->check($printer);
        $this->assertSame(['wrong', ['parent']], [$r['result'], $r['problems']]);
        $this->assertSame('Bay 1', $r['found']['device']['name']);

        // With the right parent there's nothing left to fix: a printer doesn't need a link.
        $printer->update(['parent_device_id' => $bay->id]);
        $this->assertSame('verified', $this->check($printer)['result']);
    }

    public function test_a_link_without_a_parent_is_incomplete(): void
    {
        $camera = $this->device('Camera', 'unknown');
        $bay = $this->bay('Bay 1', '19', $camera);
        $this->learns($bay, '4', $camera);
        $this->link($bay, '50', $this->mdf, '19');
        $this->link($camera, null, $bay, '4');
        foreach ([$bay, $camera] as $d) {
            $this->assertSame(['incomplete', ['no_parent']], $this->outcome($d));
        }

        // With its parent set, a camera needs no link; a switch does.
        $bay->update(['parent_device_id' => $this->mdf->id]);
        $camera->update(['parent_device_id' => $bay->id]);
        Link::query()->whereNotIn('b_device_id', [$this->router->id])->delete();
        $this->assertSame(['verified', []], $this->outcome($camera));
        $this->assertSame(['incomplete', ['link']], $this->outcome($bay));
    }

    public function test_missing_ports_and_missing_records_are_incomplete(): void
    {
        $ap = $this->device('AP 1', 'ap');
        $ap2 = $this->device('AP 2', 'ap');
        $bay = $this->bay('Bay 1', '19', $ap, $ap2);
        $this->learns($bay, '1', $ap);
        $this->learns($bay, '2', $ap2);
        $link = $this->link($bay, null, $this->mdf, '19');
        $ap2->update(['parent_device_id' => $bay->id]);
        $bay->update(['parent_device_id' => $this->mdf->id]);

        $this->assertSame(['incomplete', ['port']], [$this->check($bay)['result'], $this->check($bay)['problems']]);
        $this->assertSame(['unrecorded'], $this->check($ap)['problems']);
        $this->assertSame(['link'], $this->check($ap2)['problems']); // an access point should have one

        // The Dude import's stand-in ports don't count as a port.
        $stub = NetworkInterface::factory()->create(['device_id' => $bay->id, 'name' => '-> MDF', 'if_index' => 1_000_000]);
        $link->update(['a_interface_id' => $stub->id]);
        $r = $this->check($bay);
        $this->assertSame(['port'], $r['problems']);
        $this->assertNull($r['recorded']['links'][0]['own_port']);
    }

    public function test_a_link_without_a_port_beside_the_one_that_matches_is_extra(): void
    {
        $ap = $this->device('AP 1', 'ap');
        $bay = $this->bay('Bay 1', '19', $ap);
        $this->learns($bay, '1', $ap);
        $ap->update(['parent_device_id' => $bay->id]);
        // As the Dude import leaves them: older, with stand-in ports.
        $stub = NetworkInterface::factory()->create(['device_id' => $bay->id, 'name' => '-> AP 1', 'if_index' => 1_000_000]);
        $old = Link::create(['a_device_id' => $ap->id, 'b_device_id' => $bay->id, 'b_interface_id' => $stub->id]);
        $this->assertSame(['incomplete', false], [$this->check($ap)['result'], $this->check($ap)['recorded']['links'][0]['extra']]); // the only one isn't extra

        $good = $this->link($bay, '1', $ap, null);
        $map = Map::factory()->create(['name' => 'Floor']);
        DB::table('device_map_positions')->insert(['map_id' => $map->id, 'device_id' => $ap->id, 'x' => 0, 'y' => 0]);
        $r = $this->check($ap);
        $this->assertSame(['verified', []], [$r['result'], $r['problems']]);
        $this->assertSame([[$good->id, '1', false], [$old->id, null, true]], array_map(fn ($l) => [$l['id'], $l['far_port'], $l['extra']], $r['recorded']['links']));
        $this->assertSame([['id' => $map->id, 'name' => 'Floor']], $r['maps']);

        // The lists count them, and the verified device stays verified.
        $this->actingAs(User::factory()->create());
        foreach (['sites', 'maps'] as $by) {
            Cache::forget(TopologyController::CACHE_KEY);
            $this->getJson("/api/topologies?by={$by}")->assertOk()->assertJsonPath('data.0.extra_links', 1);
        }
        $this->getJson('/api/topologies?by=maps')->assertOk()->assertJsonPath('data.0.counts.verified', 1);

        // Two links with real ports can be two cables.
        $old->update(['b_interface_id' => $this->port($bay, '2')]);
        $r = $this->check($ap);
        $this->assertSame(['verified', [false, false], []], [$r['result'], array_column($r['recorded']['links'], 'extra'), $r['maps']]);
        $this->assertSame($good->id, $r['recorded']['links'][0]['id']);
        Cache::forget(TopologyController::CACHE_KEY);
        $this->getJson('/api/topologies')->assertOk()->assertJsonPath('data.0.extra_links', 0);

        // When no link matches the network, it's not clear which one to keep.
        $good->update(['a_interface_id' => $this->port($bay, '3', 'down')]);
        $old->update(['b_interface_id' => null]);
        $this->assertSame([false, false], array_column($this->check($ap)['recorded']['links'], 'extra'));
    }

    public function test_a_wrong_port_needs_a_sign_that_it_leads_elsewhere(): void
    {
        $bay = $this->bay('Bay 1', '19');
        $other = $this->device('Camera', 'unknown', ['parent_device_id' => $this->mdf->id]);
        $this->learns($this->mdf, '20', $other);
        $link = $this->link($bay, '50', $this->mdf, '20'); // where the camera is
        $bay->update(['parent_device_id' => $this->mdf->id]);
        $this->twoReads();
        $this->assertSame(['wrong', ['port']], [$this->check($bay)['result'], $this->check($bay)['problems']]);

        // Up without any MACs: it may be a second cable, so it's neither right nor wrong.
        $link->update(['b_interface_id' => $this->port($this->mdf, '21')]);
        $this->assertSame('unverified', $this->check($bay)['result']);
        $this->assertStringContainsString('21 is up but no MACs have been learned on it', $this->check($bay)['reason']);

        $link->update(['b_interface_id' => $this->port($this->mdf, '22', 'down')]);
        $this->assertSame(['wrong', ['port']], [$this->check($bay)['result'], $this->check($bay)['problems']]);
    }

    public function test_a_link_on_the_wrong_trunk_is_wrong(): void
    {
        $bay = $this->trunkedBay();
        $bay->update(['parent_device_id' => $this->mdf->id]);
        $this->trunk($this->mdf, 'Trk7', ['1/B2', '2/B2']);
        $this->learns($this->mdf, 'Trk7', $this->device('Bay 2', 'switch'));
        $link = $this->link($bay, 'bond1', $this->mdf, 'Trk5');
        $this->twoReads();
        $this->assertSame('verified', $this->check($bay)['result']);

        foreach (['Trk7' => 'up', '9' => 'down', '1/B2' => 'up'] as $port => $status) {
            $link->update(['b_interface_id' => $this->port($this->mdf, (string) $port, $status)]);
            $this->assertSame(['wrong', ['port']], [$this->check($bay)['result'], $this->check($bay)['problems']], (string) $port);
        }
    }

    public function test_a_link_on_a_member_port_belongs_on_the_trunk(): void
    {
        $bay = $this->trunkedBay();
        $bay->update(['parent_device_id' => $this->mdf->id]);
        $link = $this->link($bay, 'sfp1', $this->mdf, '1/B1');
        $this->assertSame(['incomplete', ['member']], [$this->check($bay)['result'], $this->check($bay)['problems']]);
        $link->update(['a_interface_id' => $this->port($bay, 'bond1')]);
        $this->assertSame(['incomplete', ['member']], [$this->check($bay)['result'], $this->check($bay)['problems']]);
        $link->update(['b_interface_id' => $this->port($this->mdf, 'Trk5')]);
        $this->assertSame('verified', $this->check($bay)['result']);
    }

    public function test_a_port_that_may_be_an_unlisted_member_is_not_called_wrong(): void
    {
        $bay = $this->trunkedBay(complete: false);
        $link = $this->link($bay, 'bond1', $this->mdf, '3/B1');
        NetworkInterface::whereKey($link->b_interface_id)->update(['oper_status' => 'down']);
        $this->twoReads();
        $this->assertSame('unverified', $this->check($bay)['result']);
        $this->assertStringContainsString("doesn't know all of Trk5's member ports", $this->check($bay)['reason']);

        // With MACs of its own it can't be a member.
        $this->learns($this->mdf, '3/B1', '02:00:00:09:00:01');
        $this->assertSame('wrong', $this->check($bay)['result']);
    }

    public function test_trunks_are_told_by_name_where_they_cannot_be_read(): void
    {
        $bay = $this->device('Bay 1', 'switch');
        $this->learns($this->mdf, 'Trk5', $bay);
        $this->learns($bay, '50', self::GATEWAY);
        $link = $this->link($bay, '50', $this->mdf, '1/B1');
        $this->twoReads();
        $this->assertSame('unverified', $this->check($bay)['result']);

        $this->learns($this->mdf, 'Trk7', $this->device('Bay 2', 'switch'));
        $link->update(['b_interface_id' => $this->port($this->mdf, 'Trk7')]);
        $this->assertSame('wrong', $this->check($bay)['result']);
    }

    public function test_lldp_on_the_members_places_a_switch_on_the_trunk(): void
    {
        $this->trunk($this->mdf, 'Trk5', ['1/B1', '2/B1']);
        $this->learns($this->mdf, 'Trk5', '02:00:00:09:00:01'); // something behind the bay, not the bay itself
        $bay = $this->device('Bay 1', 'switch');
        $this->trunk($bay, 'bond1', ['sfp1', 'sfp2']);
        $this->lldp($this->mdf, '1/B1', $bay, 'sfp1');
        $this->lldp($this->mdf, '2/B1', $bay, 'sfp2');
        $this->lldp($bay, 'sfp2', $this->mdf, '2/B1');

        $found = $this->check($bay)['found'];
        $this->assertSame([$this->mdf->id, 'Trk5', 'bond1'], [$found['device']['id'], $found['port'], $found['own_port']]);
        $titles = array_column($this->check($bay)['evidence'], 'title');
        $this->assertCount(2, preg_grep('/^LLDP connects it to MDF port [12]\/B1$/', $titles));
    }

    public function test_a_trunk_whose_far_end_is_not_known_is_still_one_cable(): void
    {
        $this->trunk($this->mdf, 'Trk5', ['1/B1', '2/B1']);
        $host = $this->device('Host', 'server');
        $this->lldp($this->mdf, '1/B1', $host, 'eth0');
        $this->lldp($this->mdf, '2/B1', $host, 'eth1');
        $this->port($host, 'eth0');
        $this->port($host, 'eth1');

        $found = $this->check($host)['found'];
        $this->assertSame(['Trk5', null], [$found['port'], $found['own_port']]);
    }

    public function test_two_trunks_to_one_device_stay_two_cables(): void
    {
        // A firewall pair is one device here: each unit has its own trunk on the switch.
        $this->trunk($this->mdf, 'Trk8', ['1/D1', '2/D1']);
        $this->trunk($this->mdf, 'Trk9', ['1/D2', '2/D2']);
        $pair = $this->device('Firewall pair', 'server', ['parent_device_id' => $this->mdf->id]);
        $this->trunk($pair, 'agg1', ['x3', 'x4']);
        foreach (['1/D1' => 'x3', '2/D1' => 'x4', '1/D2' => 'x3', '2/D2' => 'x4'] as $port => $own) {
            $this->lldp($this->mdf, $port, $pair, $own);
        }
        $link = $this->link($pair, 'agg1', $this->mdf, 'Trk8');
        $this->assertSame('verified', $this->check($pair)['result']);
        $link->update(['b_interface_id' => $this->port($this->mdf, 'Trk9')]);
        $this->assertSame('verified', $this->check($pair)['result']);
    }

    public function test_a_host_on_a_trunk_and_what_runs_on_it_share_the_port(): void
    {
        $this->trunk($this->mdf, 'Trk5', ['1/B1', '2/B1']);
        $host = $this->device('Host', 'server');
        $this->lldp($this->mdf, '1/B1', $host, 'eth0');
        $guest = $this->device('Guest', 'unknown', ['parent_device_id' => $host->id]);
        $this->learns($this->mdf, 'Trk5', $guest);
        $this->twoReads();
        $this->assertNotSame('wrong', $this->check($guest)['result']);

        $vm = $this->device('VM', 'server', ['parent_device_id' => $host->id], '00:50:56:00:00:07');
        $this->learns($this->mdf, 'Trk5', $vm);
        $this->assertSame('verified', $this->check($vm)['result']);
    }

    /** @return array{0: string, 1: list<string>} */
    private function outcome(Device $d): array
    {
        $r = $this->check($d);

        return [$r['result'], $r['problems']];
    }

    public function test_a_device_on_an_mlag_trunk_is_on_both_switches(): void
    {
        [$a, $b] = $this->pair();
        $server = $this->device('Server', 'server');
        $this->learns($a, 'bond1', $server);
        $this->learns($b, 'bond1', $server);
        $this->twoReads();

        $this->assertSame(['incomplete', ['unrecorded']], $this->outcome($server));
        $legs = $this->check($server)['found']['legs'];
        $this->assertSame([['Peer A', 'bond1'], ['Peer B', 'bond1']], array_map(fn (array $l) => [$l['device']['name'], $l['port']], $legs));
        $this->assertSame('Peer A bond1 and Peer B bond1 are one MLAG trunk', $this->check($server)['evidence'][0]['title']);

        $first = $this->link($server, 'team0', $b, 'bond1');
        $this->assertSame(['incomplete', ['leg', 'no_parent']], $this->outcome($server));
        $this->link($server, 'team0', $a, 'bond1');
        $this->assertSame(['incomplete', ['no_parent']], $this->outcome($server));

        // Either switch will do as the parent, and picking the other doesn't start the reads again.
        foreach ([$a, $b] as $parent) {
            $server->update(['parent_device_id' => $parent->id]);
            $this->assertSame(['verified', []], $this->outcome($server));
            $this->assertSame(2, $this->check($server)['found']['reads']);
        }
        $server->update(['parent_device_id' => $this->router->id]);
        $this->assertSame(['wrong', ['parent']], $this->outcome($server));
        $server->update(['parent_device_id' => $a->id]);

        $first->update(['b_interface_id' => $this->port($b, 'bond2', 'up')]);
        $this->learns($b, 'bond2', '02:00:00:09:00:02');
        $this->assertSame(['wrong', ['port']], $this->outcome($server));
    }

    public function test_trunks_come_with_their_member_ports(): void
    {
        $bay = $this->trunkedBay();
        $this->lldp($this->mdf, '1/B1', $bay, 'sfp1');
        NetworkInterface::whereKey($this->port($this->mdf, '2/B1'))->update(['oper_status' => 'down']);
        $r = $this->check($bay);

        $trunk = $r['found']['port_info']['trunk'];
        $this->assertSame([1, 2, true], [$trunk['up'], $trunk['total'], $trunk['complete']]);
        $this->assertEqualsCanonicalizing([['port' => '1/B1', 'status' => 'up'], ['port' => '2/B1', 'status' => 'down']], $trunk['members']);
        $this->assertSame(2, $r['found']['own_port_info']['trunk']['up']);
        $this->assertStringContainsString('1/B1 is in trunk Trk5 and sfp1 is in trunk bond1.', $r['evidence'][0]['detail']);
        $this->assertNull($this->check($this->mdf)['found']['port_info']['trunk'] ?? null);
    }

    public function test_the_switches_of_an_mlag_pair_are_side_by_side(): void
    {
        [$a, $b] = $this->pair();
        $this->link($a, '50', $this->mdf, '31');
        $this->link($b, '50', $this->mdf, '32');
        $this->link($a, 'peer', $b, 'peer');
        $this->twoReads();
        foreach ([$a, $b] as $s) {
            $s->update(['parent_device_id' => $this->mdf->id]);
            $this->assertSame(['verified', []], $this->outcome($s));
            $this->assertSame($this->mdf->id, $this->check($s)['tree_parent_id']);
        }
    }

    public function test_one_switch_of_a_pair_can_reach_the_router_through_the_other(): void
    {
        [$a, $b] = $this->pair();
        // B's own cable to the MDF is gone: the gateway is on its peer port.
        DB::table('fdb_entries')->where('interface_id', $this->port($b, '50'))->update(['interface_id' => $this->port($b, 'peer')]);
        DB::table('fdb_entries')->where('interface_id', $this->port($this->mdf, '32'))->update(['interface_id' => $this->port($this->mdf, '31')]);
        $this->assertSame([$a->id, 'peer'], [$this->check($b)['found']['device']['id'], $this->check($b)['found']['port']]);
        $this->assertSame($this->mdf->id, $this->check($a)['found']['device']['id']);

        $server = $this->device('Server', 'server');
        $this->learns($a, 'bond1', $server);
        $this->learns($b, 'bond1', $server);
        $this->assertCount(2, $this->check($server)['found']['legs']);
    }

    public function test_an_mlag_leg_that_is_down_still_counts_and_one_never_used_does_not(): void
    {
        [$a, $b] = $this->pair();
        $server = $this->device('Server', 'server', ['parent_device_id' => $b->id]);
        // Only B has a cable to it that's up, so A learns its MAC over the cable between the two.
        $this->learns($b, 'bond1', $server);
        $this->learns($a, 'peer', $server);
        $this->link($server, 'team0', $b, 'bond1');
        $half = NetworkInterface::whereKey($this->port($a, 'bond1'));

        $half->update(['oper_status' => 'down']);
        $this->assertSame(['incomplete', ['leg']], $this->outcome($server));
        $this->assertSame([['Peer B', 'up'], ['Peer A', 'down']], array_map(fn (array $l) => [$l['device']['name'], $l['status']], $this->check($server)['found']['legs']));

        $half->update(['trunk_seen_up_at' => null]);
        $this->assertSame(['verified', []], $this->outcome($server));
        $this->assertFalse($this->check($server)['found']['legs'][1]['in_use']);
    }

    public function test_a_device_on_one_switch_of_a_pair_is_only_there(): void
    {
        [$a, $b] = $this->pair();
        $camera = $this->device('Camera', 'unknown', ['parent_device_id' => $b->id]);
        $this->learns($b, '7', $camera);
        $this->learns($a, 'peer', $camera);
        $r = $this->check($camera);
        $this->assertSame(['verified', 'Peer B', '7', []], [$r['result'], $r['found']['device']['name'], $r['found']['port'], $r['found']['legs']]);
    }

    public function test_an_mlag_pair_is_worked_out_from_lldp_without_a_login(): void
    {
        [$a, $b] = $this->pair(login: false);
        $bay = $this->device('Bay 1', 'switch', ['parent_device_id' => $a->id]);
        $this->trunk($bay, 'Trk1', ['1', '2']);
        $this->learns($bay, 'Trk1', self::GATEWAY);
        $this->lldp($a, 'sfp1', $bay, '1');
        $this->lldp($b, 'sfp1', $bay, '2');
        $this->learns($a, 'bond1', $bay);
        $this->learns($b, 'bond1', $bay);
        $this->link($bay, 'Trk1', $a, 'bond1');

        $this->assertSame(['incomplete', ['leg']], $this->outcome($bay));
        $this->assertContains('Peer A bond1 and Peer B bond1 look like one MLAG trunk', array_column($this->check($bay)['evidence'], 'title'));
        $this->link($bay, 'Trk1', $b, 'bond1');
        $this->assertSame(['verified', []], $this->outcome($bay));
    }

    public function test_a_pair_guessed_from_macs_confirms_but_never_contradicts(): void
    {
        [$a, $b] = $this->pair(login: false);
        $server = $this->device('Server', 'server', ['parent_device_id' => $a->id]);
        $this->learns($a, 'bond1', $server);
        $this->learns($b, 'bond1', $server);
        $link = $this->link($server, 'team0', $a, 'bond1');
        $this->twoReads();
        $this->assertSame(['verified', []], $this->outcome($server));

        $this->learns($a, 'bond2', '02:00:00:09:00:03');
        $link->update(['b_interface_id' => $this->port($a, 'bond2')]);
        $this->assertSame(['unverified', []], $this->outcome($server));
        $link->delete();
        $server->update(['parent_device_id' => $this->mdf->id]);
        $this->assertNotSame('wrong', $this->outcome($server)[0]);
    }

    public function test_the_same_mlag_id_on_switches_that_are_not_a_pair_means_nothing(): void
    {
        [$a] = $this->pair();
        $c = $this->bay('Other', '33');
        NetworkInterface::whereKey($this->trunk($c, 'bond1', ['sfp1']))->update(['mlag_id' => 11]);
        $server = $this->device('Server', 'server');
        $this->learns($c, 'bond1', $server);
        $found = $this->check($server)['found'];
        $this->assertSame(['Other', []], [$found['device']['name'], $found['legs']]);
    }

    public function test_behind_a_switch_that_cant_be_read_is_never_wrong(): void
    {
        $office = $this->device('Office', 'switch', ['poll_method' => 'none']);
        $copier = $this->device('Copier', 'unknown', ['parent_device_id' => $office->id]);
        $phone = $this->device('Phone', 'unknown');
        $this->learns($this->mdf, '21', $office, $copier, $phone);
        $this->twoReads();

        $r = $this->check($copier);
        $this->assertSame('unverified', $r['result']);
        $this->assertStringContainsString("Office doesn't show it", $r['reason']);
        $this->assertSame($office->id, $r['tree_parent_id']);
        // Nothing recorded, and it may be on that switch: not offered as if it were on the MDF.
        $this->assertSame('unverified', $this->check($phone)['result']);

        $limits = app(CheckTopology::class)->forDevices([$office->id])['limits'];
        $this->assertSame("Office isn't set up for SNMP or RouterOS polling.", $limits[0]['title']);
    }

    public function test_a_mac_missing_from_one_table_does_not_make_its_link_wrong(): void
    {
        // The MDF sees the printer through Bay 1's port, but Bay 1's own table came back without it.
        $printer = $this->device('Printer', 'unknown');
        $bay = $this->bay('Bay 1', '19', $printer);
        $this->link($printer, null, $bay, '12');
        $this->twoReads();
        $r = $this->check($printer);
        $this->assertSame('unverified', $r['result']);
        $this->assertSame($bay->id, $r['tree_parent_id']);

        // Recorded on the MDF itself it can't be confirmed either: Bay 1 is on that port.
        Link::query()->where('a_device_id', $printer->id)->delete();
        $printer->update(['parent_device_id' => $this->mdf->id]);
        $this->assertStringContainsString('so is Bay 1', $this->check($printer)['reason']);
    }

    public function test_the_nearest_switch_is_told_by_lldp_when_a_mac_is_missing(): void
    {
        $printer = $this->device('Printer', 'unknown');
        $bay = $this->device('Bay 1', 'switch');
        $this->learns($bay, '50', self::GATEWAY);
        $this->learns($bay, '3', $printer);
        $this->learns($this->mdf, '19', $printer); // but not Bay 1's own MAC
        $this->lldp($bay, '50', $this->mdf, '19');
        $this->assertSame('Bay 1', $this->check($printer)['found']['device']['name']);
    }

    public function test_a_second_cable_to_the_router_keeps_its_own_ports(): void
    {
        // The WAN arrives on a switch port and is handed to the router over a cable of its own.
        $this->lldp($this->mdf, '23', $this->router, 'ether1');
        $this->lldp($this->mdf, '24', $this->router, 'ether3');
        $wan = $this->link($this->mdf, '23', $this->router, 'ether1');
        $this->twoReads();
        $r = $this->check($this->mdf);
        $this->assertSame(['verified', 'ether3', '24'], [$r['result'], $r['found']['port'], $r['found']['own_port']]);
        $this->assertSame('top', $this->check($this->router)['result']);

        // Also when the gateway address isn't the one My Mate polls, so its MAC is another port's.
        $this->router->update(['mgmt_ip' => '10.50.9.9', 'lldp_chassis_id' => '02:00:00:00:00:05']);
        $this->learns($this->mdf, '23', '02:00:00:00:00:05');
        $this->assertSame('top', $this->check($this->router)['result']);
        $this->assertSame('24', $this->check($this->mdf)['found']['own_port']);
        Link::query()->whereKeyNot($wan->id)->delete();
        $this->assertSame('verified', $this->check($this->mdf)['result']);
    }

    public function test_a_switch_detected_as_a_server_is_still_a_switch(): void
    {
        $ap = $this->device('AP', 'ap', ['parent_device_id' => $this->router->id]);
        $bay = $this->bay('UniFi', '19', $ap);
        $bay->update(['device_type' => 'server']);
        $this->learns($bay, '4', $ap);
        $this->link($ap, null, $bay, '4');
        $this->twoReads();
        $this->assertSame(['parent'], $this->check($ap)['problems']);
        $this->assertSame('incomplete', $this->check($bay)['result']);
    }

    public function test_a_device_nothing_has_seen_cant_be_verified(): void
    {
        $gone = $this->device('Gone', 'server', ['status' => 'down', 'parent_device_id' => $this->mdf->id]);
        $paused = $this->device('Paused', 'server', ['monitored' => false]);
        $this->twoReads();
        $this->assertSame(['unverified', "It's down, so no switch has seen it lately."], [$this->check($gone)['result'], $this->check($gone)['reason']]);
        $this->assertStringContainsString('paused', $this->check($paused)['reason']);
        $this->assertSame($this->mdf->id, $this->check($gone)['tree_parent_id']);
    }

    public function test_lldp_places_a_switch_and_a_second_path_is_not_an_error(): void
    {
        $a = $this->bay('Bay A', '19');
        $b = $this->bay('Bay B', '20');
        $this->lldp($b, '50', $this->mdf, '20');
        $this->lldp($b, '49', $this->router, 'ether1'); // a standby cable
        $this->link($b, '49', $this->router, 'ether1');
        $b->update(['parent_device_id' => $this->router->id]);
        $this->twoReads();

        $r = $this->check($b);
        $this->assertSame('verified', $r['result']);
        $this->assertSame('MDF', $r['found']['device']['name']);
        $this->assertSame(['incomplete', ['unrecorded']], [$this->check($a)['result'], $this->check($a)['problems']]);
    }

    public function test_cdp_and_unplugged_neighbours_place_nothing(): void
    {
        $sw = $this->device('Far switch', 'switch');
        $this->learns($this->mdf, '30', '02:00:00:00:99:01');
        $this->lldp($sw, '1', $this->mdf, '30');
        DB::table('neighbor_sightings')->update(['protocol' => 'mndp']);
        $this->assertNull($this->check($sw)['found']);
        DB::table('neighbor_sightings')->update(['protocol' => 'lldp']);
        $this->assertSame('MDF', $this->check($sw)['found']['device']['name']);
        $sw->forceFill(['neighbors_read_at' => now()->addMinute()])->save(); // the latest read didn't report it
        $this->assertNull($this->check($sw)['found']);
    }

    public function test_a_virtual_machine_is_checked_against_its_host(): void
    {
        $host = $this->device('Host', 'server', ['parent_device_id' => $this->mdf->id]);
        $vm = $this->device('File server', 'server', [], '00:50:56:00:00:10');
        $this->learns($this->mdf, '15', $host, $vm);
        $this->twoReads();

        $r = $this->check($vm);
        $this->assertSame([true, 'incomplete', ['host']], [$r['virtual'], $r['result'], $r['problems']]);
        $vm->update(['parent_device_id' => $host->id]);
        $this->assertSame('verified', $this->check($vm)['result']);
        $this->assertSame($host->id, $this->check($vm)['tree_parent_id']);
        $vm->update(['parent_device_id' => $this->mdf->id]);
        $this->assertSame('unverified', $this->check($vm)['result']);
    }

    public function test_a_cluster_is_accepted_as_the_parent_of_its_virtual_machines(): void
    {
        $host = $this->device('Host A', 'server', ['parent_device_id' => $this->mdf->id]);
        // The cluster's address is answered by the management machine on one of its hosts.
        $manager = $this->device('Manager A', 'server', ['parent_device_id' => $host->id], '50:6b:8d:00:00:01');
        $cluster = $this->device('Cluster', 'server', [], '50:6b:8d:00:00:01');
        $vm = $this->device('File server', 'server', ['parent_device_id' => $cluster->id], '50:6b:8d:00:00:02');
        $new = $this->device('Web server', 'server', [], '50:6b:8d:00:00:03');
        $this->learns($this->mdf, '15', $host, $vm, $new, '50:6b:8d:00:00:01');
        $this->twoReads();

        $r = $this->check($vm);
        $this->assertSame(['unverified', null, null], [$r['result'], $r['needs_host'], $r['token']]);
        $this->assertStringContainsString("doesn't know which port Cluster is on", $r['reason']);
        $this->assertContains("Its parent, Cluster, has a virtual machine's MAC too", array_column($r['evidence'], 'title'));
        $this->assertSame($cluster->id, $r['tree_parent_id']);
        $this->assertStringContainsString('the same MAC address as Manager A,', $this->check($cluster)['reason']);
        // The MAC is the manager's own, so that's placed; the cluster only borrows it.
        $this->assertSame(['verified', null], [$this->check($manager)['result'], $this->check($manager)['reason']]);
        // The next one on the port can be put on the same cluster.
        $this->assertEqualsCanonicalizing(['Host A', 'Cluster'], array_column($this->check($new)['needs_host']['hosts'], 'name'));
    }

    public function test_a_cluster_address_that_has_moved_leaves_its_managers_in_place(): void
    {
        $managers = [];
        foreach (['A' => '15', 'B' => '16'] as $x => $port) {
            $host = $this->device("Host {$x}", 'server', ['parent_device_id' => $this->mdf->id]);
            $managers[$x] = $this->device("Manager {$x}", 'server', ['parent_device_id' => $host->id], '50:6b:8d:00:00:0'.($x === 'A' ? 1 : 2));
            $this->learns($this->mdf, $port, $host, $managers[$x]);
        }
        $cluster = $this->device('Cluster', 'server', [], '50:6b:8d:00:00:01');
        DB::table('arp_entries')->insert(['device_id' => $this->mdf->id, 'ip' => $cluster->mgmt_ip, 'mac' => '50:6b:8d:00:00:02', 'seen_at' => now()]);
        $this->twoReads();
        // Nothing says which is the cluster yet.
        $this->assertStringContainsString('the same MAC address as Cluster,', $this->check($managers['A'])['reason']);

        $this->device('File server', 'server', ['parent_device_id' => $cluster->id], '50:6b:8d:00:00:09');
        $this->assertSame(['verified', 'verified'], [$this->check($managers['A'])['result'], $this->check($managers['B'])['result']]);
        $this->assertStringContainsString('the same MAC address as Manager A and Manager B,', $this->check($cluster)['reason']);

        // Both have virtual machines on them, so it's anyone's guess again.
        $this->device('Web server', 'server', ['parent_device_id' => $managers['A']->id], '50:6b:8d:00:00:0a');
        $this->assertSame(['unverified', 'verified'], [$this->check($managers['A'])['result'], $this->check($managers['B'])['result']]);
    }

    public function test_a_device_recorded_twice_says_so(): void
    {
        $one = $this->device('Office router LAN', 'server', [], '02:00:00:00:07:01');
        $two = $this->device('Office router WAN', 'server', [], '02:00:00:00:07:01');
        $this->learns($this->mdf, '15', $one);
        $this->assertSame("It has the same MAC address as Office router WAN, so My Mate can't tell them apart. They may be one device with several addresses.", $this->check($one)['reason']);
        $this->assertStringContainsString('Office router LAN', $this->check($two)['reason']);
    }

    public function test_a_virtual_machine_is_not_offered_as_its_own_host(): void
    {
        $cluster = $this->device('Cluster', 'server', [], '50:6b:8d:00:00:01');
        $vm = $this->device('File server', 'server', ['parent_device_id' => $cluster->id], '50:6b:8d:00:00:02');
        $this->learns($this->mdf, '15', $cluster, $vm);
        $this->twoReads();
        $this->assertSame('verified', $this->check($vm)['result']);
        $this->assertSame([], $this->check($cluster)['needs_host']['hosts']);
    }

    public function test_a_host_of_unknown_type_is_accepted_and_network_gear_is_not(): void
    {
        $host = $this->device('Host', 'unknown', ['parent_device_id' => $this->mdf->id]);
        $vm = $this->device('File server', 'server', ['parent_device_id' => $host->id], '00:15:5d:00:00:01');
        $this->learns($this->mdf, '15', $host, $vm);
        $this->twoReads();
        $r = $this->check($vm);
        $this->assertSame(['verified', null], [$r['result'], $r['needs_host']]);

        foreach (['router', 'switch', 'ap', 'internet'] as $type) {
            $host->update(['device_type' => $type]);
            $r = $this->check($vm);
            $this->assertSame('unverified', $r['result'], $type);
            $this->assertNotNull($r['needs_host'], $type);
        }
    }

    public function test_a_virtual_machine_away_from_its_host_can_not_be_checked(): void
    {
        $host = $this->device('Host', 'server', ['parent_device_id' => $this->mdf->id]);
        $vm = $this->device('File server', 'server', ['parent_device_id' => $host->id], '00:15:5d:00:00:01');
        $this->learns($this->mdf, '15', $host);
        $this->learns($this->mdf, '16', $vm);
        $this->twoReads();
        $r = $this->check($vm);
        $this->assertSame(['unverified', null], [$r['result'], $r['needs_host']]);
        $this->assertStringContainsString('Host was found on a different port', $r['reason']);
    }

    public function test_a_container_on_a_router_runs_on_the_router(): void
    {
        $plain = $this->device('Container 1', 'unknown', ['parent_device_id' => $this->router->id]);
        $this->learns($this->router, 'veth1-one', $plain);
        $this->link($plain, null, $this->router, 'veth1-one');
        // One with a virtual machine's MAC is judged as one.
        $vm = $this->device('Container 2', 'server', [], '00:50:56:00:00:20');
        $this->learns($this->router, 'veth2-two', $vm);
        $other = $this->device('File server', 'server', ['parent_device_id' => $this->router->id], '00:50:56:00:00:21');
        $this->learns($this->router, 'ether3', $other);
        $this->twoReads();

        $this->assertSame([false, 'verified'], [$this->check($plain)['virtual'], $this->check($plain)['result']]);
        $r = $this->check($vm);
        $this->assertSame([true, 'incomplete', ['host'], ['Router']], [$r['virtual'], $r['result'], $r['problems'], array_column($r['needs_host']['hosts'], 'name')]);
        $vm->update(['parent_device_id' => $this->router->id]);
        $r = $this->check($vm);
        $this->assertSame(['verified', null, $this->router->id], [$r['result'], $r['needs_host'], $r['tree_parent_id']]);
        $this->assertNotNull($this->check($other)['needs_host']); // on an ordinary port the router isn't its host
    }

    public function test_a_virtual_machine_running_router_software_is_not_a_router(): void
    {
        $host = $this->device('Host', 'server', ['parent_device_id' => $this->mdf->id]);
        // Not polled, so its ports aren't known, and the host's virtual switch passes its LLDP on.
        $dhcp = $this->device('DHCP server', 'router', ['parent_device_id' => $this->mdf->id, 'poll_method' => 'none'], '00:0c:29:00:00:01');
        $this->lldp($this->mdf, '12', $dhcp, 'ether1');
        $this->learns($this->mdf, '12', $host, $dhcp);
        $this->twoReads();

        $r = $this->check($dhcp);
        $this->assertSame([true, 'unverified', ['Host']], [$r['virtual'], $r['result'], array_column($r['needs_host']['hosts'], 'name')]);
        $this->assertStringContainsString('A virtual switch can pass LLDP on', $r['evidence'][0]['detail']);
        $dhcp->update(['parent_device_id' => $host->id]);
        $this->assertSame('verified', $this->check($dhcp)['result']);
        $this->assertSame('verified', $this->check($this->mdf)['result']);
    }

    public function test_a_virtual_router_that_is_a_gateway_stays_a_router(): void
    {
        $fw = $this->device('Virtual firewall', 'router', ['parent_device_id' => $this->mdf->id], '00:0c:29:00:00:01');
        DB::table('arp_entries')->insert(['device_id' => $this->router->id, 'ip' => '10.51.0.1', 'mac' => '00:0c:29:00:00:01', 'seen_at' => now()]);
        $this->learns($this->mdf, '12', $fw);
        $this->twoReads();
        $this->assertFalse($this->check($fw)['virtual']);
    }

    public function test_the_only_router_can_be_a_virtual_machine(): void
    {
        $this->router->update(['device_type' => 'server']);
        $chr = $this->device('Cloud router', 'router', [], '00:0c:29:00:00:01');
        $this->twoReads();
        $this->assertSame([false, 'top'], [$this->check($chr)['virtual'], $this->check($chr)['result']]);
    }

    public function test_a_router_with_one_port_is_a_host(): void
    {
        $dns = $this->device('DNS', 'router', ['parent_device_id' => $this->router->id]);
        $this->port($dns, 'ether1');
        $this->port($dns, 'lo');
        $this->learns($this->mdf, '16', $dns);
        $this->twoReads();
        $r = $this->check($dns);
        $this->assertSame(['wrong', 'MDF'], [$r['result'], $r['found']['device']['name']]);
        $this->assertSame('verified', $this->check($this->mdf)['result']); // its uplink is still the real router's port
    }

    public function test_a_lab_router_behind_a_switch_is_not_the_way_out(): void
    {
        $lab = $this->device('Lab router', 'router', ['mgmt_ip' => '10.50.0.200']);
        $this->port($lab, 'ether1');
        $this->port($lab, 'ether2');
        $bay = $this->bay('Bay 1', '19', $lab);
        $this->learns($bay, '7', $lab);
        $this->link($bay, '50', $this->mdf, '19');
        $bay->update(['parent_device_id' => $this->mdf->id]);
        $this->lldp($lab, 'ether1', $bay, '7');
        $this->twoReads();
        $this->assertSame('verified', $this->check($bay)['result']);
        $this->assertSame(['Bay 1', '7'], [$this->check($lab)['found']['device']['name'], $this->check($lab)['found']['port']]);
    }

    public function test_a_loop_in_what_is_recorded_still_makes_a_tree(): void
    {
        $a = $this->device('A', 'unknown');
        $b = $this->device('B', 'unknown', ['parent_device_id' => $a->id]);
        $a->update(['parent_device_id' => $b->id]);
        $rows = collect(app(CheckTopology::class)->forDevices([$a->id, $b->id])['devices'])->keyBy('id');
        $this->assertContains(null, [$rows[$a->id]['tree_parent_id'], $rows[$b->id]['tree_parent_id']]);
    }

    public function test_the_api_checks_a_site_a_map_and_a_device(): void
    {
        $bay = $this->bay('Bay 1', '19');
        $this->link($bay, '50', $this->mdf, '19');
        $bay->update(['parent_device_id' => $this->mdf->id]);
        $map = Map::factory()->create(['name' => 'Floor']);
        DB::table('device_map_positions')->insert(['map_id' => $map->id, 'device_id' => $bay->id, 'x' => 0, 'y' => 0]);
        $before = [Device::query()->pluck('parent_device_id', 'id')->all(), Link::query()->count()];
        $this->twoReads();
        $this->actingAs(User::factory()->create());

        $this->getJson("/api/topologies/check?site={$this->site->id}")->assertOk()
            ->assertJsonPath('data.name', 'Riverside Warehouse')->assertJsonCount(3, 'data.devices')
            ->assertJsonPath('data.counts.verified', 2)->assertJsonPath('data.counts.top', 1);
        $this->getJson("/api/topologies/check?map={$map->id}")->assertOk()->assertJsonCount(1, 'data.devices');
        $this->getJson("/api/topologies/check?device={$this->mdf->id}")->assertOk()->assertJsonCount(2, 'data.devices');
        $this->getJson('/api/topologies/check')->assertUnprocessable();
        $this->getJson('/api/topologies')->assertOk()->assertJsonPath('data.0.counts.verified', 2)->assertJsonPath('data.0.device_count', 3);
        $this->getJson('/api/topologies?by=maps')->assertOk()->assertJsonFragment(['name' => 'Floor', 'device_count' => 1]);

        $this->assertSame($before, [Device::query()->pluck('parent_device_id', 'id')->all(), Link::query()->count()]);
    }

    public function test_the_api_adds_what_is_known_about_devices_and_ports(): void
    {
        $this->freezeTime();
        $bay = $this->bay('Bay 1', '19');
        $this->link($bay, '50', $this->mdf, '19');
        $bay->forceFill(['vendor' => 'Acme', 'model' => 'S24', 'rtt_ms' => 1.5, 'loss_pct' => 0, 'uptime_seconds' => 3600, 'uptime_at' => now()])->save();
        NetworkInterface::where('device_id', $this->mdf->id)->where('name', '19')->update(['description' => 'To bay 1', 'speed_mbps' => 1000, 'bps_in' => 5_000_000, 'bps_out' => 7_000_000]);
        $this->actingAs(User::factory()->create());

        $rows = collect($this->getJson("/api/topologies/check?site={$this->site->id}")->assertOk()->json('data.devices'))->keyBy('id');

        $this->assertSame(['Acme', 'S24', 1.5, 3600], [$rows[$bay->id]['facts']['vendor'], $rows[$bay->id]['facts']['model'], $rows[$bay->id]['facts']['rtt_ms'], $rows[$bay->id]['facts']['uptime_seconds']]);
        $this->assertSame(now()->toIso8601String(), $rows[$bay->id]['facts']['uptime_at']);
        $this->assertEquals(['description' => 'To bay 1', 'status' => 'up', 'speed_mbps' => 1000, 'bps_in' => 5_000_000, 'bps_out' => 7_000_000, 'trunk' => null], $rows[$bay->id]['found']['port_info']);
        $this->assertSame('up', $rows[$bay->id]['found']['own_port_info']['status']);
        $this->assertNull($rows[$this->router->id]['found']);
    }

    public function test_the_api_names_the_trail_a_check_was_narrowed_from(): void
    {
        $this->actingAs(User::factory()->create());
        $url = "/api/topologies/check?device={$this->mdf->id}&trail=";

        $this->getJson("{$url}site.{$this->site->id},device.999999,device.{$this->router->id}")->assertOk()->assertJsonPath('data.trail', [
            ['kind' => 'site', 'id' => $this->site->id, 'name' => 'Riverside Warehouse'],
            ['kind' => 'device', 'id' => $this->router->id, 'name' => 'Router'],
        ]);
        $this->getJson("/api/topologies/check?device={$this->mdf->id}")->assertOk()->assertJsonPath('data.trail', []);
        $this->getJson("{$url}user.1")->assertUnprocessable();
    }

    public function test_the_other_macs_on_a_port_are_named(): void
    {
        $printer = $this->device('Printer', 'unknown');
        $two = $this->device('Station 10', 'server');
        $one = $this->device('Station 9', 'server');
        $two->forceFill(['lldp_chassis_id' => '02:00:00:00:09:02'])->save(); // a second MAC of its own
        $this->learns($this->mdf, '14', $printer, $two, $one, '02:00:00:00:09:02', '00:00:5e:00:53:01', '00:00:5e:00:53:02', '00:00:5e:00:53:03', '06:00:00:00:00:04');
        foreach (['10.50.0.100' => '01', '10.50.0.99' => '02', '10.50.1.7' => '02'] as $ip => $mac) {
            DB::table('arp_entries')->insert(['device_id' => $this->router->id, 'ip' => $ip, 'mac' => "00:00:5e:00:53:{$mac}", 'seen_at' => now()]);
        }
        $this->assertSame(7, $this->check($printer)['port_macs']);
        $this->actingAs(User::factory()->create());

        $r = $this->getJson("/api/topologies/devices/{$printer->id}/port-macs")->assertOk()->json('data');
        $this->assertSame(['MDF', '14', 7, 0, now()->toIso8601String()], [$r['device']['name'], $r['port'], $r['count'], $r['behind'], $r['at']]);
        $this->assertSame([
            ['Station 9', 1, [], false],
            ['Station 10', 2, [], false],
            [null, 1, ['10.50.0.99', '10.50.1.7'], false],
            [null, 1, ['10.50.0.100'], false],
            [null, 1, [], false],
            [null, 1, [], true],
        ], array_map(fn (array $x) => [$x['device']['name'] ?? null, count($x['macs']), $x['ips'], $x['made_up']], $r['rows']));

        // The router was never found on a port.
        $this->getJson("/api/topologies/devices/{$this->router->id}/port-macs")->assertOk()->assertJsonPath('data', null);
        $this->getJson('/api/topologies/devices/999999/port-macs')->assertNotFound();
    }

    public function test_a_device_comes_with_its_own_macs(): void
    {
        $server = $this->device('Server', 'server', [], '02:00:00:00:07:09');
        $server->forceFill(['lldp_chassis_id' => '02:00:00:00:07:01'])->save(); // never seen on a port
        $this->learns($this->mdf, '14', '02:00:00:00:07:09', '00:00:5e:00:53:01');
        $this->assertSame(['02:00:00:00:07:09', '02:00:00:00:07:01'], $this->check($server)['macs']);

        $silent = $this->device('Silent', 'unknown');
        DB::table('arp_entries')->where('ip', $silent->mgmt_ip)->delete();
        $this->assertSame([], $this->check($silent)['macs']);
    }

    public function test_what_a_switch_has_behind_it_is_not_listed_as_sharing_its_port(): void
    {
        $camera = $this->device('Camera', 'unknown');
        $phone = $this->device('Phone', 'unknown');
        $bay = $this->bay('Bay 1', '19', $camera, $phone);
        $this->learns($bay, '7', $camera);

        $this->assertSame(1, $this->check($bay)['port_macs']);
        $r = app(CheckTopology::class)->portMacs($bay->id);
        $this->assertSame([1, 1, ['Phone']], [$r['count'], $r['behind'], array_column(array_column($r['rows'], 'device'), 'name')]);
        $this->assertSame(0, $this->check($this->mdf)['port_macs']);
    }

    public function test_a_mac_that_two_devices_claim_is_listed_with_both(): void
    {
        $printer = $this->device('Printer', 'unknown');
        $this->device('Office LAN', 'server', [], '02:00:00:00:07:01');
        $this->device('Office WAN', 'server', [], '02:00:00:00:07:01');
        $this->learns($this->mdf, '14', $printer, '02:00:00:00:07:01');
        $r = app(CheckTopology::class)->portMacs($printer->id);
        $this->assertSame([1, ['Office LAN', 'Office WAN']], [$r['count'], array_column(array_column($r['rows'], 'device'), 'name')]);
    }

    public function test_the_macs_on_both_halves_of_an_mlag_trunk_are_listed(): void
    {
        [$a, $b] = $this->pair();
        $server = $this->device('Server', 'server', ['parent_device_id' => $a->id]);
        $this->learns($a, 'bond1', $server, '00:00:5e:00:53:01');
        $this->learns($b, 'bond1', $server, '00:00:5e:00:53:02');
        $r = app(CheckTopology::class)->portMacs($server->id);
        $this->assertSame([['00:00:5e:00:53:01'], ['00:00:5e:00:53:02']], array_column($r['rows'], 'macs'));
    }

    public function test_a_restricted_operator_is_refused(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['restricted' => true])->save();
        $this->actingAs($user);
        $this->getJson('/api/topologies')->assertForbidden();
        $this->getJson("/api/topologies/check?site={$this->site->id}")->assertForbidden();
        $this->getJson("/api/topologies/devices/{$this->mdf->id}/port-macs")->assertForbidden();
    }
}

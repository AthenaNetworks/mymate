<?php

namespace Tests\Feature;

use App\Actions\Outages\RecordOutage;
use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OutageApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_record_outage_is_idempotent_and_stamps_duration(): void
    {
        $device = Device::factory()->create();
        $rec = app(RecordOutage::class);

        $this->travelTo(now()->startOfMinute());
        $rec->open($device);
        $rec->open($device); // again - still one open outage
        $this->assertSame(1, Outage::where('device_id', $device->id)->whereNull('ended_at')->count());

        $this->travel(90)->seconds();
        $rec->close($device);

        $outage = Outage::where('device_id', $device->id)->firstOrFail();
        $this->assertNotNull($outage->ended_at);
        $this->assertSame(90, $outage->duration_s);
        $this->travelBack();
    }

    public function test_lists_outages_newest_first_with_device_name(): void
    {
        $this->actingAsUser();
        $device = Device::factory()->create(['name' => 'CPE-X']);
        Outage::factory()->for($device)->closed()->create();
        Outage::factory()->for($device)->create(); // open

        $this->getJson('/api/outages')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.device_name', 'CPE-X');
    }

    public function test_filters_by_state_and_device(): void
    {
        $this->actingAsUser();
        $a = Device::factory()->create();
        $b = Device::factory()->create();
        Outage::factory()->for($a)->create();           // open
        Outage::factory()->for($a)->closed()->create(); // closed
        Outage::factory()->for($b)->create();           // open, other device

        $this->getJson('/api/outages?state=open')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/outages?state=closed')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/outages?device_id={$a->id}")->assertOk()->assertJsonCount(2, 'data');
    }

    /** Place a device on a map. */
    private function place(Device $device, Map $map): void
    {
        DeviceMapPosition::create(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
    }

    public function test_lists_the_device_ip_alias_and_maps_by_name(): void
    {
        $this->actingAsUser();
        $device = Device::factory()->create(['name' => 'cp2-printer', 'alias' => 'CP2 Check Printer', 'mgmt_ip' => '10.101.7.11']);
        $this->place($device, Map::factory()->create(['name' => 'Warehouse']));
        $this->place($device, Map::factory()->create(['name' => 'Accounting']));
        Outage::factory()->for($device)->create();

        $this->getJson('/api/outages')
            ->assertOk()
            ->assertJsonPath('data.0.device_ip', '10.101.7.11')
            ->assertJsonPath('data.0.device_alias', 'CP2 Check Printer')
            ->assertJsonPath('data.0.device_maps.0.name', 'Accounting')
            ->assertJsonPath('data.0.device_maps.1.name', 'Warehouse');
    }

    public function test_lists_what_the_device_icon_is_drawn_from(): void
    {
        $this->actingAsUser();
        $router = Device::factory()->create([
            'device_type' => DeviceType::Router, 'vendor' => 'MikroTik', 'model' => 'CCR2004-16G-2S+',
            'icon' => null, 'icon_color' => null,
        ]);
        $copier = Device::factory()->create([
            'device_type' => DeviceType::Unknown, 'vendor' => null, 'model' => null,
            'icon' => 'printer', 'icon_color' => '#fbbf24',
        ]);
        Outage::factory()->for($router)->create(['started_at' => now()->subHour()]);
        Outage::factory()->for($copier)->create(['started_at' => now()->subMinutes(5)]);

        $rows = collect($this->getJson('/api/outages')->assertOk()->json('data'))->keyBy('device_id');

        $this->assertSame(
            ['router', 'MikroTik', 'CCR2004-16G-2S+', null, null],
            [$rows[$router->id]['device_type'], $rows[$router->id]['device_vendor'], $rows[$router->id]['device_model'], $rows[$router->id]['device_icon'], $rows[$router->id]['device_icon_color']],
        );
        $this->assertSame(
            ['unknown', null, null, 'printer', '#fbbf24'],
            [$rows[$copier->id]['device_type'], $rows[$copier->id]['device_vendor'], $rows[$copier->id]['device_model'], $rows[$copier->id]['device_icon'], $rows[$copier->id]['device_icon_color']],
        );
    }

    public function test_a_device_on_no_map_lists_no_maps(): void
    {
        $this->actingAsUser();
        Outage::factory()->for(Device::factory()->create(['mgmt_ip' => null]))->create();

        $this->getJson('/api/outages')
            ->assertOk()
            ->assertJsonPath('data.0.device_maps', [])
            ->assertJsonPath('data.0.device_ip', null);
    }

    public function test_filters_by_map_including_sub_maps_unless_told_not_to(): void
    {
        $this->actingAsUser();
        $site = Map::factory()->create();
        $floor = Map::factory()->create(['parent_map_id' => $site->id]);
        $room = Map::factory()->create(['parent_map_id' => $floor->id]); // two levels down
        $elsewhere = Map::factory()->create();

        [$onSite, $onFloor, $inRoom, $away] = Device::factory()->count(4)->create()->all();
        $this->place($onSite, $site);
        $this->place($onFloor, $floor);
        $this->place($inRoom, $room);
        $this->place($away, $elsewhere);
        foreach ([$onSite, $onFloor, $inRoom, $away] as $d) {
            Outage::factory()->for($d)->create();
        }

        $ids = fn (string $url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('device_id')->sort()->values()->all();

        $this->assertSame(collect([$onSite->id, $onFloor->id, $inRoom->id])->sort()->values()->all(), $ids("/api/outages?map_id={$site->id}"));
        $this->assertSame([$onSite->id], $ids("/api/outages?map_id={$site->id}&submaps=0"));
        $this->assertSame(collect([$onFloor->id, $inRoom->id])->sort()->values()->all(), $ids("/api/outages?map_id={$floor->id}"));
    }

    public function test_map_filter_combines_with_state_and_lists_a_device_once(): void
    {
        $this->actingAsUser();
        $site = Map::factory()->create();
        $floor = Map::factory()->create(['parent_map_id' => $site->id]);
        $device = Device::factory()->create();
        $this->place($device, $site);
        $this->place($device, $floor); // on both: its outages must not come back twice
        Outage::factory()->for($device)->create();
        Outage::factory()->for($device)->closed()->create();
        Outage::factory()->for(Device::factory()->create())->create(); // not on the map

        $this->getJson("/api/outages?map_id={$site->id}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/outages?map_id={$site->id}&state=open")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/outages?map_id={$site->id}&state=closed")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_an_unknown_map_returns_nothing_not_an_error(): void
    {
        $this->actingAsUser();
        Outage::factory()->create();

        $this->getJson('/api/outages?map_id=999999')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/outages?map_id=abc')->assertUnprocessable();
    }

    public function test_a_restricted_operator_only_sees_outages_and_maps_they_can_see(): void
    {
        $mine = Map::factory()->create(['name' => 'Mine']);
        $theirs = Map::factory()->create(['name' => 'Theirs']);
        $visible = Device::factory()->create();
        $hidden = Device::factory()->create();
        $this->place($visible, $mine);
        $this->place($visible, $theirs); // on a map they can't open too
        $this->place($hidden, $theirs);
        Outage::factory()->for($visible)->create();
        Outage::factory()->for($hidden)->create();

        $user = User::factory()->create(['is_admin' => false, 'restricted' => true, 'permissions' => ['outages']]);
        $user->maps()->attach($mine->id);
        $this->actingAs($user);

        $this->getJson('/api/outages')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_id', $visible->id)
            ->assertJsonPath('data.0.device_maps', [['id' => $mine->id, 'name' => 'Mine']]);

        // Naming a map they can't see finds nothing, rather than that map's outages.
        $this->getJson("/api/outages?map_id={$theirs->id}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/outages?device_id={$hidden->id}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_an_unrestricted_operator_still_sees_every_outage(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        Outage::factory()->count(3)->create();

        $this->getJson('/api/outages')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_ongoing_outages_come_first_then_the_newest_resolved(): void
    {
        $this->actingAsUser();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 12:30:00', 'UTC'));

        // Still down since before the 24-hour range...
        $old = Outage::factory()->create(['started_at' => now()->subDays(3)]);
        $recent = Outage::factory()->create(['started_at' => now()->subMinutes(5)]);
        // ...ahead of the resolved ones inside it, even ones that started after it.
        $device = Device::factory()->create();
        $rows = [];
        for ($i = 0; $i < 150; $i++) {
            $start = now()->subMinutes(1 + $i);
            $rows[] = ['device_id' => $device->id, 'started_at' => $start, 'ended_at' => $start->copy()->addSeconds(30), 'duration_s' => 30, 'cause' => 'unreachable'];
        }
        Outage::insert($rows);
        // Resolved before the range: not listed.
        Outage::factory()->closed()->create(['started_at' => now()->subDays(2)]);

        $res = $this->getJson('/api/outages?range=24h&tz=UTC')->assertOk()
            ->assertJsonCount(100, 'data') // the default page size
            ->assertJsonPath('meta.total', 152)
            ->assertJsonPath('meta.open', 2)
            ->assertJsonPath('meta.per_page', 100);
        $data = $res->json('data');

        $this->assertSame([$recent->id, $old->id], [$data[0]['id'], $data[1]['id']]);
        $resolved = array_column(array_slice($data, 2), 'started_at');
        $sorted = $resolved;
        rsort($sorted);
        $this->assertSame($sorted, $resolved);
        $this->assertNotNull($res->json('meta.next_cursor'));
        $this->travelBack();
    }

    /** Every page of a query, following next_cursor. Returns [ids in order, the first page's meta]. */
    private function allPages(string $query): array
    {
        $ids = [];
        $first = null;
        $cursor = null;
        for ($pages = 0; $pages < 50; $pages++) {
            $res = $this->getJson('/api/outages?'.$query.($cursor !== null ? '&cursor='.urlencode($cursor) : ''))->assertOk();
            $first ??= $res->json('meta');
            if ($cursor !== null) {
                $this->assertArrayNotHasKey('total', $res->json('meta')); // totals come with the first page only
            }
            $ids = [...$ids, ...array_column($res->json('data'), 'id')];
            $cursor = $res->json('meta.next_cursor');
            if ($cursor === null) {
                break;
            }
        }

        return [$ids, $first];
    }

    public function test_pages_through_every_outage_once_in_order(): void
    {
        $this->actingAsUser();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 12:30:00', 'UTC'));
        $device = Device::factory()->create();
        $rows = [];
        // Several outages share each start second, so the pages split ties on the id.
        for ($i = 0; $i < 30; $i++) {
            $start = now()->subMinutes(intdiv($i, 3));
            $open = $i % 4 === 0;
            $rows[] = [
                'device_id' => $device->id, 'started_at' => $start, 'cause' => 'unreachable',
                'ended_at' => $open ? null : $start->copy()->addSeconds(30), 'duration_s' => $open ? null : 30,
            ];
        }
        Outage::insert($rows);

        $expected = Outage::query()
            ->orderByRaw('(ended_at is null) desc')->orderByDesc('started_at')->orderByDesc('id')
            ->pluck('id')->all();

        foreach ([1, 4, 7, 8, 30] as $perPage) {
            [$ids, $meta] = $this->allPages("per_page={$perPage}");
            $this->assertSame($expected, $ids, "per_page={$perPage}");
            $this->assertSame(30, $meta['total']);
            $this->assertSame(8, $meta['open']);
        }

        // Filters apply to every page and to the totals.
        [$ids, $meta] = $this->allPages('per_page=4&state=closed');
        $this->assertSame(Outage::whereNotNull('ended_at')->orderByDesc('started_at')->orderByDesc('id')->pluck('id')->all(), $ids);
        $this->assertSame([22, 0], [$meta['total'], $meta['open']]);
        $this->travelBack();
    }

    public function test_an_outage_opening_between_pages_does_not_shift_the_next_page(): void
    {
        $this->actingAsUser();
        $device = Device::factory()->create();
        foreach (range(1, 6) as $i) {
            Outage::factory()->for($device)->closed()->create(['started_at' => now()->subMinutes($i * 10)]);
        }

        $first = $this->getJson('/api/outages?per_page=3')->assertOk();
        Outage::factory()->for($device)->create(['started_at' => now()]); // goes down meanwhile
        Outage::factory()->for($device)->closed()->create(['started_at' => now()->subMinute()]);
        $second = $this->getJson('/api/outages?per_page=3&cursor='.urlencode($first->json('meta.next_cursor')))->assertOk();

        $ids = [...array_column($first->json('data'), 'id'), ...array_column($second->json('data'), 'id')];
        $this->assertCount(6, array_unique($ids));
        $this->assertNull($second->json('meta.next_cursor'));
    }

    public function test_a_cursor_from_the_ongoing_half_continues_into_the_resolved_half(): void
    {
        $this->actingAsUser();
        $open = Outage::factory()->count(2)->sequence(['started_at' => now()->subMinutes(5)], ['started_at' => now()->subMinutes(6)])->create();
        $closed = Outage::factory()->closed()->create(['started_at' => now()->subMinute()]);

        $first = $this->getJson('/api/outages?per_page=2')->assertOk();
        $this->assertSame($open->pluck('id')->all(), array_column($first->json('data'), 'id'));
        $this->getJson('/api/outages?per_page=2&cursor='.urlencode($first->json('meta.next_cursor')))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $closed->id)
            ->assertJsonPath('meta.next_cursor', null);
    }

    public function test_rejects_a_bad_cursor_or_page_size(): void
    {
        $this->actingAsUser();
        Outage::factory()->create();

        $this->getJson('/api/outages?cursor=nonsense')->assertUnprocessable()->assertJsonValidationErrors('cursor');
        $forged = rtrim(strtr(base64_encode(json_encode([1, "2026-01-01 00:00:00'; drop table outages; --", 5])), '+/', '-_'), '=');
        $this->getJson('/api/outages?cursor='.$forged)->assertUnprocessable()->assertJsonValidationErrors('cursor');
        $this->getJson('/api/outages?per_page=501')->assertUnprocessable();
        $this->getJson('/api/outages?per_page=0')->assertUnprocessable();
        $this->getJson('/api/outages?per_page=500')->assertOk();
    }

    public function test_searches_name_alias_ip_cause_and_map_names(): void
    {
        $this->actingAsUser();
        $printer = Device::factory()->create(['name' => 'cp2-printer', 'alias' => 'Check Printer', 'mgmt_ip' => '10.101.7.11']);
        $router = Device::factory()->create(['name' => 'core-rtr', 'alias' => null, 'mgmt_ip' => '10.0.0.1']);
        $this->place($router, Map::factory()->create(['name' => 'Warehouse']));
        $p = Outage::factory()->for($printer)->create();
        $r = Outage::factory()->for($router)->closed()->create();
        $imported = Outage::factory()->for(Device::factory()->create(['name' => 'ap-1', 'mgmt_ip' => '192.0.2.9']))->create(['cause' => 'ping: timeout']);

        $ids = fn (string $q) => collect($this->getJson('/api/outages?q='.urlencode($q))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$p->id], $ids('CP2'));         // name, any case
        $this->assertSame([$p->id], $ids('check print')); // alias
        $this->assertSame([$p->id], $ids('101.7'));       // IP
        $this->assertSame([$r->id], $ids('wareh'));       // a map it's on
        $this->assertSame([$imported->id], $ids('timeout')); // cause
        $this->assertSame(collect([$p->id, $r->id])->sort()->values()->all(), $ids('10.'));
        $this->assertSame([], $ids('100%'));              // LIKE wildcards are literal
        $this->assertSame([], $ids('cp_'));
        $this->assertCount(3, $ids('  '));                // blank is no search

        // Combined with the other filters, and the totals follow.
        $this->getJson('/api/outages?q=10.&state=open')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $p->id)
            ->assertJsonPath('meta.total', 1);
        $this->getJson('/api/outages?q='.str_repeat('x', 201))->assertUnprocessable();
    }

    public function test_a_restricted_operator_cannot_find_hidden_devices_or_maps_by_search(): void
    {
        $mine = Map::factory()->create(['name' => 'Mine']);
        $theirs = Map::factory()->create(['name' => 'Secret Site']);
        $visible = Device::factory()->create(['name' => 'edge-visible']);
        $hidden = Device::factory()->create(['name' => 'edge-hidden']);
        $this->place($visible, $mine);
        $this->place($visible, $theirs); // also on a map they can't open
        $this->place($hidden, $theirs);
        $v = Outage::factory()->for($visible)->create();
        Outage::factory()->for($hidden)->create();
        Outage::factory()->for($hidden)->closed()->create();

        $user = User::factory()->create(['is_admin' => false, 'restricted' => true, 'permissions' => ['outages']]);
        $user->maps()->attach($mine->id);
        $this->actingAs($user);

        $this->getJson('/api/outages?q=edge')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $v->id)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.open', 1);
        // Not by the name of a map they can't see, even for a device they can.
        $this->getJson('/api/outages?q=secret')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/outages/count')->assertOk()->assertJsonPath('data.open', 1);
    }

    public function test_the_open_count_counts_only_outages_still_down(): void
    {
        $this->actingAsUser();
        Outage::factory()->count(3)->create(['started_at' => now()->subDays(40)]); // open, however old
        Outage::factory()->count(2)->closed()->create();

        $this->getJson('/api/outages/count')->assertOk()->assertExactJson(['data' => ['open' => 3]]);
    }

    public function test_the_open_count_requires_authentication(): void
    {
        $this->getJson('/api/outages/count')->assertUnauthorized();
    }

    public function test_outages_has_indexes_for_time_and_for_the_open_ones(): void
    {
        $indexes = collect(DB::select("select indexname, indexdef from pg_indexes where tablename = 'outages'"))
            ->pluck('indexdef', 'indexname');

        $this->assertArrayHasKey('outages_started_at_index', $indexes);
        $this->assertStringContainsString('WHERE (ended_at IS NULL)', $indexes['outages_open_started_at_index'] ?? '');
    }

    public function test_requires_authentication(): void
    {
        Outage::factory()->create();

        $this->getJson('/api/outages')->assertUnauthorized();
    }
}

<?php

namespace Tests\Feature;

use App\Actions\History\ManageHistoryPartitions;
use App\Actions\Syslog\StoreSyslogBatch;
use App\Events\SyslogReceived;
use App\Models\Agent;
use App\Models\Device;
use App\Models\SyslogSource;
use App\Models\User;
use App\Services\Syslog\SourceResolver;
use App\Services\Syslog\SyslogParser;
use App\Services\Syslog\SyslogReceiver;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SyslogTest extends TestCase
{
    use RefreshDatabase;

    private function receiver(int $maxRate = 2000): SyslogReceiver
    {
        return new SyslogReceiver(
            new SyslogParser,
            new SourceResolver,
            app(StoreSyslogBatch::class),
            ['host' => '0.0.0.0', 'port' => 5514, 'tcp' => true],
            $maxRate,
        );
    }

    public function test_receiver_matches_by_management_ip_and_keeps_unmatched_senders(): void
    {
        $dev = Device::factory()->create(['name' => 'core-1', 'mgmt_ip' => '10.0.0.1']);
        $r = $this->receiver();

        $r->accept('<30>system,info,account user admin logged in', '10.0.0.1');
        $r->accept('<11>Dec 10 12:00:00 stranger app: disk failing', '::ffff:192.0.2.50');
        $this->assertSame(2, $r->flush());

        $rows = DB::table('syslog_messages')->orderBy('id')->get();
        $this->assertSame($dev->id, (int) $rows[0]->device_id);
        $this->assertSame('system,info,account', $rows[0]->program);
        $this->assertSame(6, (int) $rows[0]->severity);
        $this->assertNull($rows[1]->device_id);
        $this->assertSame('192.0.2.50', $rows[1]->source_ip);

        $stranger = SyslogSource::where('source_ip', '192.0.2.50')->firstOrFail();
        $this->assertSame(1, $stranger->message_count);
        $this->assertSame('stranger', $stranger->last_hostname);
    }

    public function test_sender_counts_accumulate_across_batches(): void
    {
        $r = $this->receiver();
        $r->accept('<13>a: one', '192.0.2.1');
        $r->accept('<13>a: two', '192.0.2.1');
        $r->flush();
        $r->accept('<13>a: three', '192.0.2.1');
        $r->flush();

        $this->assertSame(3, SyslogSource::where('source_ip', '192.0.2.1')->value('message_count'));
    }

    public function test_unmatched_messages_can_be_dropped_but_the_sender_is_still_recorded(): void
    {
        config(['mymate.syslog.store_unmatched' => false]);
        $r = $this->receiver();
        $r->accept('<13>a: hello', '192.0.2.9');

        $this->assertSame(0, $r->flush());
        $this->assertSame(0, DB::table('syslog_messages')->count());
        $this->assertSame(1, SyslogSource::where('source_ip', '192.0.2.9')->value('message_count'));
    }

    public function test_an_ip_shared_by_two_devices_is_not_guessed(): void
    {
        // two sites behind two agents can share a management IP (GitHub #49)
        Device::factory()->create(['mgmt_ip' => '10.9.9.9']);
        Device::factory()->create(['mgmt_ip' => '10.9.9.9', 'agent_id' => Agent::factory()->create()->id]);
        $r = $this->receiver();
        $r->accept('<13>a: hi', '10.9.9.9');
        $r->flush();

        $this->assertNull(DB::table('syslog_messages')->value('device_id'));
    }

    public function test_rate_cap_drops_and_counts_the_excess(): void
    {
        $r = $this->receiver(maxRate: 3);
        $at = Carbon::parse('2026-12-10 10:00:00');
        $accepted = 0;
        for ($i = 0; $i < 5; $i++) {
            $accepted += (int) $r->accept("<13>a: {$i}", '192.0.2.1', $at);
        }
        // the next second starts a fresh allowance
        $accepted += (int) $r->accept('<13>a: next', '192.0.2.1', $at->copy()->addSecond());

        $this->assertSame(4, $accepted);
        $this->assertSame(2, $r->counters()['dropped']);
    }

    public function test_tick_broadcasts_ids_only_and_publishes_status(): void
    {
        Event::fake([SyslogReceived::class]);
        $r = $this->receiver();
        $r->accept('<13>a: secret text', '192.0.2.1');
        $r->tick(1000.0);

        Event::assertDispatched(SyslogReceived::class, function (SyslogReceived $e): bool {
            $payload = $e->broadcastWith();

            return $payload['count'] === 1 && $payload['latest_id'] > 0 && ! in_array('secret text', $payload, true);
        });
        $status = Cache::get(SyslogReceiver::STATUS_KEY);
        $this->assertSame(1, $status['received']);
        $this->assertSame(5514, $status['port']);
    }

    public function test_a_missing_day_partition_is_created_on_the_fly(): void
    {
        $day = now()->addDays(20)->startOfDay();
        $this->assertFalse(Schema::hasTable('syslog_messages_'.$day->format('Ymd')));

        $r = $this->receiver();
        $r->accept('<13>a: from the future', '192.0.2.1', $day->copy()->addHour());
        $this->assertSame(1, $r->flush());
        $this->assertTrue(Schema::hasTable('syslog_messages_'.$day->format('Ymd')));
    }

    public function test_partition_maintenance_uses_the_syslog_retention_setting(): void
    {
        app(Settings::class)->set('syslog.retention_days', 2);
        $old = now()->subDays(5)->startOfDay();
        $manager = app(ManageHistoryPartitions::class);
        $manager->ensure('syslog_messages', 'day', $old);
        $this->assertTrue(Schema::hasTable('syslog_messages_'.$old->format('Ymd')));

        $manager();

        $this->assertFalse(Schema::hasTable('syslog_messages_'.$old->format('Ymd')));
        $this->assertTrue(Schema::hasTable('syslog_messages_'.now()->format('Ymd')));
    }

    private function seedMessages(): Device
    {
        $dev = Device::factory()->create(['name' => 'edge-1', 'mgmt_ip' => '10.0.0.2']);
        $r = $this->receiver();
        $r->accept('<11>edge: interface ether1 link down', '10.0.0.2');       // err
        $r->accept('<14>edge: dhcp lease granted', '10.0.0.2');               // info
        $r->accept('<12>Dec 10 12:00:00 other ppp: 100% done_ok', '192.0.2.7'); // warning, unmatched
        $r->flush();

        return $dev;
    }

    public function test_index_lists_newest_first_with_filters(): void
    {
        $this->actingAs(User::factory()->create()); // a viewer can read
        $dev = $this->seedMessages();

        $this->getJson('/api/syslog')->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.source_ip', '192.0.2.7')
            ->assertJsonPath('data.2.device_name', 'edge-1');

        $this->getJson("/api/syslog?device_id={$dev->id}")->assertJsonCount(2, 'data');
        $this->getJson('/api/syslog?severity=4')->assertJsonCount(2, 'data');
        $this->getJson('/api/syslog?unmatched=1')->assertJsonCount(1, 'data');
        $this->getJson('/api/syslog?q=link down')->assertJsonCount(1, 'data');
        $this->getJson('/api/syslog?program=PP')->assertJsonCount(1, 'data');
        // LIKE wildcards in the search are literal
        $this->getJson('/api/syslog?q=100%25')->assertJsonCount(1, 'data');
        $this->getJson('/api/syslog?q=_')->assertJsonCount(1, 'data');
        $this->getJson('/api/syslog?range=1h')->assertJsonCount(3, 'data');
        $this->getJson('/api/syslog?severity=9')->assertStatus(422);
    }

    public function test_index_pages_older_and_fetches_newer(): void
    {
        $this->actingAsUser();
        $this->seedMessages();
        $ids = DB::table('syslog_messages')->orderBy('id')->pluck('id')->all();

        $first = $this->getJson('/api/syslog?limit=2')->assertJsonCount(2, 'data')->assertJsonPath('has_more', true);
        $this->assertSame($ids[2], $first->json('data.0.id'));

        $this->getJson('/api/syslog?limit=2&before_id='.$ids[1])
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[0])->assertJsonPath('has_more', false);

        $this->getJson('/api/syslog?after_id='.$ids[0])
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $ids[2]);
    }

    public function test_sources_show_how_each_sender_is_matched_and_an_admin_can_assign_one(): void
    {
        $admin = $this->actingAsUser();
        $dev = $this->seedMessages();
        $target = Device::factory()->create(['name' => 'nat-router', 'mgmt_ip' => '10.5.5.5']);
        $stranger = SyslogSource::where('source_ip', '192.0.2.7')->firstOrFail();

        $res = $this->getJson('/api/syslog/sources')->assertOk();
        $byIp = collect($res->json('data'))->keyBy('source_ip');
        $this->assertSame('management_ip', $byIp['10.0.0.2']['matched_by']);
        $this->assertSame($dev->id, $byIp['10.0.0.2']['device_id']);
        $this->assertNull($byIp['192.0.2.7']['matched_by']);

        $this->patchJson("/api/syslog/sources/{$stranger->id}", ['device_id' => $target->id])
            ->assertOk()
            ->assertJsonPath('matched_by', 'assigned')
            ->assertJsonPath('messages_moved', 1);
        $this->assertSame($target->id, (int) DB::table('syslog_messages')->where('source_ip', '192.0.2.7')->value('device_id'));
        $this->assertNotNull(Cache::get(SourceResolver::VERSION_KEY));

        // and clearing it puts the history back to unmatched
        $this->patchJson("/api/syslog/sources/{$stranger->id}", ['device_id' => null])
            ->assertOk()->assertJsonPath('matched_by', null);
        $this->assertNull(DB::table('syslog_messages')->where('source_ip', '192.0.2.7')->value('device_id'));

        $this->patchJson("/api/syslog/sources/{$stranger->id}", ['device_id' => 999999])->assertStatus(422);
        $this->patchJson("/api/syslog/sources/{$stranger->id}", [])->assertStatus(422);
        unset($admin);
    }

    public function test_an_assignment_beats_the_management_ip(): void
    {
        $owner = Device::factory()->create(['mgmt_ip' => '10.0.0.3']);
        $other = Device::factory()->create();
        SyslogSource::factory()->create(['source_ip' => '10.0.0.3', 'device_id' => $other->id]);

        $r = $this->receiver();
        $r->accept('<13>a: hi', '10.0.0.3');
        $r->flush();

        $this->assertSame($other->id, (int) DB::table('syslog_messages')->value('device_id'));
        unset($owner);
    }

    public function test_a_viewer_cannot_assign_and_a_restricted_operator_cannot_read(): void
    {
        $this->seedMessages();
        $source = SyslogSource::firstOrFail();

        $this->actingAs(User::factory()->create());
        $this->patchJson("/api/syslog/sources/{$source->id}", ['device_id' => null])->assertForbidden();

        $this->actingAs(User::factory()->create(['restricted' => true]));
        $this->getJson('/api/syslog')->assertForbidden();
        $this->getJson('/api/syslog/sources')->assertForbidden();
        $this->getJson('/api/syslog/status')->assertForbidden();
    }

    public function test_guests_are_refused(): void
    {
        $this->getJson('/api/syslog')->assertUnauthorized();
    }

    public function test_status_reports_a_live_receiver_and_a_stale_one(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/syslog/status')->assertOk()
            ->assertJsonPath('running', false)
            ->assertJsonPath('port', 5514)
            ->assertJsonPath('retention_days', 30);

        $r = $this->receiver();
        $r->accept('<13>a: hi', '192.0.2.1');
        $r->flush();
        $r->publishStatus();

        $this->getJson('/api/syslog/status')->assertOk()
            ->assertJsonPath('running', true)
            ->assertJsonPath('last_minute', 1)
            ->assertJsonPath('sources', 1)
            ->assertJsonPath('unmatched_sources', 1);

        $this->travel(2)->minutes();
        $this->getJson('/api/syslog/status')->assertJsonPath('running', false);
    }

    public function test_deleting_a_device_unassigns_its_senders(): void
    {
        $dev = Device::factory()->create();
        $source = SyslogSource::factory()->create(['device_id' => $dev->id]);
        $dev->delete();

        $this->assertNull($source->fresh()->device_id);
    }
}

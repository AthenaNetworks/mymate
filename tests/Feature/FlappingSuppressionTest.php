<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\History\ManageHistoryPartitions;
use App\Actions\Outages\RecordOutage;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Enums\TransportType;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertSuppression;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\User;
use App\Support\AlertSuppressionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Flapping devices put on the alert suppressed list by themselves. */
class FlappingSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private AlertPolicy $down;

    private AlertPolicy $health;

    private AlertTransport $ops;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->travelTo(now()->startOfDay()->addHours(10));
        $this->ops = $this->transport('ops');
        $this->down = $this->policy(AlertCondition::DeviceDown, [$this->ops]);
        $this->health = $this->policy(AlertCondition::ConnectionHealth, [$this->ops]);
        $this->device = Device::factory()->create([
            'name' => 'ISP', 'mgmt_ip' => '10.0.0.1', 'device_type' => DeviceType::Internet, 'status' => DeviceStatus::Up, 'monitored' => true,
        ]);
        app(AlertSuppressionSettings::class)->save(['flapping_enabled' => true]);
    }

    private function transport(string $name): AlertTransport
    {
        return AlertTransport::factory()->create(['type' => 'slack', 'config' => ['webhook_url' => "https://hooks.example.test/{$name}"]]);
    }

    /** @param  list<AlertTransport>  $transports */
    private function policy(AlertCondition $condition, array $transports, array $params = []): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create(['condition' => $condition, 'params' => $params]);
        $policy->transports()->attach(array_map(fn ($t) => $t->id, $transports));

        return $policy;
    }

    private function evaluate(): void
    {
        // The health check only judges devices with recent ping samples.
        app(ManageHistoryPartitions::class)->ensure('ping_samples', 'day', now());
        DB::table('ping_samples')->insert([
            'device_id' => $this->device->id, 'ts' => now()->subMinutes(2)->format('Y-m-d H:i:s'), 'rtt_ms' => 20, 'loss_pct' => 0, 'jitter_ms' => 1,
        ]);
        app(EvaluateAlerts::class)();
    }

    private function goes(DeviceStatus $status): void
    {
        $this->device->forceFill(['status' => $status, 'last_change' => now()])->save();
        $status === DeviceStatus::Down ? app(RecordOutage::class)->open($this->device) : app(RecordOutage::class)->close($this->device);
        $this->evaluate();
    }

    /** Down for a minute, then up for four. */
    private function drop(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->goes(DeviceStatus::Down);
            $this->travel(1)->minutes();
            $this->goes(DeviceStatus::Up);
            $this->travel(4)->minutes();
        }
    }

    /** @return list<string> texts sent to one webhook that contain $with, recoveries left out */
    private function sent(string $with, string $to = 'ops'): array
    {
        return Http::recorded(fn ($r) => str_ends_with($r->url(), "/{$to}"))
            ->map(fn (array $r) => (string) $r[0]['text'])->filter(fn (string $t) => str_contains($t, $with) && ! str_contains($t, 'Resolved'))->values()->all();
    }

    private function entry(): ?AlertSuppression
    {
        return AlertSuppression::query()->active()->first();
    }

    public function test_a_flapping_device_is_added_announced_once_and_its_later_drops_are_held(): void
    {
        $this->drop(3);

        $entry = $this->entry();
        $this->assertSame('flapping', $entry->source);
        $this->assertSame('Flapping: went down 3 times in 30 minutes', $entry->reason);
        $this->assertCount(3, $this->sent('Device ISP (10.0.0.1) is down')); // the third drop is what showed it's flapping
        $this->assertCount(1, $this->sent('repeat alerts are suppressed until there are no drops for 2 hours'));

        $this->drop(4);

        $this->assertCount(3, $this->sent('Device ISP (10.0.0.1) is down'));
        $this->assertCount(1, $this->sent('repeat alerts are suppressed'));
        $this->assertSame(4, $entry->events()->count());
        $this->assertSame(1, AlertSuppression::count());
    }

    public function test_it_is_off_until_switched_on(): void
    {
        DB::table('settings')->delete();
        $this->drop(5);

        $this->assertSame(0, AlertSuppression::count());
        $this->assertCount(5, $this->sent('Device ISP (10.0.0.1) is down'));
    }

    public function test_every_drop_renews_it_and_it_ends_after_a_quiet_spell(): void
    {
        $this->drop(3);
        $this->travel(100)->minutes();
        $this->drop(); // one drop is no flapping, but it isn't quiet either

        $this->travel(110)->minutes();
        $this->evaluate();
        $this->assertNotNull($this->entry());

        $this->travel(10)->minutes();
        $this->evaluate();
        $this->assertNull($this->entry());
        $this->assertSame('expired', AlertSuppression::sole()->end_reason);
        $this->assertCount(0, $this->sent('suppression ended')); // all is well, so nothing to say

        $this->drop();
        $this->assertCount(4, $this->sent('Device ISP (10.0.0.1) is down'));
    }

    public function test_an_outage_that_was_going_on_when_it_was_added_is_still_reported(): void
    {
        // The down policy waits two minutes, so this outage isn't sent before the device is added.
        $this->down->update(['params' => ['duration_minutes' => 2]]);
        $this->drop(2);
        $this->goes(DeviceStatus::Down);
        $this->assertNotNull($this->entry());

        $this->travel(14)->minutes();
        $this->evaluate();
        $this->assertCount(0, $this->sent('has been down for'));

        $this->travel(1)->minutes();
        $this->evaluate();
        $this->evaluate();
        $this->assertCount(1, $this->sent('has been down for 15 minutes'));
    }

    public function test_one_that_never_stops_is_reported_again_and_starts_over(): void
    {
        app(AlertSuppressionSettings::class)->save(['flapping_max_hours' => 1]);
        $this->drop(3);
        $first = $this->entry();

        $this->drop(12);

        $this->assertCount(1, $this->sent('has kept dropping for 1 hour'));
        $this->assertCount(3, $this->sent('Device ISP (10.0.0.1) is down'));
        $this->assertCount(1, $this->sent('repeat alerts are suppressed'));
        $this->assertCount(0, $this->sent('suppression ended'));
        $this->assertNotSame($first->id, $this->entry()->id);
        $this->assertSame([$this->health->id], $this->entry()->policy_ids);
    }

    public function test_an_email_notice_names_the_device_in_its_subject(): void
    {
        app(AlertSuppressionSettings::class)->save(['flapping_max_hours' => 1]);
        AlertTransport::query()->update(['type' => TransportType::Email]);
        foreach (AlertTransport::all() as $t) {
            $t->update(['config' => ['email' => 'ops@example.test']]);
        }

        $this->drop(15);

        $subjects = collect(Mail::mailer()->getSymfonyTransport()->messages())
            ->map(fn ($m) => (string) $m->getOriginalMessage()->getSubject())
            ->filter(fn (string $s) => str_starts_with($s, '🔕'))->values()->all();
        $this->assertSame([
            '🔕 ISP (10.0.0.1) keeps dropping, repeat alerts suppressed',
            '🔕 ISP (10.0.0.1) has kept dropping for 1 hour, alerts still suppressed',
        ], $subjects);
    }

    public function test_the_notice_goes_once_to_every_transport_of_the_policies_that_saw_it(): void
    {
        $noc = $this->transport('noc');
        $late = $this->transport('late');
        $trial = $this->transport('trial');
        $this->transport('unrelated');
        $this->policy(AlertCondition::ConnectionHealth, [$this->ops, $noc]);
        $this->policy(AlertCondition::ConnectionHealth, [$this->ops, $late], ['duration_minutes' => 12]);
        $this->policy(AlertCondition::ConnectionHealth, [$trial], ['shadow' => true]);

        $this->drop(3);
        foreach (['ops' => 1, 'noc' => 1, 'late' => 0, 'trial' => 0, 'unrelated' => 0] as $to => $n) {
            $this->assertCount($n, $this->sent('repeat alerts are suppressed', $to), $to);
        }

        // The policy that waits longer sees it too: only the people who don't know yet are told.
        $this->drop(3);
        $this->assertCount(1, $this->sent('repeat alerts are suppressed', 'late'));
        $this->assertCount(1, $this->sent('repeat alerts are suppressed', 'ops'));
    }

    public function test_services_that_track_incidents_dont_get_the_notice(): void
    {
        $this->health->transports()->attach([
            AlertTransport::factory()->create(['type' => 'webhook', 'config' => ['webhook_url' => 'https://hooks.example.test/program']])->id,
            AlertTransport::factory()->create(['type' => 'pagerduty', 'config' => ['pagerduty_key' => 'k']])->id,
        ]);
        $this->drop(3);

        $this->assertCount(1, $this->sent('repeat alerts are suppressed'));
        $this->assertCount(0, $this->sent('repeat alerts are suppressed', 'program'));
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), 'pagerduty') && str_contains($r['payload']['summary'], 'dropping'))); // the health alert
    }

    public function test_a_policy_on_trial_suppresses_nothing(): void
    {
        $this->health->update(['params' => ['shadow' => true]]);
        $this->drop(4);

        $this->assertSame(1, AlertEvent::shadowOnly()->count());
        $this->assertSame(0, AlertSuppression::count());
    }

    public function test_an_alert_already_open_for_latency_still_counts_when_the_device_starts_flapping(): void
    {
        AlertEvent::create([
            'alert_policy_id' => $this->health->id, 'dedupe_key' => "device:{$this->device->id}:health", 'status' => 'firing', 'message' => 'Slow',
            'cause' => 'path_change', 'evidence' => ['signals' => ['latency']], 'delivered' => true, 'breach_started_at' => now(), 'fired_at' => now(),
        ]);
        $this->health->update(['params' => ['duration_minutes' => 20]]); // so it doesn't clear at once
        $this->drop(3);

        $this->assertNotNull($this->entry());
        $this->assertCount(1, $this->sent('repeat alerts are suppressed'));
    }

    public function test_an_entry_made_by_an_admin_is_left_alone(): void
    {
        $entry = AlertSuppression::factory()->create(['device_id' => $this->device->id, 'expires_at' => now()->addDays(3)]);
        $this->drop(4);

        $this->assertSame(1, AlertSuppression::count());
        $this->assertSame('manual', $entry->refresh()->source);
        $this->assertEquals(now()->startOfDay()->addHours(10)->addDays(3), $entry->expires_at);
        $this->assertCount(0, $this->sent('repeat alerts are suppressed'));
    }

    public function test_taken_off_by_an_admin_it_stays_off_until_the_spell_is_over(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->drop(3);
        $this->postJson('/api/alert-suppressions/stop', ['ids' => [$this->entry()->id]])->assertOk();

        $this->drop(4);
        $this->assertNull($this->entry());
        $this->assertCount(7, $this->sent('Device ISP (10.0.0.1) is down'));

        $this->travel(3)->hours();
        $this->drop(3);
        $this->assertNotNull($this->entry());
    }

    public function test_changing_one_by_hand_makes_it_the_admins(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        $this->drop(3);
        $entry = $this->entry();

        $this->patchJson('/api/alert-suppressions', ['ids' => [$entry->id], 'minutes' => 60])->assertOk();
        $end = $entry->refresh()->expires_at;
        $this->assertSame(['manual', $admin->id], [$entry->source, $entry->created_by]);

        $this->drop(2);
        $this->assertEquals($end, $entry->refresh()->expires_at);
    }

    public function test_switching_it_off_ends_those_entries_and_only_those(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $manual = AlertSuppression::factory()->create(['expires_at' => now()->addDay()]);
        $this->drop(3);
        $entry = $this->entry()->where('source', 'flapping')->sole();
        $base = ['conditions' => ['device_down'], 'outage_minutes' => 15];

        $this->putJson('/api/alert-suppressions/settings', $base)->assertOk()->assertJsonPath('data.flapping_enabled', true);
        $this->assertNull($entry->refresh()->ended_at);
        $this->putJson('/api/alert-suppressions/settings', $base + ['flapping_quiet_minutes' => 5])->assertUnprocessable();

        $this->putJson('/api/alert-suppressions/settings', $base + ['flapping_enabled' => false])->assertOk();
        $this->assertSame('switched_off', $entry->refresh()->end_reason);
        $this->assertNull($manual->refresh()->ended_at);
    }

    public function test_the_summary_says_whether_it_is_on_and_can_work(): void
    {
        $this->actingAs(User::factory()->create());
        $is = fn (bool $enabled, bool $working) => $this->getJson('/api/alert-suppressions/summary')->assertOk()
            ->assertJsonPath('data.automatic', ['enabled' => $enabled, 'working' => $working, 'quiet_minutes' => 120]);

        $is(true, true);
        $this->drop(3);
        $is(true, true)->assertJsonPath('data.devices.0.source', 'flapping');

        $this->health->update(['params' => ['shadow' => true]]);
        $is(true, false);
        $this->health->update(['params' => [], 'enabled' => false]);
        $is(true, false);

        $this->health->update(['enabled' => true]);
        app(AlertSuppressionSettings::class)->save(['flapping_enabled' => false]);
        $is(false, false);
    }

    public function test_pausing_the_device_ends_it(): void
    {
        $this->drop(3);
        $this->device->update(['monitored' => false]);
        $this->evaluate();

        $this->assertSame('paused', AlertSuppression::sole()->end_reason);
    }
}

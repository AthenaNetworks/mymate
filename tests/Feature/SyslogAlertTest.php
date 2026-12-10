<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\History\ManageHistoryPartitions;
use App\Actions\Syslog\RecordSyslogHits;
use App\Actions\Syslog\StoreSyslogBatch;
use App\Enums\AlertCondition;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\MaintenanceWindow;
use App\Models\Map;
use App\Models\User;
use App\Services\Syslog\SourceResolver;
use App\Services\Syslog\SyslogParser;
use App\Services\Syslog\SyslogReceiver;
use App\Services\Syslog\SyslogRule;
use App\Services\Syslog\SyslogRuleMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Syslog alert rules (FR-42, Phase 61). */
class SyslogAlertTest extends TestCase
{
    use RefreshDatabase;

    private function receiver(): SyslogReceiver
    {
        return new SyslogReceiver(
            new SyslogParser,
            new SourceResolver,
            app(StoreSyslogBatch::class),
            ['host' => '0.0.0.0', 'port' => 5514, 'tcp' => true],
            2000,
            new SyslogRuleMatcher,
            app(RecordSyslogHits::class),
        );
    }

    /** @param  array<string, mixed>  $params */
    private function rule(array $params, ?array $scope = null, string $name = 'Login failures'): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create([
            'name' => $name,
            'condition' => AlertCondition::SyslogMatch,
            'params' => $params,
            'scope' => $scope,
        ]);
        $policy->transports()->attach(AlertTransport::factory()->create());

        return $policy;
    }

    private function evaluate(): void
    {
        app(EvaluateAlerts::class)();
    }

    public function test_a_matching_message_fires_one_alert_through_the_policy_transports(): void
    {
        Http::fake();
        $dev = Device::factory()->create(['name' => 'core-1', 'mgmt_ip' => '10.0.0.1']);
        $policy = $this->rule(['pattern' => 'login failure']);
        $r = $this->receiver();

        $r->accept('<28>system,error,critical login failure for user admin from 192.0.2.9 via ssh', '10.0.0.1');
        $r->accept('<30>system,info dhcp lease assigned', '10.0.0.1');
        $r->flush();
        $this->evaluate();

        $event = AlertEvent::where('alert_policy_id', $policy->id)->sole();
        $this->assertSame('firing', $event->status);
        $this->assertSame("device:{$dev->id}:syslog", $event->dedupe_key);
        $this->assertStringContainsString('core-1 (10.0.0.1)', $event->message);
        $this->assertStringContainsString('login failure for user admin', $event->message);
        Http::assertSentCount(1);
    }

    public function test_a_storm_of_matches_is_one_alert_with_a_count(): void
    {
        Http::fake();
        Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $policy = $this->rule(['pattern' => 'login failure']);
        $r = $this->receiver();

        for ($i = 0; $i < 3; $i++) {
            for ($j = 0; $j < 50; $j++) {
                $r->accept('<28>system,error login failure for user admin from 192.0.2.9 via ssh', '10.0.0.1');
            }
            $r->flush();
            $this->evaluate();
        }

        $this->assertSame(1, AlertEvent::where('alert_policy_id', $policy->id)->count());
        $this->assertSame(150, (int) DB::table('syslog_alert_hits')->value('match_count'));
        Http::assertSentCount(1);
    }

    public function test_min_count_waits_for_enough_matches_in_the_burst(): void
    {
        Http::fake();
        Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $policy = $this->rule(['pattern' => 'login failure', 'min_count' => 5]);
        $r = $this->receiver();

        for ($i = 0; $i < 4; $i++) {
            $r->accept('<28>login failure for user admin', '10.0.0.1');
        }
        $r->flush();
        $this->evaluate();
        $this->assertSame(0, AlertEvent::count());

        $r->accept('<28>login failure for user admin', '10.0.0.1');
        $r->flush();
        $this->evaluate();
        $event = AlertEvent::where('alert_policy_id', $policy->id)->sole();
        $this->assertStringContainsString('(5 matching messages)', $event->message);
    }

    public function test_the_alert_resolves_quietly_after_the_quiet_period_and_a_new_burst_starts_fresh(): void
    {
        Http::fake();
        Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $policy = $this->rule(['pattern' => 'login failure', 'min_count' => 2, 'quiet_minutes' => 5]);
        $r = $this->receiver();

        $r->accept('<28>login failure', '10.0.0.1');
        $r->accept('<28>login failure', '10.0.0.1');
        $r->flush();
        $this->evaluate();
        Http::assertSentCount(1);

        $this->travel(6)->minutes();
        $this->evaluate();
        $this->assertSame('resolved', AlertEvent::sole()->status);
        Http::assertSentCount(1); // no recovery notice by default for a syslog rule

        // One match after the gap is a new burst of 1: below min_count, so nothing fires.
        $r->accept('<28>login failure', '10.0.0.1', now());
        $r->flush();
        $this->assertSame(1, (int) DB::table('syslog_alert_hits')->value('match_count'));
        $this->evaluate();
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());

        // A second one completes it and fires a fresh alert.
        $r->accept('<28>login failure', '10.0.0.1', now());
        $r->flush();
        $this->evaluate();
        $this->assertSame(1, AlertEvent::where('alert_policy_id', $policy->id)->where('status', 'firing')->count());
        Http::assertSentCount(2);
    }

    public function test_recovery_notice_when_asked_for(): void
    {
        Http::fake();
        Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $this->rule(['pattern' => 'ospf', 'notify_recovery' => true, 'quiet_minutes' => 1]);
        $r = $this->receiver();
        $r->accept('<28>route,ospf,error OSPF neighbor 10.1.1.2 state change to Down', '10.0.0.1');
        $r->flush();
        $this->evaluate();
        $this->travel(2)->minutes();
        $this->evaluate();

        Http::assertSentCount(2);
    }

    public function test_severity_program_and_regex_filters(): void
    {
        $msg = fn (int $sev, ?string $program, string $text) => [
            'received_at' => now(), 'source_ip' => '10.0.0.1', 'device_id' => 1,
            'severity' => $sev, 'program' => $program, 'message' => $text,
        ];

        $warn = SyslogRule::fromParams(1, ['pattern' => 'link', 'severity' => 4]);
        $this->assertTrue($warn->matches($msg(3, null, 'ether1 link down')));   // error is worse than warning
        $this->assertTrue($warn->matches($msg(4, null, 'ether1 LINK down')));   // case-insensitive
        $this->assertFalse($warn->matches($msg(6, null, 'ether1 link down')));  // info isn't

        $prog = SyslogRule::fromParams(1, ['pattern' => 'failure', 'program' => 'account']);
        $this->assertTrue($prog->matches($msg(4, 'system,error,account', 'login failure')));
        $this->assertFalse($prog->matches($msg(4, 'system,error', 'login failure')));
        $this->assertFalse($prog->matches($msg(4, null, 'login failure')));

        $re = SyslogRule::fromParams(1, ['pattern' => '(ospf|bgp).*(down|lost)', 'match' => 'regex']);
        $this->assertTrue($re->matches($msg(4, null, 'BGP session to 192.0.2.1 lost')));
        $this->assertFalse($re->matches($msg(4, null, 'BGP session established')));

        // A literal ~ (the delimiter) in the pattern still works, escaped or not.
        $this->assertTrue(SyslogRule::fromParams(1, ['pattern' => 'a~b', 'match' => 'regex'])->matches($msg(4, null, 'xa~by')));
        $this->assertTrue(SyslogRule::fromParams(1, ['pattern' => 'a\~b', 'match' => 'regex'])->matches($msg(4, null, 'xa~by')));

        $this->assertNull(SyslogRule::fromParams(1, ['pattern' => '(unclosed', 'match' => 'regex']));
        $this->assertNull(SyslogRule::fromParams(1, ['pattern' => '   ']));
    }

    public function test_a_catastrophic_regex_gives_up_instead_of_hanging_the_receiver(): void
    {
        $matcher = new SyslogRuleMatcher;
        $matcher->setRules([SyslogRule::fromParams(1, ['pattern' => '(a+)+$', 'match' => 'regex'])]);
        $line = str_repeat('a', 5000).'!';

        $start = microtime(true);
        $hits = $matcher->match([[
            'received_at' => now(), 'source_ip' => '10.0.0.1', 'device_id' => null,
            'severity' => 3, 'program' => null, 'message' => $line,
        ]]);

        $this->assertSame([], $hits);
        $this->assertLessThan(2.0, microtime(true) - $start);
        $this->assertNotSame((string) SyslogRuleMatcher::BACKTRACK_LIMIT, ini_get('pcre.backtrack_limit')); // restored
    }

    public function test_scope_limits_devices_and_unmatched_senders_only_reach_fleet_wide_rules(): void
    {
        Http::fake();
        $map = Map::factory()->create();
        $inMap = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $outside = Device::factory()->create(['mgmt_ip' => '10.0.0.2']);
        DeviceMapPosition::create(['map_id' => $map->id, 'device_id' => $inMap->id, 'x' => 0, 'y' => 0]);

        $scoped = $this->rule(['pattern' => 'failure'], ['type' => 'map', 'map_id' => $map->id], 'Map rule');
        $fleet = $this->rule(['pattern' => 'failure'], null, 'Fleet rule');
        $r = $this->receiver();
        foreach (['10.0.0.1', '10.0.0.2', '192.0.2.77'] as $ip) {
            $r->accept('<28>login failure', $ip);
        }
        $r->flush();
        $this->evaluate();

        $this->assertEqualsCanonicalizing(
            ["device:{$inMap->id}:syslog"],
            AlertEvent::where('alert_policy_id', $scoped->id)->pluck('dedupe_key')->all(),
        );
        // The fleet-wide rule isn't silenced for the map's device by the map-scoped one: rules
        // with different patterns are different alerts, so neither takes devices over.
        $this->assertEqualsCanonicalizing(
            ["device:{$inMap->id}:syslog", "device:{$outside->id}:syslog", 'syslog-sender:192.0.2.77'],
            AlertEvent::where('alert_policy_id', $fleet->id)->pluck('dedupe_key')->all(),
        );
        $this->assertStringContainsString('unmatched sender 192.0.2.77',
            AlertEvent::where('dedupe_key', 'syslog-sender:192.0.2.77')->value('message'));
    }

    public function test_maintenance_window_holds_device_alerts(): void
    {
        Http::fake();
        $dev = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $this->rule(['pattern' => 'failure']);
        MaintenanceWindow::create([
            'name' => 'Work', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'enabled' => true,
            'scope' => ['type' => 'devices', 'device_ids' => [$dev->id]],
        ]);
        $r = $this->receiver();
        $r->accept('<28>login failure', '10.0.0.1');
        $r->flush();
        $this->evaluate();

        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();
    }

    public function test_disabled_rules_and_store_unmatched_off_are_respected(): void
    {
        $this->rule(['pattern' => 'failure'])->update(['enabled' => false]);
        $r = $this->receiver();
        $r->accept('<28>login failure', '192.0.2.1');
        $r->flush();
        $this->assertSame(0, DB::table('syslog_alert_hits')->count());

        AlertPolicy::query()->update(['enabled' => true]);
        config(['mymate.syslog.store_unmatched' => false]);
        $r = $this->receiver(); // loads rules on start
        $r->accept('<28>login failure', '192.0.2.1');
        $r->flush();
        $this->assertSame(0, DB::table('syslog_alert_hits')->count());
    }

    public function test_the_receiver_picks_up_a_new_rule_on_its_ten_second_tick(): void
    {
        Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $r = $this->receiver();
        $this->rule(['pattern' => 'failure']);

        $r->accept('<28>login failure', '10.0.0.1');
        $r->flush();
        $this->assertSame(0, DB::table('syslog_alert_hits')->count()); // not loaded yet

        $r->tick(microtime(true) + 11);
        $r->accept('<28>login failure', '10.0.0.1');
        $r->flush();
        $this->assertSame(1, DB::table('syslog_alert_hits')->count());
    }

    public function test_a_deleted_policy_or_failing_match_never_breaks_receiving(): void
    {
        Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $policy = $this->rule(['pattern' => 'failure']);
        $r = $this->receiver();
        $policy->delete(); // the receiver still holds the rule until its next reload

        $r->accept('<28>login failure', '10.0.0.1');
        $this->assertSame(1, $r->flush());
        $this->assertSame(1, DB::table('syslog_messages')->count());
        $this->assertSame(0, DB::table('syslog_alert_hits')->count());
    }

    public function test_old_hit_rows_are_pruned_with_partition_maintenance(): void
    {
        $policy = $this->rule(['pattern' => 'x']);
        foreach ([8, 1] as $days) {
            DB::table('syslog_alert_hits')->insert([
                'alert_policy_id' => $policy->id, 'subject_key' => "sender:192.0.2.{$days}", 'source_ip' => "192.0.2.{$days}",
                'first_match_at' => now()->subDays($days), 'last_match_at' => now()->subDays($days),
                'match_count' => 1, 'last_message' => 'x', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        app(ManageHistoryPartitions::class)();

        $this->assertSame(['sender:192.0.2.1'], DB::table('syslog_alert_hits')->pluck('subject_key')->all());
    }

    public function test_policy_api_validates_syslog_rules(): void
    {
        $this->actingAsUser();
        $base = ['name' => 'Syslog', 'condition' => 'syslog_match'];

        $this->postJson('/api/alert-policies', $base + ['params' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('params.pattern');
        $this->postJson('/api/alert-policies', $base + ['params' => ['pattern' => '(oops', 'match' => 'regex']])
            ->assertUnprocessable()->assertJsonValidationErrors('params.pattern');
        $this->postJson('/api/alert-policies', $base + ['params' => ['pattern' => 'x', 'severity' => 9, 'min_count' => 0, 'quiet_minutes' => 0]])
            ->assertUnprocessable()->assertJsonValidationErrors(['params.severity', 'params.min_count', 'params.quiet_minutes']);

        $this->postJson('/api/alert-policies', $base + ['params' => [
            'pattern' => '(ospf|bgp).*down', 'match' => 'regex', 'severity' => 4, 'program' => 'route', 'min_count' => 2, 'quiet_minutes' => 15,
        ]])->assertCreated();
        $saved = AlertPolicy::where('condition', 'syslog_match')->sole();
        $this->assertSame('(ospf|bgp).*down', $saved->params['pattern']);
        $this->assertSame(15, $saved->params['quiet_minutes']);

        // Other conditions don't need a pattern.
        $this->postJson('/api/alert-policies', ['name' => 'Down', 'condition' => 'device_down'])->assertCreated();
    }

    public function test_test_pattern_reports_matches_in_recent_messages(): void
    {
        $dev = Device::factory()->create(['name' => 'core-1', 'mgmt_ip' => '10.0.0.1']);
        $r = $this->receiver();
        foreach (range(1, 7) as $i) {
            $r->accept("<28>system,error,account login failure for user u{$i}", '10.0.0.1');
        }
        $r->accept('<30>system,info,account user admin logged in', '10.0.0.1');
        $r->flush();

        $this->actingAsUser();
        $res = $this->postJson('/api/syslog/rule-test', ['pattern' => 'login fail', 'program' => 'account'])->assertOk();
        $this->assertSame(8, $res->json('data.scanned'));
        $this->assertSame(7, $res->json('data.matched'));
        $this->assertCount(5, $res->json('data.examples'));
        $this->assertSame('login failure for user u7', $res->json('data.examples.0.message'));
        $this->assertSame('core-1', $res->json('data.examples.0.device_name'));

        $this->postJson('/api/syslog/rule-test', ['pattern' => '[', 'match' => 'regex'])->assertUnprocessable();
        $this->postJson('/api/syslog/rule-test', [])->assertUnprocessable();

        // Admin-only like editing a policy; restricted operators don't get syslog at all.
        $this->actingAs(User::factory()->create());
        $this->postJson('/api/syslog/rule-test', ['pattern' => 'x'])->assertForbidden();
    }

    public function test_condition_label(): void
    {
        $this->assertSame('Syslog message matches', AlertCondition::SyslogMatch->label());
    }
}

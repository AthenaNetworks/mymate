<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\Alerts\Messages\AlertMessages;
use App\Actions\Alerts\Messages\RecoveryProgress;
use App\Enums\AlertCondition;
use App\Enums\DeviceType;
use App\Enums\MessageFormat;
use App\Jobs\DeliverAlertEmailJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Link;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\SimulatesOutages;
use Tests\TestCase;

/**
 * One message speaks for the top device: its recovery counts the devices behind it, and updates
 * follow as the rest come back. Teams stands for the transports that get updates (its text is the
 * subject every formatted message has), Slack for those that don't.
 */
class RecoveryUpdatesTest extends TestCase
{
    use RefreshDatabase;
    use SimulatesOutages;

    private Device $router;

    /** @var array<int, Device> two switches behind the router */
    private array $sw = [];

    /** @var array<int, Device> 1 and 2 behind the first switch, 3 and 4 behind the second */
    private array $ap = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->startClock();
        $this->router = $this->device('RTR', null, DeviceType::Router);
        foreach ([1, 2] as $i) {
            $this->sw[$i] = $this->device("SW-{$i}", $this->router);
        }
        foreach ([1, 2, 3, 4] as $i) {
            $this->ap[$i] = $this->device("AP-{$i}", $this->sw[$i <= 2 ? 1 : 2]);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|null  $scope
     */
    private function policy(array $params = [], ?array $scope = null): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create([
            'condition' => AlertCondition::DeviceDown, 'params' => $params + ['duration_minutes' => 1, 'recovery_updates' => true], 'scope' => $scope,
        ]);
        $policy->transports()->attach([
            AlertTransport::factory()->create(['type' => 'teams', 'config' => ['webhook_url' => 'https://teams.example.test/t']])->id,
            AlertTransport::factory()->create(['type' => 'slack', 'config' => ['webhook_url' => 'https://slack.example.test/s']])->id,
        ]);

        return $policy;
    }

    private function everything(): array
    {
        return [$this->router, ...$this->sw, ...$this->ap];
    }

    /** @return list<string> "[LABEL] [+n/m] NAME" of each message to Teams, in order */
    private function messages(): array
    {
        return collect($this->textsTo('teams'))->map(function (string $t): string {
            $this->assertSame(1, preg_match('/^(?:⚠️ )?((?:\S+ )?\[[A-Z ]+\](?: \[\+[\d\/]+\])?) (\S+)/u', $t, $m), $t);

            return "{$m[1]} {$m[2]}";
        })->all();
    }

    /** @return list<string> */
    private function textsTo(string $host): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => str_contains($r->url(), "{$host}.example.test"))
            ->map(fn ($r) => (string) $r['text'])->values()->all();
    }

    public function test_a_power_loss_sends_updates_until_everything_is_back(): void
    {
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(1200);
        $this->up($this->router);
        $this->runUntil(1300);
        $this->up(...$this->sw);
        $this->runUntil(1420);
        $this->up(...$this->ap);
        $this->runUntil(3000);

        $this->assertSame(['[DOWN] [+6] RTR', '🔄 [UP] [+0/6] RTR', '🔄 [UP] [+2/6] RTR', '✅ [UP] [+4/4] RTR'], $this->messages());
        // A program or a text message gets one DOWN and one recovery.
        $this->assertCount(2, $this->textsTo('slack'));
        $this->assertStringStartsWith('✅ RTR', $this->textsTo('slack')[1]);
        $this->assertStringContainsString('is back up (down ', $this->textsTo('slack')[1]);
        $this->assertNull($this->eventFor($this->router)->recovery_waiting);
    }

    public function test_an_internet_loss_is_two_messages_even_when_the_policy_notifies_at_once(): void
    {
        $this->policy(['duration_minutes' => 0]);
        $this->down($this->router);
        $this->runUntil(12);
        $this->down(...$this->sw, ...$this->ap);
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(624); // the others answer a sweep or two later
        $this->up(...$this->sw, ...$this->ap);
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] [+6] RTR', '✅ [UP] [+6/6] RTR'], $this->messages());
    }

    public function test_a_switch_as_the_top_device_works_the_same(): void
    {
        $this->policy();
        $this->down($this->sw[1], $this->ap[1], $this->ap[2]);
        $this->runUntil(300);
        $this->up($this->sw[1]);
        $this->runUntil(420);
        $this->up($this->ap[1]);
        $this->runUntil(520);
        $this->up($this->ap[2]);
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] [+2] SW-1', '🔄 [UP] [+0/2] SW-1', '🔄 [UP] [+1/2] SW-1', '✅ [UP] [+1/1] SW-1'], $this->messages());
    }

    public function test_updates_come_at_most_once_a_minute(): void
    {
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(672); // its recovery has gone out
        foreach ([...$this->sw, ...$this->ap] as $i => $d) {
            $this->up($d);
            $this->runUntil(684 + 12 * $i);
        }
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] [+6] RTR', '🔄 [UP] [+0/6] RTR', '🔄 [UP] [+5/6] RTR', '✅ [UP] [+1/1] RTR'], $this->messages());
    }

    public function test_a_device_that_stays_down_is_still_down_and_its_recovery_ends_the_outage(): void
    {
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router, ...$this->sw);
        $this->runUntil(720);
        $this->up($this->ap[1], $this->ap[2], $this->ap[3]);
        $this->runUntil(1500);
        $this->up($this->ap[4]);
        $this->runUntil(2400);

        $this->assertSame([
            '[DOWN] [+6] RTR', '🔄 [UP] [+2/6] RTR', '🔄 [UP] [+3/4] RTR', '[STILL DOWN] AP-4', '✅ [UP] AP-4',
        ], $this->messages());
        $this->assertNull($this->eventFor($this->router)->recovery_waiting);
    }

    public function test_an_update_names_a_device_alerting_separately_once_then_leaves_it_out(): void
    {
        $policy = $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router, $this->sw[1], ...$this->ap); // SW-2 stays down; AP-1 and AP-2 wait for more below
        $this->down($this->ap[3], $this->ap[4]);
        $this->runUntil(1000);

        // SW-2 took the two behind it along: nothing is left for the router's updates.
        $this->assertSame(['[DOWN] [+6] RTR', '🔄 [UP] [+3/6] RTR', '[STILL DOWN] [+2] SW-2'], $this->messages());
        $this->up($this->sw[2]);
        $this->runUntil(1100);
        $this->up($this->ap[3], $this->ap[4]);
        $this->runUntil(1500);
        $this->assertSame(['🔄 [UP] [+0/2] SW-2', '✅ [UP] [+2/2] SW-2'], array_slice($this->messages(), 3));
        $this->assertSame($policy->id, $this->eventFor($this->sw[2])->alert_policy_id);
    }

    public function test_an_update_after_a_handover_isnt_resolved_while_that_device_is_down(): void
    {
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router, $this->sw[1], $this->ap[1], $this->ap[2]);
        $this->runUntil(800);
        $this->up($this->sw[2]); // its access points' wait starts now, 200 s after SW-1's would have
        $this->runUntil(860);
        $this->up($this->ap[3]);
        $this->runUntil(900);
        $this->down($this->ap[3]);  // so its clock is a new outage's, and AP-4's runs out at 1100
        $this->runUntil(1112);
        $messages = $this->messages();
        $this->assertContains('[STILL DOWN] AP-4', $messages);
        $this->assertNotContains('✅ [UP] [+1/1] RTR', $messages);
        $this->up($this->ap[4]);
        $this->runUntil(1400);
        $this->assertSame('✅ [UP] AP-4', collect($this->messages())->last(fn ($m) => str_contains($m, 'AP-4')));
        $this->assertSame([], array_values(array_filter(array_slice($this->messages(), count($messages)), fn ($m) => str_contains($m, 'RTR'))));
    }

    public function test_a_handed_over_device_stays_in_the_next_count_as_still_down(): void
    {
        $this->policy(['use_links' => true]);
        // A second access switch chain that takes longer to return than AP-1's wait lasts.
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router, $this->sw[1], $this->ap[2]);
        $this->runUntil(840);
        $this->up($this->sw[2]);              // AP-3 and AP-4 may boot until 1140
        $this->runUntil(924);                 // AP-1 has alerted by now
        $this->up($this->ap[3], $this->ap[4]);
        $this->runUntil(1400);

        $this->assertSame([
            '[DOWN] [+6] RTR', '🔄 [UP] [+2/6] RTR', '🔄 [UP] [+1/4] RTR', '[STILL DOWN] AP-1', '🔄 [UP] [+2/3] RTR',
        ], $this->messages());
        $this->assertNull($this->eventFor($this->router)->recovery_waiting);
    }

    public static function switchReturns(): array
    {
        return ['with the router' => [600, 600], 'just before it' => [580, 600], 'just after it' => [640, 600]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('switchReturns')]
    public function test_a_switch_that_went_down_first_is_reported_by_its_router(int $switchAt, int $routerAt): void
    {
        $this->policy();
        $this->down($this->sw[1], $this->ap[1], $this->ap[2]);
        $this->runUntil(240);
        $this->down($this->router, $this->sw[2], $this->ap[3], $this->ap[4]);
        $back = [[$switchAt, [$this->sw[1], $this->ap[1], $this->ap[2]]], [$routerAt, [$this->router, $this->sw[2], $this->ap[3], $this->ap[4]]]];
        usort($back, fn ($a, $b) => $a[0] <=> $b[0]);
        foreach ($back as [$at, $devices]) {
            $this->runUntil($at);
            $this->up(...$devices);
        }
        $this->runUntil(1500);

        $this->assertSame(['[DOWN] [+2] SW-1', '[DOWN] [+6] RTR', '✅ [UP] [+6/6] RTR'], $this->messages());
        // Slack can't tell which devices came back, so the switch's own recovery still goes there.
        $this->assertCount(4, $this->textsTo('slack'));
        $this->assertSame(0, AlertEvent::whereIn('status', ['firing', 'resolving'])->count());
    }

    public function test_a_switch_that_went_down_first_and_returns_later_is_in_the_next_update(): void
    {
        $this->policy();
        $this->down($this->sw[1], $this->ap[1], $this->ap[2]);
        $this->runUntil(240);
        $this->down($this->router, $this->sw[2], $this->ap[3], $this->ap[4]);
        $this->runUntil(600);
        $this->up($this->router, $this->sw[2], $this->ap[3], $this->ap[4]);
        $this->runUntil(1800); // its alert was open already, so no STILL DOWN
        $this->up($this->sw[1], $this->ap[1], $this->ap[2]);
        $this->runUntil(2400);

        $this->assertSame(['[DOWN] [+2] SW-1', '[DOWN] [+6] RTR', '🔄 [UP] [+3/6] RTR', '✅ [UP] [+3/3] RTR'], $this->messages());
        $this->assertCount(4, $this->textsTo('slack'));
    }

    public function test_each_level_going_down_in_turn_still_ends_in_one_recovery(): void
    {
        $this->policy();
        $this->down($this->ap[1]);
        $this->runUntil(120);
        $this->down($this->sw[1], $this->ap[2]);
        $this->runUntil(240);
        $this->down($this->router, $this->sw[2], $this->ap[3], $this->ap[4]);
        $this->runUntil(600);
        $this->up(...$this->everything());
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] AP-1', '[DOWN] [+2] SW-1', '[DOWN] [+6] RTR', '✅ [UP] [+6/6] RTR'], $this->messages());
    }

    public function test_a_switch_reported_back_that_drops_again_is_a_new_alert(): void
    {
        $this->policy();
        $this->down($this->sw[1]);
        $this->runUntil(240);
        $this->down($this->router);
        $this->runUntil(600);
        $this->up($this->router, $this->sw[1]);
        $this->runUntil(684);
        $this->down($this->sw[1]);
        $this->runUntil(900);

        $this->assertSame('[DOWN] [+2] SW-1', collect($this->messages())->last());
        $this->assertCount(4, $this->messages());
    }

    public function test_with_updates_off_there_is_one_recovery_and_it_says_resolved(): void
    {
        $this->policy(['recovery_updates' => false]);
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->up(...$this->sw);
        $this->runUntil(800);
        $this->up(...$this->ap);
        $this->runUntil(1500);

        $this->assertSame(['[DOWN] [+6] RTR', '✅ [UP] [+0/6] RTR'], $this->messages());
    }

    public function test_with_updates_off_a_switch_that_went_down_first_and_returns_later_reports_itself(): void
    {
        $this->policy(['recovery_updates' => false]);
        $this->down($this->sw[1]);
        $this->runUntil(240);
        $this->down($this->router);
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(900);
        $this->up($this->sw[1]);
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] [+2] SW-1', '[DOWN] [+6] RTR', '✅ [UP] [+5/6] RTR', '✅ [UP] [+2/2] SW-1'], $this->messages());
    }

    public function test_the_router_dropping_again_starts_over(): void
    {
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->down($this->router);
        $this->runUntil(1000);
        $this->up(...$this->everything());
        $this->runUntil(1600);

        $this->assertSame(['[DOWN] [+6] RTR', '🔄 [UP] [+0/6] RTR', '[DOWN] [+6] RTR', '✅ [UP] [+6/6] RTR'], $this->messages());
        $this->assertSame(0, AlertEvent::whereNotNull('recovery_waiting')->count());
    }

    public function test_a_blip_of_the_router_doesnt_end_the_updates(): void
    {
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->down($this->router);
        $this->runUntil(724);
        $this->up($this->router, ...$this->sw, ...$this->ap);
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] [+6] RTR', '🔄 [UP] [+0/6] RTR', '✅ [UP] [+6/6] RTR'], $this->messages());
    }

    public function test_something_above_going_down_takes_over(): void
    {
        $isp = $this->device('ISP', null, DeviceType::Internet);
        $this->router->update(['parent_device_id' => $isp->id]);
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->down($isp, $this->router);
        $this->runUntil(1000);
        $this->up($isp, ...$this->everything());
        $this->runUntil(1600);

        $this->assertSame(['[DOWN] [+6] RTR', '🔄 [UP] [+0/6] RTR', '[DOWN] [+7] ISP', '✅ [UP] [+7/7] ISP'], $this->messages());
    }

    public function test_only_devices_the_policy_covers_are_counted_and_waited_for(): void
    {
        $printer = $this->device('PRN', $this->sw[1]);
        $this->policy([], ['type' => 'devices', 'device_ids' => array_map(fn (Device $d) => $d->id, $this->everything())]);
        $this->down($printer, ...$this->everything());
        $this->runUntil(600);
        $this->up(...$this->everything()); // the printer never returns
        $this->runUntil(1500);

        $this->assertSame(['[DOWN] [+6] RTR', '✅ [UP] [+6/6] RTR'], $this->messages());
    }

    public function test_a_dependent_paused_during_the_updates_isnt_waited_for(): void
    {
        $this->policy();
        $this->down($this->router, $this->sw[1], $this->sw[2]);
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->sw[1]->update(['monitored' => false]);
        $this->up($this->sw[2]);
        $this->runUntil(800);

        $this->assertSame('✅ [UP] [+1/1] RTR', collect($this->messages())->last());
    }

    public function test_a_switch_reports_itself_when_its_router_is_paused_during_the_updates(): void
    {
        $this->policy();
        $this->down($this->sw[1]);
        $this->runUntil(240);
        $this->down($this->router);
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->router->update(['monitored' => false]);
        $this->runUntil(760);
        $this->up($this->sw[1]);
        $this->runUntil(1000);

        $this->assertSame('✅ [UP] [+2/2] SW-1', collect($this->messages())->last());
        $this->assertSame(0, AlertEvent::whereNotNull('recovery_waiting')->count());
    }

    public function test_a_device_behind_two_upstreams_is_reported_by_the_first_one_back(): void
    {
        [$a, $b] = [$this->device('ISP-A', null, DeviceType::Internet), $this->device('ISP-B', null, DeviceType::Internet)];
        $edge = $this->device('EDGE', null, DeviceType::Switch);
        Link::create(['a_device_id' => $a->id, 'b_device_id' => $edge->id]);
        Link::create(['a_device_id' => $b->id, 'b_device_id' => $edge->id]);
        $this->policy(['use_links' => true]);

        $this->down($a, $b, $edge);
        $this->runUntil(600);
        $this->up($a, $edge);
        $this->runUntil(900);
        $this->up($b);
        $this->runUntil(1200);

        $this->assertSame(['✅ [UP] [+1/1] ISP-A', '✅ [UP] ISP-B'], array_slice($this->messages(), -2));
    }

    public function test_no_recovery_messages_at_all_when_the_policy_sends_none(): void
    {
        $this->policy(['notify_recovery' => false]);
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->up(...$this->sw, ...$this->ap);
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] [+6] RTR'], $this->messages());
        $this->assertSame(0, AlertEvent::whereNotNull('recovery_waiting')->count());
    }

    public function test_an_alert_open_from_before_the_upgrade_counts_what_is_behind_it_now(): void
    {
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        AlertEvent::query()->update(['dependents' => null]);
        $this->up($this->router, ...$this->sw);
        $this->runUntil(700);

        $this->assertSame('🔄 [UP] [+2/6] RTR', collect($this->messages())->last());
    }

    public function test_switching_updates_off_stops_them(): void
    {
        $policy = $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $policy->update(['params' => ['duration_minutes' => 1]]);
        $this->up(...$this->sw, ...$this->ap);
        $this->runUntil(1200);

        $this->assertCount(2, $this->messages());
        $this->assertSame(0, AlertEvent::whereNotNull('recovery_waiting')->count());
    }

    public function test_a_queued_update_says_what_was_true_when_it_was_decided(): void
    {
        $policy = $this->policy();
        $email = AlertTransport::factory()->create(['type' => 'email', 'format' => 'rich', 'config' => ['email' => 'noc@example.test']]);
        $short = AlertTransport::factory()->create(['type' => 'email', 'format' => 'short', 'config' => ['email' => '5551234@sms.example.test']]);
        $policy->transports()->attach([$email->id, $short->id]);
        Queue::fake();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->up(...$this->sw);
        $this->runUntil(800);

        $jobs = fn (AlertTransport $t) => Queue::pushed(DeliverAlertEmailJob::class, fn ($j) => $j->recovery && $j->transportId === $t->id)->values();
        $this->assertCount(2, $jobs($email));
        $this->assertCount(1, $jobs($short)); // a text message only once
        $this->assertSame('RESOLVED', $jobs($short)[0]->progress->label());

        // Written after everything else has returned too.
        $this->up(...$this->ap);
        $job = unserialize(serialize($jobs($email)[1]));
        $messages = app(AlertMessages::class);
        $event = $this->eventFor($this->router);
        $content = $messages->email($email, $messages->context($policy, $event, true, $job->progress), true);

        $this->assertSame('🔄 [UP] [+2/6] RTR ('.$this->router->mgmt_ip.'), 10 min - 2 of 6 dependents back up', $content->subject);
        $this->assertStringContainsString('2 more devices behind RTR are back.', $content->text);
        $this->assertStringContainsString('Back: SW-1', $content->text);
        $this->assertStringContainsString('Still down: AP-4', $content->text);
        $this->assertStringNotContainsString('Still down: SW-1', $content->text);
        $this->assertStringContainsString('#d97706', $content->html);
    }

    public function test_the_wording_of_the_first_message_and_of_a_separate_alert(): void
    {
        $policy = $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(120);
        $email = AlertTransport::factory()->create(['type' => 'email', 'format' => MessageFormat::Plain, 'config' => ['email' => 'noc@example.test']]);
        $messages = app(AlertMessages::class);
        $event = $this->eventFor($this->router);
        $ids = [$this->ap[1]->id, $this->ap[2]->id];
        $write = fn (RecoveryProgress $p) => $messages->email($email, $messages->context($policy, $event, true, $p), true)->text;

        $first = $write(new RecoveryProgress($ids, [$ids[0]], updates: true));
        $this->assertStringContainsString('RTR is back. 1 of the 2 devices behind it is still down.', $first);
        $this->assertStringContainsString('The original alert was: Device RTR', $first);
        $this->assertStringContainsString('dependent devices are still down. Additional notifications to follow.', $first);
        $this->assertStringContainsString('Back: AP-1 ('.$this->ap[1]->mgmt_ip.') (uptime: ', $first);
        $this->assertStringContainsString('Still down: AP-2 ('.$this->ap[2]->mgmt_ip.'), alerting separately', $write(new RecoveryProgress($ids, [$ids[0]], [$ids[1]], true, true)));
        $this->assertStringContainsString('The original alert was: Device RTR', $write(new RecoveryProgress($ids, $ids, updates: true)));
    }

    public function test_telegram_gets_updates_in_plain_words(): void
    {
        $policy = $this->policy();
        $policy->transports()->sync([AlertTransport::factory()->create(['type' => 'telegram', 'config' => ['telegram_token' => '1:a', 'telegram_chat_id' => '5']])->id]);
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up($this->router);
        $this->runUntil(700);
        $this->up(...$this->sw, ...$this->ap);
        $this->runUntil(900);

        $texts = collect(Http::recorded())->map(fn ($r) => (string) $r[0]['text'])->values();
        $this->assertSame('🔄 Update: RTR is back. 0 of 6 devices behind it are back.', $texts[1]);
        $this->assertSame('✅ Resolved: 6 of 6 devices behind RTR are back.', $texts[2]);
    }
}

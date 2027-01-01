<?php

namespace Tests\Feature;

use App\Actions\Alerts\Messages\OutageFacts;
use App\Actions\History\ManageHistoryPartitions;
use App\Enums\AlertCondition;
use App\Enums\DeviceType;
use App\Enums\PollMethod;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Credential;
use App\Models\Device;
use App\Models\Map;
use App\Models\Site;
use App\Support\AlertMessageSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;
use Tests\Concerns\SimulatesOutages;
use Tests\TestCase;

/**
 * What a device-down email says about an outage, and the one STILL DOWN that devices which outlast
 * the recovery wait together share, with its recovery messages.
 */
class SharedStillDownTest extends TestCase
{
    use RefreshDatabase;
    use SimulatesOutages;

    private Device $router;

    private Device $switch;

    /** @var array<int, Device> behind the switch */
    private array $ap = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['app.url' => 'https://mm.example.test', 'mail.default' => 'array']);
        app(AlertMessageSettings::class)->save('America/Chicago');
        $this->startClock(); // 03:00 CST
        $this->router = $this->device('RTR', null, DeviceType::Router);
        $this->switch = $this->device('SW', $this->router);
        $site = Site::create(['name' => 'North Yard', 'latitude' => 0, 'longitude' => 0]);
        $map = Map::factory()->create(['name' => 'North map']);
        foreach ([1, 2] as $i) {
            $this->ap[$i] = $this->device("AP-{$i}", $this->switch);
            $this->ap[$i]->update(['site_id' => $site->id]);
            DB::table('device_map_positions')->insert(['device_id' => $this->ap[$i]->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }
        foreach ($this->everything() as $n => $d) {
            $d->forceFill(['mgmt_ip' => '10.20.0.'.($n + 1), 'poll_method' => PollMethod::Snmp, 'credential_id' => Credential::factory()->create()->id])->save();
        }
    }

    private function everything(): array
    {
        return [$this->router, $this->switch, ...$this->ap];
    }

    /** @param array<string, mixed> $params */
    private function policy(array $params = []): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create(['name' => 'Core down', 'condition' => AlertCondition::DeviceDown, 'params' => $params + ['duration_minutes' => 1, 'recovery_updates' => true]]);
        $policy->transports()->attach([
            AlertTransport::factory()->email()->create(['config' => ['email' => 'noc@example.test'], 'format' => 'rich'])->id,
            AlertTransport::factory()->create(['type' => 'telegram', 'config' => ['telegram_token' => '1:x', 'telegram_chat_id' => '1']])->id,
            AlertTransport::factory()->create(['type' => 'slack', 'config' => ['webhook_url' => 'https://slack.example.test/s']])->id,
        ]);

        return $policy;
    }

    /** @return list<Email> */
    private function mails(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values()->all();
    }

    /** @return list<string> */
    private function subjects(): array
    {
        return array_map(fn (Email $m) => (string) $m->getSubject(), $this->mails());
    }

    private function lastText(): string
    {
        $mails = $this->mails();

        return (string) end($mails)->getTextBody();
    }

    /** @return list<string> */
    private function textsTo(string $host): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => str_contains($r->url(), $host))->map(fn ($r) => (string) $r['text'])->values()->all();
    }

    private function restarted(Device $d, int $secondsAgo, ?int $previous = null): void
    {
        DB::table('device_reboots')->insert(['device_id' => $d->id, 'booted_at' => now()->subSeconds($secondsAgo), 'previous_uptime_s' => $previous, 'created_at' => now()]);
        $d->forceFill(['uptime_seconds' => $secondsAgo, 'uptime_at' => now()])->save();
    }

    /** The router and switch return after 20 minutes, the APs don't. */
    private function outlast(): void
    {
        $this->down(...$this->everything());
        $this->runUntil(1200);
        $this->up($this->router, $this->switch);
        $this->runUntil(1620);
    }

    public function test_devices_that_outlast_the_wait_share_one_message(): void
    {
        $this->policy();
        $this->outlast();

        $this->assertSame([
            '⚠️ [DOWN] [+3] RTR (10.20.0.1) - 3 dependent devices suppressed',
            '🔄 [UP] [+1/3] RTR (10.20.0.1), 20 min - 1 of 3 dependents back up',
            '⚠️ [STILL DOWN] 2 of 3 devices behind RTR (10.20.0.1)',
        ], $this->subjects());
        $text = $this->lastText();
        foreach ([
            '2 of the 3 devices behind RTR are still down, 5 minutes after it came back.',
            '- The original alert was: Device RTR (10.20.0.1) is down.',
            '- The 2 devices have been down since 03:00 CST, 10 Jan (25 min).',
            '- RTR has been back up since 03:20 CST.',
            '- Parent: SW (10.20.0.2): https://mm.example.test/devices/'.$this->switch->id.', up',
            "2 of 3 dependents still down\n\n- Still down: AP-1 (10.20.0.3)\n- Still down: AP-2 (10.20.0.4)\n- Back: SW (10.20.0.2) (uptime: no reading yet)",
            "- AP-2 (10.20.0.4): https://mm.example.test/devices/{$this->ap[2]->id}\n  - Overview: ",
            "North map: https://mm.example.test/maps/",
            'Site Links',
        ] as $says) {
            $this->assertStringContainsString($says, $text);
        }
        $this->assertSame(1, substr_count($text, '- North map: '));
        $this->assertStringNotContainsString('Additional notifications', $text);
        // Each keeps an alert of its own, and a transport without updates hears of each.
        $this->assertSame(2, AlertEvent::where('status', 'firing')->where('still_down', true)->where('delivered', true)->count());
        $this->assertCount(2, array_filter($this->textsTo('slack'), fn ($t) => str_contains($t, 'is still down')));
        $this->assertSame('2 of the 3 devices behind RTR are still down, 5 minutes after it came back. Still down: AP-1 (10.20.0.3), AP-2 (10.20.0.4).', $this->textsTo('telegram')[2]);
    }

    public function test_they_share_the_recovery_too(): void
    {
        $this->policy();
        $this->outlast();
        $this->up(...$this->ap);
        foreach ($this->ap as $ap) {
            $this->restarted($ap, 120);
        }
        $this->runUntil(2400);

        $this->assertSame(['✅ [UP] 2 devices behind RTR (10.20.0.1), 27 min - all 3 dependents back up'], array_slice($this->subjects(), 3));
        foreach ([
            'The 2 devices behind RTR that were still down are back.',
            '- The original alert was: Device RTR (10.20.0.1) is down.',
            '- The 2 devices were down for 27 minutes from 03:00 to 03:27 CST.',
            '- Both devices restarted at 03:25 CST.',
            '- The devices may have lost power: they were silent for 25 minutes before they started up again.',
            '- All 3 dependent devices are online.',
            '2 of 2 dependents back up',
            '- Back: AP-1 (10.20.0.3) (uptime: 3 min)',
        ] as $says) {
            $this->assertStringContainsString($says, $this->lastText());
        }
        $this->assertSame(0, AlertEvent::whereIn('status', ['firing', 'resolving'])->count());
        $this->assertSame(0, AlertEvent::whereNotNull('recovery_waiting')->count());
        $this->assertCount(4 + 2, $this->textsTo('slack'), 'one DOWN and one recovery for the router and for each AP');
        $this->assertSame('✅ The 2 devices behind RTR that were still down are back. Back: AP-1 (10.20.0.3), AP-2 (10.20.0.4).', last($this->textsTo('telegram')));
    }

    public function test_one_back_is_an_update_and_the_last_one_ends_it(): void
    {
        $this->policy();
        $this->outlast();
        $this->up($this->ap[1]);
        $this->runUntil(1800);

        $this->assertSame('🔄 [UP] 1 of 2 devices behind RTR (10.20.0.1), 27 min - 2 of 3 dependents back up', last($this->subjects()));
        $this->assertStringContainsString('1 of the 2 devices behind RTR that were still down is back.', $this->lastText());
        $this->assertStringContainsString('- AP-1 was down for 27 minutes from 03:00 to 03:27 CST.', $this->lastText());
        $this->assertStringContainsString('- 1 of the 3 dependent devices is still down. Additional notifications to follow.', $this->lastText());

        $this->up($this->ap[2]);
        $this->runUntil(2400);
        $this->assertCount(5, $this->subjects());
        $this->assertSame('✅ [UP] 1 device behind RTR (10.20.0.1), 30 min - all 3 dependents back up', last($this->subjects()));
        $this->assertStringContainsString('1 more device behind RTR is back.', $this->lastText());
        $this->assertStringContainsString("- AP-2 (10.20.0.4): https://mm.example.test/devices/{$this->ap[2]->id}\n  - Overview: ", $this->lastText()); // whose links they are
    }

    public function test_one_that_drops_again_leaves_the_other_to_report_itself(): void
    {
        $this->policy();
        $this->outlast();
        $this->up($this->ap[1]);
        $this->runUntil(1800);
        $this->down($this->ap[1]);
        $this->runUntil(2000);
        $this->up($this->ap[2]);
        $this->runUntil(2200);

        $this->assertSame(['⚠️ [DOWN] AP-1 (10.20.0.3)', '✅ [UP] AP-2 (10.20.0.4), 33 min'], array_slice($this->subjects(), 4));
        $this->up($this->ap[1]);
        $this->runUntil(2600);
        $this->assertCount(7, $this->subjects());
        $this->assertSame(0, AlertEvent::whereIn('status', ['firing', 'resolving'])->count());
    }

    public function test_one_that_gets_there_within_a_minute_is_waited_for_and_a_later_one_isnt(): void
    {
        $other = $this->device('SW-2', $this->router);
        $late = $this->device('AP-9', $other);
        $this->policy();
        $this->down(...$this->everything(), ...[$other, $late]);
        $this->runUntil(1200);
        $this->up($this->router, $this->switch);
        $this->runUntil(1240);
        $this->up($other);
        $this->runUntil(1700);

        $still = array_values(array_filter($this->subjects(), fn ($s) => str_contains($s, 'STILL DOWN')));
        $this->assertSame(['⚠️ [STILL DOWN] 3 of 5 devices behind RTR (10.20.0.1)'], $still);
        $this->assertStringContainsString('- Still down: AP-9 (', $this->lastText());
        $this->assertStringContainsString(', behind SW-2 (', $this->lastText()); // they have different parents
        $this->assertStringNotContainsString('- Parent:', $this->lastText());
    }

    public function test_one_behind_a_switch_that_returns_later_has_its_own(): void
    {
        $other = $this->device('SW-2', $this->router);
        $late = $this->device('AP-9', $other);
        $this->policy();
        $this->down(...$this->everything(), ...[$other, $late]);
        $this->runUntil(1200);
        $this->up($this->router, $this->switch);
        $this->runUntil(1320);
        $this->up($other);
        $this->runUntil(1900);

        $still = array_values(array_filter($this->subjects(), fn ($s) => str_contains($s, 'STILL DOWN')));
        $this->assertCount(2, $still);
        $this->assertStringStartsWith('⚠️ [STILL DOWN] AP-9 (', $still[1]);
        $this->assertStringContainsString('- The original alert was: Device RTR (10.20.0.1) is down.', $this->lastText());
    }

    public function test_without_updates_each_sends_its_own(): void
    {
        $this->policy(['recovery_updates' => false]);
        $this->outlast();

        $this->assertSame(['⚠️ [STILL DOWN] AP-1 (10.20.0.3)', '⚠️ [STILL DOWN] AP-2 (10.20.0.4)'], array_slice($this->subjects(), 2));
        $this->assertSame(0, AlertEvent::whereNotNull('sent_with')->count());
    }

    public function test_a_down_says_when_it_last_replied_and_what_is_behind_it(): void
    {
        app(ManageHistoryPartitions::class)->ensure('ping_samples', 'day', now());
        DB::table('ping_samples')->insert(['device_id' => $this->router->id, 'ts' => now()->subMinute(), 'rtt_ms' => 89.23, 'loss_pct' => 0]);
        $this->policy();
        $this->down(...$this->everything());
        $this->runUntil(120);

        $this->assertStringContainsString('- Last reply at 02:59 with 89.2 ms latency.', $this->lastText());
        $this->assertStringContainsString('- 3 dependent devices are also offline.', $this->lastText());
    }

    public function test_a_recovery_says_whether_it_restarted(): void
    {
        $this->policy();
        $this->router->forceFill(['uptime_seconds' => 1_600_200, 'uptime_at' => now()])->save();
        $this->down($this->router);
        $this->runUntil(600);
        $this->up($this->router);
        $this->router->forceFill(['uptime_seconds' => 1_600_800, 'uptime_at' => now()->addSeconds(30)])->save();
        $this->runUntil(900);

        $this->assertStringContainsString("- The device did not restart. It has been up 18 days 12 hours.\n- The cause was more likely its connection or something upstream.", $this->lastText());

        $this->down($this->router);
        $this->runUntil(1500);
        $this->up($this->router);
        $this->restarted($this->router, 60, 1_465_200);
        $this->runUntil(1800);
        $this->assertStringContainsString("- The device restarted at 03:24 CST. It had been up 16 days 23 hours.\n- The device may have lost power: it was silent for 9 minutes before it started up again.", $this->lastText());

        // Not while My Mate was upgrading it: that takes a while too.
        $this->down($this->router);
        DB::table('device_upgrades')->insert(['device_id' => $this->router->id, 'status' => 'done', 'started_at' => now(), 'finished_at' => now()->addMinutes(9), 'created_at' => now(), 'updated_at' => now()]);
        $this->runUntil(2400);
        $this->up($this->router);
        $this->restarted($this->router, 60);
        $this->runUntil(2700);
        $this->assertStringContainsString('The device restarted at 03:39 CST.', $this->lastText());
        $this->assertStringNotContainsString('lost power', $this->lastText());
    }

    public function test_nothing_is_said_about_a_restart_without_a_reading_since(): void
    {
        $this->policy();
        $this->router->forceFill(['uptime_seconds' => 5000, 'uptime_at' => now()])->save();
        $this->switch->forceFill(['poll_method' => PollMethod::None])->save();
        $this->down(...$this->everything());
        $this->runUntil(600);
        $this->up(...$this->everything());
        $this->runUntil(900);

        $this->assertStringNotContainsString('restart', $this->lastText());
        $this->assertStringContainsString('- All 3 dependent devices are online.', $this->lastText());
        $this->assertStringContainsString('- Back: SW (10.20.0.2) (uptime: SNMP off)', $this->lastText());
        $this->assertStringContainsString('- Back: AP-1 (10.20.0.3) (uptime: no reading yet)', $this->lastText());
    }

    public function test_a_shared_card_opens_the_device_its_title_names(): void
    {
        $policy = $this->policy();
        foreach (['teams' => 'https://93.184.216.34/teams', 'discord' => 'https://discord.com/api/webhooks/1/x'] as $type => $hook) {
            foreach (['card', 'summary'] as $format) {
                $policy->transports()->attach(AlertTransport::factory()->create(['type' => $type, 'format' => $format, 'config' => ['webhook_url' => $hook]])->id);
            }
        }
        $this->outlast();

        $router = "https://mm.example.test/devices/{$this->router->id}";
        $sent = collect(Http::recorded())->map(fn ($r) => $r[0]->isMultipart() ? json_decode(collect($r[0]->data())->firstWhere('name', 'payload_json')['contents'], true) : $r[0]->data());
        $teams = $sent->filter(fn ($b) => str_contains($b['text'] ?? '', '[STILL DOWN]') && isset($b['attachments']))->values();
        $discord = $sent->filter(fn ($b) => str_contains($b['embeds'][0]['title'] ?? '', '[STILL DOWN]'))->values();
        $this->assertCount(2, $teams);
        $this->assertCount(2, $discord);
        foreach ($teams as $b) {
            $this->assertSame([['type' => 'Action.OpenUrl', 'title' => 'Device Overview', 'url' => $router]], $b['attachments'][0]['content']['actions']);
        }
        foreach ($discord as $b) {
            $this->assertSame([$router, $router], [$b['embeds'][0]['url'], $b['components'][0]['components'][0]['url']]);
            $this->assertCount(1, $b['components'][0]['components']);
        }
    }

    public function test_devices_with_different_stories_get_a_line_each(): void
    {
        $at = fn (string $t) => Carbon::parse("2026-01-10 {$t}", 'UTC');
        $this->restarted($this->ap[1], now()->diffInSeconds($at('08:30:00'), true));
        $facts = OutageFacts::back([
            ['device' => $this->ap[1]->fresh(), 'name' => 'AP-1', 'start' => $at('08:00:00'), 'end' => $at('08:32:00')],
            ['device' => $this->ap[2]->fresh(), 'name' => 'AP-2', 'start' => $at('08:00:00'), 'end' => $at('08:50:00')],
        ]);

        $this->assertSame([
            'AP-1 was down for 32 minutes from 08:00 to 08:32 UTC. It restarted at 08:30 UTC.',
            'AP-2 was down for 50 minutes from 08:00 to 08:50 UTC.',
        ], array_column($facts, 'text'));
        $this->assertSame(['less than a minute', '1 minute', '1 hour', '2 hours 5 minutes', '1 day 1 hour'], array_map(OutageFacts::words(...), [0, 1, 60, 125, 1500]));
    }
}

<?php

namespace Tests\Feature;

use App\Actions\Polling\PingFleet;
use App\Actions\Polling\PollDeviceMetrics;
use App\Enums\PollMethod;
use App\Jobs\DiscoverInterfacesJob;
use App\Jobs\Middleware\SkipWhileShardBusy;
use App\Jobs\PingSweepJob;
use App\Jobs\PollDeviceMetricsBatchJob;
use App\Jobs\PollInterfacesBatchJob;
use App\Jobs\ReadNeighborsJob;
use App\Models\Agent;
use App\Models\Device;
use App\Models\User;
use App\Support\PollingLoad;
use App\Support\PollStats;
use App\Support\Settings;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Mockery;
use Tests\TestCase;

/**
 * The read-only Polling load block in Settings > Engine, the figures behind it, and the
 * worker / queue configuration it reports on.
 */
class PollingLoadTest extends TestCase
{
    use RefreshDatabase;

    private function fakeWorkload(array $rows): void
    {
        $this->app->instance(WorkloadRepository::class, new class($rows) implements WorkloadRepository
        {
            public function __construct(private array $rows) {}

            public function get()
            {
                return $this->rows;
            }
        });
    }

    public function test_admins_get_the_polling_load(): void
    {
        $this->fakeWorkload([
            ['name' => 'poll', 'length' => 12, 'wait' => 41.6, 'processes' => 20, 'split_queues' => null],
            ['name' => 'ping', 'length' => 1, 'wait' => 1.4, 'processes' => 1, 'split_queues' => null],
            ['name' => 'default', 'length' => 0, 'wait' => 0, 'processes' => 1, 'split_queues' => null],
        ]);
        config(['mymate.poll.shards' => 4, 'horizon.defaults.supervisor-poll.maxProcesses' => 20, 'horizon.defaults.supervisor-discover.maxProcesses' => 2]);
        Device::factory()->count(10)->create(['poll_method' => PollMethod::Snmp]);
        Device::factory()->create(['poll_method' => PollMethod::None]); // ping-only: not polled
        PollStats::recordRun('interfaces', 0, 9.0, 3);
        PollStats::recordRun('interfaces', 1, 12.5, 3);
        PollStats::recordRun('interfaces', 2, 27.0, 2);
        PollStats::recordSkip('interfaces');
        PollStats::recordSkip('interfaces');

        $this->actingAsUser();
        $data = $this->getJson('/api/settings/polling-load')->assertOk()->json('data');

        $this->assertSame(
            ['queue' => 'poll', 'env' => 'MYMATE_POLL_PROCESSES', 'configured' => 20, 'running' => 20, 'waiting' => 12, 'wait_seconds' => 42, 'behind' => true, 'memory' => null],
            $data['pools'][1],
        );
        // Horizon has no discover workers running yet (eg not restarted since the upgrade)
        $this->assertSame(
            ['queue' => 'discover', 'env' => 'MYMATE_DISCOVER_PROCESSES', 'configured' => 2, 'running' => 0, 'waiting' => 0, 'wait_seconds' => 0, 'behind' => false, 'memory' => null],
            $data['pools'][2],
        );
        $this->assertSame(['ping', false], [$data['pools'][0]['queue'], $data['pools'][0]['behind']]);
        $this->assertCount(3, $data['pools']); // no agents: their queue isn't listed
        $this->assertSame(4, $data['shards']['count']);
        $this->assertSame(10, $data['shards']['devices']);
        $this->assertEquals(2.5, $data['shards']['per_shard_avg']);
        $this->assertGreaterThanOrEqual(3, $data['shards']['per_shard_max']);

        $interfaces = collect($data['batches'])->firstWhere('kind', 'interfaces');
        $this->assertSame(3, $interfaces['runs']);
        $this->assertSame(12500, $interfaces['typical_ms']);
        $this->assertSame(27000, $interfaces['worst_ms']);
        $this->assertSame(2, $interfaces['skipped_last_hour']);
        $metrics = collect($data['batches'])->firstWhere('kind', 'metrics');
        $this->assertSame(0, $metrics['runs']);
        $this->assertNull($metrics['typical_ms']);
    }

    public function test_the_recommendation_comes_from_the_recorded_batches(): void
    {
        $this->fakeWorkload([['name' => 'poll', 'length' => 0, 'wait' => 0, 'processes' => 2, 'split_queues' => null]]);
        config(['mymate.poll.shards' => 2, 'horizon.defaults.supervisor-poll.maxProcesses' => 2, 'horizon.environments.testing' => []]);
        app(Settings::class)->set('poll.interval', 30);
        Device::factory()->count(20)->create(['poll_method' => PollMethod::Snmp]);
        $this->actingAsUser();

        PollStats::markStarted();
        for ($i = 0; $i < 32; $i++) {
            PollStats::recordRun('interfaces', 0, 27.0, 10);
            PollStats::recordRun('interfaces', 1, 24.0, 10);
            if ($i === 10) {
                $this->assertSame('measuring', $this->getJson('/api/settings/polling-load')->json('data.recommendation.status'));
            }
            $this->travel(30)->seconds();
        }

        $rec = $this->getJson('/api/settings/polling-load')->assertOk()->json('data.recommendation');
        $this->assertSame('change', $rec['status']);
        $this->assertSame(85, $rec['busy_percent']); // (27 + 24) / 30 = 1.7 of 2 workers
        $changes = collect($rec['changes'])->keyBy('env');
        $this->assertGreaterThan(2, $changes['MYMATE_POLL_SHARDS']['suggested']);
        $this->assertSame(3, $changes['MYMATE_POLL_PROCESSES']['suggested']);

        // with the new shard count, the old batches no longer count
        config(['mymate.poll.shards' => 4]);
        PollStats::recordRun('interfaces', 0, 9.0, 5);
        $this->assertSame('measuring', $this->getJson('/api/settings/polling-load')->json('data.recommendation.status'));
    }

    public function test_what_counts_as_behind_differs_by_queue(): void
    {
        Agent::factory()->create();
        $this->actingAsUser();
        $behind = function (string $queue, float $wait): bool {
            $this->fakeWorkload([['name' => $queue, 'length' => 90, 'wait' => $wait, 'processes' => 20, 'split_queues' => null]]);

            return collect($this->getJson('/api/settings/polling-load')->json('data.pools'))->firstWhere('queue', $queue)['behind'];
        };

        $this->assertSame([false, true], [$behind('ping', 2), $behind('ping', 6)]); // every 5s
        $this->assertSame([false, true], [$behind('discover', 300), $behind('discover', 700)]); // every 10 minutes
        $this->assertSame([false, true], [$behind('agent', 5), $behind('agent', 60)]);
    }

    public function test_ping_sweeps_are_timed_and_their_skips_counted(): void
    {
        $fleet = Mockery::mock(PingFleet::class);
        $fleet->shouldReceive('__invoke')->once();
        $job = new PingSweepJob([1, 2], 0);
        $guard = $job->middleware()[0];
        // the same lock as before, so old and new workers exclude each other mid-deploy
        $this->assertSame((new WithoutOverlapping('ping-sweep-0'))->getLockKey($job), $guard->getLockKey($job));

        $guard->handle($job, function () use ($job, $guard, $fleet): void {
            $guard->handle($job, fn () => $this->fail('a second sweep ran alongside the first'));
            $job->handle($fleet);
        });

        $this->actingAsUser();
        $ping = $this->getJson('/api/settings/polling-load')->json('data.batches.0');
        $this->assertSame(['ping', 1, 5, 1, 1], [$ping['kind'], $ping['shards'], $ping['interval_seconds'], $ping['runs'], $ping['skipped_last_hour']]);
    }

    public function test_slow_ping_sweeps_get_a_recommendation_without_any_polled_device(): void
    {
        $this->fakeWorkload([['name' => 'ping', 'length' => 0, 'wait' => 0, 'processes' => 1, 'split_queues' => null]]);
        config(['mymate.ping.shards' => 1]);
        Device::factory()->count(40)->create(['poll_method' => PollMethod::None]);
        $this->actingAsUser();
        PollStats::markStarted();
        for ($i = 0; $i < 184; $i++) {
            PollStats::recordRun('ping', 0, $i % 2 ? 1.6 : 4.4, 40);
            $this->travel(5)->seconds();
        }

        $rec = $this->getJson('/api/settings/polling-load')->json('data.recommendation');

        $this->assertSame('change', $rec['status']);
        $this->assertContains('MYMATE_PING_SHARDS', array_column($rec['changes'], 'env'));
    }

    public function test_live_figures_are_null_when_horizon_cannot_be_reached(): void
    {
        $this->app->instance(WorkloadRepository::class, new class implements WorkloadRepository
        {
            public function get()
            {
                throw new \RuntimeException('Connection refused');
            }
        });

        $this->actingAsUser();
        $pool = $this->getJson('/api/settings/polling-load')->assertOk()->json('data.pools.0');

        $this->assertNull($pool['running']);
        $this->assertNull($pool['waiting']);
        $this->assertNotNull($pool['configured']);
    }

    public function test_it_is_admin_only(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/settings/polling-load')->assertForbidden();
    }

    public function test_old_batch_times_fall_out_of_the_window(): void
    {
        $this->travel(-(PollingLoad::WINDOW + 60))->seconds();
        PollStats::recordRun('metrics', 0, 5.0, 1);
        $this->travelBack();
        PollStats::recordRun('metrics', 0, 7.0, 1);

        $this->assertSame([7000], PollStats::runTimes('metrics', 16, PollingLoad::WINDOW));
    }

    public function test_a_batch_whose_shard_is_busy_is_skipped_and_counted(): void
    {
        $job = new PollInterfacesBatchJob(3, [1, 2]);
        $middleware = $job->middleware()[0];
        $this->assertInstanceOf(SkipWhileShardBusy::class, $middleware);

        // the shard's previous batch is still running: it holds the same lock key as before
        $lock = app(CacheRepository::class)->lock($middleware->getLockKey($job), 60);
        $this->assertTrue($lock->get());
        // same key the old WithoutOverlapping used, so old and new workers exclude each other mid-deploy
        $this->assertSame((new WithoutOverlapping('poll-shard-3'))->getLockKey($job), $middleware->getLockKey($job));

        $ran = false;
        $middleware->handle($job, function () use (&$ran): void {
            $ran = true;
        });

        $this->assertFalse($ran);
        $this->assertSame(1, PollStats::skipsLastHour('interfaces'));

        // once it's done, the next batch runs and nothing more is counted
        $lock->release();
        $middleware->handle($job, function () use (&$ran): void {
            $ran = true;
        });
        $this->assertTrue($ran);
        $this->assertSame(1, PollStats::skipsLastHour('interfaces'));
    }

    public function test_batches_record_how_long_they_took(): void
    {
        $spy = new class extends PollDeviceMetrics
        {
            public function __construct() {}

            public function __invoke(array $deviceIds): int
            {
                return 0;
            }
        };

        (new PollDeviceMetricsBatchJob(5, [1, 2, 3]))->handle($spy);

        $this->assertCount(1, PollStats::runTimes('metrics', 16, 60));
    }

    public function test_discovery_and_neighbour_reads_have_their_own_queue_and_workers(): void
    {
        $this->assertSame('discover', (new DiscoverInterfacesJob(1))->queue);
        $this->assertSame('discover', (new ReadNeighborsJob(1))->queue);
        $this->assertSame(['discover'], config('horizon.defaults.supervisor-discover.queue'));
        $this->assertSame(4, config('horizon.environments.production.supervisor-discover.maxProcesses'));
        // the poll workers no longer take discovery work
        $this->assertSame(['poll'], config('horizon.defaults.supervisor-poll.queue'));
    }

    public function test_worker_limits_follow_the_environment_block_then_the_defaults(): void
    {
        config([
            'horizon.defaults.supervisor-poll.maxProcesses' => 3,
            'horizon.environments.testing.supervisor-poll.maxProcesses' => 33,
        ]);
        $this->assertSame(33, PollingLoad::configuredProcesses('supervisor-poll'));

        config(['horizon.environments.testing' => []]);
        $this->assertSame(3, PollingLoad::configuredProcesses('supervisor-poll'));
        $this->assertNull(PollingLoad::configuredProcesses('supervisor-nonexistent'));
    }

    public function test_the_production_poll_worker_limit_comes_from_the_environment(): void
    {
        putenv('MYMATE_POLL_PROCESSES=37');
        putenv('MYMATE_DISCOVER_PROCESSES=6');
        try {
            $config = require base_path('config/horizon.php');
        } finally {
            putenv('MYMATE_POLL_PROCESSES');
            putenv('MYMATE_DISCOVER_PROCESSES');
        }

        $this->assertSame(37, $config['environments']['production']['supervisor-poll']['maxProcesses']);
        $this->assertSame(37, $config['defaults']['supervisor-poll']['maxProcesses']);
        $this->assertSame(6, $config['environments']['production']['supervisor-discover']['maxProcesses']);
    }
}

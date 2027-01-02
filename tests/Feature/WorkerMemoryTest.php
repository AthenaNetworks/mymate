<?php

namespace Tests\Feature;

use App\Enums\PollMethod;
use App\Models\Device;
use App\Support\PollStats;
use App\Support\Settings;
use App\Support\WorkerMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Mockery;
use Tests\TestCase;

/** What the queue workers use and the server has free, in the Polling load block. */
class WorkerMemoryTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 * 1024; // in kB

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/mymate-proc-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->dir.'/cgroup', recursive: true);
        $this->masters(['app-AbCd']);
        $this->app->bind(WorkerMemory::class, fn (): WorkerMemory => new WorkerMemory($this->dir, $this->dir.'/cgroup'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @param list<string> $names */
    private function masters(array $names): void
    {
        $this->app->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, ['names' => $names]));
    }

    /** @param list<string> $args */
    private function process(int $pid, array $args, int $ownMb, int $swapMb = 0): void
    {
        File::makeDirectory("{$this->dir}/{$pid}");
        file_put_contents("{$this->dir}/{$pid}/cmdline", implode("\0", $args)."\0");
        file_put_contents("{$this->dir}/{$pid}/status", sprintf("Name:\tphp\nVmRSS:\t  %d kB\nRssAnon:\t  %d kB\nRssFile:\t 28672 kB\nVmSwap:\t  %d kB\nThreads:\t1\n", ($ownMb + 28) * 1024, $ownMb * 1024, $swapMb * 1024));
    }

    private function worker(int $pid, string $queue, int $ownMb, int $swapMb = 0, string $master = 'app-AbCd'): void
    {
        $this->process($pid, ['/usr/bin/php', 'artisan', 'horizon:work', 'redis', '--name=default', "--supervisor={$master}:supervisor-{$queue}", "--queue={$queue}", '--memory=128'], $ownMb, $swapMb);
    }

    private function free(int $kb): void
    {
        file_put_contents($this->dir.'/meminfo', "MemTotal:       16000000 kB\nMemFree:          100000 kB\nMemAvailable:   {$kb} kB\n");
    }

    public function test_it_adds_up_each_workers_own_memory_by_queue(): void
    {
        $this->worker(10, 'poll', 50);
        $this->worker(11, 'poll', 40, swapMb: 20);
        $this->worker(12, 'default', 30);
        $this->process(13, ['/usr/bin/php', 'artisan', 'horizon:supervisor', 'app-AbCd:supervisor-poll', 'redis', '--queue=poll'], 45);
        $this->process(14, ['postgres: idle'], 45);
        $this->worker(15, 'poll', 500, master: 'other-install-XyZ1'); // another My Mate on the same machine
        File::makeDirectory($this->dir.'/16'); // ended while being read
        $this->free(2 * self::GB);

        $r = app(WorkerMemory::class)->read();

        $mb = 1024 ** 2;
        $this->assertSame(['average_bytes' => 55 * $mb, 'total_bytes' => 110 * $mb], $r['queues']['poll']);
        $this->assertSame(['average_bytes' => 30 * $mb, 'total_bytes' => 30 * $mb], $r['queues']['default']);
        $this->assertSame([3, 140 * $mb, 2048 * $mb], [$r['workers'], $r['total_bytes'], $r['available_bytes']]);
    }

    public function test_a_containers_own_limit_counts_when_it_is_nearer(): void
    {
        $this->worker(10, 'poll', 50);
        $this->free(4 * self::GB);
        $mb = 1024 ** 2;
        file_put_contents($this->dir.'/cgroup/memory.current', (900 * $mb)."\n");
        file_put_contents($this->dir.'/cgroup/memory.stat', 'anon 5'."\n".'inactive_file '.(100 * $mb)."\n");

        file_put_contents($this->dir.'/cgroup/memory.max', "max\n");
        $this->assertSame(4096 * $mb, app(WorkerMemory::class)->read()['available_bytes']);
        file_put_contents($this->dir.'/cgroup/memory.max', (1000 * $mb)."\n");
        $this->assertSame(200 * $mb, app(WorkerMemory::class)->read()['available_bytes']);
    }

    public function test_it_is_null_when_the_workers_cannot_be_seen(): void
    {
        $this->assertNull(app(WorkerMemory::class)->read()); // on another machine

        $this->worker(10, 'poll', 50);
        $this->assertNotNull(app(WorkerMemory::class)->read());
        $this->masters(['app-AbCd', 'second-machine-EfGh']); // only part of them here
        $this->assertNull(app(WorkerMemory::class)->read());
        $this->masters([]);
        $this->assertNull(app(WorkerMemory::class)->read());
        $down = Mockery::mock(MasterSupervisorRepository::class);
        $down->shouldReceive('names')->andThrow(new \RuntimeException('Connection refused'));
        $this->app->instance(MasterSupervisorRepository::class, $down);
        $this->assertNull(app(WorkerMemory::class)->read());
    }

    public function test_sizes_are_written_in_mb_or_gb(): void
    {
        $this->assertSame(['410 MB', '1.4 GB'], [WorkerMemory::format(410 * 1024 ** 2), WorkerMemory::format((int) (1.4 * 1024 ** 3))]);
    }

    public function test_the_polling_load_says_what_more_workers_would_need(): void
    {
        $this->app->instance(WorkloadRepository::class, Mockery::mock(WorkloadRepository::class, [
            'get' => [['name' => 'poll', 'length' => 0, 'wait' => 0, 'processes' => 2, 'split_queues' => null]],
        ]));
        config(['mymate.poll.shards' => 2, 'horizon.defaults.supervisor-poll.maxProcesses' => 2, 'horizon.environments.testing' => []]);
        app(Settings::class)->set('poll.interval', 30);
        Device::factory()->count(20)->create(['poll_method' => PollMethod::Snmp]);
        $this->actingAsUser();
        PollStats::markStarted();
        for ($i = 0; $i < 32; $i++) {
            PollStats::recordRun('interfaces', 0, 27.0, 10);
            PollStats::recordRun('interfaces', 1, 24.0, 10);
            $this->travel(30)->seconds();
        }
        $this->worker(10, 'poll', 50);
        $this->worker(11, 'poll', 60);
        $this->free(4 * self::GB);

        $data = $this->getJson('/api/settings/polling-load')->assertOk()->json('data');

        $mb = 1024 ** 2;
        $pools = array_column($data['pools'], null, 'queue');
        $this->assertSame(['average_bytes' => 55 * $mb, 'total_bytes' => 110 * $mb], $pools['poll']['memory']);
        $this->assertNull($pools['discover']['memory']);
        $this->assertSame(['workers' => 2, 'total_bytes' => 110 * $mb, 'available_bytes' => 4096 * $mb], $data['memory']);
        $changes = array_column($data['recommendation']['changes'], 'memory_bytes', 'env');
        $this->assertSame(55 * $mb, $changes['MYMATE_POLL_PROCESSES']); // from 2 to 3
        $this->assertNull($changes['MYMATE_POLL_SHARDS']);
        $this->assertSame([], preg_grep('/memory/', $data['recommendation']['notes']));

        $this->free(300 * 1024);
        $notes = $this->getJson('/api/settings/polling-load')->json('data.recommendation.notes');
        $this->assertStringContainsString('need about 55 MB of memory and the server has 300 MB available', implode(' ', $notes));
    }
}

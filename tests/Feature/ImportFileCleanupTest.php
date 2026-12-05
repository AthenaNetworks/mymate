<?php

namespace Tests\Feature;

use App\Actions\Import\ExtractDudeDatabase;
use App\Actions\Import\ImportDudeDatabase;
use App\Enums\ImportStatus;
use App\Jobs\RunDudeImportJob;
use App\Models\ImportRun;
use App\Models\User;
use App\Support\ImportProgress;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * An uploaded dude.db and the CSVs extracted from it (export/credentials.csv, snmp_profiles.csv)
 * hold every device login and SNMP community in clear text. They must not outlive the run:
 * whichever way an import ends - done, failed, timed out, cancelled - its directory under
 * storage/app/private/imports/ goes, and a scheduled prune catches anything that slips through.
 */
class ImportFileCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** A web-uploaded run with its dude.db on disk and, optionally, the extracted CSVs. */
    private function importRun(ImportStatus $status, bool $extracted = false, array $over = []): ImportRun
    {
        $dir = 'imports/'.Str::uuid();
        Storage::disk('local')->put($dir.'/dude.db', "SQLite format 3\000...");
        if ($extracted) {
            $this->writeCsvs($dir);
        }

        $run = ImportRun::create([
            'original_filename' => 'dude.db', 'stored_path' => $dir.'/dude.db',
            'mode' => 'upsert', 'include_history' => false, 'status' => $status->value,
        ]);
        $run->forceFill($over)->save();

        return $run;
    }

    private function writeCsvs(string $dir): void
    {
        Storage::disk('local')->put($dir.'/export/devices.csv', "deviceID,name,ip\n1,r1,10.0.0.1\n");
        Storage::disk('local')->put($dir.'/export/credentials.csv', "deviceID,username,password,snmp_community\n1,admin,hunter2,s3cret\n");
        Storage::disk('local')->put($dir.'/export/snmp_profiles.csv', "profileID,name,version,community\n1,core,v2c,s3cret\n");
    }

    private function dir(ImportRun $run): string
    {
        return dirname($run->stored_path);
    }

    /** An extractor that "succeeds": writes the plaintext CSVs next to the upload, like the script. */
    private function extractor(): ExtractDudeDatabase
    {
        return new class extends ExtractDudeDatabase
        {
            public function __invoke(string $dbPath, bool $withCharts = true, ?int $timeout = null): string
            {
                $exportDir = dirname($dbPath).'/export';
                mkdir($exportDir);
                file_put_contents($exportDir.'/devices.csv', "deviceID,name,ip\n1,r1,10.0.0.1\n");
                file_put_contents($exportDir.'/credentials.csv', "deviceID,username,password,snmp_community\n1,admin,hunter2,s3cret\n");

                return $exportDir;
            }
        };
    }

    /** An importer that blows up part-way, with the kind of text a real failure carries. */
    private function failingImporter(string $message): ImportDudeDatabase
    {
        return new class(app(Settings::class), $message) extends ImportDudeDatabase
        {
            public function __construct(Settings $settings, private string $message)
            {
                parent::__construct($settings);
            }

            public function __invoke(ImportRun $run, string $exportDir, ?ImportProgress $progress = null): array
            {
                ($progress ?? new ImportProgress($run))->stage('Importing devices', 5);

                throw new RuntimeException($this->message);
            }
        };
    }

    // --- The job ----------------------------------------------------------

    public function test_a_failed_import_removes_the_upload_and_the_extracted_csvs(): void
    {
        $run = $this->importRun(ImportStatus::Pending);

        try {
            (new RunDudeImportJob($run->id))->handle($this->extractor(), $this->failingImporter('bad row'));
            $this->fail('The job should rethrow so the queue records the failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('bad row', $e->getMessage());
        }

        $this->assertSame(ImportStatus::Failed, $run->fresh()->status);
        Storage::disk('local')->assertMissing($this->dir($run));
    }

    public function test_a_job_that_timed_out_or_was_killed_is_marked_failed_and_cleaned_up(): void
    {
        // The worker died mid-import: handle() never reached any of its own cleanup, and the queue
        // calls failed() instead (straight away on a timeout, or when it re-pops the job).
        $run = $this->importRun(ImportStatus::Importing, extracted: true, over: ['started_at' => now()->subHours(6)]);

        (new RunDudeImportJob($run->id))->failed(new MaxAttemptsExceededException('RunDudeImportJob has been attempted too many times.'));

        $run->refresh();
        $this->assertSame(ImportStatus::Failed, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull($run->error);
        Storage::disk('local')->assertMissing($this->dir($run));
    }

    public function test_the_failed_hook_leaves_a_finished_runs_outcome_alone(): void
    {
        // handle() already recorded the failure and rethrew; the queue then calls failed() too.
        $run = $this->importRun(ImportStatus::Failed, over: ['error' => 'what handle() recorded', 'finished_at' => now()]);

        (new RunDudeImportJob($run->id))->failed(new RuntimeException('bad row'));

        $this->assertSame('what handle() recorded', $run->fresh()->error);
        Storage::disk('local')->assertMissing($this->dir($run));
    }

    public function test_a_job_that_finds_its_run_already_finished_still_removes_the_files(): void
    {
        // Cancelled while it was still queued: there is nothing to do but tidy up.
        $run = $this->importRun(ImportStatus::Cancelled);

        (new RunDudeImportJob($run->id))->handle($this->extractor(), $this->failingImporter('never called'));

        $this->assertSame(ImportStatus::Cancelled, $run->fresh()->status);
        Storage::disk('local')->assertMissing($this->dir($run));
    }

    public function test_a_completed_import_still_removes_its_files(): void
    {
        $run = $this->importRun(ImportStatus::Pending);
        $importer = new class(app(Settings::class)) extends ImportDudeDatabase
        {
            public function __invoke(ImportRun $run, string $exportDir, ?ImportProgress $progress = null): array
            {
                return ['devices' => ['created' => 1, 'updated' => 0]];
            }
        };

        (new RunDudeImportJob($run->id))->handle($this->extractor(), $importer);

        $this->assertSame(ImportStatus::Completed, $run->fresh()->status);
        Storage::disk('local')->assertMissing($this->dir($run));
    }

    public function test_cleanup_never_touches_a_file_outside_the_imports_folder(): void
    {
        // A CLI import (mymate:dude-import) reads the operator's own file in place.
        Storage::disk('local')->put('elsewhere/dude.db', 'the operator\'s own copy');
        $run = ImportRun::create([
            'original_filename' => 'dude.db', 'stored_path' => Storage::disk('local')->path('elsewhere/dude.db'),
            'mode' => 'upsert', 'include_history' => false, 'status' => ImportStatus::Failed->value,
        ]);

        (new RunDudeImportJob($run->id))->handle($this->extractor(), $this->failingImporter('never called'));
        $this->artisan('mymate:imports:prune')->assertSuccessful();

        Storage::disk('local')->assertExists('elsewhere/dude.db');
    }

    public function test_prune_leaves_a_long_running_cli_import_alone(): void
    {
        // It runs inline in the operator's shell: no queue, no job timeout, nothing under imports/.
        $run = ImportRun::create([
            'original_filename' => 'dude.db', 'stored_path' => '/root/dude.db',
            'mode' => 'upsert', 'include_history' => true, 'status' => ImportStatus::Importing->value,
            'started_at' => now()->subDays(2),
        ]);

        $this->artisan('mymate:imports:prune')->assertSuccessful();

        $this->assertSame(ImportStatus::Importing, $run->fresh()->status);
    }

    // --- Cancel -----------------------------------------------------------

    public function test_cancelling_a_queued_import_removes_its_upload(): void
    {
        $this->actingAsUser();
        $run = $this->importRun(ImportStatus::Pending);

        $this->postJson("/api/imports/{$run->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        Storage::disk('local')->assertMissing($this->dir($run));
    }

    public function test_cancelling_a_running_import_leaves_its_files_for_the_job(): void
    {
        // The job is mid-flight and reading them; it stops at its next checkpoint and cleans up.
        $this->actingAsUser();
        $run = $this->importRun(ImportStatus::Importing, extracted: true);

        $this->postJson("/api/imports/{$run->id}/cancel")->assertOk()->assertJsonPath('data.status', 'importing');

        Storage::disk('local')->assertExists($run->stored_path);
        Storage::disk('local')->assertExists($this->dir($run).'/export/credentials.csv');
    }

    // --- What an operator is told -----------------------------------------

    public function test_a_failure_shows_operators_a_short_message_not_server_paths_or_sql(): void
    {
        $detail = 'SQLSTATE[23505]: Unique violation (Connection: pgsql, Host: 10.9.8.7, Database: mymate, SQL: insert into "devices" ("name") values (core-router))';
        $run = $this->importRun(ImportStatus::Pending);

        try {
            (new RunDudeImportJob($run->id))->handle($this->extractor(), $this->failingImporter($detail));
        } catch (RuntimeException) {
            // rethrown for the queue
        }

        // Any signed-in operator can read the run, read-only ones included.
        $this->actingAs(User::factory()->create());
        $error = $this->getJson("/api/imports/{$run->id}")->assertOk()->assertJsonPath('data.status', 'failed')->json('data.error');

        $this->assertNotEmpty($error);
        $this->assertStringContainsString('importing devices', $error); // says where it stopped
        foreach (['SQLSTATE', '10.9.8.7', 'core-router', storage_path(), base_path()] as $leak) {
            $this->assertStringNotContainsString($leak, $error);
        }
    }

    public function test_an_extraction_failure_does_not_show_operators_the_scripts_stderr_or_paths(): void
    {
        // The real extractor against a file that is not a Dude database: its message carries the
        // absolute path of the upload and whatever Python printed.
        $run = $this->importRun(ImportStatus::Pending);
        config(['mymate.import.python' => 'false']); // exits 1 without needing python3

        try {
            (new RunDudeImportJob($run->id))->handle(app(ExtractDudeDatabase::class), $this->failingImporter('never called'));
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('dude-extract.py failed', $e->getMessage());
        }

        $error = (string) $run->fresh()->error;
        $this->assertNotSame('', $error);
        foreach (['dude-extract.py', 'Traceback', storage_path(), base_path(), Storage::disk('local')->path('')] as $leak) {
            $this->assertStringNotContainsString($leak, $error);
        }
        Storage::disk('local')->assertMissing($this->dir($run));
    }

    // --- The scheduled prune ----------------------------------------------

    public function test_prune_removes_the_files_of_finished_runs(): void
    {
        // Left behind by a version that only cleaned up after a successful import.
        $failed = $this->importRun(ImportStatus::Failed, extracted: true);
        $cancelled = $this->importRun(ImportStatus::Cancelled);

        $this->artisan('mymate:imports:prune')->assertSuccessful();

        Storage::disk('local')->assertMissing($this->dir($failed));
        Storage::disk('local')->assertMissing($this->dir($cancelled));
    }

    public function test_prune_never_touches_a_run_that_is_queued_or_running(): void
    {
        config(['mymate.import.job_timeout' => 21600]);
        $pending = $this->importRun(ImportStatus::Pending, over: ['created_at' => now()->subHours(20)]);
        $extracting = $this->importRun(ImportStatus::Extracting, over: ['started_at' => now()->subHours(5)]);
        // Just inside the six-hour job ceiling, and well inside the margin on top of it.
        $importing = $this->importRun(ImportStatus::Importing, extracted: true, over: ['started_at' => now()->subHours(6)->addMinute()]);

        $this->artisan('mymate:imports:prune')->assertSuccessful();

        foreach ([$pending, $extracting, $importing] as $run) {
            Storage::disk('local')->assertExists($run->stored_path);
            $this->assertFalse($run->fresh()->status->isTerminal());
        }
        Storage::disk('local')->assertExists($this->dir($importing).'/export/credentials.csv');
    }

    public function test_prune_fails_and_clears_a_run_that_can_no_longer_be_running(): void
    {
        // The worker enforces the job timeout, so a run that "started" well past it is dead: its
        // worker was killed without the queue ever calling failed().
        config(['mymate.import.job_timeout' => 21600]);
        $stuck = $this->importRun(ImportStatus::Importing, extracted: true, over: ['started_at' => now()->subHours(25)]);
        $lost = $this->importRun(ImportStatus::Pending, over: ['created_at' => now()->subHours(25)]);

        $this->artisan('mymate:imports:prune')->assertSuccessful();

        foreach ([$stuck, $lost] as $run) {
            $this->assertSame(ImportStatus::Failed, $run->fresh()->status);
            $this->assertNotNull($run->fresh()->error);
            Storage::disk('local')->assertMissing($this->dir($run));
        }
    }

    public function test_prune_waits_longer_when_the_job_timeout_is_raised(): void
    {
        // A 24 h ceiling: a run 30 h in is past it, but not past the margin the prune leaves.
        config(['mymate.import.job_timeout' => 86400]);
        $run = $this->importRun(ImportStatus::Importing, over: ['started_at' => now()->subHours(30)]);

        $this->artisan('mymate:imports:prune')->assertSuccessful();

        Storage::disk('local')->assertExists($run->stored_path);
        $this->assertSame(ImportStatus::Importing, $run->fresh()->status);
    }

    public function test_prune_gives_up_on_no_run_when_imports_have_no_time_limit(): void
    {
        config(['mymate.import.job_timeout' => 0]); // unlimited: nothing says it can't still be going
        $run = $this->importRun(ImportStatus::Importing, over: ['started_at' => now()->subDays(3)]);

        $this->artisan('mymate:imports:prune')->assertSuccessful();

        Storage::disk('local')->assertExists($run->stored_path);
        $this->assertSame(ImportStatus::Importing, $run->fresh()->status);
    }

    public function test_prune_removes_an_old_folder_that_belongs_to_no_run(): void
    {
        // e.g. its import_runs row went in a factory reset.
        $this->writeCsvs('imports/orphan-old');
        $this->writeCsvs('imports/orphan-new');
        touch(Storage::disk('local')->path('imports/orphan-old'), now()->subHours(25)->getTimestamp());
        touch(Storage::disk('local')->path('imports/orphan-old/export'), now()->subHours(25)->getTimestamp());
        foreach (Storage::disk('local')->files('imports/orphan-old/export') as $file) {
            touch(Storage::disk('local')->path($file), now()->subHours(25)->getTimestamp());
        }

        $this->artisan('mymate:imports:prune')->assertSuccessful();

        Storage::disk('local')->assertMissing('imports/orphan-old');
        // Might be an upload whose run row is about to be written.
        Storage::disk('local')->assertExists('imports/orphan-new/export/credentials.csv');
    }

    public function test_the_prune_is_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'mymate:imports:prune'));

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events->first()->expression);
    }
}

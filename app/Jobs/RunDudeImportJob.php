<?php

namespace App\Jobs;

use App\Actions\Import\DeleteImportFiles;
use App\Actions\Import\ExtractDudeDatabase;
use App\Actions\Import\ImportDudeDatabase;
use App\Enums\ImportStatus;
use App\Exceptions\ImportCancelled;
use App\Models\ImportRun;
use App\Support\EngineLog;
use App\Support\ImportProgress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Run one Dude import end-to-end off the request: extract CSVs (Python), then upsert
 * into My Mate. tries=1 - an import is not safe to blindly retry; failures surface on
 * the ImportRun row for the UI. Runs on the isolated `import` queue (heavy + slow).
 */
class RunDudeImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public int $importRunId)
    {
        // Whole-job ceiling (extract + import). Generous by default so a large history
        // import - which the operator can grant a long extraction window - isn't killed
        // by the worker before it finishes. See mymate.import.job_timeout.
        $this->timeout = (int) config('mymate.import.job_timeout', 21600);
    }

    public function handle(ExtractDudeDatabase $extract, ImportDudeDatabase $import): void
    {
        $run = ImportRun::find($this->importRunId);
        if ($run === null) {
            return;
        }
        // Already finished - typically cancelled while it was still queued. Nothing to run, but
        // the upload must not be left behind.
        if ($run->status->isTerminal()) {
            $this->cleanup($run);

            return;
        }

        // A cancel that arrived while still queued - honour it before any work.
        if ($run->cancel_requested) {
            $run->forceFill(['status' => ImportStatus::Cancelled, 'finished_at' => now()])->save();
            $this->cleanup($run);

            return;
        }

        $progress = new ImportProgress($run);
        $run->forceFill([
            'status' => ImportStatus::Extracting, 'started_at' => now(),
            'stage' => 'Extracting CSVs from database',
            'progress' => ['percent' => 0, 'detail' => null, 'eta_seconds' => null],
        ])->save();

        try {
            // Resolve via the same disk the upload was stored on. The `local` disk root
            // is storage/app/private (Laravel 11+), so a naive storage_path('app/'.$path)
            // would miss the /private segment and fail with "Dude database not found".
            $exportDir = $extract(Storage::disk('local')->path($run->stored_path), $run->include_history, $run->extract_timeout);
            $progress->checkCancelled(); // can't interrupt Python, but stop before importing

            $run->markStatus(ImportStatus::Importing);
            $summary = $import($run, $exportDir, $progress);

            $run->forceFill([
                'status' => ImportStatus::Completed,
                'stage' => 'Completed',
                'progress' => ['percent' => 100, 'detail' => null, 'eta_seconds' => 0],
                'summary' => $summary,
                'finished_at' => now(),
            ])->save();

            EngineLog::debug('import: completed', ['run' => $run->id, 'summary' => $summary]);
            $this->cleanup($run);
        } catch (ImportCancelled) {
            // Clean stop: config changes rolled back inside the transaction; any
            // history rows already written are valid (non-corrupting) partial data.
            $run->forceFill([
                'status' => ImportStatus::Cancelled,
                'stage' => 'Cancelled',
                'finished_at' => now(),
            ])->save();
            EngineLog::debug('import: cancelled', ['run' => $run->id]);
            $this->cleanup($run);
        } catch (\Throwable $e) {
            // The row gets a short operator-facing message; the detail goes to the log only.
            $run->markFailed($e);
            EngineLog::warning('import: failed', ['run' => $run->id, 'error' => $e->getMessage()]);
            $this->cleanup($run);

            throw $e;
        }
    }

    /**
     * The queue's verdict on a job that handle() could not see through: the worker hit the job
     * timeout, or was killed and the job was found abandoned. (It is also called after handle()
     * rethrows, when there is nothing left to do.) Without this the run stayed "importing" for
     * good and its files were never removed.
     */
    public function failed(?\Throwable $e): void
    {
        $run = ImportRun::find($this->importRunId);
        if ($run === null) {
            return;
        }

        if (! $run->status->isTerminal()) {
            $run->markFailed(ImportRun::DID_NOT_FINISH);
            EngineLog::warning('import: did not finish', ['run' => $run->id, 'error' => $e?->getMessage()]);
        }
        $this->cleanup($run);
    }

    /**
     * Remove the uploaded .db + extracted CSVs. Called on every way out - they hold the Dude
     * device logins in clear text, so a failed or cancelled run must not leave them behind.
     */
    private function cleanup(ImportRun $run): void
    {
        app(DeleteImportFiles::class)($run);
    }
}

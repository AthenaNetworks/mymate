<?php

namespace App\Console\Commands;

use App\Actions\Import\DeleteImportFiles;
use App\Enums\ImportStatus;
use App\Models\ImportRun;
use App\Support\EngineLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Sweep storage/app/private/imports/ for Dude uploads that outlived their run. Each folder
 * holds a dude.db and, once extracted, CSVs with every device login and SNMP community in clear
 * text. The import job removes its own folder however it ends; this catches what it couldn't -
 * a worker killed outright, a queue that lost the job, folders left by older versions (which
 * only cleaned up after a success). Runs hourly from the scheduler.
 *
 * A folder goes when its run has finished, or when the run can no longer be in progress:
 *
 *  - finished (completed / failed / cancelled): at once.
 *  - unfinished and older than the abandon age - a day, or twice the job timeout if that is
 *    longer: the run is marked failed first, then its files go. The queue worker kills an import
 *    at `mymate.import.job_timeout` (6 h by default) and the queue hands a killed job back five
 *    minutes later, so a run that started two timeouts ago is not running anywhere. One still
 *    queued after that long would need several full-length imports ahead of it on the
 *    one-at-a-time import queue; it is treated as lost, and because it is marked failed before
 *    anything is deleted, a job that does turn up later finds a finished run and does nothing.
 *  - no run at all (its row went in a factory reset, say): once the folder is that old too.
 *
 * So the files of a run that is queued or running are never removed from under it.
 */
class PruneImportFilesCommand extends Command
{
    protected $signature = 'mymate:imports:prune';

    protected $description = 'Remove uploaded Dude databases and extracted CSVs left behind by finished or abandoned imports';

    public function handle(DeleteImportFiles $deleteFiles): int
    {
        $cutoff = now()->subSeconds(self::abandonAfterSeconds());
        $disk = Storage::disk('local');
        $removed = 0;

        // Runs that can no longer be in progress: fail them, so their folders go below. One
        // conditional update, so a run that finishes or starts at this very moment is not caught.
        // With the job timeout switched off (0) nothing bounds a run, so none is ever given up on.
        // Web uploads only - a CLI import runs outside the queue, with no timeout and no files here.
        if ((int) config('mymate.import.job_timeout', 21600) > 0) {
            $abandoned = ImportRun::query()
                ->where('stored_path', 'like', 'imports/%')
                ->whereNotIn('status', [ImportStatus::Completed->value, ImportStatus::Failed->value, ImportStatus::Cancelled->value])
                ->whereRaw('coalesce(started_at, created_at) < ?', [$cutoff])
                ->update([
                    'status' => ImportStatus::Failed->value,
                    'stage' => 'Failed',
                    'error' => ImportRun::DID_NOT_FINISH,
                    'finished_at' => now(),
                ]);
            if ($abandoned > 0) {
                EngineLog::warning('import: abandoned runs marked failed', ['count' => $abandoned]);
            }
        }

        foreach ($disk->directories('imports') as $dir) {
            $run = ImportRun::where('stored_path', $dir.'/dude.db')->first();

            if ($run !== null) {
                if (! $run->status->isTerminal()) {
                    continue; // queued or running - its files are in use
                }
                $deleteFiles($run);
            } elseif (self::lastTouched($disk->path($dir))->lt($cutoff)) {
                $disk->deleteDirectory($dir);
            }

            if (! $disk->directoryExists($dir)) {
                $removed++;
            }
        }

        $this->info("Removed {$removed} leftover import folder(s).");

        return self::SUCCESS;
    }

    /** How long after it started (or was queued) an unfinished run - or a stray folder - is given up on. */
    private static function abandonAfterSeconds(): int
    {
        return max(86400, 2 * (int) config('mymate.import.job_timeout', 21600));
    }

    /** The newest modification time of a folder or anything directly inside it or its export/. */
    private static function lastTouched(string $path): Carbon
    {
        $newest = 0;
        foreach ([$path, ...(glob($path.'/{,export/}*', GLOB_BRACE) ?: [])] as $entry) {
            $newest = max($newest, (int) @filemtime($entry));
        }

        return Carbon::createFromTimestamp($newest);
    }
}

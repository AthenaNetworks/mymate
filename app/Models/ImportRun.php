<?php

namespace App\Models;

use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

/**
 * One Dude-database import. The controller creates it (pending), the job moves it
 * through extracting -> importing -> completed/failed and writes the `summary`.
 *
 * @property ImportStatus $status
 * @property ImportMode $mode
 */
class ImportRun extends Model
{
    protected $fillable = [
        'original_filename', 'stored_path', 'mode', 'include_history', 'extract_timeout',
        'status', 'stage', 'progress', 'cancel_requested',
        'summary', 'error', 'user_id', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'mode' => ImportMode::class,
        'status' => ImportStatus::class,
        'include_history' => 'boolean',
        'extract_timeout' => 'integer',
        'cancel_requested' => 'boolean',
        'progress' => 'array',
        'summary' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** The uploaded .db path is server-internal - never expose it to the API. */
    protected $hidden = ['stored_path'];

    /** Shown when a run died without reporting why: its worker timed out or was stopped. */
    public const DID_NOT_FINISH = 'The import did not finish: it ran out of time or its worker stopped. Upload the database again to retry.';

    public function markStatus(ImportStatus $status): void
    {
        $this->forceFill(['status' => $status])->save();
    }

    /**
     * Record a failure. `error` is shown to every operator who can open the import screen, and an
     * exception's text can carry absolute server paths, the extractor's stderr or a failed SQL
     * statement with its values - so pass a Throwable and the row gets a short message saying
     * where it stopped; the caller logs the detail.
     */
    public function markFailed(Throwable|string $reason): void
    {
        // Worked out first: it reads the status and stage the run was in when it stopped.
        $error = is_string($reason) ? $reason : $this->failureMessage($reason);

        $this->forceFill([
            'error' => $error,
            'status' => ImportStatus::Failed,
            'stage' => 'Failed',
            'finished_at' => now(),
        ])->save();
    }

    private function failureMessage(Throwable $e): string
    {
        if ($e instanceof ProcessTimedOutException) {
            return 'Reading the database took longer than the extraction time limit. Raise the limit and try again.';
        }
        if ($this->status === ImportStatus::Extracting) {
            return 'The database could not be read - is it a Dude database (dude.db)? The details are in the server log.';
        }

        // The stage is one of the importer's own fixed labels ("Importing devices", ...).
        $where = filled($this->stage) && $this->stage !== 'Failed' ? ' while '.lcfirst($this->stage) : '';

        return "The import failed{$where}. The details are in the server log.";
    }
}

<?php

namespace App\Actions\Import;

use App\Models\ImportRun;
use App\Support\EngineLog;
use Illuminate\Support\Facades\Storage;

/**
 * Remove everything a web-uploaded Dude import left on disk: the dude.db and the CSVs extracted
 * next to it. export/credentials.csv and snmp_profiles.csv hold every device login and SNMP
 * community in clear text, so the folder must not outlive the run - however the run ended.
 *
 * Only ever removes a run's own folder under imports/ on the private disk. A CLI import
 * (`mymate:dude-import`) reads the operator's own file where it lies, and that is left alone.
 */
class DeleteImportFiles
{
    public function __invoke(ImportRun $run): void
    {
        $dir = self::directoryOf($run);
        if ($dir === null) {
            return;
        }

        $disk = Storage::disk('local');
        $disk->deleteDirectory($dir);

        if ($disk->directoryExists($dir)) {
            // The scheduled prune (mymate:imports:prune) will try again.
            EngineLog::warning('import: could not remove the uploaded files', ['run' => $run->id]);
        }
    }

    /** The run's folder ("imports/<uuid>"), or null when its database isn't one we stored. */
    public static function directoryOf(ImportRun $run): ?string
    {
        return preg_match('#^(imports/[A-Za-z0-9_-]+)/dude\.db$#', (string) $run->stored_path, $m) === 1 ? $m[1] : null;
    }
}

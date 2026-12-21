<?php

namespace App\Actions\Alerts\Graphs;

use App\Support\EngineLog;
use Symfony\Component\Process\Process;

/**
 * SVG to PNG with the resvg binary (mail clients can't show SVG). It takes a few milliseconds.
 * Our own SVG goes in on stdin and the picture comes back on stdout, so nothing touches the disk.
 */
class SvgToPng
{
    /** Pixels per SVG unit: twice, so it stays sharp on a high-density screen. */
    private const ZOOM = '2';

    public function available(): bool
    {
        return $this->binary() !== null;
    }

    /** The PNG bytes, or null when resvg is missing or fails (which is logged). */
    public function __invoke(string $svg): ?string
    {
        $binary = $this->binary();
        if ($binary === null) {
            return null;
        }
        try {
            $process = new Process([$binary, '--zoom', self::ZOOM, '--sans-serif-family', 'DejaVu Sans', '-', '-c'], null, null, $svg, 10);
            $process->mustRun();
            $png = $process->getOutput();

            return str_starts_with($png, "\x89PNG") ? $png : null;
        } catch (\Throwable $e) {
            EngineLog::warning('alert: a graph could not be drawn', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }
    }

    private function binary(): ?string
    {
        $configured = config('mymate.alert_graphs.resvg');
        foreach ($configured ? [$configured] : ['/usr/local/bin/resvg', '/usr/bin/resvg'] as $path) {
            if (is_string($path) && @is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}

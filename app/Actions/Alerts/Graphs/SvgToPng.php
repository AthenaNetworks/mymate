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

    /**
     * The same picture in a few kilobytes, for a message with a tight size limit: half the pixels
     * and only the chart's own colours (needs PHP's gd; without it, the full picture).
     */
    public function small(string $svg): ?string
    {
        $png = ($this)($svg);
        $full = $png !== null && function_exists('imagecreatefromstring') ? @imagecreatefromstring($png) : false;
        if ($full === false) {
            return $png;
        }
        [$w, $h] = [intdiv(imagesx($full), 2), intdiv(imagesy($full), 2)];
        $half = imagecreatetruecolor($w, $h);
        imagecopyresampled($half, $full, 0, 0, 0, 0, $w, $h, imagesx($full), imagesy($full));
        // A palette picked from the picture would merge the pale shades, which carry meaning.
        $small = imagecreate($w, $h);
        foreach (ChartSvg::PALETTE as $rgb) {
            imagecolorallocate($small, ...sscanf($rgb, '#%2x%2x%2x'));
        }
        imagecopy($small, $half, 0, 0, 0, 0, $w, $h);
        ob_start();
        imagepng($small, null, 9);

        return (string) ob_get_clean();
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

<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The ?from&to window of a recent-history chart endpoint. Defaults to the last
 * `history.default_window` seconds up to now when either is left out.
 */
trait ResolvesSampleWindow
{
    /** @return array{0: Carbon, 1: Carbon} [from, to] */
    private function window(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $to = isset($validated['to']) ? Carbon::parse($validated['to']) : now();
        $from = isset($validated['from'])
            ? Carbon::parse($validated['from'])
            : $to->copy()->subSeconds((int) config('mymate.history.default_window', 3600));

        return [$from, $to];
    }
}

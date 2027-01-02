<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AlertMessageSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** App-wide settings for formatted alert messages: the time zone their times are written in. */
class AlertMessageSettingController extends Controller
{
    public function show(AlertMessageSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->publicView()]);
    }

    public function update(Request $request, AlertMessageSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'timezone' => ['required', 'string', 'max:64', function (string $attr, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! AlertMessageSettings::validTimezone($value)) {
                    $fail('Choose a time zone from the list.');
                }
            }],
        ]);
        $settings->save($data['timezone']);

        return response()->json(['data' => $settings->publicView()]);
    }
}

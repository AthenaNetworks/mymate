<?php

namespace App\Http\Requests;

use App\Support\AlertSuppressionSettings;
use Illuminate\Validation\Rule;

/** Rules shared by adding and changing alert suppressed devices. */
class AlertSuppressionRules
{
    public const MAX_AT_ONCE = 500;

    private const MIN_MINUTES = 5;

    private const MAX_MINUTES = 30 * 24 * 60;

    /** @return array<string, mixed> */
    public static function rules(bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';

        return [
            // Always a duration, counted from now: nothing stays on the list for good.
            'minutes' => [$need, 'integer', 'min:'.self::MIN_MINUTES, 'max:'.self::MAX_MINUTES],
            'reason' => [$need, 'string', 'max:500'],
            // null = the default list.
            'conditions' => ['sometimes', 'nullable', 'array', 'min:1'],
            'conditions.*' => [Rule::in(AlertSuppressionSettings::choices())],
            'outage_alert' => ['sometimes', 'boolean'],
        ];
    }
}

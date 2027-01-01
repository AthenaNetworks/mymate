<?php

namespace App\Http\Requests;

use App\Enums\DeviceType;
use App\Support\DeviceScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validation for a targeting `scope` (alert policies, maintenance windows, custom sensors), in
 * either shape App\Support\DeviceScope reads: the original single choice (`type` + its field), or
 * combinations with exclusions (`type: combination` with `include` / `exclude`; the type may be left
 * out). The two can't be mixed in one scope.
 * Shared so the three features can't drift apart.
 */
final class ScopeRules
{
    /** Big enough for any real selection, small enough that a request can't be a denial of service. */
    private const MAX_DEVICES = 5000;

    private const MAX_MAPS = 1000;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        $rules = [
            'scope' => ['nullable', 'array'],
            // The original single-choice shape.
            'scope.type' => ['nullable', Rule::in(['all', 'device_type', 'map', 'devices', 'combination'])],
            'scope.device_type' => ['nullable', 'required_if:scope.type,device_type', Rule::enum(DeviceType::class)],
            'scope.map_id' => ['nullable', 'required_if:scope.type,map', 'integer', 'exists:maps,id'],
            'scope.device_ids' => ['nullable', 'required_if:scope.type,devices', 'array', 'max:'.self::MAX_DEVICES],
            'scope.device_ids.*' => ['integer', 'exists:devices,id'],
        ];

        // Combinations: the same fields on each side.
        foreach (['include', 'exclude'] as $side) {
            $rules += [
                "scope.{$side}" => ['sometimes', 'array', 'prohibited_if:scope.type,all,device_type,map,devices'],
                "scope.{$side}.device_types" => ['sometimes', 'array', 'max:'.count(DeviceType::cases())],
                "scope.{$side}.device_types.*" => ['distinct', Rule::enum(DeviceType::class)],
                "scope.{$side}.map_ids" => ['sometimes', 'array', 'max:'.self::MAX_MAPS],
                "scope.{$side}.map_ids.*" => ['integer', 'distinct', 'exists:maps,id'],
                "scope.{$side}.submaps" => ['sometimes', 'boolean'],
                "scope.{$side}.device_ids" => ['sometimes', 'array', 'max:'.self::MAX_DEVICES],
                "scope.{$side}.device_ids.*" => ['integer', 'distinct', 'exists:devices,id'],
            ];
        }

        return $rules;
    }

    /**
     * A scope sent as JSON in the query string (`?scope={"exclude":{"device_types":["unknown"]}}`),
     * for GET pages that filter by one (the Availability page, a map's availability report):
     * validated like a stored scope and normalised. Null when absent or empty.
     *
     * @return array<string, mixed>|null
     *
     * @throws ValidationException
     */
    public static function fromQuery(Request $request): ?array
    {
        $raw = $request->query('scope');
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            throw ValidationException::withMessages(['scope' => 'The scope must be a JSON object.']);
        }
        Validator::make(['scope' => $decoded], self::rules())->validate();

        return DeviceScope::normalize($decoded);
    }
}

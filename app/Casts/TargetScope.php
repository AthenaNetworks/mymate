<?php

namespace App\Casts;

use App\Support\DeviceScope;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved targeting scope (alert policies, maintenance windows, custom sensors). It reads and
 * writes as the plain scope App\Support\DeviceScope describes; only a scope that uses sites is
 * stored differently.
 *
 * A release from before sites were supported ignores `site_ids`. Rolled back to one, a policy for
 * one site would alert on every device, and a maintenance window for one site would silence them
 * all. So such a scope is stored as the devices it matched when it was saved, a shape every release
 * reads, with the real rules beside them:
 *
 *     {type: devices, device_ids: [...], rules: {include, exclude}}
 *
 * This release reads `rules` and ignores the list, so it still follows devices joining and leaving
 * the site.
 *
 * @implements CastsAttributes<array<string, mixed>, array<string, mixed>>
 */
final class TargetScope implements CastsAttributes
{
    /** @return array<string, mixed>|null */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $scope = is_string($value) ? json_decode($value, true) : null;
        if (! is_array($scope)) {
            return null;
        }

        return is_array($scope['rules'] ?? null) ? ['type' => 'combination'] + $scope['rules'] : $scope;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        if (DeviceScope::usesSites($value)) {
            $value = [
                'type' => 'devices',
                'device_ids' => DeviceScope::resolve($value) ?? [],
                'rules' => array_intersect_key($value, ['include' => true, 'exclude' => true]),
            ];
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}

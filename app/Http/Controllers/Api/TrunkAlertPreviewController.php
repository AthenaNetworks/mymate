<?php

namespace App\Http\Controllers\Api;

use App\Actions\Alerts\TrunkAlerts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Alert\TrunkAlertPreviewRequest;
use App\Support\DeviceScope;
use App\Support\InterfaceFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/alert-policies/trunk-preview - the trunks a trunk_ports policy with this scope and
 * filter would report now, so ones that are meant to run on fewer ports can be told so before the
 * policy is switched on. Nothing is saved.
 */
class TrunkAlertPreviewController extends Controller
{
    public function __invoke(TrunkAlertPreviewRequest $request, TrunkAlerts $alerts): JsonResponse
    {
        ['ids' => $ids, 'except' => $except] = DeviceScope::resolveParts(DeviceScope::normalize($request->validated('scope')));

        return response()->json(['data' => $alerts->preview(
            function (Builder $query, string $column) use ($ids, $except): void {
                if ($except !== null) {
                    $query->whereIntegerNotInRaw($column, $except);
                } elseif ($ids !== null) {
                    $query->whereIntegerInRaw($column, $ids);
                }
            },
            InterfaceFilter::fromParams($request->validated('params') ?? []),
        )]);
    }
}

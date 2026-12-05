<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Changes made through limited roles (GitHub #122), newest first. Admin-only: it names operators
 * and devices across the whole fleet. `since` lets a scheduled report pick up where it left off.
 */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'user_id' => ['sometimes', 'integer'],
            'action' => ['sometimes', 'string', Rule::in(Permissions::writeKeys())],
            'subject_type' => ['sometimes', 'string', 'max:50'],
            'subject_id' => ['sometimes', 'integer'],
            'since' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $page = AuditLog::query()
            ->when(isset($filters['user_id']), fn ($q) => $q->where('user_id', $filters['user_id']))
            ->when(isset($filters['action']), fn ($q) => $q->where('action', $filters['action']))
            ->when(isset($filters['subject_type']), fn ($q) => $q->where('subject_type', $filters['subject_type']))
            ->when(isset($filters['subject_id']), fn ($q) => $q->where('subject_id', $filters['subject_id']))
            // Stored in UTC without a zone, so honour any offset on `since` before comparing.
            ->when(isset($filters['since']), fn ($q) => $q->where('created_at', '>=', CarbonImmutable::parse($filters['since'])->utc()))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50));

        return response()->json([
            'data' => collect($page->items())->map(fn (AuditLog $a) => [
                'id' => $a->id,
                'user_id' => $a->user_id,
                'user_name' => $a->user_name,
                'action' => $a->action,
                'subject_type' => $a->subject_type,
                'subject_id' => $a->subject_id,
                'subject_name' => $a->subject_name,
                'changes' => $a->changes,
                'role_ids' => $a->role_ids ?? [],
                'ip' => $a->ip,
                'created_at' => $a->created_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}

<?php

namespace App\Actions\Audit;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Record a change made through a limited role (GitHub #122). Admins aren't acting under one, so
 * their changes aren't recorded here, and neither is a save that changed nothing.
 */
class RecordAudit
{
    /** @param  array<string, array{from: mixed, to: mixed}>  $changes */
    public function __invoke(User $actor, string $permission, Model $subject, array $changes, ?string $ip): ?AuditLog
    {
        if ($actor->isAdmin() || $changes === []) {
            return null;
        }

        return AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name,
            'action' => $permission,
            'subject_type' => Str::singular($subject->getTable()),
            'subject_id' => $subject->getKey(),
            'subject_name' => $subject->getAttribute('name'),
            'changes' => $changes,
            // Only the roles that cover this subject, not every role holding the permission.
            'role_ids' => ($subject instanceof Device
                ? $actor->rolesGrantingOnDevice($permission, $subject)
                : $actor->rolesGranting($permission))->pluck('id')->all(),
            'ip' => $ip,
        ]);
    }

    /**
     * The fields that changed, as {field: {from, to}}.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $field => $to) {
            $from = $before[$field] ?? null;
            if ($from !== $to) {
                $out[$field] = ['from' => $from, 'to' => $to];
            }
        }

        return $out;
    }
}

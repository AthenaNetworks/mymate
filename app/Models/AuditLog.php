<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change made by an operator through a limited role (GitHub #122): who, what, to which record,
 * the values before and after, and the roles that allowed it. Append-only. The operator's name and
 * the subject's name are copied in, so a row still reads right after either is renamed or deleted.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'user_name', 'action', 'subject_type', 'subject_id', 'subject_name', 'changes', 'role_ids', 'ip'];

    protected $casts = [
        'changes' => 'array',
        'role_ids' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

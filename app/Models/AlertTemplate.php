<?php

namespace App\Models;

use App\Actions\Alerts\Messages\TemplateContent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named alert message template: Markdown with Liquid placeholders. `content` holds the
 * versions ({@see TemplateContent}); transports point at it.
 */
class AlertTemplate extends Model
{
    protected $fillable = ['name', 'description', 'content'];

    protected $casts = [
        'content' => 'array',
    ];

    public function transports(): HasMany
    {
        return $this->hasMany(AlertTransport::class);
    }
}

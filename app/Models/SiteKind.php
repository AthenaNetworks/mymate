<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A kind of site (Tower, Office, Data center ...), defined by admins in Settings. Sites store the
 * kind's `key`, which never changes once created, so renaming a kind is just its label. A kind is
 * only a label: nothing behaves differently per kind. `other` is the fallback and can't be removed.
 */
class SiteKind extends Model
{
    public const OTHER = 'other';

    protected $fillable = ['key', 'label', 'sort'];

    protected $casts = ['sort' => 'integer'];

    /** The kind a CSV value names, by key or label (any case), else Other. */
    public static function parse(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));
        if ($value === '') {
            return self::OTHER;
        }
        foreach (self::query()->get(['key', 'label']) as $kind) {
            if ($kind->key === $value || mb_strtolower($kind->label) === $value) {
                return $kind->key;
            }
        }

        return self::OTHER;
    }

    /** A new, unused key from a label: "Data center" gives data_center (16 characters at most). */
    public static function keyFor(string $label): string
    {
        $base = Str::limit(Str::slug($label, '_'), 16, '') ?: 'kind';
        $key = $base;
        for ($i = 2; self::query()->where('key', $key)->exists(); $i++) {
            $key = Str::limit($base, 16 - strlen((string) $i) - 1, '').'_'.$i;
        }

        return $key;
    }
}

<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\AlertCondition;

/**
 * The shape of a template's `content`:
 *
 *     {"versions": {"general": {"alert": {"subject", "body", "short"}, "recovery": {...}},
 *                   "device_down": {...}, ...}}
 *
 * `general` is required; any alert condition may have its own version, used in place of
 * `general` for alerts of that condition. Within a version, an empty short line falls back to
 * the subject.
 */
final class TemplateContent
{
    public const FIELDS = ['subject', 'body', 'short'];

    public const SUBJECT_MAX = 500;

    public const BODY_MAX = 20000;

    public const SHORT_MAX = 1000;

    /** The version keys a template may hold: general, then one per alert condition. @return list<string> */
    public static function versionKeys(): array
    {
        return ['general', ...array_map(fn (AlertCondition $c) => $c->value, AlertCondition::cases())];
    }

    /**
     * The subject, body and short line to use for one alert.
     *
     * @param  array<string, mixed>  $content
     * @return array{subject: string, body: string, short: string, version: string}
     */
    public static function pick(array $content, ?string $condition, bool $recovery): array
    {
        $versions = is_array($content['versions'] ?? null) ? $content['versions'] : [];
        $key = $condition !== null && isset($versions[$condition]) && is_array($versions[$condition]) ? $condition : 'general';
        $half = $recovery ? 'recovery' : 'alert';
        // A half left empty uses General's; if that is empty too, the built-in template's.
        if (self::blank($versions[$key][$half] ?? null)) {
            $key = 'general';
        }
        $part = $versions[$key][$half] ?? null;
        if (self::blank($part)) {
            $builtin = BuiltinTemplate::content()['versions'];
            $part = ($builtin[$condition ?? 'general'] ?? $builtin['general'])[$half];
        }

        return [
            'subject' => self::str($part['subject'] ?? ''),
            'body' => self::str($part['body'] ?? ''),
            'short' => self::str($part['short'] ?? ''),
            'version' => $key,
        ];
    }

    /**
     * Keep only the known keys and string values, so stored content is always well formed.
     *
     * @param  array<string, mixed>  $content
     * @return array{versions: array<string, array{alert: array<string, string>, recovery: array<string, string>}>}
     */
    public static function normalise(array $content): array
    {
        $out = [];
        $versions = is_array($content['versions'] ?? null) ? $content['versions'] : [];
        foreach (self::versionKeys() as $key) {
            if (! isset($versions[$key]) || ! is_array($versions[$key])) {
                continue;
            }
            foreach (['alert', 'recovery'] as $which) {
                $part = is_array($versions[$key][$which] ?? null) ? $versions[$key][$which] : [];
                foreach (self::FIELDS as $field) {
                    $out[$key][$which][$field] = self::str($part[$field] ?? '');
                }
            }
        }

        return ['versions' => $out];
    }

    private static function blank(mixed $part): bool
    {
        return ! is_array($part) || (trim(self::str($part['subject'] ?? '')) === '' && trim(self::str($part['body'] ?? '')) === '');
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? str_replace("\r\n", "\n", $value) : '';
    }
}

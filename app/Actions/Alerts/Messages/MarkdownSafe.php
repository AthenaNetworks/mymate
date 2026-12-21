<?php

namespace App\Actions\Alerts\Messages;

/**
 * Escapes the text in an alert context for a Markdown body. Device names, site names and alert
 * messages come from the network (an SNMP sysName, a syslog line), so a name like
 * `[click](http://...)` or `**x**` must print as written, not become a link or bold text. What
 * could format is backslash-escaped (CommonMark removes the backslash when it renders). URLs we
 * build ourselves are left alone, so they work inside `[text](...)`, and so are our own fixed
 * words (an alert kind, a status), so a template can compare them.
 */
final class MarkdownSafe
{
    /** Keys holding our own fixed values, never text from the network. */
    private const FIXED = ['kind', 'status', 'type', 'timezone'];

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public static function context(array $context): array
    {
        return self::walk($context);
    }

    public static function text(string $value): string
    {
        // One line, so a value can't start a new Markdown block part way through.
        $value = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $value));
        // Characters that format anywhere. Hyphens, dots and underscores inside a word can't, and
        // are left alone so an IP address or a name still reads right inside `code`.
        $value = (string) preg_replace('/[\\\\`*\[\]<>|~&]/', '\\\\$0', $value);
        $value = (string) preg_replace('/(?<![A-Za-z0-9])_|_(?![A-Za-z0-9])/', '\\\\_', $value);
        // Bare links and email addresses, which GitHub-style Markdown links by itself.
        $value = (string) preg_replace(['/:(?=\/\/)/', '/(?<=www)\./i', '/@/'], ['\\\\:', '\\\\.', '\\\\@'], $value);

        // A list item, heading or rule at the start.
        return (string) preg_replace(['/^[-+=#]/', '/^(\d+)([.)])(?=\s|$)/'], ['\\\\$0', '$1\\\\$2'], $value);
    }

    private static function walk(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::walk($v, is_string($k) ? $k : $key);
            }

            return $out;
        }
        if (is_string($value) && ! ($key !== null && str_ends_with($key, 'url')) && ! in_array($key, self::FIXED, true)) {
            return self::text($value);
        }

        return $value;
    }
}

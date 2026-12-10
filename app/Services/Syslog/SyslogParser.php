<?php

namespace App\Services\Syslog;

/**
 * Turns one raw syslog message into the fields we store (FR-41). Pure, no I/O.
 *
 * Handles RFC 5424 (`<PRI>1 TIMESTAMP HOST APP PROCID MSGID [SD] MSG`) and the many shapes of
 * RFC 3164 / "BSD" syslog seen in the wild:
 *   <13>Dec 10 12:00:00 host sshd[123]: Accepted password ...       (Linux)
 *   <30>system,info,account user admin logged in from 10.0.0.5     (RouterOS, no BSD header)
 *   <189>123: Dec 10 12:00:00.123: %LINK-3-UPDOWN: Interface ...   (Cisco IOS)
 *   <13>2026-12-10T12:00:00+10:00 host app: ...                    (rsyslog RFC 3339 time)
 *
 * Nothing is ever rejected: a message we can't make sense of is stored whole, with the
 * facility/severity from its PRI (or user.notice without one). The device's own timestamp is
 * not kept - devices often send no year, no zone or a wrong clock, so we order by receive time.
 */
class SyslogParser
{
    /** Longest message kept, in bytes. Longer ones are cut (on a UTF-8 boundary). */
    public const MAX_MESSAGE_BYTES = 8192;

    private const MONTH_TS = '/^(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) +\d{1,2}(?: \d{4})? \d{2}:\d{2}:\d{2}(?:\.\d+)?(?: \d{4})?(?: [A-Z]{2,5})?:? +/';

    private const ISO_TS = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?:? +/';

    /** A classic tag: "sshd[123]:", "kernel:", "%LINK-3-UPDOWN:". */
    private const TAG = '/^([^\s:\[\]]{1,128})(?:\[[^\]\s]{0,32}\])?: ?/';

    /** RouterOS topics without the BSD header: "system,info,account rest of message". */
    private const ROS_TOPICS = '/^([a-z0-9_-]+(?:,[a-z0-9_-]+)+) /';

    /**
     * @return array{facility:int, severity:int, hostname:?string, program:?string, message:string}
     */
    public function parse(string $raw): array
    {
        $raw = $this->clean($raw);
        $facility = 1;  // user
        $severity = 5;  // notice

        if (preg_match('/^<(\d{1,3})>/', $raw, $m) && (int) $m[1] <= 191) {
            $facility = intdiv((int) $m[1], 8);
            $severity = (int) $m[1] % 8;
            $raw = substr($raw, strlen($m[0]));
        }

        $fields = preg_match('/^1 /', $raw) ? $this->rfc5424(substr($raw, 2)) : null;
        $fields ??= $this->rfc3164($raw);

        return [
            'facility' => $facility,
            'severity' => $severity,
            'hostname' => $this->limit($fields['hostname'], 255),
            'program' => $this->limit($fields['program'], 128),
            'message' => mb_strcut($fields['message'], 0, self::MAX_MESSAGE_BYTES, 'UTF-8'),
        ];
    }

    /** @return array{hostname:?string, program:?string, message:string}|null null if it isn't 5424 after all */
    private function rfc5424(string $rest): ?array
    {
        // TIMESTAMP HOSTNAME APP-NAME PROCID MSGID, each a single token or "-".
        $parts = explode(' ', $rest, 6);
        if (count($parts) < 5) {
            return null;
        }
        [, $host, $app] = $parts;
        $tail = $parts[5] ?? '';

        // STRUCTURED-DATA: "-" or one or more [id k="v" ...] blocks (\] and \" are escapes).
        if (str_starts_with($tail, '-')) {
            $tail = substr($tail, 1);
        } elseif (str_starts_with($tail, '[')) {
            $tail = substr($tail, $this->structuredDataLength($tail));
        }
        $message = ltrim($tail, ' ');
        if (str_starts_with($message, "\u{FEFF}")) {
            $message = substr($message, 3);
        }

        return [
            'hostname' => $host === '-' ? null : $host,
            'program' => $app === '-' ? null : $app,
            'message' => $message,
        ];
    }

    /** Bytes taken by the structured-data blocks at the start of $s. */
    private function structuredDataLength(string $s): int
    {
        $len = strlen($s);
        $i = 0;
        while ($i < $len && $s[$i] === '[') {
            $inQuote = false;
            for ($i++; $i < $len; $i++) {
                $c = $s[$i];
                if ($c === '\\') {
                    $i++;

                    continue;
                }
                if ($c === '"') {
                    $inQuote = ! $inQuote;
                } elseif ($c === ']' && ! $inQuote) {
                    $i++;
                    break;
                }
            }
        }

        return $i;
    }

    /** @return array{hostname:?string, program:?string, message:string} */
    private function rfc3164(string $rest): array
    {
        $hostname = null;

        // Cisco puts a sequence number first ("123: "), and marks an unsynced clock with * or .
        $rest = preg_replace('/^\d+: (?=[*.]?(?:[A-Z][a-z]{2} |\d{4}-))/', '', $rest) ?? $rest;
        $rest = preg_replace('/^[*.](?=[A-Z][a-z]{2} )/', '', $rest) ?? $rest;

        $hadTimestamp = false;
        foreach ([self::MONTH_TS, self::ISO_TS] as $re) {
            if (preg_match($re, $rest, $m)) {
                $rest = substr($rest, strlen($m[0]));
                $hadTimestamp = true;
                break;
            }
        }

        // After a timestamp comes the hostname - unless the next token is already the tag (no
        // hostname sent, e.g. Cisco without "logging origin-id"), or it's the only token.
        if ($hadTimestamp && preg_match('/^(\S+) +(?=\S)/', $rest, $m) && ! str_ends_with($m[1], ':')
            && ! preg_match('/\[[^\]]*\]:?$/', $m[1])) {
            $hostname = $m[1];
            $rest = substr($rest, strlen($m[0]));
        }

        $program = null;
        if (preg_match(self::TAG, $rest, $m)) {
            $program = $m[1];
            $rest = substr($rest, strlen($m[0]));
        } elseif (preg_match(self::ROS_TOPICS, $rest, $m)) {
            $program = $m[1];
            $rest = substr($rest, strlen($m[0]));
        }

        return ['hostname' => $hostname, 'program' => $program, 'message' => $rest];
    }

    /** Valid UTF-8, no control characters (bar tab), no trailing newline/NUL padding. */
    private function clean(string $raw): string
    {
        $raw = mb_scrub($raw, 'UTF-8');
        $raw = preg_replace('/[\x00-\x08\x0A-\x1F\x7F]+/u', ' ', rtrim($raw, "\r\n\0 ")) ?? $raw;

        return $raw;
    }

    private function limit(?string $value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }
}

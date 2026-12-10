<?php

namespace App\Services\Syslog;

/**
 * Splits one TCP syslog stream into messages (RFC 6587). Senders use either octet counting
 * ("57 <34>1 2026-..." - a length, a space, then exactly that many bytes) or a trailing newline
 * (LF, some send NUL). The first byte of each frame tells them apart: a digit can't start a
 * newline-framed message, which always begins with "<".
 *
 * One framer per connection. A frame with no end in sight is cut at MAX_FRAME so a sender that
 * never sends a newline can't make us buffer without limit.
 */
class TcpFramer
{
    public const MAX_FRAME = 65536;

    private string $buffer = '';

    /** @return list<string> the complete messages $data finished */
    public function push(string $data): array
    {
        $this->buffer .= $data;
        $out = [];

        while ($this->buffer !== '') {
            if (preg_match('/^([1-9]\d{0,5}) /', $this->buffer, $m)) {
                $len = (int) $m[1];
                $start = strlen($m[0]);
                if ($len > self::MAX_FRAME) {
                    // Nonsense length: treat the rest as newline framed instead.
                    $this->buffer = substr($this->buffer, $start);

                    continue;
                }
                if (strlen($this->buffer) < $start + $len) {
                    break; // wait for the rest
                }
                $out[] = substr($this->buffer, $start, $len);
                $this->buffer = (string) substr($this->buffer, $start + $len);

                continue;
            }

            $end = strcspn($this->buffer, "\n\0");
            if ($end === strlen($this->buffer)) {
                if ($end >= self::MAX_FRAME) {
                    $out[] = substr($this->buffer, 0, self::MAX_FRAME);
                    $this->buffer = (string) substr($this->buffer, self::MAX_FRAME);

                    continue;
                }
                break; // no delimiter yet
            }
            $frame = rtrim(substr($this->buffer, 0, $end), "\r");
            $this->buffer = (string) substr($this->buffer, $end + 1);
            if ($frame !== '') {
                $out[] = $frame;
            }
        }

        return $out;
    }

    /** Whatever's left when the connection closes, if anything. */
    public function flush(): ?string
    {
        $rest = trim($this->buffer, "\r\n\0 ");
        $this->buffer = '';

        return $rest === '' ? null : $rest;
    }
}

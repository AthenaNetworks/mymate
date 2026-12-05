<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Why an outbound call failed, in a form that is safe to log: what kind of failure it was,
 * never where the request was going.
 *
 * An exception's own message is not safe. A connection failure (DNS, timeout, TLS) names the
 * host and ends with the full request URL - Guzzle appends "for <uri>" - and for a Slack,
 * Teams, Discord or generic webhook the URL is the secret, while Telegram's carries the bot
 * token. An HTTP error's message quotes the start of the response body, and an error page
 * usually repeats the path that was asked for.
 */
class OutboundError
{
    public static function reason(Throwable $e): string
    {
        // The status is the whole story for an HTTP error; the body stays out of the log.
        if ($e instanceof RequestException) {
            return 'HTTP '.$e->response->status();
        }

        // Nothing of a connection failure's message is kept but its kind and cURL's error number
        // (some webhook services put the secret in the host name, which cURL's wording repeats).
        if ($e instanceof ConnectionException) {
            $curl = preg_match('/\bcURL error (\d+)\b/', $e->getMessage(), $m) ? " (cURL error {$m[1]})" : '';

            return 'ConnectionException: '.self::transportFailure($e->getMessage()).$curl;
        }

        return class_basename($e).': '.self::withoutUrls($e->getMessage());
    }

    /** A connection failure reduced to a fixed phrase, so no part of its message gets through. */
    public static function transportFailure(string $message): string
    {
        $message = self::withoutUrls($message); // judge the failure, not words in the address

        if (stripos($message, 'timed out') !== false || stripos($message, 'timeout') !== false) {
            return 'timed out';
        }
        if (stripos($message, 'could not resolve') !== false || stripos($message, 'name resolution') !== false) {
            return 'dns lookup failed';
        }
        if (stripos($message, 'refused') !== false) {
            return 'connection refused';
        }
        if (stripos($message, 'certificate') !== false || stripos($message, 'ssl') !== false) {
            return 'tls error';
        }

        return 'request failed';
    }

    /** The message with anything URL-shaped (`scheme://...`) taken out. */
    public static function withoutUrls(string $message): string
    {
        // Guzzle's pointer to the cURL manual says nothing about this failure - drop it whole.
        $message = preg_replace('#\s*\(see https?://\S+\)#i', '', $message) ?? '';

        return trim(preg_replace('#\b[a-z][a-z0-9+.\-]*://\S+#i', '[url]', $message) ?? '');
    }
}

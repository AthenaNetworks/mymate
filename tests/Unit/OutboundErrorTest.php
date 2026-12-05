<?php

namespace Tests\Unit;

use App\Support\OutboundError;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OutboundErrorTest extends TestCase
{
    /** The exact shape Guzzle gives a connection failure: "cURL error N: ... (see <manual>) for <request URL>". */
    public function test_a_connection_failure_keeps_only_its_kind_and_curl_error_number(): void
    {
        $e = new ConnectionException('cURL error 6: Could not resolve host: secret-subdomain.hooks.example.test '
            .'(see https://curl.se/libcurl/c/libcurl-errors.html) for https://secret-subdomain.hooks.example.test/bot123456:SECRET/sendMessage?x=1');

        $this->assertSame('ConnectionException: dns lookup failed (cURL error 6)', OutboundError::reason($e));
    }

    public function test_connection_failures_map_to_fixed_phrases(): void
    {
        $this->assertSame('timed out', OutboundError::transportFailure('cURL error 28: Operation timed out after 5001 milliseconds'));
        $this->assertSame('dns lookup failed', OutboundError::transportFailure('cURL error 6: Could not resolve host: example.test'));
        $this->assertSame('connection refused', OutboundError::transportFailure('Failed to connect to 10.0.0.5 port 80: Connection refused'));
        $this->assertSame('tls error', OutboundError::transportFailure('cURL error 60: SSL certificate problem: self-signed certificate'));
        $this->assertSame('request failed', OutboundError::transportFailure('cURL error 52: Empty reply from server'));
        // Words in the address are not the reason.
        $this->assertSame('request failed', OutboundError::transportFailure('cURL error 52: Empty reply from server for https://ssl-timeout.example.test/refused'));
    }

    public function test_an_http_error_is_reduced_to_its_status(): void
    {
        $e = new RequestException(new Response(new Psr7Response(404, [], 'The requested URL /hooks/SECRET was not found.')));

        $this->assertSame('HTTP 404', OutboundError::reason($e));
    }

    public function test_our_own_wording_is_kept(): void
    {
        $this->assertSame(
            'RuntimeException: Webhook target is not a safe outbound destination.',
            OutboundError::reason(new RuntimeException('Webhook target is not a safe outbound destination.')),
        );
    }

    public function test_every_url_shaped_part_is_removed_whatever_the_scheme(): void
    {
        $this->assertSame('tried [url] then [url] and [url]', OutboundError::withoutUrls(
            'tried HTTPS://hooks.example.test/a/SECRET then http://10.0.0.5:8080/b?token=SECRET and smtp://user:SECRET@mail.example.test',
        ));
        $this->assertStringNotContainsString('SECRET', OutboundError::withoutUrls('failed for https://discord.example.test/api/webhooks/1/SECRET.'));
    }
}

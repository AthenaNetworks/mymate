<?php

namespace Tests\Unit;

use App\Rules\ManageableIp;
use App\Support\OutboundHostGuard;
use PHPUnit\Framework\TestCase;

/** A device's management IP, judged with the outbound guard's idea of a routable address. */
class ManageableIpTest extends TestCase
{
    private function passes(mixed $value): bool
    {
        $ok = true;
        (new ManageableIp)->validate('mgmt_ip', $value, function () use (&$ok): void {
            $ok = false;
        });

        return $ok;
    }

    public function test_private_and_public_addresses_pass(): void
    {
        foreach (['10.0.0.5', '192.168.88.1', '8.8.8.8', '100.64.0.7', 'fc00::1', '2001:4860:4860::8888'] as $ip) {
            $this->assertTrue($this->passes($ip), $ip);
        }
    }

    public function test_loopback_link_local_multicast_reserved_and_metadata_addresses_fail(): void
    {
        foreach (['127.0.0.1', '::1', '169.254.169.254', 'fe80::1', '224.0.0.1', '0.0.0.0', '240.0.0.1', '100.100.100.200', 'fd00:ec2::254'] as $ip) {
            $this->assertFalse($this->passes($ip), $ip);
        }
    }

    /** One device, one spelling: the IPv4-mapped form is refused even for an address that would pass. */
    public function test_the_ipv4_mapped_spelling_fails_whatever_it_maps_to(): void
    {
        $this->assertFalse($this->passes('::ffff:10.0.0.5'));
        $this->assertFalse($this->passes('::ffff:a00:5'));
        $this->assertFalse($this->passes('::ffff:127.0.0.1'));
    }

    /** Anything that isn't an address is the `ip` rule's to report - and is never looked up. */
    public function test_a_value_that_is_not_an_address_is_left_to_the_ip_rule(): void
    {
        OutboundHostGuard::resolveUsing(function (): array {
            $this->fail('A management IP was looked up as a host name.');
        });

        try {
            $this->assertTrue($this->passes('localhost'));
            $this->assertTrue($this->passes('router.example.test'));
            $this->assertTrue($this->passes(''));
            $this->assertTrue($this->passes(null));
        } finally {
            OutboundHostGuard::resolveUsing(null);
        }
    }
}

<?php

namespace Tests\Unit;

use App\Services\Polling\PortStats;
use App\Services\Polling\RateCalculator;
use App\Services\Polling\SnmpThroughputDriver;
use PHPUnit\Framework\TestCase;

class SnmpCounterValueTest extends TestCase
{
    public function test_counters_that_fit_in_an_int_are_kept(): void
    {
        $this->assertSame(0, SnmpThroughputDriver::counterValue('0'));
        $this->assertSame(1234, SnmpThroughputDriver::counterValue('1234'));
        $this->assertSame(1234, SnmpThroughputDriver::counterValue(' 1234 '));
        $this->assertSame(PHP_INT_MAX, SnmpThroughputDriver::counterValue((string) PHP_INT_MAX));
        $this->assertSame(PHP_INT_MAX, SnmpThroughputDriver::counterValue('0'.PHP_INT_MAX));
        $this->assertSame(55, SnmpThroughputDriver::counterValue(55));
    }

    public function test_values_past_php_int_max_or_not_counters_are_left_out(): void
    {
        $this->assertNull(SnmpThroughputDriver::counterValue('18446744073709551615')); // all-ones Counter64
        $this->assertNull(SnmpThroughputDriver::counterValue('9223372036854775808'));  // PHP_INT_MAX + 1
        $this->assertNull(SnmpThroughputDriver::counterValue('-1'));
        $this->assertNull(SnmpThroughputDriver::counterValue('1.5'));
        $this->assertNull(SnmpThroughputDriver::counterValue(''));
        $this->assertNull(SnmpThroughputDriver::counterValue('No Such Instance'));
        $this->assertNull(SnmpThroughputDriver::counterValue(null));
    }

    public function test_port_stats_give_no_rate_for_a_float_counter_instead_of_failing(): void
    {
        $out = PortStats::advance(new RateCalculator, ['ts' => 100.0, 'c' => ['pkts_in' => 10, 'errors_in' => 1]], ['pkts_in' => 9.3e18, 'errors_in' => 61], 160.0);

        $this->assertNull($out['rates']['pkts_in']);
        $this->assertEqualsWithDelta(1.0, $out['rates']['errors_in'], 0.001);
    }
}

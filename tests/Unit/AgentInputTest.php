<?php

namespace Tests\Unit;

use App\Support\AgentInput;
use PHPUnit\Framework\TestCase;

/**
 * AgentInput reads single fields out of an agent's (untrusted) JSON: never an exception, and a
 * value of the wrong type or size reads as null.
 */
class AgentInputTest extends TestCase
{
    public function test_text_keeps_a_normal_string_as_it_is(): void
    {
        $this->assertSame('v1.10.0', AgentInput::text('v1.10.0', 255));
        $this->assertSame('', AgentInput::text('', 255));
    }

    public function test_text_cuts_by_characters_and_drops_nul_bytes(): void
    {
        $this->assertSame(str_repeat('a', 255), AgentInput::text(str_repeat('a', 300), 255));
        $this->assertSame('ééé', AgentInput::text('ééééé', 3));
        $this->assertSame('linux/arm64', AgentInput::text("linux\0/arm64\0", 255));
    }

    public function test_text_is_null_for_anything_that_is_not_a_storable_string(): void
    {
        $this->assertNull(AgentInput::text(null, 10));
        $this->assertNull(AgentInput::text(['x'], 10));
        $this->assertNull(AgentInput::text(['a' => 'b'], 10));
        $this->assertNull(AgentInput::text(7, 10));
        $this->assertNull(AgentInput::text(1.5, 10));
        $this->assertNull(AgentInput::text(true, 10));
        $this->assertNull(AgentInput::text("bad \xC3\x28 utf-8", 10));
    }

    public function test_int_accepts_json_numbers_and_numeric_strings(): void
    {
        $this->assertSame(254, AgentInput::int(254));
        $this->assertSame(0, AgentInput::int(0));
        $this->assertSame(254, AgentInput::int('254'));
        $this->assertSame(254, AgentInput::int(254.0));
        $this->assertSame(AgentInput::INT_MAX, AgentInput::int(AgentInput::INT_MAX));
    }

    public function test_int_is_null_for_anything_else(): void
    {
        $this->assertNull(AgentInput::int(null));
        $this->assertNull(AgentInput::int('x'));
        $this->assertNull(AgentInput::int('12 apples'));
        $this->assertNull(AgentInput::int(''));
        $this->assertNull(AgentInput::int(['x']));
        $this->assertNull(AgentInput::int([]));
        $this->assertNull(AgentInput::int(true));
    }

    public function test_int_is_null_outside_the_range(): void
    {
        $this->assertNull(AgentInput::int(-1));
        $this->assertNull(AgentInput::int(0, 1));
        $this->assertNull(AgentInput::int(AgentInput::INT_MAX + 1));
        $this->assertNull(AgentInput::int('99999999999'));
        // What JSON numbers too big for an integer decode to.
        $this->assertNull(AgentInput::int(1.0e30));
        $this->assertNull(AgentInput::int(INF));
        $this->assertNull(AgentInput::int(-INF));
        $this->assertNull(AgentInput::int(NAN));
        $this->assertNull(AgentInput::int('1e30'));
    }
}

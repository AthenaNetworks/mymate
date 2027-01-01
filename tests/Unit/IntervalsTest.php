<?php

namespace Tests\Unit;

use App\Support\Intervals;
use PHPUnit\Framework\TestCase;

class IntervalsTest extends TestCase
{
    public function test_union_merges_overlapping_and_touching_spans_and_drops_empty_ones(): void
    {
        $this->assertSame([[0, 30], [40, 50]], Intervals::union([[20, 30], [0, 10], [10, 25], [40, 50], [60, 60]]));
    }

    public function test_intersect_subtract_clip_and_length(): void
    {
        $a = [[0, 10], [20, 40]];
        $b = [[5, 25], [35, 50]];
        $this->assertSame([[5, 10], [20, 25], [35, 40]], Intervals::intersect($a, $b));
        $this->assertSame([[0, 5], [25, 35]], Intervals::subtract($a, $b));
        $this->assertSame([[0, 10], [20, 40]], Intervals::subtract($a, []));
        $this->assertSame([], Intervals::subtract($a, [[-5, 100]]));
        $this->assertSame([[20, 30]], Intervals::clip($a, 15, 30));
        $this->assertSame([], Intervals::clip($a, 30, 30));
        $this->assertSame(30, Intervals::length($a));
    }

    public function test_subtract_with_several_holes_in_one_span(): void
    {
        $this->assertSame([[0, 2], [4, 6], [8, 10]], Intervals::subtract([[0, 10]], [[2, 4], [6, 8]]));
    }
}

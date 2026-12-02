<?php

namespace Tests\Feature;

use App\Support\DayCache;
use Tests\TestCase;

/** Day-long figures are computed once, kept 6 hours, and recomputed on ?refresh=1. */
class DayCacheTest extends TestCase
{
    public function test_figures_are_kept_six_hours_and_refresh_recomputes(): void
    {
        $n = 0;
        [$a] = DayCache::remember('t', function () use (&$n) { return ++$n; });
        [$b] = DayCache::remember('t', function () use (&$n) { return ++$n; });
        $this->assertSame([1, 1], [$a, $b]);
        $this->travel(6 * 60 + 1)->minutes();
        [$c] = DayCache::remember('t', function () use (&$n) { return ++$n; });
        $this->assertSame(2, $c);
        request()->merge(['refresh' => 1]);
        [$d, $at] = DayCache::remember('t', function () use (&$n) { return ++$n; });
        $this->assertSame(3, $d);
        $this->assertTrue($at->isToday());
    }
}

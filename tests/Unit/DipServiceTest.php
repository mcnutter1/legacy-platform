<?php

namespace Tests\Unit;

use App\Services\DipService;
use PHPUnit\Framework\TestCase;

class DipServiceTest extends TestCase
{
    public function test_rsi_bounds_and_balance(): void
    {
        $this->assertSame(100.0, DipService::rsi(range(1, 30)));
        $this->assertNull(DipService::rsi([1, 2, 3]));
        $zigzag = array_map(fn ($i) => $i % 2 ? 11.0 : 10.0, range(0, 40));
        $this->assertEqualsWithDelta(50.0, DipService::rsi($zigzag), 2.0);
        $this->assertLessThan(30.0, DipService::rsi(array_merge(array_fill(0, 20, 100.0), range(99, 80, -1))));
    }
}

<?php

namespace Tests\Unit;

use App\Support\Cadence;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CadenceTest extends TestCase
{
    private function et(string $s): Carbon
    {
        return Carbon::parse($s, Cadence::TZ);
    }

    private function fmt(Carbon $c): string
    {
        return $c->setTimezone(Cadence::TZ)->format('Y-m-d H:i');
    }

    public function test_fire_times_land_on_the_wall_clock_slot(): void
    {
        $now = $this->et('2026-03-10 06:00:20');
        $this->assertSame('2026-03-11 06:00', $this->fmt(Cadence::next(24, '06:00', $now, $now)), 'daily: tomorrow at the fire time');
        $this->assertSame('2026-03-12 06:00', $this->fmt(Cadence::next(48, '06:00', $now, $now)));
        $this->assertSame('2026-03-10 07:15', $this->fmt(Cadence::next(1, '06:15', $now, $now)), 'hourly from :15');
        $this->assertSame('2026-03-10 09:00', $this->fmt(Cadence::next(3, '06:00', $now, $now)));
        $edit = $this->et('2026-03-10 04:00');
        $this->assertSame('2026-03-10 06:00', $this->fmt(Cadence::next(24, '06:00', $this->et('2026-03-09 03:00'), $edit)), 'edited before today\'s slot: runs today');
        $this->assertSame('2026-03-10 06:00', $this->fmt(Cadence::next(24, '06:00', null, $edit)));
        $dst = $this->et('2026-03-07 06:00:05');
        $this->assertSame('2026-03-08 06:00', $this->fmt(Cadence::next(24, '06:00', $dst, $dst)), 'keeps 06:00 across the DST change');
        $this->assertSame('2026-03-10 09:00', $this->fmt(Cadence::next(3, null, $this->et('2026-03-10 06:00'), $now)), 'no fire time: floats from the last run');
    }
}

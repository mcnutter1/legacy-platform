<?php

namespace Tests\Unit;

use App\Services\EquityService;
use PHPUnit\Framework\TestCase;

/** Exit-model pricing and option value with per-tranche strikes (fictional figures). */
class EquityValueTest extends TestCase
{
    private function tranche(string $date, int $units, ?string $strike, string $condition = 'time'): object
    {
        return (object) ['id' => $date.$units, 'vest_date' => $date, 'units' => (string) $units, 'strike_price' => $strike, 'condition' => $condition,
            'status' => 'scheduled', 'units_exercised' => '0', 'units_settled' => '0'];
    }

    public function test_exit_price_is_entry_price_times_moic(): void
    {
        $m = (object) ['company_value' => '3000000000', 'arr' => '360000000', 'revenue_multiple' => '10', 'net_debt' => '0', 'invested_capital' => '1400000000',
            'entry_share_price' => '1000', 'performance_hurdle_moic' => '3', 'below_hurdle_vesting' => '0.83'];
        $this->assertSame('2142.8571', EquityService::exitPrice($m));
        $this->assertSame('2571.4286', EquityService::exitPrice($m, '3600000000'), 'ARR $360M × 10');
        $this->assertSame('1642.8571', EquityService::exitPrice((object) (['net_debt' => '500000000'] + (array) $m), '2800000000'), 'net debt comes off the company value');
        $this->assertSame('0.83000000', EquityService::performanceShare($m), 'below the 3× hurdle');
        $this->assertSame('1', EquityService::performanceShare((object) (['company_value' => '4500000000'] + (array) $m)));
    }

    public function test_options_use_each_tranches_strike_and_performance_is_contingent(): void
    {
        $g = (object) ['grant_type' => 'nso', 'units' => '700', 'strike_price' => '1321'];
        $tr = [$this->tranche('2024-04-28', 125, '1500'), $this->tranche('2025-12-31', 31, null), $this->tranche('2027-03-31', 44, null), $this->tranche('2028-12-31', 500, null, 'performance')];
        $v = EquityService::grantValue($g, $tr, 2000.0, '2026-11-23', '0.83');
        $this->assertEquals([156, 44, 500], array_map('floatval', [$v['vested_units'], $v['unvested_units'], $v['contingent_units']]));
        $this->assertEquals(125 * 500 + 31 * 679, (float) $v['vested_value']);
        $this->assertEquals(125 * 1500 + 31 * 1321, (float) $v['vested_exercise_cost']);
        $this->assertEquals(44 * 679, (float) $v['unvested_value']);
        $this->assertEquals(500 * 0.83 * 679, (float) $v['contingent_value']);
        $this->assertSame('2027-03-31', $v['next_vest']['date']);
    }

    public function test_ebitda_multiple_and_profits_interest_threshold(): void
    {
        $m = (object) ['company_value' => null, 'ebitda' => '20000000', 'ebitda_multiple' => '20', 'arr' => '50000000', 'revenue_multiple' => '5',
            'net_debt' => '-10000000', 'invested_capital' => '100000000', 'entry_share_price' => '1000000'];
        $this->assertSame('400000000.0000', EquityService::exitValue($m), 'EBITDA × multiple wins over ARR × multiple');
        $this->assertSame('4100000.0000', EquityService::exitPrice($m), 'net cash adds to equity: (400M + 10M) ÷ 100M × entry');
        $g = (object) ['grant_type' => 'miu', 'units' => '2', 'strike_price' => null, 'participation_threshold' => '900000'];
        $v = EquityService::grantValue($g, [$this->tranche('2030-01-01', 2, null)], 4100000.0, '2026-11-23');
        $this->assertEquals(2 * 3200000, (float) $v['unvested_value'], 'units are worth the value above the threshold');
    }
}

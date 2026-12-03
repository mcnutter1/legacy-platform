<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Value & loans tab: value history and projection, secured loans over time, equity and LTV, home rates in the forecast. */
class ValueEquityTest extends TestCase
{
    use RefreshDatabase;

    public function test_car_loan_pays_down_while_value_depreciates_and_equity_and_ltv_follow(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 3));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $car = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example car', 'kind' => 'vehicle', 'status' => 'owned',
            'cost' => '40000', 'acquired_on' => '2024-12-03'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Example auto loan', 'kind' => 'auto', 'status' => 'active',
            'current_balance' => '20000', 'balance_as_of' => '2026-12-01', 'interest_rate' => '0.05', 'payment_amount' => '700', 'payment_day' => 1,
            'origination_on' => '2024-12-01', 'first_payment_on' => '2025-01-01', 'original_principal' => '32000', 'collateral_type' => 'asset', 'collateral_id' => $car])->assertCreated();

        $v = $this->getJson($this->wsUrl($ws, "value-equity/asset/{$car}"))->assertOk()->json('data');
        $this->assertSame(['baseline', -0.15], [$v['method'], $v['rate']['rate']]);
        $this->assertEqualsWithDelta(27200, (float) $v['value'], 30, '−20% then −15%');
        $this->assertEquals(20000, (float) $v['owed']);
        $this->assertEqualsWithDelta(0.735, (float) $v['ltv'], 0.01);
        $this->assertSame('Example auto loan', $v['loans'][0]['name']);
        $this->assertEqualsWithDelta(0.375, $v['loans'][0]['paid_down'], 0.001);
        $this->assertNotNull($v['loans'][0]['payoff_on']);
        $this->assertArrayNotHasKey('by_year', $v['loans'][0]);

        $rows = collect($v['series'])->keyBy('year');
        $this->assertSame(2024, $v['series'][0]['year']);
        $this->assertEqualsWithDelta(39500, $rows[2024]['value'], 100, 'year-end value a month after buying at 40,000');
        $this->assertGreaterThan($rows[2026]['value'], $rows[2025]['value'], 'history falls toward today');
        $this->assertTrue($rows[2027]['projected']);
        $this->assertLessThan($rows[2026]['owed'], $rows[2027]['owed'], 'loan pays down');
        $this->assertTrue($rows[2025]['owed'] > 20000 && $rows[2025]['owed'] < 32000, 'past balance comes from the schedule');
        $this->assertSame(0.0, (float) $rows[2030]['owed'], 'paid off');
        $this->assertEqualsWithDelta($rows[2030]['value'], $rows[2030]['equity'], 0.01);
        $this->assertEqualsWithDelta($rows[2027]['owed'] / $rows[2027]['value'], $rows[2027]['ltv'], 0.0001);
    }

    public function test_home_rate_can_be_set_feeds_the_forecast_and_access_is_scoped(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint, $private] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $private->id, 'name' => 'Example Home', 'kind' => 'primary', 'status' => 'owned',
            'purchase_price' => '500000', 'acquired_on' => '2020-06-01'])->assertCreated()->json('data.id');
        $v = $this->getJson($this->wsUrl($ws, "value-equity/property/{$home}"))->assertOk()->json('data');
        $this->assertSame(['purchase price', 0.03, 'default', null], [$v['method'], $v['rate']['rate'], $v['rate']['source'], $v['ai']]);
        $this->assertEqualsWithDelta(500000 * 1.03, collect($v['series'])->firstWhere('year', $v['year'] + 1)['value'], 1);

        $this->send('PUT', $this->wsUrl($ws, "properties/{$home}/value-rate"), ['rate' => 0.045, 'note' => 'Example market'])->assertOk()->assertJsonPath('data.rate.source', 'owner');
        $this->send('PUT', $this->wsUrl($ws, "properties/{$home}/value-rate"), ['rate' => 0.5])->assertStatus(422);
        $seed = collect($this->getJson($this->wsUrl($ws, 'planning/forecast/seed'))->assertOk()->json('data.property'))->firstWhere('id', $home);
        $this->assertSame(0.045, $seed['growth']);

        $other = $this->makeUser('member');
        $this->addMember($ws, $other);
        $this->signIn($other);
        $this->getJson($this->wsUrl($ws, "value-equity/property/{$home}"))->assertNotFound();
        $this->send('PUT', $this->wsUrl($ws, "properties/{$home}/value-rate"), ['rate' => 0.01])->assertNotFound();
        $this->assertEquals(0.045, (float) DB::table('properties')->where('id', $home)->value('value_rate'), 'unchanged by the member without access');
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Forecasting: the seed reflects live records; scenarios store only the user's choices. */
class ForecastingTest extends TestCase
{
    use RefreshDatabase;

    public function test_seed_and_scenarios(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $adult = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Parent', 'birth_date' => '1985-03-01'])->json('data.id');
        $kid = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Kid', 'birth_date' => '2016-03-01'])->json('data.id');
        $emp = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $adult, 'employer_name' => 'Example Corp', 'pay_frequency' => 'biweekly'])->json('data.id');
        foreach (['2026-10-16' => 4000, '2026-10-30' => 4000, '2026-11-13' => 9000] as $on => $net) {
            DB::table('payroll_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'employment_id' => $emp, 'person_id' => $adult,
                'pay_date' => $on, 'status' => 'approved', 'gross' => $net * 1.5, 'net' => $net, 'current' => json_encode(['gross' => $net * 1.5, 'pretax_401k' => 500]), 'created_at' => now(), 'updated_at' => now()]);
        }
        $k401 = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example 401k', 'kind' => '401k'])->json('data.id');
        $utma = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example UTMA', 'kind' => 'utma'])->json('data.id');
        DB::table('accounts')->where('id', $k401)->update(['owner_person_id' => $adult]);
        DB::table('accounts')->where('id', $utma)->update(['owner_person_id' => $kid]);
        foreach ([$k401 => '250000', $utma => '9000'] as $a => $bal) {
            $this->send('POST', $this->wsUrl($ws, 'r/balance_snapshots'), ['scope_id' => $joint->id, 'account_id' => $a, 'as_of' => now()->toDateString(), 'balance' => $bal])->assertCreated();
        }
        $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Example Mortgage', 'kind' => 'mortgage', 'current_balance' => '300000',
            'interest_rate' => '0.06', 'payment_amount' => '2600', 'escrow_amount' => '600', 'payment_frequency' => 'monthly'])->assertCreated();

        $s = $this->getJson($this->wsUrl($ws, 'planning/forecast/seed'))->assertOk()->json('data');
        $this->assertSame([true, false], array_column($s['people'], 'adult'));
        $this->assertEquals(4000 * 26, $s['income'][0]['amount'], 'median paycheck, so a bonus check does not set the rate');
        $acc = collect($s['accounts'])->keyBy('name');
        $this->assertSame(['tax_deferred', 13000.0, true], [$acc['Example 401k']['class'], (float) $acc['Example 401k']['payroll_contribution'], $acc['Example 401k']['default_include']]);
        $this->assertFalse($acc['Example UTMA']['default_include']);
        $this->assertSame([2000.0, 600.0], [(float) $s['debts'][0]['monthly_payment'], (float) $s['debts'][0]['escrow_monthly']]);

        $id = $this->send('POST', $this->wsUrl($ws, 'r/forecast_scenarios'), ['scope_id' => $s['scope_id'], 'name' => 'My forecast', 'is_primary' => true,
            'config' => ['version' => 1, 'participants' => [$adult], 'events' => []]])->assertCreated()->json('data');
        $this->send('PATCH', $this->wsUrl($ws, "r/forecast_scenarios/{$id['id']}"), ['config' => ['version' => 1, 'participants' => [$adult], 'inflation' => 0.025]],
            ['If-Match' => '"'.$id['edit_version'].'"'])->assertOk();
        $this->assertSame(0.025, json_decode((string) DB::table('forecast_scenarios')->value('config'), true)['inflation']);
        $this->assertEquals(0.025, $this->getJson($this->wsUrl($ws, 'r/forecast_scenarios'))->assertOk()->json('data.0.config.inflation'), 'the page loads scenarios from the list');
    }

    public function test_seed_carries_property_basis_equity_and_the_retirement_plan(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $adult = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Parent', 'birth_date' => '1985-03-01'])->json('data.id');
        $prop = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Rental', 'kind' => 'rental_ltr', 'acquired_on' => '2020-06-15',
            'purchase_price' => '400000', 'closing_costs' => '8000', 'land_value' => '100000', 'building_value' => '300000', 'placed_in_service_on' => '2020-06-15', 'recovery_years' => '27.5'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/property_improvements'), ['scope_id' => $joint->id, 'property_id' => $prop, 'description' => 'Example roof', 'placed_in_service_on' => '2022-04-01',
            'cost' => '20000', 'recovery_years' => '27.5', 'method' => 'SL-MM', 'kind' => 'building'])->assertCreated();
        $grant = $this->send('POST', $this->wsUrl($ws, 'r/equity_grants'), ['scope_id' => $joint->id, 'person_id' => $adult, 'company_name' => 'Example Co', 'grant_type' => 'rsu',
            'grant_date' => '2025-01-01', 'units' => '400'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/company_valuations'), ['scope_id' => $joint->id, 'company_name' => 'Example Co', 'as_of' => '2026-06-30', 'kind' => '409a', 'price_per_share' => '12.5'])->assertCreated();
        foreach (['2026-01-01' => 'vested', now()->addYear()->toDateString() => 'scheduled'] as $on => $st) {
            DB::table('equity_tranches')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'grant_id' => $grant, 'vest_date' => $on, 'units' => '100',
                'condition' => 'time', 'status' => $st, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        }
        $plan = (string) Str::ulid();
        DB::table('plans')->insert(['id' => $plan, 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'name' => 'Retirement plan', 'kind' => 'individual', 'participant_person_ids' => json_encode([$adult]),
            'start_year' => now()->year, 'horizon_year' => now()->year + 50, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        DB::table('plan_scenarios')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'plan_id' => $plan, 'name' => 'Baseline', 'is_baseline' => true,
            'assumptions' => json_encode(['inflation' => 0.025]), 'events' => json_encode([['kind' => 'inheritance', 'amount' => 100000, 'year' => now()->year + 5]]),
            'people' => json_encode([['id' => $adult, 'retire_age' => 58, 'death_age' => 95, 'ss_claim_age' => 70]]), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);

        $s = $this->getJson($this->wsUrl($ws, 'planning/forecast/seed'))->assertOk()->json('data');
        $p = collect($s['property'])->firstWhere('id', $prop);
        $this->assertEquals(428000, $p['basis'], 'purchase price + closing costs + improvements');
        $this->assertGreaterThan(0, $p['depreciation_taken']);
        $this->assertGreaterThan(10000, $p['depreciation_yearly']);
        $this->assertSame([12.5, '409a valuation 2026-06-30'], [(float) $s['equity'][0]['price'], $s['equity'][0]['price_source']]);
        $this->assertCount(1, $s['equity'][0]['tranches'], 'only vesting still to come');
        $this->assertSame(58, $s['retirement']['people'][0]['retire_age']);
        $this->assertSame('inheritance', $s['retirement']['events'][0]['kind']);
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Current pay from paychecks feeds Retirement (household, accounts) and Forecasting (take-home, contributions). */
class PayProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_pay_is_annualized_from_year_to_date_and_flows_to_retirement_and_forecast(): void
    {
        $this->travelTo(Carbon::create(2026, 11, 20));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $p = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner', 'birth_date' => '1984-07-27'])->json('data.id');
        $emp = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $p, 'employer_name' => 'Example Corp', 'pay_frequency' => 'biweekly'])->json('data.id');
        $k401 = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example 401k', 'kind' => '401k'])->json('data.id');
        DB::table('accounts')->where('id', $k401)->update(['owner_person_id' => $p]);
        $this->send('POST', $this->wsUrl($ws, 'r/balance_snapshots'), ['scope_id' => $joint->id, 'account_id' => $k401, 'as_of' => '2026-11-20', 'balance' => '100000'])->assertCreated();
        // One unusual check (a larger regular payment), with year-to-date totals through Nov 15 (319th day).
        DB::table('payroll_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'employment_id' => $emp, 'person_id' => $p,
            'pay_date' => '2026-11-13', 'period_start' => '2026-11-01', 'period_end' => '2026-11-15', 'status' => 'approved', 'gross' => 20000, 'net' => 14000,
            'current' => json_encode(['gross' => 20000, 'net' => 14000]), 'ytd' => json_encode(['gross' => 600000, 'bonus' => 200000, 'pretax_401k' => 16000]),
            'created_at' => now(), 'updated_at' => now()]);

        $d = $this->getJson($this->wsUrl($ws, 'planning/retirement'))->assertOk()->json('data');
        $pay = collect($d['household'])->firstWhere('id', $p)['pay'];
        $frac = 319 / 365;
        $this->assertSame('semimonthly', $pay['frequency'], 'from the pay period, not the employment record');
        $this->assertEqualsWithDelta(400000 / $frac, $pay['base'], 1, 'regular pay year to date, annualized');
        $this->assertEquals(200000, $pay['bonus']);
        $this->assertEqualsWithDelta(16000 / $frac, $pay['pretax_401k'], 1);
        // Take-home: 600k so far + the regular rate for the 3 remaining semimonthly checks, at 70%.
        $this->assertEqualsWithDelta((600000 + 400000 / $frac / 24 * 3) * 0.7, $pay['take_home'], 1);
        $this->assertEqualsWithDelta(16000 / $frac, collect($d['accounts'])->firstWhere('id', $k401)['payroll_contribution'], 1);

        $s = $this->getJson($this->wsUrl($ws, 'planning/forecast/seed'))->assertOk()->json('data');
        $this->assertEqualsWithDelta($pay['take_home'], $s['income'][0]['amount'], 1);
        $this->assertEqualsWithDelta(400000 / $frac + 200000, $s['income'][0]['gross'], 1);
        $this->assertEqualsWithDelta(16000 / $frac, collect($s['accounts'])->firstWhere('id', $k401)['payroll_contribution'], 1);
    }
}

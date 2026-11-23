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
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Net worth history: month-end values from balances on file; past loan balances walk back the amortization schedule. */
class NetWorthHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_month_end_history(): void
    {
        $this->travelTo(Carbon::create(2026, 11, 20));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'kind' => 'brokerage'])->json('data.id');
        foreach (['2026-08-31' => '100000', '2026-09-30' => '110000', '2026-10-31' => '120000', '2026-11-20' => '125000'] as $on => $bal) {
            $this->send('POST', $this->wsUrl($ws, 'r/balance_snapshots'), ['scope_id' => $joint->id, 'account_id' => $acct, 'as_of' => $on, 'balance' => $bal])->assertCreated();
        }
        $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Example Mortgage', 'kind' => 'mortgage', 'current_balance' => '300000', 'balance_as_of' => '2026-11-01',
            'interest_rate' => '0.06', 'payment_amount' => '2500', 'payment_frequency' => 'monthly', 'first_payment_on' => '2020-01-01'])->assertCreated();

        $h = $this->getJson($this->wsUrl($ws, 'net-worth/history?months=6'))->assertOk()->json('data');
        $this->assertSame(['2026-08-31', '2026-09-30', '2026-10-31', '2026-11-20'], array_column($h, 'date'), 'starts when balances begin');
        $this->assertEquals(100000, $h[0]['assets']);
        $this->assertGreaterThan(300000, (float) $h[0]['liabilities'], 'the mortgage was higher before the latest payments');
        $this->assertEquals(300000, $h[3]['liabilities']);
        $this->assertEquals(125000 - 300000, $h[3]['net_worth']);
        $this->assertEquals(-300000, $h[3]['categories']['Mortgages']);
    }
}

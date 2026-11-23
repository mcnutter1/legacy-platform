<?php

namespace Tests\Feature;

use App\Services\Integrations\Providers\MonarchProvider;
use App\Services\Tax\Deductions;
use App\Services\Tax\TaxInputBuilder;
use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Accounts as a portfolio view, and dividend / interest income from taxable accounts feeding the forecast. */
class AccountsAndIncomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_retirement_accounts_are_recognized_by_name(): void
    {
        $p = new MonarchProvider;
        $kind = fn (string $name, string $sub = 'Brokerage') => $p->account(['id' => '1', 'name' => $name, 'type' => ['name' => 'Investments'], 'subtype' => ['name' => $sub], 'balance' => 10])['kind'];
        $this->assertSame(['roth_ira', 'ira', '529', 'brokerage', '401k'],
            [$kind('Example Roth IRA'), $kind('Example Retirement - Pat'), $kind('529 Savings Account'), $kind('Example Individual Brokerage'), $kind('Example Plan', '401k')]);
    }

    public function test_overview_shows_balances_changes_and_trend_by_group(): void
    {
        $this->travelTo(Carbon::create(2026, 6, 30));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $mk = fn (array $a) => $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id] + $a)->assertCreated()->json('data.id');
        $brk = $mk(['name' => 'Example Brokerage', 'kind' => 'brokerage']);
        $ira = $mk(['name' => 'Example IRA', 'kind' => 'ira', 'tax_bucket' => 'pretax']);
        $card = $mk(['name' => 'Example Card', 'kind' => 'credit_card', 'tax_bucket' => 'none', 'is_liability' => true]);
        $snap = fn (string $acct, string $on, string $bal) => DB::table('balance_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id,
            'account_id' => $acct, 'as_of' => $on, 'balance' => $bal, 'source' => 'monarch', 'created_at' => now(), 'updated_at' => now()]);
        $snap($brk, '2025-06-01', '80000');
        $snap($brk, '2026-05-29', '95000');
        $snap($brk, '2026-06-30', '100000');
        $snap($ira, '2026-06-30', '50000');
        $snap($card, '2026-05-30', '-3000');
        $snap($card, '2026-06-30', '-1000');

        $d = $this->getJson($this->wsUrl($ws, 'accounts/overview'))->assertOk()->json('data');
        $this->assertSame(['investments', 'retirement', 'credit'], array_column($d['groups'], 'key'));
        $b = $d['groups'][0]['accounts'][0];
        $this->assertSame(['100000.00', '5000.00', '20000.00'], [$b['balance'], $b['changes']['1m']['amount'], $b['changes']['1y']['amount']]);
        $this->assertEqualsWithDelta(0.25, (float) $b['changes']['1y']['pct'], 0.0001);
        $this->assertNull($d['groups'][1]['accounts'][0]['changes']['1m'], 'no history that far back');
        $this->assertSame('2000.00', $d['groups'][2]['changes']['1m']['amount'], 'paying down a card is a positive change');
        $this->assertSame(['150000.00', '-1000.00', '149000.00'], [$d['totals']['assets'], $d['totals']['liabilities'], $d['totals']['net']]);
        $this->assertCount(53, $d['series']['net']);
        $this->assertEquals(149000, end($d['series']['net']));

        $month = $this->getJson($this->wsUrl($ws, 'accounts/overview').'?range=1m')->assertOk()->json('data.series');
        $this->assertCount(36, $month['dates'], 'daily points');
        $this->assertSame('2026-06-29', $month['dates'][34]);
        $snap($brk, '2022-01-07', '40000');
        $life = $this->getJson($this->wsUrl($ws, 'accounts/overview').'?range=max')->assertOk()->json('data');
        $this->assertSame('2022-01-11', $life['series']['dates'][0], 'back to the earliest balance');
        $this->assertEquals(40000, $life['groups'][0]['accounts'][0]['spark'][0]);
        $this->assertCount(158, $this->getJson($this->wsUrl($ws, 'accounts/overview').'?range=3y')->json('data.series.dates'));
    }

    public function test_dividends_from_taxable_accounts_feed_the_forecast_and_retirement_dividends_do_not(): void
    {
        $y = 2026;
        $this->travelTo(Carbon::create($y, 9, 30));
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $brk = DB::table('accounts')->find($this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'kind' => 'brokerage'])->json('data.id'));
        $roth = DB::table('accounts')->find($this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Roth', 'kind' => 'roth_ira', 'tax_bucket' => 'roth'])->json('data.id'));
        $card = DB::table('accounts')->find($this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Card', 'kind' => 'credit_card', 'tax_bucket' => 'none', 'is_liability' => true])->json('data.id'));
        $conn = (object) ['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'provider' => 'monarch'];
        $tx = fn (string $id, string $on, string $amt, ?string $cat, string $kind = 'income') => ['external_id' => $id, 'posted_on' => $on, 'amount' => $amt, 'kind' => $kind, 'category' => $cat,
            'merchant' => 'Example Fund', 'description' => 'Dividend', 'pending' => false, 'currency' => 'USD'];
        Deductions::ingest(new AccessContext($u, $ws, $m), $conn, [
            ['account' => $brk, 't' => $tx('d1', "{$y}-03-31", '400.00', 'Dividends & Capital Gains')],
            ['account' => $brk, 't' => $tx('d2', "{$y}-06-30", '600.00', 'Dividends & Capital Gains')],
            ['account' => $brk, 't' => $tx('d0', ($y - 1).'-12-20', '900.00', 'Dividends & Capital Gains')],
            ['account' => $roth, 't' => $tx('d3', "{$y}-06-30", '5000.00', 'Dividends & Capital Gains')],
            ['account' => $brk, 't' => $tx('i1', "{$y}-05-31", '75.00', 'Interest')],
            ['account' => $brk, 't' => $tx('c1', "{$y}-04-01", '-50.00', 'Credit Card Interest', 'spend')],
            ['account' => $brk, 't' => $tx('r1', "{$y}-04-02", '25.00', 'Rewards and Cash Back')],
            ['account' => $card, 't' => $tx('x1', "{$y}-04-03", '211.31', 'Dividends & Capital Gains')],
            ['account' => $card, 't' => $tx('x2', "{$y}-04-04", '-144.00', 'Interest', 'spend')],
            ['account' => $brk, 't' => $tx('x3', "{$y}-04-05", '1700.00', 'Misc Income')],
        ]);
        $this->assertSame(5, DB::table('deductible_items')->count(), 'card interest, rewards, card "dividends" and catch-all misc income are not income');

        $d = $this->getJson($this->wsUrl($ws, "tax/deductions?year={$y}&kind=income"))->assertOk()->json('data');
        $b = collect($d['buckets'])->keyBy('key');
        $this->assertSame(['1000.00', 2, 1, '75.00'], [$b['dividends']['total'], $b['dividends']['count'], $b['dividends']['sheltered'], $b['interest']['total']]);
        $this->assertTrue(collect($d['items'])->firstWhere('amount', '5000.00')['sheltered']);
        $this->assertNotContains('medical', array_column($d['buckets'], 'key'));
        $this->assertSame(['0', 'none known: set the qualified share on Tax › Income'], $d['qualified_share']);
        $this->send('PUT', $this->wsUrl($ws, 'tax/income/qualified-share'), ['share' => 0.8])->assertOk()->assertJsonPath('data.qualified_share.1', 'your setting');

        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Owner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => $y, 'filing_status' => 'single',
            'primary_person_id' => $person])->json('data.id');
        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $this->assertSame([['1900.00', '1520.00']], array_map(fn ($x) => [$x['ordinary'], $x['qualified']], $in['income']['dividends']),
            'this year plus last December, 80% qualified; the Roth dividend is left out');
        $this->assertSame('75.00', $in['income']['interest'][0]['amount']);
        $page = collect($this->getJson($this->wsUrl($ws, "tax/deductions?year={$y}&kind=income"))->json('data.buckets'))->keyBy('key');
        $this->assertSame(['1000.00', '900.00', '1900.00', 'transactions'], array_values(array_intersect_key($page['dividends']['forecast'], array_flip(['received', 'rest', 'used', 'source']))),
            'Tax › Income shows the same figure the forecast uses');

        // An approved 1099-DIV for the year replaces the transaction total.
        $f = $this->send('POST', $this->wsUrl($ws, 'r/tax_documents'), ['scope_id' => $joint->id, 'tax_year' => $y, 'form' => '1099-DIV', 'payer' => 'Example Brokerage',
            'boxes' => ['box1a' => '1200', 'box1b' => '1000']])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "tax/documents/{$f}/approve"))->assertOk();
        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $this->assertCount(1, $in['income']['dividends']);
        $this->assertEquals(1200, (float) $in['income']['dividends'][0]['ordinary']);
        $page = collect($this->getJson($this->wsUrl($ws, "tax/deductions?year={$y}&kind=income"))->json('data.buckets'))->keyBy('key');
        $this->assertSame(['document', '1200.00'], [$page['dividends']['forecast']['source'], $page['dividends']['forecast']['used']]);
    }

    public function test_snowball_cash_is_counted_in_the_account_value(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $ctx = new AccessContext($u, $ws, $m);
        $acct = DB::table('accounts')->find($this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example IRA', 'kind' => 'ira', 'tax_bucket' => 'pretax'])->json('data.id'));
        $conn = (object) ['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'provider' => 'snowball'];
        $today = now()->toDateString();
        $inst = (string) Str::ulid();
        DB::table('instruments')->insert(['id' => $inst, 'workspace_id' => $ws->id, 'symbol' => 'VTI', 'name' => 'Example Fund', 'kind' => 'etf', 'currency' => 'USD', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        DB::table('holdings')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $acct->id, 'instrument_id' => $inst, 'as_of' => $today,
            'quantity' => '100', 'price' => '4047.1221', 'market_value' => '404712.21', 'currency' => 'USD', 'source' => 'snowball', 'source_ref' => $conn->id, 'value_state' => 'actual',
            'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        DB::table('balance_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $acct->id, 'as_of' => $today,
            'balance' => '404712.21', 'currency' => 'USD', 'source' => 'snowball', 'source_ref' => $conn->id, 'value_state' => 'actual', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $p = new \App\Services\Integrations\PortfolioInsights($ctx);
        $p->cash($conn, $acct, $today, '32262.30', '436974.51', true);
        $nw = app(\App\Services\NetWorthService::class);
        $this->assertSame('436974.51', Dec::round($nw->accountValue($acct->id, $today)[0], 2), 'positions plus uninvested cash match the portfolio value');
        $this->assertSame('436974.51', Dec::round(Dec::norm(DB::table('balance_snapshots')->where('account_id', $acct->id)->value('balance')), 2));
        // Re-running replaces rather than adds; a margin debit is negative cash.
        $p->cash($conn, $acct, $today, '-1000.00', '403712.21', true);
        $this->assertSame('403712.21', Dec::round($nw->accountValue($acct->id, $today)[0], 2));
        $this->assertSame(1, DB::table('holdings')->where('account_id', $acct->id)->where('as_of', $today)->whereNull('archived_at')->where('instrument_id', '!=', $inst)->count());

        // A second source's newer balance must not override the source that owns the balance role.
        $mk = fn (string $provider) => tap((string) Str::ulid(), fn ($id) => DB::table('source_connections')->insert(['id' => $id, 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'provider' => $provider, 'label' => 'Example '.$provider, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]));
        $snow = $mk('snowball');
        $mon = $mk('monarch');
        DB::table('holdings')->where('account_id', $acct->id)->update(['source_ref' => $snow]);
        DB::table('balance_snapshots')->where('account_id', $acct->id)->update(['source_ref' => $snow]);
        foreach ([$snow => ['holdings' => 2], $mon => ['transactions' => 5]] as $cid => $vals) {
            DB::table('external_links')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'connection_id' => $cid, 'provider' => 'x', 'entity_type' => 'account', 'entity_id' => $acct->id,
                'external_id' => $cid, 'last_values' => json_encode($vals), 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        }
        DB::table('accounts')->where('id', $acct->id)->update(['connection_id' => $snow]);
        $later = now()->addDay()->toDateString();
        DB::table('balance_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $acct->id, 'as_of' => $later,
            'balance' => '636.92', 'currency' => 'USD', 'source' => 'monarch', 'source_ref' => $mon, 'value_state' => 'actual', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $this->assertSame('403712.21', Dec::round($nw->accountValue($acct->id, $later)[0], 2));
        DB::table('accounts')->where('id', $acct->id)->update(['source_roles' => json_encode(['balance' => $mon])]);
        $this->assertSame('636.92', Dec::round($nw->accountValue($acct->id, $later)[0], 2), 'choosing the other source for balance is honored');
        DB::table('accounts')->where('id', $acct->id)->update(['source_roles' => null]);
        $row = collect($this->getJson($this->wsUrl($ws, 'accounts/overview'))->assertOk()->json('data.groups'))->flatMap(fn ($g) => $g['accounts'])->firstWhere('id', $acct->id);
        $this->assertSame('403712.21', Dec::round($row['balance'], 2), 'Accounts and Investments show the same value as net worth, not the other source\'s newer balance');
    }

    public function test_snowball_monthly_dividends_fill_gaps_in_transactions_without_double_counting(): void
    {
        $this->travelTo(Carbon::create(2026, 9, 30));
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $ctx = new AccessContext($u, $ws, $m);
        $brk = DB::table('accounts')->find($this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'kind' => 'brokerage'])->json('data.id'));
        $ira = DB::table('accounts')->find($this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example IRA', 'kind' => 'ira', 'tax_bucket' => 'pretax'])->json('data.id'));
        $metrics = fn ($acct, array $monthly) => DB::table('portfolio_metrics')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id,
            'account_id' => $acct->id, 'as_of' => '2026-09-30', 'dividends_monthly' => json_encode($monthly), 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $metrics($brk, ['2026-07' => '100.00', '2026-08' => '250.00', '2026-09' => '80.00']);
        $metrics($ira, ['2026-08' => '900.00']);
        $hidden = DB::table('accounts')->find($this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Composite', 'kind' => 'brokerage'])->json('data.id'));
        DB::table('accounts')->where('id', $hidden->id)->update(['visibility' => 'hidden']);
        $metrics($hidden, ['2026-08' => '500.00']);
        $tx = fn (string $id, string $on, string $amt) => ['account' => $brk, 't' => ['external_id' => $id, 'posted_on' => $on, 'amount' => $amt, 'kind' => 'income',
            'category' => 'Dividends & Capital Gains', 'merchant' => 'Example Fund', 'description' => 'Dividend', 'pending' => false, 'currency' => 'USD']];
        $monarch = (object) ['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'provider' => 'monarch'];
        Deductions::ingest($ctx, $monarch, [$tx('a', '2026-07-15', '100.00'), $tx('b', '2026-08-15', '150.00')]);

        Deductions::reconcileDividends($ctx, $ws->id);
        $top = DB::table('deductible_items')->where('external_id', 'like', 'snowball:divsum:%')->whereNull('archived_at')->orderBy('posted_on')->get();
        $this->assertSame([['2026-08-31', '100.00'], ['2026-09-30', '80.00']], $top->map(fn ($r) => [$r->posted_on, Dec::round(Dec::norm($r->amount), 2)])->all(),
            'July matches; August is topped up by the gap; September has no transactions yet; the IRA is skipped');
        $this->assertSame('430.00', Deductions::totals($ctx, 2026)['dividends']['amount']);

        // The same payout arriving through another connection is not added twice; transactions catching up retire the top-up.
        $snow = (object) ['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'provider' => 'snowball'];
        Deductions::ingest($ctx, $snow, [$tx('s1', '2026-07-15', '100.00')]);
        Deductions::ingest($ctx, $monarch, [$tx('c', '2026-09-15', '80.00')]);
        Deductions::reconcileDividends($ctx, $ws->id);
        $this->assertSame('430.00', Deductions::totals($ctx, 2026)['dividends']['amount']);
        $this->assertNotNull(DB::table('deductible_items')->where('external_id', "snowball:divsum:{$brk->id}:2026-09")->value('archived_at'));
    }
}

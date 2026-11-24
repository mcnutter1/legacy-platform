<?php

namespace Tests\Feature;

use App\Services\SecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Security drill-down, dividend breakdown and holdings in global search. */
class SecurityDrilldownTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_detail_dividends_and_search_follow_access_and_ownership(): void
    {
        $this->travelTo(Carbon::parse('2026-11-20 12:00', 'America/New_York'));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = fn (string $name, string $kind) => $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => $name, 'kind' => $kind])->json('data.id');
        $brk = $acct('Example Brokerage', 'brokerage');
        $ira = $acct('Example IRA', 'ira');
        $inst = (string) Str::ulid();
        $other = (string) Str::ulid();
        foreach ([[$inst, 'EXDV', 'Example Dividend Co'], [$other, 'EXGR', 'Example Growth Co']] as [$id, $sym, $name]) {
            DB::table('instruments')->insert(['id' => $id, 'workspace_id' => $ws->id, 'symbol' => $sym, 'name' => $name, 'kind' => 'equity', 'sector' => 'Utilities', 'currency' => 'USD',
                'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        }
        $hold = fn (string $a, string $i, string $date, string $qty, string $value, ?array $metrics = null) => DB::table('holdings')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id,
            'scope_id' => $joint->id, 'account_id' => $a, 'instrument_id' => $i, 'as_of' => $date, 'quantity' => $qty, 'price' => (string) ((float) $value / (float) $qty), 'market_value' => $value,
            'cost_basis' => (string) ((float) $value * 0.8), 'metrics' => $metrics ? json_encode($metrics) : null, 'currency' => 'USD', 'source' => 'snowball', 'value_state' => 'actual',
            'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $hold($brk, $inst, '2026-11-01', '90', '4500');
        $hold($brk, $inst, '2026-11-20', '100', '5000', ['dividend_forecast_1y' => '200', 'dividends_received' => '900', 'dividend_yield' => '4', 'total_return' => '1300']);
        $hold($ira, $inst, '2026-11-20', '50', '2500', ['dividend_forecast_1y' => '100']);
        $hold($brk, $other, '2026-11-20', '10', '3000');
        DB::table('lots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $brk, 'instrument_id' => $inst, 'acquired_on' => '2024-03-01',
            'quantity' => '100', 'remaining_quantity' => '100', 'cost_basis' => '4000', 'origin' => 'purchase', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        DB::table('portfolio_metrics')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $brk, 'as_of' => '2026-11-19',
            'dividends_monthly' => json_encode(['2025-11' => '40', '2026-02' => '45', '2026-05' => '45', '2026-08' => '50']), 'dividends_forecast' => json_encode(['2026-12' => '50', '2027-03' => '50']),
            'dividends_by_ticker' => json_encode(['EXDV' => '185']), 'dividends_received' => '900', 'dividend_forecast_1y' => '200', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $ts = fn (string $d) => Carbon::parse($d, 'UTC')->getTimestamp();
        $divs = [];
        foreach (['2020', '2021', '2022', '2023', '2024', '2025', '2026'] as $k => $y) {
            foreach (['02-10', '05-10', '08-10', '11-10'] as $md) {
                if ("{$y}-{$md}" <= '2026-11-20') {
                    $divs[(string) $ts("{$y}-{$md}")] = ['amount' => 0.40 + 0.04 * $k, 'date' => $ts("{$y}-{$md}")];
                }
            }
        }
        Http::fake(['query1.finance.yahoo.com/v8/finance/chart/*' => fn ($r) => str_contains($r->url(), 'events=div')
            ? Http::response(['chart' => ['result' => [['events' => ['dividends' => $divs]]]]])
            : Http::response(['chart' => ['result' => [['timestamp' => [$ts('2026-11-18'), $ts('2026-11-19')], 'indicators' => ['quote' => [['close' => [49.5, 50]]]],
                'meta' => ['regularMarketPrice' => 50, 'chartPreviousClose' => 49.5, 'fiftyTwoWeekHigh' => 55, 'fiftyTwoWeekLow' => 40, 'longName' => 'Example Dividend Co']]]]])]);

        $d = $this->getJson($this->wsUrl($ws, 'portfolio/securities/exdv'))->assertOk()->json('data');
        $this->assertSame(['EXDV', 2, '7500.00', '150', '6000.00'], [$d['instrument']['symbol'], $d['totals']['accounts'], $d['totals']['value'], rtrim(rtrim($d['totals']['quantity'], '0'), '.'), $d['totals']['cost_basis']]);
        $this->assertEquals(300, $d['totals']['dividend_forecast_1y']);
        $this->assertEquals(0.04, $d['totals']['dividend_yield']);
        $this->assertEquals(185, $d['totals']['dividends_12m']);
        $this->assertSame([1, 'long', 1000.0], [count($d['lots']['open']), $d['lots']['open'][0]['term'], (float) $d['lots']['open'][0]['gain']]);
        $this->assertSame(['2026-11-01', '2026-11-20'], array_column($d['history'], 'date'));
        $this->assertEquals([4500, 7500], array_column($d['history'], 'value'), 'the IRA joins on the day it first appears');
        $this->getJson($this->wsUrl($ws, "portfolio/securities/{$inst}"))->assertOk()->assertJsonPath('data.instrument.symbol', 'EXDV');
        $this->getJson($this->wsUrl($ws, 'portfolio/securities/NOPE'))->assertNotFound();

        $c = $this->getJson($this->wsUrl($ws, 'portfolio/securities/EXDV/chart?range=1m'))->assertOk()->json('data');
        $this->assertEquals([[49.5, 50], 55, 'quarterly'], [$c['closes'], $c['meta']['high_52w'], $c['stats']['frequency']]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'quantity') || str_contains($r->url(), 'Example'));

        $v = $this->getJson($this->wsUrl($ws, 'portfolio/dividends'))->assertOk()->json('data');
        $row = collect($v['holdings'])->firstWhere('symbol', 'EXDV');
        $this->assertSame([1, 300.0, 185.0, 'quarterly', 5], [count($v['holdings']), (float) $row['forecast_1y'], (float) $row['received_12m'], $row['frequency'], $row['streak']]);
        $this->assertEqualsWithDelta(2.56 / 2.40 - 1, $row['growth_1y'], 0.0001);
        $this->assertSame('2027-02-10', $v['upcoming'][0]['ex_date'], 'next ex-date repeats the usual gap');
        $this->assertEquals(0.64 * 150, $v['upcoming'][0]['amount']);
        $this->assertEquals(100, $v['summary']['forward_12m']);
        $this->assertSame([2025, 2026, 2027], array_column($v['annual'], 'year'));
        $this->assertEquals([['taxable', 200.0, 185.0], ['pretax', 100.0, 0.0]], array_map(fn ($b) => [$b['key'], $b['forecast_1y'], $b['received_12m']], $v['tax_buckets']));
        $this->assertEquals([200, 100, 2500], [$row['forecast_taxable'], $row['forecast_sheltered'], $row['value_sheltered']]);

        $hits = $this->getJson($this->wsUrl($ws, 'search?q=exdv'))->assertOk()->json('data');
        $this->assertSame(['security', 'EXDV', '7500.00', 2], [$hits[0]['type'], $hits[0]['symbol'], $hits[0]['value'], $hits[0]['accounts']]);
        $this->assertCount(0, collect($hits)->where('type', 'instruments')->where('id', $inst), 'held instruments are not listed twice');

        $outsider = $this->makeUser('member-without-grants');
        $this->addMember($ws, $outsider);
        $this->signIn($outsider)->getJson($this->wsUrl($ws, 'portfolio/securities/EXDV'))->assertNotFound();
        $this->assertSame([], collect($this->getJson($this->wsUrl($ws, 'search?q=exdv'))->json('data'))->where('type', 'security')->all());
    }

    public function test_dividend_stats_only_project_active_schedules(): void
    {
        $today = strtotime('2026-11-20');
        $stopped = SecurityService::dividendStats([['date' => '2023-01-10', 'amount' => 0.5], ['date' => '2023-04-10', 'amount' => 0.5]], $today);
        $this->assertSame(['irregular', []], [$stopped['frequency'], $stopped['next']]);
        $monthly = SecurityService::dividendStats(array_map(fn ($m) => ['date' => sprintf('2026-%02d-01', $m), 'amount' => 0.1], range(1, 11)), $today);
        $this->assertSame(['monthly', '2026-12-02'], [$monthly['frequency'], $monthly['next'][0]]);
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketQuotesTest extends TestCase
{
    use RefreshDatabase;

    public function test_quotes_cover_only_held_tickers_and_infer_asset_class(): void
    {
        $this->travelTo(Carbon::parse('2026-11-23 11:00', 'America/New_York'));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'kind' => 'brokerage'])->json('data.id');
        $hold = function (string $sym, string $name, string $kind, string $value) use ($ws, $joint, $acct) {
            $inst = (string) Str::ulid();
            DB::table('instruments')->insert(['id' => $inst, 'workspace_id' => $ws->id, 'symbol' => $sym, 'name' => $name, 'kind' => $kind, 'currency' => 'USD', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
            DB::table('holdings')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $acct, 'instrument_id' => $inst, 'as_of' => now()->toDateString(),
                'quantity' => '10', 'price' => (string) ((float) $value / 10), 'market_value' => $value, 'currency' => 'USD', 'source' => 'manual', 'value_state' => 'actual',
                'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        };
        $hold('EXA', 'Example Total Market Index ETF', 'etf', '1000');
        $hold('EXB', 'Example Aggregate Bond ETF', 'etf', '500');
        $hold('EXMXX', 'Example Money Fund', 'etf', '200');

        $classes = collect($this->getJson($this->wsUrl($ws, 'portfolio'))->assertOk()->json('data.exposure.asset_class'))->pluck('key')->all();
        $this->assertEqualsCanonicalizing(['us_equity', 'bonds', 'cash'], $classes);

        $t = now()->getTimestamp();
        Http::fake(['query1.finance.yahoo.com/v8/finance/spark*' => fn ($r) => str_contains($r->url(), 'range=5d') ? Http::response([
            'EXA' => ['timestamp' => [$t - 3600, $t - 1800, $t], 'close' => [98, null, 103], 'chartPreviousClose' => 97.5],
        ]) : Http::response([
            'EXA' => ['timestamp' => [$t - 600, $t - 300], 'close' => [101, 102], 'previousClose' => 100.0],
            'EXB' => ['timestamp' => [], 'close' => null, 'chartPreviousClose' => 50.0],
        ])]);
        $q = $this->getJson($this->wsUrl($ws, 'market/quotes'))->assertOk()->json('data');
        $this->assertTrue($q['session']['cash_open']);
        $this->assertSame(['EXA'], array_keys($q['quotes']), 'funds without intraday prints are left out');
        $this->assertEquals(0.02, $q['quotes']['EXA']['change_pct']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'symbols=EXA%2CEXB') && ! str_contains($r->url(), 'EXMXX'));

        $h = $this->getJson($this->wsUrl($ws, 'market/history').'?range=5d')->assertOk()->json('data');
        $this->assertSame('5d', $h['range']);
        $this->assertSame([[$t - 3600, $t], [98, 103], 97.5], [$h['series']['EXA']['times'], $h['series']['EXA']['closes'], $h['series']['EXA']['previous_close']]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'range=5d') && str_contains($r->url(), 'interval=30m'));

        Http::fake(['query1.finance.yahoo.com/v1/finance/search*' => Http::response(['news' => [
            ['title' => '<b>Example</b> fund rallies', 'publisher' => 'Example Wire', 'link' => 'https://news.example.test/a', 'providerPublishTime' => $t],
            ['title' => 'Second take', 'link' => 'javascript:alert(1)'],
        ]])]);
        $n = $this->getJson($this->wsUrl($ws, 'market/news'))->assertOk()->json('data');
        $this->assertSame(['EXA', 20.0], [$n['movers'][0]['symbol'], (float) $n['movers'][0]['gain']]);
        $this->assertSame(['Example fund rallies', 'https://news.example.test/a', null], [$n['movers'][0]['headlines'][0]['title'], $n['movers'][0]['headlines'][0]['url'], $n['movers'][0]['headlines'][1]['url']]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'v1/finance/search') && str_contains($r->url(), 'q=EXA'));
    }
}

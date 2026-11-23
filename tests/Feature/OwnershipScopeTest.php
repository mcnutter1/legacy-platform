<?php

namespace Tests\Feature;

use App\Services\MarketFutures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner-scoped summaries (family, one person, several) and the pre-open futures window. */
class OwnershipScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_net_worth_and_portfolio_by_owner(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = fn (string $n, string $b) => $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => $n, 'birth_date' => $b])->json('data.id');
        $one = $person('Example One', '1980-01-01');
        $two = $person('Example Two', '1982-01-01');
        $kid = $person('Example Kid', '2016-01-01');
        $acct = function (string $name, ?string $owner, string $bal) use ($ws, $joint) {
            $id = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => $name, 'kind' => 'brokerage'])->json('data.id');
            DB::table('accounts')->where('id', $id)->update(['owner_person_id' => $owner]);
            $this->send('POST', $this->wsUrl($ws, 'r/balance_snapshots'), ['scope_id' => $joint->id, 'account_id' => $id, 'as_of' => now()->toDateString(), 'balance' => $bal])->assertCreated();

            return $id;
        };
        $acct('Example One IRA', $one, '100000');
        $acct('Example Two IRA', $two, '50000');
        $acct('Example Kid UTMA', $kid, '10000');
        $shared = $acct('Example Joint Brokerage', null, '40000');

        $nw = fn (?string $owners) => $this->getJson($this->wsUrl($ws, 'net-worth'.($owners ? "?owners={$owners}" : '')))->assertOk()->json('data');
        $this->assertEquals(200000, $nw(null)['net_worth']);
        $o = $nw($one);
        $this->assertEquals(100000 + 20000, $o['net_worth'], 'own account plus half of the unowned joint account');
        $this->assertSame(1, $o['assumed_owner_items']);
        $this->assertEquals(150000 + 40000, $nw("{$one},{$two}")['net_worth'], 'both adults hold all of the unowned account');
        $this->assertEquals(10000, $nw($kid)['net_worth']);
        $this->assertEquals(200000, $nw("{$one},{$two},{$kid}")['net_worth'], 'everyone selected is the family view');

        $this->send('POST', $this->wsUrl($ws, 'ownership/assign'), ['subject_type' => 'account', 'subject_id' => $shared, 'owners' => [['person_id' => $one, 'fraction' => 0.5], ['person_id' => $two, 'fraction' => 0.5]]])->assertOk();
        $this->send('POST', $this->wsUrl($ws, 'ownership/assign'), ['subject_type' => 'account', 'subject_id' => $shared, 'owners' => [['person_id' => $one, 'fraction' => 0.7]]])->assertStatus(422);
        $o = $nw($one);
        $this->assertEquals(120000, $o['net_worth']);
        $this->assertSame(0, $o['assumed_owner_items']);
        $items = collect($this->getJson($this->wsUrl($ws, 'ownership/items'))->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('recorded', $items[$shared]['source']);
        $this->getJson($this->wsUrl($ws, 'net-worth?owners=01M80000000000000000000000'))->assertNotFound();
    }

    public function test_futures_show_only_between_sessions(): void
    {
        $et = fn (string $s) => Carbon::parse($s, 'America/New_York');
        $this->assertTrue(MarketFutures::session($et('2026-11-22 19:00'))['window'], 'Sunday evening');
        $this->assertTrue(MarketFutures::session($et('2026-11-23 08:15'))['window'], 'weekday pre-market');
        $this->assertFalse(MarketFutures::session($et('2026-11-23 10:00'))['window'], 'cash market open');
        $this->assertFalse(MarketFutures::session($et('2026-11-23 16:30'))['window'], 'just after the close: the day just ended');
        $this->assertTrue(MarketFutures::session($et('2026-11-23 18:30'))['window'], 'evening futures session');
        $this->assertFalse(MarketFutures::session($et('2026-11-24 17:30'))['window'], 'daily futures break');
        $this->assertFalse(MarketFutures::session($et('2026-11-27 17:30'))['window'], 'Friday after the futures close');
        $this->assertFalse(MarketFutures::session($et('2026-11-28 12:00'))['window'], 'Saturday');
        $this->assertSame('2026-11-30T09:30:00-05:00', MarketFutures::session($et('2026-11-28 12:00'))['next_cash_open']);

        $now = $et('2026-11-23 08:15');
        $this->travelTo($now);
        Http::fake(['query1.finance.yahoo.com/*' => Http::response(['chart' => ['result' => [['meta' => ['regularMarketPrice' => 101.0, 'previousClose' => 100.0,
            'regularMarketTime' => $now->getTimestamp() - 60, 'shortName' => 'Example future'], 'indicators' => ['quote' => [['close' => [100.5, 101.0]]]]]]]])]);
        $u = $this->makeUser('owner');
        [$ws] = $this->makeWorkspace($u);
        $f = $this->signIn($u)->getJson($this->wsUrl($ws, 'market/futures'))->assertOk()->json('data');
        $this->assertTrue($f['active']);
        $this->assertCount(3, $f['quotes']);
        $this->assertEquals(0.01, $f['quotes'][0]['change_pct']);
        Http::assertSentCount(3);

        $this->travelTo($et('2026-11-23 11:00'));
        $this->assertFalse($this->getJson($this->wsUrl($ws, 'market/futures'))->json('data.active'));
        Http::assertSentCount(3);
    }
}

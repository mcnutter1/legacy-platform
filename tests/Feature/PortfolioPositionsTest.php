<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Portfolio positions: a synced position missing from the account's latest snapshot is closed, not shown with an old price. */
class PortfolioPositionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_positions_dropped_from_the_latest_sync_are_closed_and_manual_ones_carry_forward(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 3));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'kind' => 'brokerage'])->json('data.id');
        $conn = (string) Str::ulid();
        $inst = fn (string $sym) => tap((string) Str::ulid(), fn ($id) => DB::table('instruments')->insert(['id' => $id, 'workspace_id' => $ws->id, 'symbol' => $sym,
            'name' => "Example {$sym}", 'kind' => 'equity', 'currency' => 'USD', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]));
        $hold = fn (string $instrument, string $on, string $value, string $source = 'snowball', ?string $ref = null) => DB::table('holdings')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $acct, 'instrument_id' => $instrument, 'as_of' => $on,
            'quantity' => '1', 'price' => $value, 'market_value' => $value, 'currency' => 'USD', 'price_as_of' => $on, 'source' => $source, 'source_ref' => $ref,
            'value_state' => 'actual', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        [$keep, $sold, $bond] = [$inst('EXA'), $inst('EXB'), $inst('EXC')];
        $hold($keep, '2026-11-25', '100', 'snowball', $conn);
        $hold($sold, '2026-11-25', '50', 'snowball', $conn);
        $hold($keep, '2026-12-03', '110', 'snowball', $conn);
        $hold($bond, '2026-11-01', '1000', 'manual');

        $p = $this->getJson($this->wsUrl($ws, 'portfolio'))->assertOk()->json('data');
        $symbols = collect($p['positions'])->pluck('symbol')->sort()->values()->all();
        $this->assertSame(['EXA', 'EXC'], $symbols, 'EXB was not in the latest sync; the manual position carries forward');
        $this->assertSame(['EXC'], array_column($p['coverage']['stale_prices'], 'symbol'), 'only the hand-entered price is old');
        $this->assertEquals(1110, (float) $p['total_value']);
    }
}

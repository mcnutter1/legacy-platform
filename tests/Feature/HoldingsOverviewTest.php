<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Overview rows for Real estate, Assets and Debts: value, cost, secured debt and equity. */
class HoldingsOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_values_loans_and_equity_per_record(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $post = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $data + ['scope_id' => $joint->id])->assertCreated()->json('data.id');
        $home = $post('properties', ['name' => 'Example Home', 'kind' => 'primary', 'purchase_price' => '500000', 'acquired_on' => '2020-01-01', 'annual_property_tax' => '9000']);
        $car = $post('assets', ['name' => 'Example Sedan', 'kind' => 'vehicle', 'cost' => '40000']);
        $val = $post('valuations', ['subject_type' => 'property', 'subject_id' => $home, 'purpose' => 'market', 'value' => '700000', 'as_of' => now()->subMonth()->toDateString(), 'method' => 'comps']);
        DB::table('valuations')->where('id', $val)->update(['status' => 'accepted']);
        $post('liabilities', ['name' => 'Example Mortgage', 'kind' => 'mortgage', 'current_balance' => '350000', 'interest_rate' => '0.06', 'payment_amount' => '2500',
            'payment_frequency' => 'monthly', 'collateral_type' => 'property', 'collateral_id' => $home, 'original_principal' => '400000', 'status' => 'active']);
        $post('liabilities', ['name' => 'Example Card', 'kind' => 'credit_card', 'current_balance' => '50000', 'interest_rate' => '0.2', 'payment_amount' => '1000', 'payment_frequency' => 'monthly', 'status' => 'active']);
        $post('liabilities', ['name' => 'Example Auto Loan', 'kind' => 'auto', 'current_balance' => '30000', 'collateral_type' => 'asset', 'collateral_id' => $car, 'status' => 'active']);

        $p = $this->getJson($this->wsUrl($ws, 'holdings/property'))->assertOk()->json('data');
        $this->assertSame(['700000.0000', '200000.0000', '350000.0000', '350000.0000', '0.5000'], [$p['rows'][0]['value'], $p['rows'][0]['gain'], $p['rows'][0]['debt'], $p['rows'][0]['equity'], $p['rows'][0]['ltv']]);
        $this->assertSame('9000.0000', $p['totals']['property_tax']);

        $a = $this->getJson($this->wsUrl($ws, 'holdings/asset'))->assertOk()->json('data');
        $this->assertSame([true, '40000.0000', null], [$a['rows'][0]['at_cost'], $a['rows'][0]['value'], $a['rows'][0]['gain']]);

        $d = $this->getJson($this->wsUrl($ws, 'holdings/liability'))->assertOk()->json('data');
        $m = collect($d['rows'])->firstWhere('name', 'Example Mortgage');
        $this->assertSame(['Example Home', '0.5000', '0.1250'], [$m['collateral']['name'], $m['ltv'], $m['paid_down']]);
        $auto = collect($d['rows'])->firstWhere('name', 'Example Auto Loan');
        $this->assertSame(['40000.0000', 'cost', '0.7500'], [$auto['collateral']['value'], $auto['collateral']['value_method'], $auto['ltv']], 'Unvalued collateral counts at cost');
        $this->assertSame(['430000.0000', '3500.0000', '380000.0000'], [$d['totals']['balance'], $d['totals']['monthly_payment'], $d['totals']['secured']]);
        $this->assertEqualsWithDelta(0.0775, (float) $d['totals']['weighted_rate'], 0.00001);
        $this->getJson($this->wsUrl($ws, 'holdings/account'))->assertStatus(404);
    }
}

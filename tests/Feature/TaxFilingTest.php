<?php

namespace Tests\Feature;

use App\Services\Tax\TaxInputBuilder;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Last year's filed return and forms: approval, Form 1098 interest, prior-year safe harbor, rate entry. */
class TaxFilingTest extends TestCase
{
    use RefreshDatabase;

    public function test_forms_approve_1098_sets_interest_and_filed_return_becomes_prior_year(): void
    {
        $y = (int) now()->format('Y');
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $unit = fn (int $year) => $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => "Example {$year}", 'tax_year' => $year,
            'filing_status' => 'single', 'primary_person_id' => $person])->assertCreated()->json('data.id');
        $last = $unit($y - 1);
        $this_ = $unit($y);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->json('data.id');

        $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Bad rate', 'kind' => 'mortgage', 'current_balance' => '1', 'interest_rate' => '6.5'])
            ->assertStatus(422);
        $loan = $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Home loan', 'kind' => 'mortgage', 'current_balance' => '400000',
            'interest_rate' => '0.03', 'collateral_type' => 'property', 'collateral_id' => $home, 'deductible_interest_kind' => 'qualified_residence'])->assertCreated()->json('data.id');

        $f = $this->send('POST', $this->wsUrl($ws, 'r/tax_documents'), ['scope_id' => $joint->id, 'tax_year' => $y - 1, 'form' => '1098', 'payer' => 'Example Servicing',
            'boxes' => ['box2' => '410000']])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "tax/documents/{$f}/approve"))->assertStatus(422)->assertJsonPath('error.details.boxes', ['box1']);
        $doc = DB::table('tax_documents')->find($f);
        $this->send('PATCH', $this->wsUrl($ws, "r/tax_documents/{$f}"), ['boxes' => ['box1' => '12339.04', 'box2' => '410000', 'liability_id' => $loan]], ['If-Match' => '"'.$doc->edit_version.'"'])->assertOk();
        $this->send('POST', $this->wsUrl($ws, "tax/documents/{$f}/approve"))->assertOk();
        $this->send('POST', $this->wsUrl($ws, "tax/documents/{$f}/approve"))->assertStatus(409);

        $ctx = new AccessContext($u, $ws, $m);
        $prior = (new TaxInputBuilder($ctx))->build($last);
        $this->assertEquals(12339.04, (float) $prior['itemized']['mortgage_interest'], 'the approved 1098 is the year\'s actual interest');
        $row = collect($this->signIn($u)->getJson($this->wsUrl($ws, 'debts/interest?year='.($y - 1)))->json('data.debts'))->firstWhere('id', $loan);
        $this->assertSame(['form_1098', '12339.04', 'actual'], [$row['ytd_source'], $row['ytd'], $row['method']]);

        $now = (new TaxInputBuilder($ctx))->build($this_);
        $this->assertNull($now['prior_year']['federal_total_tax']);
        $this->send('POST', $this->wsUrl($ws, 'r/tax_inputs'), ['scope_id' => $joint->id, 'tax_unit_id' => $last, 'key' => 'filed_return', 'jurisdiction' => 'US',
            'value' => ['agi' => '713513', 'total_tax' => '169201', 'balance_due' => '16629', 'refund' => '0', 'total_payments' => '152572']])->assertCreated();
        $now = (new TaxInputBuilder($ctx))->build($this_);
        $this->assertSame(['169201', '713513'], [rtrim(rtrim($now['prior_year']['federal_total_tax'], '0'), '.'), rtrim(rtrim($now['prior_year']['federal_agi'], '0'), '.')]);
        $this->assertStringNotContainsString('Prior-year federal tax is unknown', implode(' ', $now['missing_inputs']));

        $o = $this->signIn($u)->getJson($this->wsUrl($ws, 'earnings/overview?year='.($y - 1)))->assertOk()->json('data');
        $this->assertSame('713513.0000', $o['filed']['US']['agi']);
        $h = collect($o['history'])->firstWhere('year', $y - 1);
        $this->assertSame(['filed', '169201.00', '16629.00'], [$h['status'], $h['total_tax'], $h['balance_due']]);
    }
}

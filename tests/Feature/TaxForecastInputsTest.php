<?php

namespace Tests\Feature;

use App\Services\Tax\TaxInputBuilder;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Current-year forecast without a W-2, mortgage statements or property-tax bills: payroll, balances × rates and public-record taxes stand in. */
class TaxForecastInputsTest extends TestCase
{
    use RefreshDatabase;

    public function test_deduction_election_is_saved_on_the_unit_and_reaches_the_engine_input(): void
    {
        $y = (int) now()->format('Y');
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => $y, 'filing_status' => 'single',
            'primary_person_id' => $person])->json('data.id');
        $build = fn () => (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit)['itemized']['election'];
        $this->assertSame('auto', $build());
        $this->send('PUT', $this->wsUrl($ws, "tax/units/{$unit}/deduction-election"), ['election' => 'itemized'])->assertOk();
        $this->assertSame('itemized', $build());
        $this->send('PUT', $this->wsUrl($ws, "tax/units/{$unit}/deduction-election"), ['election' => 'auto'])->assertOk();
        $this->assertSame('auto', $build());
        $this->assertSame(1, DB::table('tax_inputs')->where('tax_unit_id', $unit)->where('key', 'itemized.election')->count());
        $this->send('PUT', $this->wsUrl($ws, "tax/units/{$unit}/deduction-election"), ['election' => 'maybe'])->assertStatus(422);
    }

    public function test_forecast_uses_payroll_property_tax_and_estimated_mortgage_interest(): void
    {
        $y = (int) now()->format('Y');
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => $y, 'filing_status' => 'single',
            'primary_person_id' => $person])->assertCreated()->json('data.id');
        $emp = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $person, 'employer_name' => 'Example Corp',
            'pay_frequency' => 'biweekly'])->assertCreated()->json('data.id');
        DB::table('payroll_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'employment_id' => $emp, 'person_id' => $person,
            'pay_date' => "{$y}-06-12", 'status' => 'approved', 'gross' => '10000', 'net' => '5135',
            'current' => json_encode(['gross' => '10000', 'bonus' => '2000', 'federal_withholding' => '2000', 'social_security' => '620', 'medicare' => '145', 'pretax_401k' => '1000', 'medical_premium' => '100']),
            'ytd' => json_encode(['gross' => '120000', 'bonus' => '2000', 'federal_withholding' => '24000', 'social_security' => '7440', 'medicare' => '1740', 'pretax_401k' => '12000', 'medical_premium' => '1200']),
            'created_at' => now(), 'updated_at' => now()]);

        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary', 'annual_property_tax' => '9000'])
            ->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Home loan', 'kind' => 'mortgage', 'current_balance' => '400000',
            'interest_rate' => '0.06', 'collateral_type' => 'property', 'collateral_id' => $home, 'deductible_interest_kind' => 'qualified_residence'])->assertCreated();
        $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Second loan', 'kind' => 'heloc', 'current_balance' => '50000',
            'deductible_interest_kind' => 'qualified_residence'])->assertCreated();

        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $w = $in['income']['wages'][0];
        // 14 more biweekly paychecks after June 12 at the regular (non-bonus) amount.
        $this->assertSame(['203400.00', '229400.00', '52000.00', '26000.00'], [$w['box1'], $w['box3'], $w['fed_wh'], $w['box12']['D']]);
        $this->assertSame('9000', rtrim(rtrim($in['itemized']['real_estate_tax'], '0'), '.'));
        $this->assertEquals(24000, (float) $in['itemized']['mortgage_interest']);
        $this->assertSame('450000', rtrim(rtrim($in['itemized']['mortgage_principal_outstanding'], '0'), '.'));
        $all = implode(' ', $in['assumptions']);
        $this->assertStringContainsString('public-record annual tax', $all);
        $this->assertStringContainsString('balance × rate', $all);
        $this->assertStringContainsString('Second loan: Enter the interest rate', implode(' ', $in['missing_inputs']));
        $this->assertStringContainsString('W-2 not yet received', implode(' ', $in['missing_inputs']));

        // An open installment replaces the public-record estimate.
        DB::table('property_tax_installments')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'property_id' => $home,
            'tax_year' => $y, 'quarter' => 4, 'due_on' => "{$y}-11-01", 'amount' => '2500', 'status' => 'projected', 'created_at' => now(), 'updated_at' => now()]);
        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $this->assertSame('2500', rtrim(rtrim($in['itemized']['real_estate_tax'], '0'), '.'));
    }

    public function test_statement_interest_ytd_projects_to_year_end_and_rental_loans_go_to_schedule_e_once(): void
    {
        $y = (int) now()->format('Y');
        $this->travelTo(\Illuminate\Support\Carbon::create($y, 7, 2));
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => $y, 'filing_status' => 'single',
            'primary_person_id' => $person])->json('data.id');
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->json('data.id');
        $shore = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Shore', 'kind' => 'rental_str'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/property_stays'), ['scope_id' => $joint->id, 'property_id' => $shore, 'kind' => 'guest', 'check_in' => "{$y}-06-01",
            'check_out' => "{$y}-06-08", 'gross_rent' => '2000'])->assertCreated();
        $loan = $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Home loan', 'kind' => 'mortgage', 'current_balance' => '400000',
            'interest_rate' => '0.06', 'collateral_type' => 'property', 'collateral_id' => $home, 'deductible_interest_kind' => 'qualified_residence',
            'interest_ytd' => '12000', 'interest_ytd_as_of' => "{$y}-06-30"])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Shore loan', 'kind' => 'mortgage', 'current_balance' => '100000',
            'collateral_type' => 'property', 'collateral_id' => $shore, 'deductible_interest_kind' => 'qualified_residence',
            'interest_ytd' => '3000', 'interest_ytd_as_of' => "{$y}-06-30"])->assertCreated();

        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $home = (float) $in['itemized']['mortgage_interest'];
        $this->assertGreaterThan(24000, $home, 'half a year paid plus the rest at balance × rate');
        $this->assertLessThan(24200, $home);
        $shoreExp = collect($in['income']['rentals'])->firstWhere('name', 'Example Shore')['expenses'];
        $this->assertEqualsWithDelta(6000, (float) $shoreExp['mortgage_interest'], 50, 'no rate: year-to-date pace, on Schedule E only');

        $rows = collect($this->signIn($u)->getJson($this->wsUrl($ws, "debts/interest?year={$y}"))->assertOk()->json('data.debts'))->keyBy('name');
        $this->assertSame(['schedule_a', 'statement', '12000.00', 'ytd_plus_rate'], [$rows['Home loan']['treatment'], $rows['Home loan']['ytd_source'], $rows['Home loan']['ytd'], $rows['Home loan']['method']]);
        $this->assertSame(['schedule_e', 'ytd_pace'], [$rows['Shore loan']['treatment'], $rows['Shore loan']['method']]);

        // A payment recorded after the statement date adds to the statement's year-to-date figure.
        $this->send('POST', $this->wsUrl($ws, 'r/liability_payments'), ['scope_id' => $joint->id, 'liability_id' => $loan, 'paid_on' => "{$y}-07-01", 'total' => '2500', 'interest' => '1990'])->assertCreated();
        $rows = collect($this->signIn($u)->getJson($this->wsUrl($ws, "debts/interest?year={$y}"))->assertOk()->json('data.debts'))->keyBy('name');
        $this->assertSame(['statement', '13990.00', "{$y}-07-01"], [$rows['Home loan']['ytd_source'], $rows['Home loan']['ytd'], $rows['Home loan']['ytd_as_of']]);
    }
}

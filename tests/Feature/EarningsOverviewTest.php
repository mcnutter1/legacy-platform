<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EarningsOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_combines_latest_run_paid_to_date_monthly_projection_and_history(): void
    {
        $y = (int) now()->format('Y');
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => $y, 'filing_status' => 'single',
            'primary_person_id' => $person])->json('data.id');
        $prior = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example prior', 'tax_year' => $y - 1, 'filing_status' => 'single',
            'primary_person_id' => $person])->json('data.id');
        $emp = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $person, 'employer_name' => 'Example Corp', 'pay_frequency' => 'monthly'])->json('data.id');

        $run = function (string $unitId, int $year, array $summary, array $income, string $at) use ($ws, $joint) {
            DB::table('tax_runs')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'tax_unit_id' => $unitId, 'tax_year' => $year,
                'scenario' => 'forecast', 'kind' => 'forecast', 'status' => 'estimate', 'summary' => json_encode($summary),
                'input_manifest' => json_encode(['income' => $income, 'itemized' => ['real_estate_tax' => '9000'], 'missing_inputs' => ['W-2 not yet received'], 'assumptions' => ['Wages projected']]),
                'created_at' => $at, 'updated_at' => $at, 'edit_version' => 1]);
        };
        $run($prior, $y - 1, ['federal' => ['agi' => '90000', 'total_tax' => '15000'], 'combined' => ['total_tax' => '18000', 'balance_due' => '0', 'refund' => '500']], [], now()->subYear()->toDateTimeString());
        $run($unit, $y, ['federal' => ['agi' => '118000', 'total_tax' => '20000', 'withholding' => '21000', 'marginal_rate' => '0.24', 'effective_rate' => '0.17'],
            'nj' => ['total_tax' => '4000', 'withholding' => '3500'], 'combined' => ['total_tax' => '24000', 'balance_due' => '500', 'refund' => '1000'],
            'rentals' => [['property_id' => 'p1', 'name' => 'Example Cottage', 'schedule_e' => ['net' => '-2000'], 'allowed' => '0']]],
            ['wages' => [['person' => $person, 'employer' => 'Example Corp', 'box1' => '120000', 'fed_wh' => '21000', 'nj_wh' => '3500', 'ss_tax' => '7440', 'medicare_tax' => '1740',
                'gross' => '135000', 'pretax' => ['401k' => '12000', 'health' => '3000'], 'facts' => ['payroll_snapshot:x']]],
                'schedule_c' => [['person' => $person, 'name' => 'Example Consulting', 'gross' => '5000', 'expenses' => ['office' => '1000']]],
                'rentals' => [['property_id' => 'p1', 'name' => 'Example Cottage', 'rents' => '3000', 'expenses' => ['cleaning' => '5000']]],
                'interest' => [['amount' => '250']]], now()->subMinutes(5)->toDateTimeString());
        DB::table('payroll_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'employment_id' => $emp, 'person_id' => $person,
            'pay_date' => "{$y}-06-30", 'status' => 'approved', 'approved_at' => now(), 'gross' => '10000', 'net' => '7000',
            'current' => json_encode(['gross' => '10000', 'federal_withholding' => '1750', 'nj_withholding' => '300', 'social_security' => '620', 'medicare' => '145']),
            'ytd' => json_encode(['gross' => '60000', 'federal_withholding' => '10500', 'nj_withholding' => '1800', 'social_security' => '3720', 'medicare' => '870']),
            'created_at' => now(), 'updated_at' => now()]);

        $d = $this->signIn($u)->getJson($this->wsUrl($ws, "earnings/overview?year={$y}"))->assertOk()->json('data');
        $r = $d['run'];
        $this->assertTrue($r['stale'], 'a paycheck approved after the run makes it stale');
        $this->assertSame(['wages', 'business', 'rentals', 'investment'], array_column($r['income'], 'key'));
        $this->assertSame(['135000.00', '4000.00', '0.00', '250.00'], array_column($r['income'], 'amount'), 'wages at gross pay; rental shows the allowed (passive-limited) amount');
        $this->assertSame(['120000.00', ['401k' => '12000.00', 'health' => '3000.00']], [$r['income'][0]['items'][0]['taxable'], $r['income'][0]['items'][0]['pretax']]);
        $this->assertSame(['139250.00', '15000.00', '24000.00', '9180.00', '91070.00'],
            [$r['combined']['total_income'], $r['combined']['pretax_deductions'], $r['combined']['total_tax'], $r['combined']['fica'], $r['combined']['after_tax']], 'total income is above AGI by the pre-tax deductions');
        $this->assertSame(['10500.00', '1800.00'], [$d['paid']['federal_withholding'], $d['paid']['nj_withholding']]);
        $this->assertSame('10000.00', $d['monthly'][5]['wages']);
        $this->assertSame(['0.00', '10000.00', '10000.00'], [$d['monthly'][6]['wages'], $d['monthly'][6]['projected_wages'], $d['monthly'][11]['projected_wages']]);
        $this->assertSame([$y - 1, $y], array_column($d['history'], 'year'));
        $this->assertSame('18000.00', $d['history'][0]['total_tax']);
        $this->assertSame(['W-2 not yet received'], $r['missing_inputs']);

        // A member with no tax or payroll grants sees nothing.
        $other = $this->makeUser('member-without-grants');
        $this->addMember($ws, $other);
        $o = $this->signIn($other)->getJson($this->wsUrl($ws, "earnings/overview?year={$y}"))->assertOk()->json('data');
        $this->assertNull($o['unit']);
        $this->assertSame([], $o['history']);
        $this->assertSame('0.00', $o['monthly'][5]['wages']);
        $this->assertSame('0.00', $o['paid']['federal_withholding']);
    }
}

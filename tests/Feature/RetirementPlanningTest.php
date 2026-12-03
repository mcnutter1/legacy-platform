<?php

namespace Tests\Feature;

use App\Jobs\JobService;
use App\Jobs\RunnerClient;
use App\Services\Planning\SocialSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Retirement: Social Security from an earnings record, guided setup, dashboard results through end of life. */
class RetirementPlanningTest extends TestCase
{
    use RefreshDatabase;

    public function test_pia_from_an_average_earnings_record(): void
    {
        // Born 1965: eligible 2027, earnings indexed to the 2025 AWI. Forty years at the national average wage index each
        // year index to 72,800.33, so AIME = floor(35 x 72,800.33 / 420) = 6,066 and
        // PIA = 0.90 x 1,340 + 0.32 x (6,066 - 1,340) = 2,718.32 -> 2,718.30 (rounded down to the dime).
        $earnings = [];
        foreach (range(1987, 2025) as $y) {
            $earnings[$y] = SocialSecurity::AWI[$y];
        }
        $e = SocialSecurity::estimate('1965-06-15', $earnings, 72800.33, 2027, null, 2026);
        $this->assertSame([2027, 2025, 6066, 2718.3], [$e['eligibility_year'], $e['indexing_year'], $e['aime'], $e['pia']]);
        $this->assertSame('earnings', $e['method']);
        $this->assertTrue($e['insured']);
        $this->assertSame(67 * 12, $e['fra']['months']);
        $opt = collect($e['claim_options'])->keyBy('age');
        $this->assertSame([floor(2718.3 * 0.7), 2718.0, floor(2718.3 * 1.24)], [$opt[62]['monthly'], $opt[67]['monthly'], $opt[70]['monthly']]);

        // Earnings above the taxable maximum are capped; missing years inside the career are flagged.
        $gappy = SocialSecurity::estimate('1965-06-15', [2010 => 500000, 2012 => 50000], 0, 2027, null, 2026);
        $this->assertTrue(collect($gappy['years'])->firstWhere('year', 2010)['capped']);
        $this->assertSame(106800.0, collect($gappy['years'])->firstWhere('year', 2010)['earnings']);
        $this->assertContains(2011, $gappy['missing_years']);
        $this->assertFalse($gappy['insured'], 'eight credits are not enough');
        $this->assertSame(0.0, $gappy['pia']);

        // Already eligible: COLAs from the eligibility year apply; January 1 birthdays count as the prior year.
        $old = SocialSecurity::estimate('1962-01-01', $earnings, 0, 2026, null, 2026);
        $this->assertSame(2023, $old['eligibility_year']);
        $this->assertSame([2023, 2024, 2025, 2026], array_column($old['colas'], 'year'));
        $this->assertGreaterThan($old['computed_pia'] * 0 + 1000, $old['computed_pia']);

        // A statement PIA is used when there is no earnings record.
        $st = SocialSecurity::estimate('1980-03-01', [], 0, null, 3100, 2026);
        $this->assertSame(['statement', 3100.0], [$st['method'], $st['pia']]);
    }

    public function test_guided_setup_runs_a_plan_through_end_of_life(): void
    {
        if (! is_executable((string) config('legacy.runner.python'))) {
            $this->markTestSkipped('Runner virtualenv not available (runners/.venv).');
        }
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $a = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example One', 'birth_date' => '1980-05-01'])->json('data');
        $b = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Two'])->json('data');
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'kind' => 'brokerage'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/balance_snapshots'), ['scope_id' => $joint->id, 'account_id' => $acct, 'as_of' => now()->toDateString(), 'balance' => '900000'])->assertCreated();

        $d = $this->getJson($this->wsUrl($ws, 'planning/retirement'))->assertOk()->json('data');
        $this->assertTrue($d['setup_needed']);
        $this->assertCount(2, $d['household']);

        $est = $this->send('POST', $this->wsUrl($ws, 'planning/social-security/estimate'), ['birth_date' => '1980-05-01', 'earnings' => ['2020' => 100000, '2021' => 110000],
            'future_earnings' => 120000, 'retire_year' => 2040])->assertOk()->json('data');
        $this->assertSame('earnings', $est['method']);
        $this->assertGreaterThan(0, $est['pia']);

        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Shore House', 'kind' => 'second_home', 'purchase_price' => '600000'])
            ->assertCreated()->json('data.id');
        $loan = $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Example Shore Mortgage', 'kind' => 'mortgage', 'current_balance' => '500000',
            'interest_rate' => '0.06', 'payment_amount' => '5000', 'escrow_amount' => '1500', 'collateral_type' => 'property', 'collateral_id' => $home])->assertCreated()->json('data.id');
        $res = $this->send('POST', $this->wsUrl($ws, 'planning/retirement/setup'), [
            'participants' => [$a['id'], $b['id']],
            'people' => [
                ['id' => $a['id'], 'retire_age' => 60, 'death_age' => 92, 'ss_claim_age' => 67, 'salary' => 150000,
                    'ss' => ['earnings' => ['2020' => 100000, '2021' => 110000, '2022' => 120000], 'source' => 'ssa_statement']],
                ['id' => $b['id'], 'birth_date' => '1982-02-02', 'edit_version' => $b['edit_version'], 'retire_age' => 62, 'death_age' => 95, 'ss_claim_age' => 70,
                    'ss' => ['statement_pia' => 2100, 'source' => 'ssa_statement']],
            ],
            'assumptions' => ['inflation' => 0.025, 'essential_spending' => 60000, 'discretionary_spending' => 20000, 'healthcare_pre65' => 12000, 'healthcare_65' => 6000],
            'events' => [['kind' => 'inheritance', 'amount' => 100000, 'age' => 70, 'person' => $a['id'], 'label' => 'Example inheritance', 'today_dollars' => true],
                ['kind' => 'education', 'amount' => 30000, 'year' => (int) now()->year + 5, 'repeat_years' => 4, 'label' => 'College']],
        ]);
        $this->assertSame(201, $res->status(), (string) $res->getContent());
        $res = $res->json('data');
        $this->assertSame('1982-02-02', DB::table('persons')->where('id', $b['id'])->value('birth_date'));
        $this->assertSame(2, DB::table('ss_profiles')->where('workspace_id', $ws->id)->count());
        $this->assertCount(2, $res['runs']);

        $jobs = app(JobService::class);
        foreach (['interactive', 'bulk'] as $q) {
            while ($job = $jobs->claim($q)) {
                $jobs->execute($job, app(RunnerClient::class));
            }
        }

        $d = $this->getJson($this->wsUrl($ws, 'planning/retirement'))->assertOk()->json('data');
        $this->assertFalse($d['setup_needed']);
        $det = $d['runs']['deterministic'];
        $this->assertNotNull($det);
        $this->assertFalse($det['stale']);
        $years = array_column($det['years'], 'year');
        $this->assertSame(1982 + 95, max($years), 'projection runs to the end of the longest planning life');
        $one = collect($d['people'])->firstWhere('id', $a['id']);
        $this->assertSame('earnings', $one['social_security']['method']);
        $two = collect($d['people'])->firstWhere('id', $b['id']);
        $this->assertEquals(2100, $two['social_security']['pia']);
        $labels = array_column($det['summary']['milestones'], 'label');
        $this->assertContains('Example inheritance', $labels);
        $this->assertSame(4, count(array_filter($labels, fn ($l) => $l === 'College')));
        $this->assertArrayHasKey('sustainable_spending_real', $det['summary']);
        $this->assertNotEmpty($det['summary']['retirement_options']);
        $this->assertNotNull($d['runs']['montecarlo']['summary']['probability_success']);
        $input = json_decode((string) DB::table('plan_runs')->where('id', $det['id'])->value('input_manifest'), true);
        $inh = collect($input['events'])->firstWhere('label', 'Example inheritance');
        $this->assertSame(2050, $inh['year']);
        $this->assertEqualsWithDelta(100000 * 1.025 ** (2050 - $input['start_year']), $inh['amount'], 1);
        $this->assertSame(2100.0, (float) collect($input['people'])->firstWhere('id', $b['id'])['ss_pia']);
        // Escrow is not debt service: the loan amortizes on principal & interest; taxes/insurance stay a cost of the home after payoff.
        $this->assertEqualsWithDelta(3500 * 12, collect($input['liabilities'])->firstWhere('id', $loan)['payment'], 0.01);
        $this->assertEqualsWithDelta(1500 * 12, collect($input['properties'])->firstWhere('id', $home)['annual_cost'], 0.01);

        // Editing the scenario marks results stale until re-run.
        $this->travel(5)->seconds();
        $this->send('POST', $this->wsUrl($ws, 'planning/retirement/setup'), [
            'plan_id' => $res['plan_id'], 'plan_version' => $d['plan']['edit_version'], 'scenario_id' => $res['scenario_id'], 'scenario_version' => $d['scenario']['edit_version'],
            'participants' => [$a['id']], 'people' => [['id' => $a['id'], 'retire_age' => 62, 'death_age' => 92, 'ss_claim_age' => 67]],
            'assumptions' => ['essential_spending' => 60000], 'run' => false,
        ])->assertCreated();
        $d = $this->getJson($this->wsUrl($ws, 'planning/retirement'))->assertOk()->json('data');
        $this->assertTrue($d['runs']['deterministic']['stale']);
        $this->assertSame([$a['id']], $d['plan']['participant_person_ids']);

        // Invisible scenarios are 404.
        $this->getJson($this->wsUrl($ws, 'planning/retirement?scenario='.Str::ulid()))->assertNotFound();
    }
}

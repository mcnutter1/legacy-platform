<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmploymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_employment_detail_links_roles_pay_w2s_insurance_and_equity(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $post = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $data + ['scope_id' => $joint->id])->assertCreated()->json('data');
        $person = $post('persons', ['display_name' => 'Example Person', 'birth_date' => '1985-01-01']);
        $job = $post('employments', ['person_id' => $person['id'], 'employer_name' => 'Example Works Inc', 'title' => 'Analyst', 'start_on' => '2020-01-06', 'base_salary' => '100000', 'pay_frequency' => 'biweekly']);
        $post('employment_roles', ['employment_id' => $job['id'], 'title' => 'Analyst', 'effective_on' => '2020-01-06', 'base_salary' => '100000', 'change_reason' => 'hire']);
        $post('employment_roles', ['employment_id' => $job['id'], 'title' => 'Senior Analyst', 'effective_on' => '2023-03-01', 'base_salary' => '125000', 'change_reason' => 'promotion']);
        $post('employment_roles', ['employment_id' => $job['id'], 'title' => 'Manager', 'effective_on' => now()->addYear()->toDateString(), 'base_salary' => '150000']);
        $post('employment_benefits', ['employment_id' => $job['id'], 'kind' => 'health', 'name' => 'Example PPO', 'employee_cost' => '200', 'cost_frequency' => 'per_paycheck']);
        $y = (int) now()->format('Y');
        $snap = $post('payroll_snapshots', ['employment_id' => $job['id'], 'person_id' => $person['id'], 'pay_date' => "{$y}-01-15", 'gross' => '4807.69', 'net' => '3300', 'current' => ['bonus' => '0']]);
        DB::table('payroll_snapshots')->where('id', $snap['id'])->update(['status' => 'approved']);
        $w2 = $post('tax_documents', ['tax_year' => $y - 1, 'form' => 'W-2', 'person_id' => $person['id'], 'payer' => 'EXAMPLE WORKS', 'boxes' => ['box1' => '110000', 'box5' => '121000']]);
        $life = $post('insurance_policies', ['name' => 'Group life', 'kind' => 'group_life', 'face_amount' => '250000', 'owner_type' => 'person', 'owner_id' => $person['id'],
            'insured' => [['person_id' => $person['id']]], 'employment_id' => $job['id'], 'status' => 'active']);
        $grant = $post('equity_grants', ['person_id' => $person['id'], 'employment_id' => $job['id'], 'company_name' => 'Example Works Inc', 'grant_type' => 'rsu', 'grant_date' => '2023-03-01',
            'units' => '400', 'vest_start_date' => '2023-03-01', 'vesting' => ['cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 12]]);
        $this->send('POST', $this->wsUrl($ws, "equity/grants/{$grant['id']}/tranches"), [])->assertOk();
        $post('company_valuations', ['company_name' => 'Example Works Inc', 'as_of' => now()->subMonth()->toDateString(), 'kind' => '409a', 'price_per_share' => '10']);
        $post('company_valuations', ['company_name' => 'Other Example Co', 'as_of' => now()->subMonth()->toDateString(), 'kind' => '409a', 'price_per_share' => '3']);
        $post('equity_exit_models', ['company_name' => 'Other Example Co', 'invested_capital' => '1000000', 'entry_share_price' => '1']);
        $only = fn (string $type) => $this->getJson($this->wsUrl($ws, "r/{$type}?filter[company_name]=Example%20Works%20Inc"))->assertOk()->json('data');
        $this->assertSame(['Example Works Inc'], array_column($only('company_valuations'), 'company_name'), 'an employer page lists only its own company');
        $this->assertSame([], $only('equity_exit_models'));

        $list = $this->getJson($this->wsUrl($ws, 'employment'))->assertOk()->json('data');
        $row = $list['employments'][0];
        $this->assertSame('Senior Analyst', $row['title'], 'the latest role on or before today sets title and salary');
        $this->assertEquals(125000, (float) $row['base_salary']);
        $this->assertTrue($row['current']);
        $this->assertSame([1, 1], [$row['benefit_count'], $row['policy_count']]);

        $d = $this->getJson($this->wsUrl($ws, "employment/{$job['id']}"))->assertOk()->json('data');
        $this->assertCount(3, $d['roles']);
        $this->assertEquals('4807.69', $d['pay_by_year'][0]['gross']);
        $this->assertSame([], $d['w2s']['linked']);
        $this->assertSame($w2['id'], $d['w2s']['suggested'][0]['id'], 'same person and a payer like the employer is offered for linking');
        $this->assertSame($life['id'], $d['policies'][0]['id']);
        $g = $d['grants'][0];
        $vestedYears = min(4, (int) floor((now()->timestamp - strtotime('2023-03-01')) / (365.25 * 86400)));
        $this->assertEquals($vestedYears * 100 * 10, (float) $g['vested_value']);
        $this->assertEquals((4 - $vestedYears) * 100 * 10, (float) $g['unvested_value']);

        $this->send('PATCH', $this->wsUrl($ws, "r/tax_documents/{$w2['id']}"), ['employment_id' => $job['id']], ['If-Match' => (string) $w2['edit_version']])->assertOk();
        $d = $this->getJson($this->wsUrl($ws, "employment/{$job['id']}"))->assertOk()->json('data');
        $this->assertEquals(121000, (float) $d['w2s']['linked'][0]['medicare_wages']);

        $sched = collect($this->getJson($this->wsUrl($ws, 'insurance/schedule'))->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('Example Works Inc', $sched[$life['id']]['employer']);
        $this->assertTrue($sched[$life['id']]['employer_sponsored']);

        $end = now()->addMonths(6)->toDateString();
        $this->send('PATCH', $this->wsUrl($ws, "r/employments/{$job['id']}"), ['end_on' => $end], ['If-Match' => (string) $job['edit_version']])->assertOk();
        $estate = collect($this->getJson($this->wsUrl($ws, 'estate/outlook'))->assertOk()->json('data.policies'))->keyBy('id');
        $this->assertSame($end, $estate[$life['id']]['term_end'], 'employer coverage ends with the job');

        $this->getJson($this->wsUrl($ws, 'employment/01M80000000000000000000000'))->assertNotFound();
    }
}

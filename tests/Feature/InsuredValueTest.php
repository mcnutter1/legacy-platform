<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Insurance value is its own track: replacement/insurance valuations drive coverage checks, never net worth. */
class InsuredValueTest extends TestCase
{
    use RefreshDatabase;

    public function test_replacement_value_is_tracked_apart_from_market_and_checked_against_the_schedule(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $bag = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example handbag', 'kind' => 'handbag', 'status' => 'owned'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "estimates/asset/{$bag}"), ['source' => 'appraisal', 'value' => '1500', 'accept' => true, 'as_of' => now()->toDateString()])->assertCreated();
        $this->send('POST', $this->wsUrl($ws, "estimates/asset/{$bag}"), ['source' => 'other', 'source_label' => 'Resale comps', 'purpose' => 'replacement', 'value' => '3150',
            'accept' => true, 'as_of' => now()->toDateString()])->assertCreated();

        $v = $this->getJson($this->wsUrl($ws, "value-equity/asset/{$bag}"))->assertOk()->json('data');
        $this->assertSame('1500.0000', $v['value'], 'market value is unchanged by the replacement estimate');
        $this->assertSame(['3150.0000', 'replacement', false], [$v['insurance']['value'], $v['insurance']['purpose'], $v['insurance']['appraisal']]);
        $this->assertSame([], $v['insurance']['lines']);

        $floater = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example valuables floater', 'kind' => 'valuable_articles', 'status' => 'active'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/policy_coverages'), ['scope_id' => $joint->id, 'policy_id' => $floater, 'coverage' => 'Scheduled handbag', 'limit_amount' => '2000',
            'subject_type' => 'asset', 'subject_id' => $bag])->assertCreated();
        $v = $this->getJson($this->wsUrl($ws, "value-equity/asset/{$bag}"))->assertOk()->json('data');
        $this->assertSame(['2000.0000', '1150.0000'], [$v['insurance']['limit'], $v['insurance']['short']]);

        $m = $this->getJson($this->wsUrl($ws, 'insurance/matrix'))->assertOk()->json('data');
        $row = collect(collect($m['sections'])->firstWhere('id', 'valuables')['rows'])->firstWhere('id', $bag);
        $this->assertSame(['3150.0000', 'partial', 'partial'], [$row['cells']['insured_value']['limit'], $row['cells']['scheduled']['status'], $row['cells']['appraisal']['status']]);
        $titles = array_column($m['recommendations'], 'title');
        $this->assertContains('Example handbag is scheduled below its replacement value', $titles);
        $this->assertContains('Get a current appraisal for Example handbag', $titles, 'an estimate is not an appraisal');
    }
}

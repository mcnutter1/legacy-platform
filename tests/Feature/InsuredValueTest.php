<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Workspace;
use App\Services\DocumentAttach;
use App\Services\Valuation\AssetValuationService;
use App\Services\Valuation\AssetValuer;
use App\Services\VaultService;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_jewelry_valuation_facts_include_the_reference_retail_price_and_papers_but_no_identifiers(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $b = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example bracelet', 'kind' => 'jewelry', 'status' => 'owned', 'make' => 'Example Maison',
            'model' => 'Classic bangle, ref. EX-1', 'materials' => '18K yellow gold', 'serial_number' => 'SN-998877', 'cost' => '7791', 'acquired_on' => '2025-09-19'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "estimates/asset/{$b}"), ['source' => 'other', 'source_label' => 'Boutique invoice', 'purpose' => 'replacement', 'value' => '7350',
            'accept' => true, 'as_of' => '2025-09-19'])->assertCreated();
        foreach (['certificate', 'receipt'] as $type) {
            $doc = VaultService::class;
            $ctx = new AccessContext($u, Workspace::find($ws->id), Membership::where('workspace_id', $ws->id)->first());
            $d = app($doc)->store($ctx, "%PDF-1.4\n% example {$type}\n", ['scope_id' => $joint->id, 'filename' => "{$type}.pdf", 'title' => "Example {$type}", 'doc_type' => $type, 'origin' => 'upload']);
            DocumentAttach::attach($ctx, [$d['document_id']], 'assets', $b);
        }
        $ctx = new AccessContext($u, Workspace::find($ws->id), Membership::where('workspace_id', $ws->id)->first());
        $facts = (new AssetValuationService($ctx))->facts(DB::table('assets')->find($b));
        $this->assertSame('Classic bangle, ref. EX-1', $facts['Collection, model & reference']);
        $this->assertSame(7350.0, $facts['retail / replacement price (USD, 2025-09)']);
        $this->assertSame('certificate of authenticity, original receipt', $facts['documentation on file']);
        $this->assertStringNotContainsString('SN-998877', json_encode($facts));
        $this->assertStringNotContainsString('Example bracelet', json_encode($facts));
    }

    public function test_a_new_replacement_price_does_not_hold_back_the_ai_market_estimate(): void
    {
        config(['legacy.asset_valuation.ai_enabled' => true]);
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $b = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example bracelet', 'kind' => 'jewelry', 'status' => 'owned', 'make' => 'Example Maison',
            'model' => 'Classic bangle', 'materials' => '18K yellow gold', 'cost' => '7791', 'acquired_on' => '2025-09-19'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "estimates/asset/{$b}"), ['source' => 'other', 'source_label' => 'Boutique site', 'purpose' => 'replacement', 'value' => '7950', 'accept' => true])->assertCreated();
        $valuer = new class implements AssetValuer
        {
            public function available(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'test-valuer';
            }

            public function estimate(array $facts): ?array
            {
                return ['value' => 6300.0, 'low' => 5600.0, 'high' => 7000.0, 'annual_rate' => 0.01, 'confidence' => 0.6, 'rationale' => 'Example.'];
            }
        };
        $ctx = new AccessContext($u, Workspace::find($ws->id), Membership::where('workspace_id', $ws->id)->first());
        $r = (new AssetValuationService($ctx, $valuer))->revalue(DB::table('assets')->find($b));
        $this->assertSame('accepted', $r['status']);
    }
}

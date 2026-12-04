<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Claims: stages with a timeline, contractor quotes, a covered / not covered breakdown, payments and the payout math. */
class InsuranceClaimTest extends TestCase
{
    use RefreshDatabase;

    public function test_claim_stages_quotes_breakdown_payments_and_payout(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $r = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), ['scope_id' => $joint->id] + $data)->assertCreated()->json('data');
        $home = $r('properties', ['name' => 'Example Beach House', 'kind' => 'second_home'])['id'];
        $ho = $r('insurance_policies', ['name' => 'Example Homeowners', 'kind' => 'homeowners', 'term_start' => '2026-01-01', 'term_end' => '2026-12-31'])['id'];
        $dwelling = $r('policy_coverages', ['policy_id' => $ho, 'coverage' => 'Dwelling', 'limit_amount' => '500000', 'subject_type' => 'property', 'subject_id' => $home])['id'];
        $r('policy_coverages', ['policy_id' => $ho, 'coverage' => 'Other Structures', 'limit_amount' => '4000', 'subject_type' => 'property', 'subject_id' => $home]);
        $r('policy_coverages', ['policy_id' => $ho, 'coverage' => 'All other Peril Deductible', 'line_kind' => 'deductible', 'deductible' => '2500']);
        $r('policy_coverages', ['policy_id' => $ho, 'coverage' => 'Hurricane Deductible', 'line_kind' => 'deductible', 'deductible' => '15000']);

        $claim = $r('insurance_claims', ['policy_id' => $ho, 'property_id' => $home, 'loss_date' => '2026-11-27', 'description' => 'Storm damage: fence and kitchen ceiling', 'cause' => 'storm']);
        $this->assertSame(['reported', 'open'], [$claim['stage'], $claim['status']]);
        $w = fn () => $this->getJson($this->wsUrl($ws, "insurance/claims/{$claim['id']}"))->assertOk()->json('data');

        $fence = $r('claim_quotes', ['claim_id' => $claim['id'], 'contractor' => 'Example Fence Co', 'trade' => 'fencing', 'total' => '4990.63']);
        $r('claim_quotes', ['claim_id' => $claim['id'], 'contractor' => 'Example Home Repair', 'trade' => 'drywall', 'subtotal' => '6875', 'tax' => '455.47', 'total' => '7330.47']);
        $d = $w();
        $this->assertSame(['quotes', '12321.1000', '2500.0000', 'All other Peril Deductible', '9821.1000'],
            [$d['totals']['basis'], $d['totals']['loss'], $d['deductible']['amount'], $d['deductible']['label'], $d['totals']['potential_payout']]);
        $this->assertNotEmpty(array_filter($d['warnings'], fn ($x) => str_contains($x['text'], 'Hurricane Deductible')), 'a storm claim mentions the hurricane deductible');
        $this->assertSame('2026-11-27', $d['stages'][0]['reached_on']);

        $r('claim_items', ['claim_id' => $claim['id'], 'quote_id' => $fence['id'], 'category' => 'other_structures', 'description' => 'Fence panels and gates', 'claimed_amount' => '4990.63', 'decision' => 'covered']);
        $r('claim_items', ['claim_id' => $claim['id'], 'category' => 'dwelling', 'description' => 'Drywall, insulation and paint', 'claimed_amount' => '6580.47',
            'approved_amount' => '6000', 'depreciation' => '400', 'decision' => 'partial', 'coverage_id' => $dwelling]);
        $r('claim_items', ['claim_id' => $claim['id'], 'category' => 'dwelling', 'description' => 'Find the leak source', 'claimed_amount' => '750', 'decision' => 'not_covered', 'reason' => 'Wear and tear']);
        $d = $w();
        $t = $d['totals'];
        $this->assertSame(['breakdown', '12321.1000', '10990.6300', '1330.4700', '400.0000'], [$t['basis'], $t['claimed'], $t['covered'], $t['not_covered'], $t['depreciation']]);
        $this->assertSame(['10000.0000', '7500.0000', '7100.0000'], [$t['covered_after_limits'], $t['expected_payout'], $t['payable_now']], 'Other Structures is capped at its 4,000 limit');
        $this->assertSame('Other Structures', collect($d['items'])->firstWhere('description', 'Fence panels and gates')['line']['coverage'], 'category maps to the line');

        $this->send('PATCH', $this->wsUrl($ws, "r/insurance_claims/{$claim['id']}"), ['stage' => 'paid', 'claim_number' => 'EX-123', 'public_adjuster_fee_pct' => '10'],
            ['If-Match' => (string) $claim['edit_version']])->assertOk()->assertJsonPath('data.status', 'paid');
        $r('claim_payments', ['claim_id' => $claim['id'], 'paid_on' => '2026-12-20', 'kind' => 'acv', 'amount' => '7100', 'payer' => 'Example Mutual']);
        $d = $w();
        $this->assertSame(['7100.0000', '400.0000', '750.00', '5571.1000'], [$d['claim']['paid_amount'], $d['totals']['outstanding'], $d['totals']['public_adjuster_fee'], $d['totals']['out_of_pocket']]);
        $this->assertSame(['reported', 'paid'], array_column(array_reverse($d['events']), 'stage'), 'stage changes go on the timeline');

        $this->getJson($this->wsUrl($ws, "vault/linked?subject_type=claim&subject_id={$claim['id']}"))->assertOk();
    }
}

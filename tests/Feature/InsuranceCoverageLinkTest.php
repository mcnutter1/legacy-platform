<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Linking policies to the properties and assets they insure, from either side. */
class InsuranceCoverageLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_link_and_unlink_items_on_a_policy(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->json('data.id');
        $car = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example Sedan', 'kind' => 'vehicle'])->assertCreated()->json('data.id');
        $ho = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example Homeowners', 'kind' => 'homeowners', 'premium' => '2400'])->json('data.id');
        $auto = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example Auto', 'kind' => 'auto'])->json('data.id');
        $dwelling = $this->send('POST', $this->wsUrl($ws, 'r/policy_coverages'), ['scope_id' => $joint->id, 'policy_id' => $ho, 'coverage' => 'Dwelling', 'limit_amount' => '900000'])->json('data.id');
        $autoLine = $this->send('POST', $this->wsUrl($ws, 'r/policy_coverages'), ['scope_id' => $joint->id, 'policy_id' => $auto, 'coverage' => 'Bodily injury', 'limit_amount' => '250000'])->json('data.id');

        $c = $this->getJson($this->wsUrl($ws, "insurance/coverage/property/{$home}"))->assertOk()->json('data');
        $this->assertSame([[], 'a homeowners policy'], [$c['policies'], $c['expected']]);
        $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$ho}/covers"), ['subject_type' => 'property', 'subject_id' => $home, 'coverage_ids' => [$autoLine]])->assertStatus(422);

        $c = $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$ho}/covers"), ['subject_type' => 'property', 'subject_id' => $home, 'coverage_ids' => [$dwelling]])->assertOk()->json('data');
        $this->assertSame([$ho, 'Dwelling'], [$c['policies'][0]['id'], $c['policies'][0]['lines'][0]['coverage']]);
        $this->assertSame(1, DB::table('policy_coverages')->where('policy_id', $ho)->count(), 'chosen line reused, no placeholder');

        // From the policy side with no lines chosen: the item is recorded as covered.
        $c = $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$auto}/covers"), ['subject_type' => 'asset', 'subject_id' => $car])->assertOk()->json('data');
        $this->assertSame([$auto, []], [$c['policies'][0]['id'], $c['policies'][0]['lines']]);
        $p = collect($this->getJson($this->wsUrl($ws, 'insurance/schedule'))->json('data'))->firstWhere('id', $auto);
        $this->assertSame([true, 'Example Sedan'], [collect($p['coverages'])->firstWhere('subject_id', $car)['placeholder'], collect($p['coverages'])->firstWhere('subject_id', $car)['subject_name']]);
        $this->assertNotContains('unscheduled_asset', array_column($this->getJson($this->wsUrl($ws, 'insurance/analysis'))->json('data.flags'), 'code'));

        $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$auto}/covers/remove"), ['subject_type' => 'asset', 'subject_id' => $car])->assertOk()->assertJsonPath('data.policies', []);
        $this->assertSame(1, DB::table('policy_coverages')->where('policy_id', $auto)->whereNull('archived_at')->count(), 'placeholder archived, real line kept');
        $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$ho}/covers/remove"), ['subject_type' => 'property', 'subject_id' => $home])->assertOk();
        $this->assertNull(DB::table('policy_coverages')->find($dwelling)->subject_id);
        $this->assertNull(DB::table('policy_coverages')->find($dwelling)->archived_at);

        $this->getJson($this->wsUrl($ws, 'insurance/coverage/property/01ARZ3NDEKTSV4RRFFQ69G5FAV'))->assertStatus(404);
    }
}

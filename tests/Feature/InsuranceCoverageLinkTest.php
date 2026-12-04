<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    public function test_belongings_kept_at_a_home_show_its_homeowners_policy_with_coverage_warnings(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->json('data.id');
        $ring = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example Ring', 'kind' => 'jewelry', 'cost' => '6000', 'stored_at_property_id' => $home])->assertCreated()->json('data.id');
        $bag = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example Bag', 'kind' => 'handbag', 'cost' => '900', 'stored_at_property_id' => $home])->json('data.id');
        $car = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example Sedan', 'kind' => 'vehicle', 'stored_at_property_id' => $home])->json('data.id');
        $ho = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example Homeowners', 'kind' => 'homeowners', 'status' => 'active'])->json('data.id');
        $dwelling = $this->send('POST', $this->wsUrl($ws, 'r/policy_coverages'), ['scope_id' => $joint->id, 'policy_id' => $ho, 'coverage' => 'Dwelling', 'limit_amount' => '900000'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/policy_coverages'), ['scope_id' => $joint->id, 'policy_id' => $ho, 'coverage' => 'Personal property', 'limit_amount' => '5000'])->assertCreated();
        $cov = fn (string $id) => $this->getJson($this->wsUrl($ws, "insurance/coverage/asset/{$id}"))->assertOk()->json('data.policies');

        $this->assertSame([], $cov($ring), 'the policy is not tied to the home yet');
        $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$ho}/covers"), ['subject_type' => 'property', 'subject_id' => $home, 'coverage_ids' => [$dwelling]])->assertOk();

        $p = $cov($ring)[0];
        $this->assertSame([$ho, $home, 'Example Home', ['Personal property']], [$p['id'], $p['via']['id'], $p['via']['name'], array_column($p['lines'], 'coverage')]);
        $text = implode(' | ', array_column($p['warnings'], 'text'));
        $this->assertStringContainsString('capped at $1,500', $text);
        $this->assertStringContainsString('more than the $5,000 personal property limit', $text);
        $this->assertStringContainsString('Not scheduled', implode(' | ', array_column($cov($bag)[0]['warnings'], 'text')));
        $this->assertSame([], $cov($car), 'vehicles are insured on their own policies');

        // Scheduled on a valuables policy: listed directly, and the home policy no longer warns about the theft cap.
        $va = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example Valuables', 'kind' => 'valuable_articles', 'status' => 'lapsed'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$va}/covers"), ['subject_type' => 'asset', 'subject_id' => $ring])->assertOk();
        [$direct, $through] = $cov($ring);
        $this->assertSame([$va, null, $ho], [$direct['id'], $direct['via'], $through['id']]);
        $this->assertStringContainsString('not in force', $direct['warnings'][0]['text']);
        $this->assertStringNotContainsString('capped at', implode(' | ', array_column($through['warnings'], 'text')));
    }

    public function test_a_business_can_be_linked_to_a_policy(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $llc = $this->send('POST', $this->wsUrl($ws, 'r/legal_entities'), ['scope_id' => $joint->id, 'name' => 'Example Consulting LLC', 'kind' => 'llc'])->assertCreated()->json('data.id');
        $gl = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example General Liability', 'kind' => 'general_liability'])->json('data.id');

        $c = $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$gl}/covers"), ['subject_type' => 'entity', 'subject_id' => $llc])->assertOk()->json('data');
        $this->assertSame($gl, $c['policies'][0]['id']);
        $p = $this->getJson($this->wsUrl($ws, "insurance/policies/{$gl}"))->json('data');
        $this->assertSame(['entity', $llc, 'Example Consulting LLC'], [$p['coverages'][0]['subject_type'], $p['coverages'][0]['subject_id'], $p['coverages'][0]['subject_name']]);
        $this->assertStringContainsString('general liability', $this->getJson($this->wsUrl($ws, "insurance/coverage/entity/{$llc}"))->assertOk()->json('data.expected'));

        $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$gl}/covers/remove"), ['subject_type' => 'entity', 'subject_id' => $llc])->assertOk()->assertJsonPath('data.policies', []);
        $this->send('POST', $this->wsUrl($ws, "insurance/policies/{$gl}/covers"), ['subject_type' => 'person', 'subject_id' => $llc])->assertStatus(422);
    }

    public function test_policy_page_lists_documents_and_a_linked_document_clears_the_missing_document_item(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $ho = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example Homeowners', 'kind' => 'homeowners', 'premium' => '2400',
            'term_end' => now()->addYear()->toDateString()])->json('data.id');
        $keys = fn () => array_column($this->getJson($this->wsUrl($ws, 'action-items').'?subject_type=policy')->assertOk()->json('data'), 'key');
        $this->assertSame(["policy_doc:{$ho}"], $keys());

        $doc = $this->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
            ->post($this->wsUrl($ws, 'vault/documents'), ['file' => UploadedFile::fake()->createWithContent('dec.txt', 'Example declarations'), 'scope_id' => $joint->id, 'doc_type' => 'declarations'])
            ->assertCreated()->json('data.document_id');
        $this->send('POST', $this->wsUrl($ws, 'r/document_links'), ['scope_id' => $joint->id, 'document_id' => $doc, 'subject_type' => 'policy', 'subject_id' => $ho, 'role' => 'declarations'])->assertCreated();
        $this->assertSame([], $keys());

        $p = $this->getJson($this->wsUrl($ws, "insurance/policies/{$ho}"))->assertOk()->json('data');
        $this->assertSame(['Example Homeowners', 1, $doc, 0], [$p['name'], $p['document_count'], $p['document']['id'], $p['open_claims']]);
        $this->getJson($this->wsUrl($ws, 'insurance/policies/01ARZ3NDEKTSV4RRFFQ69G5FAV'))->assertStatus(404);
    }

    public function test_coverage_gaps_show_as_action_items_until_excluded(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->json('data.id');

        $gaps = fn () => collect($this->getJson($this->wsUrl($ws, 'action-items')."?subject_type=property&subject_id={$home}")->assertOk()->json('data'))->where('kind', 'insurance_gap')->values();
        $g = $gaps()->firstWhere('title', 'No dwelling coverage recorded for Example Home');
        $this->assertNotNull($g);
        $this->assertSame(['insurance', 'soon', 'property'], [$g['category'], $g['urgency'], $g['subject']['type']]);
        $this->assertMatchesRegularExpression('/^insurance_gap:[a-f0-9]{32}$/', $g['key']);
        $this->send('POST', $this->wsUrl($ws, 'action-items/snooze'), ['key' => $g['key'], 'until' => now()->addDays(7)->toDateString()])->assertOk();

        $this->send('POST', $this->wsUrl($ws, 'insurance/recommendations/exclude'), ['key' => $g['context']['rec_key'], 'note' => 'Self-insuring'])->assertOk();
        $this->assertNull(collect($this->getJson($this->wsUrl($ws, 'action-items').'?snoozed=1')->json('data'))->firstWhere('key', $g['key']));
    }
}

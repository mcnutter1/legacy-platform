<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FamilyProfilesTest extends TestCase
{
    use RefreshDatabase;

    public function test_people_and_entities_profiles(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $post = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $data + ['scope_id' => $joint->id])->assertCreated()->json('data');
        $parent = $post('persons', ['display_name' => 'Example Parent', 'birth_date' => '1980-05-01', 'is_us_citizen' => true]);
        $kid = $post('persons', ['display_name' => 'Example Kid', 'birth_date' => '2016-02-01']);
        $post('relationships', ['person_id' => $kid['id'], 'related_person_id' => $parent['id'], 'kind' => 'parent']);
        $post('person_documents', ['person_id' => $parent['id'], 'kind' => 'passport', 'number_last4' => '1234', 'issuing_authority' => 'U.S. Department of State',
            'expires_on' => now()->addDays(100)->toDateString(), 'status' => 'current']);
        $post('person_documents', ['person_id' => $parent['id'], 'kind' => 'drivers_license', 'expires_on' => now()->subDays(3)->toDateString(), 'status' => 'current']);
        $post('person_documents', ['person_id' => $kid['id'], 'kind' => 'birth_certificate', 'status' => 'current']);
        $post('estate_documents', ['kind' => 'will', 'title' => 'Will of Example Parent', 'person_id' => $parent['id'], 'status' => 'executed']);
        $post('college_plans', ['person_id' => $kid['id'], 'start_year' => 2034, 'school_type' => 'in_state_public', 'annual_cost' => '25000']);
        $acct = $post('accounts', ['name' => 'Example 529', 'kind' => '529', 'tax_bucket' => 'education', 'beneficiary_person_id' => $kid['id']]);
        $post('balance_snapshots', ['account_id' => $acct['id'], 'as_of' => now()->toDateString(), 'balance' => '42000']);
        $shared = $post('accounts', ['name' => 'Example Shared 529', 'kind' => '529', 'tax_bucket' => 'education']);
        $post('balance_snapshots', ['account_id' => $shared['id'], 'as_of' => now()->toDateString(), 'balance' => '10000']);
        $post('ownership_interests', ['owner_type' => 'person', 'owner_id' => $kid['id'], 'subject_type' => 'account', 'subject_id' => $shared['id'], 'fraction' => '0.5']);
        $utma = $post('accounts', ['name' => 'Example Custodial', 'kind' => 'utma']);
        DB::table('accounts')->where('id', $utma['id'])->update(['owner_person_id' => $kid['id']]);
        $trust = $post('legal_entities', ['name' => 'Example Family Trust', 'kind' => 'trust', 'jurisdiction' => 'NJ', 'status' => 'active']);
        $post('control_roles', ['entity_id' => $trust['id'], 'person_id' => $parent['id'], 'role' => 'trustee']);
        $post('legal_obligations', ['title' => 'Trust return', 'kind' => 'trust_return', 'entity_id' => $trust['id'], 'due_on' => now()->addDays(20)->toDateString(), 'status' => 'open']);

        $o = $this->getJson($this->wsUrl($ws, 'family'))->assertOk()->json('data');
        $this->assertSame(['people' => 2, 'entities' => 1, 'documents' => 3, 'expiring' => 1, 'expired' => 1], array_intersect_key($o['totals'], array_flip(['people', 'entities', 'documents', 'expiring', 'expired'])));
        $this->assertSame(['drivers_license', 'filing', 'document'], [str_contains($o['attention'][0]['label'], 'license') ? 'drivers_license' : $o['attention'][0]['label'], $o['attention'][1]['kind'], $o['attention'][2]['kind']]);
        $this->assertStringNotContainsString('1234', json_encode($o));

        $p = $this->getJson($this->wsUrl($ws, "family/people/{$parent['id']}"))->assertOk()->json('data');
        $this->assertSame('adult', $p['stage']);
        $this->assertSame('child', collect($p['relations'])->firstWhere('person_id', $kid['id'])['kind'], 'the younger person is the child');
        $passport = collect($p['documents'])->firstWhere('kind', 'passport');
        $this->assertSame(['expiring', true], [$passport['expiry'], $passport['travel_warning']]);
        $checks = collect($p['checklist']['items'])->pluck('done', 'key');
        $this->assertTrue($checks['will']);
        $this->assertFalse($checks['poa']);
        $this->assertTrue($checks['passport']);
        $this->assertSame('trustee', $p['entities'][0]['role']);
        $this->assertStringNotContainsString('1234', json_encode($p));

        $k = $this->getJson($this->wsUrl($ws, "family/people/{$kid['id']}"))->assertOk()->json('data');
        $this->assertSame('minor', $k['stage']);
        $this->assertSame('parent', $k['relations'][0]['kind']);
        $this->assertEquals(42000, $k['college']['accounts'][0]['value']);
        $this->assertEquals(['Example 529' => 42000, 'Example Shared 529' => 5000], collect($k['college']['accounts'])->pluck('value', 'name')->all(), 'shared 529 at the kid\'s share; UTMA excluded');
        $this->assertSame(2034, (int) $k['college']['plans'][0]['start_year']);
        $this->assertTrue(collect($k['checklist']['items'])->firstWhere('key', 'education_account')['done']);
        $this->assertNull($k['social_security']);

        $e = $this->getJson($this->wsUrl($ws, "family/entities/{$trust['id']}"))->assertOk()->json('data');
        $this->assertSame('Example Parent', $e['roles'][0]['person']);
        $this->assertSame('Trust return', $e['next_filing']['title']);

        $this->getJson($this->wsUrl($ws, 'family/people/01M80000000000000000000000'))->assertNotFound();
        DB::table('person_documents')->update(['status' => 'replaced']);
        $this->assertSame(0, $this->getJson($this->wsUrl($ws, 'family'))->json('data.totals.expired'), 'replaced IDs stop counting');
    }

    public function test_add_relatives_builds_the_family_graph(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $a = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example One', 'birth_date' => '1980-01-01'])->json('data.id');
        $spouse = $this->send('POST', $this->wsUrl($ws, 'family/relatives'), ['anchor_id' => $a, 'relation' => 'spouse', 'person' => ['display_name' => 'Example Two', 'birth_date' => '1982-01-01']])
            ->assertCreated()->json('data');
        $this->assertTrue($spouse['created']);
        $kid = $this->send('POST', $this->wsUrl($ws, 'family/relatives'), ['anchor_id' => $a, 'relation' => 'child', 'person' => ['display_name' => 'Example Kid', 'birth_date' => '2015-01-01'],
            'also_ids' => [$spouse['person_id']]])->assertCreated()->json('data');
        $this->assertSame(2, $kid['relationships'], 'child of both spouses');
        $again = $this->send('POST', $this->wsUrl($ws, 'family/relatives'), ['anchor_id' => $a, 'relation' => 'child', 'person_id' => $kid['person_id']])->assertCreated()->json('data');
        $this->assertSame(0, $again['relationships'], 'already related pairs are skipped');
        $this->send('POST', $this->wsUrl($ws, 'family/relatives'), ['anchor_id' => $a, 'relation' => 'child', 'person_id' => $a])->assertStatus(422);

        $edges = collect($this->getJson($this->wsUrl($ws, 'family'))->json('data.edges'));
        $this->assertCount(3, $edges);
        $parentEdges = $edges->where('kind', 'parent');
        $this->assertEqualsCanonicalizing([$a, $spouse['person_id']], $parentEdges->pluck('from')->all());
        $this->assertSame([$kid['person_id']], $parentEdges->pluck('to')->unique()->values()->all());

        $c = $this->send('POST', $this->wsUrl($ws, 'r/contacts'), ['scope_id' => $joint->id, 'name' => 'Example Counsel', 'kind' => 'attorney'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/authority_roles'), ['scope_id' => $joint->id, 'kind' => 'guardian', 'holder_contact_id' => $c, 'subject_type' => 'person', 'subject_id' => $kid['person_id']])->assertCreated();
        $contact = collect($this->getJson($this->wsUrl($ws, 'family/contacts'))->assertOk()->json('data'))->firstWhere('id', $c);
        $this->assertSame('Guardian for Example Kid', $contact['used_by'][0]['label']);
    }
}

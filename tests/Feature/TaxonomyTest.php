<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxonomyTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_kind_has_its_own_fields_labels_and_required_attributes(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Person'])->json('data.id');
        $id = fn (array $data) => $this->send('POST', $this->wsUrl($ws, 'r/person_documents'), $data + ['scope_id' => $joint->id, 'person_id' => $person, 'status' => 'current']);

        $id(['kind' => 'passport'])->assertStatus(422)->assertJsonPath('error.details.expires_on.0', 'Expiration date is required.');
        $passport = $id(['kind' => 'passport', 'expires_on' => '2031-05-01'])->assertCreated()->json('data');
        $id(['kind' => 'social_security_card', 'number_last4' => '1234'])->assertCreated();
        $this->send('PATCH', $this->wsUrl($ws, "r/person_documents/{$passport['id']}"), ['issuing_authority' => 'U.S. Department of State'], ['If-Match' => (string) $passport['edit_version']])->assertOk();

        $meta = $this->getJson('/api/v1/meta')->assertOk()->json('data.resources');
        $this->assertSame('SSN (last 4)', $meta['person_documents']['variants']['kinds']['social_security_card']['number_last4']);
        $this->assertArrayNotHasKey('expires_on', $meta['person_documents']['variants']['kinds']['birth_certificate']);
        $this->assertSame('Witnesses', $meta['estate_documents']['variants']['kinds']['will']['witness_status']);
        $this->assertArrayNotHasKey('witness_status', $meta['estate_documents']['variants']['kinds']['letter_of_instruction']);
        $this->assertSame(['tax_year'], $meta['documents']['variants']['required']['w2']);
        $this->assertSame('VIN', $meta['assets']['variants']['kinds']['vehicle']['serial_number']);
    }
}

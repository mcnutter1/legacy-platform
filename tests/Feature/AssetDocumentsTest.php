<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssetDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_and_property_documents_come_from_links_and_related_records(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $upload = fn (string $text) => $this->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
            ->post($this->wsUrl($ws, 'vault/documents'), ['file' => UploadedFile::fake()->createWithContent('scan.txt', $text), 'scope_id' => $joint->id, 'doc_type' => 'title'])
            ->assertCreated()->json('data.document_id');
        $post = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $data + ['scope_id' => $joint->id])->assertCreated()->json('data');

        $car = $post('assets', ['name' => 'Example car', 'kind' => 'vehicle', 'serial_number' => '1HGCM82633A004352', 'license_plate' => 'EXAMPLE1']);
        $title = $upload('Example title scan');
        $post('document_links', ['document_id' => $title, 'subject_type' => 'asset', 'subject_id' => $car['id'], 'role' => 'title']);
        $policyDoc = $upload('Example auto policy');
        $policy = $post('insurance_policies', ['name' => 'Example auto', 'kind' => 'auto', 'document_id' => $policyDoc]);
        $post('policy_coverages', ['policy_id' => $policy['id'], 'coverage' => 'Collision', 'subject_type' => 'vehicle', 'subject_id' => $car['id']]);

        $docs = collect($this->getJson($this->wsUrl($ws, "vault/linked?subject_type=asset&subject_id={$car['id']}"))->assertOk()->json('data'));
        $this->assertSame(['linked', 'insurance'], [$docs->firstWhere('id', $title)['source'], $docs->firstWhere('id', $policyDoc)['source']]);
        $this->assertNotNull($docs->firstWhere('id', $title)['link']['id'], 'direct links can be removed from the record');

        $home = $post('properties', ['name' => 'Example home', 'kind' => 'primary']);
        $deed = $upload('Example deed scan');
        $post('recorded_instruments', ['property_id' => $home['id'], 'kind' => 'deed', 'document_id' => $deed]);
        $this->assertSame([$deed], array_column($this->getJson($this->wsUrl($ws, "vault/linked?subject_type=property&subject_id={$home['id']}"))->assertOk()->json('data'), 'id'));
        $loan = $post('liabilities', ['name' => 'Example mortgage', 'kind' => 'mortgage', 'current_balance' => '100000']);
        $note = $upload('Example mortgage note');
        $post('document_links', ['document_id' => $note, 'subject_type' => 'liability', 'subject_id' => $loan['id'], 'role' => 'note']);
        $this->assertSame([$note], array_column($this->getJson($this->wsUrl($ws, "vault/linked?subject_type=liability&subject_id={$loan['id']}"))->assertOk()->json('data'), 'id'));
        $this->getJson($this->wsUrl($ws, 'vault/linked?subject_type=asset&subject_id=01M80000000000000000000000'))->assertNotFound();
    }

    public function test_vehicles_require_a_valid_vin_and_meta_describes_kind_attributes(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example car', 'kind' => 'vehicle', 'serial_number' => 'NOT-A-VIN'])
            ->assertStatus(422)->assertJsonPath('error.details.serial_number.0', 'A VIN is 17 letters and digits (never I, O or Q).');
        $ring = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example ring', 'kind' => 'jewelry', 'serial_number' => 'GIA 123', 'materials' => 'Platinum, 1 ct diamond'])
            ->assertCreated()->json('data');
        $this->send('PATCH', $this->wsUrl($ws, "r/assets/{$ring['id']}"), ['kind' => 'vehicle'], ['If-Match' => (string) $ring['edit_version']])->assertStatus(422);

        $variants = $this->getJson('/api/v1/meta')->assertOk()->json('data.resources.assets.variants');
        $this->assertSame('VIN', $variants['kinds']['vehicle']['serial_number']);
        $this->assertSame('Hull ID (HIN)', $variants['kinds']['boat']['serial_number']);
        $this->assertArrayNotHasKey('patterns', $variants);
    }
}

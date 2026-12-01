<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Property cost basis: purchase + closing costs + improvements grouped by project, credited to a contractor. */
class PropertyCostBasisTest extends TestCase
{
    use RefreshDatabase;

    public function test_basis_groups_projects_and_skips_disposed(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary',
            'purchase_price' => '400000', 'acquired_on' => '2018-05-01'])->assertCreated()->json('data.id');
        $builder = $this->send('POST', $this->wsUrl($ws, 'r/contacts'), ['scope_id' => $joint->id, 'name' => 'Example Builders', 'kind' => 'contractor'])
            ->assertCreated()->json('data.id');
        $add = fn (array $f) => $this->send('POST', $this->wsUrl($ws, 'r/property_improvements'), $f + ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'building'])
            ->assertCreated();
        $add(['description' => 'Example patio', 'project' => 'Backyard', 'contractor_id' => $builder, 'cost' => '30000', 'placed_in_service_on' => '2019-06-01']);
        $add(['description' => 'Example pool', 'project' => 'Backyard', 'cost' => '50000.50', 'placed_in_service_on' => '2019-08-01']);
        $add(['description' => 'Example cabinets', 'project' => 'Kitchen', 'cost' => '20000', 'placed_in_service_on' => '2020-01-01']);
        $add(['description' => 'Example old deck', 'cost' => '9000', 'placed_in_service_on' => '2018-07-01', 'disposed_on' => '2019-05-01']);

        $b = $this->getJson($this->wsUrl($ws, "properties/{$home}/basis"))->assertOk()->json('data');
        $this->assertSame('100000.50', $b['improvements']);
        $this->assertSame(3, $b['improvement_count']);
        $this->assertSame('9000.00', $b['disposed_improvements']);
        $this->assertSame('0.00', $b['depreciation'], 'A primary residence is not depreciated');
        $this->assertSame('500000.50', $b['adjusted_basis']);
        $this->assertSame(['closing_costs'], $b['missing']);
        $this->assertTrue($b['primary_residence']);
        $this->assertSame([['project' => 'Backyard', 'count' => 2, 'total' => '80000.50'], ['project' => 'Kitchen', 'count' => 1, 'total' => '20000.00']], $b['projects']);

        $p = $this->getJson($this->wsUrl($ws, "r/properties/{$home}"))->json('data');
        $this->send('PATCH', $this->wsUrl($ws, "r/properties/{$home}"), ['closing_costs' => '8000'], ['If-Match' => (string) $p['edit_version']])->assertOk();
        $this->assertSame('508000.50', $this->getJson($this->wsUrl($ws, "properties/{$home}/basis"))->json('data.adjusted_basis'));
    }

    public function test_improvement_documents_and_depreciation_toggle(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $shore = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Shore', 'kind' => 'rental_ltr',
            'purchase_price' => '300000', 'acquired_on' => '2020-01-01'])->assertCreated()->json('data.id');
        $add = fn (array $f) => $this->send('POST', $this->wsUrl($ws, 'r/property_improvements'), $f + ['scope_id' => $joint->id, 'property_id' => $shore,
            'kind' => 'building', 'method' => 'SL-MM', 'recovery_years' => '27.5', 'placed_in_service_on' => '2021-01-15'])->assertCreated()->json('data');
        $roof = $add(['description' => 'Example roof', 'cost' => '27500']);
        $deck = $add(['description' => 'Example deck', 'cost' => '10000']);

        $doc = $this->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
            ->post($this->wsUrl($ws, 'vault/documents'), ['file' => UploadedFile::fake()->createWithContent('invoice.txt', 'Example roof invoice'), 'scope_id' => $joint->id, 'doc_type' => 'invoice'])
            ->assertCreated()->json('data.document_id');
        $this->send('POST', $this->wsUrl($ws, 'r/document_links'), ['scope_id' => $joint->id, 'document_id' => $doc, 'subject_type' => 'improvement', 'subject_id' => $roof['id'],
            'role' => 'receipt'])->assertCreated();
        $this->assertSame([$doc], array_column($this->getJson($this->wsUrl($ws, "vault/linked?subject_type=improvement&subject_id={$roof['id']}"))->assertOk()->json('data'), 'id'));
        $this->assertSame([], $this->getJson($this->wsUrl($ws, "vault/linked?subject_type=improvement&subject_id={$deck['id']}"))->assertOk()->json('data'));
        $onProperty = collect($this->getJson($this->wsUrl($ws, "vault/linked?subject_type=property&subject_id={$shore}"))->assertOk()->json('data'));
        $this->assertSame(['improvement', 'Example roof'], [$onProperty->firstWhere('id', $doc)['source'], $onProperty->firstWhere('id', $doc)['role']]);

        $dep = fn () => $this->getJson($this->wsUrl($ws, "properties/{$shore}/depreciation?year=2022"))->assertOk()->json('data');
        $this->assertSame('1363.64', $dep()['total'], '27,500 + 10,000 over 27.5 years');
        $this->send('PATCH', $this->wsUrl($ws, "r/property_improvements/{$deck['id']}"), ['depreciate' => false], ['If-Match' => (string) $deck['edit_version']])->assertOk();
        $d = $dep();
        $this->assertSame('1000.00', $d['total']);
        $this->assertSame(['Example deck'], array_column($d['excluded'], 'description'));
    }
}

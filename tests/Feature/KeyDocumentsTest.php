<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KeyDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_flows_into_the_vehicle_is_single_and_renews_with_history(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $car = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example sedan', 'kind' => 'vehicle', 'status' => 'owned'])->assertCreated()->json('data.id');

        $this->send('POST', $this->wsUrl($ws, 'r/asset_documents'), ['scope_id' => $joint->id, 'asset_id' => $car, 'kind' => 'registration', 'number' => 'EXA123',
            'issuing_authority' => 'New Jersey', 'expires_on' => '2027-03-31'])->assertStatus(422);
        $reg = $this->send('POST', $this->wsUrl($ws, 'r/asset_documents'), ['scope_id' => $joint->id, 'asset_id' => $car, 'kind' => 'registration', 'number' => 'EXA123',
            'issuing_authority' => 'NJ', 'expires_on' => '2027-03-31', 'details' => ['registered_owner' => 'Alex Example']])->assertCreated()->json('data');
        $asset = DB::table('assets')->find($car);
        $this->assertSame(['EXA123', 'NJ', '2027-03-31'], [$asset->license_plate, $asset->registration_state, substr((string) $asset->registration_expires_on, 0, 10)]);

        // One current registration per vehicle: a second one is refused in favor of renewing.
        $this->send('POST', $this->wsUrl($ws, 'r/asset_documents'), ['scope_id' => $joint->id, 'asset_id' => $car, 'kind' => 'registration', 'issuing_authority' => 'NJ',
            'expires_on' => '2028-03-31'])->assertStatus(409)->assertJsonPath('error.code', 'already_on_file')->assertJsonPath('error.details.existing_id', $reg['id']);

        $renewed = $this->send('POST', $this->wsUrl($ws, "key-documents/asset_documents/{$reg['id']}/renew"), ['expires_on' => '2028-03-31', 'number' => 'EXA999'], ['If-Match' => (string) $reg['edit_version']])
            ->assertOk()->json('data');
        $this->assertSame('2028-03-31', $renewed['expires_on']);
        $this->assertCount(1, $renewed['history']);
        $this->assertSame(['2027-03-31', '••23', 'Alex Example'], [$renewed['history'][0]['expires_on'], $renewed['history'][0]['number_hint'], $renewed['history'][0]['details']['registered_owner']]);
        $asset = DB::table('assets')->find($car);
        $this->assertSame(['EXA999', '2028-03-31'], [$asset->license_plate, substr((string) $asset->registration_expires_on, 0, 10)]);

        // Pick-lists: a vehicle color must come from the list.
        $this->send('PATCH', $this->wsUrl($ws, "r/assets/{$car}"), ['color' => 'blurple'], ['If-Match' => (string) DB::table('assets')->where('id', $car)->value('edit_version')])->assertStatus(422);
        $meta = $this->getJson('/api/v1/meta')->assertOk()->json('data');
        $this->assertSame(['NJ', 'New Jersey'], collect($meta['options']['us_states'])->firstWhere(0, 'NJ'));
        $this->assertSame(['us_states', true], [collect($meta['resources']['assets']['fields'])->firstWhere('name', 'registration_state')['options'], collect($meta['resources']['assets']['fields'])->firstWhere('name', 'registration_state')['strict']]);
    }

    public function test_elevation_certificate_sets_the_flood_zone_and_expiring_permits_are_action_items(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => '1 Example Shore', 'kind' => 'rental_str'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/property_documents'), ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'elevation_certificate', 'details' => ['flood_zone' => 'AE']])->assertCreated();
        $this->assertSame('AE', DB::table('properties')->where('id', $home)->value('flood_zone'));
        $permit = $this->send('POST', $this->wsUrl($ws, 'r/property_documents'), ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'rental_permit', 'number' => 'STR-1',
            'expires_on' => now()->addDays(20)->toDateString()])->assertCreated()->json('data.id');
        $keys = array_column($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'), 'key');
        $this->assertContains("keydoc:{$permit}", $keys);
    }
}

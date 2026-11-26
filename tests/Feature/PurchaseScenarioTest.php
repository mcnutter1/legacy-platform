<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Purchase scenarios: modeled (not owned) until marked purchased, then they become a property. Fictional data. */
class PurchaseScenarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_scenario_is_modeled_then_purchased_into_a_property(): void
    {
        $u = $this->makeUser('buyer-1');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $id = $this->signIn($u)->send('POST', $this->wsUrl($ws, 'property-scenarios'), ['name' => '12 Example Ave', 'use' => 'long_term_rental', 'scope_id' => $joint->id, 'price' => 650000])
            ->assertOk()->json('data.id');
        $row = $this->send('GET', $this->wsUrl($ws, "r/property_scenarios/{$id}"))->assertOk()->json('data');
        $this->assertSame('exploring', $row['status']);
        $this->send('PATCH', $this->wsUrl($ws, "r/property_scenarios/{$id}"), ['assumptions' => ['down_pct' => 0.25, 'rate' => 0.065]], ['If-Match' => (string) $row['edit_version']])->assertOk();
        $this->assertSame(0, DB::table('properties')->count(), 'a scenario is not owned');

        $pid = $this->send('POST', $this->wsUrl($ws, "property-scenarios/{$id}/purchase"), ['acquired_on' => now()->toDateString(), 'purchase_price' => 640000, 'closing_costs' => 15000])
            ->assertOk()->json('data.property_id');
        $p = DB::table('properties')->find($pid);
        $this->assertSame('rental_ltr', $p->kind);
        $this->assertEquals(640000, (float) $p->purchase_price);
        $s = DB::table('property_scenarios')->find($id);
        $this->assertSame('purchased', $s->status);
        $this->assertSame($pid, $s->property_id);
        $this->send('POST', $this->wsUrl($ws, "property-scenarios/{$id}/purchase"), ['acquired_on' => now()->toDateString(), 'purchase_price' => 1])->assertStatus(409);
    }

    public function test_other_workspaces_cannot_see_a_scenario(): void
    {
        $a = $this->makeUser('buyer-a');
        [$wsA, , $joint] = $this->makeWorkspace($a);
        $id = $this->signIn($a)->send('POST', $this->wsUrl($wsA, 'property-scenarios'), ['name' => 'Lake house', 'use' => 'second_home', 'scope_id' => $joint->id])->json('data.id');
        $b = $this->makeUser('buyer-b');
        [$wsB] = $this->makeWorkspace($b);
        $this->signIn($b)->send('GET', $this->wsUrl($wsB, "r/property_scenarios/{$id}"))->assertNotFound();
        $this->send('POST', $this->wsUrl($wsB, "property-scenarios/{$id}/purchase"), ['acquired_on' => now()->toDateString(), 'purchase_price' => 1])->assertNotFound();
    }
}

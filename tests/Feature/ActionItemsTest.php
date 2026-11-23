<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActionItemsTest extends TestCase
{
    use RefreshDatabase;

    public function test_renewals_and_missing_info_become_action_items_that_can_be_snoozed_and_resolved(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $post = fn (string $type, array $data) => $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $data + ['scope_id' => $joint->id])->assertCreated()->json('data');
        $person = $post('persons', ['display_name' => 'Example Traveler']);
        $passport = $post('person_documents', ['person_id' => $person['id'], 'kind' => 'passport', 'expires_on' => now()->addDays(10)->toDateString(), 'status' => 'current']);
        $post('person_documents', ['person_id' => $person['id'], 'kind' => 'drivers_license', 'expires_on' => now()->addYears(3)->toDateString(), 'status' => 'current']);
        $policy = $post('insurance_policies', ['name' => 'Example auto', 'kind' => 'auto', 'status' => 'active', 'term_end' => now()->addDays(40)->toDateString()]);
        $car = $post('assets', ['name' => 'Example car', 'kind' => 'vehicle', 'status' => 'owned', 'registration_expires_on' => now()->subDays(2)->toDateString()]);

        $items = collect($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'))->keyBy('key');
        $this->assertSame(['now', 'id_renewal'], [$items["id:{$passport['id']}"]['urgency'], $items["id:{$passport['id']}"]['kind']]);
        $this->assertSame('soon', $items["policy:{$policy['id']}"]['urgency']);
        $this->assertSame(-2, $items["registration:{$car['id']}"]['days_left']);
        $this->assertSame('missing_value', $items["value:asset:{$car['id']}"]['kind']);
        $this->assertCount(3, $items->filter(fn ($i) => str_starts_with($i['key'], 'id:') || $i['subject']['id'] === $car['id']), 'the license far from its window is not an item');

        $this->send('POST', $this->wsUrl($ws, 'action-items/snooze'), ['key' => "id:{$passport['id']}", 'until' => now()->addDays(7)->toDateString()])->assertOk();
        $this->assertNotContains("id:{$passport['id']}", array_column($this->getJson($this->wsUrl($ws, 'action-items'))->json('data'), 'key'));
        $snoozed = collect($this->getJson($this->wsUrl($ws, 'action-items?snoozed=1'))->json('data'))->firstWhere('key', "id:{$passport['id']}");
        $this->assertSame(now()->addDays(7)->toDateString(), $snoozed['snoozed_until']);
        $this->send('POST', $this->wsUrl($ws, 'action-items/snooze'), ['key' => 'id:01M80000000000000000000000', 'until' => now()->addDays(7)->toDateString()])->assertNotFound();
        $this->send('POST', $this->wsUrl($ws, 'action-items/unsnooze'), ['key' => "id:{$passport['id']}"])->assertOk();

        $this->send('PATCH', $this->wsUrl($ws, "r/person_documents/{$passport['id']}"), ['expires_on' => now()->addYears(10)->toDateString()], ['If-Match' => (string) $passport['edit_version']])->assertOk();
        $mine = collect($this->getJson($this->wsUrl($ws, "action-items?subject_type=person&subject_id={$person['id']}"))->assertOk()->json('data'));
        $this->assertCount(0, $mine, 'renewing the passport resolves the item');
        $this->assertNotEmpty($this->getJson($this->wsUrl($ws, 'home'))->assertOk()->json('data.due'));
    }
}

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
        $card = $post('person_documents', ['person_id' => $person['id'], 'kind' => 'global_entry', 'expires_on' => now()->subYears(2)->toDateString(), 'status' => 'expired']);
        $policy = $post('insurance_policies', ['name' => 'Example auto', 'kind' => 'auto', 'status' => 'active', 'term_end' => now()->addDays(40)->toDateString()]);
        $car = $post('assets', ['name' => 'Example car', 'kind' => 'vehicle', 'status' => 'owned', 'registration_expires_on' => now()->subDays(2)->toDateString()]);

        $items = collect($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'))->keyBy('key');
        $this->assertSame(['now', 'id_renewal'], [$items["id:{$passport['id']}"]['urgency'], $items["id:{$passport['id']}"]['kind']]);
        $this->assertSame('soon', $items["policy:{$policy['id']}"]['urgency']);
        $this->assertSame(-2, $items["registration:{$car['id']}"]['days_left']);
        $this->assertSame('missing_value', $items["value:asset:{$car['id']}"]['kind']);
        $this->assertSame('now', $items["id:{$card['id']}"]['urgency'], 'a document marked expired still needs replacing');
        $this->assertCount(4, $items->filter(fn ($i) => $i['kind'] !== 'insurance_gap' && (str_starts_with($i['key'], 'id:') || $i['subject']['id'] === $car['id'])), 'the license far from its window is not an item');

        $this->assertSame('insurance_gap', $items->firstWhere(fn ($i) => $i['subject']['id'] === $car['id'] && str_starts_with($i['title'], 'No liability coverage'))['kind'] ?? null, 'an uninsured car is a coverage gap');
        $this->send('POST', $this->wsUrl($ws, 'action-items/snooze'), ['key' => "id:{$passport['id']}", 'until' => now()->addDays(7)->toDateString()])->assertOk();
        $this->assertNotContains("id:{$passport['id']}", array_column($this->getJson($this->wsUrl($ws, 'action-items'))->json('data'), 'key'));
        $snoozed = collect($this->getJson($this->wsUrl($ws, 'action-items?snoozed=1'))->json('data'))->firstWhere('key', "id:{$passport['id']}");
        $this->assertSame(now()->addDays(7)->toDateString(), $snoozed['snoozed_until']);
        $this->send('POST', $this->wsUrl($ws, 'action-items/snooze'), ['key' => 'id:01M80000000000000000000000', 'until' => now()->addDays(7)->toDateString()])->assertNotFound();
        $this->send('POST', $this->wsUrl($ws, 'action-items/unsnooze'), ['key' => "id:{$passport['id']}"])->assertOk();

        $this->send('PATCH', $this->wsUrl($ws, "r/person_documents/{$passport['id']}"), ['expires_on' => now()->addYears(10)->toDateString()], ['If-Match' => (string) $passport['edit_version']])->assertOk();
        $mine = collect($this->getJson($this->wsUrl($ws, "action-items?subject_type=person&subject_id={$person['id']}"))->assertOk()->json('data'));
        $this->assertSame(["id:{$card['id']}"], $mine->where('kind', '!=', 'insurance_gap')->pluck('key')->values()->all(), 'renewing the passport resolves its item');
        $this->assertNotEmpty($this->getJson($this->wsUrl($ws, 'home'))->assertOk()->json('data.due'));
    }

    public function test_review_decisions_are_action_items_and_items_notify_once_per_stage(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Traveler'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/person_documents'), ['scope_id' => $joint->id, 'person_id' => $person, 'kind' => 'passport',
            'expires_on' => now()->addDays(5)->toDateString(), 'status' => 'current'])->assertCreated();
        $review = (string) \Illuminate\Support\Str::ulid();
        \Illuminate\Support\Facades\DB::table('review_items')->insert(['id' => $review, 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'domain' => 'tax', 'kind' => 'proposal',
            'title' => 'Example proposal', 'reason' => 'Proposed via an example app.', 'evidence' => json_encode(['details' => ['x' => 1]]), 'severity' => 'high', 'status' => 'open',
            'dedup_key' => 'example', 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);

        $items = collect($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'))->keyBy('key');
        $this->assertSame(['review', 'now', 'proposal'], [$items["review:{$review}"]['kind'], $items["review:{$review}"]['urgency'], $items["review:{$review}"]['review']['kind']]);

        app(\App\Services\Notifications\AlertService::class)->run($ws->id);
        $sent = \Illuminate\Support\Facades\DB::table('notifications')->where('membership_id', $m->id)->get();
        $this->assertSame(['id_renewal', 'review'], $sent->pluck('kind')->sort()->values()->all());
        $this->assertStringContainsString("/w/{$ws->id}/actions?item=review%3A{$review}", (string) $sent->firstWhere('kind', 'review')->link);
        app(\App\Services\Notifications\AlertService::class)->run($ws->id);
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('notifications')->where('membership_id', $m->id)->count(), 'no repeat for the same stage');

        $this->send('POST', $this->wsUrl($ws, "review/{$review}/resolve"), ['status' => 'resolved', 'note' => 'Looks right'])->assertOk();
        $this->assertNotContains("review:{$review}", array_column($this->getJson($this->wsUrl($ws, 'action-items'))->json('data'), 'key'));
        $done = $this->getJson($this->wsUrl($ws, 'r/review_items?filter[status]=resolved,dismissed'))->assertOk()->json('data');
        $this->assertSame([$review], array_column($done, 'id'));
    }
}

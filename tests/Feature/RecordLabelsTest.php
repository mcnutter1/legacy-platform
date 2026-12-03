<?php

namespace Tests\Feature;

use App\Models\AccessGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RecordLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_linked_records_have_readable_labels_and_references_must_fit_their_record(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $om, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $other = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Spouse'])->json('data.id');
        $job = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $person, 'employer_name' => 'Example Corp', 'title' => 'Engineer',
            'kind' => 'w2', 'start_on' => '2024-03-01'])->json('data.id');
        $grant = fn (string $type, string $date) => $this->send('POST', $this->wsUrl($ws, 'r/equity_grants'), ['scope_id' => $joint->id, 'person_id' => $person, 'employment_id' => $job,
            'company_name' => 'Example Corp', 'grant_type' => $type, 'grant_date' => $date, 'units' => '1000'])->assertCreated()->json('data.id');
        $rsu = $grant('rsu', '2024-03-15');
        $iso = $grant('iso', '2024-06-01');
        $tranche = fn (string $g, string $date) => $this->send('POST', $this->wsUrl($ws, 'r/equity_tranches'), ['scope_id' => $joint->id, 'grant_id' => $g, 'vest_date' => $date,
            'units' => '250', 'condition' => 'time', 'status' => 'scheduled'])->assertCreated()->json('data.id');
        $rsuTranche = $tranche($rsu, '2025-03-15');
        $isoTranche = $tranche($iso, '2025-06-01');
        $pay = (string) Str::ulid();
        DB::table('payroll_snapshots')->insert(['id' => $pay, 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'employment_id' => $job, 'person_id' => $person,
            'pay_date' => '2025-03-31', 'run_kind' => 'regular', 'status' => 'approved', 'gross' => '5000', 'net' => '3500', 'current' => '{}', 'ytd' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        // Records without a registry title now have a readable one, with detail to tell them apart.
        $t = $this->getJson($this->wsUrl($ws, "r/equity_tranches?filter[grant_id]={$rsu}"))->assertOk()->json('data.0');
        $this->assertSame('Example Corp RSU · vests Mar 15, 2025', $t['_title']);
        $this->assertSame('250 units · Time · Scheduled · granted Mar 15, 2024', $t['_subtitle']);
        $p = $this->getJson($this->wsUrl($ws, "r/payroll_snapshots/{$pay}"))->assertOk()->json('data');
        $this->assertSame(['Example Corp · Mar 31, 2025', 'Regular · gross $5,000 · net $3,500 · Approved · Example Earner'], [$p['_title'], $p['_subtitle']]);
        $e = $this->getJson($this->wsUrl($ws, "r/employments/{$job}"))->assertOk()->json('data');
        $this->assertSame(['Example Corp', 'Example Earner · W-2 · Mar 1, 2024 – present'], [$e['_title'], $e['_subtitle']], 'titled types keep their title');

        // Pickers learn how to narrow options from meta.
        $fields = collect($this->getJson('/api/v1/meta')->assertOk()->json('data.resources.equity_events.fields'))->keyBy('name');
        $this->assertSame(['grant_id' => 'grant_id'], $fields['tranche_id']['ref_filter']);
        $this->assertSame(['person_id' => 'grant_id.person_id'], $fields['payroll_snapshot_id']['ref_filter']);

        // The API enforces the same rules: a tranche must belong to the event's grant.
        $event = ['scope_id' => $joint->id, 'grant_id' => $rsu, 'kind' => 'vest', 'event_date' => '2025-03-15', 'units' => '250'];
        $this->send('POST', $this->wsUrl($ws, 'r/equity_events'), $event + ['tranche_id' => $isoTranche])->assertStatus(422)->assertJsonPath('error.details.tranche_id.0', 'The selected tranche doesn’t match the selected grant.');
        $id = $this->send('POST', $this->wsUrl($ws, 'r/equity_events'), $event + ['tranche_id' => $rsuTranche, 'payroll_snapshot_id' => $pay])->assertCreated()->json('data.id');
        // Changing the grant without changing the tranche is caught too.
        $this->send('PATCH', $this->wsUrl($ws, "r/equity_events/{$id}"), ['grant_id' => $iso], ['If-Match' => '1'])->assertStatus(422)->assertJsonPath('error.details.tranche_id.0', 'The selected tranche doesn’t match the selected grant.');
        // A paycheck on an equity event must be the grant holder's.
        $spousePay = (string) Str::ulid();
        DB::table('payroll_snapshots')->insert(['id' => $spousePay, 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'employment_id' => $job, 'person_id' => $other,
            'pay_date' => '2025-04-15', 'status' => 'approved', 'gross' => '1', 'net' => '1', 'current' => '{}', 'ytd' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->send('PATCH', $this->wsUrl($ws, "r/equity_events/{$id}"), ['payroll_snapshot_id' => $spousePay], ['If-Match' => '1'])->assertStatus(422)
            ->assertJsonPath('error.details.payroll_snapshot_id.0', 'The selected payroll snapshot doesn’t match the selected grant.');
        // A record can't supersede itself.
        $this->send('PATCH', $this->wsUrl($ws, "r/payroll_snapshots/{$pay}"), ['supersedes_id' => $pay], ['If-Match' => '1'])->assertStatus(422)
            ->assertJsonPath('error.details.supersedes_id.0', 'A record can’t refer to itself.');

        // Labels never reveal parents the reader can't see: equity-only access shows the tranche without employer or person details.
        $viewer = $this->makeUser('equity-reader');
        $vm = $this->addMember($ws, $viewer);
        AccessGrant::create(['workspace_id' => $ws->id, 'membership_id' => $vm->id, 'scope_id' => $joint->id, 'domains' => ['compensation'], 'actions' => ['read'], 'granted_by' => $om->id]);
        $seen = $this->signIn($viewer)->getJson($this->wsUrl($ws, "r/payroll_snapshots/{$pay}"))->assertOk()->json('data');
        $this->assertStringNotContainsString('Example Earner', (string) $seen['_subtitle'], 'person names need household access');
    }

    public function test_holdings_list_labels_with_their_workspace_wide_security(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $acct = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Brokerage', 'kind' => 'brokerage'])->assertCreated()->json('data.id');
        $inst = $this->send('POST', $this->wsUrl($ws, 'r/instruments'), ['symbol' => 'EXMPL', 'name' => 'Example Corp', 'kind' => 'equity'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/holdings'), ['scope_id' => $joint->id, 'account_id' => $acct, 'instrument_id' => $inst, 'as_of' => '2026-12-01', 'quantity' => '10'])->assertCreated();

        $h = $this->getJson($this->wsUrl($ws, "r/holdings?filter[account_id]={$acct}"))->assertOk()->json('data.0');
        $this->assertStringContainsString('EXMPL', (string) $h['_title']);
    }
}

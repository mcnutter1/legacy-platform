<?php

namespace Tests\Feature;

use App\Models\AccessGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmploymentDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_job_archives_what_belongs_to_it_and_unlinks_what_stands_alone(): void
    {
        $y = (int) now()->format('Y');
        $u = $this->makeUser('owner');
        [$ws, $om, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Earner'])->json('data.id');
        $keep = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $person, 'employer_name' => 'Example Corp'])->json('data.id');
        $job = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $person, 'employer_name' => 'Example Corp', 'title' => 'Advisor'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/employment_roles'), ['scope_id' => $joint->id, 'employment_id' => $job, 'title' => 'Advisor', 'effective_on' => "{$y}-01-01"])->assertCreated();
        $this->send('POST', $this->wsUrl($ws, 'r/employment_benefits'), ['scope_id' => $joint->id, 'employment_id' => $job, 'kind' => 'health', 'name' => 'Example PPO'])->assertCreated();
        $this->send('POST', $this->wsUrl($ws, 'r/employment_benefits'), ['scope_id' => $joint->id, 'employment_id' => $keep, 'kind' => 'health', 'name' => 'Example PPO'])->assertCreated();
        $w2 = $this->send('POST', $this->wsUrl($ws, 'r/tax_documents'), ['scope_id' => $joint->id, 'tax_year' => $y, 'form' => 'W-2', 'person_id' => $person, 'employment_id' => $job,
            'boxes' => ['box1' => '1000']])->json('data.id');
        foreach ([$job, $job, $keep] as $e) {
            DB::table('payroll_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'employment_id' => $e, 'person_id' => $person,
                'pay_date' => "{$y}-01-15", 'status' => 'approved', 'gross' => '1000', 'net' => '700', 'current' => '{}', 'ytd' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }

        $impact = $this->getJson($this->wsUrl($ws, "employment/{$job}"))->assertOk()->json('data.delete_impact');
        $this->assertSame(['employment_roles' => 1, 'payroll_snapshots' => 2, 'employment_benefits' => 1, 'tax_documents' => 1], array_column($impact['items'], 'count', 'table'));
        $this->assertSame(['delete', 'delete', 'delete', 'unlink'], array_column($impact['items'], 'action'));
        $this->assertFalse($impact['blocked']);

        // A member who can edit jobs but not tax forms can't strand the W-2: the whole delete is refused and nothing changes.
        $member = $this->makeUser('payroll-only');
        $mm = $this->addMember($ws, $member);
        AccessGrant::create(['workspace_id' => $ws->id, 'membership_id' => $mm->id, 'scope_id' => $joint->id, 'domains' => ['compensation'], 'actions' => ['read', 'write'], 'granted_by' => $om->id]);
        $seen = $this->signIn($member)->getJson($this->wsUrl($ws, "employment/{$job}"))->assertOk()->json('data.delete_impact');
        $this->assertTrue($seen['blocked']);
        $this->assertNotContains('tax_documents', array_column($seen['items'], 'table'), 'W-2s the member cannot see are not revealed');
        $this->withHeaders(['If-Match' => '1'])->send('DELETE', $this->wsUrl($ws, "r/employments/{$job}"))->assertStatus(403)->assertJsonPath('error.code', 'dependents_not_writable');
        $this->assertNull(DB::table('employments')->where('id', $job)->value('archived_at'));
        $this->assertSame(0, DB::table('payroll_snapshots')->where('employment_id', $job)->whereNotNull('archived_at')->count());

        $this->signIn($u)->withHeaders(['If-Match' => '1'])->send('DELETE', $this->wsUrl($ws, "r/employments/{$job}"))->assertOk();
        $this->assertNotNull(DB::table('employments')->where('id', $job)->value('archived_at'));
        foreach (['employment_roles' => 1, 'payroll_snapshots' => 2, 'employment_benefits' => 1] as $table => $n) {
            $this->assertSame($n, DB::table($table)->where('employment_id', $job)->whereNotNull('archived_at')->count(), $table);
        }
        $this->assertSame([null, null], [DB::table('tax_documents')->where('id', $w2)->value('employment_id'), DB::table('tax_documents')->where('id', $w2)->value('archived_at')], 'the W-2 stays, unlinked');
        $this->assertSame(0, DB::table('payroll_snapshots')->where('employment_id', $keep)->whereNotNull('archived_at')->count() + DB::table('employment_benefits')->where('employment_id', $keep)->whereNotNull('archived_at')->count(),
            'the other job is untouched');
        $this->getJson($this->wsUrl($ws, "employment/{$job}"))->assertNotFound();
        $this->assertSame([$keep], array_column($this->getJson($this->wsUrl($ws, 'employment'))->assertOk()->json('data.employments'), 'id'));
        $this->assertTrue(DB::table('audit_events')->where('action', 'employments.dependents_archived')->where('subject_id', $job)->exists());
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Estate outlook facts and quick setup: usable with no estate records, and one step to a runnable detailed model. */
class EstateOutlookTest extends TestCase
{
    use RefreshDatabase;

    public function test_outlook_facts_and_quick_setup(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $p = fn (string $name, string $born) => $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => $name, 'birth_date' => $born])->assertCreated()->json('data.id');
        $one = $p('Example One', '1980-01-01');
        $two = $p('Example Two', '1982-01-01');
        $kid = $p('Example Kid', '2016-01-01');
        $ira = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example IRA', 'kind' => 'ira', 'tax_bucket' => 'pretax'])->json('data.id');
        DB::table('accounts')->where('id', $ira)->update(['owner_person_id' => $one]);
        $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example Term', 'kind' => 'term_life', 'owner_type' => 'person', 'owner_id' => $two,
            'insured' => [['person_id' => $two]], 'face_amount' => '1000000', 'term_end' => '2045-01-01', 'status' => 'active'])->assertCreated();

        $f = $this->getJson($this->wsUrl($ws, 'estate/outlook'))->assertOk()->json('data');
        $this->assertSame(['adult', 'adult', 'child'], array_column($f['people'], 'role'));
        $this->assertSame([false, [$two]], [$f['accounts'][0]['has_beneficiary'], $f['policies'][0]['insured']]);
        $this->assertEquals(15000000, $f['exemption']['amount']);

        $body = ['wills' => [$one => ['has_will' => true, 'plan' => 'spouse_then_children'], $two => ['has_will' => false]], 'fill_beneficiaries' => true, 'scenarios' => true];
        $this->send('POST', $this->wsUrl($ws, 'estate/quick-setup'), $body)->assertOk()->assertJsonPath('data', ['wills' => 1, 'beneficiaries' => 4, 'scenarios' => 4]);
        $will = \App\Support\Confidential::openJson(DB::table('estate_documents')->where('person_id', $one)->value('provisions'));
        $this->assertSame([['primary', $two], ['contingent', $kid]], array_map(fn ($b) => [$b['tier'], $b['id']], $will['residuary']));
        $this->assertSame(2, DB::table('beneficiary_designations')->where('subject_id', $ira)->count());
        $this->assertNull(DB::table('beneficiary_designations')->where('subject_id', $ira)->value('verified_on'), 'filled designations stay unverified');
        $orders = DB::table('estate_scenarios')->pluck('death_order')->map(fn ($o) => json_decode($o, true))->sortBy(fn ($o) => count($o) * 10 + ($o[0] === $one ? 0 : 1))->values()->all();
        $this->assertSame([[$one], [$two], [$one, $two], [$two, $one]], $orders);
        $this->assertSame(2, DB::table('estate_scenarios')->where('name', 'like', 'Only %')->count());

        // Running it again adds nothing.
        $this->send('POST', $this->wsUrl($ws, 'estate/quick-setup'), $body)->assertOk()->assertJsonPath('data', ['wills' => 0, 'beneficiaries' => 0, 'scenarios' => 0]);
    }
}

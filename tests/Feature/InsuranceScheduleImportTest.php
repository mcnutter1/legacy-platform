<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InsuranceScheduleImportTest extends TestCase
{
    use RefreshDatabase;

    private function doc(): array
    {
        return [
            'assets' => [
                ['key' => 'boat', 'name' => '2024 Example 220 Bowrider', 'kind' => 'boat', 'make' => 'Example Marine', 'model' => '220', 'model_year' => 2024, 'serial_number' => 'EXA00001X424'],
                ['key' => 'car', 'name' => '2021 Example Sedan', 'kind' => 'vehicle', 'serial_number' => 'EXAMPLEVN00000001'],
            ],
            'policies' => [
                ['name' => 'Example Mutual homeowners', 'kind' => 'homeowners', 'carrier' => 'Example Mutual', 'policy_number' => 'HO-0001234', 'premium' => '4800', 'term_end' => '2027-03-09',
                    'premiums' => [['year' => 2025, 'amount' => '3687'], ['year' => 2026, 'amount' => '4800']],
                    'coverages' => [
                        ['coverage' => 'Dwelling', 'limit_amount' => '1000000', 'premium' => '2500', 'subject' => ['type' => 'property', 'match' => '1 Example Circle']],
                        ['coverage' => 'Personal Excess Liability (Umbrella) Coverage', 'limit_amount' => '5000000', 'premium' => '690', 'subject' => ['type' => 'property', 'match' => '1 Example Circle']],
                        ['coverage' => 'Policy Fee', 'line_kind' => 'fee', 'premium' => '25'],
                    ]],
                ['name' => 'Example Flood', 'kind' => 'flood', 'carrier' => 'Example Flood Co', 'policy_number' => 'FL-9', 'premium' => '3000',
                    'coverages' => [['coverage' => 'Dwelling', 'limit_amount' => '500000', 'subject' => ['type' => 'property', 'match' => '1 example circle']]]],
                ['name' => 'Example Marine boat', 'kind' => 'boat', 'carrier' => 'Example Marine Ins', 'policy_number' => 'B-77', 'premium' => '1100',
                    'coverages' => [['coverage' => 'Property Damage', 'limit_amount' => '90000', 'deductible' => '900', 'subject' => ['type' => 'asset', 'key' => 'boat']],
                        ['coverage' => 'Passenger Liability', 'limit_text' => 'Included', 'subject' => ['type' => 'asset', 'key' => 'boat']],
                        ['coverage' => 'Collision', 'valuation_basis' => 'ACV', 'deductible' => '750', 'subject' => ['type' => 'asset', 'key' => 'car']],
                        ['coverage' => 'Dwelling', 'limit_amount' => '1', 'subject' => ['type' => 'property', 'match' => '99 Nowhere Rd']]]],
                ['name' => 'Group life', 'kind' => 'group_life', 'carrier' => 'Example Life', 'face_amount' => '600000', 'premium' => '0', 'employer_sponsored' => true,
                    'owner' => 'Alex Example', 'insured' => ['Alex Example']],
                ['name' => 'Spouse term', 'kind' => 'term_life', 'carrier' => 'Example Life', 'policy_number' => '95013', 'face_amount' => '1000000', 'premium' => '1020',
                    'term_end' => '2049-07-16', 'extended_term_end' => '2080-07-16', 'insured' => ['Sam Maidenname']],
            ],
        ];
    }

    public function test_import_links_items_creates_assets_is_idempotent_and_feeds_the_schedule(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => '1 EXAMPLE CIR', 'kind' => 'primary'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'My sedan', 'kind' => 'vehicle', 'serial_number' => 'examplevn00000001'])->assertCreated();
        $alex = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Alex Example'])->json('data.id');
        $sam = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Sam Example'])->json('data.id');
        $file = tempnam(sys_get_temp_dir(), 'ins');
        file_put_contents($file, json_encode($this->doc()));

        $this->artisan('legacy:insurance-import', ['file' => $file, '--workspace' => $ws->id, '--user' => $u->email, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('insurance_policies')->count());

        $this->artisan('legacy:insurance-import', ['file' => $file, '--workspace' => $ws->id, '--user' => $u->email])->assertSuccessful();
        $this->artisan('legacy:insurance-import', ['file' => $file, '--workspace' => $ws->id, '--user' => $u->email])->assertSuccessful();
        unlink($file);
        $this->assertSame(5, DB::table('insurance_policies')->whereNull('archived_at')->count());
        $this->assertSame(8, DB::table('policy_coverages')->whereNull('archived_at')->count(), 'second run updates instead of duplicating');
        $this->assertSame(2, DB::table('policy_premiums')->count());
        $this->assertSame(2, DB::table('assets')->count(), 'the sedan matched by VIN; only the boat was created');
        $this->assertSame('1234', DB::table('insurance_policies')->where('kind', 'homeowners')->value('policy_number_last4'));
        $boat = DB::table('assets')->where('kind', 'boat')->first();
        $this->assertSame(['Example Marine', 2024], [$boat->make, (int) $boat->model_year]);

        $sched = collect($this->signIn($u)->getJson($this->wsUrl($ws, 'insurance/schedule'))->assertOk()->json('data'))->keyBy('name');
        $ho = $sched['Example Mutual homeowners'];
        $this->assertSame([$home, '1 EXAMPLE CIR'], [$ho['coverages'][0]['subject_id'], $ho['coverages'][0]['subject_name']]);
        $this->assertSame('fee', $ho['coverages'][2]['line_kind']);
        $this->assertSame([2025, 2026], array_column($ho['premiums'], 'year'));
        $this->assertSame([['person_id' => $alex, 'name' => 'Alex Example']], $sched['Group life']['insured']);
        $this->assertSame($sam, $sched['Spouse term']['insured'][0]['person_id'], 'unique first name matches a maiden name');
        $this->assertSame('2080-07-16', $sched['Spouse term']['extended_term_end']);
        $boatLines = collect($sched['Example Marine boat']['coverages']);
        $this->assertSame('Included', $boatLines->firstWhere('coverage', 'Passenger Liability')['limit_text']);
        $this->assertNull($boatLines->firstWhere('limit_amount', '1.0000')['subject_id'] ?? null);

        $a = $this->signIn($u)->getJson($this->wsUrl($ws, 'insurance/analysis'))->assertOk()->json('data');
        $codes = array_column($a['flags'], 'code');
        $this->assertNotContains('overlap', $codes, 'flood and homeowners on one house insure different perils');
        $this->assertNotContains('uncovered_property', $codes);
        $this->assertEquals(1600000, (float) $a['life_death_benefit']);

        $other = $this->makeUser('member-without-grants');
        $this->addMember($ws, $other);
        $this->assertSame([], $this->signIn($other)->getJson($this->wsUrl($ws, 'insurance/schedule'))->assertOk()->json('data'));
        $this->signIn($other)->getJson($this->wsUrl($ws, 'insurance/matrix'))->assertForbidden();

        // The coverage matrix maps the same lines to each home, vehicle and person and lists what is missing.
        $mx = $this->signIn($u)->getJson($this->wsUrl($ws, 'insurance/matrix'))->assertOk()->json('data');
        $sec = collect($mx['sections'])->keyBy('id');
        $homeRow = $sec['home']['rows'][0]['cells'];
        $this->assertSame(['covered', '1000000.0000'], [$homeRow['dwelling']['status'], $homeRow['dwelling']['limit']]);
        $this->assertSame(['covered', 'gap', 'na'], [$homeRow['flood']['status'], $homeRow['water_backup']['status'], $homeRow['rental']['status']]);
        $this->assertSame('5000000.0000', $sec['liability']['rows'][0]['cells']['umbrella']['limit'], 'an umbrella line on the homeowners policy counts');
        $boatRow = collect($sec['vehicles']['rows'])->firstWhere('sublabel', 'Boat')['cells'];
        $this->assertSame('covered', $boatRow['physical']['status']);
        $people = collect($sec['family']['rows'])->keyBy('label');
        $this->assertEquals(['covered', 600000], [$people['Alex Example']['cells']['life']['status'], (float) $people['Alex Example']['cells']['life']['limit']]);
        $this->assertSame('$600,000 ends with employment', $people['Alex Example']['cells']['life']['note']);
        $titles = array_column($mx['recommendations'], 'title');
        $this->assertContains('No personal cyber policy', $titles);
        $this->assertContains('No water backup coverage on 1 EXAMPLE CIR', $titles);
        $this->assertContains('All of Alex Example\'s life insurance is through an employer', $titles);
        $this->assertNotContains('No umbrella (personal excess liability) policy', $titles);
        $this->assertSame('high', $mx['recommendations'][0]['priority']);

        // Excluding a recommendation removes it for the household, marks its cell not needed, and can be undone.
        $water = collect($mx['recommendations'])->firstWhere('title', 'No water backup coverage on 1 EXAMPLE CIR');
        $after = $this->signIn($u)->send('POST', $this->wsUrl($ws, 'insurance/recommendations/exclude'), ['key' => $water['key'], 'note' => 'Slab home, no basement'])->assertOk()->json('data');
        $this->assertNotContains($water['key'], array_column($after['recommendations'], 'key'));
        $this->assertSame('Slab home, no basement', collect($after['excluded'])->firstWhere('key', $water['key'])['note']);
        $this->assertSame('optional', collect($after['sections'])->firstWhere('id', 'home')['rows'][0]['cells']['water_backup']['status']);
        $this->assertSame(0, DB::table('review_items')->where('status', 'open')->count(), 'exclusions are not action items');
        $again = $this->signIn($u)->send('POST', $this->wsUrl($ws, 'insurance/recommendations/exclude'), ['key' => $water['key'], 'restore' => true])->assertOk()->json('data');
        $this->assertContains($water['key'], array_column($again['recommendations'], 'key'));
        $this->signIn($other)->send('POST', $this->wsUrl($ws, 'insurance/recommendations/exclude'), ['key' => $water['key']])->assertStatus(404);

        $this->assertSame('high', \App\Services\InsuranceMatrix::floodRisk(null, 'AE'));
        $this->assertSame('moderate', \App\Services\InsuranceMatrix::floodRisk(null, 'x500'));
        $this->assertSame('minimal', \App\Services\InsuranceMatrix::floodRisk(null, 'X'));
        $this->assertSame('high', \App\Services\InsuranceMatrix::floodRisk('high', 'X'));

        // A home-business endorsement naming the LLC covers it in the business section; liability gaps are flagged.
        $llc = $this->signIn($u)->send('POST', $this->wsUrl($ws, 'r/legal_entities'), ['scope_id' => $joint->id, 'name' => 'EXAMPLE CONSULTING LLC', 'kind' => 'llc'])->assertCreated()->json('data.id');
        $cyber = $this->send('POST', $this->wsUrl($ws, 'r/insurance_policies'), ['scope_id' => $joint->id, 'name' => 'Example cyber', 'kind' => 'cyber', 'status' => 'active'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/policy_coverages'), ['scope_id' => $joint->id, 'policy_id' => $cyber, 'coverage' => 'Home Business – Example Consulting LLC', 'limit_text' => 'Included'])->assertCreated();
        $biz = $this->signIn($u)->getJson($this->wsUrl($ws, 'insurance/matrix'))->assertOk()->json('data');
        $row = collect(collect($biz['sections'])->firstWhere('id', 'business')['rows'])->firstWhere('id', $llc)['cells'];
        $this->assertSame(['covered', 'Home-business endorsement', 'gap'], [$row['cyber']['status'], $row['cyber']['note'], $row['professional']['status']]);
        $gap = collect($biz['recommendations'])->firstWhere('title', 'No business liability for EXAMPLE CONSULTING LLC');
        $this->assertSame(['entity', $llc], [$gap['subject']['type'], $gap['subject']['id']]);
        $this->assertContains('Confirm EXAMPLE CONSULTING LLC still qualifies for home-business cyber cover', array_column($biz['recommendations'], 'title'));
        $after = $this->signIn($u)->send('POST', $this->wsUrl($ws, 'insurance/recommendations/exclude'), ['key' => $gap['key']])->assertOk()->json('data');
        $row = collect(collect($after['sections'])->firstWhere('id', 'business')['rows'])->firstWhere('id', $llc)['cells'];
        $this->assertSame(['optional', 'optional'], [$row['general']['status'], $row['professional']['status']]);

        // A board seat shows in the liability matrix as Board service (D&O), with the recommendation pointing at it.
        $this->assertSame('na', collect($after['sections'])->firstWhere('id', 'liability')['rows'][0]['cells']['board']['status']);
        $alex = DB::table('persons')->where('display_name', 'Alex Example')->value('id');
        $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $alex, 'employer_name' => 'Example Board Co', 'kind' => 'board'])->assertCreated();
        $mx = $this->signIn($u)->getJson($this->wsUrl($ws, 'insurance/matrix'))->assertOk()->json('data');
        $this->assertSame(['review', 'Example Board Co'], array_values(array_intersect_key(collect($mx['sections'])->firstWhere('id', 'liability')['rows'][0]['cells']['board'], array_flip(['status', 'note']))));
        $this->assertSame(['liability', 'household', 'board'], collect($mx['recommendations'])->firstWhere('title', 'Confirm D&O protection for Example Board Co board seat')['cell']);
    }
}

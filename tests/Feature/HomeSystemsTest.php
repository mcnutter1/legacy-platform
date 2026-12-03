<?php

namespace Tests\Feature;

use App\Models\AccessGrant;
use App\Services\RealEstate\HomeSystemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Home systems & fixtures: taxonomy defaults, warranties, service history, replacements, action items and coverage. */
class HomeSystemsTest extends TestCase
{
    use RefreshDatabase;

    private function home(): array
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Home', 'kind' => 'primary'])->assertCreated()->json('data.id');

        return [$ws, $m, $joint, $home];
    }

    private function add(object $ws, string $type, array $f): array
    {
        return $this->send('POST', $this->wsUrl($ws, "r/{$type}"), $f)->assertCreated()->json('data');
    }

    public function test_kind_sets_category_and_coverage_class_and_estimates_replacement(): void
    {
        [$ws, , $joint, $home] = $this->home();
        $oven = $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'wall_oven', 'name' => 'Example wall oven', 'quality_tier' => 'premium',
            'installed_on' => now()->subYears(3)->toDateString()]);
        $this->assertSame('kitchen', $oven['category']);
        $this->assertSame('dwelling', $oven['coverage_class']);
        $fridge = $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'refrigerator', 'name' => 'Example fridge', 'replacement_cost' => '5200',
            'replacement_cost_method' => 'quote']);
        $this->assertSame('personal_property', $fridge['coverage_class']);

        $inv = $this->getJson($this->wsUrl($ws, "properties/{$home}/systems"))->assertOk()->json('data');
        $byId = collect($inv['systems'])->keyBy('id');
        $expected = HomeSystemService::estimate('wall_oven', 'premium', (int) now()->year);
        $this->assertSame('catalog', $byId[$oven['id']]['replacement']['source']);
        $this->assertSame($expected['value'], $byId[$oven['id']]['replacement']['value']);
        $this->assertSame('5200.00', $byId[$fridge['id']]['replacement']['value']);
        $this->assertSame('record', $byId[$fridge['id']]['replacement']['source']);
        $this->assertSame('5200.00', $inv['summary']['by_class']['personal_property']['replacement']);
        $this->assertNotNull($byId[$oven['id']]['acv'], 'Age and expected life give an actual cash value');
        $this->assertSame([13, 15], [$byId[$oven['id']]['life']['low'], $byId[$oven['id']]['life']['high']]);
        $this->assertContains('Heating', array_column($inv['missing'], 'label'));
        $this->assertNotContains('Oven or range', array_column($inv['missing'], 'label'));
    }

    public function test_catalog_estimate_is_indexed_forward_from_the_price_year(): void
    {
        $base = HomeSystemService::estimate('furnace', 'standard', 2025);
        $this->assertSame('4500.00', $base['value']);
        $this->assertSame('4640.00', HomeSystemService::estimate('furnace', 'standard', 2026)['value']);
        $this->assertSame('12000.00', HomeSystemService::estimate('furnace', 'luxury', 2025)['value']);
        $this->assertNull(HomeSystemService::estimate('other', 'standard', 2025));
        $this->assertSame('2120.00', HomeSystemService::indexed('2000.00', 2024, 2026)['value']);
    }

    public function test_service_history_warranty_and_repairs_drive_action_items(): void
    {
        [$ws, , $joint, $home] = $this->home();
        $furnace = $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'furnace', 'name' => 'Example furnace',
            'installed_on' => now()->subYears(19)->toDateString(), 'status' => 'needs_repair']);
        $w = $this->add($ws, 'home_system_warranties', ['scope_id' => $joint->id, 'system_id' => $furnace['id'], 'kind' => 'extended', 'coverage' => 'parts_and_labor',
            'provider' => 'Example Warranty Co', 'starts_on' => now()->subYears(4)->toDateString(), 'ends_on' => now()->addDays(20)->toDateString()]);

        $keys = collect($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'))->keyBy('key');
        $this->assertSame('now', $keys["system_repair:{$furnace['id']}"]['urgency']);
        $this->assertSame('property', $keys["system_repair:{$furnace['id']}"]['category']);
        $this->assertArrayHasKey("system_warranty:{$w['id']}", $keys->all());
        $this->assertArrayHasKey("system_eol:{$furnace['id']}", $keys->all(), 'Nineteen years into a 15–20 year life');
        $this->assertArrayHasKey("system_info:{$home}", $keys->all(), 'No service on record for a system with a schedule');

        // A warranty repair: no out-of-pocket figure means it cost nothing; the furnace goes back in service and its annual schedule starts.
        $this->add($ws, 'home_system_services', ['scope_id' => $joint->id, 'system_id' => $furnace['id'], 'service_on' => now()->subMonths(11)->toDateString(), 'kind' => 'repair',
            'summary' => 'Replaced inducer motor', 'parts' => 'Inducer motor', 'cost' => '850', 'paid_by' => 'warranty', 'warranty_id' => $w['id']]);
        $this->add($ws, 'home_system_services', ['scope_id' => $joint->id, 'system_id' => $furnace['id'], 'service_on' => now()->subMonths(11)->toDateString(), 'kind' => 'maintenance',
            'summary' => 'Annual tune-up', 'cost' => '189', 'paid_by' => 'out_of_pocket']);
        $this->assertSame('in_service', DB::table('home_systems')->where('id', $furnace['id'])->value('status'));

        $s = collect($this->getJson($this->wsUrl($ws, "properties/{$home}/systems"))->json('data.systems'))->firstWhere('id', $furnace['id']);
        $this->assertSame('1039.00', $s['service']['total_cost']);
        $this->assertSame('189.00', $s['service']['out_of_pocket']);
        $this->assertSame('850.00', $s['service']['covered']);
        $this->assertSame(now()->subMonths(11)->addMonths(12)->toDateString(), $s['service']['next_on']);
        $this->assertSame('active', $s['warranty']['status']);

        $keys = collect($this->getJson($this->wsUrl($ws, 'action-items'))->json('data'))->keyBy('key');
        $this->assertArrayNotHasKey("system_repair:{$furnace['id']}", $keys->all());
        $this->assertSame('system_service', $keys["system_service:{$furnace['id']}"]['kind']);
    }

    public function test_a_replacement_retires_the_old_unit_and_links_to_its_improvement(): void
    {
        [$ws, , $joint, $home] = $this->home();
        $imp = $this->add($ws, 'property_improvements', ['scope_id' => $joint->id, 'property_id' => $home, 'description' => 'Example water heater replacement', 'kind' => 'building',
            'cost' => '3200', 'placed_in_service_on' => now()->subMonth()->toDateString()]);
        $old = $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'water_heater_tank', 'name' => 'Old water heater', 'origin' => 'came_with_home']);
        $new = $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'water_heater_tankless', 'name' => 'Example tankless', 'origin' => 'replacement',
            'replaces_id' => $old['id'], 'improvement_id' => $imp['id'], 'installed_on' => now()->subMonth()->toDateString()]);
        $retired = DB::table('home_systems')->find($old['id']);
        $this->assertSame('replaced', $retired->status);
        $this->assertSame($new['installed_on'], $retired->removed_on);

        $other = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Cottage', 'kind' => 'second_home'])->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/home_systems'), ['scope_id' => $joint->id, 'property_id' => $other, 'kind' => 'roof', 'name' => 'Example roof', 'improvement_id' => $imp['id']])
            ->assertStatus(422);

        $inv = $this->getJson($this->wsUrl($ws, "properties/{$home}/systems"))->json('data');
        $this->assertSame(1, $inv['summary']['count']);
        $this->assertSame(1, $inv['summary']['retired']);
    }

    public function test_archiving_a_system_keeps_its_improvement_and_the_audit_log_names_it(): void
    {
        [$ws, , $joint, $home] = $this->home();
        $imp = $this->add($ws, 'property_improvements', ['scope_id' => $joint->id, 'property_id' => $home, 'description' => 'Example pantry build-out', 'kind' => 'building',
            'cost' => '4200', 'placed_in_service_on' => now()->subMonth()->toDateString()]);
        $sys = $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'built_ins', 'name' => 'Example pantry shelving',
            'origin' => 'improvement', 'improvement_id' => $imp['id']]);

        $this->withHeaders(['If-Match' => (string) $sys['edit_version']])->send('DELETE', $this->wsUrl($ws, "r/home_systems/{$sys['id']}"))->assertOk();
        $this->assertNotNull(DB::table('home_systems')->where('id', $sys['id'])->value('archived_at'));
        $this->assertNull(DB::table('property_improvements')->where('id', $imp['id'])->value('archived_at'), 'The improvement stays on record');
        $this->getJson($this->wsUrl($ws, "r/property_improvements/{$imp['id']}"))->assertOk();

        $event = collect($this->getJson($this->wsUrl($ws, 'access/audit'))->assertOk()->json('data'))->firstWhere('action', 'home_systems.archived');
        $this->assertSame('Example pantry shelving', $event['subject_label']);
        $this->assertSame([], $event['metadata'], 'Record content stays out of the hash-chained metadata');
    }

    public function test_contents_limit_is_compared_with_the_inventory(): void
    {
        [$ws, , $joint, $home] = $this->home();
        $policy = $this->add($ws, 'insurance_policies', ['scope_id' => $joint->id, 'name' => 'Example homeowners', 'kind' => 'homeowners', 'status' => 'active']);
        foreach ([['Dwelling', '900000'], ['Other structures', '20000'], ['Personal property', '10000'], ['Equipment breakdown', '100000']] as [$cov, $limit]) {
            $this->add($ws, 'policy_coverages', ['scope_id' => $joint->id, 'policy_id' => $policy['id'], 'coverage' => $cov, 'limit_amount' => $limit, 'subject_type' => 'property', 'subject_id' => $home]);
        }
        foreach (['Example fridge' => '14000', 'Example washer' => '2500'] as $name => $cost) {
            $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => $name === 'Example fridge' ? 'refrigerator' : 'washer', 'name' => $name, 'replacement_cost' => $cost]);
        }
        $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'fence', 'name' => 'Example fence', 'purchase_cost' => '30000', 'installed_on' => now()->toDateString()]);
        $c = $this->getJson($this->wsUrl($ws, "properties/{$home}/systems"))->json('data.coverage');
        $this->assertSame('20000.00', $c['classes']['other_structures']['limit']);
        $this->assertSame('10000.00', $c['classes']['personal_property']['limit']);
        $this->assertSame('16500.00', $c['classes']['personal_property']['inventory']);
        $this->assertSame(165, $c['classes']['personal_property']['share_pct']);
        $this->assertTrue($c['equipment_breakdown']);

        $recs = collect($this->getJson($this->wsUrl($ws, 'insurance/matrix'))->assertOk()->json('data.recommendations'));
        $this->assertTrue($recs->contains(fn ($r) => $r['priority'] === 'high' && str_contains($r['title'], 'Contents limit on Example Home')));
        $this->assertTrue($recs->contains(fn ($r) => $r['priority'] === 'high' && str_contains($r['title'], 'Other structures limit on Example Home')));
    }

    public function test_documents_link_to_the_system_and_its_home_and_access_is_scoped(): void
    {
        [$ws, $ownerM, $joint, $home] = $this->home();
        $sys = $this->add($ws, 'home_systems', ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'generator', 'name' => 'Example generator']);
        $doc = $this->withHeaders(['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid(), 'Accept' => 'application/json'])
            ->post($this->wsUrl($ws, 'vault/documents'), ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('manual.txt', 'Example generator manual'), 'scope_id' => $joint->id, 'doc_type' => 'manual'])
            ->assertCreated()->json('data.document_id');
        $this->add($ws, 'document_links', ['scope_id' => $joint->id, 'document_id' => $doc, 'subject_type' => 'home_system', 'subject_id' => $sys['id']]);
        $this->assertSame([$doc], array_column($this->getJson($this->wsUrl($ws, 'vault/linked?subject_type=home_system&subject_id='.$sys['id']))->assertOk()->json('data'), 'id'));
        $this->assertContains($doc, array_column($this->getJson($this->wsUrl($ws, "vault/linked?subject_type=property&subject_id={$home}"))->json('data'), 'id'));

        $adv = $this->makeUser('advisor');
        $m = $this->addMember($ws, $adv, 'advisor');
        AccessGrant::create(['workspace_id' => $ws->id, 'membership_id' => $m->id, 'scope_id' => $joint->id, 'domains' => ['household'], 'actions' => ['read'],
            'granted_by' => $ownerM->id, 'expires_at' => now()->addDays(30)]);
        $this->signIn($adv)->getJson($this->wsUrl($ws, "properties/{$home}/systems"))->assertNotFound();
        $this->getJson($this->wsUrl($ws, "r/home_systems/{$sys['id']}"))->assertNotFound();
        $this->assertSame([], collect($this->getJson($this->wsUrl($ws, 'action-items'))->json('data'))->filter(fn ($i) => str_starts_with($i['kind'], 'system_'))->values()->all());
    }
}

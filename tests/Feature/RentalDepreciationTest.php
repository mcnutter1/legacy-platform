<?php

namespace Tests\Feature;

use App\Services\Tax\TaxInputBuilder;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Rental depreciation: building SL-MM, MACRS personal property with bonus, carried-forward amounts, Schedule E input. */
class RentalDepreciationTest extends TestCase
{
    use RefreshDatabase;

    public function test_components_schedule_and_tax_input(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Owner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => 2025, 'filing_status' => 'single',
            'primary_person_id' => $person])->assertCreated()->json('data.id');
        $shore = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Shore', 'kind' => 'rental_str',
            'purchase_price' => '500000', 'acquired_on' => '2022-09-07'])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, 'r/property_stays'), ['scope_id' => $joint->id, 'property_id' => $shore, 'kind' => 'guest', 'check_in' => '2025-06-01',
            'check_out' => '2025-06-08', 'gross_rent' => '2000'])->assertCreated();

        $d = $this->getJson($this->wsUrl($ws, "properties/{$shore}/depreciation?year=2025"))->assertOk()->json('data');
        $this->assertTrue($d['building_missing']);
        $this->assertSame('0.00', $d['total']);
        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $this->assertStringContainsString('Example Shore', implode(' ', $in['missing_inputs']));

        // Building 275,000 placed in service in September 2022: 3.5 months the first year, then 10,000 a year.
        $p = $this->getJson($this->wsUrl($ws, "r/properties/{$shore}"))->json('data');
        $this->send('PATCH', $this->wsUrl($ws, "r/properties/{$shore}"), ['building_value' => '275000', 'land_value' => '225000', 'placed_in_service_on' => '2022-09-07',
            'recovery_years' => '27.5'], ['If-Match' => (string) $p['edit_version']])->assertOk();
        // Five-year furnishings with 40% bonus: 6,000 + 9,000 × 20% in 2025, then 9,000 × 32% in 2026.
        $this->send('POST', $this->wsUrl($ws, 'r/property_improvements'), ['scope_id' => $joint->id, 'property_id' => $shore, 'description' => 'Example furnishings',
            'kind' => 'personal_property', 'cost' => '15000', 'placed_in_service_on' => '2025-03-01', 'method' => '200DB', 'recovery_years' => '5', 'bonus_pct' => '0.4'])->assertCreated();
        // Carried from a prior return until the asset detail is entered.
        $this->send('POST', $this->wsUrl($ws, 'r/property_improvements'), ['scope_id' => $joint->id, 'property_id' => $shore, 'description' => 'Example prior assets',
            'kind' => 'building', 'cost' => '0', 'placed_in_service_on' => '2023-01-01', 'method' => 'fixed', 'annual_amount' => '1000'])->assertCreated();

        $d = $this->getJson($this->wsUrl($ws, "properties/{$shore}/depreciation?year=2025"))->assertOk()->json('data');
        $this->assertFalse($d['building_missing']);
        $c = collect($d['components'])->keyBy('description');
        $this->assertSame(['10000.00', '32916.67', '242083.33'], [$c['Building']['amount'], $c['Building']['accumulated'], $c['Building']['remaining']]);
        $this->assertSame(['7800.00', '6000.00', '7800.00', '7200.00'], [$c['Example furnishings']['amount'], $c['Example furnishings']['bonus'],
            $c['Example furnishings']['accumulated'], $c['Example furnishings']['remaining']]);
        $this->assertSame(['1000.00', '3000.00', null], [$c['Example prior assets']['amount'], $c['Example prior assets']['accumulated'], $c['Example prior assets']['remaining']]);
        $this->assertSame('18800.00', $d['total']);
        $sched = collect($d['schedule'])->keyBy('year');
        $this->assertSame('2916.67', $sched[2022]['amount']);
        $this->assertSame('13880.00', $sched[2026]['amount'], '10,000 + 2,880 + 1,000');

        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $r = collect($in['income']['rentals'])->firstWhere('name', 'Example Shore');
        $this->assertSame('18800.00', $r['depreciation']);
        $this->assertStringContainsString('prior return', implode(' ', $in['assumptions']));

        // Depreciation allowed under an earlier schedule uses up basis; accumulated never exceeds basis.
        $p = $this->getJson($this->wsUrl($ws, "r/properties/{$shore}"))->json('data');
        $this->send('PATCH', $this->wsUrl($ws, "r/properties/{$shore}"), ['prior_depreciation' => '270000'], ['If-Match' => (string) $p['edit_version']])->assertOk();
        $d = $this->getJson($this->wsUrl($ws, "properties/{$shore}/depreciation?year=2025"))->assertOk()->json('data');
        $b = collect($d['components'])->firstWhere('description', 'Building');
        $this->assertSame(['0.00', '275000.00', '0.00'], [$b['amount'], $b['accumulated'], $b['remaining']]);
    }
}

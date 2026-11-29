<?php

namespace Tests\Feature;

use App\Services\Tax\TaxInputBuilder;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Donated goods valued item by item, and the IRC 280A day counts that drive rental deductions. */
class DonationsAndRentalUseTest extends TestCase
{
    use RefreshDatabase;

    public function test_donated_goods_are_valued_flagged_and_feed_the_forecast(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-03-01'));
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Owner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => 2025, 'filing_status' => 'single',
            'primary_person_id' => $person])->assertCreated()->json('data.id');
        $item = fn (string $cat, string $name, string $cond, int $qty, string $v) => ['category' => $cat, 'item' => $name, 'condition' => $cond, 'quantity' => $qty, 'unit_value' => $v];

        $this->send('POST', $this->wsUrl($ws, 'tax/donations'), ['scope_id' => $joint->id, 'donated_on' => '2025-04-12', 'charity_name' => 'Example Thrift',
            'items' => [$item("Men's clothing", 'Shirt', 'good', 10, '3'), $item("Men's clothing", 'Coat / jacket', 'poor', 1, '25')]])->assertCreated();
        // Worn items count at $0: 10 x 3 = 30.
        $big = $this->send('POST', $this->wsUrl($ws, 'tax/donations'), ['scope_id' => $joint->id, 'donated_on' => '2025-09-01', 'charity_name' => 'Example Thrift',
            'acknowledgment' => true, 'items' => [$item('Furniture', 'Sofa', 'very_good', 1, '117.50'), $item('Furniture', 'Dining table', 'good', 1, '25'),
                $item('Electronics', 'Television (flat screen)', 'like_new', 2, '200')]])->assertCreated()->json('data');
        $this->assertSame('542.50', $big['total_value']);
        $this->send('POST', $this->wsUrl($ws, 'tax/donations'), ['scope_id' => $joint->id, 'donated_on' => '2999-01-01', 'charity_name' => 'X', 'items' => [$item('Other', 'Thing', 'good', 1, '5')]])->assertStatus(422);

        $d = $this->getJson($this->wsUrl($ws, 'tax/donations?year=2025'))->assertOk()->json('data');
        $this->assertSame(['572.50', 2], [$d['total'], $d['count']]);
        $this->assertSame(['form_8283'], array_column($d['flags'], 'code'));
        $big = collect($d['donations'])->firstWhere('donated_on', '2025-09-01');
        $this->assertStringContainsString('Form 8283 needs how you got the items', implode(' ', $big['checks']));
        $small = collect($d['donations'])->firstWhere('donated_on', '2025-04-12');
        $this->assertStringContainsString('worn or damaged', implode(' ', $small['checks']));
        $this->assertSame('5.00', \App\Services\Tax\Donations::guidePrice("Children's clothing", 'Coat / jacket', 'good'));
        $this->assertSame('12.50', \App\Services\Tax\Donations::guidePrice("Children's clothing", 'Coat / jacket', 'very_good'));

        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $this->assertSame('572.50', $in['itemized']['charitable_noncash']);

        // Before filing, the missing Form 8283 details are a tax action item due on the filing date.
        $todo = collect($this->getJson($this->wsUrl($ws, 'action-items'))->assertOk()->json('data'))->keyBy('key');
        $this->assertSame(['donation_details', 'tax', '2026-04-15', 'tax/deductions'], [$todo["donation_8283:{$big['id']}"]['kind'], $todo["donation_8283:{$big['id']}"]['category'],
            $todo["donation_8283:{$big['id']}"]['due_on'], $todo["donation_8283:{$big['id']}"]['link']]);
        $this->assertFalse($todo->has("donation_receipt:{$big['id']}"), 'acknowledged');

        $this->send('PUT', $this->wsUrl($ws, "tax/donations/{$big['id']}"), ['donated_on' => '2025-09-01', 'charity_name' => 'Example Thrift', 'items' => [$item('Furniture', 'Sofa', 'good', 1, '35')]],
            ['If-Match' => '"9"'])->assertStatus(409);
        $this->send('POST', $this->wsUrl($ws, "tax/donations/{$big['id']}/remove"))->assertOk();
        $this->assertSame('30.00', $this->getJson($this->wsUrl($ws, 'tax/donations?year=2025'))->json('data.total'));

        $outsider = $this->makeUser('member-without-grants');
        $this->addMember($ws, $outsider);
        $this->signIn($outsider)->getJson($this->wsUrl($ws, 'tax/donations?year=2025'))->assertForbidden();
    }

    public function test_family_at_fair_rent_maintenance_and_overlaps_count_by_the_280a_rules(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-03-01'));
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Owner'])->json('data.id');
        $unit = $this->send('POST', $this->wsUrl($ws, 'r/tax_units'), ['scope_id' => $joint->id, 'name' => 'Example', 'tax_year' => 2025, 'filing_status' => 'single',
            'primary_person_id' => $person])->assertCreated()->json('data.id');
        $p = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Shore', 'kind' => 'rental_str'])->assertCreated()->json('data');
        $stay = fn (string $kind, string $in, string $out, string $rent = '0') => $this->send('POST', $this->wsUrl($ws, 'r/property_stays'), ['scope_id' => $joint->id,
            'property_id' => $p['id'], 'kind' => $kind, 'check_in' => $in, 'check_out' => $out, 'gross_rent' => $rent])->assertCreated();
        $stay('guest', '2025-06-01', '2025-06-11', '3000');              // 10 rental nights
        $stay('family_fair_rent', '2025-07-01', '2025-07-08', '2100');   // 7 personal nights; rent is still income
        $stay('family_main_home', '2025-09-01', '2025-09-21', '2000');   // 20 rental nights
        $stay('below_fair_rent', '2025-10-01', '2025-10-04', '300');     // 3 personal nights
        $stay('owner_maintenance', '2025-05-01', '2025-05-04');          // neither
        $stay('personal', '2025-06-10', '2025-06-13');                   // overlaps the last guest night: personal wins → guest 9
        $stay('guest', '2025-12-30', '2026-01-03', '800');               // 2 nights in 2025
        DB::table('property_use_logs')->insert([
            ['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'property_id' => $p['id'], 'log_date' => '2025-06-12', 'kind' => 'personal', 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'property_id' => $p['id'], 'log_date' => '2025-08-15', 'kind' => 'available', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $use = $this->getJson($this->wsUrl($ws, "properties/{$p['id']}/rental-use?year=2025"))->assertOk()->json('data');
        // Rental: 9 + 20 + 2 = 31. Personal: 7 + 3 + 3 (June 10-12, the log day already counted) = 13. Maintenance 3. One empty available day.
        $this->assertSame([31, 13, 3, 1, 365], [$use['days']['rental'], $use['days']['personal'], $use['days']['maintenance'], $use['days']['available_unrented'], $use['days']['in_year']]);
        $this->assertSame(['8200.00', 14, false], [$use['rents'], $use['residence_threshold'], $use['used_as_residence']]);

        $this->send('PATCH', $this->wsUrl($ws, "r/properties/{$p['id']}"), ['rental_allocation_method' => 'bolton', 'active_participation' => false], ['If-Match' => (string) $p['edit_version']])->assertOk();
        $in = (new TaxInputBuilder(new AccessContext($u, $ws, $m)))->build($unit);
        $r = collect($in['income']['rentals'])->firstWhere('name', 'Example Shore');
        $this->assertSame([31, 13, '8200', 'bolton', false, 365], [$r['fair_rental_days'], $r['personal_days'], rtrim(rtrim($r['rents'], '0'), '.'), $r['allocation_method'], $r['active_participation'], $r['days_in_year']]);

        $this->send('POST', $this->wsUrl($ws, 'r/property_expenses'), ['scope_id' => $joint->id, 'property_id' => $p['id'], 'incurred_on' => '2025-08-01', 'category' => 'repairs',
            'amount' => '1200', 'treatment' => 'undetermined'])->assertCreated();
        $todo = collect($this->getJson($this->wsUrl($ws, 'action-items'))->json('data'))->firstWhere('key', "classify_expenses:{$p['id']}");
        $this->assertSame(['classify_expense', 'tax', "businesses/rentals/{$p['id']}?tab=expenses", '1200'], [$todo['kind'], $todo['category'], $todo['link'], rtrim(rtrim($todo['amount'], '0'), '.')]);
    }
}

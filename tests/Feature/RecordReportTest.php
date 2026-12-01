<?php

namespace Tests\Feature;

use App\Services\Reports\RecordReport;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Print to PDF: a formatted dossier of one record and its related records, limited to what the reader can see. */
class RecordReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_property_report_groups_fields_and_related_records(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $home = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => 'Example Shore', 'kind' => 'second_home',
            'purchase_price' => '300000', 'closing_costs' => '5000', 'acquired_on' => '2020-01-01', 'city' => 'Exampleville', 'state' => 'NJ'])->assertCreated()->json('data.id');
        $builder = $this->send('POST', $this->wsUrl($ws, 'r/contacts'), ['scope_id' => $joint->id, 'name' => 'Example Builders', 'kind' => 'contractor'])->assertCreated()->json('data.id');
        foreach ([['Example roof', '20000.50'], ['Example deck', '10000']] as [$d, $c]) {
            $this->send('POST', $this->wsUrl($ws, 'r/property_improvements'), ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'building', 'description' => $d,
                'cost' => $c, 'contractor_id' => $builder, 'placed_in_service_on' => '2021-01-15'])->assertCreated();
        }
        $this->send('POST', $this->wsUrl($ws, 'r/property_documents'), ['scope_id' => $joint->id, 'property_id' => $home, 'kind' => 'deed', 'number' => 'Book 1 Page 2',
            'issued_on' => '2020-01-02'])->assertCreated();
        $year = now()->year;
        foreach (['100.25', '50'] as $amt) {
            $this->send('POST', $this->wsUrl($ws, 'r/property_expenses'), ['scope_id' => $joint->id, 'property_id' => $home, 'incurred_on' => "{$year}-02-01",
                'category' => 'repairs', 'amount' => $amt, 'treatment' => 'expense'])->assertCreated();
        }

        $r = (new RecordReport(new AccessContext($u, $ws, $m)))->build('property', $home);
        $this->assertSame('Example Shore', $r['title']);
        $this->assertSame('Real estate · Second home', $r['eyebrow']);
        $this->assertContains(['Purchase price', '$300,000.00'], $r['groups']['Overview']);
        $this->assertContains(['State', 'New Jersey'], $r['groups']['Location']);
        $this->assertContains(['Cost basis', '$335,000.50'], $r['highlights']);
        $imp = collect($r['sections'])->firstWhere('title', 'Improvements');
        $this->assertCount(2, $imp['rows']);
        $this->assertSame('Example Builders', $imp['rows'][0][3]);
        $this->assertSame('$30,000.50', $imp['total'][4]);
        $this->assertSame('Book 1 Page 2', collect($r['sections'])->firstWhere('title', 'Key documents')['rows'][0][2]);
        $this->assertSame([[(string) $year, 'Repairs', 'Expense', '2', '$150.25']], collect($r['sections'])->firstWhere('title', 'Expenses by year')['rows']);

        $res = $this->get($this->wsUrl($ws, "print/property/{$home}"))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('example-shore-', (string) $res->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('audit_events', ['action' => 'report.printed', 'subject_id' => $home]);
    }

    public function test_each_subject_prints_and_invisible_records_are_not_found(): void
    {
        $u = $this->makeUser('owner');
        [$ws, , $joint, $private] = $this->makeWorkspace($u);
        $this->signIn($u);
        $asset = $this->send('POST', $this->wsUrl($ws, 'r/assets'), ['scope_id' => $joint->id, 'name' => 'Example Boat', 'kind' => 'boat', 'make' => 'Example', 'cost' => '25000'])
            ->assertCreated()->json('data.id');
        $biz = $this->send('POST', $this->wsUrl($ws, 'r/legal_entities'), ['scope_id' => $joint->id, 'name' => 'Example Holdings LLC', 'kind' => 'llc', 'jurisdiction' => 'NJ'])
            ->assertCreated()->json('data.id');
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Example Person'])->assertCreated()->json('data.id');
        $job = $this->send('POST', $this->wsUrl($ws, 'r/employments'), ['scope_id' => $joint->id, 'person_id' => $person, 'employer_name' => 'Example Corp', 'kind' => 'w2',
            'base_salary' => '150000', 'bonus_target_pct' => '0.15'])->assertCreated()->json('data.id');
        foreach (['asset' => $asset, 'business' => $biz, 'employment' => $job] as $subject => $id) {
            $this->assertStringStartsWith('%PDF', $this->get($this->wsUrl($ws, "print/{$subject}/{$id}"))->assertOk()->getContent());
        }
        $this->get($this->wsUrl($ws, "print/asset/{$biz}"))->assertNotFound();

        // Another member with no grant on the joint scope sees the same 404 as a missing record.
        $other = $this->makeUser('other', 'Other Member');
        $this->addMember($ws, $other);
        $this->signIn($other);
        $this->get($this->wsUrl($ws, "print/asset/{$asset}"))->assertNotFound();
    }
}

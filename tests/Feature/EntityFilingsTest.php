<?php

namespace Tests\Feature;

use App\Services\Filings\FilingRules;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Business filing calendars: rules by entity facts, due dates, adopting hand-entered filings, rolling forward, packets. */
class EntityFilingsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $d): void
    {
        Carbon::setTestNow($d);
        CarbonImmutable::setTestNow($d);
    }

    public function test_due_dates_roll_past_weekends_and_holidays(): void
    {
        $this->assertSame('2027-02-01', FilingRules::businessDay(CarbonImmutable::parse('2027-01-31'))->toDateString(), 'Sunday');
        $this->assertSame('2028-04-18', FilingRules::businessDay(CarbonImmutable::parse('2028-04-15'))->toDateString(), 'Saturday, then Emancipation Day observed Monday');
        $this->assertSame('2027-07-06', FilingRules::businessDay(CarbonImmutable::parse('2027-07-04'))->toDateString(), 'Sunday, then July 4 observed Monday');
        $this->assertSame('2027-04-15', FilingRules::businessDay(CarbonImmutable::parse('2027-04-15'))->toDateString());
    }

    public function test_single_member_nj_llc_gets_its_calendar_adopts_manual_entries_and_rolls_forward(): void
    {
        $this->at('2026-12-03 09:00:00');
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $person = $this->send('POST', $this->wsUrl($ws, 'r/persons'), ['scope_id' => $joint->id, 'display_name' => 'Alex Example'])->json('data.id');
        $llc = $this->send('POST', $this->wsUrl($ws, 'r/legal_entities'), ['scope_id' => $joint->id, 'name' => 'Example Ventures LLC', 'kind' => 'llc', 'jurisdiction' => 'NJ',
            'formed_on' => '2026-10-29', 'tax_classification' => 'disregarded', 'fiscal_year_end' => '12-31', 'status' => 'active', 'auto_filings' => false])->assertCreated()->json('data');
        $this->send('POST', $this->wsUrl($ws, 'r/ownership_interests'), ['scope_id' => $joint->id, 'subject_type' => 'entity', 'subject_id' => $llc['id'], 'owner_type' => 'person',
            'owner_id' => $person, 'fraction' => '1', 'basis' => 'legal_title'])->assertCreated();
        $manual = $this->send('POST', $this->wsUrl($ws, 'r/legal_obligations'), ['scope_id' => $joint->id, 'title' => 'NJ LLC annual report', 'kind' => 'annual_report', 'entity_id' => $llc['id'],
            'jurisdiction' => 'NJ', 'due_on' => '2027-10-31', 'recurrence' => 'annual', 'status' => 'open'])->assertCreated()->json('data.id');

        $rules = collect($this->getJson($this->wsUrl($ws, "family/entities/{$llc['id']}/filing-rules"))->assertOk()->json('data'))->keyBy('key');
        $this->assertTrue($rules['nj_annual_report']['applies']);
        $this->assertTrue($rules['fed_schedule_c']['applies']);
        $this->assertFalse($rules['nj_st50']['applies']);
        $this->assertSame('Doesn’t collect sales tax', $rules['nj_st50']['reason']);
        $this->assertFalse($rules['fed_1065']['applies']);

        $v = (int) DB::table('legal_entities')->where('id', $llc['id'])->value('edit_version');
        $this->send('PATCH', $this->wsUrl($ws, "r/legal_entities/{$llc['id']}"), ['auto_filings' => true, 'collects_sales_tax' => true], ['If-Match' => (string) $v])->assertOk();
        $rows = DB::table('legal_obligations')->where('entity_id', $llc['id'])->whereNull('archived_at')->orderBy('due_on')->get();
        $this->assertSame([['nj_st50', '2026-Q4', '2027-01-20'], ['fed_schedule_c', '2026', '2027-04-15'], ['nj_annual_report', '2027', '2027-10-31']],
            $rows->map(fn ($o) => [$o->rule_key, $o->period, $o->due_on])->all());
        $this->assertSame($manual, $rows->firstWhere('rule_key', 'nj_annual_report')->id, 'the hand-entered annual report was adopted, not duplicated');
        $this->assertSame(75.0, (float) $rows->firstWhere('rule_key', 'nj_annual_report')->fee);
        $this->assertSame($person, $rows->firstWhere('rule_key', 'fed_schedule_c')->responsible_person_id);
        $this->assertSame(['created' => 0, 'adopted' => 0, 'updated' => 0, 'retired' => 0], $this->send('POST', $this->wsUrl($ws, "family/entities/{$llc['id']}/filings/sync"))->assertOk()->json('data'), 'idempotent');

        // Packet and worksheet for the annual report: facts, checklist and what's missing.
        $p = $this->getJson($this->wsUrl($ws, "filings/{$manual}/packet"))->assertOk()->json('data');
        $this->assertSame('Example Ventures LLC', collect($p['facts'])->firstWhere(0, 'Legal name')[1]);
        $this->assertContains('Add the State entity ID on the entity; the form asks for it.', $p['warnings']);
        $this->assertNotEmpty($p['rule']['checklist']);
        $pdf = $this->get($this->wsUrl($ws, "print/filing/{$manual}"))->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        // Stops collecting sales tax: the open generated return is retired; filing the annual report a year on adds the next.
        $v = (int) DB::table('legal_entities')->where('id', $llc['id'])->value('edit_version');
        $this->send('PATCH', $this->wsUrl($ws, "r/legal_entities/{$llc['id']}"), ['collects_sales_tax' => false], ['If-Match' => (string) $v])->assertOk();
        $this->assertSame('na', DB::table('legal_obligations')->where('entity_id', $llc['id'])->where('rule_key', 'nj_st50')->value('status'));

        $this->at('2027-10-15 09:00:00');
        $o = DB::table('legal_obligations')->find($manual);
        $this->send('PATCH', $this->wsUrl($ws, "r/legal_obligations/{$manual}"), ['status' => 'filed', 'filed_on' => '2027-10-15', 'confirmation' => 'EX-778', 'amount_paid' => '75'],
            ['If-Match' => (string) $o->edit_version])->assertOk();
        $this->assertSame('2028-10-31', DB::table('legal_obligations')->where('entity_id', $llc['id'])->where('rule_key', 'nj_annual_report')->where('period', '2028')->value('due_on'));
    }

    public function test_partnership_fee_and_rules_follow_the_classification(): void
    {
        $e = (object) ['kind' => 'llc', 'tax_classification' => 'partnership', 'jurisdiction' => 'NJ', 'foreign_states' => json_encode(['DE']), 'has_employees' => false,
            'pays_contractors' => true, 'collects_sales_tax' => false, 'sales_tax_frequency' => null];
        $owners = [(object) ['owner_type' => 'person'], (object) ['owner_type' => 'person'], (object) ['owner_type' => 'person']];
        $applies = fn (string $k) => FilingRules::applies(FilingRules::get($k), $e, $owners)[0];
        $this->assertTrue($applies('fed_1065'));
        $this->assertTrue($applies('nj_1065'));
        $this->assertTrue($applies('de_llc_tax'), 'registered in Delaware as a foreign LLC');
        $this->assertTrue($applies('fed_1099_nec'));
        $this->assertFalse($applies('fed_schedule_c'));
        $this->assertFalse($applies('fed_941'));
    }
}

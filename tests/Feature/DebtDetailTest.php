<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Debt detail: amortization rebuilt from today's balance, interest per year from the schedule, 1098 reconciliation. */
class DebtDetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_drives_interest_and_detail_view_reconciles_to_the_1098(): void
    {
        $y = (int) now()->format('Y');
        $this->travelTo(Carbon::create($y, 7, 15));
        $u = $this->makeUser('owner');
        [$ws, , $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        // 30-year 6% loan of 200,000 first due Feb 1 two years ago: 1,199.10 P&I plus escrow; 30 payments made by mid-July.
        $bal = 200000.0;
        for ($n = 0; $n < 30; $n++) {
            $bal = round($bal - (1199.10 - round($bal * 0.005, 2)), 2);
        }
        $loan = $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Example Home Loan', 'kind' => 'mortgage',
            'current_balance' => number_format($bal, 2, '.', ''), 'balance_as_of' => "{$y}-07-15", 'interest_rate' => '0.06', 'payment_amount' => '1599.10', 'escrow_amount' => '400',
            'origination_on' => ($y - 2).'-01-05', 'original_principal' => '200000', 'deductible_interest_kind' => 'qualified_residence'])->assertCreated()->json('data.id');

        $d = $this->getJson($this->wsUrl($ws, "debts/{$loan}"))->assertOk()->json('data');
        $s = $d['schedule'];
        $this->assertSame(['1199.10', '400.00', '1599.10', 'entered'], [$s['payment'], $s['escrow'], $s['total_payment'], $s['payment_source']]);
        $this->assertSame(($y - 2).'-02-01', $s['history_from']);
        $this->assertEqualsWithDelta(200000, (float) $s['opening_balance'], 1, 'rebuilt back to the original principal');
        $this->assertSame("{$y}-08-01", $s['next']['due']);
        $this->assertSame(['history', 'projected'], array_values(array_unique(array_column($s['rows'], 'kind'))));
        $this->assertContains(substr((string) $s['remaining']['payoff_date'], 0, 4), [(string) ($y + 27), (string) ($y + 28)]);
        $this->assertSame(round((float) $s['balance'] * 0.005, 2), (float) $s['next']['interest']);
        $year = collect($s['years'])->firstWhere('year', $y);
        $this->assertSame('mixed', $year['kind']);

        $i = collect($d['interest'])->firstWhere('year', $y);
        $this->assertSame(['schedule', 'schedule', "{$y}-07-01"], [$i['method'], $i['ytd_source'], $i['ytd_as_of']]);
        $this->assertSame($year['interest'], $i['projected']);
        $this->assertGreaterThan((float) $i['ytd'], (float) $i['projected']);
        $this->assertGreaterThan($bal * 0.06, (float) $i['projected'], 'interest on the higher January balance, not today\'s balance × rate');
        $prior = collect($d['interest'])->firstWhere('year', $y - 1);
        $this->assertSame('schedule', $prior['method']);

        $with = $this->getJson($this->wsUrl($ws, "debts/{$loan}?extra_monthly=300"))->assertOk()->json('data.schedule.with_extra');
        $this->assertGreaterThan(60, $with['months_saved']);
        $this->assertGreaterThan(50000, (float) $with['interest_saved']);

        $f = $this->send('POST', $this->wsUrl($ws, 'r/tax_documents'), ['scope_id' => $joint->id, 'tax_year' => $y - 1, 'form' => '1098', 'payer' => 'Example Servicing',
            'boxes' => ['box1' => '11900.00', 'box2' => '197600.00', 'liability_id' => $loan]])->assertCreated()->json('data.id');
        $this->send('POST', $this->wsUrl($ws, "tax/documents/{$f}/approve"))->assertOk();
        $d = $this->getJson($this->wsUrl($ws, "debts/{$loan}"))->assertOk()->json('data');
        $r = $d['forms_1098'][0];
        $this->assertSame([$y - 1, '11900.00'], [$r['year'], $r['interest']]);
        $this->assertSame(collect($s['years'])->firstWhere('year', $y - 1)['interest'], $r['schedule_interest']);
        $this->assertSame(['actual', '11900.00'], [collect($d['interest'])->firstWhere('year', $y - 1)['method'], collect($d['interest'])->firstWhere('year', $y - 1)['projected']]);

        $other = $this->makeUser('outsider');
        $this->makeWorkspace($other);
        $this->assertContains($this->signIn($other)->getJson($this->wsUrl($ws, "debts/{$loan}"))->status(), [403, 404]);
    }
}

<?php

namespace Tests\Feature;

use App\Services\ActionItemService;
use App\Services\LoanPayments;
use App\Services\UpcomingService;
use App\Support\AccessContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Loan payments in bank transactions are matched to debts, recorded, and set the usual payment day. */
class LoanPaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bank_loan_payments_match_debts_and_learn_the_payment_day(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $checking = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Checking', 'kind' => 'checking'])->json('data.id');
        $boat = $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Example Boat Loan', 'kind' => 'boat', 'lender' => 'Bank OZL',
            'current_balance' => '40000', 'payment_amount' => '880', 'payment_frequency' => 'monthly'])->assertCreated()->json('data.id');
        $home = $this->send('POST', $this->wsUrl($ws, 'r/liabilities'), ['scope_id' => $joint->id, 'name' => 'Example Mortgage', 'kind' => 'mortgage', 'lender' => 'Old Servicer',
            'current_balance' => '300000', 'payment_amount' => '2500.00', 'payment_frequency' => 'monthly'])->assertCreated()->json('data.id');
        $tx = function (string $on, string $amt, string $merchant, string $cat) use ($ws, $joint, $checking) {
            DB::table('transactions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'account_id' => $checking, 'posted_on' => $on,
                'amount' => $amt, 'currency' => 'USD', 'kind' => 'spend', 'description' => $merchant, 'merchant' => $merchant, 'category' => $cat, 'external_id' => 'test:'.Str::random(8),
                'fingerprint' => Str::random(32), 'source' => 'test', 'value_state' => 'actual', 'edit_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        };
        $d = fn (int $monthsAgo, int $day) => now()->subMonthsNoOverflow($monthsAgo)->day($day)->toDateString();
        foreach ([[1, 6], [2, 2], [3, 6]] as [$ago, $day]) {
            $tx($d($ago, $day), '-831.52', 'Bank of Ozarks', 'Loan Repayment');
            $tx($d($ago, 16), '-2500.00', 'New Servicer Mortgage', 'Mortgage');
            $tx($d($ago, 7), '-558.85', 'Example Credit Union', 'Loan Repayment');
            $tx($d($ago, 9), '-42.00', 'Bank of Ozarks Cafe', 'Restaurants');
        }
        $tx($d(1, 8), '-831.52', 'Bank of Ozarks', 'Loan Repayment');
        $stmt = $this->send('POST', $this->wsUrl($ws, 'r/liability_payments'), ['scope_id' => $joint->id, 'liability_id' => $home, 'paid_on' => $d(1, 15), 'total' => '2500.00', 'interest' => '1200.00'])
            ->assertCreated()->json('data.id');

        $ctx = new AccessContext($u, $ws, $m);
        $stats = DB::transaction(fn () => (new LoanPayments($ctx))->sync());
        $this->assertSame([5, 2], [$stats['payments_created'], $stats['debts_matched']]);
        $this->assertSame(3, DB::table('liability_payments')->where('liability_id', $home)->count());
        $this->assertNotNull(DB::table('liability_payments')->where('id', $stmt)->value('source_ref'), 'statement payment linked to its bank transaction');
        $this->assertSame(['Bank of Ozarks', 6], [DB::table('liabilities')->where('id', $boat)->value('payee'), (int) DB::table('liabilities')->where('id', $boat)->value('payment_day')]);
        $this->assertSame(['New Servicer Mortgage', 16], [DB::table('liabilities')->where('id', $home)->value('payee'), (int) DB::table('liabilities')->where('id', $home)->value('payment_day')], 'servicer change matched by amount');
        $this->assertSame(['Example Credit Union'], array_column($stats['unmatched'], 'payee'));
        $this->assertSame(0, (new LoanPayments($ctx))->sync()['payments_created'], 'idempotent');

        $items = (new ActionItemService($ctx))->items();
        $keys = array_column($items, 'key');
        $this->assertNotContains("payment_date:{$boat}", $keys, 'learned day replaces the missing-date item');
        $this->assertContains('Add the loan paid to Example Credit Union', array_column($items, 'title'));

        $up = collect((new UpcomingService($ctx))->items(60, now()->startOfMonth()->addDays(2)))->where('kind', 'payment')->keyBy('title');
        $this->assertSame('831.52', $up['Example Boat Loan payment']['amount']);
        $this->assertStringContainsString('usually paid around the 6th', $up['Example Boat Loan payment']['detail']);

        $track = collect((new \App\Services\LoanTracker($ctx))->debts())->keyBy('name');
        $boatMonths = collect($track['Example Boat Loan']['months'])->keyBy('month');
        $this->assertSame('paid', $boatMonths[now()->subMonthsNoOverflow(2)->format('Y-m')]['state']);
        $this->assertSame(['paid', '831.52'], [$boatMonths[now()->subMonthNoOverflow()->format('Y-m')]['state'], $boatMonths[now()->subMonthNoOverflow()->format('Y-m')]['paid']], 'a re-posted copy is not double counted');
        $this->assertSame('no_data', $boatMonths[now()->subMonthsNoOverflow(5)->format('Y-m')]['state']);
        $this->assertSame('2500.00', $track['Example Mortgage']['expected']);
    }

    public function test_bank_property_tax_payments_settle_installments_and_report_status(): void
    {
        $u = $this->makeUser('owner');
        [$ws, $m, $joint] = $this->makeWorkspace($u);
        $this->signIn($u);
        $ctx = new AccessContext($u, $ws, $m);
        $checking = $this->send('POST', $this->wsUrl($ws, 'r/accounts'), ['scope_id' => $joint->id, 'name' => 'Example Checking', 'kind' => 'checking'])->json('data.id');
        $prop = $this->send('POST', $this->wsUrl($ws, 'r/properties'), ['scope_id' => $joint->id, 'name' => '1 Example Lane', 'kind' => 'primary', 'status' => 'owned'])->assertCreated()->json('data.id');
        DB::table('properties')->where('id', $prop)->update(['municipality' => 'Example Hills Twp']);
        $inst = function (int $q, string $due, string $amt, string $status = 'billed') use ($ws, $joint, $prop) {
            $id = (string) Str::ulid();
            DB::table('property_tax_installments')->insert(['id' => $id, 'workspace_id' => $ws->id, 'scope_id' => $joint->id, 'property_id' => $prop, 'tax_year' => (int) substr($due, 0, 4),
                'quarter' => $q, 'due_on' => $due, 'amount' => $amt, 'status' => $status, 'source' => 'tax_portal', 'edit_version' => 1, 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        };
        $due = now()->subDays(40)->toDateString();
        $late = $inst(4, $due, '3000.00');
        $next = $inst(1, now()->addDays(60)->toDateString(), '3100.00');
        $tx = fn (string $on, string $amt, string $merchant, string $cat) => DB::table('transactions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'scope_id' => $joint->id,
            'account_id' => $checking, 'posted_on' => $on, 'amount' => $amt, 'currency' => 'USD', 'kind' => 'spend', 'description' => $merchant, 'merchant' => $merchant, 'category' => $cat,
            'external_id' => 'test:'.Str::random(8), 'fingerprint' => Str::random(32), 'source' => 'test', 'value_state' => 'actual', 'edit_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $tx(now()->subDays(10)->toDateString(), '-3030.50', 'Example Hills', 'Taxes');
        $tx(now()->subDays(9)->toDateString(), '-45.00', 'Example Hills Pizza', 'Restaurants');
        $tx(now()->subDays(8)->toDateString(), '-3000.00', 'Example Hills Recreation', 'Taxes');

        $stats = DB::transaction(fn () => (new \App\Services\RealEstate\PropertyTaxPayments($ctx))->sync());
        $this->assertSame([1, 1], [$stats['tax_payments_matched'], $stats['tax_installments_paid']]);
        $row = DB::table('property_tax_installments')->find($late);
        $this->assertSame(['paid', '3030.50'], [$row->status, \App\Support\Dec::round((string) $row->bank_amount, 2)]);
        $this->assertNotNull($row->expense_id, 'a property tax expense is posted');
        $this->assertSame(0, DB::transaction(fn () => (new \App\Services\RealEstate\PropertyTaxPayments($ctx))->sync())['tax_payments_matched'], 'idempotent');

        $s = $this->send('GET', $this->wsUrl($ws, "properties/{$prop}/tax-payments"))->assertOk()->json('data');
        $byId = collect($s['installments'])->keyBy('id');
        $this->assertSame(['paid', '30.50'], [$byId[$late]['state'], $byId[$late]['bank']['interest']]);
        $this->assertSame('upcoming', $byId[$next]['state']);
        $this->assertNull($s['escrow']);
    }
}

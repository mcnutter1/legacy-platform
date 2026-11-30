<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Monthly payment tracking per debt: each recorded payment (bank-matched, statement or manual) is assigned to the
 * nearest due date, so a month shows paid, partial, due, late or missed, and the next payment is projected.
 */
final class LoanTracker
{
    public function __construct(private readonly AccessContext $ctx) {}

    public function debts(?string $liabilityId = null, int $back = 5, int $ahead = 2, ?Carbon $today = null): array
    {
        if (! $this->ctx->canAny('debt')) {
            return [];
        }
        $today ??= now()->startOfDay();
        $q = $this->ctx->constrain(DB::table('liabilities'), 'debt')->whereNull('archived_at')->where('status', 'active')
            ->where(fn ($q) => $q->where('payment_frequency', 'monthly')->orWhereNull('payment_frequency'))
            ->where(fn ($q) => $q->whereNotNull('payment_amount')->orWhereNotNull('payment_day'));
        if ($liabilityId) {
            $q->where('id', $liabilityId);
        }
        $out = [];
        foreach ($q->orderBy('name')->get() as $l) {
            $assumed = ! $l->payment_day && ! $l->first_payment_on;
            $day = $l->payment_day ? (int) $l->payment_day : ($assumed ? 1 : (int) substr((string) $l->first_payment_on, 8, 2));
            $start = $today->copy()->startOfMonth()->subMonthsNoOverflow($back);
            $dues = [];
            for ($m = $start->copy()->subMonthNoOverflow(); $m->lte($today->copy()->startOfMonth()->addMonthsNoOverflow($ahead + 1)); $m->addMonthNoOverflow()) {
                $dues[] = $m->copy()->day(min($day, $m->daysInMonth));
            }
            $pays = DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')
                ->where('paid_on', '>=', $dues[0]->toDateString())->orderBy('paid_on')->get(['paid_on', 'total', 'source']);
            $cycles = array_fill(0, count($dues), []);
            foreach ($pays as $p) {
                $on = Carbon::parse($p->paid_on);
                $i = collect($dues)->keys()->sortBy(fn ($k) => abs($dues[$k]->diffInDays($on, false)))->first();
                $cycles[$i][] = ['paid_on' => substr((string) $p->paid_on, 0, 10), 'amount' => Dec::round(Dec::norm($p->total), 2), 'source' => $p->source];
            }
            $first = DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')->min('paid_on');
            $totals = collect($cycles)->map(fn ($c) => array_reduce($c, fn ($s, $p) => Dec::add($s, $p['amount']), '0'))->filter(fn ($t) => Dec::cmp($t, '0') > 0)->values();
            // What actually gets paid each month (escrow and extra installments included) beats the scheduled amount.
            $expected = $totals->count() ? $totals->sort(fn ($a, $b) => Dec::cmp($a, $b))->values()[intdiv($totals->count(), 2)]
                : Dec::add(Dec::norm($l->payment_amount ?? '0'), Dec::norm($l->escrow_amount ?? '0'));
            $months = [];
            foreach ($dues as $i => $due) {
                if ($i === 0) {
                    continue;
                }
                $paid = array_reduce($cycles[$i], fn ($s, $p) => Dec::add($s, $p['amount']), '0');
                $late = (int) $due->diffInDays($today, false);
                $state = match (true) {
                    Dec::cmp($expected, '0') > 0 && Dec::cmp($paid, Dec::mul($expected, '0.9')) >= 0 => 'paid',
                    Dec::cmp($paid, '0') > 0 => 'partial',
                    $late < 0 => 'upcoming',
                    ! $first || $due->toDateString() < Carbon::parse($first)->subDays(20)->toDateString() => 'no_data',
                    $late <= 5 => 'due',
                    $late <= 15 => 'late',
                    default => 'missed',
                };
                $months[] = ['month' => $due->format('Y-m'), 'due_on' => $due->toDateString(), 'expected' => Dec::round($expected, 2), 'paid' => Dec::round($paid, 2),
                    'payments' => $cycles[$i], 'state' => $state];
            }
            $next = collect($months)->first(fn ($m) => in_array($m['state'], ['due', 'late', 'missed', 'partial', 'upcoming'], true) && $m['due_on'] >= $today->copy()->subDays(31)->toDateString());
            $last = $pays->last();
            $out[] = ['id' => $l->id, 'name' => $l->name, 'kind' => $l->kind, 'lender' => $l->lender, 'payee' => $l->payee, 'payment_day' => $day, 'day_source' => $l->payment_day ? 'bank' : ($assumed ? 'assumed' : 'schedule'),
                'expected' => Dec::round($expected, 2), 'bank_linked' => $pays->contains('source', 'bank_transaction') || DB::table('liability_payments')->where('liability_id', $l->id)->where('source', 'bank_transaction')->exists(),
                'last_paid' => $last ? ['paid_on' => substr((string) $last->paid_on, 0, 10), 'amount' => Dec::round(Dec::norm($last->total), 2)] : null,
                'next' => $next, 'months' => $months];
        }

        return $out;
    }
}

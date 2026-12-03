<?php

namespace App\Services;

use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Month-by-month schedule for a debt. History is rebuilt backward from the current balance: a month with a recorded
 * payment that has its principal/interest split (from a statement, a lender's transaction export or a reconstruction)
 * uses that split; other months assume the scheduled payment was made (no prepayments). History starts at the first
 * payment date when one is set. The projection runs forward to payoff. Interest per month = balance × rate ÷ 12,
 * rounded to cents, applied before principal.
 */
final class DebtSchedule
{
    private const MAX_HISTORY = 480;

    private const MAX_FUTURE = 600;

    /**
     * @return array{amortizing: bool, payment: ?string, payment_source: ?string, escrow: string, rate: string, as_of: string,
     *   rows: list<array{due: string, payment: string, interest: string, principal: string, extra: string, balance: string, kind: string}>,
     *   opening_balance: string, payoff_date: ?string, note: ?string}|null
     */
    public static function build(object $l, string $extra = '0', ?string $historyFrom = null): ?array
    {
        if ($l->current_balance === null || $l->interest_rate === null) {
            return null;
        }
        $bal = Dec::round(Dec::abs(Dec::norm($l->current_balance)), 2);
        $rate = Dec::norm($l->interest_rate, 8);
        $r = Dec::div($rate, '12', 12);
        $asOf = substr((string) ($l->balance_as_of ?: now()->toDateString()), 0, 10);
        $day = $l->first_payment_on ? (int) substr((string) $l->first_payment_on, 8, 2) : 1;
        $escrow = Dec::norm((string) ($l->escrow_amount ?? '0'));
        [$pi, $source] = self::payment($l, $bal, $r, $asOf, $day, $escrow);
        $monthInterest = Dec::round(Dec::mul($bal, $r), 2);
        $amortizing = $pi !== null && Dec::cmp($pi, $monthInterest) > 0;
        $origination = $l->origination_on ? substr((string) $l->origination_on, 0, 10) : null;
        $from = $origination ?? ((int) substr($asOf, 0, 4) - 1).'-01-01';
        if ($historyFrom !== null && $historyFrom < $from && ($origination === null || $historyFrom >= $origination)) {
            $from = $historyFrom;
        }
        $last = self::due((int) substr($asOf, 0, 4), (int) substr($asOf, 5, 2), $day);
        if ($last > $asOf) {
            $last = self::shift($last, -1, $day);
        }

        $history = [];
        $b = $bal;
        $original = $l->original_principal !== null ? Dec::norm($l->original_principal) : null;
        $firstDue = $l->first_payment_on ? substr((string) $l->first_payment_on, 0, 10) : null;
        $recorded = self::recorded($l, $asOf, $day);
        for ($due = $last, $n = 0; $due >= $from && $n < self::MAX_HISTORY && ($origination === null || $due > $origination) && ($firstDue === null || $due >= $firstDue); $due = self::shift($due, -1, $day), $n++) {
            if (isset($recorded[$due])) {
                $rec = $recorded[$due];
                $history[] = ['due' => $due, 'payment' => $rec['total'], 'interest' => $rec['interest'], 'principal' => $rec['principal'], 'extra' => '0.00',
                    'balance' => Dec::round($b, 2), 'kind' => 'history', 'recorded' => true];
                $b = Dec::add($b, $rec['principal']);

                continue;
            }
            if ($amortizing) {
                $interest = Dec::round(Dec::mul(Dec::div(Dec::add($b, $pi), Dec::add('1', $r), 12), $r), 2);
                $principal = Dec::sub($pi, $interest);
                $before = Dec::add($b, $principal);
                if ($original !== null && Dec::cmp($before, Dec::add($original, '1')) > 0) {
                    break;
                }
            } else {
                $interest = $monthInterest;
                $principal = '0';
                $before = $b;
            }
            $history[] = ['due' => $due, 'payment' => Dec::round(Dec::add($interest, $principal), 2), 'interest' => $interest, 'principal' => Dec::round($principal, 2),
                'extra' => '0.00', 'balance' => Dec::round($b, 2), 'kind' => 'history'];
            $b = $before;
        }
        $rows = array_reverse($history);
        $opening = Dec::round($b, 2);

        $maturity = $l->maturity_on ? substr((string) $l->maturity_on, 0, 10) : null;
        $b = $bal;
        $due = self::shift($last, 1, $day);
        $horizon = $amortizing ? null : ((int) substr($asOf, 0, 4) + 1).'-12-31';
        for ($n = 0; Dec::cmp($b, '0') > 0 && $n < self::MAX_FUTURE && ($horizon === null || $due <= $horizon); $n++, $due = self::shift($due, 1, $day)) {
            $interest = Dec::round(Dec::mul($b, $r), 2);
            $principal = $amortizing ? Dec::sub($pi, $interest) : '0';
            if (Dec::cmp($principal, $b) > 0) {
                $principal = $b;
            }
            $add = Dec::sub($b, $principal);
            $add = Dec::cmp($extra, $add) < 0 ? Dec::norm($extra) : $add;
            if ($maturity !== null && $due >= $maturity) {
                $principal = Dec::sub($b, $add);
            }
            $b = Dec::sub(Dec::sub($b, $principal), $add);
            $rows[] = ['due' => $due, 'payment' => Dec::round(Dec::add($interest, $principal, $add), 2), 'interest' => $interest, 'principal' => Dec::round($principal, 2),
                'extra' => Dec::round($add, 2), 'balance' => Dec::round($b, 2), 'kind' => 'projected'];
        }

        return ['amortizing' => $amortizing, 'payment' => $pi, 'payment_source' => $source, 'escrow' => Dec::round($escrow, 2), 'rate' => $rate, 'as_of' => $asOf,
            'opening_balance' => $opening,
            'rows' => $rows, 'payoff_date' => $amortizing && Dec::cmp($b, '0') <= 0 && $rows ? end($rows)['due'] : null,
            'note' => match (true) {
                $pi === null => 'No payment amount or term is recorded, so interest is shown on the current balance and the payoff cannot be projected.',
                ! $amortizing => 'The payment does not cover the monthly interest, so the balance does not go down at this payment.',
                default => null,
            }];
    }

    /**
     * Recorded payments with a principal/interest split, keyed by the scheduled due date nearest each payment
     * (several payments against one due date are added together).
     *
     * @return array<string, array{total: string, principal: string, interest: string}>
     */
    private static function recorded(object $l, string $asOf, int $day): array
    {
        if (empty($l->id)) {
            return [];
        }
        $out = [];
        foreach (DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')->whereNotNull('principal')->where('paid_on', '<=', $asOf)
            ->orderBy('paid_on')->get(['paid_on', 'total', 'principal', 'interest']) as $p) {
            $on = substr((string) $p->paid_on, 0, 10);
            $mid = self::due((int) substr($on, 0, 4), (int) substr($on, 5, 2), $day);
            $due = collect([self::shift($mid, -1, $day), $mid, self::shift($mid, 1, $day)])
                ->sortBy(fn ($d) => abs(strtotime($d) - strtotime($on)))->first();
            $prev = $out[$due] ?? ['total' => '0', 'principal' => '0', 'interest' => '0'];
            $out[$due] = ['total' => Dec::round(Dec::add($prev['total'], Dec::norm((string) $p->total)), 2),
                'principal' => Dec::round(Dec::add($prev['principal'], Dec::norm((string) $p->principal)), 2),
                'interest' => Dec::round(Dec::add($prev['interest'], Dec::norm((string) ($p->interest ?? '0'))), 2)];
        }

        return $out;
    }

    /** Interest in rows due within a year, optionally only after / through a date. */
    public static function interestIn(array $s, int $year, ?string $after = null, ?string $through = null): string
    {
        $sum = '0';
        foreach ($s['rows'] as $row) {
            if (str_starts_with($row['due'], (string) $year) && ($after === null || $row['due'] > $after) && ($through === null || $row['due'] <= $through)) {
                $sum = Dec::add($sum, $row['interest']);
            }
        }

        return $sum;
    }

    /** Whether the schedule has every payment due in the year (or the loan began or ends within it). */
    public static function covers(array $s, int $year, object $l): bool
    {
        $first = $s['rows'][0]['due'] ?? null;
        $origination = $l->origination_on ? (int) substr((string) $l->origination_on, 0, 4) : null;

        return $first !== null && ($first <= "{$year}-01-31" || ($origination !== null && $origination >= $year))
            && (end($s['rows'])['due'] >= "{$year}-12-01" || $s['payoff_date'] !== null);
    }

    /** Monthly principal & interest: the entered payment less escrow, else the level payment over the remaining term. */
    private static function payment(object $l, string $bal, string $r, string $asOf, int $day, string $escrow): array
    {
        if ($l->payment_frequency === 'interest_only') {
            return [Dec::round(Dec::mul($bal, $r), 2), 'interest_only'];
        }
        if ($l->payment_amount !== null && Dec::cmp(Dec::norm($l->payment_amount), '0') > 0 && $l->payment_frequency !== 'none') {
            $p = Dec::norm($l->payment_amount);
            $p = match ($l->payment_frequency) {
                'biweekly' => Dec::div(Dec::mul($p, '26'), '12'),
                'quarterly' => Dec::div($p, '3'),
                'annual' => Dec::div($p, '12'),
                default => $p,
            };
            if (Dec::cmp($escrow, '0') > 0 && Dec::cmp($escrow, $p) < 0) {
                $p = Dec::sub($p, $escrow);
            }

            return [Dec::round($p, 2), 'entered'];
        }
        $end = $l->maturity_on ? substr((string) $l->maturity_on, 0, 10) : null;
        $start = $l->first_payment_on ?: $l->origination_on;
        if (! $end && $l->term_months && $start) {
            $end = self::shift(substr((string) $start, 0, 10), (int) $l->term_months - ($l->first_payment_on ? 1 : 0), $day);
        }
        if (! $end || $end <= $asOf) {
            return [null, null];
        }
        $n = max(1, ((int) substr($end, 0, 4) - (int) substr($asOf, 0, 4)) * 12 + (int) substr($end, 5, 2) - (int) substr($asOf, 5, 2));
        $rf = (float) $r;
        $pmt = $rf > 0 ? (float) $bal * $rf / (1 - (1 + $rf) ** -$n) : (float) $bal / $n;

        return [Dec::norm(round($pmt, 2), 2), 'term'];
    }

    private static function due(int $y, int $m, int $day): string
    {
        return sprintf('%04d-%02d-%02d', $y, $m, min($day, (int) date('t', mktime(0, 0, 0, $m, 1, $y))));
    }

    private static function shift(string $date, int $months, int $day): string
    {
        $i = (int) substr($date, 0, 4) * 12 + (int) substr($date, 5, 2) - 1 + $months;

        return self::due(intdiv($i, 12), $i % 12 + 1, $day);
    }
}

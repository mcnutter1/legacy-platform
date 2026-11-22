<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Interest paid on a debt in a year, and the full-year amount the tax forecast uses.
 * Year-to-date comes from recorded payments or the statement's "interest paid this year", whichever is more recent;
 * the rest of the year comes from the amortization schedule (DebtSchedule) when a payment is known, otherwise
 * balance × rate (or the year-to-date pace when no rate is known).
 */
final class DebtInterest
{
    /** @return array{ytd: string, ytd_as_of: ?string, ytd_source: string, projected: string, method: string, note: ?string} */
    public static function forYear(object $l, int $year, ?AccessContext $ctx = null): array
    {
        if ($f1098 = self::form1098($l, $year, $ctx)) {
            $amt = Dec::round(Dec::norm((string) ($f1098['box1'] ?? '0')), 2);

            return ['ytd' => $amt, 'ytd_as_of' => "{$year}-12-31", 'ytd_source' => 'form_1098', 'projected' => $amt, 'method' => 'actual', 'note' => null];
        }
        $pays = DB::table('liability_payments')->where('liability_id', $l->id)->whereNull('archived_at')->whereBetween('paid_on', ["{$year}-01-01", "{$year}-12-31"]);
        $paid = Dec::norm((string) ((clone $pays)->sum('interest') ?: '0'));
        $lastPaid = Dec::cmp($paid, '0') > 0 ? (clone $pays)->max('paid_on') : null;
        $stmtAsOf = $l->interest_ytd !== null && $l->interest_ytd_as_of && str_starts_with((string) $l->interest_ytd_as_of, (string) $year) ? (string) $l->interest_ytd_as_of : null;

        // A statement's year-to-date figure already includes earlier payments; only add payments recorded after it.
        [$ytd, $asOf, $source] = match (true) {
            $stmtAsOf !== null => [Dec::add(Dec::norm($l->interest_ytd), Dec::norm((string) ((clone $pays)->where('paid_on', '>', $stmtAsOf)->sum('interest') ?: '0'))),
                max($stmtAsOf, (string) ($lastPaid ?? $stmtAsOf)), 'statement'],
            $lastPaid !== null => [$paid, (string) $lastPaid, 'payments'],
            default => ['0', null, 'none'],
        };
        $current = (int) now()->format('Y');
        $hasRate = $l->interest_rate !== null && $l->current_balance !== null && Dec::cmp(Dec::norm($l->interest_rate), '0') > 0;
        $annual = $hasRate ? Dec::mul(Dec::abs(Dec::norm($l->current_balance)), Dec::norm($l->interest_rate, 8)) : null;
        $out = function (string $projected, string $method, ?string $note = null) use (&$ytd, &$asOf, &$source) {
            return ['ytd' => Dec::round($ytd, 2), 'ytd_as_of' => $asOf, 'ytd_source' => $source, 'projected' => Dec::round($projected, 2), 'method' => $method, 'note' => $note];
        };
        $s = $hasRate ? DebtSchedule::build($l, '0', "{$year}-01-01") : null;
        $s = $s && $s['amortizing'] && DebtSchedule::covers($s, $year, $l) ? $s : null;

        if ($year < $current && $source === 'none' && $s) {
            [$ytd, $asOf, $source] = [DebtSchedule::interestIn($s, $year), "{$year}-12-31", 'schedule'];

            return $out($ytd, 'schedule', "{$year} interest estimated from the amortization schedule (no prepayments); enter the Form 1098 amount.");
        }
        if ($year < $current) {
            return $out($ytd, $source === 'none' ? 'none' : 'actual', $source === 'none' ? "No {$year} interest recorded; enter the Form 1098 amount." : null);
        }
        if ($s && $source === 'none') {
            $today = now()->toDateString();
            $last = collect($s['rows'])->last(fn ($r) => str_starts_with($r['due'], (string) $year) && $r['due'] <= $today);
            [$ytd, $asOf, $source] = [DebtSchedule::interestIn($s, $year, null, $today), $last['due'] ?? null, $last ? 'schedule' : 'none'];

            return $out(DebtSchedule::interestIn($s, $year), 'schedule', "{$year} interest from the amortization schedule (balance, rate and payment); a statement or the Form 1098 replaces it.");
        }
        if ($s) {
            return $out(Dec::add($ytd, DebtSchedule::interestIn($s, $year, $asOf)), 'ytd_plus_schedule', "Interest paid through {$asOf}, plus the remaining {$year} payments on the amortization schedule.");
        }
        if ($year > $current || $source === 'none') {
            return $annual !== null
                ? $out($annual, 'balance_rate', "{$year} interest estimated as balance × rate.")
                : $out('0', 'none', 'Enter the interest rate, or interest paid this year from a statement, to estimate deductible interest.');
        }
        $start = strtotime("{$year}-01-01");
        $daysInYear = (strtotime(($year + 1).'-01-01') - $start) / 86400;
        $elapsed = min($daysInYear, max(1, (strtotime($asOf) - $start) / 86400 + 1));
        $remainingShare = (string) round(($daysInYear - $elapsed) / $daysInYear, 6);
        if (Dec::cmp($remainingShare, '0') <= 0) {
            return $out($ytd, 'actual');
        }
        if ($annual !== null) {
            return $out(Dec::add($ytd, Dec::mul($annual, $remainingShare)), 'ytd_plus_rate', "Interest paid through {$asOf}, plus the rest of {$year} at balance × rate.");
        }

        return $out(Dec::div($ytd, (string) round($elapsed / $daysInYear, 6)), 'ytd_pace', "Interest paid through {$asOf}, continued at the same pace to year end.");
    }

    /** Boxes of an approved Form 1098 for the year that names this debt (boxes.liability_id). */
    private static function form1098(object $l, int $year, ?AccessContext $ctx): ?array
    {
        return self::forms1098($l, $ctx, $year)[$year] ?? null;
    }

    /** @return array<int, array> approved Forms 1098 naming this debt, by tax year */
    public static function forms1098(object $l, ?AccessContext $ctx, ?int $year = null): array
    {
        if (! $ctx || ! $ctx->canAny('tax')) {
            return [];
        }
        $out = [];
        foreach ($ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->where('form', '1098')->when($year, fn ($q) => $q->where('tax_year', $year))
            ->where('status', 'approved')->whereNull('archived_at')->orderBy('tax_year')->get(['tax_year', 'boxes']) as $d) {
            $b = json_decode((string) $d->boxes, true) ?: [];
            if (($b['liability_id'] ?? null) === $l->id) {
                $out[(int) $d->tax_year] = $b;
            }
        }

        return $out;
    }

    /** Where this debt's interest lands on the return, as the tax forecast treats it. */
    public static function treatment(object $l, ?object $collateral): string
    {
        if ($collateral && in_array($collateral->kind ?? null, ['rental_ltr', 'rental_str', 'mixed', 'second_home'], true)) {
            return 'schedule_e';
        }

        return match ($l->deductible_interest_kind) {
            'qualified_residence' => 'schedule_a',
            'rental' => 'schedule_e',
            'business', 'investment', 'student' => 'not_modeled',
            default => 'not_deductible',
        };
    }
}

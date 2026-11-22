<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Interest paid on a debt in a year, and the full-year amount the tax forecast uses.
 * Year-to-date comes from recorded payments or the statement's "interest paid this year", whichever is more recent;
 * the current year is completed at balance × rate (or the year-to-date pace when no rate is known).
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
        $out = fn (string $projected, string $method, ?string $note = null) => ['ytd' => Dec::round($ytd, 2), 'ytd_as_of' => $asOf, 'ytd_source' => $source,
            'projected' => Dec::round($projected, 2), 'method' => $method, 'note' => $note];

        if ($year < $current) {
            return $out($ytd, $source === 'none' ? 'none' : 'actual', $source === 'none' ? "No {$year} interest recorded; enter the Form 1098 amount." : null);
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
        if (! $ctx || ! $ctx->canAny('tax')) {
            return null;
        }
        foreach ($ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->where('form', '1098')->where('tax_year', $year)->where('status', 'approved')
            ->whereNull('archived_at')->get(['boxes']) as $d) {
            $b = json_decode((string) $d->boxes, true) ?: [];
            if (($b['liability_id'] ?? null) === $l->id) {
                return $b;
            }
        }

        return null;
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

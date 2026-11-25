<?php

namespace App\Services\Planning;

use App\Support\AccessContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Current pay for one person from employment records and paychecks: regular pay annualized from this year's
 * year-to-date (so one unusual check doesn't set the rate), bonus and RSU income actually paid this year, take-home,
 * and 401(k)/Roth 401(k) deferrals. Shared by Retirement, Forecasting and the plan engine input.
 */
final class PayProfile
{
    private const PERIODS = ['weekly' => 52, 'biweekly' => 26, 'semimonthly' => 24, 'monthly' => 12, 'annual' => 1];

    /** IRC §402(g) elective deferral limit and catch-ups (IRS Notice 2025-67 for 2026). */
    private const DEFERRAL_LIMIT = 24500, CATCH_UP_50 = 8000, CATCH_UP_60_63 = 11250;

    private array $cache = [];

    public function __construct(private readonly AccessContext $ctx) {}

    /**
     * @return array{base: float, bonus: float, equity: float, gross: float, take_home: float, pretax_401k: float, roth_401k: float,
     *   employer_match: float, frequency: string|null, as_of: string|null, employers: list<string>, basis: list<string>}
     */
    public function for(string $personId): array
    {
        return $this->cache[$personId] ??= $this->build($personId);
    }

    private function build(string $personId): array
    {
        $out = ['base' => 0.0, 'bonus' => 0.0, 'equity' => 0.0, 'gross' => 0.0, 'take_home' => 0.0, 'pretax_401k' => 0.0, 'roth_401k' => 0.0, 'employer_match' => 0.0,
            'frequency' => null, 'as_of' => null, 'employers' => [], 'basis' => []];
        if (! $this->ctx->canAny('compensation')) {
            return $out;
        }
        $today = now()->toDateString();
        $emps = $this->ctx->constrain(DB::table('employments'), 'compensation', 'read')->where('person_id', $personId)->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('end_on')->orWhere('end_on', '>=', $today))->where(fn ($q) => $q->whereNull('start_on')->orWhere('start_on', '<=', $today))->get();
        $snaps = $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('person_id', $personId)->where('status', 'approved')
            ->whereNull('archived_at')->when($emps->isNotEmpty(), fn ($q) => $q->whereIn('employment_id', $emps->pluck('id')->all()))
            ->orderByDesc('pay_date')->limit(12)->get();
        $out['employers'] = $emps->pluck('employer_name')->filter()->values()->all();
        $latest = $snaps->first();
        $freq = $this->frequency($latest, $emps->first()->pay_frequency ?? null);
        $periods = self::PERIODS[$freq] ?? 26;
        $out['frequency'] = $freq;
        $out['as_of'] = $latest?->pay_date;
        $explicit = (float) $emps->sum(fn ($e) => (float) ($e->base_salary ?? 0));
        $target = (float) $emps->sum(fn ($e) => (float) ($e->base_salary ?? 0) * (float) ($e->bonus_target_pct ?? 0));

        $ytd = $latest ? (json_decode((string) $latest->ytd, true) ?: []) : [];
        $cur = $latest ? (json_decode((string) $latest->current, true) ?: []) : [];
        $thisYear = $latest && substr((string) $latest->pay_date, 0, 4) === now()->format('Y') && (float) ($ytd['gross'] ?? 0) > 0;
        $end = $latest ? Carbon::parse($latest->period_end ?? $latest->pay_date) : null;
        $frac = $end ? max(0.02, min(1.0, $end->dayOfYear / ($end->isLeapYear() ? 366 : 365))) : 1.0;
        $money = fn (float $v) => '$'.number_format($v);

        if ($explicit > 0) {
            $out['base'] = $explicit;
            $out['basis'][] = 'base salary '.$money($explicit).' from the employment record';
        } elseif ($thisYear) {
            $regular = max(0.0, (float) $ytd['gross'] - (float) ($ytd['bonus'] ?? 0) - (float) ($ytd['rsu_income'] ?? 0));
            $out['base'] = round($regular / $frac, 2);
            $out['basis'][] = 'regular pay '.$money($out['base']).'/yr from '.$money($regular).' year to date through '.$end->format('M j').' ('.round($frac * 100).'% of the year)';
        } elseif ($snaps->isNotEmpty()) {
            $regular = $snaps->map(fn ($s) => max(0.0, (float) ($s->gross ?? 0) - (float) ((json_decode((string) $s->current, true) ?: [])['bonus'] ?? 0)))->sort()->values();
            $mid = intdiv($regular->count(), 2);
            $median = $regular->count() % 2 ? $regular[$mid] : ($regular[$mid - 1] + $regular[$mid]) / 2;
            $out['base'] = round($median * $periods, 2);
            $out['basis'][] = "regular pay from the median of {$regular->count()} paychecks × {$periods}";
        }
        if ($thisYear && (float) ($ytd['bonus'] ?? 0) > 0) {
            $out['bonus'] = (float) $ytd['bonus'];
            $out['basis'][] = 'bonus '.$money($out['bonus']).' paid this year';
        } elseif ($target > 0) {
            $out['bonus'] = $target;
            $out['basis'][] = 'target bonus '.$money($target);
        }
        if ($thisYear && (float) ($ytd['rsu_income'] ?? 0) > 0) {
            $out['equity'] = (float) $ytd['rsu_income'];
            $out['basis'][] = 'stock vesting '.$money($out['equity']).' this year';
        }
        $out['gross'] = round($out['base'] + $out['bonus'] + $out['equity'], 2);

        // Take-home: this year's gross projected to December at the regular rate, times the latest check's take-home share.
        if ($latest && (float) $latest->gross > 0 && $latest->net !== null) {
            $ratio = (float) $latest->net / (float) $latest->gross;
            if ($thisYear) {
                $remaining = max(0, (int) floor(($end->copy()->endOfYear()->getTimestamp() - $end->getTimestamp()) / (365 / $periods * 86400)));
                $annual = (float) $ytd['gross'] + $out['base'] / $periods * $remaining;
            } else {
                $annual = $out['base'] + $out['bonus'];
            }
            $out['take_home'] = round($annual * $ratio, 2);
            $out['basis'][] = 'take-home '.round($ratio * 100).'% of gross (latest paycheck)';
        } elseif ($out['base'] + $out['bonus'] > 0) {
            $out['take_home'] = round(($out['base'] + $out['bonus']) * 0.7, 2);
            $out['basis'][] = 'take-home estimated at 70% of gross';
        }

        // Deferrals: the larger of this year's pace and the latest check's rate (or the elected %), within the §402(g) limit.
        $pace = fn (string $k) => max($thisYear ? (float) ($ytd[$k] ?? 0) / $frac : 0.0, (float) ($cur[$k] ?? 0) * $periods);
        $pre = $pace('pretax_401k');
        $roth = $pace('roth_401k');
        $pct = (float) $emps->sum(fn ($e) => (float) ($e->retirement_deferral_pct ?? 0));
        if ($pre + $roth <= 0 && $pct > 0) {
            $pre = $out['base'] * $pct;
        }
        $bd = $this->ctx->constrain(DB::table('persons'), 'household', 'read')->where('id', $personId)->value('birth_date');
        $age = $bd ? (int) now()->year - (int) substr((string) $bd, 0, 4) : null;
        $limit = self::DEFERRAL_LIMIT + ($age !== null && $age >= 60 && $age <= 63 ? self::CATCH_UP_60_63 : ($age !== null && $age >= 50 ? self::CATCH_UP_50 : 0));
        if ($pre + $roth > $limit) {
            $scale = $limit / ($pre + $roth);
            [$pre, $roth] = [$pre * $scale, $roth * $scale];
        }
        $out['pretax_401k'] = round($pre, 2);
        $out['roth_401k'] = round($roth, 2);
        if ($pre + $roth > 0) {
            $out['basis'][] = '401(k) '.$money($pre + $roth).'/yr'.($thisYear && (float) ($ytd['pretax_401k'] ?? 0) + (float) ($ytd['roth_401k'] ?? 0) > 0
                ? ' at this year\'s pace ('.$money((float) ($ytd['pretax_401k'] ?? 0) + (float) ($ytd['roth_401k'] ?? 0)).' so far)' : '');
        }
        $match = (float) $emps->sum(fn ($e) => (float) ($e->employer_match_pct ?? 0) * ($explicit > 0 ? (float) ($e->base_salary ?? 0) : $out['base']));
        $out['employer_match'] = round($match, 2);

        return $out;
    }

    /** Pay frequency from the paycheck's period length, which is more reliable than the employment record. */
    private function frequency(?object $snap, ?string $fallback): ?string
    {
        if ($snap && $snap->period_start && $snap->period_end) {
            $days = (int) abs(Carbon::parse($snap->period_start)->diffInDays(Carbon::parse($snap->period_end))) + 1;
            return match (true) { $days <= 8 => 'weekly', $days <= 14 => 'biweekly', $days <= 16 => 'semimonthly', $days <= 31 => 'monthly', default => $fallback };
        }

        return $fallback;
    }
}

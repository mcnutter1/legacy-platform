<?php

namespace App\Services\RealEstate;

use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Rental depreciation by component: the building (property fields) and each depreciable asset (property_improvements).
 * Real property: straight line, mid-month (27.5 / 39 years). Personal property and land improvements: MACRS GDS,
 * half-year convention (IRS Pub. 946 Table A-1). Bonus and §179 come off the basis in the year placed in service.
 * "fixed" carries an amount from a prior return when the asset detail is not on file.
 */
final class Depreciation
{
    /** Pub. 946 Table A-1: 200% DB for 3–10 years, 150% DB for 15 and 20 years, half-year convention. */
    private const TABLE_A1 = [
        3 => [0.3333, 0.4445, 0.1481, 0.0741],
        5 => [0.20, 0.32, 0.192, 0.1152, 0.1152, 0.0576],
        7 => [0.1429, 0.2449, 0.1749, 0.1249, 0.0893, 0.0892, 0.0893, 0.0446],
        10 => [0.10, 0.18, 0.144, 0.1152, 0.0922, 0.0737, 0.0655, 0.0655, 0.0656, 0.0655, 0.0328],
        15 => [0.05, 0.095, 0.0855, 0.077, 0.0693, 0.0623, 0.059, 0.059, 0.0591, 0.059, 0.0591, 0.059, 0.0591, 0.059, 0.0591, 0.0295],
        20 => [0.0375, 0.07219, 0.06677, 0.06177, 0.05713, 0.05285, 0.04888, 0.04522, 0.04462, 0.04461, 0.04462, 0.04461, 0.04462, 0.04461, 0.04462,
            0.04461, 0.04462, 0.04461, 0.04462, 0.04461, 0.02231],
    ];

    /** Components with their amount for the year. @return array{total: string, components: list<array>, building_missing: bool} */
    public static function forYear(object $p, int $year): array
    {
        $out = [];
        $total = '0';
        foreach (self::components($p) as $c) {
            $row = self::compute($c, $year);
            $total = Dec::add($total, $row['amount']);
            $out[] = $c + $row;
        }

        return ['total' => Dec::round($total, 2), 'components' => $out, 'building_missing' => ! self::buildingBasis($p) && ! $out];
    }

    /** Year-by-year totals for a range. @return list<array{year: int, amount: string}> */
    public static function schedule(object $p, int $from, int $to): array
    {
        $rows = [];
        for ($y = $from; $y <= $to; $y++) {
            $rows[] = ['year' => $y, 'amount' => self::forYear($p, $y)['total']];
        }

        return $rows;
    }

    /** Building basis: entered building value (capped at FMV when converted from personal use). */
    public static function buildingBasis(object $p): ?string
    {
        if (! $p->placed_in_service_on || $p->building_value === null || ($p->depreciation_method ?? 'SL-MM') === 'none') {
            return null;
        }
        $basis = Dec::norm($p->building_value);
        if ($p->converted_to_rental_on && $p->fmv_at_conversion !== null && Dec::cmp(Dec::norm($p->fmv_at_conversion), $basis) < 0) {
            $basis = Dec::norm($p->fmv_at_conversion);
        }

        return $basis;
    }

    /** Land/building split suggested from the municipal assessment ratio, when the purchase price is known. */
    public static function suggestedSplit(object $p): ?array
    {
        if ($p->purchase_price === null || ! $p->assessed_total || Dec::cmp(Dec::norm($p->assessed_total), '0') <= 0 || $p->assessed_improvement === null) {
            return null;
        }
        $cost = Dec::add(Dec::norm($p->purchase_price), Dec::norm((string) ($p->closing_costs ?? '0')));
        $ratio = Dec::div(Dec::norm($p->assessed_improvement), Dec::norm($p->assessed_total), 8);
        $building = Dec::round(Dec::mul($cost, $ratio), 2);

        return ['cost' => Dec::round($cost, 2), 'building_ratio' => Dec::round($ratio, 4), 'building' => $building, 'land' => Dec::round(Dec::sub($cost, $building), 2)];
    }

    private static function components(object $p): array
    {
        $out = [];
        if ($b = self::buildingBasis($p)) {
            $out[] = ['id' => null, 'description' => 'Building', 'kind' => 'building', 'method' => 'SL-MM', 'recovery_years' => (float) ($p->recovery_years ?: 27.5),
                'placed_in_service_on' => (string) $p->placed_in_service_on, 'cost' => $b, 'bonus_pct' => null, 'section_179' => null,
                'prior_depreciation' => $p->prior_depreciation !== null ? Dec::norm($p->prior_depreciation) : null, 'annual_amount' => null, 'disposed_on' => null];
        }
        foreach (DB::table('property_improvements')->where('property_id', $p->id)->whereNull('archived_at')->where('depreciate', true)->orderBy('placed_in_service_on')->get() as $i) {
            $out[] = ['id' => $i->id, 'edit_version' => (int) $i->edit_version, 'project' => $i->project, 'description' => $i->description, 'kind' => $i->kind, 'method' => $i->method ?: 'SL-MM',
                'recovery_years' => (float) ($i->recovery_years ?: 27.5), 'placed_in_service_on' => (string) $i->placed_in_service_on, 'cost' => Dec::norm($i->cost),
                'bonus_pct' => $i->bonus_pct !== null ? Dec::norm($i->bonus_pct, 6) : null, 'section_179' => $i->section_179 !== null ? Dec::norm($i->section_179) : null,
                'prior_depreciation' => $i->prior_depreciation !== null ? Dec::norm($i->prior_depreciation) : null,
                'annual_amount' => $i->annual_amount !== null ? Dec::norm($i->annual_amount) : null, 'disposed_on' => $i->disposed_on ? (string) $i->disposed_on : null];
        }

        return $out;
    }

    /** One component in one year: amount (incl. bonus/§179 in the first year), accumulated through year end, remaining basis. */
    public static function compute(array $c, int $year): array
    {
        $pis = substr($c['placed_in_service_on'], 0, 10);
        $first = (int) substr($pis, 0, 4);
        $month = (int) substr($pis, 5, 2);
        $cost = $c['cost'];
        $s179 = $c['section_179'] ?? '0';
        $bonus = $c['bonus_pct'] !== null ? Dec::round(Dec::mul(Dec::sub($cost, $s179 ?: '0'), $c['bonus_pct']), 2) : '0';
        $basis = Dec::sub(Dec::sub($cost, $s179 ?: '0'), $bonus);
        $disposed = $c['disposed_on'] ? (int) substr($c['disposed_on'], 0, 4) : null;
        $amountFor = function (int $y) use ($c, $first, $month, $basis, $bonus, $s179, $disposed): string {
            if ($y < $first || ($disposed !== null && $y > $disposed)) {
                return '0';
            }
            if ($c['method'] === 'fixed') {
                return Dec::norm((string) ($c['annual_amount'] ?? '0'));
            }
            $extra = $y === $first ? Dec::add($bonus, $s179 ?: '0') : '0';
            $life = (float) $c['recovery_years'];
            if (in_array($c['method'], ['SL-MM', 'SL'], true) || $life >= 25) {
                $annual = (float) $basis / max(1.0, $life);
                $fraction = $y === $first ? ($c['method'] === 'SL-MM' ? (12 - $month + 0.5) / 12 : 0.5) : 1.0;
                if ($disposed === $y) {
                    $fraction = min($fraction, ((int) substr((string) $c['disposed_on'], 5, 2) - 0.5) / 12);
                }

                return Dec::add($extra, Dec::norm(round($annual * $fraction, 2)));
            }
            $table = self::TABLE_A1[(int) round($life)] ?? null;
            $rate = $table[$y - $first] ?? 0.0;
            if ($disposed === $y && $y !== $first) {
                $rate /= 2;
            }

            return Dec::add($extra, Dec::norm(round((float) $basis * $rate, 2)));
        };
        // Depreciation allowed before the tracked schedule (e.g. a different prior method) adds to history and uses up basis.
        $prior = $c['prior_depreciation'] !== null ? Dec::norm($c['prior_depreciation']) : '0';
        for ($y = $first; $y < $year; $y++) {
            $prior = Dec::add($prior, $amountFor($y));
        }
        $cap = $c['method'] === 'fixed' && Dec::cmp($cost, '0') <= 0 ? null : $cost;
        if ($cap !== null && Dec::cmp($prior, $cap) > 0) {
            $prior = $cap;
        }
        $amount = $amountFor($year);
        if ($cap !== null) {
            $left = Dec::sub($cap, $prior);
            $amount = Dec::cmp($left, '0') <= 0 ? '0' : (Dec::cmp($amount, $left) > 0 ? $left : $amount);
        }
        $accumulated = Dec::add($prior, $amount);

        return ['amount' => Dec::round($amount, 2), 'bonus' => $year === $first ? Dec::round($bonus, 2) : '0.00', 'accumulated' => Dec::round($accumulated, 2),
            'remaining' => $cap !== null ? Dec::round(Dec::sub($cap, $accumulated), 2) : null];
    }
}

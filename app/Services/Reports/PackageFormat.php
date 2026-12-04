<?php

namespace App\Services\Reports;

use App\Support\Dec;
use Carbon\Carbon;

/** Turns a package section's raw rows (as written to CSV) into labelled, formatted columns for the PDF. */
final class PackageFormat
{
    private const MONEY = '/(amount|value|premium|limit|deductible|balance|price|cost|gross|net|paid|income|tax|proceeds|rent|fee|payout|principal|equity|total|loss|claimed|covered|depreciation|payment|outstanding|salary|spending|withdrawals|liquid|worth|assets|liabilities|billed|loans|basis|pocket|fmv)/';

    private const PERCENT = '/(_pct|^probability_)/';

    private const ENUM = '/^(kind|status|type|category|stage|decision|purpose|method|frequency|role|tier|treatment|trade|priority|coverage|run|level|section|line|cause|valuation|value_method|beneficiary_type|title_form|capacity|funding|condition|pay_frequency|jurisdiction_kind)$/';

    private const LABELS = ['ltv_pct' => 'LTV', 'share_pct' => 'Share', 'rate_pct' => 'Rate', 'fmv' => 'FMV', 'vin_or_serial' => 'VIN / serial', 'living_area_sqft' => 'Sq ft',
        'probability_success' => 'Probability of success', 'probability_essential_covered' => 'Essentials covered', 'ownership_share' => 'Share', 'employee_cost_per_year' => 'Your cost / yr',
        'employer_cost_per_year' => 'Employer cost / yr', 'annual_premium' => 'Premium / yr', 'face_amount' => 'Face amount', 'days_left' => 'Days left', 'adjusted_basis' => 'Cost basis'];

    private const NAMES = ['primary' => 'Primary residence', 'rental_ltr' => 'Long-term rental', 'rental_str' => 'Short-term rental', 'mfj' => 'Married filing jointly',
        'w2' => 'W-2', 'hsa' => 'HSA', 'fsa' => 'FSA', 'espp' => 'ESPP', 'rsu' => 'RSU', 'iso' => 'ISO', 'nso' => 'NSO', 'llc' => 'LLC', 'acv' => 'ACV', 'ira' => 'IRA', 'roth_ira' => 'Roth IRA',
        '401k' => '401(k)', 'roth_401k' => 'Roth 401(k)', 'not_covered' => 'Not covered', 'SL-MM' => 'Straight line (mid-month)', 'jtwros' => 'Joint with survivorship'];

    /** @param list<array<string, mixed>> $rows @return array{columns: list<array{label: string, num: bool}>, cells: list<list<string>>} */
    public static function table(array $rows): array
    {
        if (! $rows) {
            return ['columns' => [], 'cells' => []];
        }
        $keys = array_keys(array_merge(...array_map(fn ($r) => array_fill_keys(array_keys($r), true), $rows)));
        // Drop columns that are empty in every row; they only add width.
        $keys = array_values(array_filter($keys, fn ($k) => array_filter(array_column($rows, $k), fn ($v) => $v !== null && $v !== '' && $v !== '—')));
        $num = [];
        foreach ($keys as $k) {
            $vals = array_filter(array_column($rows, $k), fn ($v) => $v !== null && $v !== '');
            $num[$k] = $vals && ! array_filter($vals, fn ($v) => ! is_numeric($v));
        }

        return [
            'columns' => array_map(fn ($k) => ['label' => self::label($k), 'num' => $num[$k]], $keys),
            'cells' => array_map(fn ($r) => array_map(fn ($k) => self::value($k, $r[$k] ?? null), $keys), $rows),
        ];
    }

    /** Landscape when any table is wide. */
    public static function landscape(array $sections): bool
    {
        foreach ($sections as $s) {
            if ($s['rows'] && count(self::table(array_slice($s['rows'], 0, 50))['columns']) > 8) {
                return true;
            }
        }

        return false;
    }

    public static function label(string $k): string
    {
        return self::LABELS[$k] ?? ucfirst(str_replace('_', ' ', $k));
    }

    public static function value(string $k, mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $s = (string) $v;
        if (is_numeric($s) && preg_match(self::PERCENT, $k)) {
            $n = str_starts_with($k, 'probability_') ? (float) $s * 100 : (float) $s;

            return rtrim(rtrim(number_format($n, 2), '0'), '.').'%';
        }
        if (is_numeric($s) && $k === 'ownership_share') {
            return rtrim(rtrim(number_format((float) $s * 100, 2), '0'), '.').'%';
        }
        if (is_numeric($s) && preg_match(self::MONEY, $k) && ! preg_match('/(year|count|items|_id$)/', $k)) {
            $d = Dec::round(Dec::norm($s), 2);

            return (str_starts_with($d, '-') ? '−$' : '$').number_format((float) ltrim($d, '-'), 2);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}([ T].*)?$/', $s)) {
            try {
                return Carbon::parse($s)->format('M j, Y');
            } catch (\Throwable) {
                return $s;
            }
        }
        if (preg_match(self::ENUM, $k) && preg_match('/^[a-z0-9][a-z0-9_]*$/i', $s)) {
            return self::NAMES[$s] ?? ucfirst(str_replace('_', ' ', $s));
        }

        return $s;
    }
}

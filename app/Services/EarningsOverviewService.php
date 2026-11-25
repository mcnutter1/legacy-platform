<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Earnings › Overview: consolidated income and tax for a year from the latest tax run (what the engine used),
 * actual monthly activity from payroll, business books and rentals, and a payroll-only projection to year end.
 */
final class EarningsOverviewService
{
    private const PERIODS = ['weekly' => 52, 'biweekly' => 26, 'semimonthly' => 24, 'monthly' => 12, 'annual' => 1];

    public function __construct(private AccessContext $ctx) {}

    public function build(int $year, ?string $unitId = null): array
    {
        $units = $this->ctx->constrain(DB::table('tax_units'), 'tax', 'read', 'tax_year')->whereNull('archived_at')->orderBy('tax_year')->get();
        $yearUnits = $units->where('tax_year', $year)->values();
        $unit = ($unitId ? $yearUnits->firstWhere('id', $unitId) : null) ?? $yearUnits->first();
        $run = $unit ? $this->latestRun($unit->id) : null;
        $pending = $unit ? DB::table('tax_runs')->where('tax_unit_id', $unit->id)->where('status', 'pending')->where('kind', '!=', 'strategy')->exists() : false;
        $monthly = $this->monthly($year);
        $paid = $this->paidToDate($year, $unit);

        return [
            'year' => $year,
            'years' => $units->pluck('tax_year')->push((int) now()->format('Y'))->unique()->sortDesc()->values(),
            'units' => $yearUnits->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'filing_status' => $u->filing_status])->values(),
            'unit' => $unit ? ['id' => $unit->id, 'name' => $unit->name, 'filing_status' => $unit->filing_status, 'state' => $unit->state] : null,
            'run' => $run ? $this->presentRun($run) + ['pending_newer' => $pending, 'stale' => $this->stale($run, $year)] : null,
            'pending' => $pending,
            'monthly' => $monthly,
            'paid' => $paid,
            'history' => $this->history($units),
            'filed' => (object) \App\Services\Tax\TaxInputBuilder::filedReturns($this->ctx, $year),
        ];
    }

    private function latestRun(string $unitId): ?object
    {
        return DB::table('tax_runs')->where('tax_unit_id', $unitId)->where('kind', '!=', 'strategy')
            ->whereIn('status', ['estimate', 'calculated', 'reconciled', 'cpa_reviewed'])->orderByDesc('created_at')->first();
    }

    private function presentRun(object $run): array
    {
        $s = json_decode((string) $run->summary, true) ?: [];
        $in = json_decode((string) $run->input_manifest, true) ?: [];
        $fed = $s['federal'] ?? [];
        $nj = $s['nj'] ?? null;
        $income = $this->income($in['income'] ?? [], $s['rentals'] ?? []);
        $wages = $in['income']['wages'] ?? [];
        $fica = array_reduce($wages, fn ($c, $w) => Dec::add($c, Dec::norm($w['ss_tax'] ?? '0'), Dec::norm($w['medicare_tax'] ?? '0')), '0');
        $totalIncome = array_reduce($income, fn ($c, $i) => Dec::add($c, $i['amount']), '0');
        $pretax = array_reduce($wages, fn ($c, $w) => Dec::add($c, Dec::sub(Dec::norm($w['gross'] ?? $w['box1'] ?? '0'), Dec::norm($w['box1'] ?? '0'))), '0');
        $fedTax = Dec::norm($fed['total_tax'] ?? '0');
        $njTax = Dec::norm($nj['total_tax'] ?? '0');

        return [
            'id' => $run->id, 'status' => $run->status, 'kind' => $run->kind, 'created_at' => $run->created_at,
            'combined' => ['total_tax' => Dec::round(Dec::add($fedTax, $njTax), 2), 'balance_due' => Dec::round(Dec::norm($s['combined']['balance_due'] ?? '0'), 2),
                'refund' => Dec::round(Dec::norm($s['combined']['refund'] ?? '0'), 2), 'fica' => Dec::round($fica, 2), 'total_income' => Dec::round($totalIncome, 2),
                'pretax_deductions' => Dec::round($pretax, 2),
                'after_tax' => Dec::round(Dec::sub(Dec::sub(Dec::sub(Dec::sub($totalIncome, $pretax), $fedTax), $njTax), $fica), 2),
                'all_in_rate' => Dec::cmp($totalIncome, '0') > 0 ? Dec::round(Dec::div(Dec::add($fedTax, $njTax, $fica), $totalIncome, 6), 4) : null],
            'federal' => array_intersect_key($fed, array_flip(['agi', 'taxable_income', 'deduction_type', 'deduction', 'regular_tax', 'amt', 'niit', 'se_tax', 'additional_medicare',
                'credits', 'refundable_credits', 'qbi_deduction', 'total_tax', 'withholding', 'estimated_payments', 'total_payments', 'balance_due', 'refund', 'penalty_estimate', 'marginal_rate', 'effective_rate'])),
            'nj' => $nj ? array_intersect_key($nj, array_flip(['gross_income', 'taxable_income', 'tax', 'total_tax', 'withholding', 'estimated_payments', 'total_payments', 'balance_due',
                'refund', 'property_tax_treatment'])) : null,
            'income' => $income,
            'itemized' => array_map(fn ($v) => is_scalar($v) ? Dec::round(Dec::norm($v), 2) : $v, array_intersect_key($in['itemized'] ?? [],
                array_flip(['state_local_income_tax', 'real_estate_tax', 'mortgage_interest', 'charitable_cash', 'charitable_noncash', 'medical']))),
            'status_reasons' => $s['status_reasons'] ?? [],
            'deduction_choice' => $s['deduction_choice'] ?? null,
            'missing_inputs' => $in['missing_inputs'] ?? [],
            'assumptions' => $in['assumptions'] ?? [],
        ];
    }

    /** Income categories as the engine saw them; each item links back to where it comes from. */
    private function income(array $inc, array $rentalResults): array
    {
        $sum = fn (array $rows, callable $f) => array_reduce($rows, fn ($c, $r) => Dec::add($c, $f($r)), '0');
        $d = fn ($v) => Dec::norm($v ?? '0');
        $out = [];
        $add = function (string $key, string $label, string $link, array $items, bool $keepZero = false) use (&$out) {
            $items = $keepZero ? $items : array_values(array_filter($items, fn ($i) => Dec::cmp($i['amount'], '0') !== 0));
            if ($items) {
                $out[] = ['key' => $key, 'label' => $label, 'link' => $link, 'amount' => Dec::round(array_reduce($items, fn ($c, $i) => Dec::add($c, $i['amount']), '0'), 2),
                    'items' => array_map(fn ($i) => ['label' => $i['label'], 'amount' => Dec::round($i['amount'], 2)] + array_diff_key($i, ['label' => 1, 'amount' => 1]), $items)];
            }
        };
        $add('wages', 'Wages', 'employment', array_map(fn ($w) => ['label' => $w['employer'] ?: 'Employer', 'amount' => $d($w['gross'] ?? $w['box1'] ?? '0'),
            'taxable' => Dec::round($d($w['box1'] ?? '0'), 2), 'pretax' => array_map(fn ($v) => Dec::round($d($v), 2), (array) ($w['pretax'] ?? [])),
            'federal_withholding' => Dec::round($d($w['fed_wh'] ?? '0'), 2), 'nj_withholding' => Dec::round($d($w['nj_wh'] ?? '0'), 2),
            'projected' => (bool) array_filter($w['facts'] ?? [], fn ($f) => str_starts_with($f, 'payroll_snapshot:'))], $inc['wages'] ?? []));
        $add('business', 'Self-employment', 'business-income', array_map(fn ($c) => ['label' => $c['name'], 'amount' => Dec::sub(Dec::sub(Dec::sub(Dec::sub(
            $d($c['gross'] ?? '0'), $d($c['returns'] ?? '0')), $d($c['cogs'] ?? '0')), $sum(array_values($c['expenses'] ?? []), $d)),
            Dec::add($d($c['depreciation'] ?? '0'), $d($c['section_179'] ?? '0'), $d($c['home_office'] ?? '0')))], $inc['schedule_c'] ?? []));
        $byProp = collect($rentalResults)->keyBy('property_id');
        $add('rentals', 'Rentals', 'business-income', array_map(function ($r) use ($byProp, $d, $sum) {
            $res = $byProp[$r['property_id']] ?? null;
            $net = $res ? $d($res['allowed'] ?? $res['schedule_e']['net'] ?? '0')
                : Dec::sub(Dec::sub($d($r['rents'] ?? '0'), $sum(array_values($r['expenses'] ?? []), $d)), $d($r['depreciation'] ?? '0'));

            return ['label' => $r['name'], 'amount' => $net, 'rents' => Dec::round($d($r['rents'] ?? '0'), 2), 'property_id' => $r['property_id']];
        }, $inc['rentals'] ?? []), true);
        $add('investment', 'Investment income', 'tax/income', [
            ['label' => 'Interest', 'amount' => $sum($inc['interest'] ?? [], fn ($i) => $d($i['amount'] ?? '0'))],
            ['label' => 'Dividends', 'amount' => $sum($inc['dividends'] ?? [], fn ($i) => Dec::add($d($i['ordinary'] ?? '0'), $d($i['cap_gain_dist'] ?? '0')))],
            ['label' => 'Capital gains', 'amount' => $sum($inc['capital'] ?? [], fn ($t) => Dec::add(Dec::sub($d($t['proceeds'] ?? '0'), $d($t['basis'] ?? '0')), $d($t['adjustment'] ?? '0')))],
        ]);
        $add('k1', 'Partnerships, S-corps & trusts', 'tax/returns', array_map(fn ($k) => ['label' => $k['entity'] ?? 'K-1', 'amount' => Dec::add($d($k['ordinary'] ?? '0'), $d($k['rental'] ?? '0'),
            $d($k['interest'] ?? '0'), $d($k['dividends_ordinary'] ?? '0'), $d($k['st_gain'] ?? '0'), $d($k['lt_gain'] ?? '0'), $d($k['sec1231'] ?? '0'), $d($k['guaranteed_payments'] ?? '0'))], $inc['k1'] ?? []));
        $add('retirement', 'Retirement & Social Security', 'planning', array_merge(
            array_map(fn ($r) => ['label' => ucfirst((string) ($r['kind'] ?? 'ira')).' distribution', 'amount' => $d($r['taxable'] ?? '0')], $inc['retirement'] ?? []),
            array_map(fn ($r) => ['label' => 'Social Security benefits', 'amount' => $d($r['benefits'] ?? '0')], $inc['social_security'] ?? [])));
        $add('other', 'Other income', 'tax/income', array_merge(array_map(fn ($o) => ['label' => $o['label'] ?? 'Other', 'amount' => $d($o['amount'] ?? '0')], $inc['other'] ?? []),
            [['label' => 'Unemployment', 'amount' => $d($inc['unemployment'] ?? '0')]]));

        return $out;
    }

    /** Taxes actually paid so far: payroll withholding to the latest approved paycheck plus estimated payments made. */
    private function paidToDate(int $year, ?object $unit): array
    {
        $fed = '0';
        $nj = '0';
        $fica = '0';
        foreach ($this->snapshots($year)->groupBy('employment_id') as $rows) {
            $latest = $rows->sortByDesc('pay_date')->first();
            $ytd = json_decode((string) $latest->ytd, true) ?: [];
            $sumCur = fn (string $k) => $rows->reduce(fn ($c, $r) => Dec::add($c, Dec::norm((json_decode((string) $r->current, true) ?: [])[$k] ?? '0')), '0');
            $pick = fn (string $k) => isset($ytd[$k]) ? Dec::norm($ytd[$k]) : $sumCur($k);
            $fed = Dec::add($fed, $pick('federal_withholding'));
            $nj = Dec::add($nj, $pick('nj_withholding'));
            $fica = Dec::add($fica, $pick('social_security'), $pick('medicare'), $pick('additional_medicare'));
        }
        $payments = $unit ? $this->ctx->constrain(DB::table('tax_payments'), 'tax', 'read')->where('tax_unit_id', $unit->id)->whereNull('archived_at')
            ->orderBy('due_on')->get(['id', 'jurisdiction', 'kind', 'installment', 'due_on', 'paid_on', 'amount', 'status']) : collect();
        $paidEst = fn (string $j) => Dec::round($payments->where('status', 'paid')->where('jurisdiction', $j)->reduce(fn ($c, $p) => Dec::add($c, Dec::norm($p->amount)), '0'), 2);

        return ['federal_withholding' => Dec::round($fed, 2), 'nj_withholding' => Dec::round($nj, 2), 'fica' => Dec::round($fica, 2),
            'federal_estimated' => $paidEst('US'), 'nj_estimated' => $paidEst('NJ'),
            'payments' => $payments->map(fn ($p) => ['id' => $p->id, 'jurisdiction' => $p->jurisdiction, 'kind' => $p->kind, 'installment' => $p->installment, 'due_on' => $p->due_on,
                'paid_on' => $p->paid_on, 'amount' => Dec::round(Dec::norm($p->amount), 2), 'status' => $p->status])->values()];
    }

    private function snapshots(int $year): Collection
    {
        return $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('status', 'approved')->whereNull('archived_at')
            ->whereBetween('pay_date', ["{$year}-01-01", "{$year}-12-31"])->get();
    }

    /** Month-by-month actuals, plus remaining regular paychecks at the latest amounts (same method as the tax forecast). */
    private function monthly(int $year): array
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[sprintf('%d-%02d', $year, $m)] = ['month' => sprintf('%d-%02d', $year, $m), 'wages' => '0', 'net_pay' => '0', 'withholding' => '0', 'fica' => '0',
                'business' => '0', 'rentals' => '0', 'projected_wages' => '0', 'projected_withholding' => '0', 'projected_fica' => '0'];
        }
        $add = function (string $date, string $k, string $v) use (&$months) {
            $key = substr($date, 0, 7);
            if (isset($months[$key])) {
                $months[$key][$k] = Dec::add($months[$key][$k], $v);
            }
        };
        $snaps = $this->snapshots($year);
        foreach ($snaps as $s) {
            $cur = json_decode((string) $s->current, true) ?: [];
            $add($s->pay_date, 'wages', Dec::norm($s->gross ?? '0'));
            $add($s->pay_date, 'net_pay', Dec::norm($s->net ?? '0'));
            $add($s->pay_date, 'withholding', Dec::add(Dec::norm($cur['federal_withholding'] ?? '0'), Dec::norm($cur['nj_withholding'] ?? '0')));
            $add($s->pay_date, 'fica', Dec::add(Dec::norm($cur['social_security'] ?? '0'), Dec::norm($cur['medicare'] ?? '0'), Dec::norm($cur['additional_medicare'] ?? '0')));
        }
        $yearEnd = "{$year}-12-31";
        foreach ($snaps->groupBy('employment_id') as $empId => $rows) {
            $latest = $rows->sortByDesc('pay_date')->first();
            $emp = DB::table('employments')->where('id', $empId)->first();
            if (! $emp || ($emp->end_on && $emp->end_on <= $yearEnd)) {
                continue;
            }
            $cur = json_decode((string) $latest->current, true) ?: [];
            $oneOff = Dec::add(Dec::norm($cur['bonus'] ?? '0'), Dec::norm($cur['rsu_income'] ?? '0'));
            $gross = Dec::sub(Dec::norm($latest->gross ?? '0'), $oneOff);
            $wh = Dec::add(Dec::norm($cur['federal_withholding'] ?? '0'), Dec::norm($cur['nj_withholding'] ?? '0'));
            $fica = Dec::add(Dec::norm($cur['social_security'] ?? '0'), Dec::norm($cur['medicare'] ?? '0'), Dec::norm($cur['additional_medicare'] ?? '0'));
            $step = 365 / (self::PERIODS[$emp->pay_frequency ?? 'biweekly'] ?? 26) * 86400;
            for ($t = strtotime($latest->pay_date) + $step; $t <= strtotime($yearEnd); $t += $step) {
                $date = date('Y-m-d', (int) $t);
                $add($date, 'projected_wages', $gross);
                $add($date, 'projected_withholding', $wh);
                $add($date, 'projected_fica', $fica);
            }
        }
        foreach ($this->ctx->constrain(DB::table('business_ledger_lines'), 'ledger', 'read')->whereNull('archived_at')->whereBetween('posted_on', ["{$year}-01-01", $yearEnd])
            ->get(['posted_on', 'account_type', 'amount']) as $l) {
            $v = Dec::norm($l->amount);
            match ($l->account_type) {
                'income' => $add($l->posted_on, 'business', $v),
                'expense', 'cogs' => $add($l->posted_on, 'business', Dec::neg($v)),
                default => null,
            };
        }
        $props = $this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->whereIn('kind', ['rental_ltr', 'rental_str', 'mixed', 'second_home'])->pluck('id');
        foreach (DB::table('property_stays')->whereIn('property_id', $props)->whereNull('archived_at')->where('cancelled', false)->whereIn('kind', array_keys(array_filter(\App\Services\RealEstate\RentalUse::KINDS, fn ($k) => $k[1])))
            ->whereBetween('check_in', ["{$year}-01-01", $yearEnd])->get() as $s) {
            $add($s->check_in, 'rentals', Dec::sub(Dec::sub(Dec::add(Dec::norm($s->gross_rent ?? '0'), Dec::norm($s->cleaning_fee ?? '0'), Dec::norm($s->damage_recovery ?? '0')),
                Dec::norm($s->refund ?? '0')), Dec::norm($s->platform_fee ?? '0')));
        }
        foreach (DB::table('property_expenses')->whereIn('property_id', $props)->whereNull('archived_at')->where('treatment', 'expense')
            ->whereBetween('incurred_on', ["{$year}-01-01", $yearEnd])->get(['incurred_on', 'amount']) as $e) {
            $add($e->incurred_on, 'rentals', Dec::neg(Dec::norm($e->amount)));
        }

        return array_values(array_map(fn ($m) => ['month' => $m['month']] + array_map(fn ($v) => Dec::round($v, 2), array_diff_key($m, ['month' => 1])), $months));
    }

    /** Facts that changed after the run was computed (new paychecks, books, stays) make it out of date. */
    private function stale(object $run, int $year): bool
    {
        $since = $run->created_at;
        $range = ["{$year}-01-01", "{$year}-12-31"];

        return $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('status', 'approved')->where('approved_at', '>', $since)->whereBetween('pay_date', $range)->exists()
            || $this->ctx->constrain(DB::table('business_ledger_lines'), 'ledger', 'read')->where('updated_at', '>', $since)->whereBetween('posted_on', $range)->exists()
            || $this->ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->where('tax_year', $year)->where('updated_at', '>', $since)->exists()
            || $this->ctx->constrain(DB::table('deductible_items'), 'tax', 'read')->where('tax_year', $year)->where('updated_at', '>', $since)->exists()
            || DB::table('tax_inputs')->where('tax_unit_id', $run->tax_unit_id)->where('updated_at', '>', $since)->exists();
    }

    /** Latest completed run per year for trend lines. */
    private function history(Collection $units): array
    {
        $out = [];
        foreach ($units->groupBy('tax_year') as $y => $rows) {
            $run = DB::table('tax_runs')->whereIn('tax_unit_id', $rows->pluck('id'))->where('kind', '!=', 'strategy')
                ->whereIn('status', ['estimate', 'calculated', 'reconciled', 'cpa_reviewed'])->orderByDesc('created_at')->first();
            $payroll = $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('status', 'approved')->whereNull('archived_at')
                ->whereBetween('pay_date', ["{$y}-01-01", "{$y}-12-31"])->sum('gross');
            $s = $run ? (json_decode((string) $run->summary, true) ?: []) : [];
            // A return as filed outranks any calculation for that year.
            $filed = \App\Services\Tax\TaxInputBuilder::filedReturns($this->ctx, (int) $y);
            if (isset($filed['US'])) {
                $f = $filed['US'];
                $nj = $filed['NJ'] ?? null;
                $s = ['federal' => ['agi' => $f['agi'] ?? null, 'total_tax' => $f['total_tax'] ?? null,
                    'effective_rate' => isset($f['agi'], $f['total_tax']) && Dec::cmp($f['agi'], '0') > 0 ? Dec::round(Dec::div($f['total_tax'], $f['agi'], 6), 4) : null],
                    'nj' => $nj ? ['total_tax' => $nj['total_tax'] ?? null] : ($s['nj'] ?? null),
                    'combined' => ['total_tax' => Dec::add($f['total_tax'] ?? '0', $nj['total_tax'] ?? ($nj ? '0' : ($s['nj']['total_tax'] ?? '0'))),
                        'balance_due' => Dec::add($f['balance_due'] ?? '0', $nj['balance_due'] ?? '0'), 'refund' => Dec::add($f['refund'] ?? '0', $nj['refund'] ?? '0')]];
            }
            $out[] = ['year' => (int) $y, 'run_id' => $run->id ?? null, 'status' => isset($filed['US']) ? 'filed' : ($run->status ?? null), 'kind' => $run->kind ?? null,
                'filed' => isset($filed['US']), 'nj_filed' => isset($filed['NJ']),
                'agi' => isset($s['federal']['agi']) ? Dec::round(Dec::norm($s['federal']['agi']), 2) : null,
                'total_tax' => isset($s['combined']['total_tax']) ? Dec::round(Dec::norm($s['combined']['total_tax']), 2) : null,
                'federal_tax' => isset($s['federal']['total_tax']) ? Dec::round(Dec::norm($s['federal']['total_tax']), 2) : null,
                'nj_tax' => isset($s['nj']['total_tax']) ? Dec::round(Dec::norm($s['nj']['total_tax']), 2) : null,
                'effective_rate' => $s['federal']['effective_rate'] ?? null,
                'balance_due' => isset($s['combined']['balance_due']) ? Dec::round(Dec::norm($s['combined']['balance_due']), 2) : null,
                'refund' => isset($s['combined']['refund']) ? Dec::round(Dec::norm($s['combined']['refund']), 2) : null,
                'payroll_gross' => Dec::round(Dec::norm((string) ($payroll ?: '0')), 2)];
        }

        return $out;
    }
}

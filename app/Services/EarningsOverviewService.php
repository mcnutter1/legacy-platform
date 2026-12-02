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
            'run' => $run ? $this->presentRun($run) + ['pending_newer' => $pending, 'stale' => $this->stale($run, $year), 'reductions' => $this->reductions($run)] : null,
            'pending' => $pending,
            'monthly' => $monthly,
            'paid' => $paid,
            'history' => $this->history($units),
            'filed' => (object) \App\Services\Tax\TaxInputBuilder::filedReturns($this->ctx, $year),
        ];
    }

    /** The deductions breakdown of the latest completed run for a (caller-authorized) tax unit. */
    public function latestReductions(string $unitId): ?array
    {
        $run = $this->latestRun($unitId);

        return $run ? $this->reductions($run) : null;
    }

    private const ADJUSTMENT_LABELS = ['hsa' => 'HSA contributions (outside payroll)', 'ira_deductible' => 'Deductible IRA', 'student_loan_interest' => 'Student loan interest',
        'se_health_insurance' => 'Self-employed health insurance', 'se_retirement' => 'Self-employed retirement', 'educator' => 'Educator expenses', 'car_loan_interest' => 'Car loan interest',
        'other' => 'Other adjustments'];

    private const PRETAX_LABELS = ['401k' => 'Pre-tax 401(k)', 'health' => 'Health, dental & vision premiums', 'hsa' => 'HSA through payroll', 'fsa' => 'FSA'];

    /**
     * Everything between total (gross) income and federal taxable income, itemized so it reconciles exactly:
     * pre-tax payroll, adjustments, income the return doesn't tax, the standard/itemized deduction (with Schedule A paid vs counted),
     * QBI and Schedule 1-A. Credits reduce the tax itself and are reported separately.
     */
    private function reductions(object $run): array
    {
        $p = $this->presentRun($run);
        $in = json_decode((string) $run->input_manifest, true) ?: [];
        $s = json_decode((string) $run->summary, true) ?: [];
        $fed = $s['federal'] ?? [];
        $lines = collect(json_decode((string) $run->lines, true) ?: [])->where('jurisdiction', 'US')->pluck('value', 'node');
        $d = fn ($v) => Dec::norm(is_scalar($v) ? (string) $v : '0');
        $r2 = fn (string $v) => Dec::round($v, 2);
        $line = fn (string $node) => $lines->has($node) ? $d($lines[$node]) : null;

        $total = $p['combined']['total_income'];
        $taxable = $d($fed['taxable_income'] ?? '0');
        $agi = $d($fed['agi'] ?? '0');
        $pretax = $p['combined']['pretax_deductions'];

        $pretaxItems = [];
        foreach ($in['income']['wages'] ?? [] as $w) {
            foreach ((array) ($w['pretax'] ?? []) as $k => $v) {
                $pretaxItems[$k] = Dec::add($pretaxItems[$k] ?? '0', $d($v));
            }
        }
        $pi = [];
        foreach ($pretaxItems as $k => $v) {
            $pi[] = ['label' => self::PRETAX_LABELS[$k] ?? ucfirst(str_replace('_', ' ', (string) $k)), 'amount' => $r2($v)];
        }
        $rest = Dec::sub($pretax, array_reduce($pretaxItems, fn ($c, $v) => Dec::add($c, $v), '0'));
        if (Dec::cmp(Dec::abs($rest), '0.5') > 0) {
            $pi[] = ['label' => $pretaxItems ? 'Other pre-tax payroll' : 'Pre-tax payroll (401(k), health, HSA)', 'amount' => $r2($rest)];
        }

        $adjust = $line('sch1.26') ?? self::pos(Dec::sub(Dec::sub($total, $pretax), $agi));
        $ai = [];
        $seTax = $line('sch1.15');
        if ($seTax !== null && Dec::cmp($seTax, '0') > 0) {
            $ai[] = ['label' => 'Deductible half of self-employment tax', 'amount' => $r2($seTax)];
        }
        foreach ((array) ($in['adjustments'] ?? []) as $k => $v) {
            if (Dec::cmp($d($v), '0') !== 0) {
                $ai[] = ['label' => self::ADJUSTMENT_LABELS[$k] ?? ucfirst(str_replace('_', ' ', (string) $k)), 'amount' => $r2($d($v))];
            }
        }
        $listed = array_reduce($ai, fn ($c, $i) => Dec::add($c, $i['amount']), '0');
        if ($ai && Dec::cmp(Dec::abs(Dec::sub($adjust, $listed)), '0.5') > 0) {
            $ai[] = ['label' => 'Limits and phase-outs', 'amount' => $r2(Dec::sub($adjust, $listed))];
        }
        // Gross income here counts rentals at the allowed amount and wages at gross; the return's total income can still differ (capital-loss limit, taxable Social Security…).
        $untaxed = Dec::sub(Dec::sub(Dec::sub($total, $pretax), $adjust), $agi);

        $it = (array) ($in['itemized'] ?? []);
        $deduction = $d($fed['deduction'] ?? '0');
        $choice = $s['deduction_choice'] ?? null;
        $rows = [
            ['key' => 'salt', 'label' => 'State & local taxes', 'paid' => Dec::add($d($it['state_local_income_tax'] ?? '0'), $d($it['real_estate_tax'] ?? '0'), $d($it['personal_property_tax'] ?? '0')),
                'counts' => $line('scha.5e'), 'source' => 'NJ withholding and payments, property tax on your home, value-based vehicle registration; capped (SALT limit)'],
            ['key' => 'interest', 'label' => 'Mortgage & investment interest', 'paid' => Dec::add($d($it['mortgage_interest'] ?? '0'), $d($it['mortgage_points'] ?? '0'), $d($it['investment_interest'] ?? '0')),
                'counts' => $line('scha.10'), 'source' => 'Loans on your home in Debts'],
            ['key' => 'charity', 'label' => 'Gifts to charity', 'paid' => Dec::add($d($it['charitable_cash'] ?? '0'), $d($it['charitable_noncash'] ?? '0')),
                'counts' => $line('scha.14'), 'source' => 'Deductions: charitable gifts and donated goods'],
            ['key' => 'medical', 'label' => 'Medical & dental', 'paid' => $d($it['medical'] ?? '0'),
                'counts' => $line('scha.4'), 'source' => 'Deductions: medical & dental; only the part above 7.5% of AGI counts'],
            ['key' => 'other', 'label' => 'Other itemized', 'paid' => $d($it['other'] ?? '0'), 'counts' => null, 'source' => 'Tax return inputs'],
        ];
        $rows = array_values(array_filter($rows, fn ($r) => Dec::cmp($r['paid'], '0') !== 0 || ($r['counts'] !== null && Dec::cmp($r['counts'], '0') !== 0)));
        $scheduleA = $rows ? [
            'total' => ($v = $line('scha.17')) !== null ? $r2($v) : ($choice['itemized']['schedule_a_total'] ?? null),
            'standard' => isset($choice['standard']['deduction']) ? $r2($d($choice['standard']['deduction'])) : (($fed['deduction_type'] ?? '') === 'standard' ? $r2($deduction) : null),
            'itemized' => isset($choice['itemized']['deduction']) ? $r2($d($choice['itemized']['deduction'])) : null,
            'rows' => array_map(fn ($r) => ['paid' => $r2($r['paid']), 'counts' => $r['counts'] !== null ? $r2($r['counts']) : null] + $r, $rows),
        ] : null;

        $qbi = $d($fed['qbi_deduction'] ?? '0');
        $oneA = $line('f1040.13b') ?? '0';
        $parts = [
            ['key' => 'pretax', 'label' => 'Pre-tax payroll', 'amount' => $r2($pretax), 'items' => $pi, 'note' => 'Taken out of paychecks before income tax, so it never reaches W-2 box 1.'],
            ['key' => 'adjustments', 'label' => 'Adjustments to income', 'amount' => $r2($adjust), 'items' => $ai, 'note' => 'Schedule 1 deductions taken before AGI.'],
            ['key' => 'untaxed', 'label' => 'Income the return doesn’t tax', 'amount' => $r2($untaxed), 'items' => [], 'note' => 'Capital-loss limits, untaxed Social Security and similar differences.'],
            ['key' => 'deduction', 'label' => ($fed['deduction_type'] ?? 'standard') === 'itemized' ? 'Itemized deduction' : 'Standard deduction', 'amount' => $r2($deduction), 'items' => [],
                'note' => ($fed['deduction_type'] ?? 'standard') === 'itemized' ? 'Schedule A — the part the Deductions page feeds.' : 'A fixed amount; itemized spending only matters when it beats this.'],
            ['key' => 'qbi', 'label' => 'Qualified business income deduction', 'amount' => $r2($qbi), 'items' => [], 'note' => 'Section 199A, 20% of qualified business income.'],
            ['key' => 'schedule_1a', 'label' => 'Schedule 1-A (tips, overtime, car loan, seniors)', 'amount' => $r2($oneA), 'items' => [], 'note' => null],
        ];
        $sum = array_reduce($parts, fn ($c, $x) => Dec::add($c, $x['amount']), '0');
        $reduction = self::pos(Dec::sub($total, $taxable));
        $unused = Dec::sub($reduction, $sum);
        if (Dec::cmp(Dec::abs($unused), '0.5') > 0) {
            $parts[] = ['key' => 'unused', 'label' => Dec::cmp($unused, '0') < 0 ? 'Deductions beyond income (unused)' : 'Rounding', 'amount' => $r2($unused), 'items' => [], 'note' => null];
        }

        return [
            'run_id' => $run->id, 'created_at' => self::iso($run->created_at), 'status' => $run->status, 'deduction_type' => $fed['deduction_type'] ?? null,
            'total_income' => $r2($total), 'taxable_income' => $r2($taxable), 'total' => $r2($reduction),
            'parts' => array_values(array_filter($parts, fn ($x) => Dec::cmp($x['amount'], '0') !== 0 || in_array($x['key'], ['pretax', 'deduction'], true))),
            'schedule_a' => $scheduleA,
            'credits' => $r2(Dec::add($d($fed['credits'] ?? '0'), $d($fed['refundable_credits'] ?? '0'))),
        ];
    }

    private static function iso(?string $ts): ?string
    {
        return $ts ? \Illuminate\Support\Carbon::parse($ts, 'UTC')->toIso8601ZuluString() : null;
    }

    private static function pos(string $v): string
    {
        return Dec::cmp($v, '0') > 0 ? $v : '0';
    }

    private const SECTIONS = ['wages' => 'Wages', 'interest' => 'Interest', 'dividends' => 'Dividends', 'capital' => 'Capital gains', 'schedule_c' => 'Self-employment',
        'rentals' => 'Rentals', 'k1' => 'K-1', 'retirement' => 'Retirement distributions', 'social_security' => 'Social Security', 'other' => 'Other income',
        'adjustments' => 'Adjustments', 'itemized' => 'Itemized', 'credits' => 'Credits', 'payments' => 'Payments', 'carryforwards' => 'Carryforwards', 'amt' => 'AMT',
        'nj' => 'New Jersey', 'prior_year' => 'Prior year'];

    private const FIELD_LABELS = ['box1' => 'taxable wages', 'gross' => 'gross pay', 'fed_wh' => 'federal withholding', 'nj_wh' => 'NJ withholding', 'ss_tax' => 'Social Security tax',
        'medicare_tax' => 'Medicare tax', 'box3' => 'Social Security wages', 'box5' => 'Medicare wages', 'box16_nj' => 'NJ wages', 'box12.D' => '401(k) deferrals',
        'pretax.401k' => 'pre-tax 401(k)', 'pretax.health' => 'pre-tax health premiums', 'ordinary' => 'ordinary', 'qualified' => 'qualified', 'cap_gain_dist' => 'capital gain distributions',
        'state_local_income_tax' => 'state & local income tax', 'real_estate_tax' => 'property tax', 'personal_property_tax' => 'vehicle registration', 'mortgage_interest' => 'mortgage interest',
        'charitable_cash' => 'cash gifts to charity', 'charitable_noncash' => 'donated goods', 'medical' => 'medical & dental', 'hsa' => 'HSA', 'ira_deductible' => 'deductible IRA',
        'federal_estimated' => 'federal estimated payments', 'nj_estimated' => 'NJ estimated payments', 'property_tax_paid' => 'property tax paid', 'child_care' => 'child & dependent care'];

    /** Leaf values of a run's input manifest that feed the formulas, keyed stably so consecutive runs can be compared. @return array<string, array{label: string, value: string, money: bool}> */
    private function feeds(array $in): array
    {
        $out = [];
        $label = fn (string $f) => self::FIELD_LABELS[$f] ?? (str_starts_with($f, 'expenses.') ? str_replace('_', ' ', substr($f, 9)).' expense' : str_replace(['_', '.'], ' ', $f));
        $put = function (string $key, string $lbl, mixed $v, bool $sum = false) use (&$out) {
            if (is_bool($v)) {
                $out[$key] = ['label' => $lbl, 'value' => $v ? 'yes' : 'no', 'money' => false];
            } elseif (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) {
                $money = ! preg_match('/(days|stays|nights|age|veterans|count)$/', $key);
                $n = Dec::norm((string) $v);
                $out[$key] = ['label' => $lbl, 'value' => $sum && isset($out[$key]) ? Dec::add($out[$key]['value'], $n) : $n, 'money' => $money];
            }
        };
        $walk = function (string $prefix, string $lbl, array $a, bool $sum) use (&$walk, $put, $label) {
            foreach ($a as $k => $v) {
                if (in_array($k, ['facts', 'id', 'person', 'property_id', 'employer', 'name', 'description', 'term'], true)) {
                    continue;
                }
                is_array($v) && ! array_is_list($v) ? $walk($prefix, $lbl, array_combine(array_map(fn ($x) => "{$k}.{$x}", array_keys($v)), $v), $sum)
                    : $put("{$prefix}.{$k}", "{$lbl} · {$label((string) $k)}", $v, $sum);
            }
        };
        foreach ((array) ($in['income'] ?? []) as $sec => $items) {
            foreach ((array) $items as $item) {
                $name = (string) ($item['employer'] ?? $item['name'] ?? ($sec === 'capital' ? (($item['term'] ?? '') === 'short' ? 'short-term' : 'long-term') : ''));
                $lbl = trim((self::SECTIONS[$sec] ?? ucfirst((string) $sec)).($name !== '' ? " · {$name}" : ''));
                $walk("income.{$sec}[".mb_strtolower($name).']', $lbl, (array) $item, true);
            }
        }
        foreach (['adjustments', 'itemized', 'credits', 'payments', 'carryforwards', 'amt', 'nj', 'prior_year'] as $sec) {
            $walk($sec, self::SECTIONS[$sec], (array) ($in[$sec] ?? []), false);
        }
        foreach (['filing_status' => 'Filing status', 'residency' => 'Residency'] as $k => $l) {
            if (isset($in[$k]) && is_string($in[$k])) {
                $out[$k] = ['label' => $l, 'value' => $in[$k], 'money' => false];
            }
        }
        $out['dependents.count'] = ['label' => 'Dependents', 'value' => (string) count((array) ($in['dependents'] ?? [])), 'money' => false];
        foreach ((array) ($in['packs'] ?? []) as $j => $pk) {
            $out["packs.{$j}"] = ['label' => ($j === 'US' ? 'Federal' : $j).' rule pack', 'value' => ($pk['version'] ?? '?').(($pk['approved'] ?? false) ? ' (approved)' : ' (draft)'), 'money' => false];
        }
        foreach ((array) ($in['missing_inputs'] ?? []) as $m) {
            $out['missing.'.md5((string) $m)] = ['label' => 'Missing: '.$m, 'value' => 'missing', 'money' => false];
        }

        return $out;
    }

    /**
     * Every completed calculation for a tax unit (oldest first) with its headline figures and, for each, what fed the
     * formulas differently from the previous one. Recomputes with identical inputs and results are folded away.
     */
    public function changes(string $unitId, int $limit = 60): array
    {
        $runs = DB::table('tax_runs')->where('tax_unit_id', $unitId)->where('kind', '!=', 'strategy')
            ->whereIn('status', ['estimate', 'calculated', 'reconciled', 'cpa_reviewed'])->orderByDesc('created_at')->limit($limit)->get()->reverse()->values();
        $out = [];
        $prev = null;
        foreach ($runs as $run) {
            $p = $this->presentRun($run);
            $fed = $p['federal'];
            $figures = ['net' => Dec::round(Dec::sub($p['combined']['refund'], $p['combined']['balance_due']), 2), 'total_tax' => $p['combined']['total_tax'],
                'total_income' => $p['combined']['total_income'], 'agi' => Dec::round(Dec::norm($fed['agi'] ?? '0'), 2), 'taxable_income' => Dec::round(Dec::norm($fed['taxable_income'] ?? '0'), 2),
                'reductions' => Dec::round(self::pos(Dec::sub($p['combined']['total_income'], Dec::norm($fed['taxable_income'] ?? '0'))), 2),
                'pretax' => $p['combined']['pretax_deductions'], 'deduction' => Dec::round(Dec::norm($fed['deduction'] ?? '0'), 2), 'deduction_type' => $fed['deduction_type'] ?? null];
            $feeds = $this->feeds(json_decode((string) $run->input_manifest, true) ?: []);
            $diff = null;
            if ($prev) {
                $diff = [];
                foreach (array_unique([...array_keys($prev['feeds']), ...array_keys($feeds)]) as $k) {
                    $a = $prev['feeds'][$k] ?? null;
                    $b = $feeds[$k] ?? null;
                    $money = ($a ?? $b)['money'];
                    $av = $a['value'] ?? ($money ? '0' : null);
                    $bv = $b['value'] ?? ($money ? '0' : null);
                    $same = $money ? Dec::cmp(Dec::abs(Dec::sub((string) $av, (string) $bv)), '0.005') < 0 : $av === $bv;
                    if (! $same) {
                        $diff[] = ['key' => $k, 'label' => ($b ?? $a)['label'], 'money' => $money, 'from' => $money ? Dec::round((string) $av, 2) : $av,
                            'to' => $money ? Dec::round((string) $bv, 2) : $bv, 'delta' => $money ? Dec::round(Dec::sub((string) $bv, (string) $av), 2) : null];
                    }
                }
                if (($prev['engine'] ?? null) !== $run->engine_version && $run->engine_version) {
                    $diff[] = ['key' => 'engine', 'label' => 'Tax engine', 'money' => false, 'from' => $prev['engine'], 'to' => $run->engine_version, 'delta' => null];
                }
                usort($diff, fn ($x, $y) => [$y['money'], (float) Dec::abs($y['delta'] ?? '0')] <=> [$x['money'], (float) Dec::abs($x['delta'] ?? '0')]);
                if (! $diff && $figures === $prev['figures']) {
                    continue;
                }
            }
            $out[] = ['run_id' => $run->id, 'created_at' => self::iso($run->created_at), 'kind' => $run->kind, 'status' => $run->status,
                'cause' => match (true) {
                    $run->scenario === 'payroll-forecast' => 'New paycheck',
                    $run->kind === 'return' => 'Return recalculated',
                    default => 'Forecast recalculated',
                }, 'figures' => $figures, 'changes' => $diff === null ? null : array_slice($diff, 0, 25), 'more' => $diff === null ? 0 : max(0, count($diff) - 25)];
            $prev = ['feeds' => $feeds, 'figures' => $figures, 'engine' => $run->engine_version];
        }

        return $out;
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
        $add('business', 'Self-employment', 'businesses', array_map(fn ($c) => ['label' => $c['name'], 'amount' => Dec::sub(Dec::sub(Dec::sub(Dec::sub(
            $d($c['gross'] ?? '0'), $d($c['returns'] ?? '0')), $d($c['cogs'] ?? '0')), $sum(array_values($c['expenses'] ?? []), $d)),
            Dec::add($d($c['depreciation'] ?? '0'), $d($c['section_179'] ?? '0'), $d($c['home_office'] ?? '0')))], $inc['schedule_c'] ?? []));
        $byProp = collect($rentalResults)->keyBy('property_id');
        $add('rentals', 'Rentals', 'businesses', array_map(function ($r) use ($byProp, $d, $sum) {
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

    /** Year over year across every tax unit the caller can read. */
    public function yearHistory(): array
    {
        return $this->history($this->ctx->constrain(DB::table('tax_units'), 'tax', 'read', 'tax_year')->whereNull('archived_at')->orderBy('tax_year')->get());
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

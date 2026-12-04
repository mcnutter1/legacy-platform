<?php

namespace App\Services\Reports;

use App\Resources\Registry;
use App\Resources\ResourceService;
use App\Services\ActionItemService;
use App\Services\ClaimService;
use App\Services\InsuranceMatrix;
use App\Services\InsuranceService;
use App\Services\NetWorthService;
use App\Services\RealEstate\CostBasis;
use App\Services\RealEstate\HomeSystemService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Confidential;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * The contents of each report package: named sections of rows (each becomes a CSV and a table in the PDF), the
 * headline figures for the PDF's first page, run ids and a methodology note. Records are read through
 * ResourceService (access, confidential fields and redaction exactly as on screen) and references print as names.
 */
final class Packages
{
    /** kind => [label, one-line description]; the order is the order on the Reports page. */
    public const KINDS = [
        'net_worth' => ['Net worth statement', 'Assets, liabilities, property equity and loans as of a date, with valuation methods.'],
        'real_estate_portfolio' => ['Real estate portfolio', 'Each property: value, cost basis, loans and LTV, taxes, insurance, valuations, improvements, expenses and home systems.'],
        'insurance_review' => ['Insurance review', 'Coverage matrix, gaps and recommendations, policies and premiums, renewals and claims with payout worksheets.'],
        'insurer_package' => ['Insurer package', 'For an agent or carrier: policies, coverage lines, properties, contents, valuables, vehicles and loss history.'],
        'cpa_package' => ['CPA package', 'Return lines, tax forms, payroll, equity, rentals, property expenses and taxes, donations, deductions and payments.'],
        'benefits_summary' => ['Benefits summary', 'Each job’s benefits with annual employee and employer cost, employer-provided insurance and retirement plans.'],
        'wealth_bridge' => ['Year-end wealth bridge', 'Beginning-to-ending net worth with the residual.'],
        'retirement_report' => ['Retirement report', 'Projection by year, Monte Carlo results and the assumptions behind them.'],
        'beneficiary_report' => ['Beneficiary report', 'Designations by account and policy, with accounts and policies that have none.'],
        'counsel_binder' => ['Counsel binder', 'Entities, estate documents, trusts, fiduciary roles, beneficiaries, title and the latest estate model.'],
        'emergency_binder' => ['Emergency binder', 'Instructions, contacts, policies, accounts, key IDs and where the originals are kept.'],
        'action_plan' => ['Action plan', 'Everything due or missing across the household, by category, with insurance gaps and renewals.'],
    ];

    private const VALUABLE_KINDS = ['jewelry', 'art', 'collectible', 'wine', 'handbag', 'musical_instrument', 'electronics', 'sporting_goods'];

    private const VEHICLE_KINDS = ['vehicle', 'boat', 'trailer', 'aircraft'];

    private readonly ResourceService $rs;

    private array $titles = [];

    public function __construct(private readonly AccessContext $ctx, private readonly array $redactions = [])
    {
        $this->rs = new ResourceService($ctx);
    }

    /** @return array{sections: array<string, array{title: string, note?: string|null, rows: list<array<string, mixed>>}>, highlights: list<array{0: string, 1: string}>, runs: array, methodology: ?string} */
    public function build(string $kind, array $p, string $asOf): array
    {
        $year = (int) ($p['year'] ?? substr($asOf, 0, 4));
        $out = match ($kind) {
            'net_worth' => $this->netWorth($p, $asOf),
            'real_estate_portfolio' => $this->realEstate($asOf),
            'insurance_review' => $this->insuranceReview($asOf),
            'insurer_package' => $this->insurer($asOf),
            'cpa_package' => $this->cpa($p, $year),
            'benefits_summary' => $this->benefits(),
            'wealth_bridge' => $this->wealthBridge($year),
            'retirement_report' => $this->retirement($p),
            'beneficiary_report' => $this->beneficiaries(),
            'counsel_binder' => $this->counsel(),
            'emergency_binder' => $this->emergency($p),
            'action_plan' => $this->actionPlan(),
            default => throw new ApiError('validation_failed', 'Unknown report type.'),
        };

        return $out + ['highlights' => [], 'runs' => [], 'methodology' => null];
    }

    // ---------------------------------------------------------------- Wealth

    private function netWorth(array $p, string $asOf): array
    {
        $nw = app(NetWorthService::class)->compute($this->ctx, $asOf, $p['person_id'] ?? null);
        $holdings = [];
        $cats = [];
        foreach ($nw['categories'] as $c) {
            $cats[] = ['section' => $c['section'], 'category' => $c['category'], 'items' => count($c['items']), 'value' => $c['value']];
            foreach ($c['items'] as $i) {
                $holdings[] = ['section' => $i['section'], 'category' => $i['category'], 'item' => $i['label'], 'value' => $i['value'], 'ownership_share' => $i['share'],
                    'method' => $i['method'], 'as_of' => $i['as_of']];
            }
        }
        $props = $this->propertyEquity($asOf);

        return [
            'highlights' => [['Net worth', $this->m($nw['net_worth'])], ['Total assets', $this->m($nw['total_assets'])], ['Total liabilities', $this->m($nw['total_liabilities'])],
                ['Liquid assets', $this->m($nw['liquid_assets'])], ['Not yet valued', (string) count($nw['unvalued'])]],
            'sections' => [
                'summary_by_category' => ['title' => 'Summary by category', 'rows' => $cats],
                'holdings' => ['title' => 'Assets and liabilities', 'note' => 'Values are the household’s share of each item.', 'rows' => $holdings],
                'property_equity' => ['title' => 'Real estate equity', 'rows' => $props],
                'liabilities' => ['title' => 'Debts', 'rows' => $this->loans()],
                'unvalued' => ['title' => 'Items without a value', 'note' => 'Excluded from the totals until valued.', 'rows' => array_map(fn ($u) => ['category' => $u['category'], 'item' => $u['label']], $nw['unvalued'])],
            ],
            'methodology' => $nw['methodology'] ?? null,
        ];
    }

    private function propertyEquity(string $asOf): array
    {
        if (! $this->ctx->canAny('real_estate')) {
            return [];
        }
        $nw = app(NetWorthService::class);
        $loans = collect($this->loans(true))->groupBy('collateral_id');
        $rows = [];
        foreach ($this->list('properties', fn ($q) => $q->whereNull('archived_at')->where('status', 'owned')->orderBy('name')) as $p) {
            [$value, , $valuedOn] = $nw->valuation('property', $p['id'], $asOf);
            $debt = Dec::add('0', ...$loans->get($p['id'], collect())->pluck('balance')->filter()->map(fn ($v) => (string) $v)->all());
            $rows[] = ['property' => $p['name'], 'kind' => $p['kind'], 'value' => $value, 'valued_as_of' => $valuedOn, 'loans' => $debt,
                'equity' => $value !== null ? Dec::sub((string) $value, $debt) : null,
                'ltv_pct' => $value !== null && Dec::cmp((string) $value, '0') > 0 ? Dec::round(Dec::mul(Dec::div($debt, (string) $value, 8), '100'), 1) : null];
        }

        return $rows;
    }

    private function loans(bool $withIds = false): array
    {
        if (! $this->ctx->canAny('debt')) {
            return [];
        }

        return array_map(fn ($l) => array_filter(['debt' => $l['name'], 'kind' => $l['kind'], 'lender' => $l['lender'] ?? null, 'balance' => $l['current_balance'] ?? null,
            'balance_as_of' => $l['balance_as_of'] ?? null, 'rate_pct' => isset($l['interest_rate']) ? Dec::round(Dec::mul((string) $l['interest_rate'], '100'), 3) : null,
            'payment' => $l['payment_amount'] ?? null, 'frequency' => $l['payment_frequency'] ?? null, 'matures' => $l['maturity_on'] ?? null,
            'secured_by' => $this->subject($l['collateral_type'] ?? null, $l['collateral_id'] ?? null), 'collateral_id' => $withIds ? ($l['collateral_id'] ?? null) : false],
            fn ($v) => $v !== false), $this->list('liabilities', fn ($q) => $q->whereNull('archived_at')->where('status', '!=', 'paid_off')->orderBy('name')));
    }

    private function realEstate(string $asOf): array
    {
        $props = $this->list('properties', fn ($q) => $q->whereNull('archived_at')->where('status', 'owned')->orderBy('name'));
        $ids = array_column($props, 'id');
        $name = array_column($props, 'name', 'id');
        $nw = app(NetWorthService::class);
        $basis = new CostBasis($this->ctx);
        $loanRows = $this->loans(true);
        $loans = collect($loanRows)->groupBy('collateral_id');
        $rows = [];
        $tot = ['value' => '0', 'loans' => '0', 'tax' => '0'];
        foreach ($props as $p) {
            [$value, $method, $valuedOn] = $nw->valuation('property', $p['id'], $asOf);
            $b = $basis->for($p['id']);
            $debt = Dec::add('0', ...$loans->get($p['id'], collect())->pluck('balance')->filter()->map(fn ($v) => (string) $v)->all());
            $rows[] = ['property' => $p['name'], 'kind' => $p['kind'], 'location' => trim(($p['city'] ?? '').', '.($p['state'] ?? ''), ', '), 'acquired' => $p['acquired_on'] ?? null,
                'purchase_price' => $p['purchase_price'] ?? null, 'adjusted_basis' => $b['adjusted_basis'], 'value' => $value, 'value_method' => $method, 'valued_as_of' => $valuedOn,
                'loans' => $debt, 'equity' => $value !== null ? Dec::sub((string) $value, $debt) : null,
                'ltv_pct' => $value !== null && Dec::cmp((string) $value, '0') > 0 ? Dec::round(Dec::mul(Dec::div($debt, (string) $value, 8), '100'), 1) : null,
                'annual_property_tax' => $p['annual_property_tax'] ?? null];
            $tot['value'] = Dec::add($tot['value'], (string) ($value ?? '0'));
            $tot['loans'] = Dec::add($tot['loans'], $debt);
            $tot['tax'] = Dec::add($tot['tax'], (string) ($p['annual_property_tax'] ?? '0'));
        }
        $in = fn ($q) => $q->whereIn('property_id', $ids ?: ['-'])->whereNull('archived_at');
        $valuations = array_map(fn ($v) => ['property' => $name[$v['subject_id']] ?? '—', 'as_of' => $v['as_of'], 'purpose' => $v['purpose'] ?? null, 'value' => $v['value'],
            'method' => $v['method'], 'source' => $v['source'] ?? null], $this->list('valuations', fn ($q) => $q->where('subject_type', 'property')->whereIn('subject_id', $ids ?: ['-'])->orderBy('subject_id')->orderByDesc('as_of')));
        $improvements = array_map(fn ($i) => ['property' => $name[$i['property_id']] ?? '—', 'placed_in_service' => $i['placed_in_service_on'], 'description' => $i['description'],
            'project' => $i['project'] ?? null, 'contractor' => $this->ref('contacts', $i['contractor_id'] ?? null), 'cost' => $i['cost']],
            $this->list('property_improvements', fn ($q) => $in($q)->orderBy('property_id')->orderByDesc('placed_in_service_on')));
        $taxes = array_map(fn ($t) => ['property' => $name[$t['property_id']] ?? '—', 'tax_year' => $t['tax_year'], 'assessed_total' => $t['assessed_total'] ?? null, 'tax_amount' => $t['tax_amount'] ?? null],
            $this->list('property_tax_years', fn ($q) => $in($q)->orderBy('property_id')->orderByDesc('tax_year')));
        $expenses = [];
        foreach ($this->list('property_expenses', fn ($q) => $in($q)->where('incurred_on', '>=', (now()->year - 2).'-01-01')) as $e) {
            $k = $e['property_id'].'|'.substr((string) $e['incurred_on'], 0, 4).'|'.$e['category'].'|'.($e['treatment'] ?? '');
            $expenses[$k] ??= ['property' => $name[$e['property_id']] ?? '—', 'year' => substr((string) $e['incurred_on'], 0, 4), 'category' => $e['category'], 'treatment' => $e['treatment'] ?? null, 'items' => 0, 'total' => '0'];
            $expenses[$k]['items']++;
            $expenses[$k]['total'] = Dec::add($expenses[$k]['total'], (string) $e['amount']);
        }
        ksort($expenses);
        $insurance = [];
        if ($this->ctx->canAny('insurance')) {
            foreach ((new InsuranceService)->schedule($this->ctx) as $pol) {
                foreach ($pol['coverages'] ?? [] as $c) {
                    if (($c['subject_type'] ?? null) === 'property' && isset($name[$c['subject_id'] ?? '']) && ($c['line_kind'] ?? 'coverage') === 'coverage' && empty($c['placeholder'])) {
                        $insurance[] = ['property' => $name[$c['subject_id']], 'policy' => $pol['name'], 'carrier' => $pol['carrier'], 'coverage' => $c['coverage'], 'limit' => $c['limit_amount'] ?? null,
                            'deductible' => $c['deductible'] ?? null, 'renews' => $pol['term_end']];
                    }
                }
            }
        }
        $systems = array_map(fn ($s) => ['property' => $name[$s['property_id']] ?? '—', 'system' => $s['name'], 'category' => $s['category'] ?? null, 'kind' => $s['kind'],
            'installed' => $s['installed_on'] ?? null, 'condition' => $s['condition'] ?? null, 'status' => $s['status'] ?? null, 'replacement_cost' => $s['replacement_cost'] ?? null],
            $this->list('home_systems', fn ($q) => $in($q)->orderBy('property_id')->orderBy('category')->orderBy('name')));

        return [
            'highlights' => [['Properties', (string) count($props)], ['Total value', $this->m($tot['value'])], ['Loans', $this->m($tot['loans'])],
                ['Equity', $this->m(Dec::sub($tot['value'], $tot['loans']))], ['Annual property tax', Dec::isZero($tot['tax']) ? '—' : $this->m($tot['tax'])]],
            'sections' => [
                'properties' => ['title' => 'Properties', 'rows' => $rows],
                'loans' => ['title' => 'Loans secured by property', 'rows' => array_values(array_map(fn ($l) => array_diff_key($l, ['collateral_id' => 1]), array_filter($loanRows, fn ($l) => in_array($l['collateral_id'] ?? null, $ids, true))))],
                'insurance' => ['title' => 'Insurance on each property', 'rows' => $insurance],
                'valuation_history' => ['title' => 'Valuation history', 'rows' => $valuations],
                'improvements' => ['title' => 'Capital improvements', 'note' => 'Added to the cost basis.', 'rows' => $improvements],
                'property_taxes' => ['title' => 'Property tax by year', 'rows' => $taxes],
                'expenses' => ['title' => 'Expenses, last three years', 'note' => 'Totals by category; the itemized list stays in the app.', 'rows' => array_values($expenses)],
                'home_systems' => ['title' => 'Home systems & fixtures', 'rows' => $systems],
            ],
            'methodology' => 'Values use the latest valuation on or before the as-of date. Cost basis is purchase price plus closing costs and improvements, less depreciation taken. LTV = loans ÷ value.',
        ];
    }

    // ---------------------------------------------------------------- Insurance

    private function insuranceReview(string $asOf): array
    {
        $matrix = (new InsuranceMatrix($this->ctx))->build();
        $sched = (new InsuranceService)->schedule($this->ctx);
        $active = array_values(array_filter($sched, fn ($p) => $p['status'] === 'active'));
        $cells = [];
        foreach ($matrix['sections'] as $s) {
            $cols = array_column($s['columns'], 'label', 'id');
            foreach ($s['rows'] as $r) {
                foreach ($r['cells'] as $col => $c) {
                    if (($c['status'] ?? 'na') === 'na') {
                        continue;
                    }
                    $cells[] = ['area' => $s['label'], 'item' => $r['label'], 'coverage' => $cols[$col] ?? $col, 'status' => $c['status'], 'limit' => $c['limit'] ?? null,
                        'deductible' => $c['deductible'] ?? null, 'note' => $c['note'] ?? $c['text'] ?? null, 'policies' => implode(', ', array_column($c['policies'] ?? [], 'name'))];
                }
            }
        }
        $premium = '0';
        $policies = [];
        $renewals = [];
        $soon = now()->addDays(120)->toDateString();
        foreach ($active as $p) {
            $annual = $this->annualPremium($p['premium'], $p['premium_frequency']);
            $premium = Dec::add($premium, $annual ?? '0');
            $policies[] = ['policy' => $p['name'], 'kind' => $p['kind'], 'carrier' => $p['carrier'], 'annual_premium' => $annual, 'deductible' => $p['deductible'],
                'face_amount' => $p['face_amount'], 'term_start' => $p['term_start'], 'term_end' => $p['term_end'], 'through_employer' => $p['employer'] ?? ($p['employer_sponsored'] ? 'Yes' : null)];
            if ($p['term_end'] && $p['term_end'] <= $soon && ! $p['employer_sponsored']) {
                $renewals[] = ['policy' => $p['name'], 'carrier' => $p['carrier'], 'renews' => $p['term_end'], 'annual_premium' => $annual];
            }
        }
        [$claims, $breakdown] = $this->claims(null);
        $high = count(array_filter($matrix['recommendations'], fn ($r) => $r['priority'] === 'high'));

        return [
            'highlights' => [['Active policies', (string) count($active)], ['Annual premiums', $this->m($premium)], ['Coverage gaps', (string) $matrix['summary']['gap']],
                ['High-priority items', (string) $high], ['Open claims', (string) count(array_filter($claims, fn ($c) => ! in_array($c['stage'], ['closed', 'denied', 'withdrawn'], true)))]],
            'sections' => [
                'recommendations' => ['title' => 'Gaps & recommendations', 'note' => 'Rules of thumb to discuss with your agent, not advice.', 'rows' => array_map(fn ($r) => ['priority' => $r['priority'], 'area' => $r['area'],
                    'recommendation' => $r['title'], 'detail' => $r['detail'], 'about' => $r['subject']['name'] ?? null], $matrix['recommendations'])],
                'excluded' => ['title' => 'Recommendations marked not needed', 'rows' => array_map(fn ($r) => ['area' => $r['area'], 'recommendation' => $r['title'], 'why' => $r['note'] ?? null], $matrix['excluded'])],
                'coverage_matrix' => ['title' => 'Coverage matrix', 'note' => $matrix['note'], 'rows' => $cells],
                'policies' => ['title' => 'Active policies', 'rows' => $policies],
                'renewals' => ['title' => 'Renewals in the next 120 days', 'rows' => $renewals],
                'claims' => ['title' => 'Claims', 'rows' => $claims],
                'claim_breakdown' => ['title' => 'Claim breakdowns', 'rows' => $breakdown],
            ],
            'methodology' => 'Read from the policies and coverage lines on file as of '.$asOf.'. A gap can mean the coverage is missing or only not recorded. Claim payouts are worksheets from recorded figures, not carrier settlements.',
        ];
    }

    private function insurer(string $asOf): array
    {
        $sched = array_values(array_filter((new InsuranceService)->schedule($this->ctx), fn ($p) => $p['status'] === 'active'));
        $nw = app(NetWorthService::class);
        $policies = [];
        $lines = [];
        foreach ($sched as $p) {
            $policies[] = ['policy' => $p['name'], 'kind' => $p['kind'], 'carrier' => $p['carrier'], 'policy_number' => $this->mask($p['policy_number_last4'] ? '••'.$p['policy_number_last4'] : null, 'account_numbers'),
                'term_start' => $p['term_start'], 'term_end' => $p['term_end'], 'annual_premium' => $this->annualPremium($p['premium'], $p['premium_frequency']), 'deductible' => $p['deductible']];
            foreach ($p['coverages'] ?? [] as $c) {
                if (! empty($c['placeholder'])) {
                    continue;
                }
                $lines[] = ['policy' => $p['name'], 'coverage' => $c['coverage'], 'line' => $c['line_kind'] ?? 'coverage', 'limit' => $c['limit_amount'] ?? null, 'sublimit' => $c['sublimit'] ?? null,
                    'deductible' => $c['deductible'] ?? null, 'valuation' => $c['valuation_basis'] ?? null, 'insured_item' => $c['subject_name'] ?? null];
            }
        }
        $props = $this->ctx->canAny('real_estate') ? $this->list('properties', fn ($q) => $q->whereNull('archived_at')->where('status', 'owned')->orderBy('name')) : [];
        $propRows = array_map(fn ($p) => ['property' => $p['name'], 'kind' => $p['kind'], 'address' => $this->mask($p['normalized_address'] ?? $p['address_line'] ?? null, 'addresses'),
            'city' => $p['city'] ?? null, 'state' => $p['state'] ?? null, 'year_built' => $p['year_built'] ?? null, 'living_area_sqft' => $p['living_area_sqft'] ?? null,
            'flood_zone' => $p['flood_zone'] ?? null, 'replacement_value' => $nw->valuation('property', $p['id'], $asOf, 'replacement')[0]], $props);
        $contents = [];
        if ($props) {
            $names = array_column($props, 'name', 'id');
            foreach ((new HomeSystemService($this->ctx))->classTotals(array_keys($names)) as $pid => $classes) {
                foreach ($classes as $class => $value) {
                    $contents[] = ['property' => $names[$pid] ?? '—', 'coverage_class' => $class, 'replacement_cost' => $value];
                }
            }
        }
        $assets = $this->ctx->canAny('assets') ? $this->list('assets', fn ($q) => $q->whereNull('archived_at')->where('status', 'owned')->orderBy('kind')->orderBy('name')) : [];
        $valuables = [];
        $vehicles = [];
        foreach ($assets as $a) {
            if (in_array($a['kind'], self::VEHICLE_KINDS, true)) {
                $vehicles[] = ['vehicle' => $a['name'], 'kind' => $a['kind'], 'year' => $a['model_year'] ?? null, 'make' => $a['make'] ?? null, 'model' => $a['model'] ?? null,
                    'vin_or_serial' => $this->mask($a['serial_number'] ?? null, 'identity'), 'value' => $nw->valuation('asset', $a['id'], $asOf)[0]];
            } elseif (in_array($a['kind'], self::VALUABLE_KINDS, true)) {
                [$ins, , $appraised] = $nw->valuation('asset', $a['id'], $asOf, 'insurance');
                $valuables[] = ['item' => $a['name'], 'kind' => $a['kind'], 'serial' => $this->mask($a['serial_number'] ?? null, 'identity'),
                    'insured_value' => $ins ?? $nw->valuation('asset', $a['id'], $asOf, 'replacement')[0] ?? $nw->valuation('asset', $a['id'], $asOf)[0], 'appraised_on' => $appraised];
            }
        }
        [$claims] = $this->claims(now()->subYears(5)->toDateString());

        return [
            'highlights' => [['Policies', (string) count($policies)], ['Properties', (string) count($propRows)], ['Valuables', (string) count($valuables)], ['Vehicles & watercraft', (string) count($vehicles)],
                ['Claims, last 5 years', (string) count($claims)]],
            'sections' => [
                'policies' => ['title' => 'Policies in force', 'rows' => $policies],
                'coverage_lines' => ['title' => 'Coverage lines', 'rows' => $lines],
                'properties' => ['title' => 'Properties', 'rows' => $propRows],
                'home_contents' => ['title' => 'Recorded home systems and contents by coverage class', 'note' => 'Replacement cost from the home inventory.', 'rows' => $contents],
                'valuables' => ['title' => 'Valuables (jewelry, art, collections)', 'rows' => $valuables],
                'vehicles' => ['title' => 'Vehicles & watercraft', 'rows' => $vehicles],
                'loss_history' => ['title' => 'Loss history (5 years)', 'rows' => array_map(fn ($c) => array_intersect_key($c, array_flip(['loss_date', 'policy', 'cause', 'description', 'stage', 'claimed', 'paid'])), $claims)],
            ],
            'methodology' => 'Prepared for insurance review. Tax, beneficiary and identity data are excluded by default.',
        ];
    }

    /** Claims (loss date on or after $since) with their worksheet totals, and every breakdown line. */
    private function claims(?string $since): array
    {
        if (! $this->ctx->canAny('insurance')) {
            return [[], []];
        }
        $svc = new ClaimService($this->ctx);
        $claims = [];
        $lines = [];
        foreach ($this->list('insurance_claims', fn ($q) => $q->whereNull('archived_at')->when($since, fn ($q) => $q->where('loss_date', '>=', $since))->orderByDesc('loss_date')) as $c) {
            $w = $svc->worksheet($c['id']);
            $t = $w['totals'];
            $claims[] = ['loss_date' => $c['loss_date'], 'policy' => $w['policy']['name'] ?? '—', 'about' => $w['subject']['name'] ?? null, 'cause' => $c['cause'] ?? null,
                'description' => $c['description'], 'claim_number' => $this->mask($c['claim_number'] ?? null, 'account_numbers'), 'stage' => $c['stage'] ?? $c['status'],
                'claimed' => $t['loss'], 'covered' => $t['covered_after_limits'], 'deductible' => $t['deductible'],
                'expected_payout' => $t['basis'] === 'breakdown' && ! Dec::cmp($t['pending'], '0') ? $t['expected_payout'] : $t['potential_payout'], 'paid' => $t['paid'],
                'outstanding' => $t['outstanding'], 'out_of_pocket' => $t['out_of_pocket']];
            foreach ($w['items'] as $i) {
                $lines[] = ['claim' => $c['description'], 'item' => $i['description'], 'category' => $i['category'], 'coverage' => $i['line']['coverage'] ?? null,
                    'claimed' => $i['claimed_amount'], 'covered' => $i['approved_effective'], 'depreciation' => $i['depreciation'], 'decision' => $i['decision'] ?? 'pending', 'reason' => $i['reason'] ?? null];
            }
        }

        return [$claims, $lines];
    }

    // ---------------------------------------------------------------- Tax & work

    private function cpa(array $p, int $year): array
    {
        $unit = null;
        if ($this->ctx->canAny('tax')) {
            $units = $this->list('tax_units', fn ($q) => $q->where('tax_year', $year)->whereNull('archived_at')->orderBy('name'));
            $unit = collect($units)->firstWhere('id', $p['tax_unit_id'] ?? '') ?? ($units[0] ?? null);
        }
        $run = $unit ? $this->ctx->constrain(DB::table('tax_runs'), 'tax', 'read', 'tax_year')->where('tax_unit_id', $unit['id'])->where('tax_year', $year)->where('kind', 'return')
            ->whereNotIn('status', ['pending', 'failed'])->orderByDesc('created_at')->first() : null;
        $lines = $run ? array_map(fn ($l) => ['jurisdiction' => $l['jurisdiction'], 'form' => $l['form'], 'line' => $l['line'], 'label' => $l['label'], 'amount' => $l['value'], 'rule' => $l['rule']], json_decode((string) $run->lines, true) ?: []) : [];
        $issues = $run ? array_map(fn ($i) => ['severity' => $i['severity'] ?? '', 'code' => $i['code'] ?? '', 'message' => $i['message'] ?? ''], json_decode((string) $run->issues, true) ?: []) : [];
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";
        $in = fn (string $col) => fn ($q) => $q->whereNull('archived_at')->whereBetween($col, [$from, $to])->orderBy($col);

        $payroll = [];
        $gross = '0';
        if ($this->ctx->canAny('compensation')) {
            foreach ($this->list('payroll_snapshots', fn ($q) => $q->where('status', 'approved')->whereBetween('pay_date', [$from, $to])->orderBy('pay_date')) as $s) {
                $payroll[] = ['pay_date' => $s['pay_date'], 'employer' => $this->ref('employments', $s['employment_id']), 'person' => $this->ref('persons', $s['person_id'] ?? null),
                    'run' => $s['run_kind'] ?? null, 'gross' => $s['gross'], 'net' => $s['net']] + array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, (array) ($s['current'] ?? []));
                $gross = Dec::add($gross, (string) $s['gross']);
            }
        }
        $equity = $this->ctx->canAny('compensation') ? array_map(fn ($e) => ['grant' => $this->ref('equity_grants', $e['grant_id']), 'kind' => $e['kind'], 'date' => $e['event_date'], 'units' => $e['units'] ?? null,
            'fmv' => $e['fmv'] ?? null, 'price' => $e['price'] ?? null, 'ordinary_income' => $e['ordinary_income'] ?? null, 'tax_withheld' => $e['tax_withheld'] ?? null, 'proceeds' => $e['proceeds'] ?? null],
            $this->list('equity_events', $in('event_date'))) : [];
        $re = $this->ctx->canAny('real_estate');
        $stays = $re ? array_map(fn ($s) => ['property' => $this->ref('properties', $s['property_id']), 'check_in' => $s['check_in'], 'check_out' => $s['check_out'] ?? null, 'kind' => $s['kind'] ?? null,
            'gross_rent' => $s['gross_rent'] ?? null, 'cleaning_fee' => $s['cleaning_fee'] ?? null, 'platform_fee' => $s['platform_fee'] ?? null, 'payout' => $s['payout'] ?? null, 'cancelled' => ! empty($s['cancelled']) ? 'Yes' : null],
            $this->list('property_stays', $in('check_in'))) : [];
        $uselog = $re ? array_map(fn ($u) => ['property' => $this->ref('properties', $u['property_id']), 'date' => $u['log_date'], 'kind' => $u['kind'] ?? null, 'hours' => $u['hours'] ?? null,
            'participant' => $this->ref('persons', $u['participant_person_id'] ?? null), 'activity' => $u['activity'] ?? null], $this->list('property_use_logs', $in('log_date'))) : [];
        $expenses = $re ? array_map(fn ($e) => ['property' => $this->ref('properties', $e['property_id']), 'date' => $e['incurred_on'], 'category' => $e['category'], 'treatment' => $e['treatment'] ?? null,
            'amount' => $e['amount'], 'notes' => $e['notes'] ?? null], $this->list('property_expenses', $in('incurred_on'))) : [];
        $ptax = $re ? array_map(fn ($t) => ['property' => $this->ref('properties', $t['property_id']), 'quarter' => $t['quarter'], 'due' => $t['due_on'], 'billed' => $t['amount'] ?? null,
            'status' => $t['status'] ?? null, 'paid_on' => $t['paid_on'] ?? null, 'paid' => $t['paid_amount'] ?? null], $this->list('property_tax_installments', fn ($q) => $q->whereNull('archived_at')->where('tax_year', $year)->orderBy('due_on'))) : [];
        $improvements = $re ? array_map(fn ($i) => ['property' => $this->ref('properties', $i['property_id']), 'placed_in_service' => $i['placed_in_service_on'], 'description' => $i['description'],
            'kind' => $i['kind'] ?? null, 'method' => $i['method'] ?? null, 'recovery_years' => $i['recovery_years'] ?? null, 'cost' => $i['cost']], $this->list('property_improvements', $in('placed_in_service_on'))) : [];
        $donations = [];
        $given = '0';
        if ($this->ctx->canAny('tax')) {
            foreach ($this->list('charitable_donations', fn ($q) => $q->whereNull('archived_at')->where('tax_year', $year)->orderBy('donated_on')) as $d) {
                $donations[] = ['date' => $d['donated_on'] ?? null, 'charity' => $d['charity_name'] ?? null, 'kind' => $d['kind'] ?? null, 'value' => $d['total_value'] ?? null,
                    'cost_basis' => $d['cost_basis'] ?? null, 'receipt' => ! empty($d['acknowledgment']) ? 'Yes' : 'Missing', 'appraisal' => ! empty($d['appraisal']) ? 'Yes' : null];
                $given = Dec::add($given, (string) ($d['total_value'] ?? '0'));
            }
        }
        $deductions = [];
        $deductible = '0';
        if ($this->ctx->canAny('ledger')) {
            foreach ($this->list('transactions', fn ($q) => $q->whereNull('archived_at')->where('tax_candidate', true)->whereBetween('posted_on', [$from, $to])->orderBy('posted_on')) as $t) {
                $deductions[] = ['date' => $t['posted_on'], 'description' => $t['description'] ?? null, 'amount' => $t['amount'], 'tax_category' => $t['tax_category'] ?? null,
                    'business_purpose' => $t['business_purpose'] ?? null, 'entity' => $this->ref('legal_entities', $t['entity_id'] ?? null)];
                $deductible = Dec::add($deductible, Dec::abs((string) $t['amount']));
            }
        }
        $payments = $unit ? array_map(fn ($t) => ['jurisdiction' => $t['jurisdiction'], 'kind' => $t['kind'], 'installment' => $t['installment'] ?? null, 'due' => $t['due_on'] ?? null,
            'paid_on' => $t['paid_on'] ?? null, 'amount' => $t['amount'], 'status' => $t['status'] ?? null], $this->list('tax_payments', fn ($q) => $q->where('tax_unit_id', $unit['id'])->whereNull('archived_at')->orderBy('due_on'))) : [];
        $docs = $this->ctx->canAny('tax') ? array_map(fn ($d) => ['form' => $d['form'], 'payer' => $d['payer'] ?? null, 'person' => $this->ref('persons', $d['person_id'] ?? null), 'status' => $d['status'] ?? null,
            'corrected' => ! empty($d['corrected']) ? 'Yes' : null], $this->list('tax_documents', fn ($q) => $q->where('tax_year', $year)->whereNull('archived_at')->orderBy('form'))) : [];
        $accounts = $this->ctx->canAny('compensation') ? array_map(fn ($b) => ['employer' => $this->ref('employments', $b['employment_id']), 'kind' => $b['kind'], 'plan' => $b['name'], 'provider' => $b['provider'] ?? null,
            'employee_cost' => $b['employee_cost'] ?? null, 'employer_cost' => $b['employer_cost'] ?? null, 'frequency' => $b['cost_frequency'] ?? null, 'amount' => $b['amount'] ?? null],
            $this->list('employment_benefits', fn ($q) => $q->whereNull('archived_at')->whereIn('kind', ['hsa', 'fsa', 'dependent_care_fsa', 'retirement_plan', 'espp', 'commuter', 'tuition']))) : [];
        $claimPay = $this->ctx->canAny('insurance') ? array_map(fn ($c) => ['claim' => $this->ref('insurance_claims', $c['claim_id']), 'paid_on' => $c['paid_on'], 'kind' => $c['kind'], 'amount' => $c['amount'], 'payer' => $c['payer'] ?? null],
            $this->list('claim_payments', $in('paid_on'))) : [];

        return [
            'highlights' => [['Tax year', (string) $year], ['Tax unit', $unit['name'] ?? 'None'], ['Return run', $run ? ucfirst((string) $run->status) : 'None'], ['Approved payroll (gross)', $this->m($gross)],
                ['Charitable gifts', $this->m($given)], ['Deduction candidates', $this->m($deductible)]],
            'sections' => [
                'return_line_crosswalk' => ['title' => 'Return line crosswalk', 'rows' => $lines],
                'open_issues' => ['title' => 'Open issues from the run', 'rows' => $issues],
                'tax_documents' => ['title' => 'Tax forms on file', 'rows' => $docs],
                'payroll' => ['title' => 'Approved paychecks', 'rows' => $payroll],
                'equity_events' => ['title' => 'Equity events', 'rows' => $equity],
                'tax_advantaged_benefits' => ['title' => 'HSA, FSA, retirement and other pre-tax benefits', 'rows' => $accounts],
                'rental_stays' => ['title' => 'Rental stays', 'rows' => $stays],
                'rental_use_log' => ['title' => 'Personal use and participation log', 'rows' => $uselog],
                'property_expenses' => ['title' => 'Property expenses', 'rows' => $expenses],
                'property_tax' => ['title' => 'Property tax installments', 'rows' => $ptax],
                'improvements' => ['title' => 'Improvements placed in service', 'rows' => $improvements],
                'charitable_donations' => ['title' => 'Charitable donations', 'rows' => $donations],
                'deduction_candidates' => ['title' => 'Deduction candidates from transactions', 'rows' => $deductions],
                'tax_payments' => ['title' => 'Estimated and extension payments', 'rows' => $payments],
                'insurance_claim_payments' => ['title' => 'Insurance claim payments received', 'note' => 'For casualty loss and basis adjustments.', 'rows' => $claimPay],
            ],
            'runs' => $run ? ['tax_run' => $run->id, 'status' => $run->status, 'input_hash' => $run->input_hash] : [],
            'methodology' => $run ? 'Tax run '.$run->id.' ('.$run->status.'), engine '.$run->engine_version.'. Lines trace to rule IDs and source facts in the application.' : 'No completed tax run for this year; supporting schedules only.',
        ];
    }

    private function benefits(): array
    {
        $jobs = $this->list('employments', fn ($q) => $q->whereNull('archived_at')->orderByDesc('start_on'));
        $periods = ['weekly' => 52, 'biweekly' => 26, 'semimonthly' => 24, 'monthly' => 12, 'annual' => 1];
        $byJob = array_column($jobs, null, 'id');
        $annual = function (?string $v, ?string $freq, ?array $job) use ($periods) {
            if ($v === null || $v === '') {
                return null;
            }
            $n = match ($freq) {
                'monthly' => 12, 'annual' => 1, default => $periods[$job['pay_frequency'] ?? 'semimonthly'] ?? 24
            };

            return Dec::round(Dec::mul((string) $v, (string) $n), 2);
        };
        $rows = [];
        $emp = '0';
        $er = '0';
        foreach ($this->list('employment_benefits', fn ($q) => $q->whereNull('archived_at')->orderBy('employment_id')->orderBy('kind')) as $b) {
            $job = $byJob[$b['employment_id']] ?? null;
            $e = $annual($b['employee_cost'] ?? null, $b['cost_frequency'] ?? null, $job);
            $c = $annual($b['employer_cost'] ?? null, $b['cost_frequency'] ?? null, $job);
            $current = ! ($b['end_on'] ?? null) || $b['end_on'] >= now()->toDateString();
            $rows[] = ['employer' => $job['employer_name'] ?? '—', 'kind' => $b['kind'], 'plan' => $b['name'], 'provider' => $b['provider'] ?? null, 'coverage' => $b['coverage_level'] ?? null,
                'employee_cost_per_year' => $e, 'employer_cost_per_year' => $c, 'benefit' => $b['amount_text'] ?? ($b['amount'] ?? null), 'starts' => $b['start_on'] ?? null, 'ends' => $b['end_on'] ?? null];
            if ($current) {
                $emp = Dec::add($emp, $e ?? '0');
                $er = Dec::add($er, $c ?? '0');
            }
        }
        $policies = $this->ctx->canAny('insurance') ? array_values(array_filter((new InsuranceService)->schedule($this->ctx), fn ($p) => $p['employer_sponsored'] && $p['status'] === 'active')) : [];

        return [
            'highlights' => [['Jobs', (string) count($jobs)], ['Benefits', (string) count($rows)], ['Your cost per year', $this->m($emp)], ['Employer cost per year', $this->m($er)]],
            'sections' => [
                'jobs' => ['title' => 'Jobs', 'rows' => array_map(fn ($j) => ['employer' => $j['employer_name'] ?? null, 'person' => $this->ref('persons', $j['person_id'] ?? null), 'title' => $j['title'] ?? null,
                    'kind' => $j['kind'] ?? null, 'started' => $j['start_on'] ?? null, 'ended' => $j['end_on'] ?? null, 'base_salary' => $j['base_salary'] ?? null, 'pay_frequency' => $j['pay_frequency'] ?? null], $jobs)],
                'benefits' => ['title' => 'Benefits', 'note' => 'Per-paycheck costs are annualized with the job’s pay frequency.', 'rows' => $rows],
                'employer_insurance' => ['title' => 'Insurance through an employer', 'rows' => array_map(fn ($p) => ['policy' => $p['name'], 'employer' => $p['employer'] ?? null, 'kind' => $p['kind'], 'carrier' => $p['carrier'],
                    'face_amount' => $p['face_amount'], 'deductible' => $p['deductible'], 'annual_premium' => $this->annualPremium($p['premium'], $p['premium_frequency']), 'ends_with_job' => $p['employment_end_on'] ?? null], $policies)],
            ],
            'methodology' => 'Totals count benefits in effect today. Insurance through an employer usually ends with the job; check conversion and portability before leaving.',
        ];
    }

    private function wealthBridge(int $year): array
    {
        $snap = $this->ctx->constrain(DB::table('annual_snapshots'), 'ledger', 'read')->where('year', $year)->whereIn('status', ['closed', 'draft'])->orderByDesc('version')->first();
        if (! $snap) {
            throw new ApiError('not_ready', "Build the {$year} year-close snapshot first.");
        }
        $bridge = json_decode((string) $snap->bridge, true) ?: [];
        $data = json_decode((string) $snap->data, true) ?: [];
        $summary = array_diff_key($data, ['income' => 1, 'by_category' => 1]);

        return [
            'highlights' => array_values(array_filter([['Year', (string) $year], isset($summary['opening_net_worth']) ? ['Opening net worth', $this->m($summary['opening_net_worth'])] : null,
                isset($summary['closing_net_worth']) ? ['Closing net worth', $this->m($summary['closing_net_worth'])] : null, ['Snapshot', ucfirst((string) $snap->status).' v'.$snap->version]])),
            'sections' => [
                'bridge' => ['title' => 'Wealth bridge', 'rows' => array_map(fn ($k, $v) => ['component' => $k, 'amount' => $v], array_keys($bridge), $bridge)],
                'income' => ['title' => 'Income', 'rows' => array_map(fn ($k, $v) => ['category' => $k, 'amount' => $v], array_keys($data['income'] ?? []), $data['income'] ?? [])],
                'summary' => ['title' => 'Summary', 'rows' => array_map(fn ($k, $v) => ['measure' => $k, 'value' => is_array($v) ? json_encode($v) : $v], array_keys($summary), $summary)],
            ],
            'runs' => ['annual_snapshot' => $snap->id, 'version' => $snap->version, 'status' => $snap->status],
        ];
    }

    private function retirement(array $p): array
    {
        $q = $this->ctx->constrain(DB::table('plan_scenarios'), 'planning', 'read')->whereNull('archived_at');
        $sc = ! empty($p['scenario_id']) ? (clone $q)->where('id', $p['scenario_id'])->first() : (clone $q)->orderByDesc('is_baseline')->orderByDesc('updated_at')->first();
        if (! $sc) {
            throw ApiError::notFound('Scenario not found.');
        }
        $runs = DB::table('plan_runs')->where('scenario_id', $sc->id)->where('status', 'completed')->orderByDesc('created_at')->get()->unique('kind');
        $det = $runs->firstWhere('kind', 'deterministic');
        $years = $det ? array_map(fn ($y) => ['year' => $y['year'], 'income' => round(($y['wages'] ?? 0) + ($y['social_security'] ?? 0), 2), 'spending' => round(($y['essential_spending'] ?? 0) + ($y['discretionary_spending'] ?? 0) + ($y['healthcare'] ?? 0), 2),
            'taxes' => $y['total_tax'] ?? null, 'withdrawals' => round(array_sum($y['withdrawals'] ?? []), 2), 'ending_liquid' => $y['ending_liquid'] ?? null, 'net_worth' => $y['net_worth'] ?? null,
            'shortfall' => $y['shortfall'] ?? null], json_decode((string) $det->years, true) ?: []) : [];
        $mc = $runs->firstWhere('kind', 'montecarlo');
        $mcs = $mc ? (json_decode((string) $mc->summary, true) ?: []) : [];
        $assumptions = [];
        foreach ($this->flatten(json_decode((string) $sc->assumptions, true) ?: []) as $k => $v) {
            $assumptions[] = ['assumption' => $k, 'value' => $v];
        }

        return [
            'highlights' => array_values(array_filter([['Scenario', (string) $sc->name], $mc ? ['Probability of success', isset($mcs['probability_success']) ? round($mcs['probability_success'] * 100).'%' : '—'] : null,
                $years ? ['Last projected year', (string) end($years)['year']] : null, $years ? ['Ending net worth', $this->m((string) end($years)['net_worth'])] : null])),
            'sections' => [
                'projection' => ['title' => 'Projection by year (planning estimate; floats)', 'rows' => $years],
                'monte_carlo' => ['title' => 'Monte Carlo', 'rows' => $mc ? [['probability_success' => $mcs['probability_success'] ?? null, 'probability_essential_covered' => $mcs['probability_essential_covered'] ?? null, 'paths' => $mc->paths, 'seed' => $mc->seed]] : []],
                'assumptions' => ['title' => 'Assumptions', 'rows' => $assumptions],
            ],
            'runs' => $runs->pluck('id', 'kind')->all(),
            'methodology' => 'Projection results are conditional on the scenario assumptions recorded in each run manifest. Planning projections use floating-point math.',
        ];
    }

    // ---------------------------------------------------------------- Estate & household

    private function beneficiaries(): array
    {
        $rows = $this->list('beneficiary_designations', fn ($q) => $q->whereNull('archived_at')->orderBy('subject_type')->orderBy('subject_id')->orderBy('tier'));
        $covered = array_flip(array_map(fn ($b) => $b['subject_type'].':'.$b['subject_id'], $rows));
        $missing = [];
        if ($this->ctx->canAny('ledger')) {
            foreach ($this->list('accounts', fn ($q) => $q->whereNull('archived_at')->where('status', 'open')->whereIn('kind', ['ira', 'roth_ira', 'sep_ira', 'solo_401k', '401k', 'roth_401k', '403b', '457b', 'hsa', 'brokerage'])) as $a) {
                isset($covered['account:'.$a['id']]) || $missing[] = ['kind' => 'Account', 'name' => $a['name'], 'type' => $a['kind'], 'institution' => $a['institution'] ?? null];
            }
        }
        if ($this->ctx->canAny('insurance')) {
            foreach ($this->list('insurance_policies', fn ($q) => $q->whereNull('archived_at')->where('status', 'active')->whereIn('kind', ['term_life', 'whole_life', 'universal_life', 'variable_life', 'permanent_life', 'group_life'])) as $p) {
                isset($covered['policy:'.$p['id']]) || $missing[] = ['kind' => 'Policy', 'name' => $p['name'], 'type' => $p['kind'], 'institution' => $p['carrier'] ?? null];
            }
        }
        $stale = 0;
        $out = array_map(function ($b) use (&$stale) {
            $old = ! $b['verified_on'] || $b['verified_on'] < now()->subYears(3)->toDateString();
            $stale += $old ? 1 : 0;

            return ['account_or_policy' => $this->subject($b['subject_type'], $b['subject_id']), 'type' => $b['subject_type'], 'beneficiary' => $b['beneficiary_label'] ?: $this->subject($b['beneficiary_type'], $b['beneficiary_id'] ?? null),
                'beneficiary_type' => $b['beneficiary_type'], 'tier' => $b['tier'] ?? null, 'share_pct' => Dec::round(Dec::mul((string) $b['share_fraction'], '100'), 2), 'per_stirpes' => ! empty($b['per_stirpes']) ? 'Yes' : 'No',
                'verified_on' => $b['verified_on'] ?? null, 'review' => $old ? 'Confirm with the institution' : null];
        }, in_array('beneficiaries', $this->redactions, true) ? [] : $rows);

        return [
            'highlights' => [['Designations', (string) count($out)], ['Not verified in 3 years', (string) $stale], ['Accounts & policies with none', (string) count($missing)]],
            'sections' => [
                'designations' => ['title' => 'Beneficiary designations', 'rows' => $out],
                'missing' => ['title' => 'Retirement accounts and life policies without a designation on file', 'rows' => $missing],
            ],
        ];
    }

    private function counsel(): array
    {
        $entities = $this->list('legal_entities', fn ($q) => $q->whereNull('archived_at')->orderBy('name'));
        $estateDocs = $this->list('estate_documents', fn ($q) => $q->whereNull('archived_at')->orderBy('person_id'));
        $bens = in_array('beneficiaries', $this->redactions, true) ? [] : $this->list('beneficiary_designations', fn ($q) => $q->whereNull('archived_at'));
        $title = $this->ctx->canAny('household') ? $this->list('ownership_interests', fn ($q) => $q->whereNull('archived_at')->where('basis', 'legal_title')) : [];
        $roles = $this->list('authority_roles', fn ($q) => $q->whereNull('archived_at')->orderBy('kind')->orderBy('order'));
        $trusts = $this->list('trust_details', fn ($q) => $q->whereNull('archived_at'));
        $run = $this->ctx->constrain(DB::table('estate_runs'), 'estate', 'read')->where('status', 'completed')->orderByDesc('created_at')->first();
        $unresolved = $run ? array_map(fn ($u) => ['code' => $u['code'] ?? '', 'message' => $u['message'] ?? ''], json_decode((string) $run->unresolved, true) ?: []) : [];
        $due = array_filter($estateDocs, fn ($d) => ! empty($d['review_due_on']) && $d['review_due_on'] <= now()->addDays(90)->toDateString());

        return [
            'highlights' => [['Entities & trusts', (string) count($entities)], ['Estate documents', (string) count($estateDocs)], ['Fiduciary roles', (string) count($roles)], ['Reviews due (90 days)', (string) count($due)],
                ['Open items from the model', (string) count($unresolved)]],
            'sections' => [
                'estate_documents' => ['title' => 'Estate documents', 'rows' => array_map(fn ($d) => ['document' => $d['title'], 'kind' => $d['kind'], 'person' => $this->ref('persons', $d['person_id'] ?? null),
                    'entity' => $this->ref('legal_entities', $d['entity_id'] ?? null), 'executed' => $d['executed_on'] ?? null, 'review_due' => $d['review_due_on'] ?? null, 'original_location' => $d['original_location'] ?? null,
                    'witnessed' => $d['witness_status'] ?? null, 'notarized' => $d['notary_status'] ?? null, 'status' => $d['status'] ?? null], $estateDocs)],
                'fiduciary_roles' => ['title' => 'Guardians, executors, trustees and agents', 'rows' => array_map(fn ($r) => ['role' => $r['kind'], 'holder' => $this->ref('persons', $r['holder_person_id'] ?? null) !== '—' ? $this->ref('persons', $r['holder_person_id']) : $this->ref('contacts', $r['holder_contact_id'] ?? null),
                    'for' => $this->subject($r['subject_type'] ?? null, $r['subject_id'] ?? null), 'order' => $r['order'] ?? null, 'from' => $r['effective_from'] ?? null, 'to' => $r['effective_to'] ?? null], $roles)],
                'entities' => ['title' => 'Entities and trusts', 'rows' => array_map(fn ($e) => ['entity' => $e['name'], 'kind' => $e['kind'], 'jurisdiction' => $e['jurisdiction'] ?? null, 'formed' => $e['formed_on'] ?? null,
                    'tax_classification' => $e['tax_classification'] ?? null, 'status' => $e['status'] ?? null], $entities)],
                'trusts' => ['title' => 'Trust terms', 'rows' => array_map(fn ($t) => ['trust' => $this->ref('legal_entities', $t['entity_id']), 'type' => $t['trust_type'], 'revocable' => ! empty($t['revocable']) ? 'Yes' : 'No',
                    'grantor_trust' => ! empty($t['grantor_trust']) ? 'Yes' : 'No', 'governing_law' => $t['governing_law'] ?? null, 'funding' => $t['funding_status'] ?? null, 'gst_exempt' => ! empty($t['gst_exempt']) ? 'Yes' : null], $trusts)],
                'beneficiary_designations' => ['title' => 'Beneficiary designations', 'rows' => array_map(fn ($b) => ['account_or_policy' => $this->subject($b['subject_type'], $b['subject_id']),
                    'beneficiary' => $b['beneficiary_label'] ?: $this->subject($b['beneficiary_type'], $b['beneficiary_id'] ?? null), 'tier' => $b['tier'] ?? null,
                    'share_pct' => Dec::round(Dec::mul((string) $b['share_fraction'], '100'), 2), 'per_stirpes' => ! empty($b['per_stirpes']) ? 'Yes' : 'No', 'verified_on' => $b['verified_on'] ?? null], $bens)],
                'title_and_ownership' => ['title' => 'Legal title', 'rows' => array_map(fn ($o) => ['asset' => $this->subject($o['subject_type'], $o['subject_id']), 'owner' => $this->subject($o['owner_type'], $o['owner_id']),
                    'share_pct' => Dec::round(Dec::mul((string) $o['fraction'], '100'), 2), 'title_form' => $o['title_form'] ?? null, 'capacity' => $o['capacity'] ?? null, 'since' => $o['effective_from'] ?? null], $title)],
                'unresolved_items' => ['title' => 'Items for counsel from the latest estate model', 'rows' => $unresolved],
            ],
            'runs' => $run ? ['estate_run' => $run->id] : [],
            'methodology' => 'Workpapers for counsel. The application does not determine enforceability or construe documents.',
        ];
    }

    private function emergency(array $p): array
    {
        $q = $this->ctx->constrain(DB::table('emergency_binders'), 'governance', 'read')->whereNull('archived_at');
        $binder = ! empty($p['binder_id']) ? (clone $q)->where('id', $p['binder_id'])->first() : (clone $q)->orderBy('created_at')->first();
        if (! $binder) {
            throw ApiError::notFound('Create an emergency binder on the Governance page first.');
        }
        $c = json_decode((string) $binder->contents, true) ?: [];
        $ids = fn (string $k) => (array) ($c[$k] ?? []) ?: ['-'];
        $contacts = array_map(fn ($r) => ['name' => $r['name'], 'role' => $r['kind'], 'organization' => $r['organization'] ?? null, 'phone' => $r['phone'] ?? null, 'email' => $r['email'] ?? null],
            $this->list('contacts', fn ($q) => $q->whereIn('id', $ids('contact_ids'))));
        $policies = $this->ctx->canAny('insurance') ? array_map(fn ($r) => ['policy' => $r['name'], 'kind' => $r['kind'], 'carrier' => $r['carrier'] ?? null, 'agent' => $r['agent'] ?? null,
            'policy_number' => $this->mask(isset($r['policy_number_last4']) ? '••'.$r['policy_number_last4'] : null, 'account_numbers'), 'renews' => $r['term_end'] ?? null, 'face_amount' => $r['face_amount'] ?? null],
            $this->list('insurance_policies', fn ($q) => $q->whereIn('id', $ids('policy_ids')))) : [];
        $accounts = $this->ctx->canAny('ledger') ? array_map(fn ($r) => ['account' => $r['name'], 'institution' => $r['institution'] ?? null, 'kind' => $r['kind'], 'last4' => $this->mask($r['mask'] ?? null, 'account_numbers')],
            $this->list('accounts', fn ($q) => $q->whereIn('id', $ids('account_ids')))) : [];
        $estate = $this->ctx->canAny('estate') ? array_map(fn ($r) => ['document' => $r['title'], 'kind' => $r['kind'], 'executed' => $r['executed_on'] ?? null, 'original_location' => $r['original_location'] ?? null],
            $this->list('estate_documents', fn ($q) => $q->whereIn('id', $ids('estate_document_ids')))) : [];
        $docs = array_map(fn ($r) => ['document' => $r['title'], 'type' => $r['doc_type'] ?? null, 'original_location' => $r['original_location'] ?? null],
            $this->list('documents', fn ($q) => $q->whereIn('id', $ids('document_ids'))));
        $idDocs = $this->ctx->canAny('household') && ! in_array('identity', $this->redactions, true) ? array_map(fn ($d) => ['person' => $this->ref('persons', $d['person_id']), 'document' => $d['label'] ?: $d['kind'],
            'number' => isset($d['number_last4']) ? '••'.$d['number_last4'] : null, 'expires' => $d['expires_on'] ?? null, 'original_location' => $d['original_location'] ?? null],
            $this->list('person_documents', fn ($q) => $q->whereNull('archived_at')->whereIn('status', ['current', 'renewing'])->orderBy('person_id'))) : [];
        [$claims] = $this->claims(null);
        $open = array_values(array_filter($claims, fn ($x) => ! in_array($x['stage'], ['closed', 'denied', 'withdrawn'], true)));

        return [
            'highlights' => [['Binder', (string) $binder->name], ['Contacts', (string) count($contacts)], ['Policies', (string) count($policies)], ['Accounts', (string) count($accounts)]],
            'sections' => [
                'instructions' => ['title' => 'Instructions', 'rows' => [['instructions' => Confidential::open($binder->instructions)]]],
                'contacts' => ['title' => 'Who to call', 'rows' => $contacts],
                'policies' => ['title' => 'Insurance', 'rows' => $policies],
                'accounts' => ['title' => 'Accounts', 'rows' => $accounts],
                'estate_documents' => ['title' => 'Estate documents', 'rows' => $estate],
                'key_ids' => ['title' => 'IDs and vital records', 'rows' => $idDocs],
                'document_locations' => ['title' => 'Where documents are kept', 'rows' => $docs],
                'open_claims' => ['title' => 'Open insurance claims', 'rows' => array_map(fn ($x) => array_intersect_key($x, array_flip(['loss_date', 'policy', 'description', 'stage', 'claim_number', 'outstanding'])), $open)],
            ],
            'methodology' => 'Emergency binder "'.$binder->name.'". No balances or full account numbers are included.',
        ];
    }

    private function actionPlan(): array
    {
        $items = (new ActionItemService($this->ctx))->items();
        $cats = ActionItemService::CATEGORIES;
        $rows = array_map(fn ($i) => ['category' => $cats[$i['category'] ?? 'tasks'] ?? 'Other', 'urgency' => match ($i['urgency']) {
            'now' => 'Due now', 'soon' => 'Coming up', default => 'When you can'
        },
            'item' => $i['title'], 'due' => $i['due_on'], 'days_left' => $i['days_left'], 'about' => $i['subject']['label'] ?? null, 'detail' => $i['detail'], 'amount' => $i['amount']], $items);
        usort($rows, fn ($a, $b) => [array_search($a['category'], array_values($cats), true), $a['due'] ?? '9999'] <=> [array_search($b['category'], array_values($cats), true), $b['due'] ?? '9999']);
        $count = fn (string $u) => (string) count(array_filter($items, fn ($i) => $i['urgency'] === $u));

        return [
            'highlights' => [['Due now', $count('now')], ['Coming up', $count('soon')], ['When you can', $count('info')], ['Total', (string) count($items)]],
            'sections' => ['action_items' => ['title' => 'Action items', 'note' => 'Renewals, expirations, payments, filings, missing information, insurance gaps and decisions awaiting review. Snoozed items are left out.', 'rows' => $rows]],
        ];
    }

    // ---------------------------------------------------------------- Helpers

    /** Presented rows the reader may see (confidential fields opened, sensitive fields redacted). */
    private function list(string $type, ?callable $where = null): array
    {
        $def = Registry::get($type);
        if (! $def || ! $this->ctx->canAny($def['domain'])) {
            return [];
        }
        $q = $this->rs->query($def);
        $where && $where($q);

        return $q->limit(5000)->get()->map(fn ($r) => $this->rs->present($def, $r))->all();
    }

    private function ref(string $type, ?string $id): string
    {
        if (! $id) {
            return '—';
        }

        return $this->titles[$type.':'.$id] ??= (function () use ($type, $id) {
            try {
                $row = $this->rs->present($this->rs->definition($type), $this->rs->find($type, $id));

                return (string) ($row['_title'] ?? $row['name'] ?? $row['display_name'] ?? $row['employer_name'] ?? $row['description'] ?? $row['title'] ?? $row['label'] ?? '—');
            } catch (ApiError) {
                return '—';
            }
        })();
    }

    private function subject(?string $type, ?string $id): ?string
    {
        if (! $type || ! $id) {
            return null;
        }
        $table = Registry::SUBJECT_MAP[$type] ?? null;

        return $table ? $this->ref($table, $id) : null;
    }

    private function mask(?string $v, string $kind): ?string
    {
        return $v !== null && $v !== '' && in_array($kind, $this->redactions, true) ? '•••' : $v;
    }

    private function annualPremium(?string $premium, ?string $freq): ?string
    {
        if ($premium === null || $premium === '') {
            return null;
        }

        return Dec::round(Dec::mul((string) $premium, match ($freq) {
            'monthly' => '12', 'quarterly' => '4', 'semiannual' => '2', default => '1'
        }), 2);
    }

    private function m(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        $s = Dec::round(Dec::norm($v), 0);

        return (str_starts_with($s, '-') ? '−$' : '$').number_format((float) ltrim($s, '-'));
    }

    private function flatten(array $a, string $prefix = ''): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $key = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
            if (is_array($v) && $v && ! array_is_list($v)) {
                $out += $this->flatten($v, $key);
            } else {
                $out[$key] = is_array($v) ? json_encode($v) : $v;
            }
        }

        return $out;
    }
}

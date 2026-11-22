<?php

namespace App\Services\Tax;

use App\Services\Integrations\FinanceSyncService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/**
 * Assembles the runner tax input from canonical, approved facts visible to the initiator. Every item carries
 * fact references for line-level trace; gaps become explicit missing inputs, never silent zeros.
 */
final class TaxInputBuilder
{
    private array $missing = [];
    private array $assumptions = [];

    public function __construct(private readonly AccessContext $ctx) {}

    public function build(string $taxUnitId, array $overrides = []): array
    {
        $unit = $this->ctx->constrain(DB::table('tax_units'), 'tax', 'read', 'tax_year')->where('id', $taxUnitId)->first();
        if (! $unit) {
            throw ApiError::notFound('Tax unit not found.');
        }
        $year = (int) $unit->tax_year;
        $yearEnd = "{$year}-12-31";
        $personIds = array_values(array_filter([$unit->primary_person_id, $unit->spouse_person_id]));
        $persons = DB::table('persons')->whereIn('id', $personIds)->get()->keyBy('id');
        $people = [];
        foreach ($personIds as $pid) {
            $p = $persons[$pid] ?? null;
            $age = $p && $p->birth_date ? (int) floor((strtotime($yearEnd) - strtotime($p->birth_date)) / (365.2425 * 86400)) : 40;
            if (! $p || ! $p->birth_date) {
                $this->missing[] = 'Birth date missing for a taxpayer; age-based items (65+, senior deduction, catch-up) assume under 65.';
            }
            $people[] = ['id' => $pid, 'role' => $pid === $unit->primary_person_id ? 'primary' : 'spouse', 'age' => max(0, $age)];
        }
        $dependents = DB::table('tax_unit_dependents as d')->join('persons as p', 'p.id', '=', 'd.person_id')->where('d.tax_unit_id', $unit->id)->whereNull('d.archived_at')
            ->get(['d.*', 'p.birth_date'])->map(fn ($d) => [
                'id' => $d->person_id, 'age' => $d->birth_date ? (int) floor((strtotime($yearEnd) - strtotime($d->birth_date)) / (365.2425 * 86400)) : 10,
                'ctc' => (bool) $d->qualifies_ctc, 'odc' => (bool) $d->qualifies_odc, 'college_student' => (bool) $d->full_time_student,
            ])->all();

        $docs = $this->ctx->constrain(DB::table('tax_documents')->whereNull('archived_at')->where('status', 'approved')->where('tax_year', $year), 'tax', 'read', 'tax_year')
            ->where(fn ($q) => $q->whereIn('person_id', $personIds)->orWhereNull('person_id'))->get();
        // A corrected form supersedes the original.
        $superseded = $docs->pluck('supersedes_id')->filter()->all();
        $docs = $docs->reject(fn ($d) => in_array($d->id, $superseded, true));
        $box = fn ($d, $k, $default = '0') => (string) (json_decode((string) $d->boxes, true)[$k] ?? $default);

        $income = ['wages' => [], 'interest' => [], 'dividends' => [], 'capital' => [], 'schedule_c' => [], 'rentals' => [], 'k1' => [], 'retirement' => [], 'social_security' => [], 'other' => []];
        $w2Persons = [];
        foreach ($docs as $d) {
            $b = json_decode((string) $d->boxes, true) ?: [];
            $fact = ['tax_document:'.$d->id];
            switch ($d->form) {
                case 'W-2':
                case 'W-2c':
                    $w2Persons[$d->person_id] = true;
                    $income['wages'][] = ['person' => $d->person_id, 'employer' => (string) $d->payer, 'box1' => $box($d, 'box1'), 'box3' => $box($d, 'box3'),
                        'box5' => $box($d, 'box5'), 'box16_nj' => $b['box16'] ?? null, 'fed_wh' => $box($d, 'box2'), 'nj_wh' => $box($d, 'box17'),
                        'ss_tax' => $box($d, 'box4'), 'medicare_tax' => $box($d, 'box6'), 'box12' => array_map('strval', (array) ($b['box12'] ?? [])) ?: new \stdClass,
                        'tips' => (string) ($b['qualified_tips'] ?? '0'), 'overtime_premium' => (string) ($b['qualified_overtime'] ?? '0'), 'facts' => $fact]
                        + self::w2Gross($box($d, 'box1'), $box($d, 'box5'), (array) ($b['box12'] ?? []));
                    break;
                case '1099-INT':
                    $income['interest'][] = ['amount' => $box($d, 'box1'), 'us_obligations' => $box($d, 'box3'), 'tax_exempt' => $box($d, 'box8'), 'nj_exempt' => $box($d, 'nj_exempt'), 'facts' => $fact];
                    break;
                case '1099-DIV':
                    $income['dividends'][] = ['ordinary' => $box($d, 'box1a'), 'qualified' => $box($d, 'box1b'), 'cap_gain_dist' => $box($d, 'box2a'),
                        'unrecaptured_1250' => $box($d, 'box2b'), 'section_199a' => $box($d, 'box5'), 'foreign_tax' => $box($d, 'box7'),
                        'exempt_interest' => $box($d, 'box12'), 'nj_exempt' => $box($d, 'nj_exempt'), 'facts' => $fact];
                    break;
                case '1099-B':
                    foreach ((array) ($b['transactions'] ?? []) as $tx) {
                        $income['capital'][] = ['term' => ($tx['term'] ?? 'long') === 'short' ? 'short' : 'long', 'proceeds' => (string) ($tx['proceeds'] ?? '0'),
                            'basis' => (string) ($tx['basis'] ?? '0'), 'adjustment' => (string) ($tx['adjustment'] ?? '0'), 'collectible' => (bool) ($tx['collectible'] ?? false),
                            'description' => mb_substr((string) ($tx['description'] ?? ''), 0, 80), 'facts' => $fact];
                        if (($tx['basis_reported'] ?? true) === false && empty($tx['adjustment'])) {
                            $this->missing[] = '1099-B from '.$d->payer.' reports no basis for a sale; supply adjusted basis (e.g. RSU vest FMV) to avoid double counting W-2 income.';
                        }
                    }
                    break;
                case '1099-R':
                    $income['retirement'][] = ['person' => $d->person_id ?? $personIds[0], 'gross' => $box($d, 'box1'), 'taxable' => $box($d, 'box2a', $box($d, 'box1')),
                        'nj_taxable' => $b['nj_taxable'] ?? null, 'kind' => ($b['ira'] ?? false) ? 'ira' : (($b['roth'] ?? false) ? 'roth' : 'pension'), 'facts' => $fact];
                    break;
                case 'SSA-1099':
                    $income['social_security'][] = ['person' => $d->person_id ?? $personIds[0], 'benefits' => $box($d, 'box5'), 'facts' => $fact];
                    break;
                case 'K-1-1065':
                case 'K-1-1120S':
                case 'K-1-1041':
                    $income['k1'][] = ['entity' => (string) $d->payer, 'kind' => substr($d->form, 4), 'person' => $d->person_id, 'ordinary' => $box($d, 'ordinary'),
                        'rental' => $box($d, 'rental'), 'interest' => $box($d, 'interest'), 'dividends_ordinary' => $box($d, 'dividends_ordinary'),
                        'dividends_qualified' => $box($d, 'dividends_qualified'), 'st_gain' => $box($d, 'st_gain'), 'lt_gain' => $box($d, 'lt_gain'),
                        'sec1231' => $box($d, 'sec1231'), 'guaranteed_payments' => $box($d, 'guaranteed_payments'), 'se_earnings' => $box($d, 'se_earnings'),
                        'sec179' => $box($d, 'sec179'), 'qbi' => $box($d, 'qbi'), 'w2_wages' => $box($d, 'w2_wages'), 'ubia' => $box($d, 'ubia'),
                        'passive' => (bool) ($b['passive'] ?? false), 'basis_available' => $b['basis_available'] ?? null, 'at_risk' => $b['at_risk'] ?? null,
                        'nj_source' => $b['nj_source'] ?? null, 'facts' => $fact];
                    break;
                case '1099-NEC':
                case '1099-MISC':
                case '1099-K':
                    break; // reconciled against Schedule C business records below
                case '1099-G':
                    $income['other'][] = ['label' => 'State refund / unemployment', 'amount' => $box($d, 'box1'), 'nj_amount' => '0', 'facts' => $fact];
                    break;
            }
        }

        // Wages not yet on a W-2: project from approved payroll YTD.
        foreach ($personIds as $pid) {
            if (isset($w2Persons[$pid])) {
                continue;
            }
            $snaps = $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('person_id', $pid)->where('status', 'approved')
                ->whereNull('archived_at')->whereBetween('pay_date', ["{$year}-01-01", $yearEnd])->orderByDesc('pay_date')->get();
            foreach ($snaps->groupBy('employment_id') as $empId => $rows) {
                $latest = $rows->first();
                $ytd = json_decode((string) $latest->ytd, true) ?: [];
                $cur = json_decode((string) $latest->current, true) ?: [];
                $emp = DB::table('employments')->find($empId);
                $periods = ['weekly' => 52, 'biweekly' => 26, 'semimonthly' => 24, 'monthly' => 12, 'annual' => 1][$emp->pay_frequency ?? 'biweekly'] ?? 26;
                $endedEarly = $emp->end_on && $emp->end_on <= $yearEnd;
                // Year-to-date plus the remaining regular paychecks at this paycheck's amounts; one-off bonus/RSU pay is not repeated.
                $remaining = $endedEarly ? 0 : max(0, (int) floor((strtotime($yearEnd) - strtotime($latest->pay_date)) / (365 / $periods * 86400)));
                $oneOff = Dec::add(Dec::norm($cur['bonus'] ?? '0'), Dec::norm($cur['rsu_income'] ?? '0'));
                $proj = function (string $k) use ($ytd, $cur, $remaining, $oneOff): string {
                    $base = Dec::norm($ytd[$k] ?? '0');
                    $each = Dec::norm($cur[$k] ?? '0');
                    if (in_array($k, ['gross', 'federal_taxable_wages', 'state_wages', 'ss_wages', 'medicare_wages'], true)) {
                        $each = Dec::sub($each, $oneOff);
                    }
                    if (! isset($ytd[$k])) {
                        return '0';
                    }

                    return Dec::round(Dec::add($base, Dec::mul($each, (string) $remaining)), 2);
                };
                $has = fn (string $k) => isset($ytd[$k]);
                // Without YTD taxable-wage lines, derive W-2 boxes from gross less pre-tax deductions (cafeteria plan; 401(k) only for box 1).
                $cafeteria = Dec::add($proj('medical_premium'), $proj('dental'), $proj('vision'), $proj('hsa'), $proj('fsa'));
                $box1 = $has('federal_taxable_wages') ? $proj('federal_taxable_wages') : Dec::round(Dec::sub(Dec::sub($proj('gross'), $cafeteria), $proj('pretax_401k')), 2);
                $fica = Dec::round(Dec::sub($proj('gross'), $cafeteria), 2);
                $income['wages'][] = ['person' => $pid, 'employer' => (string) ($emp->employer_name ?? ''), 'box1' => $box1,
                    'box3' => $has('ss_wages') ? $proj('ss_wages') : $fica, 'box5' => $has('medicare_wages') ? $proj('medicare_wages') : $fica,
                    'box16_nj' => $has('state_wages') ? $proj('state_wages') : null, 'fed_wh' => $proj('federal_withholding'), 'nj_wh' => $proj('nj_withholding'),
                    'ss_tax' => $proj('social_security'), 'medicare_tax' => Dec::add($proj('medicare'), $proj('additional_medicare')), 'box12' => ['D' => $proj('pretax_401k')],
                    'gross' => $proj('gross'), 'pretax' => array_filter(['401k' => $proj('pretax_401k'), 'health' => Dec::add($proj('medical_premium'), $proj('dental'), $proj('vision')),
                        'hsa' => $proj('hsa'), 'fsa' => $proj('fsa')], fn ($v) => Dec::cmp($v, '0') > 0) ?: new \stdClass,
                    'facts' => $rows->pluck('id')->map(fn ($i) => 'payroll_snapshot:'.$i)->all()];
                if ($remaining > 0) {
                    $this->assumptions[] = 'Wages for '.($emp->employer_name ?? 'an employer')." projected as year-to-date through {$latest->pay_date} plus {$remaining} more regular paycheck(s) at the latest amounts; future bonuses or vests are not assumed.";
                }
                $this->missing[] = 'W-2 not yet received from '.($emp->employer_name ?? 'an employer').'; payroll is used until the W-2 is approved.';
            }
            if ($snaps->isEmpty() && DB::table('employments')->where('person_id', $pid)->whereNull('archived_at')
                ->where(fn ($q) => $q->whereNull('end_on')->orWhere('end_on', '>=', "{$year}-01-01"))->where(fn ($q) => $q->whereNull('start_on')->orWhere('start_on', '<=', $yearEnd))->exists()) {
                $this->missing[] = 'Employment recorded but no W-2 or approved payroll for the year.';
            }
        }

        $income['schedule_c'] = $this->scheduleC($year, $personIds);
        $rentalRows = $this->rentals($year);
        $income['rentals'] = $rentalRows['rentals'];

        $inputs = DB::table('tax_inputs')->where('tax_unit_id', $unit->id)->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('override_expires_on')->orWhere('override_expires_on', '>=', now()->toDateString()))->get();
        $kv = [];
        foreach ($inputs as $i) {
            $kv[$i->key] = $i->amount !== null ? Dec::norm($i->amount) : json_decode((string) $i->value, true);
            if ($i->value_state === 'projected' || $i->value_state === 'provisional') {
                $this->assumptions[] = ($i->label ?: $i->key).' is '.$i->value_state.'.';
            }
        }
        $ded = Deductions::totals($this->ctx, $year);
        foreach (Deductions::BUCKETS as $bucket => $meta) {
            if (Deductions::kindOf($bucket) === 'income') {
                continue;
            }
            if ($meta['feeds'] && isset($ded[$bucket]) && ! isset($kv[$meta['feeds']]) && Dec::cmp($ded[$bucket]['amount'], '0') > 0) {
                $kv[$meta['feeds']] = $ded[$bucket]['amount'];
                $this->assumptions[] = "{$meta['label']}: {$ded[$bucket]['amount']} from {$ded[$bucket]['count']} categorized transaction(s); review under Tax › Deductions.";
            }
        }
        $this->aggregatorIncome($income, $ded, $year, $docs->pluck('form')->flip()->all());
        $get = fn (string $k, $d = '0') => $kv[$k] ?? $d;

        $paidTax = function (string $j, string $kind) use ($unit, $year) {
            return (string) DB::table('tax_payments')->where('tax_unit_id', $unit->id)->where('jurisdiction', $j)->where('status', 'paid')->whereNull('archived_at')
                ->where('kind', $kind)->whereBetween('paid_on', ["{$year}-01-01", ($year + 1).'-04-15'])->sum('amount');
        };
        $njPaidInYear = (string) DB::table('tax_payments')->where('tax_unit_id', $unit->id)->where('jurisdiction', 'NJ')->where('status', 'paid')->whereNull('archived_at')
            ->whereBetween('paid_on', ["{$year}-01-01", $yearEnd])->sum('amount');
        $njWh = array_reduce($income['wages'], fn ($c, $w) => Dec::add($c, Dec::norm($w['nj_wh'] ?? '0')), '0');

        $mortgageInterest = '0';
        $mortgagePrincipal = '0';
        foreach ($this->ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->where('deductible_interest_kind', 'qualified_residence')->get() as $l) {
            // Loans secured by a rental are deducted on Schedule E with that property, not again here.
            $collateral = $l->collateral_type === 'property' && $l->collateral_id ? DB::table('properties')->where('id', $l->collateral_id)->first(['kind']) : null;
            if (\App\Services\DebtInterest::treatment($l, $collateral) !== 'schedule_a') {
                continue;
            }
            $mortgageInterest = Dec::add($mortgageInterest, $this->interestFor($l, $year));
            $mortgagePrincipal = Dec::add($mortgagePrincipal, Dec::abs(Dec::norm($l->current_balance ?? '0')));
        }
        $propertyTax = '0';
        // Second homes go through the rental worksheet, which returns the personal-use share of taxes to Schedule A.
        foreach ($this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->where('kind', 'primary')->get() as $p) {
            $propertyTax = Dec::add($propertyTax, $this->propertyTaxFor($p, $year));
        }

        $carry = DB::table('tax_carryforwards')->where('tax_unit_id', $unit->id)->whereNull('archived_at')->where('origin_year', '<', $year)
            ->where(fn ($q) => $q->whereNull('expires_year')->orWhere('expires_year', '>=', $year))->get();
        $cf = fn (string $kind) => (string) $carry->where('kind', $kind)->where('jurisdiction', 'US')->sum('amount');
        $passive = [];
        foreach ($carry->where('kind', 'passive_loss') as $c) {
            if ($c->activity_ref) {
                $passive[$c->activity_ref] = Dec::add($passive[$c->activity_ref] ?? '0', Dec::norm($c->amount));
            }
        }
        $prior = DB::table('tax_runs')->where('workspace_id', $this->ctx->workspace->id)->where('tax_year', $year - 1)
            ->whereIn('status', ['reconciled', 'cpa_reviewed', 'calculated'])->orderByRaw("case status when 'cpa_reviewed' then 0 when 'reconciled' then 1 else 2 end")->orderByDesc('created_at')->first();
        $priorSummary = $prior ? json_decode((string) $prior->summary, true) : null;
        $priorFiled = self::filedReturns($this->ctx, $year - 1);

        $packs = [];
        foreach (['US', 'NJ'] as $j) {
            $p = DB::table('tax_rule_packs')->where('jurisdiction', $j)->where('tax_year', $year)->whereIn('status', ['approved', 'active', 'draft'])
                ->orderByRaw("case status when 'active' then 0 when 'approved' then 1 else 2 end")->orderByDesc('version')->first();
            if ($p) {
                $packs[$j] = ['version' => $p->version, 'hash' => $p->content_hash, 'approved' => in_array($p->status, ['approved', 'active'], true)];
            }
        }

        $input = [
            'tax_year' => $year, 'filing_status' => $unit->filing_status, 'state' => $unit->state === 'NJ' ? 'NJ' : 'NONE', 'residency' => $unit->residency_status,
            'people' => $people, 'dependents' => $dependents, 'income' => $income,
            'adjustments' => ['hsa' => $get('adjustments.hsa'), 'ira_deductible' => $get('adjustments.ira_deductible'), 'student_loan_interest' => $get('adjustments.student_loan_interest'),
                'se_health_insurance' => $get('adjustments.se_health_insurance'), 'se_retirement' => $get('adjustments.se_retirement'), 'educator' => $get('adjustments.educator'),
                'car_loan_interest' => $get('adjustments.car_loan_interest'), 'other' => $get('adjustments.other')],
            'itemized' => ['medical' => $get('itemized.medical'), 'state_local_income_tax' => Dec::add($njWh, Dec::norm($njPaidInYear ?: '0'), Dec::norm((string) $get('itemized.other_state_tax'))),
                'real_estate_tax' => Dec::add(Dec::norm($propertyTax ?: '0'), Dec::norm((string) $get('itemized.real_estate_tax'))), 'personal_property_tax' => $get('itemized.personal_property_tax'),
                'mortgage_interest' => $kv['itemized.mortgage_interest'] ?? Dec::norm($mortgageInterest ?: '0'), 'mortgage_points' => $get('itemized.mortgage_points'),
                'mortgage_principal_outstanding' => $get('itemized.mortgage_principal_outstanding', $mortgagePrincipal), 'investment_interest' => $get('itemized.investment_interest'),
                'charitable_cash' => $get('itemized.charitable_cash'), 'charitable_noncash' => $get('itemized.charitable_noncash'), 'other' => $get('itemized.other')],
            'credits' => ['child_care' => $get('credits.child_care'), 'education' => $get('credits.education'), 'energy' => $get('credits.energy'),
                'foreign_tax' => array_reduce($income['dividends'], fn ($c, $d) => Dec::add($c, Dec::norm($d['foreign_tax'])), '0'), 'other_nonrefundable' => $get('credits.other')],
            'payments' => ['federal_estimated' => Dec::norm($paidTax('US', 'estimated') ?: '0'), 'federal_extension' => Dec::norm($paidTax('US', 'extension') ?: '0'),
                'prior_year_overpayment_federal' => Dec::norm($paidTax('US', 'prior_year_overpayment') ?: '0'), 'federal_other_withholding' => $get('payments.federal_other_withholding'),
                'nj_estimated' => Dec::norm($paidTax('NJ', 'estimated') ?: '0'), 'nj_extension' => Dec::norm($paidTax('NJ', 'extension') ?: '0'),
                'prior_year_overpayment_nj' => Dec::norm($paidTax('NJ', 'prior_year_overpayment') ?: '0'), 'nj_other_withholding' => $get('payments.nj_other_withholding')],
            'prior_year' => ['federal_total_tax' => $kv['prior_year.federal_total_tax'] ?? $priorFiled['US']['total_tax'] ?? ($priorSummary['federal']['total_tax'] ?? null),
                'federal_agi' => $kv['prior_year.federal_agi'] ?? $priorFiled['US']['agi'] ?? ($priorSummary['federal']['agi'] ?? null),
                'nj_total_tax' => $kv['prior_year.nj_total_tax'] ?? $priorFiled['NJ']['total_tax'] ?? ($priorSummary['nj']['total_tax'] ?? null)],
            'carryforwards' => ['capital_loss_st' => Dec::norm($cf('capital_loss_st') ?: '0'), 'capital_loss_lt' => Dec::norm($cf('capital_loss_lt') ?: '0'),
                'amt_credit' => Dec::norm($cf('amt_credit') ?: '0'), 'charitable' => Dec::norm($cf('charitable') ?: '0'), 'passive' => $passive ?: new \stdClass],
            'amt' => ['iso_bargain_element' => $this->isoBargain($year, $personIds), 'private_activity_bond_interest' => $get('amt.private_activity_bond_interest'), 'other_adjustments' => $get('amt.other')],
            'nj' => ['property_tax_paid' => Dec::norm($propertyTax ?: '0'), 'rent_paid' => $get('nj.rent_paid'), 'homeowner' => ($kv['nj.homeowner'] ?? true) !== false,
                'nj_529_contributions' => $get('nj.529_contributions'), 'credit_other_jurisdictions' => $get('nj.credit_other_jurisdictions'), 'veterans' => (int) ($kv['nj.veterans'] ?? 0)],
            'packs' => $packs,
            'mfs_lived_apart' => (bool) ($kv['mfs_lived_apart'] ?? false),
        ];
        foreach ((array) ($kv['other_income'] ?? []) as $o) {
            $input['income']['other'][] = ['label' => (string) ($o['label'] ?? 'Other'), 'amount' => (string) ($o['amount'] ?? '0'), 'nj_amount' => isset($o['nj_amount']) ? (string) $o['nj_amount'] : null];
        }
        if (! $input['prior_year']['federal_total_tax']) {
            $this->missing[] = 'Prior-year federal tax is unknown; safe-harbor checks use 90% of current-year tax only.';
        }
        $input = array_replace_recursive($input, $overrides);
        $input['missing_inputs'] = array_values(array_unique($this->missing));
        $input['assumptions'] = array_values(array_unique(array_merge($this->assumptions, $rentalRows['assumptions'], (array) ($overrides['assumptions'] ?? []))));

        return $input;
    }

    /**
     * Figures from returns as filed for a year (tax input `filed_return`, one per jurisdiction, JSON of the return's
     * summary lines). @return array<string, array<string, string>> keyed by jurisdiction
     */
    public static function filedReturns(AccessContext $ctx, int $year): array
    {
        $units = $ctx->constrain(DB::table('tax_units'), 'tax', 'read', 'tax_year')->where('tax_year', $year)->whereNull('archived_at')->pluck('id');
        $out = [];
        foreach (DB::table('tax_inputs')->whereIn('tax_unit_id', $units)->where('key', 'filed_return')->whereNull('archived_at')->orderBy('created_at')->get(['jurisdiction', 'value']) as $i) {
            $out[$i->jurisdiction ?: 'US'] = array_map(fn ($v) => is_numeric($v) ? Dec::norm((string) $v) : $v, json_decode((string) $i->value, true) ?: []);
        }

        return $out;
    }

    private function scheduleC(int $year, array $personIds): array
    {
        $out = [];
        $booked = $this->ctx->constrain(DB::table('business_ledger_lines'), 'ledger', 'read')->whereNull('archived_at')
            ->whereBetween('posted_on', ["{$year}-01-01", "{$year}-12-31"])->distinct()->pluck('entity_id')->flip();
        $entities = $this->ctx->constrain(DB::table('legal_entities'), 'governance', 'read')->whereNull('archived_at')->get();
        foreach ($entities as $e) {
            $eligible = $e->kind === 'sole_prop' || ($e->kind === 'llc' && $e->tax_classification === 'disregarded');
            if (! $eligible) {
                if (isset($booked[$e->id])) {
                    $this->missing[] = match (true) {
                        $e->kind === 'llc' && ! $e->tax_classification => "{$e->name}: set the LLC's tax classification (disregarded for a single-member LLC) so its connected books reach Schedule C.",
                        in_array($e->kind, ['s_corp', 'partnership'], true) || in_array($e->tax_classification, ['s_corp', 'partnership'], true) => "{$e->name}: business books are connected, but an S-corporation or partnership reaches this return through its K-1. Add the K-1 as a tax document.",
                        default => "{$e->name}: business books are connected, but a {$e->kind} is not reported on Schedule C.",
                    };
                }

                continue;
            }
            $owner = DB::table('ownership_interests')->where('subject_type', 'entity')->where('subject_id', $e->id)->where('owner_type', 'person')
                ->whereIn('owner_id', $personIds)->whereNull('archived_at')->value('owner_id');
            if (! $owner) {
                if (isset($booked[$e->id])) {
                    $this->missing[] = "{$e->name}: connected books found but no owner in this tax unit. Record the owner under the entity's ownership interests.";
                }

                continue;
            }
            if (isset($booked[$e->id])) {
                $out[] = $this->scheduleCFromBooks($e, $owner, $year);

                continue;
            }
            $txs = $this->ctx->constrain(DB::table('transactions'), 'ledger', 'read')->where('entity_id', $e->id)->whereNull('archived_at')
                ->whereNull('transfer_group')->whereBetween('posted_on', ["{$year}-01-01", "{$year}-12-31"])->get(['id', 'amount', 'tax_category', 'kind']);
            if ($txs->isEmpty()) {
                continue;
            }
            $gross = '0';
            $expenses = [];
            foreach ($txs as $t) {
                $a = Dec::norm($t->amount);
                if (in_array($t->kind, ['transfer', 'contribution', 'withdrawal'], true)) {
                    continue;
                }
                if (Dec::cmp($a, '0') > 0) {
                    $gross = Dec::add($gross, $a);
                } else {
                    $cat = $t->tax_category ?: 'uncategorized';
                    $expenses[$cat] = Dec::add($expenses[$cat] ?? '0', Dec::abs($a));
                }
            }
            if (isset($expenses['uncategorized'])) {
                $this->missing[] = "{$e->name}: business expenses without a tax category need review before calculation.";
            }
            $out[] = ['person' => $owner, 'name' => $e->name, 'gross' => $gross, 'expenses' => $expenses ?: new \stdClass, 'facts' => $txs->pluck('id')->map(fn ($i) => 'transaction:'.$i)->take(200)->all()];
        }

        return $out;
    }

    /** Cash-basis books from a connected bookkeeping system replace entity-tagged bank transactions for the year (no double count). */
    private function scheduleCFromBooks(object $e, string $owner, int $year): array
    {
        $totals = FinanceSyncService::accountTotals($e->id, $year);
        $sc = FinanceSyncService::scheduleC($totals, FinanceSyncService::accountMaps($totals->pluck('connection_id')));
        $this->assumptions[] = "{$e->name}: Schedule C from connected cash-basis books; transactions tagged to this business in bank feeds are not counted again for {$year}.";
        if (Dec::cmp($sc['meals_nondeductible'], '0') > 0) {
            $this->assumptions[] = "{$e->name}: meals limited to 50% (".Dec::round($sc['meals_nondeductible'], 2).' not deducted).';
        }
        if ($sc['unmapped'] > 0) {
            $this->missing[] = "{$e->name}: {$sc['unmapped']} bookkeeping account(s) have no Schedule C line; review the account mapping on the connection.";
        }
        $lines = DB::table('business_ledger_lines')->where('entity_id', $e->id)->whereNull('archived_at')->whereBetween('posted_on', ["{$year}-01-01", "{$year}-12-31"])
            ->orderBy('posted_on')->limit(200)->pluck('id');

        return ['person' => $owner, 'name' => $e->name, 'gross' => Dec::round($sc['gross'], 2), 'returns' => Dec::round($sc['returns'], 2), 'cogs' => Dec::round($sc['cogs'], 2),
            'expenses' => array_map(fn ($v) => Dec::round($v, 2), $sc['expenses']) ?: new \stdClass, 'facts' => $lines->map(fn ($i) => 'business_ledger_line:'.$i)->all()];
    }

    private function rentals(int $year): array
    {
        $out = [];
        $assumptions = [];
        $props = $this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->whereIn('kind', ['rental_ltr', 'rental_str', 'mixed', 'second_home'])->get();
        foreach ($props as $p) {
            $stays = DB::table('property_stays')->where('property_id', $p->id)->whereNull('archived_at')->where('cancelled', false)
                ->where('check_out', '>', "{$year}-01-01")->where('check_in', '<=', "{$year}-12-31")->get();
            $rentalNights = 0;
            $personal = 0;
            $guestStays = 0;
            $rents = '0';
            $fees = '0';
            foreach ($stays as $s) {
                $in = max(strtotime($s->check_in), strtotime("{$year}-01-01"));
                $outT = min(strtotime($s->check_out), strtotime(($year + 1).'-01-01'));
                $nights = max(0, (int) round(($outT - $in) / 86400));
                if (in_array($s->kind, ['guest', 'family_fair_rent'], true)) {
                    $rentalNights += $nights;
                    $guestStays++;
                    $rents = Dec::add($rents, Dec::norm($s->gross_rent ?? '0'), Dec::norm($s->cleaning_fee ?? '0'), Dec::norm($s->damage_recovery ?? '0'));
                    $rents = Dec::sub($rents, Dec::norm($s->refund ?? '0'));
                    $fees = Dec::add($fees, Dec::norm($s->platform_fee ?? '0'));
                } elseif (in_array($s->kind, ['personal', 'family_free', 'donated'], true)) {
                    $personal += $nights;
                }
            }
            $logPersonal = DB::table('property_use_logs')->where('property_id', $p->id)->where('kind', 'personal')->whereNull('archived_at')
                ->whereBetween('log_date', ["{$year}-01-01", "{$year}-12-31"])->count();
            $personal += $logPersonal;
            $available = DB::table('property_use_logs')->where('property_id', $p->id)->where('kind', 'available')->whereNull('archived_at')
                ->whereBetween('log_date', ["{$year}-01-01", "{$year}-12-31"])->count();
            $hours = (float) DB::table('property_use_logs')->where('property_id', $p->id)->whereIn('kind', ['management', 'maintenance', 'rental'])->whereNull('archived_at')
                ->whereBetween('log_date', ["{$year}-01-01", "{$year}-12-31"])->sum('hours');
            $exp = ['platform_fees' => $fees];
            foreach (DB::table('property_expenses')->where('property_id', $p->id)->whereNull('archived_at')->where('treatment', 'expense')
                ->whereBetween('incurred_on', ["{$year}-01-01", "{$year}-12-31"])->get() as $e) {
                $exp[$e->category] = Dec::add($exp[$e->category] ?? '0', Dec::norm($e->amount));
            }
            if (DB::table('property_expenses')->where('property_id', $p->id)->where('treatment', 'undetermined')->whereNull('archived_at')
                ->whereBetween('incurred_on', ["{$year}-01-01", "{$year}-12-31"])->exists()) {
                $this->missing[] = "{$p->name}: some expenses are not yet classified as repair or improvement.";
            }
            $tax = $this->propertyTaxFor($p, $year);
            if (Dec::cmp($tax, '0') > 0) {
                $exp['property_tax'] = $tax;
            }
            $interest = '0';
            foreach (DB::table('liabilities')->where('workspace_id', $this->ctx->workspace->id)->where('collateral_type', 'property')->where('collateral_id', $p->id)->whereNull('archived_at')->get() as $l) {
                $interest = Dec::add($interest, $this->interestFor($l, $year, ! isset($exp['mortgage_interest'])));
            }
            if (Dec::cmp($interest, '0') > 0) {
                $exp['mortgage_interest'] = Dec::add($exp['mortgage_interest'] ?? '0', $interest);
            }
            $mp = DB::table('tax_inputs')->where('workspace_id', $this->ctx->workspace->id)->where('key', 'material_participation:'.$p->id)->value('value');
            $material = $mp !== null ? (bool) json_decode((string) $mp, true) : $hours > 500;
            if ($mp === null && $hours >= 100 && $hours <= 500) {
                $assumptions[] = "{$p->name}: {$hours} participation hours logged; material participation is not assumed (tests 3-7 need facts about others' hours).";
            }
            if ($rentalNights === 0 && $personal === 0 && $stays->isEmpty()) {
                continue;
            }
            if (! $p->placed_in_service_on || ! $p->building_value) {
                $this->missing[] = "{$p->name}: no depreciation is taken until the building basis and placed-in-service date are entered (see the prior return's Form 4562 depreciation detail).";
            }
            $out[] = ['property_id' => $p->id, 'name' => $p->name, 'rents' => $rents, 'expenses' => $exp, 'depreciation' => $this->depreciation($p, $year),
                'fair_rental_days' => $rentalNights, 'personal_days' => $personal, 'available_days' => $available, 'guest_stays' => $guestStays,
                'rental_nights' => $rentalNights, 'material_participation' => $material, 'active_participation' => true,
                'facts' => array_merge(['property:'.$p->id], $stays->pluck('id')->map(fn ($i) => 'property_stay:'.$i)->take(150)->all())];
        }

        return ['rentals' => $out, 'assumptions' => $assumptions];
    }

    /**
     * Property tax for a year: paid bills, plus (for the current or a future year) installments not yet paid; with neither,
     * the annual tax from public records. Estimates are labeled as assumptions.
     */
    private function propertyTaxFor(object $p, int $year): string
    {
        $paid = Dec::norm((string) (DB::table('property_expenses')->where('property_id', $p->id)->where('category', 'property_tax')->where('treatment', 'expense')
            ->whereNull('archived_at')->whereBetween('incurred_on', ["{$year}-01-01", "{$year}-12-31"])->sum('amount') ?: '0'));
        foreach (DB::table('property_tax_installments')->where('property_id', $p->id)->where('status', 'paid')->whereNull('expense_id')->whereNull('archived_at')
            ->whereBetween('paid_on', ["{$year}-01-01", "{$year}-12-31"])->get() as $i) {
            $paid = Dec::add($paid, Dec::norm($i->paid_amount ?? $i->amount));
        }
        if ($year < (int) now()->format('Y')) {
            return $paid;
        }
        $open = DB::table('property_tax_installments')->where('property_id', $p->id)->where('tax_year', $year)->whereNull('archived_at')->where('status', '!=', 'paid')->get();
        $unpaid = Dec::norm((string) ($open->sum('amount') ?: '0'));
        if (Dec::cmp($unpaid, '0') > 0) {
            $this->assumptions[] = "{$p->name}: {$open->count()} property-tax installment(s) not yet marked paid are included as projected (".Dec::round($unpaid, 2).').';

            return Dec::add($paid, $unpaid);
        }
        if (Dec::cmp($paid, '0') === 0 && $p->annual_property_tax !== null && Dec::cmp(Dec::norm($p->annual_property_tax), '0') > 0) {
            $this->assumptions[] = "{$p->name}: property tax estimated from the public-record annual tax (".Dec::round(Dec::norm($p->annual_property_tax), 2).'); record bills or installments for actuals.';

            return Dec::norm($p->annual_property_tax);
        }

        return $paid;
    }

    /** Interest on a debt for the year (see DebtInterest); estimates are labeled as assumptions. */
    private function interestFor(object $l, int $year, bool $estimate = true): string
    {
        $i = \App\Services\DebtInterest::forYear($l, $year, $this->ctx);
        if (! $estimate) {
            return $i['ytd'];
        }
        if ($i['method'] === 'none') {
            $this->missing[] = "{$l->name}: ".$i['note'];
        } elseif ($i['method'] !== 'actual') {
            $this->assumptions[] = "{$l->name}: {$i['note']} Projected {$year} interest {$i['projected']}; the Form 1098 replaces this.";
        }

        return $i['projected'];
    }

    /**
     * Dividends, interest and other income from aggregator transactions in taxable accounts, used only when no 1099 for
     * the year covers them. The current year adds last year's amounts for the months still to come (dividends are seasonal).
     */
    private function aggregatorIncome(array &$income, array $ded, int $year, array $forms): void
    {
        foreach (['dividends' => '1099-DIV', 'interest' => '1099-INT', 'other_income' => null] as $bucket => $form) {
            $amt = $ded[$bucket]['amount'] ?? null;
            if ($amt === null || Dec::cmp($amt, '0') <= 0) {
                continue;
            }
            $label = Deductions::BUCKETS[$bucket]['label'];
            if ($form && isset($forms[$form])) {
                $this->assumptions[] = "{$label}: the approved {$form} is used; account transactions show {$amt} for comparison (Tax › Income).";

                continue;
            }
            $rest = Deductions::projectRest($this->ctx, $year, $bucket);
            $total = Dec::round(Dec::add($amt, $rest), 2);
            $fact = ['deductible_items:'.$bucket.':'.$year];
            $how = "{$label}: {$amt} received in taxable accounts".(Dec::cmp($rest, '0') > 0 ? " plus {$rest} expected for the rest of the year (same months last year)" : '');
            if ($bucket === 'dividends') {
                [$share, $basis] = Deductions::qualifiedShare($this->ctx, $year);
                $income['dividends'][] = ['ordinary' => $total, 'qualified' => Dec::round(Dec::mul($total, $share), 2), 'cap_gain_dist' => '0', 'unrecaptured_1250' => '0',
                    'section_199a' => '0', 'foreign_tax' => '0', 'exempt_interest' => '0', 'nj_exempt' => '0', 'facts' => $fact];
                $this->assumptions[] = "{$how}; ".round((float) $share * 100).'% treated as qualified ('.$basis.'). The 1099-DIV replaces this.';
            } elseif ($bucket === 'interest') {
                $income['interest'][] = ['amount' => $total, 'us_obligations' => '0', 'tax_exempt' => '0', 'nj_exempt' => '0', 'facts' => $fact];
                $this->assumptions[] = "{$how}. The 1099-INT replaces this.";
            } else {
                $income['other'][] = ['label' => 'Other income (account transactions)', 'amount' => $total, 'nj_amount' => null, 'facts' => $fact];
                $this->assumptions[] = "{$how}.";
            }
        }
    }

    /**
    /** Gross pay implied by a W-2: box 1 plus elective deferrals (box 12 D/E/G/S), at least Medicare wages (box 5). */
    private static function w2Gross(string $box1, string $box5, array $box12): array
    {
        $deferrals = '0';
        foreach (['D', 'E', 'G', 'S'] as $code) {
            $deferrals = Dec::add($deferrals, Dec::tryNorm($box12[$code] ?? null) ?? '0');
        }
        $gross = Dec::add($box1, $deferrals);
        $gross = Dec::cmp($box5, $gross) > 0 ? $box5 : $gross;
        $other = Dec::sub(Dec::sub($gross, $box1), $deferrals);

        return ['gross' => $gross, 'pretax' => array_filter(['401k' => $deferrals, 'health' => $other], fn ($v) => Dec::cmp($v, '0') > 0) ?: new \stdClass];
    }

    /** Straight-line, mid-month residential (27.5y) or nonresidential (39y) depreciation for building and improvements. */
    public function depreciation(object $p, int $year): string
    {
        $total = '0';
        $pieces = [];
        if ($p->placed_in_service_on && $p->building_value) {
            $basis = $p->converted_to_rental_on && $p->fmv_at_conversion !== null ? min((float) $p->building_value, (float) $p->fmv_at_conversion) : (float) $p->building_value;
            $pieces[] = [$p->placed_in_service_on, (string) $basis, (float) ($p->recovery_years ?: 27.5)];
        }
        foreach (DB::table('property_improvements')->where('property_id', $p->id)->whereNull('archived_at')->get() as $i) {
            $pieces[] = [$i->placed_in_service_on, Dec::norm($i->cost), (float) $i->recovery_years];
        }
        foreach ($pieces as [$pis, $basis, $life]) {
            $startYear = (int) substr($pis, 0, 4);
            $month = (int) substr($pis, 5, 2);
            if ($year < $startYear) {
                continue;
            }
            $annual = (float) $basis / $life;
            $firstYearMonths = 12 - $month + 0.5;
            $taken = $firstYearMonths / 12 * $annual + max(0, $year - $startYear - 1) * $annual;
            $amount = $year === $startYear ? $firstYearMonths / 12 * $annual : $annual;
            $amount = max(0, min($amount, (float) $basis - ($year === $startYear ? 0 : $taken)));
            $total = Dec::add($total, Dec::norm(round($amount, 2)));
        }

        return $total;
    }

    private function isoBargain(int $year, array $personIds): string
    {
        $sum = '0';
        $events = DB::table('equity_events as e')->join('equity_grants as g', 'g.id', '=', 'e.grant_id')->where('g.grant_type', 'iso')
            ->whereIn('g.person_id', $personIds)->where('e.kind', 'exercise')->whereNull('e.archived_at')->whereBetween('e.event_date', ["{$year}-01-01", "{$year}-12-31"])
            ->get(['e.units', 'e.fmv', 'g.strike_price']);
        foreach ($events as $e) {
            if ($e->fmv !== null) {
                $sum = Dec::add($sum, Dec::mul(Dec::norm($e->units, 10), Dec::sub(Dec::norm($e->fmv, 8), Dec::norm($e->strike_price ?? '0', 8))));
            }
        }

        return $sum;
    }
}

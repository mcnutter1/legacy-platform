<?php

namespace App\Services\Planning;

use App\Services\NetWorthService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/** Builds the projection input from a plan + scenario, current records and explicit scenario assumptions. */
final class PlanInputBuilder
{
    private const BUCKET = [
        'checking' => 'cash', 'savings' => 'cash', 'money_market' => 'cash', 'cd' => 'cash', 'treasury' => 'cash',
        'ira' => 'pretax', '401k' => 'pretax', '403b' => 'pretax', '457b' => 'pretax', 'sep_ira' => 'pretax', 'solo_401k' => 'pretax',
        'roth_ira' => 'roth', 'roth_401k' => 'roth', 'hsa' => 'hsa', '529' => 'education', 'utma' => 'taxable',
        'private_fund' => 'illiquid', 'business' => 'illiquid', 'brokerage' => 'taxable', 'crypto' => 'taxable',
    ];

    public function __construct(private readonly AccessContext $ctx) {}

    public static function bucketFor(object $acc): string
    {
        return self::BUCKET[$acc->kind] ?? ($acc->tax_bucket === 'pretax' ? 'pretax' : ($acc->tax_bucket === 'roth' ? 'roth' : 'taxable'));
    }

    public function build(string $scenarioId): array
    {
        $sc = $this->ctx->constrain(DB::table('plan_scenarios'), 'planning', 'read')->where('id', $scenarioId)->whereNull('archived_at')->first();
        if (! $sc) {
            throw ApiError::notFound('Scenario not found.');
        }
        $plan = DB::table('plans')->find($sc->plan_id);
        $a = json_decode((string) $sc->assumptions, true) ?: [];
        $peopleOverrides = collect(json_decode((string) $sc->people, true) ?: [])->keyBy('id');
        $participants = json_decode((string) $plan->participant_person_ids, true) ?: [];
        $today = now()->toDateString();
        $issues = [];

        $people = [];
        foreach (DB::table('persons')->whereIn('id', $participants)->where('workspace_id', $this->ctx->workspace->id)->get() as $p) {
            $o = (array) ($peopleOverrides[$p->id] ?? []);
            $birthYear = $p->birth_date ? (int) substr($p->birth_date, 0, 4) : (int) ($o['birth_year'] ?? 0);
            if (! $birthYear) {
                throw new ApiError('validation_failed', "Add a birth date for {$p->display_name} before running the plan.");
            }
            [$basePay, $baseBonus] = $this->pay($p->id);
            $salary = (float) ($o['salary'] ?? $basePay);
            $bonus = (float) ($o['bonus'] ?? $baseBonus);
            $retireYear = (int) ($o['retire_year'] ?? ($birthYear + (int) ($o['retire_age'] ?? 65)));
            $ss = isset($o['ss_pia']) ? null : $this->socialSecurity($p, $retireYear, $salary);
            $people[] = [
                'id' => $p->id, 'name' => $p->display_name, 'birth_year' => $birthYear,
                'retire_year' => $retireYear,
                'death_age' => (int) ($o['death_age'] ?? $p->life_expectancy_age ?? 92),
                'salary' => $salary, 'salary_growth' => (float) ($o['salary_growth'] ?? ($a['salary_growth'] ?? 0.03)), 'bonus' => $bonus,
                'ss_pia' => (float) ($o['ss_pia'] ?? $ss['pia'] ?? 0), 'ss_claim_age' => (float) ($o['ss_claim_age'] ?? 67),
                'pension' => $o['pension'] ?? null,
            ];
            if (! isset($o['ss_pia']) && ! ($ss['pia'] ?? 0) && empty($o['no_social_security'])) {
                $issues[] = ['code' => 'ss_missing', 'message' => "No Social Security estimate for {$p->display_name}; add the earnings record or the PIA from the SSA statement (ssa.gov/myaccount)."];
            }
        }

        $nw = app(NetWorthService::class);
        $accounts = [];
        $payrollUsed = [];
        if ($this->ctx->canAny('ledger')) {
            $rows = $this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('status', 'open')->where('visibility', 'visible')->where('is_liability', false)
                ->where(fn ($q) => $q->whereIn('owner_person_id', $participants)->orWhereNull('owner_person_id'))->get();
            foreach ($rows as $acc) {
                $bucket = self::bucketFor($acc);
                if (in_array($acc->kind, ['credit_card', 'loan', 'mortgage', 'heloc'], true)) {
                    continue;
                }
                [$val] = $nw->accountValue($acc->id, $today);
                if ($val === null) {
                    $issues[] = ['code' => 'account_unvalued', 'message' => "{$acc->name} has no balance; excluded from the projection."];
                    continue;
                }
                $basis = DB::table('lots')->where('account_id', $acc->id)->whereNull('archived_at')->sum(DB::raw('cost_basis * remaining_quantity / quantity'));
                $ov = (array) (($a['accounts'][$acc->id] ?? []) ?: []);
                $contribution = $ov['annual_contribution'] ?? null;
                if ($contribution === null && $acc->owner_person_id && in_array($acc->kind, ['401k', '403b', '457b', 'roth_401k'], true)) {
                    $key = $acc->owner_person_id.($acc->kind === 'roth_401k' ? ':roth' : ':pretax');
                    if (! isset($payrollUsed[$key])) {
                        $payrollUsed[$key] = true;
                        $contribution = $this->payrollDeferrals($acc->owner_person_id)[$acc->kind === 'roth_401k' ? 'roth' : 'pretax'];
                        if ($contribution > 0) {
                            $issues[] = ['code' => 'contribution_from_payroll', 'message' => "{$acc->name}: contributions of ".number_format($contribution).' a year from the latest paycheck (employer match not included unless entered).'];
                        }
                    }
                }
                $accounts[] = ['id' => $acc->id, 'name' => $acc->name, 'bucket' => $ov['bucket'] ?? $bucket, 'owner' => $acc->owner_person_id,
                    'balance' => (float) $val, 'basis' => $bucket === 'taxable' ? (float) ($ov['basis'] ?? ($basis ?: $val)) : null,
                    'allocation' => $ov['allocation'] ?? $this->allocation($acc->id, $bucket), 'annual_contribution' => (float) ($contribution ?? 0),
                    'employer_match' => (float) ($ov['employer_match'] ?? 0), 'contribution_end_year' => $ov['contribution_end_year'] ?? null,
                    'liquidity_year' => $ov['liquidity_year'] ?? null];
            }
        }
        $liabilities = [];
        if ($this->ctx->canAny('debt')) {
            foreach ($this->ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->where('status', 'active')->where('contingent', false)->get() as $l) {
                if ($l->current_balance === null) {
                    continue;
                }
                $mult = ['monthly' => 12, 'biweekly' => 26, 'quarterly' => 4, 'annual' => 1][$l->payment_frequency] ?? 12;
                $liabilities[] = ['id' => $l->id, 'name' => $l->name, 'balance' => (float) $l->current_balance, 'rate' => (float) ($l->interest_rate ?? 0),
                    'payment' => (float) ($l->payment_amount ?? 0) * $mult, 'extra_payment' => (float) ($a['extra_debt_payments'][$l->id] ?? 0),
                    'interest_deductible' => $l->deductible_interest_kind === 'qualified_residence'];
            }
        }
        $properties = [];
        if ($this->ctx->canAny('real_estate')) {
            foreach ($this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->where('status', 'owned')->get() as $p) {
                [$val] = $nw->valuation('property', $p->id, $today);
                $val ??= $p->purchase_price;
                if ($val === null) {
                    continue;
                }
                $ov = (array) ($a['properties'][$p->id] ?? []);
                $mortgage = DB::table('liabilities')->where('collateral_type', 'property')->where('collateral_id', $p->id)->whereNull('archived_at')->value('id');
                $properties[] = ['id' => $p->id, 'name' => $p->name, 'value' => (float) $val, 'appreciation' => (float) ($ov['appreciation'] ?? ($a['property_appreciation'] ?? 0.03)),
                    'sell_year' => $ov['sell_year'] ?? null, 'selling_cost_pct' => (float) ($ov['selling_cost_pct'] ?? 0.06),
                    'basis' => (float) (($p->purchase_price ?? 0) + ($p->closing_costs ?? 0)), 'primary_residence' => $p->kind === 'primary',
                    'annual_cost' => (float) ($ov['annual_cost'] ?? 0), 'net_rent' => (float) ($ov['net_rent'] ?? 0), 'mortgage_id' => $mortgage];
            }
        }
        $events = json_decode((string) $sc->events, true) ?: [];
        $strategy = json_decode((string) $sc->strategy, true) ?: [];
        $start = (int) ($a['start_year'] ?? $plan->start_year);
        // Forecast through the end of the longest planning life, within the engine's 80-year limit.
        $lifeEnd = max(array_map(fn ($p) => $p['birth_year'] + $p['death_age'], $people) ?: [(int) $plan->horizon_year]);
        $end = min($start + 79, max((int) $plan->horizon_year, $lifeEnd));
        $events = array_merge([], ...array_map(fn ($e) => $this->events((array) $e, $people, $start, (float) ($a['inflation'] ?? 0.025)), $events));

        return [
            'start_year' => $start, 'end_year' => $end,
            'inflation' => (float) ($a['inflation'] ?? 0.025), 'state' => ($a['state'] ?? 'NJ') === 'NONE' ? 'NONE' : 'NJ',
            'people' => $people, 'accounts' => $accounts, 'liabilities' => $liabilities, 'properties' => $properties,
            'streams' => $a['streams'] ?? [], 'events' => $events,
            'expenses' => ['essential' => (float) ($a['essential_spending'] ?? 0), 'discretionary' => (float) ($a['discretionary_spending'] ?? 0),
                'healthcare_pre65' => (float) ($a['healthcare_pre65'] ?? 0), 'healthcare_65' => (float) ($a['healthcare_65'] ?? 0),
                'healthcare_growth' => (float) ($a['healthcare_growth'] ?? 0.05), 'phases' => $a['spending_phases'] ?? [],
                'survivor_multiplier' => (float) ($a['survivor_multiplier'] ?? 0.75)],
            'returns' => $a['returns'] ?? new \stdClass,
            'strategy' => $strategy ?: new \stdClass,
            'mc' => ['paths' => (int) ($a['mc_paths'] ?? 1000), 'seed' => (int) ($a['mc_seed'] ?? crc32($scenarioId)), 'method' => $a['mc_method'] ?? 'normal'],
            '_issues' => $issues,
        ];
    }

    /** Social Security estimate from the person's earnings record (or statement PIA), projecting today's pay until retirement. */
    public function socialSecurity(object $person, int $retireYear, float $salary): ?array
    {
        if (! $person->birth_date) {
            return null;
        }
        $prof = $this->ctx->constrain(DB::table('ss_profiles'), 'planning', 'read')->where('person_id', $person->id)->whereNull('archived_at')->orderByDesc('updated_at')->first();
        if (! $prof) {
            return null;
        }
        $future = $prof->future_earnings !== null ? (float) $prof->future_earnings : $salary;

        return SocialSecurity::estimate((string) $person->birth_date, json_decode((string) $prof->earnings, true) ?: [], $future, $retireYear,
            $prof->statement_pia !== null ? (float) $prof->statement_pia : null) + ['profile_id' => $prof->id];
    }

    /** [salary, bonus] from current employments; base salary, else the latest paycheck's regular pay annualized. */
    public function pay(string $personId): array
    {
        if (! $this->ctx->canAny('compensation')) {
            return [0.0, 0.0];
        }
        $today = now()->toDateString();
        $emp = $this->ctx->constrain(DB::table('employments'), 'compensation', 'read')->where('person_id', $personId)->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('end_on')->orWhere('end_on', '>=', $today))->get();

        return [(float) $emp->sum(fn ($e) => (float) ($e->base_salary ?? 0) ?: $this->payrollAnnualBase($e)),
            (float) $emp->sum(fn ($e) => (float) ($e->base_salary ?? 0) * (float) ($e->bonus_target_pct ?? 0))];
    }

    /** Annual 401(k)-type deferrals at the latest approved paycheck's rate. */
    public function payrollDeferrals(string $personId): array
    {
        if (! $this->ctx->canAny('compensation')) {
            return ['pretax' => 0.0, 'roth' => 0.0];
        }
        $snap = $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('person_id', $personId)->where('status', 'approved')
            ->whereNull('archived_at')->orderByDesc('pay_date')->first();
        if (! $snap) {
            return ['pretax' => 0.0, 'roth' => 0.0];
        }
        $cur = json_decode((string) $snap->current, true) ?: [];
        $freq = DB::table('employments')->where('id', $snap->employment_id)->value('pay_frequency');
        $periods = ['weekly' => 52, 'biweekly' => 26, 'semimonthly' => 24, 'monthly' => 12, 'annual' => 1][$freq ?? 'biweekly'] ?? 26;

        return ['pretax' => round((float) ($cur['pretax_401k'] ?? 0) * $periods, 2), 'roth' => round((float) ($cur['roth_401k'] ?? 0) * $periods, 2)];
    }

    /** Regular annual pay when the employment has no base salary: the median recent paycheck (so a bonus check doesn't set the rate), annualized. */
    public function payrollAnnualBase(object $emp): float
    {
        $snaps = $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('employment_id', $emp->id)->where('status', 'approved')
            ->whereNull('archived_at')->orderByDesc('pay_date')->limit(8)->get();
        if ($snaps->isEmpty()) {
            return 0.0;
        }
        $regular = $snaps->map(function ($s) {
            $cur = json_decode((string) $s->current, true) ?: [];

            return max(0.0, (float) ($cur['gross'] ?? $s->gross ?? 0) - (float) ($cur['bonus'] ?? 0) - (float) ($cur['rsu_income'] ?? 0));
        })->sort()->values();
        $mid = intdiv($regular->count(), 2);
        $median = $regular->count() % 2 ? $regular[$mid] : ($regular[$mid - 1] + $regular[$mid]) / 2;
        $periods = ['weekly' => 52, 'biweekly' => 26, 'semimonthly' => 24, 'monthly' => 12, 'annual' => 1][$emp->pay_frequency ?? 'biweekly'] ?? 26;

        return round($median * $periods, 2);
    }

    /** Scenario events may be dated by a person's age, repeat for several years and be stated in today's dollars; the engine takes nominal amounts by calendar year. */
    private function events(array $e, array $people, int $start, float $inflation): array
    {
        if (! isset($e['year']) && isset($e['age'], $e['person'])) {
            $p = collect($people)->firstWhere('id', $e['person']);
            if (! $p) {
                return [];
            }
            $e['year'] = $p['birth_year'] + (int) $e['age'];
        }
        if (! isset($e['year'], $e['kind'], $e['amount'])) {
            return [];
        }
        $out = [];
        for ($i = 0; $i < max(1, min(40, (int) ($e['repeat_years'] ?? 1))); $i++) {
            $y = (int) $e['year'] + $i;
            $amount = (float) $e['amount'] * (($e['today_dollars'] ?? false) ? (1 + $inflation) ** max(0, $y - $start) : 1.0);
            $out[] = ['year' => $y, 'kind' => (string) $e['kind'], 'amount' => round($amount, 2), 'tax' => $e['tax'] ?? 'none', 'label' => (string) ($e['label'] ?? '')];
        }

        return $out;
    }

    private function allocation(string $accountId, string $bucket): array
    {
        $rows = DB::table('holdings as h')->leftJoin('instruments as i', 'i.id', '=', 'h.instrument_id')->where('h.account_id', $accountId)->whereNull('h.archived_at')
            ->where('h.as_of', DB::table('holdings')->where('account_id', $accountId)->max('as_of'))->get(['i.asset_class', 'i.kind', 'h.market_value']);
        $tot = 0.0;
        $w = [];
        foreach ($rows as $r) {
            $cls = match (true) {
                in_array($r->asset_class, ['us_equity', 'intl_equity', 'bonds', 'cash', 'real_estate', 'alternatives'], true) => $r->asset_class,
                in_array($r->asset_class, ['em_equity'], true) => 'intl_equity',
                in_array($r->asset_class, ['tips', 'munis'], true) => 'bonds',
                in_array($r->asset_class, ['private_equity', 'private_credit', 'commodities', 'crypto'], true) => 'alternatives',
                in_array($r->kind, ['money_market', 'cash', 'treasury', 'cd'], true) => 'cash',
                in_array($r->kind, ['bond'], true) => 'bonds',
                default => 'us_equity',
            };
            $v = (float) ($r->market_value ?? 0);
            $w[$cls] = ($w[$cls] ?? 0) + $v;
            $tot += $v;
        }
        if ($tot <= 0) {
            return $bucket === 'cash' ? ['cash' => 1.0] : ['us_equity' => 0.6, 'bonds' => 0.4];
        }

        return array_map(fn ($v) => round($v / $tot, 6), $w);
    }

    /** Categories that move money rather than spend it, or that the projection models separately (debts, savings). */
    private const NOT_SPENDING = '/transfer|credit card payment|^buy$|^sell$|mortgage|loan repayment|529|investment|paycheck|savings contribution|retirement contribution/i';

    /**
     * Spending baseline ("burn rate") from complete months, with disclosed exclusions. Uses the ledger, plus synced
     * transactions still awaiting import review, so the figure exists before imports are committed.
     */
    public function spendingBaseline(int $months = 12): array
    {
        $end = now()->startOfMonth()->subDay()->toDateString();
        $start = now()->startOfMonth()->subMonths($months)->toDateString();
        $rows = [];
        $seen = [];
        foreach ($this->ctx->constrain(DB::table('transactions'), 'ledger', 'read')->whereNull('archived_at')->whereBetween('posted_on', [$start, $end])
            ->where('kind', 'spend')->whereNull('transfer_group')->get(['posted_on', 'amount', 'category', 'tags', 'id', 'external_id']) as $r) {
            $rows[] = ['id' => $r->id, 'posted_on' => $r->posted_on, 'spend' => abs((float) $r->amount), 'category' => $r->category, 'tags' => json_decode((string) $r->tags, true) ?: []];
            if ($r->external_id) {
                $seen[$r->external_id] = true;
            }
        }
        $staged = 0;
        $batches = $this->ctx->constrain(DB::table('import_batches'), 'ledger', 'read')->whereIn('status', ['received', 'previewed'])->whereNotNull('connection_id')->pluck('id');
        $stagedRows = $batches->isEmpty() ? collect() : DB::table('import_rows')->whereIn('batch_id', $batches)->get(['id', 'external_id', 'fingerprint', 'normalized']);
        $spendCats = [];
        $pending = [];
        foreach ($stagedRows as $r) {
            $n = json_decode((string) $r->normalized, true) ?: [];
            $d = (string) ($n['posted_on'] ?? '');
            $key = $r->external_id ?: $r->fingerprint;
            if ($d < $start || $d > $end || ($key && isset($seen[$key]))) {
                continue;
            }
            if ($key) {
                $seen[$key] = true;
            }
            $amt = (float) ($n['amount'] ?? 0);
            $cat = (string) ($n['category'] ?? 'Uncategorized');
            if (($n['kind'] ?? '') === 'spend' && $amt < 0) {
                $spendCats[$cat] = true;
            }
            $pending[] = ['id' => $r->id, 'posted_on' => $d, 'amount' => $amt, 'category' => $cat];
        }
        foreach ($pending as $p) {
            // Outflows are spending; inflows in a spending category (or "Refunds") offset it; other inflows are income.
            if ($p['amount'] < 0 || isset($spendCats[$p['category']]) || strcasecmp($p['category'], 'Refunds') === 0) {
                $rows[] = ['id' => $p['id'], 'posted_on' => $p['posted_on'], 'spend' => -$p['amount'], 'category' => $p['category'], 'tags' => []];
                $staged++;
            }
        }
        // Only whole months inside the data's coverage count.
        $first = collect($rows)->min('posted_on');
        if ($first && $first > $start) {
            $start = substr($first, 8, 2) === '01' ? $first : date('Y-m-01', strtotime(substr($first, 0, 7).'-01 +1 month'));
        }
        $byCat = [];
        $byMonth = [];
        $oneOffs = [];
        $excluded = [];
        foreach ($rows as $r) {
            if ($r['posted_on'] < $start) {
                continue;
            }
            $c = $r['category'] ?: 'Uncategorized';
            if (preg_match(self::NOT_SPENDING, $c)) {
                $excluded[$c] = round(($excluded[$c] ?? 0) + $r['spend'], 2);
                continue;
            }
            if (in_array('one-off', array_map('strtolower', $r['tags']), true) || $r['spend'] >= 10000) {
                $oneOffs[] = ['id' => $r['id'], 'posted_on' => $r['posted_on'], 'category' => $c, 'amount' => round($r['spend'], 2)];
                continue;
            }
            $byCat[$c] = ($byCat[$c] ?? 0) + $r['spend'];
            $m = substr($r['posted_on'], 0, 7);
            $byMonth[$m] = ($byMonth[$m] ?? 0) + $r['spend'];
        }
        arsort($byCat);
        ksort($byMonth);
        $monthsWithData = max(1, count($byMonth));

        return ['from' => $start, 'to' => $end, 'complete_months' => count($byMonth),
            'monthly_average' => round(array_sum($byMonth) / $monthsWithData, 2), 'annualized' => round(array_sum($byMonth) / $monthsWithData * 12, 2),
            'by_category' => array_values(array_filter(array_map(fn ($k, $v) => ['category' => $k, 'monthly' => round($v / $monthsWithData, 2)], array_keys($byCat), $byCat), fn ($c) => $c['monthly'] > 0)),
            'by_month' => array_map(fn ($v) => round($v, 2), $byMonth), 'excluded_one_offs' => $oneOffs, 'excluded_categories' => $excluded,
            'staged_rows' => $staged, 'source' => $staged ? 'ledger_and_synced' : 'ledger',
            'exclusions' => 'Transfers, card payments, investment trades, savings contributions, income and items tagged one-off or ≥ $10,000 are excluded; refunds offset spending. Mortgage and loan payments are excluded because the projection pays your debts from their balances and terms. Payroll deductions (taxes, benefits, 401(k)) never reach the bank, so they are not in this figure. Partial months are excluded.'];
    }
}

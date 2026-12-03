<?php

namespace App\Services\Planning;

use App\Services\NetWorthService;
use App\Support\AccessContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Forecasting seed: the live facts a forecast starts from (people, take-home pay, spending, balances, debts, property,
 * Social Security, goals). Scenarios store only the user's choices, so the forecast follows the records as they change.
 */
final class ForecastSeed
{
    private const PERIODS = ['weekly' => 52, 'biweekly' => 26, 'semimonthly' => 24, 'monthly' => 12, 'annual' => 1];

    /** Monarch-style classes; growth defaults follow Monarch's (savings 3%, investments 7%, real estate 3%, vehicles -15%, checking 0%). */
    private const CLASSES = [
        'checking' => 'checking', 'savings' => 'cash', 'money_market' => 'cash', 'cd' => 'cash', 'treasury' => 'cash',
        'brokerage' => 'taxable', 'crypto' => 'taxable', 'utma' => 'taxable', 'private_fund' => 'taxable', 'business' => 'taxable',
        'ira' => 'tax_deferred', 'sep_ira' => 'tax_deferred', 'solo_401k' => 'tax_deferred', '401k' => 'tax_deferred', '403b' => 'tax_deferred', '457b' => 'tax_deferred',
        'roth_ira' => 'roth', 'roth_401k' => 'roth', 'hsa' => 'hsa', '529' => 'education',
    ];

    public function __construct(private readonly AccessContext $ctx) {}

    public function build(): array
    {
        $today = now()->toDateString();
        $b = new PlanInputBuilder($this->ctx);
        $nw = app(NetWorthService::class);
        $people = $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->whereNull('death_date')->orderBy('birth_date')->get()
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name, 'birth_date' => $p->birth_date, 'age' => $p->birth_date ? Carbon::parse($p->birth_date)->age : null,
                'adult' => ! $p->birth_date || Carbon::parse($p->birth_date)->age >= 18, 'life_expectancy_age' => $p->life_expectancy_age])->values()->all();
        $adults = array_column(array_filter($people, fn ($p) => $p['adult']), 'id');

        $income = [];
        $pay = [];
        foreach ($adults as $pid) {
            $pp = $b->payProfile()->for($pid);
            $pay[$pid] = ['base' => $pp['base'], 'bonus' => $pp['bonus'], 'equity' => $pp['equity'], 'gross' => $pp['gross'], 'take_home' => $pp['take_home'],
                'pretax_401k' => $pp['pretax_401k'], 'roth_401k' => $pp['roth_401k'], 'employer_match' => $pp['employer_match'], 'as_of' => $pp['as_of'], 'basis' => $pp['basis']];
            if ($pp['take_home'] > 0) {
                $income[] = ['key' => "pay:{$pid}", 'name' => collect($people)->firstWhere('id', $pid)['name'].' take-home pay', 'owner' => $pid, 'amount' => round($pp['take_home']),
                    'gross' => round($pp['base'] + $pp['bonus']), 'basis' => implode('; ', $pp['basis'])];
            }
        }
        $spending = $this->ctx->canAny('ledger') ? $b->spendingBaseline(12) : null;

        $accounts = [];
        if ($this->ctx->canAny('ledger')) {
            $used = [];
            // An account that reports a policy's cash value is forecast as the policy instead.
            $policyAccounts = \App\Services\InsuranceService::linkedAccounts($this->ctx);
            foreach ($this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('status', 'open')->where('visibility', 'visible')
                ->where('is_liability', false)->whereNotIn('kind', ['credit_card', 'loan', 'mortgage', 'heloc'])->whereNotIn('id', $policyAccounts ?: ['-'])->orderBy('name')->get() as $a) {
                [$val] = $nw->accountValue($a->id, $today);
                if ($val === null) {
                    continue;
                }
                $class = self::CLASSES[$a->kind] ?? match ($a->tax_bucket) { 'pretax' => 'tax_deferred', 'roth' => 'roth', 'hsa' => 'hsa', 'education' => 'education', default => 'cash' };
                $contrib = 0.0;
                if ($a->owner_person_id && in_array($a->kind, ['401k', '403b', '457b', 'roth_401k', 'hsa'], true) && ! isset($used[$a->owner_person_id.$a->kind])) {
                    $used[$a->owner_person_id.$a->kind] = true;
                    $d = $b->payrollDeferrals($a->owner_person_id);
                    $contrib = $a->kind === 'roth_401k' ? $d['roth'] : ($a->kind === 'hsa' ? 0.0 : $d['pretax'] + $d['match']);
                }
                $minorOwner = $a->owner_person_id && ! in_array($a->owner_person_id, $adults, true);
                $accounts[] = ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'class' => $class, 'owner' => $a->owner_person_id, 'balance' => round((float) $val, 2),
                    'payroll_contribution' => round($contrib), 'default_include' => ! $minorOwner, 'note' => $minorOwner ? "Owned by a child; excluded by default" : null];
            }
        }
        $debts = [];
        if ($this->ctx->canAny('debt')) {
            foreach ($this->ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->where('status', 'active')->where('contingent', false)->get() as $l) {
                if ($l->current_balance === null || (float) $l->current_balance <= 0) {
                    continue;
                }
                $per = self::PERIODS[$l->payment_frequency] ?? 12;
                $monthly = max(0.0, ((float) ($l->payment_amount ?? 0) - (float) ($l->escrow_amount ?? 0)) * $per / 12);
                $debts[] = ['id' => $l->id, 'name' => $l->name, 'kind' => $l->kind, 'balance' => round((float) $l->current_balance, 2), 'rate' => (float) ($l->interest_rate ?? 0),
                    'monthly_payment' => round($monthly, 2), 'escrow_monthly' => round((float) ($l->escrow_amount ?? 0) * $per / 12, 2),
                    'collateral_id' => $l->collateral_type === 'property' ? $l->collateral_id : null, 'default_include' => $l->kind !== 'credit_card' && $monthly > 0,
                    'note' => $monthly <= 0 ? 'No payment on file; excluded until a payment is set' : null];
            }
        }
        $property = [];
        if ($this->ctx->canAny('real_estate')) {
            foreach ($this->ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->where('status', 'owned')->get() as $p) {
                [$val] = $nw->valuation('property', $p->id, $today);
                $val ??= $p->purchase_price;
                if ($val !== null) {
                    $improved = (float) DB::table('property_improvements')->where('property_id', $p->id)->whereNull('archived_at')->whereNull('disposed_on')->sum('cost');
                    $dep = \App\Services\RealEstate\Depreciation::forYear($p, (int) now()->year);
                    $taken = array_sum(array_map(fn ($c) => (float) $c['accumulated'], $dep['components']));
                    $property[] = ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'class' => 'real_estate', 'balance' => round((float) $val, 2),
                        'basis' => $p->purchase_price !== null ? round((float) $p->purchase_price + (float) ($p->closing_costs ?? 0) + $improved, 2) : null,
                        'acquired_on' => $p->acquired_on, 'depreciation_taken' => round($taken, 2), 'depreciation_yearly' => round((float) $dep['total'], 2),
                        // The owner's expected yearly change for this home, when set (Value & loans tab).
                        'growth' => $p->value_rate !== null ? (float) $p->value_rate : null];
                }
            }
        }
        if ($this->ctx->canAny('assets')) {
            // Physical assets the valuation engine models: vehicles, boats, trailers and aircraft as "vehicle", everything else
            // (jewelry, handbags, art, furnishings…) as "personal". Each carries its own expected yearly change.
            $values = new \App\Services\Valuation\AssetValuationService($this->ctx);
            foreach ($this->ctx->constrain(DB::table('assets'), 'assets', 'read')->whereNull('archived_at')->where('status', 'owned')
                ->whereIn('kind', array_keys(\App\Services\Valuation\AssetCurves::KINDS))->orderBy('name')->get() as $a) {
                [$val] = $nw->valuation('asset', $a->id, $today);
                $val ??= \App\Services\Valuation\AssetCurves::baseline($a->kind, $a->cost, $a->acquired_on)['value'] ?? $a->cost;
                if ($val !== null) {
                    $property[] = ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind,
                        'class' => in_array($a->kind, \App\Resources\Taxonomy::CONVEYANCE_ASSETS, true) ? 'vehicle' : 'personal',
                        'balance' => round((float) $val, 2), 'growth' => $values->rate($a)['rate']];
                }
            }
        }

        $ss = [];
        foreach ($adults as $pid) {
            $person = DB::table('persons')->find($pid);
            if (! $person->birth_date) {
                continue;
            }
            [$salary] = $b->pay($pid);
            $est = $b->socialSecurity($person, (int) substr($person->birth_date, 0, 4) + 65, $salary);
            if ($est && $est['pia'] > 0) {
                $ss[$pid] = ['pia' => $est['pia'], 'fra_months' => $est['fra']['months'], 'claim_options' => $est['claim_options'], 'method' => $est['method']];
            }
        }
        $goals = $this->ctx->canAny('planning') ? $this->ctx->constrain(DB::table('family_goals'), 'planning', 'read')->whereNull('archived_at')->where('status', 'active')
            ->whereNotNull('target_date')->get(['id', 'title', 'kind', 'target_amount', 'target_date'])->map(fn ($g) => (array) $g)->values()->all() : [];

        return [
            'today' => $today, 'year' => (int) now()->year,
            'scope_id' => $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereIn('id', $adults ?: ['-'])->value('scope_id'),
            'people' => $people, 'income' => $income,
            'expenses' => $spending ? ['annual' => round($spending['annualized']), 'monthly' => $spending['monthly_average'], 'months' => $spending['complete_months'],
                'by_category' => array_slice($spending['by_category'], 0, 12)] : null,
            'accounts' => $accounts, 'debts' => $debts, 'property' => $property, 'social_security' => (object) $ss, 'goals' => $goals,
            'equity' => $this->equity(), 'retirement' => $this->retirementPlan(), 'pay' => (object) $pay, 'policies' => $this->policies($adults),
        ];
    }

    /**
     * Life policies on the adults: face, when cover ends, and the cash value projection terms for permanent ones. The
     * death benefit goes to the household unless a trust owns the policy or the primary beneficiaries are someone else.
     */
    private function policies(array $adults): array
    {
        if (! $this->ctx->canAny('insurance')) {
            return [];
        }
        $svc = app(\App\Services\InsuranceService::class);
        $out = [];
        foreach ($this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('status', 'active')
            ->whereIn('kind', \App\Services\InsuranceService::LIFE_KINDS)->whereNotNull('face_amount')->orderBy('name')->get() as $p) {
            $insured = collect(json_decode((string) $p->insured, true) ?: [])->pluck('person_id')->filter()->first();
            if (! $insured || ! in_array($insured, $adults, true)) {
                continue;
            }
            $primary = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('beneficiary_designations'), 'estate', 'read')->whereNull('archived_at')
                ->where('subject_type', 'policy')->where('subject_id', $p->id)->where('tier', 'primary')->get(['beneficiary_type', 'beneficiary_id']) : collect();
            $toHousehold = $p->owner_type !== 'entity' && ($primary->isEmpty() || $primary->contains(fn ($b) => $b->beneficiary_type === 'person' && in_array($b->beneficiary_id, $adults, true)));
            $out[] = ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'face' => (float) $p->face_amount, 'term_end' => $p->term_end, 'insured_id' => $insured,
                'group' => $p->kind === 'group_life' || (bool) $p->employer_sponsored || (bool) $p->employment_id, 'pays_household' => $toHousehold, 'terms' => $svc->terms($this->ctx, $p)];
        }

        return $out;
    }

    /**
     * Equity grants with what is still to come: unvested tranches and vested-but-unexercised options, priced from the
     * market (public symbols), the latest company valuation (private) or the grant's FMV.
     */
    private function equity(): array
    {
        if (! $this->ctx->canAny('compensation')) {
            return [];
        }
        $today = now()->toDateString();
        $out = [];
        foreach ($this->ctx->constrain(DB::table('equity_grants'), 'compensation', 'read')->whereNull('archived_at')->whereIn('status', ['active', 'fully_vested'])->orderBy('grant_date')->get() as $g) {
            $tr = DB::table('equity_tranches')->where('grant_id', $g->id)->whereNull('archived_at')->where('status', '!=', 'forfeited')->orderBy('vest_date')->get();
            $future = $tr->where('vest_date', '>', $today)->map(fn ($t) => ['date' => $t->vest_date, 'units' => (float) $t->units, 'condition' => $t->condition])->values()->all();
            $isOption = in_array($g->grant_type, ['iso', 'nso', 'sar'], true);
            $vestedOpen = $isOption ? max(0.0, $tr->where('vest_date', '<=', $today)->sum(fn ($t) => (float) $t->units - (float) $t->units_exercised)) : 0.0;
            if (! $future && $vestedOpen <= 0) {
                continue;
            }
            [$price, $source] = \App\Services\EquityService::sharePrice($this->ctx, $g);
            $pi = \App\Services\EquityService::isProfitsInterest($g->grant_type);
            $out[] = ['id' => $g->id, 'person_id' => $g->person_id, 'company' => $g->company_name, 'symbol' => $g->symbol, 'type' => $g->grant_type,
                'strike' => $pi ? ($g->participation_threshold !== null ? (float) $g->participation_threshold : null) : ($g->strike_price !== null ? (float) $g->strike_price : null),
                'price' => $price, 'price_source' => $source, 'exit_on' => \App\Services\EquityService::exitModel($this->ctx, $g->company_name)?->expected_exit_on,
                'expiration_date' => $g->expiration_date, 'vested_unexercised' => round($vestedOpen, 4), 'tranches' => $future];
        }

        return $out;
    }

    /** The baseline retirement plan, so a forecast can start from (and re-sync to) the same ages, benefits and events. */
    private function retirementPlan(): ?array
    {
        if (! $this->ctx->canAny('planning')) {
            return null;
        }
        $sc = $this->ctx->constrain(DB::table('plan_scenarios'), 'planning', 'read')->whereNull('archived_at')->orderByDesc('is_baseline')->orderByDesc('updated_at')->first();
        if (! $sc) {
            return null;
        }
        $mc = DB::table('plan_runs')->where('scenario_id', $sc->id)->where('kind', 'montecarlo')->where('status', 'completed')->orderByDesc('created_at')->value('summary');

        return ['scenario_id' => $sc->id, 'name' => $sc->name, 'updated_at' => (string) $sc->updated_at,
            'people' => json_decode((string) $sc->people, true) ?: [], 'events' => json_decode((string) $sc->events, true) ?: [],
            'assumptions' => json_decode((string) $sc->assumptions, true) ?: (object) [],
            'probability_success' => $mc ? (json_decode((string) $mc, true)['probability_success'] ?? null) : null];
    }
}

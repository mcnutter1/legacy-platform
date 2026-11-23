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
        foreach ($adults as $pid) {
            [$net, $how] = $this->takeHome($pid);
            if ($net <= 0) {
                [$salary, $bonus] = $b->pay($pid);
                // No paychecks on file: assume about 70% of gross pay reaches the bank.
                [$net, $how] = $salary + $bonus > 0 ? [($salary + $bonus) * 0.7, 'estimated at 70% of salary; edit to your real take-home'] : [0.0, null];
            }
            if ($net > 0) {
                $income[] = ['key' => "pay:{$pid}", 'name' => collect($people)->firstWhere('id', $pid)['name'].' take-home pay', 'owner' => $pid, 'amount' => round($net), 'basis' => $how];
            }
        }
        $spending = $this->ctx->canAny('ledger') ? $b->spendingBaseline(12) : null;

        $accounts = [];
        if ($this->ctx->canAny('ledger')) {
            $used = [];
            foreach ($this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('status', 'open')->where('visibility', 'visible')
                ->where('is_liability', false)->whereNotIn('kind', ['credit_card', 'loan', 'mortgage', 'heloc'])->orderBy('name')->get() as $a) {
                [$val] = $nw->accountValue($a->id, $today);
                if ($val === null) {
                    continue;
                }
                $class = self::CLASSES[$a->kind] ?? match ($a->tax_bucket) { 'pretax' => 'tax_deferred', 'roth' => 'roth', 'hsa' => 'hsa', 'education' => 'education', default => 'cash' };
                $contrib = 0.0;
                if ($a->owner_person_id && in_array($a->kind, ['401k', '403b', '457b', 'roth_401k', 'hsa'], true) && ! isset($used[$a->owner_person_id.$a->kind])) {
                    $used[$a->owner_person_id.$a->kind] = true;
                    $d = $b->payrollDeferrals($a->owner_person_id);
                    $contrib = $a->kind === 'roth_401k' ? $d['roth'] : ($a->kind === 'hsa' ? 0.0 : $d['pretax']);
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
                        'acquired_on' => $p->acquired_on, 'depreciation_taken' => round($taken, 2), 'depreciation_yearly' => round((float) $dep['total'], 2)];
                }
            }
        }
        if ($this->ctx->canAny('assets')) {
            foreach ($this->ctx->constrain(DB::table('assets'), 'assets', 'read')->whereNull('archived_at')->where('status', 'owned')->where('kind', 'vehicle')->get() as $a) {
                [$val] = $nw->valuation('asset', $a->id, $today);
                $val ??= $a->cost;
                if ($val !== null) {
                    $property[] = ['id' => $a->id, 'name' => $a->name, 'kind' => 'vehicle', 'class' => 'vehicle', 'balance' => round((float) $val, 2)];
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
            'equity' => $this->equity(), 'retirement' => $this->retirementPlan(),
        ];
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
            [$price, $source] = $this->sharePrice($g);
            $out[] = ['id' => $g->id, 'person_id' => $g->person_id, 'company' => $g->company_name, 'symbol' => $g->symbol, 'type' => $g->grant_type,
                'strike' => $g->strike_price !== null ? (float) $g->strike_price : null, 'price' => $price, 'price_source' => $source,
                'expiration_date' => $g->expiration_date, 'vested_unexercised' => round($vestedOpen, 4), 'tranches' => $future];
        }

        return $out;
    }

    /** @return array{0: float|null, 1: string|null} */
    private function sharePrice(object $g): array
    {
        if ($g->symbol) {
            $last = DB::table('instruments')->where('workspace_id', $g->workspace_id)->where('symbol', $g->symbol)->whereNotNull('last_price')->orderByDesc('last_price_on')->first(['last_price', 'last_price_on']);
            if ($last) {
                return [(float) $last->last_price, 'market price '.$last->last_price_on];
            }
        }
        $v = $this->ctx->constrain(DB::table('company_valuations'), 'compensation', 'read')->whereNull('archived_at')->where('company_name', $g->company_name)->orderByDesc('as_of')->first();
        if ($v) {
            return [(float) $v->price_per_share, "{$v->kind} valuation {$v->as_of}"];
        }
        $fmv = DB::table('equity_events')->where('grant_id', $g->id)->whereNotNull('fmv')->whereNull('archived_at')->orderByDesc('event_date')->first(['fmv', 'event_date']);
        if ($fmv) {
            return [(float) $fmv->fmv, 'last event '.$fmv->event_date];
        }

        return $g->fmv_at_grant !== null ? [(float) $g->fmv_at_grant, 'value at grant'] : [null, null];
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

    /** Annual take-home pay: median recent net paycheck x pay periods (a bonus check does not set the rate). */
    private function takeHome(string $personId): array
    {
        if (! $this->ctx->canAny('compensation')) {
            return [0.0, null];
        }
        $snaps = $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('person_id', $personId)->where('status', 'approved')
            ->whereNull('archived_at')->where('pay_date', '>=', now()->subYear()->toDateString())->orderByDesc('pay_date')->limit(8)->get(['net', 'employment_id']);
        $nets = $snaps->pluck('net')->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v)->sort()->values();
        if ($nets->isEmpty()) {
            return [0.0, null];
        }
        $mid = intdiv($nets->count(), 2);
        $median = $nets->count() % 2 ? $nets[$mid] : ($nets[$mid - 1] + $nets[$mid]) / 2;
        $periods = self::PERIODS[DB::table('employments')->where('id', $snaps->first()->employment_id)->value('pay_frequency') ?? 'biweekly'] ?? 26;
        $latest = $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('person_id', $personId)->where('status', 'approved')
            ->whereNull('archived_at')->orderByDesc('pay_date')->first();
        $ytd = json_decode((string) ($latest->ytd ?? ''), true) ?: [];
        if ($latest && substr((string) $latest->pay_date, 0, 4) === now()->format('Y') && (float) ($ytd['gross'] ?? 0) > 0 && (float) $latest->gross > 0) {
            // This year's gross (bonuses included) projected to December at the latest check's pay, times its take-home share.
            $remaining = max(0, (int) floor((strtotime(now()->format('Y').'-12-31') - strtotime((string) $latest->pay_date)) / (365 / $periods * 86400)));
            $cur = json_decode((string) $latest->current, true) ?: [];
            $regular = (float) $latest->gross - (float) ($cur['bonus'] ?? 0) - (float) ($cur['rsu_income'] ?? 0);
            $annualGross = (float) $ytd['gross'] + $regular * $remaining;
            $ratio = (float) $latest->net / (float) $latest->gross;

            return [$annualGross * $ratio, 'this year\'s gross pay incl. bonuses ('.number_format($annualGross).') × '.round($ratio * 100).'% take-home share of the latest paycheck'];
        }

        return [$median * $periods, "median of {$nets->count()} recent paychecks × {$periods}"];
    }
}

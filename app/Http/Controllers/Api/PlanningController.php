<?php

namespace App\Http\Controllers\Api;

use App\Jobs\JobService;
use App\Services\Planning\PlanInputBuilder;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlanningController extends ApiController
{
    public function run(Request $r, JobService $jobs, string $scenario): JsonResponse
    {
        $ctx = $this->ctx();
        $sc = $ctx->constrain(DB::table('plan_scenarios'), 'planning', 'read')->where('id', $scenario)->whereNull('archived_at')->first();
        if (! $sc) {
            throw ApiError::notFound();
        }
        $plan = DB::table('plans')->find($sc->plan_id);
        $participants = json_decode((string) $plan->participant_person_ids, true) ?: [];
        if (count($participants) > 1 && $plan->kind !== 'individual') {
            // Combined planning requires each participant's recorded consent when they have their own login.
            $linked = DB::table('memberships')->where('workspace_id', $ctx->workspace->id)->whereIn('person_id', $participants)->where('status', 'active')->pluck('id');
            foreach ($linked as $mid) {
                if ($mid !== $ctx->membership->id && ! DB::table('consents')->where('membership_id', $mid)->where('kind', 'combined_planning')->whereNull('revoked_at')->exists()) {
                    throw new ApiError('consent_required', 'Every participant with a login must consent to combined planning (Settings → Consents).', 403);
                }
            }
        }
        $kind = match ($r->input('kind', 'deterministic')) { 'montecarlo' => 'montecarlo', 'stress' => 'stress', default => 'deterministic' };
        $runId = (string) Str::ulid();
        DB::table('plan_runs')->insert(['id' => $runId, 'workspace_id' => $sc->workspace_id, 'scope_id' => $sc->scope_id, 'scenario_id' => $sc->id, 'kind' => $kind,
            'status' => 'pending', 'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $type = ['deterministic' => 'plan.project', 'montecarlo' => 'plan.montecarlo', 'stress' => 'plan.stress'][$kind];
        $job = $jobs->enqueue($ctx, $type, array_filter(['scenario_id' => $sc->id, 'run_id' => $runId, 'paths' => $r->input('paths'), 'seed' => $r->input('seed')], fn ($v) => $v !== null),
            'plan_run', $runId, $sc->scope_id);
        DB::table('plan_runs')->where('id', $runId)->update(['job_id' => $job->id]);

        return response()->json(['data' => ['run_id' => $runId, 'job' => $job->present()]], 202);
    }

    public function show(string $run): JsonResponse
    {
        $r = $this->ctx()->constrain(DB::table('plan_runs'), 'planning', 'read')->where('id', $run)->first();
        if (! $r) {
            throw ApiError::notFound();
        }

        return $this->ok(['id' => $r->id, 'scenario_id' => $r->scenario_id, 'kind' => $r->kind, 'status' => $r->status, 'seed' => $r->seed, 'paths' => $r->paths,
            'engine_version' => $r->engine_version, 'input_hash' => $r->input_hash, 'summary' => json_decode((string) $r->summary, true),
            'years' => json_decode((string) $r->years, true), 'issues' => json_decode((string) $r->issues, true), 'created_at' => $r->created_at]);
    }

    /** Branch a scenario: copies assumptions so comparisons differ only by explicit edits. */
    public function branch(Request $r, string $scenario): JsonResponse
    {
        $ctx = $this->ctx();
        $sc = $ctx->constrain(DB::table('plan_scenarios'), 'planning', 'write')->where('id', $scenario)->first();
        if (! $sc) {
            throw ApiError::notFound();
        }
        $id = (string) Str::ulid();
        DB::table('plan_scenarios')->insert(['id' => $id, 'workspace_id' => $sc->workspace_id, 'scope_id' => $sc->scope_id, 'plan_id' => $sc->plan_id, 'parent_id' => $sc->id,
            'name' => mb_substr((string) $r->input('name', $sc->name.' (alternative)'), 0, 255), 'is_baseline' => false, 'assumptions' => $sc->assumptions,
            'events' => $sc->events, 'strategy' => $sc->strategy, 'people' => $sc->people, 'status' => 'draft', 'created_by' => $ctx->user->id,
            'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        Audit::log('plan.scenario_branched', 'plan_scenario', $id, ['parent' => $sc->id], scopeId: $sc->scope_id);

        return $this->ok(['id' => $id], 201);
    }

    /** Compare scenarios and list exactly which assumptions differ from the baseline. */
    public function compare(Request $r): JsonResponse
    {
        $ctx = $this->ctx();
        $ids = array_slice((array) $r->query('scenarios', []), 0, 4);
        $scs = $ctx->constrain(DB::table('plan_scenarios'), 'planning', 'read')->whereIn('id', $ids)->get();
        if ($scs->count() < 2) {
            throw new ApiError('validation_failed', 'Choose at least two scenarios.');
        }
        $base = $scs->firstWhere('is_baseline', true) ?? $scs->first();
        $flat = fn ($s) => \Illuminate\Support\Arr::dot(['assumptions' => json_decode((string) $s->assumptions, true) ?: [], 'events' => json_decode((string) $s->events, true) ?: [],
            'strategy' => json_decode((string) $s->strategy, true) ?: [], 'people' => json_decode((string) $s->people, true) ?: []]);
        $bf = $flat($base);
        $out = [];
        foreach ($scs as $s) {
            $f = $flat($s);
            $diffs = [];
            foreach (array_unique(array_merge(array_keys($bf), array_keys($f))) as $k) {
                if (($bf[$k] ?? null) !== ($f[$k] ?? null)) {
                    $diffs[] = ['path' => $k, 'baseline' => $bf[$k] ?? null, 'scenario' => $f[$k] ?? null];
                }
            }
            $runs = DB::table('plan_runs')->where('scenario_id', $s->id)->where('status', 'completed')->orderByDesc('created_at')->get()->unique('kind')
                ->mapWithKeys(fn ($x) => [$x->kind => ['id' => $x->id, 'summary' => json_decode((string) $x->summary, true), 'input_hash' => $x->input_hash]]);
            $out[] = ['scenario_id' => $s->id, 'name' => $s->name, 'is_baseline' => $s->id === $base->id, 'differences' => array_slice($diffs, 0, 100), 'runs' => $runs];
        }

        return $this->ok(['baseline_id' => $base->id, 'scenarios' => $out]);
    }

    public function spendingBaseline(Request $r): JsonResponse
    {
        if (! $this->ctx()->canAny('ledger')) {
            throw ApiError::forbidden();
        }

        return $this->ok((new PlanInputBuilder($this->ctx()))->spendingBaseline(max(3, min(24, (int) $r->query('months', 12)))));
    }

    /** Debts › Interest: year-to-date and projected interest per debt, and where it lands on the return. */
    public function debtInterest(Request $r): JsonResponse
    {
        $ctx = $this->ctx();
        $year = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));
        $debts = $ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))->orderBy('name')->get();
        $props = $ctx->canAny('real_estate') ? $ctx->constrain(DB::table('properties'), 'real_estate', 'read')
            ->whereIn('id', $debts->where('collateral_type', 'property')->pluck('collateral_id')->filter())->get(['id', 'name', 'kind'])->keyBy('id') : collect();

        return $this->ok(['year' => $year, 'debts' => $debts->map(function ($l) use ($year, $props, $ctx) {
            $collateral = $l->collateral_type === 'property' ? ($props[$l->collateral_id] ?? null) : null;

            return ['id' => $l->id, 'name' => $l->name, 'kind' => $l->kind, 'lender' => $l->lender, 'current_balance' => $l->current_balance, 'interest_rate' => $l->interest_rate,
                'deductible_interest_kind' => $l->deductible_interest_kind, 'interest_ytd' => $l->interest_ytd, 'interest_ytd_as_of' => $l->interest_ytd_as_of,
                'edit_version' => $l->edit_version, 'collateral' => $collateral ? ['id' => $collateral->id, 'name' => $collateral->name] : null,
                'treatment' => \App\Services\DebtInterest::treatment($l, $collateral)] + \App\Services\DebtInterest::forYear($l, $year, $ctx);
        })->values()]);
    }

    /** Debts › one debt: amortization history and projection, interest by year, and Form 1098 reconciliation. */
    public function debtDetail(Request $r, string $liability): JsonResponse
    {
        $ctx = $this->ctx();
        $d = $this->validated($r, ['extra_monthly' => ['nullable', 'numeric', 'min:0', 'max:10000000']]);
        $l = $ctx->constrain(DB::table('liabilities'), 'debt', 'read')->whereNull('archived_at')->where('id', $liability)->first();
        if (! $l) {
            throw ApiError::notFound();
        }
        $year = (int) now()->format('Y');
        $from = $l->origination_on ? ($year - 10).'-01-01' : null;
        $s = \App\Services\DebtSchedule::build($l, '0', $from);
        $extra = Dec::norm((string) ($d['extra_monthly'] ?? '0'));
        $props = $ctx->canAny('real_estate') && $l->collateral_type === 'property'
            ? $ctx->constrain(DB::table('properties'), 'real_estate', 'read')->where('id', $l->collateral_id)->first(['id', 'name', 'kind']) : null;
        $interest = [];
        foreach ([$year - 1, $year, $year + 1] as $y) {
            $interest[] = ['year' => $y] + \App\Services\DebtInterest::forYear($l, $y, $ctx);
        }
        $out = ['id' => $l->id, 'treatment' => \App\Services\DebtInterest::treatment($l, $props), 'interest' => $interest, 'schedule' => null, 'forms_1098' => []];
        if (! $s) {
            return $this->ok($out);
        }
        $rows = collect($s['rows']);
        $hist = $rows->where('kind', 'history');
        $proj = $rows->where('kind', 'projected');
        $sum = fn ($c, string $k) => Dec::round(array_reduce($c->pluck($k)->all(), fn ($a, $v) => Dec::add($a, $v), '0'), 2);
        $years = $rows->groupBy(fn ($row) => (int) substr($row['due'], 0, 4))->map(fn ($g, $y) => ['year' => $y, 'interest' => $sum($g, 'interest'),
            'principal' => Dec::round(Dec::add($sum($g, 'principal'), $sum($g, 'extra')), 2), 'payments' => $sum($g, 'payment'), 'end_balance' => $g->last()['balance'],
            'kind' => $g->pluck('kind')->unique()->count() > 1 ? 'mixed' : $g->first()['kind']])->values();
        $summary = fn (array $x) => ['payoff_date' => $x['payoff_date'], 'months' => collect($x['rows'])->where('kind', 'projected')->count(),
            'interest' => $sum(collect($x['rows'])->where('kind', 'projected'), 'interest')];
        $base = $summary($s);
        $with = null;
        if (Dec::cmp($extra, '0') > 0 && $s['amortizing']) {
            $with = $summary(\App\Services\DebtSchedule::build($l, $extra, $from)) + ['extra_monthly' => Dec::round($extra, 2)];
            $with['interest_saved'] = Dec::round(Dec::sub($base['interest'], $with['interest']), 2);
            $with['months_saved'] = $base['months'] - $with['months'];
        }
        $next = $proj->first();
        $balance = Dec::round(Dec::abs(Dec::norm($l->current_balance)), 2);
        foreach (\App\Services\DebtInterest::forms1098($l, $ctx) as $y => $b) {
            $before = $rows->last(fn ($row) => $row['due'] < "{$y}-01-01");
            $end = $rows->last(fn ($row) => $row['due'] <= "{$y}-12-31");
            $covered = \App\Services\DebtSchedule::covers($s, $y, $l);
            $out['forms_1098'][] = ['year' => $y, 'interest' => isset($b['box1']) ? Dec::round(Dec::norm((string) $b['box1']), 2) : null,
                'schedule_interest' => $covered ? Dec::round(\App\Services\DebtSchedule::interestIn($s, $y), 2) : null,
                'opening_principal' => isset($b['box2']) ? Dec::round(Dec::norm((string) $b['box2']), 2) : null, 'schedule_opening' => $before['balance'] ?? null,
                'year_end_balance' => isset($b['year_end_balance']) ? Dec::round(Dec::norm((string) $b['year_end_balance']), 2) : null,
                'schedule_year_end' => $covered ? ($end['balance'] ?? null) : null, 'points' => $b['box6'] ?? null, 'property_tax' => $b['box10_real_estate_taxes'] ?? null];
        }
        $out['schedule'] = [
            'amortizing' => $s['amortizing'], 'note' => $s['note'], 'balance' => $balance, 'as_of' => $s['as_of'], 'rate' => $s['rate'],
            'payment' => $s['payment'], 'payment_source' => $s['payment_source'], 'escrow' => $s['escrow'],
            'total_payment' => $s['payment'] !== null ? Dec::round(Dec::add($s['payment'], $s['escrow']), 2) : null,
            'next' => $next, 'opening_balance' => $s['opening_balance'], 'history_from' => $hist->first()['due'] ?? null,
            'interest_to_date' => $sum($hist, 'interest'), 'principal_to_date' => $sum($hist, 'principal'),
            'paid_down' => Dec::cmp($s['opening_balance'], '0') > 0 ? Dec::round(Dec::div(Dec::sub($s['opening_balance'], $balance), $s['opening_balance']), 4) : null,
            'remaining' => $base + ['payments' => $sum($proj, 'payment')], 'with_extra' => $with, 'years' => $years, 'rows' => $rows->values(),
        ];

        return $this->ok($out);
    }

    public function debtCompare(Request $r, JobService $jobs): JsonResponse
    {
        $d = $this->validated($r, ['liability_ids' => ['required', 'array', 'min:1', 'max:20'], 'extra_monthly' => ['nullable', 'numeric', 'min:0'],
            'custom_order' => ['nullable', 'array'], 'investment_return' => ['nullable', 'numeric'], 'marginal_tax_rate' => ['nullable', 'numeric'], 'refinance' => ['nullable', 'array']]);

        return $this->accepted($jobs->enqueue($this->ctx(), 'debt.compare', $d, 'liability', null, null)->present());
    }

    public function amortize(Request $r, JobService $jobs, string $liability): JsonResponse
    {
        $l = $this->ctx()->constrain(DB::table('liabilities'), 'debt', 'read')->where('id', $liability)->first();
        if (! $l || $l->current_balance === null || $l->interest_rate === null) {
            throw new ApiError('validation_failed', 'The debt needs a balance and rate.');
        }

        return $this->accepted($jobs->enqueue($this->ctx(), 'debt.amortize', ['liability_id' => $l->id, 'extra_monthly' => (string) $r->input('extra_monthly', '0'),
            'statement' => $r->input('statement')], 'liability', $l->id, $l->scope_id)->present());
    }
}

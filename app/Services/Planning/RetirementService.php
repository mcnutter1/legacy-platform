<?php

namespace App\Services\Planning;

use App\Jobs\JobService;
use App\Resources\ResourceService;
use App\Services\NetWorthService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Retirement dashboard and guided setup on top of plans, scenarios and plan runs. */
final class RetirementService
{
    public function __construct(private readonly AccessContext $ctx) {}

    public function dashboard(?string $scenarioId): array
    {
        $b = new PlanInputBuilder($this->ctx);
        $scenarios = $this->ctx->constrain(DB::table('plan_scenarios'), 'planning', 'read')->whereNull('archived_at')
            ->orderByDesc('is_baseline')->orderByDesc('updated_at')->get(['id', 'name', 'is_baseline', 'plan_id', 'updated_at']);
        $sc = $scenarioId ? $scenarios->firstWhere('id', $scenarioId) : $scenarios->first();
        if ($scenarioId && ! $sc) {
            throw ApiError::notFound();
        }
        $household = $this->household();
        $participants = $sc ? (json_decode((string) DB::table('plans')->where('id', $sc->plan_id)->value('participant_person_ids'), true) ?: [])
            : array_column(array_filter($household, fn ($p) => $p['age'] === null || $p['age'] >= 18), 'id');
        $common = [
            'today' => now()->toDateString(),
            'household' => $household,
            'spending' => $this->ctx->canAny('ledger') ? $b->spendingBaseline(12) : null,
            'accounts' => $this->accounts($participants),
            'scenarios' => $scenarios->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'is_baseline' => (bool) $s->is_baseline])->values(),
        ];
        if (! $sc) {
            return $common + ['setup_needed' => true, 'plan' => null, 'scenario' => null, 'people' => [], 'runs' => []];
        }
        $row = DB::table('plan_scenarios')->find($sc->id);
        $plan = DB::table('plans')->find($row->plan_id);
        $overrides = collect(json_decode((string) $row->people, true) ?: [])->keyBy('id');
        $participants = json_decode((string) $plan->participant_person_ids, true) ?: [];
        $people = [];
        $changed = [$row->updated_at, $plan->updated_at];
        foreach ($participants as $pid) {
            $p = collect($household)->firstWhere('id', $pid);
            if (! $p) {
                continue;
            }
            $o = (array) ($overrides[$pid] ?? []);
            $by = $p['birth_date'] ? (int) substr($p['birth_date'], 0, 4) : null;
            $retireAge = (int) ($o['retire_age'] ?? (isset($o['retire_year'], $by) ? $o['retire_year'] - $by : 65));
            [$salary, $bonus] = $b->pay($pid);
            $salary = (float) ($o['salary'] ?? $salary);
            $prof = $this->ctx->constrain(DB::table('ss_profiles'), 'planning', 'read')->where('person_id', $pid)->whereNull('archived_at')->orderByDesc('updated_at')->first();
            $prof && $changed[] = $prof->updated_at;
            $person = DB::table('persons')->find($pid);
            $ss = $by ? $b->socialSecurity($person, $by + $retireAge, $salary) : null;
            $people[] = $p + [
                'retire_age' => $retireAge, 'retire_year' => $by ? $by + $retireAge : null,
                'death_age' => (int) ($o['death_age'] ?? $p['life_expectancy_age'] ?? 92), 'ss_claim_age' => (float) ($o['ss_claim_age'] ?? 67),
                'ss_pia_override' => $o['ss_pia'] ?? null, 'no_social_security' => (bool) ($o['no_social_security'] ?? false), 'pension' => $o['pension'] ?? null,
                'salary' => $salary, 'bonus' => (float) ($o['bonus'] ?? $bonus),
                'ss_profile' => $prof ? ['id' => $prof->id, 'edit_version' => (int) $prof->edit_version, 'earnings' => json_decode((string) $prof->earnings, true) ?: (object) [],
                    'statement_pia' => $prof->statement_pia, 'statement_date' => $prof->statement_date, 'future_earnings' => $prof->future_earnings, 'source' => $prof->source] : null,
                'social_security' => $ss,
            ];
        }
        $runs = DB::table('plan_runs')->where('scenario_id', $sc->id)->orderByDesc('created_at')->get(['id', 'kind', 'status', 'created_at', 'summary', 'years', 'issues', 'paths', 'engine_version']);
        $latest = [];
        foreach (['deterministic', 'montecarlo', 'stress'] as $k) {
            $done = $runs->first(fn ($r) => $r->kind === $k && $r->status === 'completed');
            $pending = $runs->first(fn ($r) => $r->kind === $k && in_array($r->status, ['pending', 'running'], true));
            $latest[$k] = $done ? ['id' => $done->id, 'created_at' => $done->created_at, 'summary' => json_decode((string) $done->summary, true),
                'years' => $k === 'stress' ? null : json_decode((string) $done->years, true), 'issues' => json_decode((string) $done->issues, true) ?: [],
                'paths' => $done->paths, 'engine_version' => $done->engine_version, 'stale' => $done->created_at < max($changed)] : null;
            $latest[$k.'_pending'] = $pending ? ['id' => $pending->id, 'created_at' => $pending->created_at] : null;
        }

        return $common + [
            'setup_needed' => false,
            'plan' => ['id' => $plan->id, 'name' => $plan->name, 'kind' => $plan->kind, 'start_year' => (int) $plan->start_year, 'horizon_year' => (int) $plan->horizon_year,
                'participant_person_ids' => $participants, 'edit_version' => (int) $plan->edit_version, 'scope_id' => $plan->scope_id],
            'scenario' => ['id' => $row->id, 'name' => $row->name, 'is_baseline' => (bool) $row->is_baseline, 'edit_version' => (int) $row->edit_version,
                'assumptions' => json_decode((string) $row->assumptions, true) ?: (object) [], 'events' => json_decode((string) $row->events, true) ?: [],
                'strategy' => json_decode((string) $row->strategy, true) ?: (object) [], 'people' => json_decode((string) $row->people, true) ?: [], 'updated_at' => $row->updated_at],
            'people' => $people,
            'runs' => $latest,
        ];
    }

    /** Guided setup: birth dates, Social Security records, plan, baseline scenario; then queue a projection and Monte Carlo run. */
    public function setup(array $in): array
    {
        $rs = new ResourceService($this->ctx);
        $participants = array_values(array_unique($in['participants']));
        $persons = $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereIn('id', $participants)->whereNull('archived_at')->get()->keyBy('id');
        if ($persons->count() !== count($participants)) {
            throw ApiError::notFound('Person not found.');
        }
        $people = collect($in['people'] ?? [])->keyBy('id');
        $result = DB::transaction(function () use ($in, $rs, $participants, $persons, $people) {
            $peopleOut = [];
            foreach ($participants as $pid) {
                $p = (array) ($people[$pid] ?? []);
                $person = $persons[$pid];
                if (! empty($p['birth_date']) && $p['birth_date'] !== $person->birth_date) {
                    $rs->update('persons', $pid, ['birth_date' => $p['birth_date']], (int) ($p['edit_version'] ?? 0));
                }
                $ss = (array) ($p['ss'] ?? []);
                if ($ss) {
                    $data = ['earnings' => array_map('floatval', (array) ($ss['earnings'] ?? [])), 'statement_pia' => $ss['statement_pia'] ?? null,
                        'statement_date' => $ss['statement_date'] ?? null, 'future_earnings' => $ss['future_earnings'] ?? null, 'source' => $ss['source'] ?? 'manual'];
                    if (! empty($ss['profile_id'])) {
                        $rs->update('ss_profiles', $ss['profile_id'], $data, (int) ($ss['profile_version'] ?? 0));
                    } else {
                        $rs->create('ss_profiles', $data + ['person_id' => $pid, 'scope_id' => $person->scope_id]);
                    }
                }
                $peopleOut[] = array_filter([
                    'id' => $pid, 'retire_age' => (int) $p['retire_age'], 'death_age' => (int) $p['death_age'], 'ss_claim_age' => (float) $p['ss_claim_age'],
                    'ss_pia' => isset($p['ss_pia']) && $p['ss_pia'] !== '' && $p['ss_pia'] !== null ? (float) $p['ss_pia'] : null,
                    'no_social_security' => ! empty($p['no_social_security']) ? true : null,
                    'salary' => isset($p['salary']) && $p['salary'] !== '' && $p['salary'] !== null ? (float) $p['salary'] : null,
                    'pension' => ! empty($p['pension']['annual']) ? array_map('floatval', array_intersect_key((array) $p['pension'], array_flip(['annual', 'start_age', 'cola', 'survivor_pct']))) : null,
                ], fn ($v) => $v !== null);
            }
            $lifeEnd = max(array_map(function ($o) use ($persons) {
                $bd = $persons[$o['id']]->birth_date ?? null;
                $bd = $bd ?: null;

                return $bd ? (int) substr($bd, 0, 4) + $o['death_age'] : (int) now()->year + 40;
            }, $peopleOut));
            $start = (int) now()->year + (now()->month >= 10 ? 1 : 0);
            $planData = ['participant_person_ids' => $participants, 'kind' => count($participants) > 1 ? 'joint' : 'individual', 'horizon_year' => min($start + 79, max($start + 1, $lifeEnd))];
            if (! empty($in['plan_id'])) {
                $plan = $rs->update('plans', $in['plan_id'], $planData, (int) ($in['plan_version'] ?? 0));
            } else {
                $plan = $rs->create('plans', $planData + ['name' => 'Retirement plan', 'start_year' => $start, 'status' => 'draft',
                    'scope_id' => $in['scope_id'] ?? $persons[$participants[0]]->scope_id]);
            }
            $scData = ['assumptions' => (array) ($in['assumptions'] ?? []), 'events' => array_values($in['events'] ?? []), 'strategy' => (array) ($in['strategy'] ?? []), 'people' => $peopleOut];
            if (! empty($in['scenario_id'])) {
                $sc = $rs->update('plan_scenarios', $in['scenario_id'], $scData, (int) ($in['scenario_version'] ?? 0));
            } else {
                $sc = $rs->create('plan_scenarios', $scData + ['plan_id' => $plan->id, 'name' => 'Baseline', 'is_baseline' => true, 'status' => 'draft', 'scope_id' => $plan->scope_id]);
            }

            return ['plan_id' => $plan->id, 'scenario_id' => $sc->id];
        });
        $runs = [];
        if ($in['run'] ?? true) {
            $sc = DB::table('plan_scenarios')->find($result['scenario_id']);
            foreach (['deterministic', 'montecarlo'] as $k) {
                $runs[$k] = $this->enqueueRun($sc, $k);
            }
        }

        return $result + ['runs' => $runs];
    }

    /** Queue a plan run; combined plans need recorded consent from every participant who has a login. */
    public function enqueueRun(object $sc, string $kind, ?int $paths = null, ?int $seed = null): array
    {
        $plan = DB::table('plans')->find($sc->plan_id);
        $participants = json_decode((string) $plan->participant_person_ids, true) ?: [];
        if (count($participants) > 1 && $plan->kind !== 'individual') {
            $linked = DB::table('memberships')->where('workspace_id', $this->ctx->workspace->id)->whereIn('person_id', $participants)->where('status', 'active')->pluck('id');
            foreach ($linked as $mid) {
                if ($mid !== $this->ctx->membership->id && ! DB::table('consents')->where('membership_id', $mid)->where('kind', 'combined_planning')->whereNull('revoked_at')->exists()) {
                    throw new ApiError('consent_required', 'Every participant with a login must consent to combined planning (Settings → Consents).', 403);
                }
            }
        }
        $runId = (string) Str::ulid();
        DB::table('plan_runs')->insert(['id' => $runId, 'workspace_id' => $sc->workspace_id, 'scope_id' => $sc->scope_id, 'scenario_id' => $sc->id, 'kind' => $kind,
            'status' => 'pending', 'created_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $type = ['deterministic' => 'plan.project', 'montecarlo' => 'plan.montecarlo', 'stress' => 'plan.stress'][$kind];
        $job = app(JobService::class)->enqueue($this->ctx, $type, array_filter(['scenario_id' => $sc->id, 'run_id' => $runId, 'paths' => $paths, 'seed' => $seed], fn ($v) => $v !== null),
            'plan_run', $runId, $sc->scope_id);
        DB::table('plan_runs')->where('id', $runId)->update(['job_id' => $job->id]);
        Audit::log('plan.run_queued', 'plan_run', $runId, ['kind' => $kind], scopeId: $sc->scope_id);

        return ['run_id' => $runId, 'job' => $job->present()];
    }

    /** Household members with ages and W-2 Social Security wages on file (for the earnings record). */
    private function household(): array
    {
        $w2 = [];
        if ($this->ctx->canAny('tax')) {
            $docs = $this->ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->whereIn('form', ['W-2', 'W-2c'])->where('status', 'approved')->whereNull('archived_at')
                ->get(['id', 'person_id', 'tax_year', 'boxes', 'supersedes_id']);
            $superseded = $docs->pluck('supersedes_id')->filter()->all();
            foreach ($docs->reject(fn ($d) => in_array($d->id, $superseded, true)) as $d) {
                $bx = json_decode((string) $d->boxes, true) ?: [];
                $v = (float) ($bx['box3'] ?? $bx['box5'] ?? 0);
                if ($d->person_id && $v > 0) {
                    $w2[$d->person_id][(int) $d->tax_year] = round(($w2[$d->person_id][(int) $d->tax_year] ?? 0) + $v, 2);
                }
            }
        }
        $pay = new PayProfile($this->ctx);

        return $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->whereNull('death_date')->orderBy('birth_date')->get()
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name, 'birth_date' => $p->birth_date, 'edit_version' => (int) $p->edit_version,
                'age' => $p->birth_date ? \Illuminate\Support\Carbon::parse($p->birth_date)->age : null, 'life_expectancy_age' => $p->life_expectancy_age,
                'scope_id' => $p->scope_id, 'w2_earnings' => (object) ($w2[$p->id] ?? []), 'pay' => $pay->for($p->id)])
            ->values()->all();
    }

    /** Investable accounts the projection uses (participants' or jointly held) with balances and the default contribution. */
    private function accounts(array $participants): array
    {
        if (! $this->ctx->canAny('ledger')) {
            return [];
        }
        $b = new PlanInputBuilder($this->ctx);
        $nw = app(NetWorthService::class);
        $out = [];
        $used = [];
        foreach ($this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('status', 'open')->where('visibility', 'visible')->where('is_liability', false)
            ->whereNotIn('kind', ['credit_card', 'loan', 'mortgage', 'heloc'])->where(fn ($q) => $q->whereIn('owner_person_id', $participants)->orWhereNull('owner_person_id'))
            ->orderBy('name')->get() as $a) {
            [$val] = $nw->accountValue($a->id, now()->toDateString());
            $default = 0.0;
            $match = 0.0;
            if ($a->owner_person_id && in_array($a->kind, ['401k', '403b', '457b', 'roth_401k'], true)) {
                $key = $a->owner_person_id.($a->kind === 'roth_401k' ? ':roth' : ':pretax');
                if (! isset($used[$key])) {
                    $used[$key] = true;
                    $d = $b->payrollDeferrals($a->owner_person_id);
                    $default = $d[$a->kind === 'roth_401k' ? 'roth' : 'pretax'];
                    $match = $a->kind === 'roth_401k' ? 0.0 : $d['match'];
                }
            }
            $out[] = ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'bucket' => PlanInputBuilder::bucketFor($a), 'owner_person_id' => $a->owner_person_id,
                'balance' => $val !== null ? round((float) $val, 2) : null, 'payroll_contribution' => $default, 'payroll_match' => $match];
        }

        return $out;
    }
}

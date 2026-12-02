<?php

namespace App\Services;

use App\Services\Planning\PayProfile;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Employment summaries: each job with its role history, pay, W-2s, benefits, employer-provided insurance and equity.
 * Each section is read under its own domain, so a member without tax or insurance access just sees less.
 */
final class EmploymentService
{
    private const INSURANCE_BENEFITS = ['term_life', 'group_life', 'whole_life', 'universal_life', 'disability', 'health', 'long_term_care'];

    public function __construct(private readonly AccessContext $ctx) {}

    public function overview(): array
    {
        if (! $this->ctx->canAny('compensation')) {
            throw ApiError::forbidden();
        }
        $emps = $this->employments()->get();
        $people = $this->people($emps->pluck('person_id')->all());
        $grants = $this->grants();
        $rows = $emps->map(fn ($e) => $this->summary($e, $people, $grants))->sortBy([['upcoming', 'desc'], ['current', 'desc'], ['start_on', 'desc']])->values()->all();
        $unlinked = $grants->filter(fn ($g) => ! $g['employment_id'])->values()->all();

        return ['employments' => $rows, 'unlinked_grants' => $unlinked,
            'totals' => ['current' => count(array_filter($rows, fn ($r) => $r['current'])), 'base_salary' => Dec::round(array_reduce(array_filter($rows, fn ($r) => $r['current']), fn ($c, $r) => Dec::add($c, $r['base_salary'] ?? '0'), '0'), 2),
                'ytd_gross' => Dec::round(array_reduce($rows, fn ($c, $r) => Dec::add($c, $r['pay']['ytd_gross'] ?? '0'), '0'), 2),
                'equity_vested' => Dec::round(array_reduce($rows, fn ($c, $r) => Dec::add($c, $r['equity']['vested_value']), '0'), 2),
                'equity_unvested' => Dec::round(array_reduce($rows, fn ($c, $r) => Dec::add($c, $r['equity']['unvested_value']), '0'), 2),
                'equity_contingent' => Dec::round(array_reduce($rows, fn ($c, $r) => Dec::add($c, $r['equity']['contingent_value']), '0'), 2)]];
    }

    public function detail(string $id): array
    {
        if (! $this->ctx->canAny('compensation')) {
            throw ApiError::notFound();
        }
        $e = $this->employments()->where('id', $id)->first() ?? throw ApiError::notFound();
        $people = $this->people([$e->person_id]);
        $grants = $this->grants();
        $out = $this->summary($e, $people, $grants);
        $out['roles'] = $this->roles($e->id)->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'level' => $r->level, 'department' => $r->department, 'effective_on' => $r->effective_on,
            'end_on' => $r->end_on, 'base_salary' => $r->base_salary !== null ? Dec::norm($r->base_salary) : null, 'bonus_target_pct' => $r->bonus_target_pct, 'change_reason' => $r->change_reason])->values()->all();
        $snaps = $this->paychecks($e->id);
        $out['pay_by_year'] = $snaps->groupBy(fn ($s) => substr((string) $s->pay_date, 0, 4))->map(function ($ys, $y) {
            $cur = fn ($s, $k) => (string) ((json_decode((string) $s->current, true) ?: [])[$k] ?? '0');

            return ['year' => (int) $y, 'paychecks' => $ys->count(), 'gross' => Dec::round($ys->reduce(fn ($c, $s) => Dec::add($c, Dec::norm($s->gross ?? '0')), '0'), 2),
                'net' => Dec::round($ys->reduce(fn ($c, $s) => Dec::add($c, Dec::norm($s->net ?? '0')), '0'), 2),
                'bonus' => Dec::round($ys->reduce(fn ($c, $s) => Dec::add($c, Dec::norm($cur($s, 'bonus'))), '0'), 2),
                'equity' => Dec::round($ys->reduce(fn ($c, $s) => Dec::add($c, Dec::norm($cur($s, 'rsu_income'))), '0'), 2)];
        })->sortByDesc('year')->values()->all();
        $out['w2s'] = $this->w2s($e, $out['pay_by_year']);
        $out['benefits'] = DB::table('employment_benefits')->where('employment_id', $e->id)->whereNull('archived_at')->orderBy('kind')->get()
            ->map(fn ($b) => ['id' => $b->id, 'kind' => $b->kind, 'name' => $b->name, 'provider' => $b->provider, 'coverage_level' => $b->coverage_level, 'employee_cost' => $b->employee_cost,
                'employer_cost' => $b->employer_cost, 'cost_frequency' => $b->cost_frequency, 'amount' => $b->amount, 'amount_text' => $b->amount_text])->values()->all();
        $out['policies'] = $this->policies($e);
        $out['grants'] = $grants->where('employment_id', $e->id)->values()->all();
        $companies = array_values(array_unique(array_merge([$e->employer_name], array_column($out['grants'], 'company'))));
        $out['exit_models'] = collect($companies)->map(fn ($c) => EquityService::exitModel($this->ctx, $c))->filter()->map(fn ($m) => [
            'id' => $m->id, 'company_name' => $m->company_name, 'invested_capital' => $m->invested_capital, 'entry_share_price' => $m->entry_share_price, 'net_debt' => $m->net_debt,
            'arr' => $m->arr, 'arr_as_of' => $m->arr_as_of, 'arr_plan' => json_decode((string) $m->arr_plan, true) ?: [], 'revenue_multiple' => $m->revenue_multiple,
            'ebitda' => $m->ebitda, 'ebitda_multiple' => $m->ebitda_multiple,
            'company_value' => $m->company_value, 'performance_hurdle_moic' => $m->performance_hurdle_moic, 'below_hurdle_vesting' => $m->below_hurdle_vesting,
            'expected_exit_on' => $m->expected_exit_on, 'notes' => \App\Support\Confidential::open($m->notes), 'edit_version' => $m->edit_version,
            'value' => EquityService::exitValue($m), 'share_price' => EquityService::exitPrice($m)])->values()->all();
        $out['pay_profile'] = $out['current'] ? (new PayProfile($this->ctx))->for($e->person_id) : null;
        $out['delete_impact'] = self::deleteImpact($this->ctx, $e->id);

        return $out;
    }

    /** Employer name and end date for policies linked to a job, read only when the caller can see compensation. */
    public static function links(AccessContext $ctx, array $employmentIds): array
    {
        $ids = array_values(array_unique(array_filter($employmentIds)));
        if (! $ids || ! $ctx->canAny('compensation')) {
            return [];
        }

        return $ctx->constrain(DB::table('employments'), 'compensation', 'read')->whereIn('id', $ids)->get(['id', 'employer_name', 'end_on', 'person_id'])
            ->mapWithKeys(fn ($e) => [$e->id => ['employer' => $e->employer_name, 'end_on' => $e->end_on, 'person_id' => $e->person_id]])->all();
    }

    /** Deleting a job archives what only makes sense under it and unlinks records that stand on their own. */
    private const CASCADE = ['employment_roles' => 'role or salary change', 'payroll_snapshots' => 'paycheck', 'employment_benefits' => 'benefit', 'equity_grants' => 'equity grant'];

    private const UNLINK = ['tax_documents' => 'W-2 or tax form', 'insurance_policies' => 'insurance policy'];

    /**
     * What deleting a job touches. Only records the caller can read are listed; `blocked` says some attached record
     * (possibly one they can't see) isn't writable by them, without saying which.
     *
     * @return array{items: list<array{table: string, label: string, action: 'delete'|'unlink', count: int}>, blocked: bool}
     */
    public static function deleteImpact(AccessContext $ctx, string $employmentId): array
    {
        $items = [];
        $blocked = false;
        $tables = [...array_map(fn ($l) => [$l, 'delete'], self::CASCADE), ...array_map(fn ($l) => [$l, 'unlink'], self::UNLINK), 'document_links' => ['linked document', 'unlink']];
        foreach ($tables as $table => [$label, $action]) {
            $def = \App\Resources\Registry::get($table);
            $q = fn () => ($table === 'document_links' ? DB::table($table)->where('subject_type', 'employment')->where('subject_id', $employmentId) : DB::table($table)->where('employment_id', $employmentId))
                ->where('workspace_id', $ctx->workspace->id)->whereNull('archived_at');
            $count = fn (string $action) => $ctx->canAny($def['domain']) ? $ctx->constrain($q(), $def['domain'], $action, $def['year'] ?? null)->count() : 0;
            $total = $q()->count();
            if ($total === 0) {
                continue;
            }
            $blocked = $blocked || $count('write') < $total;
            if (($readable = $count('read')) > 0) {
                $items[] = ['table' => $table, 'label' => $label, 'action' => $action, 'count' => $readable];
            }
        }

        return ['items' => $items, 'blocked' => $blocked];
    }

    /** Runs inside the employment's archive transaction; refuses outright if any dependent record isn't writable by the caller. */
    public static function archiveDependents(AccessContext $ctx, object $employment): void
    {
        $impact = self::deleteImpact($ctx, $employment->id);
        if ($impact['blocked']) {
            throw new ApiError('dependents_not_writable', 'This job has linked records you don’t have permission to change; ask someone with access to delete it.', 403);
        }
        $stamp = ['updated_at' => now(), 'updated_by' => $ctx->user->id, 'edit_version' => DB::raw('edit_version + 1')];
        foreach (array_keys(self::CASCADE) as $table) {
            DB::table($table)->where('workspace_id', $ctx->workspace->id)->where('employment_id', $employment->id)->whereNull('archived_at')->update(['archived_at' => now()] + $stamp);
        }
        foreach (array_keys(self::UNLINK) as $table) {
            DB::table($table)->where('workspace_id', $ctx->workspace->id)->where('employment_id', $employment->id)->whereNull('archived_at')->update(['employment_id' => null] + $stamp);
        }
        DB::table('document_links')->where('workspace_id', $ctx->workspace->id)->where('subject_type', 'employment')->where('subject_id', $employment->id)->whereNull('archived_at')
            ->update(['archived_at' => now()] + $stamp);
        if ($impact['items']) {
            \App\Support\Audit::log('employments.dependents_archived', 'employments', $employment->id,
                array_column(array_map(fn ($i) => ['k' => "{$i['table']}.{$i['action']}", 'v' => $i['count']], $impact['items']), 'v', 'k'), scopeId: $employment->scope_id);
        }
    }

    private function employments()
    {
        return $this->ctx->constrain(DB::table('employments'), 'compensation', 'read')->whereNull('archived_at');
    }

    private function people(array $ids): array
    {
        return $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereIn('id', $ids ?: ['-'])->pluck('display_name', 'id')->all();
    }

    private function roles(string $employmentId): Collection
    {
        return DB::table('employment_roles')->where('employment_id', $employmentId)->whereNull('archived_at')->orderByDesc('effective_on')->get();
    }

    private function paychecks(string $employmentId): Collection
    {
        return $this->ctx->constrain(DB::table('payroll_snapshots'), 'compensation', 'read')->where('employment_id', $employmentId)->where('status', 'approved')
            ->whereNull('archived_at')->orderByDesc('pay_date')->get();
    }

    private function summary(object $e, array $people, Collection $grants): array
    {
        $today = now()->toDateString();
        $role = $this->roles($e->id)->first(fn ($r) => $r->effective_on <= $today);
        $base = $role?->base_salary ?? $e->base_salary;
        $snaps = $this->paychecks($e->id);
        $year = now()->format('Y');
        $thisYear = $snaps->filter(fn ($s) => str_starts_with((string) $s->pay_date, $year));
        $latest = $thisYear->first();
        $ytd = $latest ? (json_decode((string) $latest->ytd, true) ?: []) : [];
        $sum = fn (Collection $xs, string $k) => Dec::round($xs->reduce(fn ($c, $s) => Dec::add($c, Dec::norm($s->{$k} ?? '0')), '0'), 2);
        $mine = $grants->where('employment_id', $e->id);
        $start = $e->start_on ? strtotime((string) $e->start_on) : null;
        $end = $e->end_on ? min(time(), strtotime((string) $e->end_on)) : time();

        return ['id' => $e->id, 'person_id' => $e->person_id, 'person' => $people[$e->person_id] ?? null, 'employer_name' => $e->employer_name, 'kind' => $e->kind,
            'title' => $role?->title ?? $e->title, 'level' => $role?->level, 'start_on' => $e->start_on, 'end_on' => $e->end_on,
            'current' => (! $e->end_on || $e->end_on >= $today) && (! $e->start_on || $e->start_on <= $today), 'upcoming' => $e->start_on && $e->start_on > $today,
            'tenure_years' => $start && $start <= time() ? round(($end - $start) / (365.25 * 86400), 1) : null,
            'base_salary' => $base !== null ? Dec::norm($base) : null, 'bonus_target_pct' => $role?->bonus_target_pct ?? $e->bonus_target_pct, 'pay_frequency' => $e->pay_frequency,
            'work_state' => $e->work_state, 'retirement_deferral_pct' => $e->retirement_deferral_pct, 'employer_match_pct' => $e->employer_match_pct, 'edit_version' => $e->edit_version,
            'pay' => ['last_pay_date' => $snaps->first()?->pay_date, 'paychecks_this_year' => $thisYear->count(),
                'ytd_gross' => isset($ytd['gross']) && is_numeric($ytd['gross']) ? Dec::round(Dec::norm((string) $ytd['gross']), 2) : $sum($thisYear, 'gross'),
                'ytd_net' => isset($ytd['net']) && is_numeric($ytd['net']) ? Dec::round(Dec::norm((string) $ytd['net']), 2) : $sum($thisYear, 'net'),
                'last_net' => $snaps->first()?->net !== null ? Dec::norm($snaps->first()->net) : null],
            'equity' => ['grants' => $mine->count(), 'vested_value' => Dec::round($mine->reduce(fn ($c, $g) => Dec::add($c, $g['vested_value'] ?? '0'), '0'), 2),
                'unvested_value' => Dec::round($mine->reduce(fn ($c, $g) => Dec::add($c, $g['unvested_value'] ?? '0'), '0'), 2),
                'contingent_value' => Dec::round($mine->reduce(fn ($c, $g) => Dec::add($c, $g['contingent_value'] ?? '0'), '0'), 2),
                'next_vest' => $mine->pluck('next_vest')->filter()->sortBy('date')->first()],
            'benefit_count' => DB::table('employment_benefits')->where('employment_id', $e->id)->whereNull('archived_at')->count(),
            'policy_count' => $this->ctx->canAny('insurance') ? $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->where('employment_id', $e->id)->whereNull('archived_at')->count() : null];
    }

    /** Grants with vested/unvested units and value at the best available price (spread for options). */
    private function grants(): Collection
    {
        $today = now()->toDateString();

        return $this->ctx->constrain(DB::table('equity_grants'), 'compensation', 'read')->whereNull('archived_at')->orderByDesc('grant_date')->get()->map(function ($g) use ($today) {
            $tr = DB::table('equity_tranches')->where('grant_id', $g->id)->whereNull('archived_at')->orderBy('vest_date')->get();
            [$price, $source] = EquityService::sharePrice($this->ctx, $g);
            $v = EquityService::grantValue($g, $tr, $price, $today, EquityService::performanceShare(EquityService::exitModel($this->ctx, $g->company_name)));
            $isOption = in_array($g->grant_type, ['iso', 'nso', 'sar'], true);
            // Exercised options and settled shares are held in an account now, so they no longer count here.
            $held = Dec::sub($v['vested_units'], $isOption ? $v['exercised_units'] : $v['settled_units']);
            $live = in_array($g->status, ['active', 'fully_vested'], true);

            return ['id' => $g->id, 'employment_id' => $g->employment_id, 'person_id' => $g->person_id, 'company' => $g->company_name, 'symbol' => $g->symbol, 'type' => $g->grant_type,
                'status' => $g->status, 'grant_date' => $g->grant_date, 'expiration_date' => $g->expiration_date, 'units' => Dec::norm($g->units, 10), 'strike_price' => $g->strike_price,
                'participation_threshold' => EquityService::isProfitsInterest($g->grant_type) ? $g->participation_threshold : null,
                'vested_units' => $v['vested_units'], 'unvested_units' => $v['unvested_units'], 'contingent_units' => $v['contingent_units'], 'exercised_units' => $v['exercised_units'],
                'settled_units' => $v['settled_units'], 'held_units' => Dec::cmp($held, '0') < 0 ? '0' : $held, 'price' => $price, 'price_source' => $source,
                'vested_value' => $live ? $v['vested_value'] : null, 'unvested_value' => $g->status === 'active' ? $v['unvested_value'] : null,
                'contingent_value' => $g->status === 'active' ? $v['contingent_value'] : null, 'vested_exercise_cost' => $v['vested_exercise_cost'],
                'next_vest' => $v['next_vest'], 'tranches' => $v['tranches']];
        });
    }

    /** W-2s linked to this job, plus same-person W-2s whose payer looks like this employer (offered for linking). */
    private function w2s(object $e, array $payByYear): array
    {
        if (! $this->ctx->canAny('tax')) {
            return ['visible' => false, 'linked' => [], 'suggested' => []];
        }
        $docs = $this->ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->whereNull('archived_at')->whereIn('form', ['W-2', 'W-2c'])
            ->where(fn ($q) => $q->where('employment_id', $e->id)->orWhere(fn ($q) => $q->whereNull('employment_id')->where('person_id', $e->person_id)))->orderByDesc('tax_year')->get();
        $gross = collect($payByYear)->keyBy('year');
        $word = strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', (string) $e->employer_name));
        $first = explode(' ', trim($word))[0] ?? '';
        $row = function ($d) use ($gross) {
            $b = json_decode((string) $d->boxes, true) ?: [];
            $num = fn ($k) => isset($b[$k]) && is_numeric($b[$k]) ? Dec::norm((string) $b[$k]) : null;
            $paid = $gross[(int) $d->tax_year]['gross'] ?? null;

            return ['id' => $d->id, 'tax_year' => (int) $d->tax_year, 'form' => $d->form, 'payer' => $d->payer, 'status' => $d->status, 'corrected' => (bool) $d->corrected,
                'edit_version' => $d->edit_version, 'wages' => $num('box1'), 'federal_withheld' => $num('box2'), 'ss_wages' => $num('box3'), 'medicare_wages' => $num('box5'),
                'state_wages' => $num('box16'), 'state_withheld' => $num('box17'), 'box12' => (array) ($b['box12'] ?? []), 'paycheck_gross' => $paid,
                'difference' => $paid !== null && $num('box5') !== null ? Dec::sub($num('box5'), $paid) : null];
        };

        return ['visible' => true, 'linked' => $docs->where('employment_id', $e->id)->map($row)->values()->all(),
            'suggested' => $docs->whereNull('employment_id')->filter(fn ($d) => $first !== '' && str_contains(strtolower((string) $d->payer), $first))->map($row)->values()->all()];
    }

    private function policies(object $e): array
    {
        if (! $this->ctx->canAny('insurance')) {
            return [];
        }

        return $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->where('employment_id', $e->id)->whereNull('archived_at')->orderBy('kind')->get()
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'carrier' => $p->carrier, 'status' => $p->status, 'face_amount' => $p->face_amount,
                'premium' => $p->premium, 'premium_frequency' => $p->premium_frequency, 'term_end' => $p->term_end, 'edit_version' => $p->edit_version,
                'ends_with_job' => in_array($p->kind, self::INSURANCE_BENEFITS, true)])->values()->all();
    }
}

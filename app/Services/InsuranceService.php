<?php

namespace App\Services;

use App\Resources\Taxonomy;
use App\Services\RealEstate\HomeContents;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/** Coverage analysis, gap/duplicate/dependency flags, loss summaries and quote comparison. Never binds or sends. */
final class InsuranceService
{
    public const LIFE_KINDS = ['term_life', 'whole_life', 'universal_life', 'variable_life', 'permanent_life', 'group_life'];

    private const VALUABLES = ['jewelry', 'art', 'collectible', 'wine', 'handbag'];

    /** Typical HO-3 theft limit for unscheduled jewelry and watches when the policy doesn't record one. */
    private const JEWELRY_SUBLIMIT = '1500';

    public const CASH_VALUE_KINDS = ['whole_life', 'universal_life', 'variable_life', 'permanent_life'];

    /**
     * Net surrender value of a cash-value policy on a date: the newest of its recorded values, the linked account's balance
     * (e.g. synced from Monarch) or the figures on the policy itself.
     */
    public function cashValue(AccessContext $ctx, object $p, string $asOf): ?array
    {
        $found = [];
        $row = DB::table('policy_values')->where('policy_id', $p->id)->whereNull('archived_at')->where('as_of', '<=', $asOf)->orderByDesc('as_of')->first();
        if ($row) {
            $found[] = ['value' => $row->surrender_value !== null ? Dec::norm($row->surrender_value) : Dec::sub(Dec::norm($row->cash_value), Dec::norm($row->loan_balance ?? '0')),
                'cash_value' => Dec::norm($row->cash_value), 'as_of' => substr((string) $row->as_of, 0, 10), 'source' => 'recorded',
                'method' => $row->surrender_value !== null ? 'surrender value on file' : 'cash value less loan on file'];
        }
        if ($p->account_id && $ctx->canAny('ledger')) {
            $acct = $ctx->constrain(DB::table('accounts'), 'ledger', 'read')->where('id', $p->account_id)->whereNull('archived_at')->first(['id', 'name']);
            [$v, , $d] = $acct ? app(NetWorthService::class)->accountValue($acct->id, $asOf) : [null, null, null];
            if ($v !== null) {
                $found[] = ['value' => Dec::norm($v), 'cash_value' => Dec::norm($v), 'as_of' => $d ? substr((string) $d, 0, 10) : null, 'source' => 'account', 'method' => "linked account ({$acct->name})"];
            }
        }
        if ($p->cash_value !== null && (! $p->cash_value_as_of || $p->cash_value_as_of <= $asOf)) {
            $found[] = ['value' => Dec::sub(Dec::sub(Dec::norm($p->cash_value), Dec::norm($p->loan_balance ?? '0')), Dec::norm($p->surrender_charge ?? '0')),
                'cash_value' => Dec::norm($p->cash_value), 'as_of' => $p->cash_value_as_of, 'source' => 'policy', 'method' => 'net surrender value'];
        }
        usort($found, fn ($a, $b) => strcmp((string) $b['as_of'], (string) $a['as_of']));
        if (! $found) {
            return null;
        }
        $best = $found[0];
        $best['value'] = Dec::cmp($best['value'], '0') > 0 ? $best['value'] : '0';

        return $best;
    }

    /** Accounts that report a policy's cash value; net worth counts them under the policy, not as accounts. */
    public static function linkedAccounts(AccessContext $ctx): array
    {
        return $ctx->canAny('insurance') ? $ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('status', 'active')
            ->whereIn('kind', self::CASH_VALUE_KINDS)->whereNotNull('account_id')->pluck('account_id')->all() : [];
    }

    public function analysis(AccessContext $ctx): array
    {
        $policies = $ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('status', 'active')->get();
        $cov = DB::table('policy_coverages')->whereIn('policy_id', $policies->pluck('id'))->whereNull('archived_at')->get();
        $flags = [];
        $today = now()->toDateString();
        foreach ($policies as $p) {
            if ($p->term_end && $p->term_end < $today) {
                $flags[] = ['severity' => 'high', 'code' => 'lapsed', 'policy_id' => $p->id, 'message' => "{$p->name} term ended {$p->term_end}."];
            } elseif ($p->term_end && $p->term_end <= now()->addDays(45)->toDateString()) {
                $flags[] = ['severity' => 'normal', 'code' => 'renewal', 'policy_id' => $p->id, 'message' => "{$p->name} renews {$p->term_end}."];
            }
        }
        // Umbrella underlying minimums.
        foreach ($policies->where('kind', 'umbrella') as $u) {
            foreach (['auto' => 'required_underlying_auto', 'homeowners' => 'required_underlying_home'] as $kind => $field) {
                if ($u->{$field} === null) {
                    continue;
                }
                $under = $policies->where('kind', $kind);
                $liab = $cov->whereIn('policy_id', $under->pluck('id'))->filter(fn ($c) => str_contains(strtolower($c->coverage), 'liab'))->max(fn ($c) => (float) $c->limit_amount);
                if (! $under->count() || ($liab ?? 0) < (float) $u->{$field}) {
                    $flags[] = ['severity' => 'high', 'code' => 'umbrella_underlying', 'policy_id' => $u->id,
                        'message' => "{$u->name} requires {$kind} liability of at least $".number_format((float) $u->{$field}).'; recorded underlying limit is $'.number_format((float) ($liab ?? 0)).'.'];
                }
            }
        }
        // Uncovered assets / properties.
        if ($ctx->canAny('real_estate')) {
            foreach ($ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->where('status', 'owned')->get() as $prop) {
                $has = $cov->where('subject_type', 'property')->where('subject_id', $prop->id)->count();
                if (! $has) {
                    $flags[] = ['severity' => 'high', 'code' => 'uncovered_property', 'subject_id' => $prop->id, 'message' => "{$prop->name} has no recorded property coverage."];
                }
                if (in_array($prop->kind, ['rental_str', 'rental_ltr'], true) && ! $policies->contains(fn ($p) => in_array($p->kind, ['business_owners', 'general_liability', 'umbrella'], true))
                    && ! $cov->contains(fn ($c) => str_contains(strtolower($c->coverage), 'umbrella'))) {
                    $flags[] = ['severity' => 'normal', 'code' => 'rental_liability', 'subject_id' => $prop->id, 'message' => "{$prop->name} is a rental; confirm landlord/short-term rental liability coverage."];
                }
            }
        }
        if ($ctx->canAny('assets')) {
            foreach ($ctx->constrain(DB::table('assets'), 'assets', 'read')->whereNull('archived_at')->where('status', 'owned')->whereIn('kind', ['jewelry', 'art', 'collectible', 'wine', 'handbag', 'vehicle', 'boat', 'trailer', 'aircraft'])->get() as $a) {
                if (! $cov->where('subject_type', 'asset')->where('subject_id', $a->id)->count()) {
                    $flags[] = ['severity' => 'normal', 'code' => 'unscheduled_asset', 'subject_id' => $a->id, 'message' => "{$a->name} is not scheduled on any policy."];
                }
                // Vehicles, boats and trailers are insured at stated/actual cash value; appraisals matter for scheduled valuables.
                if (! in_array($a->kind, ['jewelry', 'art', 'collectible', 'wine', 'handbag', 'aircraft'], true)) {
                    continue;
                }
                $val = DB::table('valuations')->where('subject_type', 'asset')->where('subject_id', $a->id)->whereIn('purpose', ['insurance', 'replacement'])->where('status', 'accepted')->max('as_of');
                if (! $val || $val < now()->subYears(3)->toDateString()) {
                    $flags[] = ['severity' => 'normal', 'code' => 'stale_appraisal', 'subject_id' => $a->id, 'message' => "{$a->name} has no replacement appraisal in the last three years."];
                }
            }
        }
        // Duplicate coverage (same subject + coverage across policies).
        // Different policy kinds insure different perils (a flood policy and a homeowners policy on one house are not an overlap).
        $kindOf = $policies->pluck('kind', 'id');
        foreach ($cov->whereNotNull('subject_id')->where('line_kind', 'coverage')->groupBy(fn ($c) => ($kindOf[$c->policy_id] ?? '').'|'.$c->subject_type.'|'.$c->subject_id.'|'.strtolower($c->coverage)) as $group) {
            if ($group->pluck('policy_id')->unique()->count() > 1) {
                $flags[] = ['severity' => 'info', 'code' => 'overlap', 'message' => 'Overlapping '.$group->first()->coverage.' coverage on the same item across policies; totals are not additive.'];
            }
        }
        $life = $policies->whereIn('kind', self::LIFE_KINDS);
        $premiums = $policies->sum(fn ($p) => (float) ($p->premium ?? 0) * (['annual' => 1, 'semiannual' => 2, 'quarterly' => 4, 'monthly' => 12, 'single' => 0][$p->premium_frequency] ?? 1));

        return ['policies' => $policies->count(), 'annual_premiums' => Dec::norm(round($premiums, 2)), 'life_death_benefit' => Dec::norm($life->sum(fn ($p) => (float) ($p->face_amount ?? 0))),
            'net_surrender_value' => Dec::round($policies->whereIn('kind', self::CASH_VALUE_KINDS)->reduce(fn ($c, $p) => Dec::add($c, $this->cashValue($ctx, $p, now()->toDateString())['value'] ?? '0'), '0'), 2),
            'flags' => $flags, 'note' => 'Overlapping limits are never summed into an unconditional total.'];
    }

    /** Policy cards: each policy with its coverage lines (grouped by insured item), insured people and premium history. */
    public function schedule(AccessContext $ctx, ?string $only = null): array
    {
        $policies = $ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->when($only, fn ($q) => $q->where('id', $only))->orderBy('kind')->orderBy('name')->get();
        if ($only && $policies->isEmpty()) {
            throw ApiError::notFound();
        }
        $ids = $policies->pluck('id');
        $cov = DB::table('policy_coverages')->whereIn('policy_id', $ids)->whereNull('archived_at')->orderBy('created_at')->get()->groupBy('policy_id');
        $hist = DB::table('policy_premiums')->whereIn('policy_id', $ids)->whereNull('archived_at')->orderBy('period_year')->get()->groupBy('policy_id');
        $labels = $this->subjectLabels($ctx, $cov->flatten(1), $policies);
        $jobs = EmploymentService::links($ctx, $policies->pluck('employment_id')->all());
        $docs = $this->policyDocs($ctx, $policies);
        $claims = DB::table('insurance_claims')->whereIn('policy_id', $ids)->whereNull('archived_at')->where('status', 'open')->selectRaw('policy_id, count(*) as n')->groupBy('policy_id')->pluck('n', 'policy_id');

        return $policies->map(function ($p) use ($cov, $hist, $labels, $jobs, $docs, $claims, $ctx, $only) {
            $insured = json_decode((string) $p->insured, true) ?: [];
            $job = $p->employment_id ? ($jobs[$p->employment_id] ?? null) : null;

            return [
                'id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'carrier' => $p->carrier, 'policy_number_last4' => $p->policy_number_last4, 'status' => $p->status,
                'term_start' => $p->term_start, 'term_end' => $p->term_end, 'extended_term_end' => $p->extended_term_end, 'premium' => $p->premium, 'premium_frequency' => $p->premium_frequency,
                'face_amount' => $p->face_amount, 'cash_value' => $p->cash_value, 'deductible' => $p->deductible, 'employer_sponsored' => (bool) $p->employer_sponsored || (bool) $p->employment_id, 'notes' => \App\Support\Confidential::open($p->notes),
                'employment_id' => $p->employment_id, 'employer' => $job['employer'] ?? null, 'employment_end_on' => $job['end_on'] ?? null,
                'edit_version' => $p->edit_version, 'scope_id' => $p->scope_id, 'agent' => $p->agent,
                'loan_balance' => $p->loan_balance, 'cash_value_as_of' => $p->cash_value_as_of, 'carrier_rating' => $p->carrier_rating,
                'document' => $docs[$p->id]['doc'] ?? null, 'document_count' => $docs[$p->id]['count'] ?? 0, 'open_claims' => (int) ($claims[$p->id] ?? 0),
                'account_id' => $p->account_id, 'cash' => in_array($p->kind, self::CASH_VALUE_KINDS, true) ? $this->cashValue($ctx, $p, now()->toDateString()) : null,
                'cash_history' => $only && in_array($p->kind, self::CASH_VALUE_KINDS, true) ? $this->cashHistory($ctx, $p) : null,
                'terms' => $only && in_array($p->kind, self::CASH_VALUE_KINDS, true) ? $this->terms($ctx, $p) : null,
                'insured' => array_values(array_map(fn ($i) => ['person_id' => $i['person_id'] ?? null, 'name' => $labels['person|'.($i['person_id'] ?? '')] ?? ($i['name'] ?? null)], array_filter($insured, 'is_array'))),
                'coverages' => ($cov[$p->id] ?? collect())->map(fn ($c) => ['id' => $c->id, 'coverage' => $c->coverage, 'line_kind' => $c->line_kind, 'limit_amount' => $c->limit_amount,
                    'limit_text' => $c->limit_text, 'deductible' => $c->deductible, 'premium' => $c->premium, 'valuation_basis' => $c->valuation_basis,
                    'subject_type' => $c->subject_type, 'subject_id' => $c->subject_id, 'placeholder' => $this->isPlaceholder($c),
                    'subject_name' => $c->subject_id ? ($labels[$c->subject_type.'|'.$c->subject_id] ?? 'Restricted item') : null])->values(),
                'premiums' => ($hist[$p->id] ?? collect())->map(fn ($h) => ['year' => (int) $h->period_year, 'amount' => $h->amount])->values(),
            ];
        })->values()->all();
    }

    /**
     * What the cash value projection (resources/js/lib/cashValue.ts) starts from: the latest account value and the policy's
     * crediting, charge and rider terms. Null when the policy isn't a cash-value kind.
     */
    public function terms(AccessContext $ctx, object $p): ?array
    {
        if (! in_array($p->kind, self::CASH_VALUE_KINDS, true)) {
            return null;
        }
        $cash = $this->cashValue($ctx, $p, now()->toDateString());
        $insured = collect(json_decode((string) $p->insured, true) ?: [])->pluck('person_id')->filter()->first();
        $born = $insured ? $ctx->constrain(DB::table('persons'), 'household', 'read')->where('id', $insured)->value('birth_date') : null;
        // A recorded surrender value implies the charge; otherwise the policy's own figure.
        $charge = $cash && $cash['source'] === 'recorded' && Dec::cmp($cash['cash_value'], $cash['value']) > 0
            ? Dec::sub(Dec::sub($cash['cash_value'], $cash['value']), Dec::norm($p->loan_balance ?? '0')) : ($p->surrender_charge !== null ? Dec::norm($p->surrender_charge) : null);
        $n = fn ($v) => $v === null ? null : (float) $v;

        return [
            'account_value' => $cash ? (float) $cash['cash_value'] : null, 'as_of' => $cash['as_of'] ?? null, 'issue_date' => $p->term_start, 'face' => $n($p->face_amount),
            'premium' => $n($p->premium), 'premium_frequency' => $p->premium_frequency, 'loan_balance' => $n($p->loan_balance) ?? 0.0, 'cost_basis' => $n($p->cost_basis),
            'surrender_charge' => $charge !== null ? max(0.0, (float) $charge) : null, 'surrender_charge_ends' => $p->surrender_charge_ends,
            'credited_rate' => $n($p->credited_rate), 'guaranteed_rate' => $n($p->guaranteed_rate), 'premium_load_pct' => $n($p->premium_load_pct),
            'monthly_policy_fee' => $n($p->monthly_policy_fee), 'monthly_coi' => $n($p->monthly_coi), 'coi_growth' => $n($p->coi_growth),
            'rop_anniversaries' => array_values(array_map('intval', json_decode((string) $p->rop_anniversaries, true) ?: [])),
            'lapse_protection_to_age' => $p->lapse_protection_to_age !== null ? (int) $p->lapse_protection_to_age : null,
            'insured_id' => $insured, 'insured_birth_date' => $born,
        ];
    }

    private const PLACEHOLDER = 'Covered item';

    /** Dated cash values from the policy's own records and its linked account's balance history. */
    private function cashHistory(AccessContext $ctx, object $p): array
    {
        $pts = [];
        foreach (DB::table('policy_values')->where('policy_id', $p->id)->whereNull('archived_at')->orderBy('as_of')->get() as $r) {
            $pts[] = ['date' => substr((string) $r->as_of, 0, 10), 'cash_value' => Dec::norm($r->cash_value), 'surrender_value' => $r->surrender_value !== null ? Dec::norm($r->surrender_value) : null, 'source' => 'recorded'];
        }
        if ($p->account_id && $ctx->canAny('ledger') && $ctx->constrain(DB::table('accounts'), 'ledger', 'read')->where('id', $p->account_id)->exists()) {
            foreach (DB::table('balance_snapshots')->where('account_id', $p->account_id)->whereNull('archived_at')->where('as_of', '>=', now()->subYears(5)->toDateString())->orderBy('as_of')->get(['as_of', 'balance']) as $s) {
                $pts[] = ['date' => substr((string) $s->as_of, 0, 10), 'cash_value' => Dec::norm($s->balance), 'surrender_value' => null, 'source' => 'account'];
            }
        }
        usort($pts, fn ($a, $b) => strcmp($a['date'], $b['date']));

        return $pts;
    }

    /** Per policy: its main document for the card preview (the policy's own, else the latest linked) and how many are attached. */
    private function policyDocs(AccessContext $ctx, $policies): array
    {
        if (! $ctx->canAny('vault') || $policies->isEmpty()) {
            return [];
        }
        $links = $ctx->constrain(DB::table('document_links'), 'vault')->whereNull('archived_at')->where('subject_type', 'policy')->whereIn('subject_id', $policies->pluck('id'))
            ->orderByDesc('created_at')->get(['subject_id', 'document_id'])->groupBy('subject_id');
        $byPolicy = [];
        foreach ($policies as $p) {
            $byPolicy[$p->id] = array_values(array_unique(array_filter([$p->document_id, ...($links[$p->id] ?? collect())->pluck('document_id')->all()])));
        }
        $all = array_merge(...array_values($byPolicy) ?: [[]]);
        $docs = $ctx->constrain(DB::table('documents'), 'vault')->whereNull('archived_at')->whereIn('id', $all)->get(['id', 'title', 'doc_type', 'status', 'created_at', 'current_version_id'])->keyBy('id');
        $mimes = DB::table('document_versions')->whereIn('id', $docs->pluck('current_version_id')->filter())->pluck('detected_mime', 'document_id');
        $out = [];
        foreach ($byPolicy as $pid => $dids) {
            $visible = array_values(array_filter($dids, fn ($d) => isset($docs[$d])));
            $d = $visible ? $docs[$visible[0]] : null;
            $out[$pid] = ['count' => count($visible), 'doc' => $d ? ['id' => $d->id, 'title' => $d->title, 'doc_type' => $d->doc_type, 'status' => $d->status, 'created_at' => $d->created_at,
                'mime' => $mimes[$d->id] ?? null, 'role' => null] : null];
        }

        return $out;
    }

    /** Policies with coverage lines on one property, asset or business. */
    public function coverageFor(AccessContext $ctx, string $type, string $id): array
    {
        $subject = $this->subject($ctx, $type, $id);
        if (! $ctx->canAny('insurance')) {
            return ['visible' => false, 'policies' => [], 'expected' => null];
        }
        $policies = $ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->get()->keyBy('id');
        $lines = DB::table('policy_coverages')->whereIn('policy_id', $policies->keys())->where('subject_type', $type)->where('subject_id', $id)->whereNull('archived_at')
            ->orderBy('created_at')->get()->groupBy('policy_id');
        $out = [];
        foreach ($lines as $pid => $ls) {
            $p = $policies[$pid];
            $out[] = ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'carrier' => $p->carrier, 'status' => $p->status, 'term_end' => $p->term_end,
                'premium' => $p->premium, 'premium_frequency' => $p->premium_frequency, 'edit_version' => $p->edit_version,
                'lines' => $ls->reject(fn ($c) => $this->isPlaceholder($c))->map(fn ($c) => ['id' => $c->id, 'coverage' => $c->coverage, 'line_kind' => $c->line_kind,
                    'limit_amount' => $c->limit_amount, 'limit_text' => $c->limit_text, 'deductible' => $c->deductible, 'premium' => $c->premium, 'valuation_basis' => $c->valuation_basis])->values()];
        }
        usort($out, fn ($a, $b) => [$a['status'] !== 'active', $a['kind'], $a['name']] <=> [$b['status'] !== 'active', $b['kind'], $b['name']]);
        foreach ($out as &$o) {
            $o += ['via' => null, 'warnings' => self::inForce($policies[$o['id']])];
        }
        unset($o);
        if ($type === 'asset') {
            $out = [...$out, ...$this->throughHome($ctx, $id, $policies, array_column($out, 'id'))];
        }
        $expected = match (true) {
            $type === 'property' && in_array($subject->kind, ['rental_ltr', 'rental_str'], true) => 'a homeowners or landlord (dwelling) policy',
            $type === 'property' => 'a homeowners policy',
            $type === 'entity' => 'a business owner\'s, general liability or professional liability policy',
            in_array($subject->kind, ['vehicle', 'trailer'], true) => 'an auto policy',
            $subject->kind === 'boat' => 'a boat policy',
            in_array($subject->kind, ['jewelry', 'art', 'collectible', 'wine', 'handbag'], true) => 'a valuable-articles policy or scheduled personal property',
            default => null,
        };

        return ['visible' => true, 'policies' => $out, 'expected' => $expected];
    }

    /** Put an item on a policy: assign chosen coverage lines to it, or record it as covered when no line is chosen. */
    public function link(AccessContext $ctx, string $policyId, string $type, string $id, array $coverageIds): array
    {
        $this->subject($ctx, $type, $id);
        $p = $ctx->constrain(DB::table('insurance_policies'), 'insurance', 'write')->whereNull('archived_at')->where('id', $policyId)->first() ?? throw ApiError::notFound();
        $svc = new \App\Resources\ResourceService($ctx);
        DB::transaction(function () use ($p, $type, $id, $coverageIds, $svc) {
            $chosen = DB::table('policy_coverages')->where('policy_id', $p->id)->whereNull('archived_at')->whereIn('id', $coverageIds)->get();
            if ($chosen->count() !== count(array_unique($coverageIds))) {
                throw new ApiError('validation_failed', 'Choose coverage lines from this policy.', 422, ['coverage_ids' => ['Not on this policy.']]);
            }
            foreach ($chosen as $c) {
                $svc->update('policy_coverages', $c->id, ['subject_type' => $type, 'subject_id' => $id], (int) $c->edit_version);
            }
            $has = DB::table('policy_coverages')->where('policy_id', $p->id)->where('subject_type', $type)->where('subject_id', $id)->whereNull('archived_at')->exists();
            if (! $has) {
                $svc->create('policy_coverages', ['scope_id' => $p->scope_id, 'policy_id' => $p->id, 'coverage' => self::PLACEHOLDER, 'line_kind' => 'coverage',
                    'subject_type' => $type, 'subject_id' => $id]);
            }
        });

        return $this->coverageFor($ctx, $type, $id);
    }

    /** Take an item off a policy; its coverage lines stay on the policy as whole-policy lines. */
    public function unlink(AccessContext $ctx, string $policyId, string $type, string $id): array
    {
        $this->subject($ctx, $type, $id);
        $p = $ctx->constrain(DB::table('insurance_policies'), 'insurance', 'write')->whereNull('archived_at')->where('id', $policyId)->first() ?? throw ApiError::notFound();
        $svc = new \App\Resources\ResourceService($ctx);
        DB::transaction(function () use ($p, $type, $id, $svc) {
            foreach (DB::table('policy_coverages')->where('policy_id', $p->id)->where('subject_type', $type)->where('subject_id', $id)->whereNull('archived_at')->get() as $c) {
                $this->isPlaceholder($c)
                    ? $svc->archive('policy_coverages', $c->id, (int) $c->edit_version)
                    : $svc->update('policy_coverages', $c->id, ['subject_type' => null, 'subject_id' => null], (int) $c->edit_version);
            }
        });

        return $this->coverageFor($ctx, $type, $id);
    }

    private function isPlaceholder(object $c): bool
    {
        return $c->coverage === self::PLACEHOLDER && $c->limit_amount === null && $c->limit_text === null && $c->deductible === null && $c->premium === null;
    }

    /** Why a policy might not be paying out today. */
    private static function inForce(object $p): array
    {
        $today = now()->toDateString();

        return array_values(array_filter([
            $p->status !== 'active' ? ['level' => 'warning', 'text' => 'This policy is '.str_replace('_', ' ', (string) $p->status).', not in force.'] : null,
            $p->status === 'active' && $p->term_end && $p->term_end < $today ? ['level' => 'warning', 'text' => 'The term ended '.date('M j, Y', strtotime((string) $p->term_end)).'; confirm it renewed.'] : null,
            $p->term_start && $p->term_start > $today ? ['level' => 'info', 'text' => 'Coverage starts '.date('M j, Y', strtotime((string) $p->term_start)).'.'] : null,
        ]));
    }

    /**
     * Belongings kept at a home are covered by its homeowners policy as personal property (Coverage C) without being named
     * on it. List those policies with the lines that apply and what might leave the item short: limits, the jewelry theft
     * sub-limit, not being scheduled, or depreciated-value settlement.
     */
    private function throughHome(AccessContext $ctx, string $id, \Illuminate\Support\Collection $policies, array $direct): array
    {
        $a = DB::table('assets')->where('id', $id)->first(['id', 'kind', 'stored_at_property_id']);
        if (! $a?->stored_at_property_id || ! in_array($a->kind, Taxonomy::PERSONAL_PROPERTY_ASSETS, true)) {
            return [];
        }
        $propId = $a->stored_at_property_id;
        $pids = DB::table('policy_coverages')->whereIn('policy_id', $policies->where('kind', 'homeowners')->keys())->where('subject_type', 'property')
            ->where('subject_id', $propId)->whereNull('archived_at')->pluck('policy_id')->unique()->diff($direct)->values();
        if ($pids->isEmpty()) {
            return [];
        }
        $home = $ctx->canAny('real_estate') ? $ctx->constrain(DB::table('properties'), 'real_estate', 'read')->whereNull('archived_at')->where('id', $propId)->value('name') : null;
        $contents = (new HomeContents($ctx))->byProperty([$propId])[$propId] ?? ['total' => '0', 'items' => []];
        $me = collect($contents['items'])->firstWhere('id', $a->id) ?? ['value' => null, 'scheduled' => false];
        $money = fn (string $v) => '$'.number_format((float) $v);
        $where = $home ?? 'this home';
        $out = [];
        foreach ($pids as $pid) {
            $p = $policies[$pid];
            $lines = DB::table('policy_coverages')->where('policy_id', $pid)->whereNull('archived_at')
                ->where(fn ($q) => $q->whereNull('subject_id')->orWhere(fn ($q) => $q->where('subject_type', 'property')->where('subject_id', $propId)))
                ->orderBy('created_at')->get()->reject(fn ($c) => $this->isPlaceholder($c));
            $limit = fn (string $re, ?string $not = null) => $lines->filter(fn ($l) => $l->limit_amount !== null && preg_match($re.'i', $l->coverage) && (! $not || ! preg_match($not.'i', $l->coverage)))
                ->map(fn ($l) => Dec::norm((string) $l->limit_amount))->sort(fn ($x, $y) => Dec::cmp($y, $x))->first();
            $contentsLimit = $limit('/personal property|contents|coverage c\b/', '/replacement cost|scheduled|special/');
            $warnings = self::inForce($p);
            if ($contentsLimit === null) {
                $warnings[] = ['level' => 'warning', 'text' => 'No personal property (Coverage C) limit is recorded on this policy, so whether it is enough can’t be checked. Add it from the declarations page.'];
            } elseif (Dec::cmp($contents['total'], $contentsLimit) > 0) {
                $warnings[] = ['level' => 'warning', 'text' => "Belongings recorded at {$where} total {$money($contents['total'])}, more than the {$money($contentsLimit)} personal property limit."];
            }
            if ($a->kind === 'jewelry' && ! $me['scheduled']) {
                $sub = $limit('/jewel|watch|valuables|special limit/');
                $cap = $sub ?? self::JEWELRY_SUBLIMIT;
                $all = collect($contents['items'])->filter(fn ($i) => $i['kind'] === 'jewelry' && ! $i['scheduled'] && $i['value'] !== null)->reduce(fn ($c, $i) => Dec::add($c, $i['value']), '0');
                $short = ($me['value'] !== null && Dec::cmp($me['value'], $cap) > 0) || Dec::cmp($all, $cap) > 0;
                $warnings[] = ['level' => $short ? 'warning' : 'info', 'text' => "Theft of unscheduled jewelry and watches is capped at {$money($cap)} for all pieces together"
                    .($sub === null ? ' (the common HO-3 limit; none is recorded)' : '').'; unscheduled jewelry here totals '.$money($all).'. Schedule it to cover its full appraised value, including loss.'];
            } elseif (in_array($a->kind, self::VALUABLES, true) && ! $me['scheduled']) {
                $warnings[] = ['level' => 'warning', 'text' => 'Not scheduled: covered only as general contents, for the policy’s named perils and after the deductible. Loss or mysterious disappearance isn’t covered. Scheduling it covers its appraised value.'];
            }
            if (! $lines->contains(fn ($l) => preg_match('/personal property replacement|replacement cost.*(contents|personal)|contents replacement/i', $l->coverage))) {
                $warnings[] = ['level' => 'info', 'text' => 'No contents replacement-cost line is recorded; a claim may pay depreciated value.'];
            }
            $shown = $lines->filter(fn ($l) => $l->line_kind === 'deductible' || preg_match('/personal property|contents|coverage c\b|jewel|watch|valuables|special limit|deductible/i', $l->coverage));
            $out[] = ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'carrier' => $p->carrier, 'status' => $p->status, 'term_end' => $p->term_end,
                'premium' => $p->premium, 'premium_frequency' => $p->premium_frequency, 'edit_version' => $p->edit_version,
                'lines' => $shown->map(fn ($c) => ['id' => $c->id, 'coverage' => $c->coverage, 'line_kind' => $c->line_kind, 'limit_amount' => $c->limit_amount, 'limit_text' => $c->limit_text,
                    'deductible' => $c->deductible, 'premium' => $c->premium, 'valuation_basis' => $c->valuation_basis])->values(),
                'via' => ['type' => 'property', 'id' => $propId, 'name' => $home, 'item_value' => $me['value']], 'warnings' => $warnings];
        }

        return $out;
    }

    private function subject(AccessContext $ctx, string $type, string $id): object
    {
        [$table, $domain] = match ($type) {
            'property' => ['properties', 'real_estate'],
            'asset' => ['assets', 'assets'],
            'entity' => ['legal_entities', 'governance'],
            default => throw new ApiError('validation_failed', 'Only properties, assets and businesses can be linked here.', 422),
        };
        if (! $ctx->canAny($domain)) {
            throw ApiError::notFound();
        }

        return $ctx->constrain(DB::table($table), $domain, 'read')->whereNull('archived_at')->where('id', $id)->first(['id', 'name', 'kind']) ?? throw ApiError::notFound();
    }

    /** Names for insured items the caller may see; anything else stays unlabeled. */
    private function subjectLabels(AccessContext $ctx, \Illuminate\Support\Collection $cov, \Illuminate\Support\Collection $policies): array
    {
        $out = [];
        $personIds = $policies->flatMap(fn ($p) => array_column(array_filter(json_decode((string) $p->insured, true) ?: [], 'is_array'), 'person_id'))
            ->merge($cov->where('subject_type', 'person')->pluck('subject_id'))->filter()->unique();
        foreach ([['property', 'properties', 'real_estate', 'name', $cov->where('subject_type', 'property')->pluck('subject_id')],
            ['asset', 'assets', 'assets', 'name', $cov->where('subject_type', 'asset')->pluck('subject_id')],
            ['person', 'persons', 'household', 'display_name', $personIds],
            ['entity', 'legal_entities', 'governance', 'name', $cov->where('subject_type', 'entity')->pluck('subject_id')]] as [$type, $table, $domain, $col, $want]) {
            if ($want->isEmpty() || ! $ctx->canAny($domain)) {
                continue;
            }
            foreach ($ctx->constrain(DB::table($table), $domain, 'read')->whereIn('id', $want->unique()->values())->get(['id', $col]) as $r) {
                $out[$type.'|'.$r->id] = $r->{$col};
            }
        }

        return $out;
    }

    /** Estimated recovery for a loss: deductible, sublimit, then excess from umbrella above the attachment point. */
    public function lossSummary(AccessContext $ctx, array $data): array
    {
        $loss = (float) Dec::norm($data['loss_amount'] ?? '0');
        $coverage = $ctx->constrain(DB::table('policy_coverages'), 'insurance', 'read')->where('id', $data['coverage_id'] ?? '')->first();
        if (! $coverage) {
            throw ApiError::notFound('Coverage not found.');
        }
        $policy = DB::table('insurance_policies')->find($coverage->policy_id);
        $unknown = [];
        $deductible = (float) ($coverage->deductible ?? $policy->deductible ?? 0);
        if ($coverage->deductible === null && $policy->deductible === null) {
            $unknown[] = 'deductible';
        }
        $limit = $coverage->sublimit !== null ? (float) $coverage->sublimit : ($coverage->limit_amount !== null ? (float) $coverage->limit_amount : null);
        if ($limit === null) {
            $unknown[] = 'limit';
        }
        $afterDeductible = max(0, $loss - $deductible);
        $primary = $limit === null ? $afterDeductible : min($afterDeductible, $limit);
        $excess = 0.0;
        $isLiability = str_contains(strtolower($coverage->coverage), 'liab');
        if ($isLiability && $limit !== null && $afterDeductible > $limit) {
            $umbrella = $ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->where('kind', 'umbrella')->where('status', 'active')->first();
            if ($umbrella) {
                $uCov = DB::table('policy_coverages')->where('policy_id', $umbrella->id)->first();
                $attach = (float) ($uCov->attachment_point ?? $limit);
                $excess = min(max(0, $loss - max($attach, $limit + $deductible)), (float) ($uCov->limit_amount ?? $umbrella->face_amount ?? 0));
            }
        }
        $exclusions = json_decode((string) $coverage->exclusions, true) ?: [];

        return ['loss' => Dec::norm($loss), 'deductible' => Dec::norm($deductible), 'applicable_limit' => $limit === null ? null : Dec::norm($limit),
            'primary_recovery' => Dec::norm(round($primary, 2)), 'excess_recovery' => Dec::norm(round($excess, 2)),
            'uninsured' => Dec::norm(round(max(0, $loss - $primary - $excess), 2)), 'valuation_basis' => $coverage->valuation_basis,
            'exclusions_to_review' => $exclusions, 'unknown_terms' => $unknown,
            'note' => 'Estimate only; actual recovery depends on policy conditions, exclusions and adjuster determination.'];
    }

    public function compareQuotes(AccessContext $ctx, string $caseId): array
    {
        $case = $ctx->constrain(DB::table('insurance_shopping_cases'), 'insurance', 'read')->where('id', $caseId)->first();
        if (! $case) {
            throw ApiError::notFound();
        }
        $baseline = json_decode((string) $case->baseline, true) ?: [];
        $quotes = DB::table('insurance_quotes')->where('case_id', $case->id)->whereNull('archived_at')->orderBy('premium')->get();
        $keys = [];
        foreach ($quotes as $q) {
            $keys = array_unique(array_merge($keys, array_keys(json_decode((string) $q->limits, true) ?: []), array_keys(json_decode((string) $q->deductibles, true) ?: [])));
        }
        $rows = [];
        foreach ($quotes as $q) {
            $lim = json_decode((string) $q->limits, true) ?: [];
            $ded = json_decode((string) $q->deductibles, true) ?: [];
            $diffs = [];
            foreach (($baseline['limits'] ?? []) as $k => $v) {
                if (! isset($lim[$k])) {
                    $diffs[] = ['field' => "limit:{$k}", 'kind' => 'unknown', 'message' => "Quote does not state {$k}."];
                } elseif ((float) $lim[$k] < (float) $v) {
                    $diffs[] = ['field' => "limit:{$k}", 'kind' => 'lower', 'message' => "{$k} limit {$lim[$k]} is below the baseline {$v}."];
                }
            }
            foreach (($baseline['deductibles'] ?? []) as $k => $v) {
                if (isset($ded[$k]) && (float) $ded[$k] > (float) $v) {
                    $diffs[] = ['field' => "deductible:{$k}", 'kind' => 'higher', 'message' => "{$k} deductible {$ded[$k]} exceeds baseline {$v}."];
                }
            }
            $rows[] = ['quote_id' => $q->id, 'carrier' => $q->carrier, 'premium' => Dec::norm($q->premium), 'carrier_rating' => $q->carrier_rating,
                'limits' => $lim, 'deductibles' => $ded, 'endorsements' => json_decode((string) $q->endorsements, true) ?: [],
                'exclusions' => json_decode((string) $q->exclusions, true) ?: [], 'differences' => $diffs];
        }

        return ['case_id' => $case->id, 'baseline' => $baseline, 'normalized_fields' => array_values($keys), 'quotes' => $rows,
            'note' => 'Review differences and unknowns before choosing. Coverage is never bound from this comparison.'];
    }
}

<?php

namespace App\Services\Estate;

use App\Services\InsuranceService;
use App\Support\AccessContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Facts for the estate outlook, which projects the estate from Forecasting balances with no setup: who the heirs are,
 * life insurance and who owns it, which accounts and policies name beneficiaries, and which documents and roles exist.
 */
final class EstateOutlook
{
    private const RETIREMENT_BUCKETS = ['pretax', 'roth', 'hsa'];

    public function __construct(private readonly AccessContext $ctx) {}

    public function build(): array
    {
        $today = now()->toDateString();
        $people = $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->whereNull('death_date')->orderBy('birth_date')->get();
        $adults = $people->filter(fn ($p) => ! $p->birth_date || Carbon::parse($p->birth_date)->age >= 18)->pluck('id')->all();
        $rel = $this->ctx->constrain(DB::table('relationships'), 'household', 'read')->whereNull('archived_at')
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->get(['person_id', 'related_person_id', 'kind']);
        $children = [];
        foreach ($rel as $r) {
            if (in_array($r->kind, ['child', 'stepchild', 'parent', 'stepparent'], true)) {
                $pair = [$r->person_id, $r->related_person_id];
                $kid = collect($pair)->sortByDesc(fn ($id) => $people->firstWhere('id', $id)?->birth_date ?? '')->first();
                $other = $pair[0] === $kid ? $pair[1] : $pair[0];
                if (in_array($other, $adults, true) && $people->contains('id', $kid)) {
                    $children[$kid] = true;
                }
            }
        }
        foreach ($people as $p) {
            if (! in_array($p->id, $adults, true)) {
                $children[$p->id] = true;
            }
        }
        $spouses = $rel->whereIn('kind', ['spouse', 'domestic_partner'])->flatMap(fn ($r) => [$r->person_id, $r->related_person_id])->unique()->values()->all();
        $out = ['year' => (int) now()->year, 'exemption' => ['amount' => 15000000, 'year' => 2026, 'source' => 'IRC §2010(c) as amended by Pub. L. 119-21 (2025): $15M from 2026, indexed after'],
            'people' => $people->map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name, 'birth_date' => $p->birth_date,
                'role' => isset($children[$p->id]) ? 'child' : (in_array($p->id, $adults, true) ? 'adult' : 'other'), 'married' => in_array($p->id, $spouses, true)])->values()->all()];

        $designated = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('beneficiary_designations'), 'estate', 'read')->whereNull('archived_at')
            ->get(['subject_type', 'subject_id', 'tier', 'beneficiary_type', 'beneficiary_id']) : collect();
        $hasBen = fn (string $type, string $id) => $designated->where('subject_type', $type)->where('subject_id', $id)->isNotEmpty();
        $trusts = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('legal_entities'), 'governance', 'read')->whereNull('archived_at')->where('kind', 'trust')->get(['id', 'name']) : collect();
        $details = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('trust_details'), 'estate', 'read')->whereIn('entity_id', $trusts->pluck('id')->all() ?: ['-'])->whereNull('archived_at')->get()->keyBy('entity_id') : collect();
        $out['trusts'] = $trusts->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'type' => $details[$t->id]->trust_type ?? null,
            'revocable' => (bool) ($details[$t->id]->revocable ?? false), 'funding_status' => $details[$t->id]->funding_status ?? null])->values()->all();

        $out['policies'] = [];
        if ($this->ctx->canAny('insurance')) {
            $policies = $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')->where('status', 'active')
                ->whereIn('kind', InsuranceService::LIFE_KINDS)->get();
            $jobs = \App\Services\EmploymentService::links($this->ctx, $policies->pluck('employment_id')->all());
            foreach ($policies as $p) {
                $insured = collect(json_decode((string) $p->insured, true) ?: [])->pluck('person_id')->filter()->values()->all();
                // Employer coverage stops when the job does.
                $jobEnd = $p->employment_id ? ($jobs[$p->employment_id]['end_on'] ?? null) : null;
                $out['policies'][] = ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'face_amount' => $p->face_amount !== null ? (float) $p->face_amount : null,
                    'insured' => $insured, 'owner_type' => $p->owner_type, 'owner_id' => $p->owner_id, 'owner_is_trust' => $p->owner_type === 'entity' && $trusts->contains('id', $p->owner_id),
                    'term_end' => $jobEnd && (! $p->term_end || $jobEnd < $p->term_end) ? $jobEnd : $p->term_end, 'renewable_to' => $p->extended_term_end,
                    'employer_sponsored' => (bool) $p->employer_sponsored || (bool) $p->employment_id, 'employer' => $p->employment_id ? ($jobs[$p->employment_id]['employer'] ?? null) : null,
                    'has_beneficiary' => $hasBen('policy', $p->id)];
            }
        }
        $out['accounts'] = $this->ctx->canAny('ledger') ? $this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('status', 'open')
            ->where('visibility', 'visible')->where('is_liability', false)->get(['id', 'name', 'tax_bucket', 'owner_person_id'])
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'retirement' => in_array($a->tax_bucket, self::RETIREMENT_BUCKETS, true), 'owner' => $a->owner_person_id,
                'has_beneficiary' => $hasBen('account', $a->id)])->values()->all() : [];
        $inTrust = $this->ctx->constrain(DB::table('ownership_interests'), 'household', 'read')->whereNull('archived_at')->where('owner_type', 'entity')
            ->whereIn('owner_id', $trusts->pluck('id')->all() ?: ['-'])->get(['subject_type', 'subject_id']);
        $out['in_trust'] = $inTrust->map(fn ($o) => "{$o->subject_type}:{$o->subject_id}")->values()->all();

        $docs = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('estate_documents'), 'estate', 'read')->whereNull('archived_at')->whereIn('status', ['executed', 'draft'])
            ->get(['kind', 'person_id', 'status', 'review_due_on', 'executed_on']) : collect();
        $out['documents'] = $docs->map(fn ($d) => (array) $d)->values()->all();
        $out['roles'] = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('authority_roles'), 'estate', 'read')->whereNull('archived_at')
            ->get(['kind', 'subject_type', 'subject_id'])->map(fn ($r) => (array) $r)->values()->all() : [];
        $out['scenarios'] = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('estate_scenarios'), 'estate', 'read')->whereNull('archived_at')
            ->orderBy('created_at')->get(['id', 'name', 'death_order', 'assumed_year'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name,
                'death_order' => json_decode((string) $s->death_order, true) ?: [], 'assumed_year' => (int) $s->assumed_year])->values()->all() : [];
        $run = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('estate_runs'), 'estate', 'read')->where('status', 'completed')->orderByDesc('created_at')->first() : null;
        $out['latest_run'] = $run ? ['id' => $run->id, 'scenario_id' => $run->scenario_id, 'created_at' => (string) $run->created_at,
            'total_transfer_taxes' => json_decode((string) $run->summary, true)['total_transfer_taxes'] ?? null, 'unresolved' => count(json_decode((string) $run->unresolved, true) ?: [])] : null;

        return $out;
    }
}

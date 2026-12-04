<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Vault documents for any record: linked directly (document_links) or attached through a related record
 * (ID scans, estate documents, recorded deeds, ownership/valuation evidence, the insurance policy covering it).
 * Every source is read under its own domain, and the documents themselves under the vault domain.
 */
final class SubjectDocuments
{
    public const SUBJECTS = [
        'person' => ['persons', 'household'], 'entity' => ['legal_entities', 'governance'], 'property' => ['properties', 'real_estate'],
        'asset' => ['assets', 'assets'], 'account' => ['accounts', 'ledger'], 'policy' => ['insurance_policies', 'insurance'], 'employment' => ['employments', 'compensation'],
        'liability' => ['liabilities', 'debt'], 'improvement' => ['property_improvements', 'real_estate'], 'home_system' => ['home_systems', 'real_estate'],
        'claim' => ['insurance_claims', 'insurance'],
    ];

    public function __construct(private readonly AccessContext $ctx) {}

    public function list(string $type, string $id): array
    {
        [$table, $domain] = self::SUBJECTS[$type] ?? throw ApiError::notFound();
        if (! $this->ctx->constrain(DB::table($table), $domain)->where('id', $id)->whereNull('archived_at')->exists()) {
            throw ApiError::notFound();
        }
        if (! $this->ctx->canAny('vault')) {
            return [];
        }
        $docs = [];
        $add = function (iterable $rows, string $source) use (&$docs) {
            foreach ($rows as $r) {
                $docs[$r->document_id] ??= ['label' => $r->label ?? null, 'source' => $source, 'link' => null];
            }
        };
        foreach ($this->ctx->constrain(DB::table('document_links'), 'vault')->whereNull('archived_at')->where('subject_type', $type)->where('subject_id', $id)
            ->get(['id', 'edit_version', 'document_id', 'role']) as $l) {
            $docs[$l->document_id] = ['label' => $l->role, 'source' => 'linked', 'link' => ['id' => $l->id, 'version' => (int) $l->edit_version]];
        }
        $from = fn (string $t, string $d) => $this->ctx->canAny($d) ? $this->ctx->constrain(DB::table($t), $d)->whereNull('archived_at') : null;

        if ($type === 'person' && ($q = $from('person_documents', 'household'))) {
            $add($q->where('person_id', $id)->whereNotNull('document_id')->get(['document_id', DB::raw('coalesce(label, kind) as label')]), 'id');
        }
        if (in_array($type, ['person', 'entity'], true) && ($q = $from('estate_documents', 'estate'))) {
            $add($q->where($type === 'person' ? 'person_id' : 'entity_id', $id)->whereNotNull('document_id')->get(['document_id', 'title as label']), 'estate');
        }
        if ($type === 'property' && ($q = $from('property_improvements', 'real_estate'))) {
            $names = $q->where('property_id', $id)->pluck('description', 'id');
            $add($this->ctx->constrain(DB::table('document_links'), 'vault')->whereNull('archived_at')->where('subject_type', 'improvement')
                ->whereIn('subject_id', $names->keys())->get(['document_id', 'subject_id'])
                ->map(fn ($l) => (object) ['document_id' => $l->document_id, 'label' => $names[$l->subject_id]]), 'improvement');
        }
        if ($type === 'property' && ($q = $from('recorded_instruments', 'real_estate'))) {
            $add($q->where('property_id', $id)->whereNotNull('document_id')->get(['document_id', 'kind as label']), 'recorded');
        }
        if (in_array($type, ['property', 'home_system'], true) && ($q = $from('home_systems', 'real_estate'))) {
            $names = $type === 'property' ? $q->where('property_id', $id)->pluck('name', 'id') : $q->where('id', $id)->pluck('name', 'id');
            if ($type === 'property') {
                $add($this->ctx->constrain(DB::table('document_links'), 'vault')->whereNull('archived_at')->where('subject_type', 'home_system')
                    ->whereIn('subject_id', $names->keys())->get(['document_id', 'subject_id'])
                    ->map(fn ($l) => (object) ['document_id' => $l->document_id, 'label' => $names[$l->subject_id]]), 'home_system');
            }
            $add($this->ctx->constrain(DB::table('home_system_warranties'), 'real_estate')->whereIn('system_id', $names->keys())->whereNull('archived_at')->whereNotNull('document_id')->get(['document_id', 'provider', 'system_id'])
                ->map(fn ($w) => (object) ['document_id' => $w->document_id, 'label' => "Warranty — {$w->provider}"]), 'home_system');
            $add($this->ctx->constrain(DB::table('home_system_services'), 'real_estate')->whereIn('system_id', $names->keys())->whereNull('archived_at')->whereNotNull('document_id')->get(['document_id', 'summary', 'service_on'])
                ->map(fn ($s) => (object) ['document_id' => $s->document_id, 'label' => "Service {$s->service_on} — {$s->summary}"]), 'home_system');
        }
        if ($type === 'claim' && ($q = $from('claim_quotes', 'insurance'))) {
            $add($q->where('claim_id', $id)->whereNotNull('document_id')->get(['document_id', 'contractor'])
                ->map(fn ($x) => (object) ['document_id' => $x->document_id, 'label' => "Quote — {$x->contractor}"]), 'claim');
            $add($this->ctx->constrain(DB::table('claim_payments'), 'insurance')->whereNull('archived_at')->where('claim_id', $id)->whereNotNull('document_id')
                ->get(['document_id', 'paid_on'])->map(fn ($x) => (object) ['document_id' => $x->document_id, 'label' => 'Payment '.substr((string) $x->paid_on, 0, 10)]), 'claim');
        }
        if ($type === 'policy' && ($q = $from('insurance_policies', 'insurance'))) {
            $add($q->where('id', $id)->whereNotNull('document_id')->get(['document_id', DB::raw("'Policy document' as label")]), 'policy');
        }
        if (in_array($type, ['property', 'asset', 'account', 'policy'], true) && ($q = $from('ownership_interests', 'household'))) {
            $add($q->where('subject_type', $type)->where('subject_id', $id)->whereNotNull('evidence_document_id')->get(['evidence_document_id as document_id', DB::raw("'Ownership evidence' as label")]), 'ownership');
        }
        if (in_array($type, ['property', 'asset', 'account', 'entity'], true) && ($q = $from('valuations', 'assets'))) {
            $add($q->where('subject_type', $type)->where('subject_id', $id)->whereNotNull('evidence_document_id')->get(['evidence_document_id as document_id', DB::raw("'Valuation evidence' as label")]), 'valuation');
        }
        if (in_array($type, ['property', 'asset'], true) && ($q = $from('insurance_policies', 'insurance'))) {
            $covered = $this->ctx->constrain(DB::table('policy_coverages'), 'insurance')->whereNull('archived_at')
                ->whereIn('subject_type', $type === 'asset' ? ['asset', 'vehicle'] : ['property'])->where('subject_id', $id)->pluck('policy_id');
            $add($q->whereIn('id', $covered)->whereNotNull('document_id')->get(['document_id', 'name as label']), 'insurance');
        }
        if ($type === 'liability' && ($q = $from('recorded_instruments', 'real_estate'))) {
            $add($q->where('liability_id', $id)->whereNotNull('document_id')->get(['document_id', 'kind as label']), 'recorded');
        }
        if ($type === 'liability' && $this->ctx->canAny('tax')) {
            $add($this->ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->whereNull('archived_at')->where('form', '1098')->where('boxes->liability_id', $id)->whereNotNull('document_id')
                ->get(['document_id', 'tax_year'])->map(fn ($r) => (object) ['document_id' => $r->document_id, 'label' => "{$r->tax_year} Form 1098"]), 'tax');
        }
        if ($type === 'employment' && ($q = $from('insurance_policies', 'insurance'))) {
            $add($q->where('employment_id', $id)->whereNotNull('document_id')->get(['document_id', 'name as label']), 'insurance');
        }
        if ($type === 'employment' && $this->ctx->canAny('tax')) {
            $add($this->ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->whereNull('archived_at')->where('employment_id', $id)->whereNotNull('document_id')
                ->get(['document_id', 'tax_year', 'form'])->map(fn ($r) => (object) ['document_id' => $r->document_id, 'label' => "{$r->tax_year} {$r->form}"]), 'tax');
        }
        if (! $docs) {
            return [];
        }

        $mimes = DB::table('document_versions')->whereIn('id', DB::table('documents')->whereIn('id', array_keys($docs))->pluck('current_version_id')->filter())->pluck('detected_mime', 'document_id');

        return $this->ctx->constrain(DB::table('documents'), 'vault')->whereNull('archived_at')->whereIn('id', array_keys($docs))->orderByDesc('created_at')
            ->get(['id', 'title', 'doc_type', 'status', 'created_at'])
            ->map(fn ($d) => ['id' => $d->id, 'title' => $d->title, 'doc_type' => $d->doc_type, 'status' => $d->status, 'created_at' => $d->created_at, 'mime' => $mimes[$d->id] ?? null,
                'role' => $docs[$d->id]['label'], 'source' => $docs[$d->id]['source'], 'link' => $docs[$d->id]['link']])->values()->all();
    }
}

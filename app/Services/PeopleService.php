<?php

namespace App\Services;

use App\Services\Planning\PlanInputBuilder;
use App\Support\AccessContext;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * People and entities as family-office profiles: IDs and vital records with expirations, a readiness checklist, and
 * everything linked to each person or entity (jobs, accounts, insurance, estate roles, Social Security, college).
 * Each section is read under its own domain; profile fields with identity data come from the resource API (redacted).
 */
final class PeopleService
{
    /** Days before expiry to start renewing (State Dept suggests ~9 months for passports; trusted-traveler renewals open a year early). */
    public const RENEW_DAYS = ['passport' => 270, 'passport_card' => 270, 'global_entry' => 180, 'tsa_precheck' => 180, 'nexus' => 180, 'green_card' => 180,
        'visa' => 180, 'professional_license' => 90, 'firearm_license' => 90, 'drivers_license' => 60, 'real_id' => 60, 'state_id' => 60];

    private const PAIRS = ['parent' => 'child', 'stepparent' => 'stepchild', 'grandparent' => 'grandchild', 'guardian' => 'ward'];

    public const COLLEGE_COSTS = ['in_state_public' => 24920, 'out_of_state_public' => 44470, 'private' => 58600];

    private ?Collection $people = null;

    private ?array $worth = null;

    public function __construct(private readonly AccessContext $ctx) {}

    public function overview(): array
    {
        if (! $this->ctx->canAny('household') && ! $this->ctx->canAny('governance')) {
            throw ApiError::forbidden();
        }
        $people = $this->people();
        $docs = $this->documents($people->pluck('id')->all());
        $rows = $people->map(function ($p) use ($docs) {
            $mine = $docs->where('person_id', $p->id);
            $check = $this->checklist($p);

            return $this->card($p) + ['documents' => $mine->count(), 'expiring' => $mine->where('expiry', 'expiring')->count(), 'expired' => $mine->where('expiry', 'expired')->count(),
                'readiness' => $check['score'], 'missing' => array_values(array_map(fn ($i) => $i['label'], array_filter($check['items'], fn ($i) => ! $i['done'])))];
        })->values()->all();
        $entities = $this->ctx->canAny('governance') ? $this->entities()->map(fn ($e) => $this->entityCard($e))->values()->all() : [];
        $attention = $docs->whereIn('expiry', ['expired', 'expiring'])->map(fn ($d) => ['kind' => 'document', 'person_id' => $d['person_id'], 'person' => $this->name($d['person_id']),
            'label' => $d['label'], 'date' => $d['expires_on'], 'status' => $d['expiry'], 'link' => "family/people/{$d['person_id']}?tab=documents"])->values()->all();
        if ($this->ctx->canAny('governance')) {
            foreach ($this->ctx->constrain(DB::table('legal_obligations'), 'governance', 'read')->whereNull('archived_at')->where('status', 'open')
                ->where('due_on', '<=', now()->addDays(60)->toDateString())->get() as $o) {
                $attention[] = ['kind' => 'filing', 'entity_id' => $o->entity_id, 'label' => $o->title, 'date' => $o->due_on, 'status' => $o->due_on < now()->toDateString() ? 'expired' : 'expiring',
                    'link' => $o->entity_id ? "family/entities/{$o->entity_id}?tab=filings" : 'family'];
            }
        }
        if ($this->ctx->canAny('estate')) {
            foreach ($this->ctx->constrain(DB::table('estate_documents'), 'estate', 'read')->whereNull('archived_at')->where('status', 'executed')
                ->whereNotNull('review_due_on')->where('review_due_on', '<=', now()->addDays(60)->toDateString())->get() as $d) {
                $attention[] = ['kind' => 'estate_review', 'person_id' => $d->person_id, 'person' => $d->person_id ? $this->name($d->person_id) : null, 'label' => "Review {$d->title}",
                    'date' => $d->review_due_on, 'status' => $d->review_due_on < now()->toDateString() ? 'expired' : 'expiring', 'link' => $d->person_id ? "family/people/{$d->person_id}?tab=estate" : 'estate'];
            }
        }
        usort($attention, fn ($a, $b) => strcmp((string) $a['date'], (string) $b['date']));

        return ['people' => $rows, 'entities' => $entities, 'attention' => $attention, 'edges' => $this->edges(),
            'totals' => ['people' => count($rows), 'entities' => count($entities), 'documents' => $docs->count(),
                'expiring' => $docs->where('expiry', 'expiring')->count(), 'expired' => $docs->where('expiry', 'expired')->count(),
                'readiness' => count($rows) ? (int) round(array_sum(array_column($rows, 'readiness')) / count($rows)) : null]];
    }

    public function person(string $id): array
    {
        $p = $this->people()->firstWhere('id', $id) ?? throw ApiError::notFound();
        $out = $this->card($p);
        $out['relations'] = $this->relations($p);
        $out['documents'] = $this->documents([$id])->values()->all();
        $out['checklist'] = $this->checklist($p);
        $out['vault'] = $this->vaultDocuments('person', $id, $out['documents']);
        $out['money'] = $this->money($p);
        $out['jobs'] = $this->jobs($id);
        $out['insurance'] = $this->insurance($id);
        $out['estate'] = $this->estate($id);
        $out['entities'] = $this->personEntities($id);
        $out['social_security'] = $this->socialSecurity($p);
        $out['college'] = $this->college($p);

        return $out;
    }

    public function entity(string $id): array
    {
        if (! $this->ctx->canAny('governance')) {
            throw ApiError::notFound();
        }
        $e = $this->entities()->firstWhere('id', $id) ?? throw ApiError::notFound();
        $out = $this->entityCard($e);
        $out['roles'] = $this->ctx->constrain(DB::table('control_roles'), 'governance', 'read')->where('entity_id', $id)->whereNull('archived_at')->orderBy('role')->get()
            ->map(fn ($r) => ['id' => $r->id, 'person_id' => $r->person_id, 'person' => $this->name($r->person_id), 'role' => $r->role, 'effective_from' => $r->effective_from,
                'effective_to' => $r->effective_to, 'current' => ! $r->effective_to || $r->effective_to >= now()->toDateString()])->values()->all();
        $own = $this->ctx->canAny('household') ? $this->ctx->constrain(DB::table('ownership_interests'), 'household', 'read')->whereNull('archived_at')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('subject_type', 'entity')->where('subject_id', $id))->orWhere(fn ($q) => $q->where('owner_type', 'entity')->where('owner_id', $id)))->get() : collect();
        $out['owners'] = $own->where('subject_id', $id)->map(fn ($o) => ['owner_type' => $o->owner_type, 'owner_id' => $o->owner_id, 'name' => $this->label($o->owner_type, $o->owner_id),
            'fraction' => (float) $o->fraction, 'basis' => $o->basis, 'units' => $o->units])->values()->all();
        $out['holdings'] = $own->where('owner_id', $id)->map(fn ($o) => ['subject_type' => $o->subject_type, 'subject_id' => $o->subject_id, 'name' => $this->label($o->subject_type, $o->subject_id),
            'fraction' => (float) $o->fraction, 'value' => $this->worth()[$o->subject_type.':'.$o->subject_id] ?? null])->values()->all();
        $out['accounts'] = $this->ctx->canAny('ledger') ? $this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('owner_entity_id', $id)->get()
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'institution' => $a->institution, 'value' => $this->worth()['account:'.$a->id] ?? null])->values()->all() : [];
        $out['policies'] = $this->ctx->canAny('insurance') ? $this->ctx->constrain(DB::table('insurance_policies'), 'insurance', 'read')->whereNull('archived_at')
            ->where('owner_type', 'entity')->where('owner_id', $id)->get()->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'face_amount' => $p->face_amount, 'status' => $p->status])->values()->all() : [];
        $out['obligations'] = $this->ctx->constrain(DB::table('legal_obligations'), 'governance', 'read')->whereNull('archived_at')->where('entity_id', $id)->orderBy('due_on')->get()
            ->map(fn ($o) => ['id' => $o->id, 'title' => $o->title, 'kind' => $o->kind, 'due_on' => $o->due_on, 'status' => $o->status, 'recurrence' => $o->recurrence,
                'overdue' => $o->status === 'open' && $o->due_on < now()->toDateString(), 'responsible' => $o->responsible_person_id ? $this->name($o->responsible_person_id) : null])->values()->all();
        $out['trust'] = null;
        $out['beneficiary_of'] = [];
        if ($this->ctx->canAny('estate')) {
            $t = $this->ctx->constrain(DB::table('trust_details'), 'estate', 'read')->whereNull('archived_at')->where('entity_id', $id)->first();
            $out['trust'] = $t ? ['id' => $t->id, 'trust_type' => $t->trust_type, 'revocable' => (bool) $t->revocable, 'grantor_trust' => (bool) $t->grantor_trust,
                'funding_status' => $t->funding_status, 'governing_law' => $t->governing_law, 'gst_exempt' => (bool) $t->gst_exempt,
                'settlors' => array_map(fn ($pid) => ['id' => $pid, 'name' => $this->name($pid)], json_decode((string) $t->settlor_person_ids, true) ?: [])] : null;
            $out['beneficiary_of'] = $this->ctx->constrain(DB::table('beneficiary_designations'), 'estate', 'read')->whereNull('archived_at')->where('beneficiary_type', 'entity')
                ->where('beneficiary_id', $id)->get()->map(fn ($b) => ['subject_type' => $b->subject_type, 'subject_id' => $b->subject_id, 'name' => $this->label($b->subject_type, $b->subject_id),
                    'tier' => $b->tier, 'share' => (float) $b->share_fraction])->values()->all();
        }
        $out['vault'] = $this->vaultDocuments('entity', $id, []);
        $value = array_sum(array_map(fn ($h) => (float) ($h['value'] ?? 0) * $h['fraction'], $out['holdings'])) + array_sum(array_map(fn ($a) => (float) ($a['value'] ?? 0), $out['accounts']));
        $out['value'] = round($value, 2);

        return $out;
    }

    // ---------------------------------------------------------------- people

    private function people(): Collection
    {
        if (! $this->ctx->canAny('household')) {
            return collect();
        }

        return $this->people ??= $this->ctx->constrain(DB::table('persons'), 'household', 'read')->whereNull('archived_at')->orderBy('birth_date')->get(['id', 'scope_id', 'display_name', 'legal_name', 'birth_date', 'death_date', 'citizenship', 'is_us_citizen', 'life_expectancy_age']);
    }

    private function name(?string $id): ?string
    {
        return $id ? ($this->people()->firstWhere('id', $id)?->display_name ?? 'Restricted') : null;
    }

    private function age(object $p): ?int
    {
        return $p->birth_date ? (int) floor(Carbon::parse($p->birth_date)->diffInYears($p->death_date ? Carbon::parse($p->death_date) : now())) : null;
    }

    private function card(object $p): array
    {
        $age = $this->age($p);
        $minor = $age !== null && $age < 18;

        $birthday = null;
        if ($p->birth_date && ! $p->death_date) {
            $birthday = Carbon::parse($p->birth_date)->setYear((int) now()->year);
            if ($birthday->lt(now()->startOfDay())) {
                $birthday->addYear();
            }
        }

        return ['id' => $p->id, 'name' => $p->display_name, 'legal_name' => $p->legal_name, 'birth_date' => $p->birth_date, 'death_date' => $p->death_date, 'age' => $age,
            'stage' => $p->death_date ? 'deceased' : ($minor ? 'minor' : ($age !== null && $age >= 65 ? 'senior' : 'adult')),
            'is_us_citizen' => (bool) $p->is_us_citizen, 'citizenship' => $p->citizenship, 'scope_id' => $p->scope_id, 'next_birthday' => $birthday?->toDateString()];
    }

    private function relations(object $p): array
    {
        $rows = $this->ctx->constrain(DB::table('relationships'), 'household', 'read')->whereNull('archived_at')
            ->where(fn ($q) => $q->where('person_id', $p->id)->orWhere('related_person_id', $p->id))->get();

        return $rows->map(function ($r) use ($p) {
            $other = $r->person_id === $p->id ? $r->related_person_id : $r->person_id;
            $o = $this->people()->firstWhere('id', $other);
            [$senior] = $this->direction($r);
            $kind = $r->kind;
            $older = array_search($kind, self::PAIRS, true) ?: (isset(self::PAIRS[$kind]) ? $kind : null);
            if ($older) {
                $kind = $senior === $other ? $older : self::PAIRS[$older];
            }

            return ['id' => $r->id, 'person_id' => $other, 'name' => $o?->display_name ?? 'Restricted', 'kind' => $kind, 'stored_kind' => $r->kind, 'age' => $o ? $this->age($o) : null,
                'current' => ! $r->effective_to || $r->effective_to >= now()->toDateString(), 'edit_version' => $r->edit_version];
        })->values()->all();
    }

    /**
     * [senior, junior] for parent-type relationships: the older person by birth date, or, without both dates, as recorded
     * ("person is <kind> of related person"). Null for symmetric kinds.
     */
    private function direction(object $r): array
    {
        $older = array_search($r->kind, self::PAIRS, true) ?: (isset(self::PAIRS[$r->kind]) ? $r->kind : null);
        if (! $older) {
            return [null, null];
        }
        $a = $this->people()->firstWhere('id', $r->person_id)?->birth_date;
        $b = $this->people()->firstWhere('id', $r->related_person_id)?->birth_date;
        if ($a && $b && $a !== $b) {
            return $a < $b ? [$r->person_id, $r->related_person_id] : [$r->related_person_id, $r->person_id];
        }

        return $r->kind === $older ? [$r->person_id, $r->related_person_id] : [$r->related_person_id, $r->person_id];
    }

    /** Relationships as a graph: parent-type edges point from the senior to the junior person. */
    private function edges(): array
    {
        if (! $this->ctx->canAny('household')) {
            return [];
        }
        $today = now()->toDateString();

        return $this->ctx->constrain(DB::table('relationships'), 'household', 'read')->whereNull('archived_at')->get()->map(function ($r) use ($today) {
            [$senior, $junior] = $this->direction($r);
            $older = array_search($r->kind, self::PAIRS, true) ?: (isset(self::PAIRS[$r->kind]) ? $r->kind : null);

            return ['id' => $r->id, 'from' => $senior ?? $r->person_id, 'to' => $junior ?? $r->related_person_id, 'kind' => $older ?? $r->kind, 'stored_kind' => $r->kind,
                'current' => ! $r->effective_to || $r->effective_to >= $today, 'edit_version' => $r->edit_version];
        })->values()->all();
    }

    /**
     * Add a relative to someone: an existing person or a new one, plus the same tie to a co-parent when asked
     * (e.g. a child of both spouses). Pairs that are already related are left alone.
     *
     * @param array{anchor_id: string, relation: string, person_id?: string|null, person?: array<string, mixed>|null, also_ids?: list<string>} $in
     */
    public function addRelative(array $in): array
    {
        $anchor = $this->people()->firstWhere('id', $in['anchor_id']) ?? throw ApiError::notFound();
        $rs = new \App\Resources\ResourceService($this->ctx);

        return DB::transaction(function () use ($in, $anchor, $rs) {
            $otherId = $in['person_id'] ?? null;
            $created = false;
            if (! $otherId) {
                $otherId = $rs->create('persons', array_filter(['scope_id' => $anchor->scope_id] + (array) $in['person'], fn ($v) => $v !== null && $v !== ''))->id;
                $created = true;
            } elseif (! $this->people()->firstWhere('id', $otherId)) {
                throw ApiError::notFound();
            }
            if ($otherId === $anchor->id) {
                throw new ApiError('validation_failed', 'Pick someone other than '.$anchor->display_name.'.', 422);
            }
            $links = 0;
            foreach (array_unique([$anchor->id, ...($in['also_ids'] ?? [])]) as $to) {
                if ($to === $otherId || ($to !== $anchor->id && ! $this->people()->firstWhere('id', $to))) {
                    continue;
                }
                $exists = DB::table('relationships')->where('workspace_id', $this->ctx->workspace->id)->whereNull('archived_at')
                    ->where(fn ($q) => $q->where(fn ($q) => $q->where('person_id', $otherId)->where('related_person_id', $to))->orWhere(fn ($q) => $q->where('person_id', $to)->where('related_person_id', $otherId)))->exists();
                if (! $exists) {
                    $rs->create('relationships', ['scope_id' => $anchor->scope_id, 'person_id' => $otherId, 'related_person_id' => $to, 'kind' => $in['relation']]);
                    $links++;
                }
            }

            return ['person_id' => $otherId, 'created' => $created, 'relationships' => $links];
        });
    }

    /** Advisors and contacts with where each is named (roles, estate documents, care team). */
    public function contacts(): array
    {
        if (! $this->ctx->canAny('governance')) {
            throw ApiError::forbidden();
        }
        $rows = $this->ctx->constrain(DB::table('contacts'), 'governance', 'read')->whereNull('archived_at')->orderBy('kind')->orderBy('name')->get();
        $uses = [];
        if ($this->ctx->canAny('estate')) {
            foreach ($this->ctx->constrain(DB::table('authority_roles'), 'estate', 'read')->whereNull('archived_at')->whereNotNull('holder_contact_id')->get() as $r) {
                $uses[$r->holder_contact_id][] = ['label' => ucfirst(str_replace('_', ' ', $r->kind)).($r->subject_type === 'person' && $r->subject_id ? ' for '.$this->name($r->subject_id) : ''),
                    'link' => $r->subject_type === 'person' && $r->subject_id ? "family/people/{$r->subject_id}?tab=estate" : 'estate'];
            }
            foreach ($this->ctx->constrain(DB::table('estate_documents'), 'estate', 'read')->whereNull('archived_at')->whereNotNull('attorney_contact_id')->get() as $d) {
                $uses[$d->attorney_contact_id][] = ['label' => 'Attorney on '.$d->title, 'link' => $d->person_id ? "family/people/{$d->person_id}?tab=estate" : 'estate'];
            }
        }
        if ($this->ctx->canAny('household')) {
            foreach ($this->ctx->constrain(DB::table('person_medical'), 'household', 'read')->whereNull('archived_at')->get() as $m) {
                foreach (['primary_physician_contact_id' => 'Physician', 'dentist_contact_id' => 'Dentist'] as $col => $what) {
                    if ($m->{$col}) {
                        $uses[$m->{$col}][] = ['label' => $what.' for '.$this->name($m->person_id), 'link' => "family/people/{$m->person_id}?tab=health"];
                    }
                }
            }
        }

        return $rows->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'organization' => $c->organization, 'emergency' => (bool) $c->emergency,
            'edit_version' => $c->edit_version, 'used_by' => $uses[$c->id] ?? []])->values()->all();
    }

    /** IDs and vital records with expiry status (identity numbers stay in the resource API, where they're redacted). */
    private function documents(array $personIds): Collection
    {
        if (! $personIds || ! $this->ctx->canAny('household')) {
            return collect();
        }
        $today = now()->toDateString();

        return $this->ctx->constrain(DB::table('person_documents'), 'household', 'read')->whereNull('archived_at')->whereIn('person_id', $personIds)
            ->orderByRaw('expires_on is null')->orderBy('expires_on')->get()->map(function ($d) use ($today) {
                $days = $d->renew_reminder_days ?? (self::RENEW_DAYS[$d->kind] ?? 60);
                $left = $d->expires_on ? (int) Carbon::parse($today)->diffInDays(Carbon::parse($d->expires_on), false) : null;
                $expiry = in_array($d->status, ['lost', 'replaced'], true) ? 'inactive' : ($left === null ? 'none' : ($left < 0 ? 'expired' : ($left <= $days ? 'expiring' : 'ok')));

                return ['id' => $d->id, 'person_id' => $d->person_id, 'kind' => $d->kind, 'label' => $d->label ?: ucfirst(str_replace('_', ' ', $d->kind)),
                    'issuing_authority' => $d->issuing_authority, 'issued_on' => $d->issued_on, 'expires_on' => $d->expires_on, 'status' => $d->status,
                    'document_id' => $d->document_id, 'original_location' => $d->original_location, 'days_left' => $left, 'renew_from' => $d->expires_on ? Carbon::parse($d->expires_on)->subDays($days)->toDateString() : null,
                    'expiry' => $expiry, 'travel_warning' => in_array($d->kind, ['passport', 'passport_card'], true) && $left !== null && $left >= 0 && $left < 183,
                    'edit_version' => $d->edit_version];
            });
    }

    private function has(string $table, string $domain, callable $where): ?bool
    {
        if (! $this->ctx->canAny($domain)) {
            return null;
        }

        return $where($this->ctx->constrain(DB::table($table), $domain, 'read')->whereNull('archived_at'))->exists();
    }

    /** What a well-organized family office has on file for this person, by life stage. Items the viewer can't see are left out. */
    private function checklist(object $p): array
    {
        $age = $this->age($p);
        $minor = $age !== null && $age < 18;
        $doc = fn (array $kinds) => $this->has('person_documents', 'household', fn ($q) => $q->where('person_id', $p->id)->whereIn('kind', $kinds)->whereNotIn('status', ['lost', 'replaced']));
        $estate = fn (array $kinds) => $this->has('estate_documents', 'estate', fn ($q) => $q->where('person_id', $p->id)->whereIn('kind', $kinds)->whereIn('status', ['executed']));
        $items = [
            ['key' => 'birth_certificate', 'label' => 'Birth certificate', 'tab' => 'documents', 'done' => $doc(['birth_certificate'])],
            ['key' => 'ss_card', 'label' => 'Social Security card', 'tab' => 'documents', 'done' => $doc(['social_security_card'])],
            ['key' => 'passport', 'label' => 'Passport', 'tab' => 'documents', 'done' => $this->has('person_documents', 'household', fn ($q) => $q->where('person_id', $p->id)
                ->whereIn('kind', ['passport', 'passport_card'])->where('status', 'current')->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString())))],
            ['key' => 'medical', 'label' => 'Medical & emergency info', 'tab' => 'health', 'done' => $this->has('person_medical', 'household', fn ($q) => $q->where('person_id', $p->id))],
        ];
        if ($minor) {
            $items[] = ['key' => 'guardian', 'label' => 'Guardian named', 'tab' => 'estate', 'done' => $this->has('authority_roles', 'estate', fn ($q) => $q->where('kind', 'guardian'))];
            $items[] = ['key' => 'college', 'label' => 'College plan', 'tab' => 'college', 'done' => $this->has('college_plans', 'planning', fn ($q) => $q->where('person_id', $p->id))];
            $items[] = ['key' => 'education_account', 'label' => '529 or education account', 'tab' => 'college', 'done' => $this->has('accounts', 'ledger', fn ($q) => $q
                ->where(fn ($q) => $q->where('beneficiary_person_id', $p->id)->orWhere(fn ($q) => $q->where('owner_person_id', $p->id)->where(fn ($q) => $q->whereIn('kind', ['529', 'utma', 'coverdell'])->orWhere('tax_bucket', 'education')))))];
        } elseif (! $p->death_date) {
            $items[] = ['key' => 'drivers_license', 'label' => "Driver's license or state ID", 'tab' => 'documents', 'done' => $doc(['drivers_license', 'state_id', 'real_id'])];
            $items[] = ['key' => 'will', 'label' => 'Will', 'tab' => 'estate', 'done' => $estate(['will'])];
            $items[] = ['key' => 'poa', 'label' => 'Financial power of attorney', 'tab' => 'estate', 'done' => $estate(['poa_financial'])];
            $items[] = ['key' => 'healthcare', 'label' => 'Healthcare proxy or directive', 'tab' => 'estate', 'done' => $estate(['healthcare_proxy', 'healthcare_directive'])];
            $items[] = ['key' => 'beneficiaries', 'label' => 'Beneficiaries on retirement accounts', 'tab' => 'money', 'done' => $this->beneficiariesComplete($p->id)];
            $items[] = ['key' => 'social_security', 'label' => 'Social Security earnings record', 'tab' => 'social', 'done' => $this->has('ss_profiles', 'planning', fn ($q) => $q->where('person_id', $p->id))];
        }
        $items = array_values(array_filter($items, fn ($i) => $i['done'] !== null));
        $done = count(array_filter($items, fn ($i) => $i['done']));

        return ['score' => $items ? (int) round(100 * $done / count($items)) : 100, 'done' => $done, 'total' => count($items), 'items' => $items];
    }

    private function beneficiariesComplete(string $personId): ?bool
    {
        if (! $this->ctx->canAny('ledger') || ! $this->ctx->canAny('estate')) {
            return null;
        }
        $accts = $this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('status', 'open')->where('owner_person_id', $personId)
            ->whereIn('tax_bucket', ['pretax', 'roth', 'hsa'])->pluck('id');
        if ($accts->isEmpty()) {
            return null;
        }
        $named = $this->ctx->constrain(DB::table('beneficiary_designations'), 'estate', 'read')->whereNull('archived_at')->where('subject_type', 'account')->whereIn('subject_id', $accts->all())->pluck('subject_id')->unique();

        return $named->count() >= $accts->count();
    }

    /** Vault documents tied to a person or entity: linked directly, or through an ID record or estate document. */
    private function vaultDocuments(string $type, string $id, array $idDocs): array
    {
        if (! $this->ctx->canAny('vault')) {
            return [];
        }
        $ids = $this->ctx->constrain(DB::table('document_links'), 'vault', 'read')->whereNull('archived_at')->where('subject_type', $type)->where('subject_id', $id)->pluck('role', 'document_id')->all();
        foreach ($idDocs as $d) {
            if ($d['document_id']) {
                $ids[$d['document_id']] ??= $d['label'];
            }
        }
        if ($this->ctx->canAny('estate')) {
            foreach ($this->ctx->constrain(DB::table('estate_documents'), 'estate', 'read')->whereNull('archived_at')->where($type === 'person' ? 'person_id' : 'entity_id', $id)->whereNotNull('document_id')->get(['document_id', 'title']) as $e) {
                $ids[$e->document_id] ??= $e->title;
            }
        }
        if (! $ids) {
            return [];
        }

        return $this->ctx->constrain(DB::table('documents'), 'vault', 'read')->whereNull('archived_at')->whereIn('id', array_keys($ids))->orderByDesc('created_at')->get(['id', 'title', 'doc_type', 'status', 'created_at'])
            ->map(fn ($d) => ['id' => $d->id, 'title' => $d->title, 'doc_type' => $d->doc_type, 'status' => $d->status, 'created_at' => $d->created_at, 'role' => $ids[$d->id] ?? null])->values()->all();
    }

    /** Value of every visible item in net worth, keyed "type:id" (family view, full value). */
    private function worth(): array
    {
        if ($this->worth === null) {
            $this->worth = [];
            try {
                foreach (app(NetWorthService::class)->compute($this->ctx)['categories'] as $c) {
                    foreach ($c['items'] as $i) {
                        $this->worth[$i['type'].':'.$i['id']] = $c['section'] === 'liabilities' ? -(float) $i['value'] : (float) $i['value'];
                    }
                }
            } catch (\Throwable) {
            }
        }

        return $this->worth;
    }

    private function money(object $p): array
    {
        $out = ['net_worth' => null, 'owned' => [], 'for' => [], 'beneficiary_of' => []];
        try {
            $nw = app(NetWorthService::class)->compute($this->ctx, null, [$p->id]);
            $out['net_worth'] = (float) $nw['net_worth'];
            foreach ($nw['categories'] as $c) {
                foreach ($c['items'] as $i) {
                    if (! ($i['assumed_owner'] ?? false)) {
                        $out['owned'][] = ['type' => $i['type'], 'id' => $i['id'], 'label' => $i['label'], 'category' => $c['category'], 'share' => (float) $i['share'],
                            'value' => $c['section'] === 'liabilities' ? -(float) $i['value'] : (float) $i['value']];
                    }
                }
            }
            $out['assumed'] = (int) ($nw['assumed_owner_items'] ?? 0);
        } catch (\Throwable) {
        }
        if ($this->ctx->canAny('ledger')) {
            $out['for'] = $this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('beneficiary_person_id', $p->id)->get()
                ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'value' => $this->worth()['account:'.$a->id] ?? null])->values()->all();
        }
        if ($this->ctx->canAny('estate')) {
            $out['beneficiary_of'] = $this->ctx->constrain(DB::table('beneficiary_designations'), 'estate', 'read')->whereNull('archived_at')->where('beneficiary_type', 'person')
                ->where('beneficiary_id', $p->id)->get()->map(fn ($b) => ['subject_type' => $b->subject_type, 'subject_id' => $b->subject_id, 'name' => $this->label($b->subject_type, $b->subject_id),
                    'tier' => $b->tier, 'share' => (float) $b->share_fraction, 'value' => $this->worth()[$b->subject_type.':'.$b->subject_id] ?? null])->values()->all();
        }

        return $out;
    }

    private function jobs(string $personId): array
    {
        if (! $this->ctx->canAny('compensation')) {
            return [];
        }
        $svc = new EmploymentService($this->ctx);
        $rows = array_values(array_filter($svc->overview()['employments'], fn ($e) => $e['person_id'] === $personId));
        foreach ($rows as &$r) {
            $r['benefits'] = DB::table('employment_benefits')->where('employment_id', $r['id'])->whereNull('archived_at')->orderBy('kind')->get(['id', 'kind', 'name', 'provider', 'coverage_level'])->map(fn ($b) => (array) $b)->all();
        }

        return $rows;
    }

    private function insurance(string $personId): array
    {
        if (! $this->ctx->canAny('insurance')) {
            return [];
        }
        $out = [];
        foreach (app(InsuranceService::class)->schedule($this->ctx) as $p) {
            $insured = collect($p['insured'])->contains(fn ($i) => $i['person_id'] === $personId);
            $row = DB::table('insurance_policies')->where('id', $p['id'])->first(['owner_type', 'owner_id']);
            $owner = $row?->owner_type === 'person' && $row->owner_id === $personId;
            if ($insured || $owner) {
                $out[] = ['id' => $p['id'], 'name' => $p['name'], 'kind' => $p['kind'], 'carrier' => $p['carrier'], 'status' => $p['status'], 'face_amount' => $p['face_amount'],
                    'premium' => $p['premium'], 'premium_frequency' => $p['premium_frequency'], 'term_end' => $p['term_end'], 'employer' => $p['employer'],
                    'employment_id' => $p['employment_id'], 'roles' => array_values(array_filter([$insured ? 'insured' : null, $owner ? 'owner' : null]))];
            }
        }

        return $out;
    }

    private function estate(string $personId): array
    {
        if (! $this->ctx->canAny('estate')) {
            return ['visible' => false];
        }
        $docs = $this->ctx->constrain(DB::table('estate_documents'), 'estate', 'read')->whereNull('archived_at')->where('person_id', $personId)->orderBy('kind')->get()
            ->map(fn ($d) => ['id' => $d->id, 'title' => $d->title, 'kind' => $d->kind, 'status' => $d->status, 'executed_on' => $d->executed_on, 'review_due_on' => $d->review_due_on,
                'document_id' => $d->document_id, 'original_location' => $d->original_location])->values()->all();
        $roles = $this->ctx->constrain(DB::table('authority_roles'), 'estate', 'read')->whereNull('archived_at')
            ->where(fn ($q) => $q->where('holder_person_id', $personId)->orWhere(fn ($q) => $q->where('subject_type', 'person')->where('subject_id', $personId)))->orderBy('order')->get();
        $contact = fn ($id) => $id ? $this->ctx->constrain(DB::table('contacts'), 'governance', 'read')->where('id', $id)->value('name') : null;

        return ['visible' => true, 'documents' => $docs,
            'serves_as' => $roles->where('holder_person_id', $personId)->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'for' => $r->subject_id ? $this->label($r->subject_type ?? 'person', $r->subject_id) : 'Family',
                'order' => $r->order])->values()->all(),
            'acting_for' => $roles->filter(fn ($r) => $r->subject_type === 'person' && $r->subject_id === $personId)->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind,
                'holder' => $r->holder_person_id ? $this->name($r->holder_person_id) : $contact($r->holder_contact_id), 'order' => $r->order])->values()->all()];
    }

    private function personEntities(string $personId): array
    {
        if (! $this->ctx->canAny('governance')) {
            return [];
        }
        $names = $this->entities()->pluck('name', 'id');

        return $this->ctx->constrain(DB::table('control_roles'), 'governance', 'read')->whereNull('archived_at')->where('person_id', $personId)->get()
            ->map(fn ($r) => ['entity_id' => $r->entity_id, 'name' => $names[$r->entity_id] ?? 'Restricted', 'role' => $r->role, 'current' => ! $r->effective_to || $r->effective_to >= now()->toDateString()])->values()->all();
    }

    private function socialSecurity(object $p): ?array
    {
        $age = $this->age($p);
        if (! $p->birth_date || ($age !== null && $age < 18) || $p->death_date || ! $this->ctx->canAny('planning')) {
            return null;
        }
        $b = new PlanInputBuilder($this->ctx);
        $by = (int) substr((string) $p->birth_date, 0, 4);
        $pay = $this->ctx->canAny('compensation') ? $b->pay($p->id)[0] : 0.0;
        $person = DB::table('persons')->find($p->id);
        $est = $b->socialSecurity($person, $by + 67, $pay);
        if (! $est) {
            return ['has_record' => false, 'birth_year' => $by];
        }

        return ['has_record' => true, 'profile_id' => $est['profile_id'], 'method' => $est['method'], 'pia' => $est['pia'], 'computed_pia' => $est['computed_pia'],
            'statement_pia' => $est['statement_pia'], 'fra' => $est['fra'], 'credits' => $est['credits'], 'insured' => $est['insured'], 'years_counted' => $est['years_counted'],
            'zero_years' => $est['zero_years'], 'missing_years' => $est['missing_years'], 'claim_options' => $est['claim_options'], 'birth_year' => $by,
            'years' => array_map(fn ($y) => ['year' => $y['year'], 'earnings' => $y['earnings'], 'source' => $y['source'], 'counted' => $y['counted']], $est['years']),
            'assumptions' => $est['assumptions'], 'sources' => $est['sources']];
    }

    /** Education history, 529/UTMA balances held for the person, and college plan inputs (projection runs in the browser). */
    private function college(object $p): ?array
    {
        $age = $this->age($p);
        $plans = $this->ctx->canAny('planning') ? $this->ctx->constrain(DB::table('college_plans'), 'planning', 'read')->whereNull('archived_at')->where('person_id', $p->id)->get() : collect();
        if (($age === null || $age >= 23) && $plans->isEmpty()) {
            return null;
        }
        $accounts = $this->ctx->canAny('ledger') ? $this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('status', 'open')
            ->where(fn ($q) => $q->where('beneficiary_person_id', $p->id)->orWhere(fn ($q) => $q->where('owner_person_id', $p->id)->where(fn ($q) => $q->whereIn('kind', ['529', 'utma', 'coverdell'])->orWhere('tax_bucket', 'education'))))
            ->get()->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'kind' => $a->kind, 'value' => $this->worth()['account:'.$a->id] ?? 0.0])->values()->all() : [];

        return ['age' => $age, 'birth_year' => $p->birth_date ? (int) substr((string) $p->birth_date, 0, 4) : null, 'default_start_year' => $p->birth_date ? (int) substr((string) $p->birth_date, 0, 4) + 18 : (int) now()->year,
            'accounts' => $accounts, 'plans' => $plans->map(fn ($c) => (array) $c)->values()->all(), 'defaults' => self::COLLEGE_COSTS,
            'defaults_source' => 'College Board, Trends in College Pricing 2024: average published tuition, fees, housing and food (2024-25). Approximate; set your own.'];
    }

    // ---------------------------------------------------------------- entities

    private function entities(): Collection
    {
        return $this->ctx->constrain(DB::table('legal_entities'), 'governance', 'read')->whereNull('archived_at')->orderBy('name')->get();
    }

    private function entityCard(object $e): array
    {
        $roles = $this->ctx->constrain(DB::table('control_roles'), 'governance', 'read')->whereNull('archived_at')->where('entity_id', $e->id)->get();
        $next = $this->ctx->constrain(DB::table('legal_obligations'), 'governance', 'read')->whereNull('archived_at')->where('entity_id', $e->id)->where('status', 'open')->orderBy('due_on')->first();
        $trust = $this->ctx->canAny('estate') ? $this->ctx->constrain(DB::table('trust_details'), 'estate', 'read')->whereNull('archived_at')->where('entity_id', $e->id)->value('trust_type') : null;

        return ['id' => $e->id, 'name' => $e->name, 'kind' => $e->kind, 'status' => $e->status, 'jurisdiction' => $e->jurisdiction, 'formed_on' => $e->formed_on,
            'tax_classification' => $e->tax_classification, 'trust_type' => $trust, 'edit_version' => $e->edit_version,
            'people' => $roles->map(fn ($r) => ['person_id' => $r->person_id, 'name' => $this->name($r->person_id), 'role' => $r->role])->values()->all(),
            'next_filing' => $next ? ['title' => $next->title, 'due_on' => $next->due_on, 'overdue' => $next->due_on < now()->toDateString()] : null];
    }

    /** Display name of a subject the caller can see; "Restricted" otherwise. */
    private function label(?string $type, ?string $id): string
    {
        $map = ['account' => ['accounts', 'ledger', 'name'], 'policy' => ['insurance_policies', 'insurance', 'name'], 'property' => ['properties', 'real_estate', 'name'],
            'asset' => ['assets', 'assets', 'name'], 'entity' => ['legal_entities', 'governance', 'name'], 'trust' => ['legal_entities', 'governance', 'name'], 'person' => ['persons', 'household', 'display_name']];
        if (! $id || ! isset($map[$type])) {
            return ucfirst((string) $type);
        }
        [$table, $domain, $col] = $map[$type];
        if (! $this->ctx->canAny($domain)) {
            return 'Restricted';
        }

        return (string) ($this->ctx->constrain(DB::table($table), $domain, 'read')->where('id', $id)->value($col) ?? 'Restricted');
    }
}

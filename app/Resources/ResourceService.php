<?php

namespace App\Resources;

use App\Models\Record;
use App\Services\KeyDocuments;
use App\Services\RealEstate\HomeSystems;
use App\Services\TitleService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use App\Support\Outbox;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Authorized, validated CRUD over registry resources. All generic writes pass through here. */
final class ResourceService
{
    public const DECIMAL_SCALES = ['m' => 4, 'q' => 10, 'p' => 8, 'r' => 8, 'f' => 12, 'pct' => 4];

    public function __construct(private readonly AccessContext $ctx) {}

    public function definition(string $type): array
    {
        $def = Registry::get($type);
        if (! $def) {
            throw ApiError::notFound("Unknown resource type '{$type}'.");
        }

        return $def;
    }

    public function model(array $def): Record
    {
        return Record::for($def['table'] ?? $def['type'], $this->casts($def));
    }

    public function casts(array $def): array
    {
        $casts = $def['casts'] ?? [];
        foreach ($def['fields'] as $name => $spec) {
            $f = Registry::field($spec);
            $casts[$name] ??= match ($f['type']) {
                'j' => 'array',
                'b' => 'boolean',
                'dt' => 'datetime',
                'i', 'y' => 'integer',
                default => null,
            };
        }
        foreach ($def['heavy'] ?? [] as $h) {
            $casts[$h] = 'array';
        }
        foreach (Registry::CONFIDENTIAL[$def['type']] ?? [] as $name) {
            $spec = $def['fields'][$name] ?? null;
            $casts[$name] = $spec !== null && Registry::field($spec)['type'] === 'j' ? \App\Casts\SealedJson::class : \App\Casts\Sealed::class;
        }

        return array_filter($casts);
    }

    /** Visibility-constrained base query. */
    public function query(array $def, string $action = 'read'): Builder
    {
        $table = $def['table'] ?? $def['type'];
        $q = $this->model($def)->newQuery();
        if ($def['unscoped'] ?? false) {
            $q->where($table.'.workspace_id', $this->ctx->workspace->id);
            if (! $this->ctx->canAny($def['domain'], $action)) {
                $q->whereRaw('1 = 0');
            }

            return $q;
        }
        if ($def['domain'] === 'dynamic') {
            $q->where($table.'.workspace_id', $this->ctx->workspace->id);
            $q->where(function ($w) use ($action, $table) {
                $w->whereRaw('1 = 0');
                foreach (\App\Support\Domains::ALL as $d) {
                    $ids = $this->ctx->scopeIds($d, $action);
                    if ($ids) {
                        $w->orWhere(fn ($c) => $c->where($table.'.domain', $d)->whereIn($table.'.scope_id', $ids));
                    }
                }
            });

            return $q;
        }

        return $this->ctx->constrain($q, $def['domain'], $action, $def['year'] ?? null, $table);
    }

    public function list(string $type, array $params): CursorPaginator
    {
        $def = $this->definition($type);
        $table = $def['table'] ?? $def['type'];
        $q = $this->filtered($def, $params);
        [$col, $dir] = $def['order'] ?? ['created_at', 'desc'];
        $q->orderBy($table.'.'.$col, $dir)->orderBy($table.'.id', $dir);
        $limit = max(1, min(200, (int) ($params['limit'] ?? 50)));
        $columns = $this->listColumns($def, $table);

        return $q->select($columns)->cursorPaginate($limit, ['*'], 'cursor', $params['cursor'] ?? null);
    }

    /** How many records the same list request would return across all pages (tab badges). */
    public function count(string $type, array $params): int
    {
        return $this->filtered($this->definition($type), $params)->count();
    }

    /** The visible, filtered records of a list request (no ordering or paging). */
    private function filtered(array $def, array $params)
    {
        $table = $def['table'] ?? $def['type'];
        $q = $this->query($def);
        if (empty($params['archived'])) {
            $q->whereNull($table.'.archived_at');
        }
        foreach ($def['hide_flags'] ?? [] as $flag) {
            $q->where($table.'.'.$flag, false);
        }
        $filterable = array_unique(array_merge($def['filters'] ?? [], array_filter([$def['parent'] ?? null]), $this->enumAndRefFields($def), ['scope_id', 'status']));
        foreach ((array) ($params['filter'] ?? []) as $field => $value) {
            if (in_array($field, $filterable, true) && (isset($def['fields'][$field]) || $field === 'scope_id') && is_scalar($value)) {
                // "a,b" matches any of the listed values.
                str_contains((string) $value, ',') ? $q->whereIn($table.'.'.$field, array_slice(explode(',', (string) $value), 0, 20)) : $q->where($table.'.'.$field, $value);
            }
        }
        if (! empty($params['q']) && ! empty($def['search'])) {
            $term = '%'.addcslashes(mb_substr((string) $params['q'], 0, 100), '%_\\').'%';
            $q->where(function ($w) use ($def, $term, $table) {
                foreach ($def['search'] as $col) {
                    $w->orWhere($table.'.'.$col, 'like', $term);
                }
            });
        }
        if (($dateCol = $def['date'] ?? null) && (! empty($params['from']) || ! empty($params['to']))) {
            $from = $params['from'] ?? null;
            $to = $params['to'] ?? null;
            foreach ([$from, $to] as $d) {
                if ($d !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)) {
                    throw new ApiError('invalid_filter', 'Dates must be YYYY-MM-DD.');
                }
            }
            if ($from && $to && (strtotime($to) - strtotime($from)) > 86400 * 366 * 10) {
                throw new ApiError('invalid_filter', 'Date interval is limited to 10 years.');
            }
            $from && $q->where($table.'.'.$dateCol, '>=', $from);
            $to && $q->where($table.'.'.$dateCol, '<=', $to);
        }

        return $q;
    }

    public function find(string $type, string $id, string $action = 'read'): Record
    {
        $def = $this->definition($type);
        $table = $def['table'] ?? $def['type'];
        if (! Str::isUlid($id)) {
            throw ApiError::notFound();
        }
        $row = $this->query($def, $action)->where($table.'.id', $id)->first();
        if (! $row) {
            // Same response whether the row is missing or invisible: no existence oracle.
            throw ApiError::notFound();
        }

        return $row;
    }

    public function create(string $type, array $input): Record
    {
        $def = $this->definition($type);
        if (($def['readonly'] ?? false) || ($def['no_create'] ?? false)) {
            throw new ApiError('read_only', 'This resource is managed by the application.', 405);
        }
        $scopeId = $this->resolveWriteScope($def, $input['scope_id'] ?? null, $input['domain'] ?? null);
        $data = $this->validate($def, $input, true, $type);
        $this->assertVariantPatterns($def, $data, null);
        $this->assertRequiredWithout($def, $input, null);
        $this->assertRefs($def, $data);
        $this->assertRefContext($def, $data, null);
        isset(KeyDocuments::TYPES[$type]) && KeyDocuments::beforeCreate($this->ctx, $type, $data);
        $data = HomeSystems::prepare($type, $data, null);
        $data = \App\Services\ClaimService::prepare($type, $data, null);
        $data = \App\Services\LoyaltyPrograms::prepare($type, $data, null);

        return DB::transaction(function () use ($def, $data, $scopeId, $type) {
            $m = $this->model($def);
            $m->forceFill($data + [
                'workspace_id' => $this->ctx->workspace->id,
                'created_by' => $this->ctx->user->id,
                'updated_by' => $this->ctx->user->id,
            ]);
            if (! ($def['unscoped'] ?? false)) {
                $m->scope_id = $scopeId;
            }
            $m->save();
            Audit::log("{$type}.created", $type, $m->id, ['fields' => array_keys($data)], scopeId: $scopeId);
            Outbox::publish('record.created', ['type' => $type, 'id' => $m->id], $type, $m->id);
            $type === 'ownership_interests' && TitleService::syncDerived($this->ctx->workspace->id, (string) $m->subject_type, (string) $m->subject_id);
            $this->refreshDerivedBalances($type, $m->id);
            isset(KeyDocuments::TYPES[$type]) && KeyDocuments::afterSave($this->ctx, $type, $m->id);
            in_array($type, HomeSystems::TYPES, true) && HomeSystems::afterSave($this->ctx, $type, $m->id, true);
            in_array($type, \App\Services\ClaimService::TYPES, true) && \App\Services\ClaimService::afterSave($this->ctx, $type, $m->id, true);
            in_array($type, \App\Services\Filings\FilingService::TYPES, true) && \App\Services\Filings\FilingService::afterSave($this->ctx, $type, $m->id);
            isset(\App\Services\Media\MediaService::SUBJECTS[$type]) && \App\Services\Media\MediaService::queue($this->ctx);
            $type === 'institution_rules' && $this->applyInstitutionRules();

            return $m->fresh() ?? $m;
        });
    }

    /**
     * Every check create/update would run, without writing: types, formats, allowed values, required fields (including
     * per-kind Taxonomy attributes) and references. Returns field-level errors; empty means the change would apply.
     *
     * @return list<array{field:string, code:string, message:string}>
     */
    public function preflight(string $type, array $input, ?object $row = null): array
    {
        $def = $this->definition($type);
        $errors = [];
        $collect = function (ApiError $e) use (&$errors) {
            $fields = $e->details && ! array_is_list($e->details) ? $e->details : ['_' => [$e->getMessage()]];
            foreach ($fields as $field => $msgs) {
                foreach ((array) $msgs as $msg) {
                    $errors[] = ['field' => (string) $field, 'code' => $e->errorCode, 'message' => is_string($msg) ? $msg : $e->getMessage()];
                }
            }
        };
        try {
            $data = $this->validate($def, $input, $row === null, $type);
        } catch (ApiError $e) {
            $collect($e);

            return $errors;
        }
        foreach ([fn () => $this->assertVariantPatterns($def, $data, $row), fn () => $this->assertRequiredWithout($def, $input, $row), fn () => $this->assertRefs($def, $data), fn () => $this->assertRefContext($def, $data, $row)] as $check) {
            try {
                $check();
            } catch (ApiError $e) {
                $collect($e);
            }
        }

        return $errors;
    }

    public function update(string $type, string $id, array $input, ?int $ifMatch): Record
    {
        $def = $this->definition($type);
        if ($def['readonly'] ?? false) {
            throw new ApiError('read_only', 'This resource is managed by the application.', 405);
        }
        $row = $this->find($type, $id, 'write');
        $this->assertVersion($row, $ifMatch);
        $data = $this->validate($def, $input, false, $type);
        $this->assertVariantPatterns($def, $data, $row);
        $this->assertRequiredWithout($def, $input, $row);
        $this->assertRefs($def, $data);
        $this->assertRefContext($def, $data, $row);
        $data = HomeSystems::prepare($type, $data, $row);
        $data = \App\Services\ClaimService::prepare($type, $data, $row);
        $data = \App\Services\LoyaltyPrograms::prepare($type, $data, $row);
        $newScope = $input['scope_id'] ?? null;
        if ($newScope && $newScope !== $row->scope_id) {
            $this->resolveWriteScope($def, $newScope, $row->domain ?? null);
            $data['scope_id'] = $newScope;
        }

        return DB::transaction(function () use ($row, $data, $type, $def) {
            $table = $def['table'] ?? $def['type'];
            $affected = DB::table($table)->where('id', $row->id)->where('edit_version', $row->edit_version)
                ->update($this->toColumns($def, $data) + ['edit_version' => $row->edit_version + 1, 'updated_by' => $this->ctx->user->id, 'updated_at' => now()]);
            if ($affected !== 1) {
                throw ApiError::conflict('This record was changed by someone else. Reload and try again.');
            }
            Audit::log("{$type}.updated", $type, $row->id, ['fields' => array_keys($data)], scopeId: $data['scope_id'] ?? $row->scope_id);
            Outbox::publish('record.updated', ['type' => $type, 'id' => $row->id, 'fields' => array_keys($data)], $type, $row->id);
            if ($type === 'ownership_interests') {
                $fresh = DB::table('ownership_interests')->find($row->id);
                TitleService::syncDerived($this->ctx->workspace->id, (string) $row->subject_type, (string) $row->subject_id);
                ($fresh->subject_id ?? null) !== $row->subject_id && TitleService::syncDerived($this->ctx->workspace->id, (string) $fresh->subject_type, (string) $fresh->subject_id);
            }
            $this->refreshDerivedBalances($type, $row->id);
            isset(KeyDocuments::TYPES[$type]) && KeyDocuments::afterSave($this->ctx, $type, $row->id);
            in_array($type, HomeSystems::TYPES, true) && HomeSystems::afterSave($this->ctx, $type, $row->id, false);
            in_array($type, \App\Services\ClaimService::TYPES, true) && \App\Services\ClaimService::afterSave($this->ctx, $type, $row->id, false);
            in_array($type, \App\Services\Filings\FilingService::TYPES, true) && \App\Services\Filings\FilingService::afterSave($this->ctx, $type, $row->id);
            isset(\App\Services\Media\MediaService::SUBJECTS[$type]) && array_intersect(array_keys($data), \App\Services\Media\MediaService::LOOKUP_FIELDS)
                && \App\Services\Media\MediaService::queue($this->ctx);
            $type === 'institution_rules' && $this->applyInstitutionRules();

            return $this->find($type, $row->id);
        });
    }

    public function archive(string $type, string $id, ?int $ifMatch): void
    {
        $def = $this->definition($type);
        if ($def['readonly'] ?? false) {
            throw new ApiError('read_only', 'This resource is managed by the application.', 405);
        }
        $row = $this->find($type, $id, 'write');
        $this->assertVersion($row, $ifMatch);
        DB::transaction(function () use ($def, $row, $type) {
            DB::table($def['table'] ?? $def['type'])->where('id', $row->id)
                ->update(['archived_at' => now(), 'edit_version' => $row->edit_version + 1, 'updated_by' => $this->ctx->user->id]);
            Audit::log("{$type}.archived", $type, $row->id, scopeId: $row->scope_id);
            Outbox::publish('record.archived', ['type' => $type, 'id' => $row->id], $type, $row->id);
            $type === 'ownership_interests' && TitleService::syncDerived($this->ctx->workspace->id, (string) $row->subject_type, (string) $row->subject_id);
            $type === 'employments' && \App\Services\EmploymentService::archiveDependents($this->ctx, $row);
            $type === 'institution_rules' && $this->applyInstitutionRules();
        });
    }

    /** A saved, changed or removed institution rule: bring accounts in line and look logos up again. */
    private function applyInstitutionRules(): void
    {
        \App\Services\Integrations\InstitutionRules::applyExisting($this->ctx);
        \App\Services\Media\MediaService::queue($this->ctx);
    }

    /** Serialize with decimal strings and field-level redaction. */
    public function present(array $def, Record $row, bool $full = true): array
    {
        $out = ['id' => $row->id, 'type' => $def['type']];
        if (! ($def['unscoped'] ?? false)) {
            $out['scope_id'] = $row->scope_id;
        }
        $redacted = [];
        foreach ($def['fields'] as $name => $spec) {
            if (! $full && ! in_array($name, $def['list'] ?? [], true)) {
                continue;
            }
            if (! array_key_exists($name, $row->getAttributes())) {
                continue;
            }
            $need = $def['sensitive'][$name] ?? null;
            if ($need && ! $this->ctx->can($need, 'read', $row->scope_id ?? null)) {
                $out[$name] = null;
                $redacted[] = $name;
                continue;
            }
            $out[$name] = $this->presentValue(Registry::field($spec)['type'], $row->getAttribute($name));
        }
        if ($full) {
            foreach ($def['heavy'] ?? [] as $h) {
                if (array_key_exists($h, $row->getAttributes())) {
                    $out[$h] = $row->getAttribute($h);
                }
            }
        }
        $title = $def['title'] ?? null;
        $out['_title'] = $title && isset($out[$title]) ? (string) $out[$title] : null;
        $out['edit_version'] = (int) ($row->edit_version ?? 1);
        $out['created_at'] = optional($row->created_at)->toIso8601String();
        $out['updated_at'] = optional($row->updated_at)->toIso8601String();
        if ($row->getAttribute('archived_at')) {
            $out['archived_at'] = (string) $row->getAttribute('archived_at');
        }
        if ($redacted) {
            $out['_redacted'] = $redacted;
        }

        return $out;
    }

    private function presentValue(string $type, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        if (isset(self::DECIMAL_SCALES[$type])) {
            return Dec::tryNorm($v, self::DECIMAL_SCALES[$type]);
        }

        return match ($type) {
            'd' => substr((string) $v, 0, 10),
            'dt' => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : (string) $v,
            'i', 'y' => (int) $v,
            'b' => (bool) $v,
            default => $v,
        };
    }

    private function listColumns(array $def, string $table): array
    {
        $cols = ['id', 'workspace_id', 'edit_version', 'created_at', 'updated_at', 'archived_at'];
        if (! ($def['unscoped'] ?? false)) {
            $cols[] = 'scope_id';
        }
        foreach ($def['fields'] as $name => $spec) {
            $cols[] = $name;
        }

        return array_map(fn ($c) => $table.'.'.$c, array_unique($cols));
    }

    private function enumAndRefFields(array $def): array
    {
        $out = [];
        foreach ($def['fields'] as $name => $spec) {
            $f = Registry::field($spec);
            if (in_array($f['type'], ['enum', 'ref', 'b', 'y', 'poly'], true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    private function resolveWriteScope(array $def, ?string $scopeId, ?string $dynamicDomain): ?string
    {
        if ($def['unscoped'] ?? false) {
            if (! $this->ctx->canAny($def['domain'], 'write')) {
                throw ApiError::forbidden();
            }

            return null;
        }
        $domain = $def['domain'] === 'dynamic' ? ($dynamicDomain ?: 'governance') : $def['domain'];
        if (! \App\Support\Domains::valid($domain)) {
            throw new ApiError('validation_failed', 'Invalid domain.', 422);
        }
        $writable = $this->ctx->scopeIds($domain, 'write');
        if ($scopeId === null) {
            if (count($writable) === 1) {
                return $writable[0];
            }
            throw new ApiError('validation_failed', 'Choose a privacy scope for this record.', 422, ['scope_id' => ['required']]);
        }
        if (! in_array($scopeId, $writable, true)) {
            throw ApiError::forbidden('You cannot write to that scope.');
        }

        return $scopeId;
    }

    private function assertVersion(Record $row, ?int $ifMatch): void
    {
        if ($ifMatch === null) {
            throw new ApiError('precondition_required', 'If-Match header with the current edit_version is required.', 428);
        }
        if ((int) $row->edit_version !== $ifMatch) {
            throw ApiError::conflict('This record was changed by someone else. Reload and try again.', ['current_version' => (int) $row->edit_version]);
        }
    }

    /** @return array<string,mixed> */
    /** A field required only when its source field is empty (e.g. a debt's balance when no account is linked). */
    private function assertRequiredWithout(array $def, array $input, ?object $row): void
    {
        $filled = fn (string $k) => array_key_exists($k, $input) ? ($input[$k] !== null && $input[$k] !== '') : ($row !== null && $row->{$k} !== null && $row->{$k} !== '');
        foreach ((array) ($def['required_without'] ?? []) as $field => $other) {
            if (! $filled($field) && ! $filled($other)) {
                throw new ApiError('validation_failed', 'Some fields need attention.', 422, [$field => [ucfirst(str_replace('_', ' ', $field)).' is required unless '.str_replace(['_id', '_'], ['', ' '], $other).' is linked.']]);
            }
        }
    }

    private function refreshDerivedBalances(string $type, string $id): void
    {
        if ($type === 'liabilities') {
            \App\Services\LiabilityBalances::refresh(DB::table('liabilities')->find($id));
        } elseif ($type === 'balance_snapshots' && ($acct = DB::table('balance_snapshots')->where('id', $id)->value('account_id'))) {
            \App\Services\LiabilityBalances::refreshForAccount($acct);
        }
    }

    private static array $lengths = [];

    /** VARCHAR lengths per column (MySQL reports them; SQLite doesn't, so tests fall back to 255). */
    private static function columnLengths(string $table): array
    {
        return self::$lengths[$table] ??= collect(\Illuminate\Support\Facades\Schema::getColumns($table))
            ->mapWithKeys(fn ($c) => [$c['name'] => preg_match('/char\((\d+)\)/i', (string) $c['type'], $m) ? (int) $m[1] : null])->filter()->all();
    }

    public function validate(array $def, array $input, bool $creating, ?string $table = null): array
    {
        $rules = [];
        $data = [];
        $lengths = $table ? self::columnLengths($table) : [];
        foreach ($def['fields'] as $name => $spec) {
            $f = Registry::field($spec);
            if ($f['readonly'] || ! array_key_exists($name, $input)) {
                if ($creating && $f['required'] && ! $f['readonly']) {
                    $rules[$name] = ['required'];
                }
                continue;
            }
            $r = [$f['required'] ? 'required' : 'nullable'];
            $r = array_merge($r, match ($f['type']) {
                's' => ['string', 'max:'.(($def['casts'][$name] ?? null) === 'encrypted' ? 255 : min(255, $lengths[$name] ?? 255))],
                't' => ['string', 'max:20000'],
                'i' => ['integer', 'between:-2147483648,2147483647'],
                'y' => ['integer', 'between:1900,2200'],
                'd' => ['date_format:Y-m-d'],
                'dt' => ['date'],
                'b' => ['boolean'],
                'j' => ['array'],
                'cur' => ['string', 'regex:/^[A-Z]{3}$/'],
                'enum' => ['string', 'in:'.implode(',', $f['values'])],
                'ref', 'poly' => ['string', 'size:26'],
                default => isset(self::DECIMAL_SCALES[$f['type']]) ? ['regex:/^-?\d{1,16}(\.\d{1,12})?$/'] : ['string'],
            });
            if (isset($def['patterns'][$name])) {
                $r[] = 'regex:'.$def['patterns'][$name];
            }
            if (isset($def['options'][$name])) {
                $r[] = 'in:'.implode(',', array_keys(Options::LISTS[$def['options'][$name]]));
            }
            $rules[$name] = $r;
            $data[$name] = $input[$name];
        }
        $v = Validator::make($input, $rules);
        if ($v->fails()) {
            throw new ApiError('validation_failed', 'Some fields need attention.', 422, $v->errors()->toArray());
        }
        foreach ($data as $name => $value) {
            $type = Registry::field($def['fields'][$name])['type'];
            if ($value !== null && isset(self::DECIMAL_SCALES[$type])) {
                $data[$name] = Dec::norm((string) $value, self::DECIMAL_SCALES[$type]);
            }
            if ($type === 'f' && $value !== null && (Dec::cmp($data[$name], '0') < 0 || Dec::cmp($data[$name], '1') > 0)) {
                throw new ApiError('validation_failed', 'Fractions must be between 0 and 1.', 422, [$name => ['between 0 and 1']]);
            }
            if ($type === 'r' && $value !== null && Dec::cmp(Dec::abs($data[$name]), '1') > 0) {
                throw new ApiError('validation_failed', 'Rates are stored as decimals (6.5% is 0.065).', 422, [$name => ['must be a decimal rate, e.g. 0.065 for 6.5%']]);
            }
        }

        return $data;
    }

    /** Kind-specific rules from the Taxonomy: required attributes (e.g. a passport's expiry) and formats (a vehicle's VIN). */
    private function assertVariantPatterns(array $def, array $data, ?object $row): void
    {
        $v = $def['variants'] ?? null;
        $kind = $v ? ($data[$v['field']] ?? $row?->{$v['field']} ?? null) : null;
        $kindChanged = $row && array_key_exists($v['field'] ?? '', $data);
        foreach ($kind ? $v['required'][$kind] ?? [] : [] as $name) {
            $value = array_key_exists($name, $data) ? $data[$name] : ($row && ! $kindChanged ? 'kept' : $row?->{$name});
            if ($value === null || $value === '') {
                $label = $v['kinds'][$kind][$name] ?? str_replace('_', ' ', $name);
                throw new ApiError('validation_failed', "{$label} is required for this kind.", 422, [$name => ["{$label} is required."]]);
            }
        }
        foreach ($kind ? $v['patterns'][$kind] ?? [] : [] as $name => [$re, $message]) {
            $value = $data[$name] ?? ($row && array_key_exists($v['field'], $data) ? $row->{$name} : null);
            if ($value !== null && $value !== '' && ! preg_match($re, (string) $value)) {
                throw new ApiError('validation_failed', $message, 422, [$name => [$message]]);
            }
        }
        foreach ($kind ? $v['options'][$kind] ?? [] : [] as $name => $list) {
            $value = $data[$name] ?? null;
            if ($value !== null && $value !== '' && ! isset(Options::LISTS[$list][$value])) {
                throw new ApiError('validation_failed', 'Choose a value from the list.', 422, [$name => ['Choose a value from the list.']]);
            }
        }
    }

    /** Every reference must point at a record in this workspace that the writer can read. */
    /**
     * A reference must fit the record it's on (Registry `ref_filters`, the same rules pickers use to narrow options):
     * e.g. an equity event's tranche belongs to that event's grant. Self-references are refused.
     */
    private function assertRefContext(array $def, array $data, ?object $row): void
    {
        $values = array_merge($row ? (method_exists($row, 'getAttributes') ? $row->getAttributes() : (array) $row) : [], $data);
        foreach ($def['fields'] as $field => $spec) {
            $f = Registry::field($spec);
            if ($f['type'] === 'ref' && $f['ref'] === $def['type'] && $row && ($data[$field] ?? null) === $row->id) {
                throw new ApiError('validation_failed', 'A record can’t refer to itself.', 422, [$field => ['A record can’t refer to itself.']]);
            }
        }
        foreach ($def['ref_filters'] ?? [] as $field => $rules) {
            $value = $values[$field] ?? null;
            $sources = array_map(fn ($p) => explode('.', $p)[0], $rules);
            if ($value === null || $value === '' || (! array_key_exists($field, $data) && ! array_intersect(array_keys($data), $sources))) {
                continue;
            }
            $tdef = Registry::get(Registry::field($def['fields'][$field])['ref']);
            // The referenced id was authorized by assertRefs (when changed) or is already on this record.
            $target = DB::table($tdef['table'] ?? $tdef['type'])->where('workspace_id', $this->ctx->workspace->id)->where('id', $value)->first();
            if (! $target) {
                continue;
            }
            foreach ($rules as $targetField => $path) {
                [$src, $sub] = array_pad(explode('.', $path, 2), 2, null);
                $expect = $values[$src] ?? null;
                if ($expect !== null && $sub !== null) {
                    $sdef = Registry::get(Registry::field($def['fields'][$src])['ref']);
                    $expect = DB::table($sdef['table'] ?? $sdef['type'])->where('workspace_id', $this->ctx->workspace->id)->where('id', $expect)->value($sub);
                }
                if ($expect === null || $expect === '' || ($target->{$targetField} ?? null) === null || (string) $target->{$targetField} === (string) $expect) {
                    continue;
                }
                $msg = 'The selected '.str_replace('_', ' ', preg_replace('/_id$/', '', $field)).' doesn’t match the selected '.str_replace('_', ' ', preg_replace('/_id$/', '', $src)).'.';
                throw new ApiError('validation_failed', $msg, 422, [$field => [$msg]]);
            }
        }
    }

    private function assertRefs(array $def, array $data): void
    {
        foreach ($data as $name => $value) {
            if ($value === null) {
                continue;
            }
            $f = Registry::field($def['fields'][$name]);
            $target = null;
            if ($f['type'] === 'ref') {
                $target = $f['ref'];
            } elseif ($f['type'] === 'poly') {
                $typeField = $def['poly'][$name] ?? null;
                $subjectType = $data[$typeField] ?? null;
                if ($typeField && $subjectType === null) {
                    throw new ApiError('validation_failed', "Set {$typeField} together with {$name}.", 422);
                }
                if (in_array($subjectType, ['class', 'estate', 'will', 'none', 'vehicle'], true)) {
                    continue;
                }
                $target = Registry::SUBJECT_MAP[$subjectType] ?? null;
                if ($subjectType === 'charity') {
                    $target = 'contacts';
                }
            }
            if ($target === null) {
                continue;
            }
            $tdef = Registry::get($target);
            if ($tdef === null || ! $this->query($tdef)->where(($tdef['table'] ?? $target).'.id', $value)->exists()) {
                throw new ApiError('validation_failed', "Referenced record for {$name} was not found.", 422, [$name => ['not found']]);
            }
        }
    }

    private function toColumns(array $def, array $data): array
    {
        $out = [];
        $casts = $this->casts($def);
        foreach ($data as $k => $v) {
            if (($casts[$k] ?? null) === 'array') {
                $out[$k] = $v === null ? null : json_encode($v);
            } elseif (($casts[$k] ?? null) === 'encrypted') {
                $out[$k] = $v === null ? null : encrypt($v, false);
            } elseif (($casts[$k] ?? null) === \App\Casts\Sealed::class) {
                $out[$k] = \App\Support\Confidential::seal($v);
            } elseif (($casts[$k] ?? null) === \App\Casts\SealedJson::class) {
                $out[$k] = \App\Support\Confidential::sealJson($v);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Jobs\JobService;
use App\Services\Auth\StepUp;
use App\Services\Tax\Deductions;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TaxController extends ApiController
{
    public function run(Request $r, JobService $jobs, string $unit): JsonResponse
    {
        $ctx = $this->ctx();
        $u = $ctx->constrain(DB::table('tax_units'), 'tax', 'write', 'tax_year')->where('id', $unit)->whereNull('archived_at')->first();
        if (! $u) {
            throw ApiError::notFound();
        }
        $kind = in_array($r->input('kind'), ['return', 'forecast', 'strategy'], true) ? $r->input('kind') : 'return';
        $overrides = (array) $r->input('overrides', []);
        // Overrides are hypothetical: they mark the run as a scenario and never alter canonical facts.
        if ($overrides && $kind === 'return') {
            $kind = 'strategy';
        }
        $runId = (string) Str::ulid();
        DB::table('tax_runs')->insert(['id' => $runId, 'workspace_id' => $u->workspace_id, 'scope_id' => $u->scope_id, 'tax_unit_id' => $u->id, 'tax_year' => $u->tax_year,
            'scenario' => mb_substr((string) $r->input('scenario', $kind === 'return' ? 'baseline' : 'what-if'), 0, 64), 'kind' => $kind, 'status' => 'pending',
            'created_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        $job = $jobs->enqueue($ctx, 'tax.compute', ['tax_unit_id' => $u->id, 'run_id' => $runId, 'overrides' => $overrides + ($overrides ? ['assumptions' => ['Hypothetical what-if overrides applied']] : [])],
            'tax_run', $runId, $u->scope_id);
        DB::table('tax_runs')->where('id', $runId)->update(['job_id' => $job->id]);

        return response()->json(['data' => ['run_id' => $runId, 'job' => $job->present()]], 202);
    }

    public function show(string $run): JsonResponse
    {
        $r = $this->ctx()->constrain(DB::table('tax_runs'), 'tax', 'read', 'tax_year')->where('id', $run)->first();
        if (! $r) {
            throw ApiError::notFound();
        }
        $dec = fn ($c) => json_decode((string) $c, true);

        return $this->ok(['id' => $r->id, 'tax_unit_id' => $r->tax_unit_id, 'tax_year' => $r->tax_year, 'scenario' => $r->scenario, 'kind' => $r->kind, 'status' => $r->status,
            'summary' => $dec($r->summary), 'lines' => $dec($r->lines), 'issues' => $dec($r->issues), 'rule_packs' => $dec($r->rule_packs), 'engine_version' => $r->engine_version,
            'input_hash' => $r->input_hash, 'reconciliation' => $dec($r->reconciliation), 'reviewer_name' => $r->reviewer_name, 'reviewed_at' => $r->reviewed_at,
            'immutable' => (bool) $r->immutable, 'created_at' => $r->created_at]);
    }

    public function trace(Request $r, string $run): JsonResponse
    {
        $row = $this->ctx()->constrain(DB::table('tax_runs'), 'tax', 'read', 'tax_year')->where('id', $run)->first(['trace', 'input_manifest']);
        if (! $row) {
            throw ApiError::notFound();
        }
        $trace = json_decode((string) $row->trace, true) ?: [];
        if ($node = $r->query('node')) {
            $byNode = collect($trace)->keyBy('node');
            $out = [];
            $queue = [(string) $node];
            while ($queue && count($out) < 60) {
                $n = array_shift($queue);
                if (isset($out[$n]) || ! $byNode->has($n)) {
                    continue;
                }
                $out[$n] = $byNode[$n];
                foreach (array_keys($byNode[$n]['inputs'] ?? []) as $i) {
                    $queue[] = $i;
                }
            }
            $trace = array_values($out);
        }

        return $this->ok(['trace' => $trace, 'inputs' => $r->boolean('with_inputs') ? json_decode((string) $row->input_manifest, true) : null]);
    }

    /** Named professional sign-off makes the run immutable. */
    public function review(Request $r, string $run): JsonResponse
    {
        $this->privileged();
        $ctx = $this->ctx();
        $row = $ctx->constrain(DB::table('tax_runs'), 'tax', 'approve', 'tax_year')->where('id', $run)->first();
        if (! $row || ! in_array($row->status, ['calculated', 'reconciled', 'estimate'], true)) {
            throw ApiError::conflict('Only completed runs can be reviewed.');
        }
        $name = trim((string) $r->input('reviewer_name'));
        if (mb_strlen($name) < 3) {
            throw new ApiError('validation_failed', 'Enter the reviewer\'s full name.');
        }
        DB::table('tax_runs')->where('id', $row->id)->update(['status' => $row->status === 'estimate' ? 'estimate' : 'cpa_reviewed', 'reviewer_name' => $name,
            'reviewed_by' => $ctx->user->id, 'reviewed_at' => now(), 'immutable' => true, 'updated_at' => now()]);
        Audit::log('tax.run_reviewed', 'tax_run', $row->id, ['reviewer' => $name, 'status' => $row->status], scopeId: $row->scope_id);

        return $this->ok(['status' => $row->status === 'estimate' ? 'estimate' : 'cpa_reviewed', 'immutable' => true]);
    }

    /** Compare a run with the signed filed return; neither result is overwritten. */
    public function reconcile(Request $r, string $run): JsonResponse
    {
        $ctx = $this->ctx();
        $row = $ctx->constrain(DB::table('tax_runs'), 'tax', 'write', 'tax_year')->where('id', $run)->first();
        if (! $row) {
            throw ApiError::notFound();
        }
        $filed = (array) $r->input('filed_lines', []);
        $lines = collect(json_decode((string) $row->lines, true) ?: [])->keyBy(fn ($l) => $l['jurisdiction'].'|'.$l['form'].'|'.$l['line']);
        $out = [];
        $allMatch = true;
        foreach ($filed as $key => $value) {
            $calc = $lines[$key]['value'] ?? null;
            $diff = $calc === null ? null : round((float) $value - (float) $calc, 2);
            $match = $diff !== null && abs($diff) <= 1.0;
            $allMatch = $allMatch && $match;
            $out[] = ['line' => $key, 'filed' => (string) $value, 'calculated' => $calc, 'difference' => $diff, 'match' => $match];
        }
        $status = $row->status;
        if ($out && $allMatch && $row->status === 'calculated') {
            $status = 'reconciled';
        }
        DB::table('tax_runs')->where('id', $row->id)->update(['reconciliation' => json_encode(['compared_at' => now()->toIso8601String(), 'lines' => $out, 'all_match' => $allMatch]),
            'status' => $row->immutable ? $row->status : $status, 'updated_at' => now()]);
        Audit::log('tax.run_reconciled', 'tax_run', $row->id, ['all_match' => $allMatch], scopeId: $row->scope_id);

        return $this->ok(['lines' => $out, 'all_match' => $allMatch, 'status' => $status]);
    }

    public function compare(Request $r): JsonResponse
    {
        $ids = array_slice((array) $r->query('runs', []), 0, 4);
        $runs = $this->ctx()->constrain(DB::table('tax_runs'), 'tax', 'read', 'tax_year')->whereIn('id', $ids)->get();
        $all = [];
        foreach ($runs as $run) {
            foreach (json_decode((string) $run->lines, true) ?: [] as $l) {
                $k = $l['jurisdiction'].'|'.$l['form'].'|'.$l['line'];
                $all[$k] ??= ['key' => $k, 'label' => $l['label'], 'values' => []];
                $all[$k]['values'][$run->id] = $l['value'];
            }
        }
        $diff = array_values(array_filter($all, fn ($x) => count(array_unique($x['values'])) > 1 || count($x['values']) < $runs->count()));

        return $this->ok(['runs' => $runs->map(fn ($x) => ['id' => $x->id, 'scenario' => $x->scenario, 'status' => $x->status, 'tax_year' => $x->tax_year]), 'differences' => $diff]);
    }

    public function strategies(Request $r, JobService $jobs, string $unit): JsonResponse
    {
        $u = $this->ctx()->constrain(DB::table('tax_units'), 'tax', 'write', 'tax_year')->where('id', $unit)->first();
        if (! $u) {
            throw ApiError::notFound();
        }

        return $this->accepted($jobs->enqueue($this->ctx(), 'tax.strategies', ['tax_unit_id' => $u->id, 'rank_by' => $r->input('rank_by'),
            'hdhp_covered' => $r->boolean('hdhp_covered'), 'planned_business_purchase' => (string) $r->input('planned_business_purchase', '0')], 'tax_unit', $u->id, $u->scope_id)->present());
    }

    /** Safe-harbor estimated payment plan from the latest forecast. Persists planned installments on request. */
    public function estimates(Request $r, string $unit): JsonResponse
    {
        $ctx = $this->ctx();
        $u = $ctx->constrain(DB::table('tax_units'), 'tax', 'read', 'tax_year')->where('id', $unit)->first();
        if (! $u) {
            throw ApiError::notFound();
        }
        $run = DB::table('tax_runs')->where('tax_unit_id', $u->id)->whereIn('status', ['estimate', 'calculated', 'reconciled', 'cpa_reviewed'])->orderByDesc('created_at')->first();
        if (! $run) {
            throw new ApiError('not_ready', 'Run a tax forecast first.');
        }
        $s = json_decode((string) $run->summary, true);
        $dates = ['US' => [($u->tax_year).'-04-15', ($u->tax_year).'-06-15', ($u->tax_year).'-09-15', ($u->tax_year + 1).'-01-15']];
        $dates['NJ'] = $dates['US'];
        $plan = [];
        foreach (['US' => 'federal', 'NJ' => 'nj'] as $j => $k) {
            if (! isset($s[$k])) {
                continue;
            }
            $required = (float) ($s[$k]['required_annual_payment'] ?? 0);
            $withheld = (float) ($s[$k]['withholding'] ?? 0);
            $paid = (float) DB::table('tax_payments')->where('tax_unit_id', $u->id)->where('jurisdiction', $j)->where('kind', 'estimated')->where('status', 'paid')->sum('amount');
            $remaining = max(0, $required - $withheld - $paid);
            $future = array_values(array_filter($dates[$j], fn ($d) => $d >= now()->toDateString()));
            foreach ($future as $i => $d) {
                $plan[] = ['jurisdiction' => $j, 'due_on' => $d, 'installment' => array_search($d, $dates[$j], true) + 1,
                    'amount' => number_format($future ? $remaining / count($future) : 0, 2, '.', '')];
            }
        }
        if ($r->isMethod('post')) {
            $this->privileged();
            foreach ($plan as $p) {
                $key = ['tax_unit_id' => $u->id, 'jurisdiction' => $p['jurisdiction'], 'kind' => 'estimated', 'installment' => $p['installment'], 'status' => 'planned'];
                $vals = ['due_on' => $p['due_on'], 'amount' => $p['amount'], 'source' => 'derived', 'source_ref' => $run->id, 'value_state' => 'projected', 'updated_at' => now()];
                if (DB::table('tax_payments')->where($key)->exists()) {
                    DB::table('tax_payments')->where($key)->update($vals);
                } else {
                    DB::table('tax_payments')->insert($key + $vals + ['id' => (string) Str::ulid(), 'workspace_id' => $u->workspace_id, 'scope_id' => $u->scope_id,
                        'created_at' => now(), 'edit_version' => 1]);
                }
            }
        }

        return $this->ok(['run_id' => $run->id, 'run_status' => $run->status, 'plan' => $plan,
            'note' => 'Installments meet the lower of 90% current-year or 100/110% prior-year tax (federal) and NJ safe harbors, net of projected withholding.']);
    }

    /** A form entered or corrected by hand feeds calculations only after someone approves its boxes. */
    public function approveDocument(string $document): JsonResponse
    {
        $ctx = $this->ctx();
        $d = $ctx->constrain(DB::table('tax_documents'), 'tax', 'write', 'tax_year')->where('id', $document)->whereNull('archived_at')->first();
        if (! $d) {
            throw ApiError::notFound();
        }
        if ($d->status === 'approved') {
            throw ApiError::conflict('This form is already approved.');
        }
        $boxes = json_decode((string) $d->boxes, true) ?: [];
        $required = match ($d->form) {
            'W-2', 'W-2c' => ['box1', 'box2'],
            '1099-DIV' => ['box1a'],
            '1099-INT', '1098', '1099-R', '1099-G' => ['box1'],
            '1099-B' => ['transactions'],
            default => [],
        };
        $missing = array_values(array_filter($required, fn ($k) => ! isset($boxes[$k]) || $boxes[$k] === ''));
        if ($missing) {
            throw new ApiError('validation_failed', 'Fill in '.implode(', ', $missing).' before approving.', 422, ['boxes' => $missing]);
        }
        DB::table('tax_documents')->where('id', $d->id)->update(['status' => 'approved', 'updated_by' => $ctx->user->id, 'updated_at' => now(), 'edit_version' => $d->edit_version + 1]);
        Audit::log('tax_document.approved', 'tax_document', $d->id, ['form' => $d->form, 'tax_year' => $d->tax_year], scopeId: $d->scope_id);

        return $this->ok(['status' => 'approved']);
    }

    public function deductions(Request $r): JsonResponse
    {
        $year = max(2000, min(2100, (int) ($r->query('year') ?: now()->year)));
        $unit = $this->ctx()->constrain(DB::table('tax_units'), 'tax', 'read', 'tax_year')->where('tax_year', $year)->whereNull('archived_at')->value('id');

        return $this->ok(Deductions::summary($this->ctx(), $year, $unit, $r->query('kind') === 'income' ? 'income' : 'deduction') + ['tax_unit_id' => $unit]
            + ($r->query('kind') === 'income' ? ['qualified_share' => Deductions::qualifiedShare($this->ctx(), $year)]
                : ['on_return' => $unit ? (new \App\Services\EarningsOverviewService($this->ctx()))->latestReductions($unit) : null]));
    }

    /** Donated goods for a year, valued item by item, with the Form 8283 checks. */
    public function donations(Request $r): JsonResponse
    {
        if (! $this->ctx()->canAny('tax')) {
            throw ApiError::forbidden();
        }

        return $this->ok((new \App\Services\Tax\Donations($this->ctx()))->year(max(2000, min(2100, (int) ($r->query('year') ?: now()->year)))));
    }

    public function saveDonation(Request $r, ?string $donation = null): JsonResponse
    {
        $d = $this->validated($r, [
            'scope_id' => 'nullable|string|size:26', 'donated_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'charity_name' => 'required|string|max:160',
            'charity_address' => 'nullable|string|max:255', 'acknowledgment' => 'nullable|boolean', 'how_acquired' => 'nullable|in:purchase,gift,inheritance,exchange',
            'acquired_on' => 'nullable|string|max:24', 'cost_basis' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'], 'appraisal' => 'nullable|boolean', 'notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1|max:200', 'items.*.category' => 'nullable|string|max:60', 'items.*.item' => 'required|string|max:120',
            'items.*.condition' => 'required|in:'.implode(',', array_keys(\App\Services\Tax\Donations::CONDITIONS)),
            'items.*.quantity' => 'required|integer|min:1|max:10000', 'items.*.unit_value' => ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/'],
        ]);

        return $this->ok((new \App\Services\Tax\Donations($this->ctx()))->save($d, $donation, $donation ? $this->ifMatch($r) : null), $donation ? 200 : 201);
    }

    public function removeDonation(string $donation): JsonResponse
    {
        (new \App\Services\Tax\Donations($this->ctx()))->archive($donation);

        return $this->ok(['archived' => true]);
    }

    /** Standard vs itemized election for a tax unit; "auto" lets every run pick the lower-tax option. */
    public function deductionElection(Request $r, string $unit): JsonResponse
    {
        $ctx = $this->ctx();
        $u = $ctx->constrain(DB::table('tax_units'), 'tax', 'write', 'tax_year')->where('id', $unit)->whereNull('archived_at')->first();
        if (! $u) {
            throw ApiError::notFound();
        }
        $d = $this->validated($r, ['election' => 'required|in:auto,standard,itemized']);
        $rs = new \App\Resources\ResourceService($ctx);
        $row = DB::table('tax_inputs')->where('tax_unit_id', $u->id)->where('key', 'itemized.election')->whereNull('archived_at')->first();
        $data = ['value' => ['election' => $d['election']], 'label' => 'Deduction election', 'jurisdiction' => 'US'];
        $row ? $rs->update('tax_inputs', $row->id, $data, (int) $row->edit_version)
            : $rs->create('tax_inputs', $data + ['tax_unit_id' => $u->id, 'key' => 'itemized.election', 'scope_id' => $u->scope_id]);

        return $this->ok(['election' => $d['election']]);
    }

    /** Tax › Income: the share of dividends treated as qualified until the 1099-DIV arrives (null = derive it). */
    public function saveQualifiedShare(Request $r): JsonResponse
    {
        if (! $this->ctx()->canAny('tax', 'write')) {
            throw ApiError::forbidden();
        }
        $d = $this->validated($r, ['share' => 'nullable|numeric|between:0,1']);
        $ws = \App\Models\Workspace::find($this->ctx()->workspace->id);
        $s = (array) ($ws->settings ?? []);
        if (($d['share'] ?? null) === null) {
            unset($s['dividend_qualified_share']);
        } else {
            $s['dividend_qualified_share'] = round((float) $d['share'], 4);
        }
        DB::table('workspaces')->where('id', $ws->id)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        Audit::log('tax.qualified_share_saved', 'workspace', $ws->id, ['share' => $d['share'] ?? null]);

        return $this->ok(['qualified_share' => Deductions::qualifiedShare($this->ctx(), (int) now()->format('Y'))]);
    }

    public function saveDeductionMap(Request $r): JsonResponse
    {
        if (! $this->ctx()->canAny('tax', 'write')) {
            throw ApiError::forbidden();
        }
        $map = (array) $r->input('map', []);
        $allowed = array_merge(array_keys(Deductions::BUCKETS), ['none', '', null]);
        foreach ($map as $cat => $bucket) {
            if (! is_string($cat) || mb_strlen($cat) > 96 || ! in_array($bucket, $allowed, true)) {
                throw new ApiError('validation_failed', 'Choose a deduction type (or none) for each category.', 422, ['map' => [$cat]]);
            }
        }

        return $this->ok(Deductions::saveMap($this->ctx(), $map));
    }

    /** Exclude or include a transaction, move it, or override the amount that counts; choices survive re-syncs. */
    public function updateDeductionItem(Request $r, string $item): JsonResponse
    {
        $ctx = $this->ctx();
        $row = $ctx->constrain(DB::table('deductible_items'), 'tax', 'write')->where('id', $item)->whereNull('archived_at')->first();
        if (! $row) {
            throw ApiError::notFound();
        }
        $ifMatch = $r->header('If-Match');
        if ($ifMatch !== null && (int) trim($ifMatch, '"W/') !== (int) $row->edit_version) {
            throw ApiError::conflict('This item was changed elsewhere (or re-synced). Reload and try again.', ['current_version' => (int) $row->edit_version]);
        }
        $manual = Deductions::isManual($row->external_id);
        $d = $this->validated($r, ['status' => 'nullable|in:included,excluded', 'bucket' => 'nullable|in:'.implode(',', array_keys(Deductions::BUCKETS)), 'notes' => 'nullable|string|max:1000',
            'amount_override' => 'nullable|numeric|min:-10000000|max:10000000']
            + ($manual ? ['posted_on' => 'sometimes|date', 'amount' => 'sometimes|numeric|min:-10000000|max:10000000', 'merchant' => 'sometimes|string|max:255', 'description' => 'nullable|string|max:255'] : []));
        $vals = array_filter(['status' => $d['status'] ?? null, 'bucket' => $d['bucket'] ?? null], fn ($v) => $v !== null)
            + (array_key_exists('notes', $d) ? ['notes' => $d['notes']] : []);
        if (array_key_exists('amount_override', $d) && ! $manual) {
            $o = $d['amount_override'] === null || $d['amount_override'] === '' ? null : Dec::norm((string) $d['amount_override']);
            $vals['amount_override'] = $o !== null && Dec::cmp($o, Dec::norm((string) $row->amount)) === 0 ? null : $o;
        }
        if ($manual) {
            foreach (['merchant', 'description'] as $k) {
                array_key_exists($k, $d) && $vals[$k] = $d[$k];
            }
            isset($d['amount']) && $vals['amount'] = Dec::norm((string) $d['amount']);
            isset($d['posted_on']) && $vals += ['posted_on' => $d['posted_on'], 'tax_year' => (int) substr($d['posted_on'], 0, 4)];
        }
        if (isset($vals['bucket']) && $vals['bucket'] !== $row->bucket) {
            $vals['bucket_source'] = 'manual';
        }
        DB::table('deductible_items')->where('id', $row->id)->update($vals + ['updated_by' => $ctx->user->id, 'updated_at' => now(), 'edit_version' => $row->edit_version + 1]);
        Audit::log('deductible_item.updated', 'deductible_item', $row->id, ['fields' => array_keys($vals)], scopeId: $row->scope_id);

        return $this->ok(['id' => $row->id, 'edit_version' => $row->edit_version + 1] + $vals);
    }

    /** Add spending the aggregator doesn't have (a cash gift, an out-of-network bill paid by check). */
    public function createDeductionItem(Request $r): JsonResponse
    {
        $ctx = $this->ctx();
        $d = $this->validated($r, ['bucket' => 'required|in:'.implode(',', array_keys(Deductions::BUCKETS)), 'posted_on' => 'required|date', 'amount' => 'required|numeric|min:-10000000|max:10000000',
            'merchant' => 'required|string|max:255', 'description' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:1000', 'scope_id' => 'nullable|string|size:26']);
        $year = (int) substr($d['posted_on'], 0, 4);
        $scope = $d['scope_id'] ?? $ctx->constrain(DB::table('tax_units'), 'tax', 'write', 'tax_year')->where('tax_year', $year)->whereNull('archived_at')->value('scope_id')
            ?? $ctx->constrain(DB::table('tax_units'), 'tax', 'write', 'tax_year')->whereNull('archived_at')->orderByDesc('tax_year')->value('scope_id')
            ?? $ctx->constrain(DB::table('deductible_items'), 'tax', 'write', 'tax_year')->whereNull('archived_at')->orderByDesc('posted_on')->value('scope_id');
        if (! $scope || ! $ctx->can('tax', 'write', $scope, $year)) {
            throw new ApiError('validation_failed', 'Set up a tax return first, or choose a scope you can edit.', 422, ['scope_id' => ['Required.']]);
        }
        $id = (string) Str::ulid();
        DB::table('deductible_items')->insert(['id' => $id, 'workspace_id' => $ctx->workspace->id, 'scope_id' => $scope, 'tax_year' => $year, 'bucket' => $d['bucket'], 'bucket_source' => 'manual',
            'status' => 'included', 'posted_on' => $d['posted_on'], 'amount' => Dec::norm((string) $d['amount']), 'merchant' => $d['merchant'], 'description' => $d['description'] ?? null,
            'notes' => $d['notes'] ?? null, 'external_id' => 'manual:'.$id, 'created_by' => $ctx->user->id, 'updated_by' => $ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
        Audit::log('deductible_item.created', 'deductible_item', $id, ['bucket' => $d['bucket']], scopeId: $scope);

        return $this->ok(['id' => $id], 201);
    }

    /** Delete an item you added by hand; synced transactions are excluded instead. */
    public function removeDeductionItem(string $item): JsonResponse
    {
        $ctx = $this->ctx();
        $row = $ctx->constrain(DB::table('deductible_items'), 'tax', 'write')->where('id', $item)->whereNull('archived_at')->first();
        if (! $row) {
            throw ApiError::notFound();
        }
        if (! Deductions::isManual($row->external_id)) {
            throw new ApiError('validation_failed', 'Synced transactions can be excluded but not deleted; change them in Monarch and re-sync.', 422);
        }
        DB::table('deductible_items')->where('id', $row->id)->update(['archived_at' => now(), 'updated_by' => $ctx->user->id, 'updated_at' => now(), 'edit_version' => $row->edit_version + 1]);
        Audit::log('deductible_item.archived', 'deductible_item', $row->id, scopeId: $row->scope_id);

        return $this->ok(['id' => $row->id]);
    }

    public function packs(): JsonResponse
    {
        return $this->ok(DB::table('tax_rule_packs')->orderByDesc('tax_year')->orderBy('jurisdiction')->get()->map(fn ($p) => ['summary' => json_decode((string) $p->summary, true)] + (array) $p));
    }

    /** Named reviewer approval of a rule pack release (enables "calculated" status). Platform administrators only. */
    public function approvePack(Request $r, string $pack): JsonResponse
    {
        $this->privileged();
        $ctx = $this->ctx();
        if (! $ctx->isAdministrator() || ! $ctx->canAny('tax', 'approve')) {
            throw ApiError::forbidden('Rule pack approval requires an administrator with tax approval rights.');
        }
        $name = trim((string) $r->input('reviewer_name'));
        $note = trim((string) $r->input('note'));
        if (mb_strlen($name) < 3 || mb_strlen($note) < 10) {
            throw new ApiError('validation_failed', 'Record the reviewer name and what was verified (parity fixtures, form lines).');
        }
        $p = DB::table('tax_rule_packs')->find($pack);
        if (! $p) {
            throw ApiError::notFound();
        }
        DB::table('tax_rule_packs')->where('jurisdiction', $p->jurisdiction)->where('tax_year', $p->tax_year)->where('status', 'approved')->update(['status' => 'superseded']);
        DB::table('tax_rule_packs')->where('id', $p->id)->update(['status' => 'approved', 'reviewer_name' => $name, 'approval_note' => $note, 'approved_by' => $ctx->user->id, 'approved_at' => now()]);
        Audit::log('tax.pack_approved', 'tax_rule_pack', $p->id, ['jurisdiction' => $p->jurisdiction, 'year' => $p->tax_year, 'version' => $p->version, 'hash' => substr($p->content_hash, 0, 16)]);

        return $this->ok(['approved' => true]);
    }

    public function decideStrategy(Request $r, string $strategy): JsonResponse
    {
        $ctx = $this->ctx();
        $s = $ctx->constrain(DB::table('tax_strategies'), 'tax', 'write', 'tax_year')->where('id', $strategy)->first();
        if (! $s) {
            throw ApiError::notFound();
        }
        $status = (string) $r->input('status');
        if (! in_array($status, ['reviewing', 'accepted', 'declined', 'implemented'], true)) {
            throw new ApiError('validation_failed', 'Invalid decision.');
        }
        DB::table('tax_strategies')->where('id', $s->id)->update(['status' => $status, 'professional_feedback' => $r->input('professional_feedback', $s->professional_feedback),
            'updated_by' => $ctx->user->id, 'updated_at' => now(), 'edit_version' => $s->edit_version + 1]);
        Audit::log('tax.strategy_decided', 'tax_strategy', $s->id, ['status' => $status], scopeId: $s->scope_id);

        return $this->ok(['status' => $status]);
    }
}

<?php

namespace App\Services\Valuation;

use App\Jobs\JobService;
use App\Resources\Taxonomy;
use App\Services\Assets\AssetSpecsService;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Confidential;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Asset valuation engine: what an asset is worth today and how its value is expected to change.
 *
 * - Today's value: the latest accepted valuation (appraisal, owner value or AI estimate), else the per-kind baseline
 *   curve from cost and purchase date, else cost.
 * - Yearly rate: set by the owner, else from the latest AI estimate, else the kind's default (AssetCurves).
 * - AI estimates run only in the `asset.revalue` job (never in a web request) and are stored as accepted market
 *   valuations (method `model`) unless a recent appraisal or owner value exists, which they never displace.
 *
 * Planning estimates: projections use floats. Only descriptive attributes leave the system (see facts()).
 */
final class AssetValuationService
{
    /** Attributes sent to the valuer (labelled per kind). Never: name, description, serials, plates, registration, location, owners. */
    private const FACT_FIELDS = ['make', 'model', 'model_year', 'materials', 'dimensions', 'condition', 'quantity', 'color', 'odometer', 'odometer_as_of', 'engine_hours', 'length_ft'];

    public function __construct(private readonly AccessContext $ctx, private readonly ?AssetValuer $valuer = null) {}

    private function valuer(): AssetValuer
    {
        return $this->valuer ?? app(AssetValuer::class);
    }

    /** Current value, range, rate, history and a 20-year projection for one asset. */
    public function profile(string $id): array
    {
        $a = $this->asset($id, 'read');
        $current = $this->latest($a->id);
        $rate = $this->rate($a);
        $baseline = AssetCurves::baseline($a->kind, $a->cost, $a->acquired_on, null, $rate['source'] === 'default' ? null : $rate['rate']);
        [$value, $basis] = match (true) {
            $current !== null => [Dec::norm($current->value), $current->method === 'model' ? 'ai_estimate' : $current->method],
            $baseline !== null => [$baseline['value'], 'baseline'],
            $a->cost !== null => [Dec::norm($a->cost), 'cost'],
            default => [null, 'missing'],
        };
        $history = DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', 'asset')->where('subject_id', $a->id)
            ->whereIn('status', ['accepted', 'proposed'])->whereNull('archived_at')->orderBy('as_of')->get()
            ->map(fn ($v) => ['id' => $v->id, 'as_of' => $v->as_of, 'value' => Dec::norm($v->value), 'low' => $v->low !== null ? Dec::norm($v->low) : null,
                'high' => $v->high !== null ? Dec::norm($v->high) : null, 'purpose' => $v->purpose, 'method' => $v->method, 'status' => $v->status,
                'source' => $v->source, 'confidence' => $v->confidence !== null ? (float) $v->confidence : null])->values()->all();
        $proposed = collect($history)->where('status', 'proposed')->where('method', 'model')->last();

        return [
            'asset_id' => $a->id, 'kind' => $a->kind, 'supported' => AssetCurves::supported($a->kind),
            'value' => $value, 'basis' => $basis, 'as_of' => $current->as_of ?? now()->toDateString(),
            'low' => $current?->low !== null && $current !== null ? Dec::norm($current->low) : null, 'high' => $current?->high !== null && $current !== null ? Dec::norm($current->high) : null,
            'confidence' => $current?->confidence !== null && $current !== null ? (float) $current->confidence : null,
            'rationale' => $current ? Confidential::open($current->rationale) : null, 'source' => $current->source ?? null,
            'cost' => $a->cost !== null ? Dec::norm($a->cost) : null, 'acquired_on' => $a->acquired_on,
            'baseline' => $baseline, 'rate' => $rate,
            'projection' => $value !== null ? AssetCurves::project((float) $value, $rate['rate'], 20, $a->kind, $a->cost !== null ? (float) $a->cost : null) : [],
            'history' => $history, 'proposed' => $proposed,
            'ai' => ['enabled' => $this->valuer()->available(), 'last_run' => $a->auto_valued_at, 'error' => $a->auto_value_error,
                'refresh_days' => (int) config('legacy.asset_valuation.refresh_days'),
                'pending' => DB::table('compute_jobs')->where('workspace_id', $this->ctx->workspace->id)->where('type', 'asset.revalue')->whereIn('status', ['queued', 'leased', 'retryable'])
                    ->where(fn ($q) => $q->where('subject_id', $a->id)->orWhereNull('subject_id'))->exists()],
            'note' => 'Planning estimate. AI estimates come from the model\'s knowledge of resale markets, not live listings; an appraisal or your own value always takes precedence.',
        ];
    }

    /** Set (or clear, with null) the owner's expected yearly change. */
    public function setRate(string $id, ?float $rate, ?string $note): array
    {
        $a = $this->asset($id, 'write');
        if ($rate !== null && ($rate < -0.6 || $rate > 0.5)) {
            throw new ApiError('validation_failed', 'Use a yearly change between −60% and +50%.', 422, ['rate' => ['out of range']]);
        }
        DB::table('assets')->where('id', $a->id)->update(['value_rate' => $rate, 'value_rate_source' => $rate === null ? null : 'owner',
            'value_rate_note' => $rate === null ? null : ($note ? mb_substr($note, 0, 500) : null), 'edit_version' => $a->edit_version + 1, 'updated_by' => $this->ctx->user->id, 'updated_at' => now()]);
        Audit::log('assets.value_rate_set', 'assets', $a->id, ['rate' => $rate], scopeId: $a->scope_id);

        return $this->profile($a->id);
    }

    /** Accept an AI estimate that was held back because a recent appraisal exists. */
    public function acceptProposed(string $id, string $valuationId): array
    {
        $a = $this->asset($id, 'write');
        $n = DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('id', $valuationId)->where('subject_type', 'asset')->where('subject_id', $a->id)
            ->where('status', 'proposed')->update(['status' => 'accepted', 'accepted_by' => $this->ctx->user->id, 'accepted_at' => now(), 'updated_at' => now()]);
        if (! $n) {
            throw ApiError::notFound();
        }
        Audit::log('valuations.accepted', 'valuations', $valuationId, ['subject' => 'asset'], scopeId: $a->scope_id);

        return $this->profile($a->id);
    }

    // ------------------------------------------------------------ AI (background job only)

    /** Assets due for an automatic estimate: supported kinds, never valued or older than the refresh window. */
    public function due(int $limit = 25): array
    {
        if (! $this->ctx->canAny('assets', 'write')) {
            return [];
        }

        return $this->ctx->constrain(DB::table('assets'), 'assets', 'write')->whereNull('archived_at')->where('status', 'owned')
            ->whereIn('kind', array_keys(AssetCurves::KINDS))
            ->where(fn ($q) => $q->whereNull('auto_valued_at')->orWhere('auto_valued_at', '<', now()->subDays((int) config('legacy.asset_valuation.refresh_days'))))
            ->orderBy('auto_valued_at')->limit($limit)->get()->all();
    }

    /** @return array{status: string, value?: string} */
    public function revalue(object $a): array
    {
        $mark = fn (?string $error) => DB::table('assets')->where('id', $a->id)->update(['auto_valued_at' => now(), 'auto_value_error' => $error]);
        if (! AssetCurves::supported($a->kind)) {
            $mark('This kind of asset is not valued automatically.');

            return ['status' => 'unsupported'];
        }
        $valuer = $this->valuer();
        if (! $valuer->available()) {
            return ['status' => 'disabled'];
        }
        try {
            $est = $valuer->estimate($this->facts($a));
        } catch (\Throwable $e) {
            report($e);
            $mark('The estimate could not be completed; it will be retried.');
            DB::table('assets')->where('id', $a->id)->update(['auto_valued_at' => now()->subDays(max(0, (int) config('legacy.asset_valuation.refresh_days') - 1))]);

            return ['status' => 'failed'];
        }
        if ($est === null) {
            $mark('Add the make, model, year or materials so it can be valued.');

            return ['status' => 'insufficient'];
        }
        $today = now()->toDateString();
        $manual = DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', 'asset')->where('subject_id', $a->id)
            ->where('purpose', 'market')->where('status', 'accepted')->where('method', '!=', 'model')->whereNull('archived_at')
            ->where('as_of', '>=', now()->subDays((int) config('legacy.asset_valuation.respect_manual_days'))->toDateString())->exists();
        $status = $manual ? 'proposed' : 'accepted';
        $vals = ['purpose' => 'market', 'value' => Dec::norm($est['value']), 'low' => Dec::norm($est['low']), 'high' => Dec::norm($est['high']), 'currency' => 'USD',
            'as_of' => $today, 'method' => 'model', 'source' => mb_substr($valuer->name(), 0, 255), 'confidence' => $est['confidence'], 'status' => $status,
            'accepted_by' => $status === 'accepted' ? $this->ctx->user->id : null, 'accepted_at' => $status === 'accepted' ? now() : null,
            'rationale' => Confidential::seal($est['rationale']), 'updated_at' => now()];
        DB::transaction(function () use ($a, $today, $vals, $est) {
            $same = DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', 'asset')->where('subject_id', $a->id)
                ->where('method', 'model')->where('as_of', $today)->whereNull('archived_at')->first();
            if ($same) {
                DB::table('valuations')->where('id', $same->id)->update($vals + ['edit_version' => $same->edit_version + 1]);
            } else {
                DB::table('valuations')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $a->workspace_id, 'scope_id' => $a->scope_id, 'subject_type' => 'asset',
                    'subject_id' => $a->id, 'created_by' => $this->ctx->user->id, 'created_at' => now(), 'edit_version' => 1]);
            }
            $set = ['auto_valued_at' => now(), 'auto_value_error' => null];
            if ($a->value_rate_source !== 'owner') {
                $set += ['value_rate' => $est['annual_rate'], 'value_rate_source' => 'ai', 'value_rate_note' => null];
            }
            DB::table('assets')->where('id', $a->id)->update($set);
        });
        Audit::log('assets.valued', 'assets', $a->id, ['method' => 'model', 'status' => $status], scopeId: $a->scope_id);

        return ['status' => $status, 'value' => Dec::norm($est['value'])];
    }

    /**
     * What the valuer sees: kind, the descriptive attributes under their kind-specific labels, and the purchase price and
     * month. Identifying details stay here.
     */
    public function facts(object $a): array
    {
        $labels = Taxonomy::ASSETS['kinds'][$a->kind] ?? [];
        $out = ['kind' => str_replace('_', ' ', $a->kind)];
        foreach (self::FACT_FIELDS as $f) {
            $v = $a->{$f} ?? null;
            if ($v !== null && $v !== '' && (isset($labels[$f]) || in_array($f, ['condition', 'quantity'], true))) {
                $out[$labels[$f] ?? str_replace('_', ' ', $f)] = is_string($v) ? mb_substr($v, 0, 120) : $v;
            }
        }
        // Vehicle/boat specifics (trim, drivetrain, engine, options…) as the owner recorded them.
        foreach (AssetSpecsService::decodeJson($a->specs ?? null) as $k => $v) {
            $label = Taxonomy::ASSET_SPECS[$a->kind][$k][0] ?? ($k === 'options' ? 'options & packages' : null);
            if ($label !== null && $v !== null && $v !== '' && $v !== []) {
                $out[$label] = $v;
            }
        }
        if ($a->cost !== null) {
            $out['purchase price (USD)'] = (float) $a->cost;
        }
        // The insurance track's retail/replacement figure anchors resale better than the purchase price alone.
        if ($iv = InsuredValue::for($a->workspace_id, 'asset', $a->id)) {
            $out[($iv['purpose'] === 'insurance' ? 'insurance appraisal' : 'retail / replacement price').' (USD, '.substr($iv['as_of'], 0, 7).')'] = (float) $iv['value'];
        }
        // Box and papers: which kinds of documents are on file (never their contents, numbers or titles).
        $docs = DB::table('document_links as l')->join('documents as d', 'd.id', '=', 'l.document_id')->where('l.workspace_id', $a->workspace_id)
            ->where('l.subject_type', 'asset')->where('l.subject_id', $a->id)->whereNull('l.archived_at')->whereNull('d.archived_at')->pluck('d.doc_type')->unique()->all();
        $papers = array_values(array_intersect_key(['certificate' => 'certificate of authenticity', 'receipt' => 'original receipt', 'invoice' => 'original invoice',
            'appraisal' => 'appraisal', 'warranty' => 'warranty card', 'title' => 'title'], array_flip($docs)));
        if ($papers) {
            $out['documentation on file'] = implode(', ', $papers);
        }
        if ($a->acquired_on) {
            $out['purchased'] = substr((string) $a->acquired_on, 0, 7);
        }

        return $out;
    }

    /**
     * Queue estimates: one asset (Re-value), or a batch of those due. Deduplicated; never fails the caller.
     */
    public static function queue(AccessContext $ctx, ?string $assetId = null, bool $scheduled = false): ?array
    {
        try {
            $pending = DB::table('compute_jobs')->where('workspace_id', $ctx->workspace->id)->where('type', 'asset.revalue')->whereIn('status', ['queued', 'leased', 'retryable'])
                ->where(fn ($q) => $assetId ? $q->where('subject_id', $assetId) : $q->whereNull('subject_id'))->exists();
            if ($pending) {
                return null;
            }
            $job = app(JobService::class)->enqueue($ctx, 'asset.revalue', array_filter(['asset_id' => $assetId, 'scheduled' => $scheduled ?: null]), $assetId ? 'asset' : null, $assetId, null, $assetId ? 120 : 200);

            return ['id' => $job->id, 'type' => $job->type, 'status' => $job->status];
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    // ------------------------------------------------------------ helpers

    public function asset(string $id, string $action): object
    {
        return Str::isUlid($id) ? ($this->ctx->constrain(DB::table('assets'), 'assets', $action)->whereNull('archived_at')->where('id', $id)->first() ?? throw ApiError::notFound())
            : throw ApiError::notFound();
    }

    private function latest(string $assetId): ?object
    {
        return DB::table('valuations')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', 'asset')->where('subject_id', $assetId)
            ->where('purpose', 'market')->where('status', 'accepted')->where('as_of', '<=', now()->toDateString())->whereNull('archived_at')
            ->orderByDesc('as_of')->orderByDesc('created_at')->first();
    }

    /** @return array{rate: float, source: string, note: ?string} */
    public function rate(object $a): array
    {
        if ($a->value_rate !== null) {
            return ['rate' => (float) $a->value_rate, 'source' => (string) ($a->value_rate_source ?: 'owner'), 'note' => $a->value_rate_note ?: null];
        }

        return ['rate' => AssetCurves::defaultRate($a->kind) ?? 0.0, 'source' => 'default', 'note' => AssetCurves::note($a->kind)];
    }
}

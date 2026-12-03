<?php

namespace App\Services\Assets;

use App\Jobs\JobService;
use App\Resources\Taxonomy;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Vehicle and boat specifics (trim, drivetrain, engine, options…) with VIN decoding (NHTSA) and HIN decoding (local),
 * and an AI catalog of the trims and options offered for the make/model/year. Specs feed the valuation engine.
 */
final class AssetSpecsService
{
    public const KINDS = ['vehicle', 'boat'];

    private const MAX_OPTIONS = 60;

    public function __construct(private readonly AccessContext $ctx, private readonly ?AssetCatalogSource $catalog = null) {}

    public function show(string $id): array
    {
        $a = $this->asset($id, 'read');
        $fields = [];
        foreach (Taxonomy::ASSET_SPECS[$a->kind] as $key => [$label, $type, $options]) {
            $fields[] = ['key' => $key, 'label' => $label, 'type' => $type, 'options' => $options];
        }
        $seesId = $this->ctx->can('identity', 'read', $a->scope_id);
        $source = $this->catalog ?? app(AssetCatalogSource::class);

        return [
            'asset_id' => $a->id, 'kind' => $a->kind, 'edit_version' => (int) $a->edit_version,
            'core' => ['make' => $a->make, 'model' => $a->model, 'model_year' => $a->model_year !== null ? (int) $a->model_year : null,
                'length_ft' => $a->length_ft !== null ? (float) $a->length_ft : null, 'odometer' => $a->odometer !== null ? (int) $a->odometer : null,
                'engine_hours' => $a->engine_hours !== null ? (int) $a->engine_hours : null],
            'fields' => $fields, 'specs' => self::decodeJson($a->specs), 'catalog' => self::decodeJson($a->specs_catalog) ?: null, 'catalog_at' => $a->specs_catalog_at,
            'vin' => $a->kind === 'vehicle' ? ['present' => $seesId && $a->serial_number !== null && $a->serial_number !== '', 'valid' => $seesId && VinDecoder::valid(strtoupper((string) $a->serial_number))] : null,
            'hin' => $a->kind === 'boat' && $seesId ? HinDecoder::decode($a->serial_number) : null,
            'ai' => ['enabled' => $source->available(), 'pending' => DB::table('compute_jobs')->where('workspace_id', $this->ctx->workspace->id)->where('type', 'asset.catalog')
                ->where('subject_id', $a->id)->whereIn('status', ['queued', 'leased', 'retryable'])->exists()],
        ];
    }

    /** Save specs and the core identity (make, model, year…) together, with optimistic concurrency. */
    public function update(string $id, ?int $version, array $in): array
    {
        $a = $this->asset($id, 'write');
        if ($version !== (int) $a->edit_version) {
            throw ApiError::conflict('This asset changed. Reload and try again.');
        }
        $set = [];
        foreach (['make' => 80, 'model' => 120] as $f => $max) {
            if (array_key_exists($f, $in)) {
                $set[$f] = ($v = trim((string) $in[$f])) === '' ? null : mb_substr($v, 0, $max);
            }
        }
        foreach (['model_year' => [1900, (int) date('Y') + 2], 'odometer' => [0, 5_000_000], 'engine_hours' => [0, 500_000]] as $f => [$lo, $hi]) {
            if (array_key_exists($f, $in)) {
                $set[$f] = self::int($in[$f], $lo, $hi, $f);
            }
        }
        if (array_key_exists('length_ft', $in)) {
            $set['length_ft'] = $in['length_ft'] === null || $in['length_ft'] === '' ? null : self::num($in['length_ft'], 1, 500, 'length_ft');
        }
        if (array_key_exists('specs', $in)) {
            $set['specs'] = json_encode(self::cleanSpecs($a->kind, (array) $in['specs']), JSON_UNESCAPED_UNICODE);
        }
        if (! $set) {
            return $this->show($a->id);
        }
        DB::table('assets')->where('id', $a->id)->update($set + ['edit_version' => $a->edit_version + 1, 'updated_by' => $this->ctx->user->id, 'updated_at' => now()]);
        Audit::log('assets.specs_updated', 'assets', $a->id, ['fields' => array_keys($set)], scopeId: $a->scope_id);

        return $this->show($a->id);
    }

    /** Decode the vehicle's VIN with NHTSA (a proposal; nothing is saved). */
    public function decodeVin(string $id, VinDecoder $decoder): array
    {
        $a = $this->asset($id, 'write');
        if ($a->kind !== 'vehicle') {
            throw new ApiError('validation_failed', 'Only vehicles have a VIN to decode.', 422);
        }
        if (! $this->ctx->can('identity', 'read', $a->scope_id)) {
            throw ApiError::notFound();
        }
        $vin = strtoupper(trim((string) $a->serial_number));
        if (! VinDecoder::valid($vin)) {
            throw new ApiError('validation_failed', 'Add the 17-character VIN to this vehicle first.', 422, ['serial_number' => ['invalid']]);
        }
        $key = 'vin-decode:'.$this->ctx->user->id;
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw new ApiError('rate_limited', 'Too many VIN lookups; wait a minute.', 429);
        }
        RateLimiter::hit($key, 60);
        try {
            $out = $decoder->decode($vin);
        } catch (\Throwable $e) {
            report($e);
            throw new ApiError('lookup_failed', 'The NHTSA VIN service did not answer; try again later.', 502);
        }
        Audit::log('assets.vin_decoded', 'assets', $a->id, [], scopeId: $a->scope_id);

        return $out + ['source' => 'NHTSA vPIC (vpic.nhtsa.dot.gov)'];
    }

    /** Queue the AI catalog of trims and options for this make/model/year. */
    public function queueCatalog(string $id): ?array
    {
        $a = $this->asset($id, 'write');
        if (! $a->make || ! $a->model) {
            throw new ApiError('validation_failed', 'Add the make and model first (decode the VIN or type them).', 422);
        }
        if (DB::table('compute_jobs')->where('workspace_id', $this->ctx->workspace->id)->where('type', 'asset.catalog')->where('subject_id', $a->id)
            ->whereIn('status', ['queued', 'leased', 'retryable'])->exists()) {
            return null;
        }
        $job = app(JobService::class)->enqueue($this->ctx, 'asset.catalog', ['asset_id' => $a->id], 'asset', $a->id, null, 110);

        return ['id' => $job->id, 'type' => $job->type, 'status' => $job->status];
    }

    /** Job body: look up and store the catalog (make, model, year and trim only leave the system). */
    public function buildCatalog(string $id): array
    {
        $a = $this->asset($id, 'write');
        $source = $this->catalog ?? app(AssetCatalogSource::class);
        if (! $source->available()) {
            return ['status' => 'disabled'];
        }
        $specs = self::decodeJson($a->specs);
        $out = $source->lookup(['kind' => $a->kind, 'make' => (string) $a->make, 'model' => (string) $a->model,
            'year' => $a->model_year !== null ? (int) $a->model_year : null, 'trim' => $specs['trim'] ?? null]);
        DB::table('assets')->where('id', $a->id)->update(['specs_catalog' => json_encode($out, JSON_UNESCAPED_UNICODE), 'specs_catalog_at' => now()]);

        return ['status' => 'ok', 'trims' => count($out['trims']), 'groups' => count($out['option_groups'])];
    }

    /** Only known keys, typed; options a de-duplicated list of short names. */
    public static function cleanSpecs(string $kind, array $in): array
    {
        $out = [];
        foreach (Taxonomy::ASSET_SPECS[$kind] ?? [] as $key => [$label, $type, $options]) {
            $v = $in[$key] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            $out[$key] = match ($type) {
                'number' => self::num($v, 0, 1_000_000, $key),
                'bool' => (bool) filter_var($v, FILTER_VALIDATE_BOOL),
                'select' => in_array($v, $options, true) ? $v : throw new ApiError('validation_failed', "{$label}: choose one of the listed values.", 422, [$key => ['invalid']]),
                default => mb_substr(trim(strip_tags((string) $v)), 0, 120),
            };
        }
        if (isset($in['options']) && is_array($in['options'])) {
            $opts = array_values(array_unique(array_filter(array_map(fn ($o) => is_string($o) ? mb_substr(trim(strip_tags($o)), 0, 120) : null, $in['options']))));
            if (count($opts) > self::MAX_OPTIONS) {
                throw new ApiError('validation_failed', 'Up to '.self::MAX_OPTIONS.' options.', 422, ['options' => ['too many']]);
            }
            if ($opts) {
                $out['options'] = $opts;
            }
        }

        return $out;
    }

    public function asset(string $id, string $action): object
    {
        $a = Str::isUlid($id) ? $this->ctx->constrain(DB::table('assets'), 'assets', $action)->whereNull('archived_at')->where('id', $id)->first() : null;
        if (! $a) {
            throw ApiError::notFound();
        }
        if (! in_array($a->kind, self::KINDS, true)) {
            throw new ApiError('validation_failed', 'Specs and options are tracked for vehicles and boats.', 422);
        }

        return $a;
    }

    public static function decodeJson(mixed $v): array
    {
        return is_string($v) && ($j = json_decode($v, true)) && is_array($j) ? $j : [];
    }

    private static function int(mixed $v, int $lo, int $hi, string $f): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_numeric($v) || (int) $v < $lo || (int) $v > $hi) {
            throw new ApiError('validation_failed', "{$f} is out of range.", 422, [$f => ['invalid']]);
        }

        return (int) $v;
    }

    private static function num(mixed $v, float $lo, float $hi, string $f): float
    {
        if (! is_numeric($v) || (float) $v < $lo || (float) $v > $hi) {
            throw new ApiError('validation_failed', "{$f} is out of range.", 422, [$f => ['invalid']]);
        }

        return round((float) $v, 2);
    }
}

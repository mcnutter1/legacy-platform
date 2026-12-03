<?php

namespace App\Jobs\Handlers;

use App\Jobs\JobHandler;
use App\Models\ComputeJob;
use App\Services\Assets\AssetSpecsService;
use App\Support\AccessContext;

/** PHP-only: ask the AI catalog (AWS Bedrock) for the trims and options offered for one vehicle or boat. */
class AssetCatalogHandler implements JobHandler
{
    public function authorization(ComputeJob $job): array
    {
        return [];
    }

    public function runnerType(): ?string
    {
        return null;
    }

    public function prepare(ComputeJob $job, AccessContext $ctx): array
    {
        return ['_done' => (new AssetSpecsService($ctx))->buildCatalog((string) ($job->params['asset_id'] ?? ''))];
    }

    public function commit(ComputeJob $job, AccessContext $ctx, array $result): array
    {
        return $result;
    }
}

<?php

namespace App\Jobs\Handlers;

use App\Jobs\JobHandler;
use App\Models\ComputeJob;
use App\Services\Valuation\AssetValuationService;
use App\Support\AccessContext;

/**
 * PHP-only: AI value estimates for one asset (Re-value) or a batch of those due. The only place the valuation engine
 * calls out (AWS Bedrock); every asset is read through the initiator's write access, re-checked at execution.
 */
class AssetRevalueHandler implements JobHandler
{
    private const BATCH = 25;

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
        $svc = new AssetValuationService($ctx);
        $id = $job->params['asset_id'] ?? null;
        $todo = $id ? [$svc->asset((string) $id, 'write')] : $svc->due(self::BATCH);
        $counts = [];
        foreach ($todo as $a) {
            $r = $svc->revalue($a);
            $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
            if ($r['status'] === 'disabled') {
                break;
            }
        }
        $more = ! $id && count($todo) >= self::BATCH && ! isset($counts['disabled']);
        if ($more) {
            AssetValuationService::queue($ctx, null, true);
        }

        return ['_done' => ['assets' => count($todo), 'results' => $counts, 'more' => $more]];
    }

    public function commit(ComputeJob $job, AccessContext $ctx, array $result): array
    {
        return $result;
    }
}

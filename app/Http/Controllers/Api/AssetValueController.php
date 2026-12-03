<?php

namespace App\Http\Controllers\Api;

use App\Services\Valuation\AssetValuationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Asset valuation engine: today's value and projection, the expected yearly change, and AI re-valuation. */
class AssetValueController extends ApiController
{
    private function svc(): AssetValuationService
    {
        return new AssetValuationService($this->ctx());
    }

    public function show(string $asset): JsonResponse
    {
        return $this->ok($this->svc()->profile($asset));
    }

    public function revalue(string $asset): JsonResponse
    {
        $this->svc()->asset($asset, 'write');

        return $this->ok(['job' => AssetValuationService::queue($this->ctx(), $asset)], 202);
    }

    public function rate(Request $r, string $asset): JsonResponse
    {
        $d = $this->validated($r, ['rate' => ['present', 'nullable', 'numeric'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->ok($this->svc()->setRate($asset, $d['rate'] === null ? null : (float) $d['rate'], $d['note'] ?? null));
    }

    /** Value & loans tab for a home or an asset. */
    public function equity(string $type, string $id): JsonResponse
    {
        return $this->ok((new \App\Services\Valuation\ValueEquityService($this->ctx()))->profile($type, $id));
    }

    public function propertyRate(Request $r, string $property): JsonResponse
    {
        $d = $this->validated($r, ['rate' => ['present', 'nullable', 'numeric'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->ok((new \App\Services\Valuation\ValueEquityService($this->ctx()))->setPropertyRate($property, $d['rate'] === null ? null : (float) $d['rate'], $d['note'] ?? null));
    }

    public function accept(string $asset, string $valuation): JsonResponse
    {
        return $this->ok($this->svc()->acceptProposed($asset, $valuation));
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Services\Assets\AssetSpecsService;
use App\Services\Assets\VinDecoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Vehicle and boat specifics: specs and options, VIN decoding and the AI trims/options catalog. */
class AssetSpecsController extends ApiController
{
    private function svc(): AssetSpecsService
    {
        return new AssetSpecsService($this->ctx());
    }

    public function show(string $asset): JsonResponse
    {
        return $this->ok($this->svc()->show($asset));
    }

    public function update(Request $r, string $asset): JsonResponse
    {
        $d = $this->validated($r, ['make' => ['sometimes', 'nullable', 'string', 'max:80'], 'model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'model_year' => ['sometimes', 'nullable'], 'length_ft' => ['sometimes', 'nullable'], 'odometer' => ['sometimes', 'nullable'], 'engine_hours' => ['sometimes', 'nullable'],
            'specs' => ['sometimes', 'array']]);

        return $this->ok($this->svc()->update($asset, $this->ifMatch($r), $d));
    }

    public function decodeVin(string $asset): JsonResponse
    {
        return $this->ok($this->svc()->decodeVin($asset, app(VinDecoder::class)));
    }

    public function catalog(string $asset): JsonResponse
    {
        return $this->ok(['job' => $this->svc()->queueCatalog($asset)], 202);
    }
}

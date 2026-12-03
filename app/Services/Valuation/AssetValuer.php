<?php

namespace App\Services\Valuation;

/** Estimates an asset's current value and expected yearly change from descriptive attributes only. */
interface AssetValuer
{
    public function available(): bool;

    /** Model identifier recorded as the valuation source. */
    public function name(): string;

    /**
     * @param  array<string, mixed>  $facts  descriptive attributes (see AssetValuationService::facts) — never names, serials or locations
     * @return array{value: float, low: float, high: float, annual_rate: float, confidence: float, rationale: string}|null null when the item can't be valued
     */
    public function estimate(array $facts): ?array;
}

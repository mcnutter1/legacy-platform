<?php

namespace App\Services\Valuation;

use App\Support\Dec;

/**
 * Rules-of-thumb value curves per asset kind: the baseline when no appraisal or AI estimate exists, and the default
 * yearly rate for projections. Planning estimates only (projections use floats and say so); sources and caveats are in
 * docs/ASSET_VALUATION.md.
 */
final class AssetCurves
{
    /**
     * kind => [yearly rate, first-year rate or null, floor as a share of cost or null, note].
     * Depreciating kinds bottom out at the floor (a running car is rarely worth less than ~10% of its price).
     */
    public const KINDS = [
        'vehicle' => [-0.15, -0.20, 0.10, 'Cars typically lose about 20% in the first year and 15% a year after'],
        'boat' => [-0.08, -0.15, 0.15, 'Boats lose about 15% in the first year and 6–10% a year after'],
        'trailer' => [-0.07, -0.10, 0.15, 'Trailers lose about 7% a year'],
        'aircraft' => [-0.05, -0.10, 0.25, 'Light aircraft lose about 5% a year, less when well maintained'],
        'jewelry' => [0.02, -0.30, null, 'Retail markup is lost on purchase (about 30%); then roughly tracks metal and stone prices'],
        'handbag' => [0.03, -0.20, null, 'Most designer bags resell below retail; top houses (Hermès, Chanel) have appreciated'],
        'art' => [0.04, null, null, 'Varies widely by artist; a broad art-market average is a few percent a year'],
        'wine' => [0.05, null, null, 'Investment-grade wine has averaged mid single digits a year; everyday wine does not appreciate'],
        'collectible' => [0.03, null, null, 'Varies widely; a few percent a year for established categories'],
        'musical_instrument' => [0.00, -0.15, 0.40, 'New instruments lose ~15% on purchase, then hold value; fine vintage instruments appreciate'],
        'furnishings' => [-0.10, null, 0.10, 'Furniture resells far below cost; about 10% a year'],
        'electronics' => [-0.25, null, 0.05, 'Electronics lose about a quarter of their value a year'],
        'clothing' => [-0.20, -0.50, 0.05, 'Clothing resells at a fraction of retail'],
        'sporting_goods' => [-0.15, null, 0.10, 'About 15% a year'],
        'tools' => [-0.10, null, 0.15, 'About 10% a year'],
        'other' => [0.00, null, null, 'No default change; set a rate or get an estimate'],
    ];

    /** Kinds the engine values (physical things with a resale market). */
    public static function supported(string $kind): bool
    {
        return isset(self::KINDS[$kind]);
    }

    public static function defaultRate(string $kind): ?float
    {
        return self::KINDS[$kind][0] ?? null;
    }

    public static function note(string $kind): ?string
    {
        return self::KINDS[$kind][3] ?? null;
    }

    /**
     * Baseline value on a date from what was paid and when: first-year rate, then the yearly rate, never below the floor.
     *
     * @return array{value: string, rate: float, years: float}|null null without a cost or for an unsupported kind
     */
    public static function baseline(string $kind, mixed $cost, ?string $acquiredOn, ?string $asOf = null, ?float $rate = null): ?array
    {
        if (! self::supported($kind) || $cost === null || Dec::cmp(Dec::norm($cost), '0') <= 0) {
            return null;
        }
        [$default, $first, $floor] = self::KINDS[$kind];
        $rate ??= $default;
        $asOf ??= now()->toDateString();
        $years = $acquiredOn ? max(0.0, (strtotime($asOf) - strtotime($acquiredOn)) / (365.25 * 86400)) : 0.0;
        $c = (float) $cost;
        // Without a purchase date the item can't be aged: the cost stands (the rate still drives projections).
        $v = $acquiredOn ? self::grow($c, $years, $rate, $first) : $c;
        if ($floor !== null) {
            $v = max($v, $c * $floor);
        }

        return ['value' => Dec::round(Dec::norm(round($v, 2)), 2), 'rate' => $rate, 'years' => round($years, 2)];
    }

    /**
     * Yearly projection from today's value at a yearly rate (floats; planning estimate). Depreciation stops at the floor.
     *
     * @return list<array{year: int, value: float}>
     */
    public static function project(float $value, float $rate, int $years, ?string $kind = null, ?float $cost = null, ?int $fromYear = null): array
    {
        $fromYear ??= (int) date('Y');
        $floor = $kind && isset(self::KINDS[$kind]) && self::KINDS[$kind][2] !== null && $cost ? min($cost * self::KINDS[$kind][2], $value) : null;
        $out = [['year' => $fromYear, 'value' => round($value, 2)]];
        for ($i = 1; $i <= $years; $i++) {
            $value *= 1 + $rate;
            if ($floor !== null && $rate < 0) {
                $value = max($value, $floor);
            }
            $out[] = ['year' => $fromYear + $i, 'value' => round($value, 2)];
        }

        return $out;
    }

    private static function grow(float $cost, float $years, float $rate, ?float $first): float
    {
        if ($years <= 0) {
            return $cost;
        }
        if ($first === null) {
            return $cost * (1 + $rate) ** $years;
        }
        $v = $cost * (1 + $first * min(1.0, $years));

        return $years > 1 ? $v * (1 + $rate) ** ($years - 1) : $v;
    }
}

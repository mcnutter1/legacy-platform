<?php

namespace App\Services\Assets;

/**
 * Boat Hull Identification Numbers (33 CFR 181.25, format in use since August 1984): manufacturer code (MIC, 3),
 * serial (5), month of production (A–L), last digit of the production year, model year (2). Decoded locally.
 */
final class HinDecoder
{
    /** @return array{mic: string, serial: string, built: ?string, model_year: int}|null */
    public static function decode(?string $hin): ?array
    {
        $h = strtoupper((string) preg_replace('/[\s-]/', '', (string) $hin));
        $h = (string) preg_replace('/^US/', '', $h);
        if (! preg_match('/^([A-Z]{3})([A-Z0-9]{5})([A-L])(\d)(\d{2})$/', $h, $m)) {
            return null;
        }
        $yy = (int) $m[5];
        $modelYear = $yy + ($yy > (int) date('y') + 1 ? 1900 : 2000);
        // Production falls in the model year or the year before; pick the one ending in the given digit.
        $built = null;
        foreach ([$modelYear, $modelYear - 1, $modelYear + 1] as $y) {
            if ($y % 10 === (int) $m[4]) {
                $built = sprintf('%04d-%02d', $y, ord($m[3]) - ord('A') + 1);
                break;
            }
        }

        return ['mic' => $m[1], 'serial' => $m[2], 'built' => $built, 'model_year' => $modelYear];
    }
}

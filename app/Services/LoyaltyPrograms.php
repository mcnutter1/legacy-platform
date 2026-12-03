<?php

namespace App\Services;

use App\Resources\Taxonomy;
use App\Support\Dec;

/**
 * Derived fields of person_programs: default currency and point value (published estimates, Taxonomy::POINT_VALUES),
 * alliance, and the estimated dollar value. Programs are not assets: the value is informational and never feeds net worth.
 */
final class LoyaltyPrograms
{
    public const TYPE = 'person_programs';

    /** Fill derived columns before a create or update through ResourceService is written. */
    public static function prepare(string $type, array $data, ?object $row): array
    {
        if ($type !== self::TYPE) {
            return $data;
        }
        $current = $row ? (array) ($row instanceof \Illuminate\Database\Eloquent\Model ? $row->getAttributes() : $row) : [];
        // Encrypted/sealed columns are irrelevant to the derivation; only plain fields are read from the row.
        $merged = array_merge(array_intersect_key($current, array_flip(['kind', 'program', 'provider_code', 'currency', 'point_value_cents', 'balance', 'face_value', 'alliance'])), $data);

        foreach (self::derive($merged) as $k => $v) {
            if ($k === 'estimated_value' || ! array_key_exists($k, $data) || $data[$k] === null || $data[$k] === '') {
                $data[$k] = $v;
            }
        }

        return $data;
    }

    /**
     * Derived values for a program: currency/point_value_cents/alliance defaults (only when empty) and estimated_value.
     *
     * @return array{currency?: string, point_value_cents?: string, alliance?: string, estimated_value: ?string}
     */
    public static function derive(array $p): array
    {
        $out = [];
        $kind = (string) ($p['kind'] ?? 'other');
        $currency = $p['currency'] ?? null;
        if ($currency === null || $currency === '') {
            $currency = $out['currency'] = Taxonomy::PROGRAM_CURRENCY[$kind] ?? 'points';
        }
        $cents = $p['point_value_cents'] ?? null;
        $published = in_array($kind, ['membership', 'travel_service', 'voucher'], true) ? null : Taxonomy::pointValue($p['provider_code'] ?? null, $p['program'] ?? null);
        if (($cents === null || $cents === '') && in_array($currency, ['miles', 'points', 'dollars'], true)) {
            $cents = $currency === 'dollars' ? '100' : ($published['cents'] ?? null);
            if ($cents !== null) {
                $out['point_value_cents'] = Dec::norm($cents, 8);
            }
        }
        if ($kind === 'airline' && empty($p['alliance']) && isset($published['alliance'])) {
            $out['alliance'] = $published['alliance'];
        }
        $out['estimated_value'] = self::value($p['face_value'] ?? null, $p['balance'] ?? null, $cents);

        return $out;
    }

    /** balance × cents / 100, or the face value of a voucher. */
    public static function value(mixed $faceValue, mixed $balance, mixed $cents): ?string
    {
        if ($faceValue !== null && $faceValue !== '') {
            return Dec::norm((string) $faceValue, 2);
        }
        if ($balance === null || $balance === '' || $cents === null || $cents === '') {
            return null;
        }

        return Dec::round(Dec::div(Dec::mul((string) (int) $balance, Dec::norm((string) $cents, 8)), '100'), 2);
    }
}

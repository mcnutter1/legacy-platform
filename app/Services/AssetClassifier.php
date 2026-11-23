<?php

namespace App\Services;

/**
 * Asset class for instruments that sync without one (Snowball/Monarch only send kind, name and sector).
 * Rules on kind, name and sector; an asset class set on the instrument always wins.
 */
final class AssetClassifier
{
    private const RULES = [
        'cash' => '/money market|money fund|\b0-3 month|t-?bill|ultra[- ]?short treasury|cash reserves|government cash/i',
        'tips' => '/\btips\b|inflation[- ]protected/i',
        'munis' => '/municipal|\bmuni\b|tax[- ]exempt|tax[- ]free/i',
        'crypto' => '/bitcoin|ethereum|\bether\b|crypto/i',
        'commodities' => '/\bgold\b|\bsilver\b|commodit|precious metal|oil fund/i',
        'private_equity' => '/private (shares|equity|markets)/i',
        'alternatives' => '/long\/short|market neutral|buffer|hedged|managed futures|arbitrage|alpha opportunit|multi-?strategy/i',
        'real_estate' => '/real estate|\breit\b/i',
        'bonds' => '/\bbond|treasur|fixed income|aggregate|\bclo\b|credit|strategic income|corporate|high yield|mortgage|government|income fund/i',
        'em_equity' => '/emerging/i',
        'intl_equity' => '/international|\bintl\b|developed|ex[- ]u\.?s|europe|pacific|japan|foreign|world ex/i',
    ];

    public static function classify(?string $assetClass, ?string $kind, ?string $symbol, ?string $name, ?string $sector = null, ?string $country = null): ?string
    {
        if ($assetClass) {
            return $assetClass;
        }
        $kind = strtolower((string) $kind);
        if ($kind === 'cash' || strtoupper((string) $symbol) === 'CASH') {
            return 'cash';
        }
        if ($kind === 'crypto') {
            return 'crypto';
        }
        if (preg_match('/^[A-Z]{3}XX$/', (string) $symbol)) {
            return 'cash';
        }
        $name = trim((string) $name);
        if ($name === '' || strcasecmp($name, (string) $symbol) === 0) {
            return null;
        }
        if ($kind === 'equity' && $sector && $sector !== 'Funds' && $sector !== 'Other') {
            if ($sector === 'Real Estate') {
                return 'real_estate';
            }

            return $country && ! in_array(strtoupper($country), ['US', 'USA', 'UNITED STATES'], true) ? 'intl_equity' : 'us_equity';
        }
        foreach (self::RULES as $class => $re) {
            if (preg_match($re, $name)) {
                return $class;
            }
        }
        if (preg_match('/target|retirement 20\d\d|lifepath|balanced|allocation/i', $name)) {
            return null;
        }

        return 'us_equity';
    }
}

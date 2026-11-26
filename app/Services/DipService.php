<?php

namespace App\Services;

/**
 * "Buy the dip" screen over the securities the family already holds. Each holding is scored on transparent checks:
 * a sharp down day, a pullback from the 52-week high, an oversold reading (14-day RSI), trading below its 50-day
 * average, whether the long-term (200-day) trend is still rising, and analyst targets when available. Cautions flag
 * falling knives and positions that are already large. A planning aid from delayed, unofficial prices; not advice.
 */
final class DipService
{
    public const METHOD = 'Checks each stock and fund you hold against delayed daily prices: a sharp down day (2.5% or more for a stock, 1.5% for a fund), '
        .'a pullback of 10% or more from the 52-week high, an oversold 14-day RSI under 30, trading 5% or more below the 50-day average, and whether the 200-day '
        .'average is still rising (a dip inside an uptrend). Analyst price targets 15% or more above the price add a point. Bigger moves count double. '
        .'It flags "falling knives" (well below a falling 200-day average) and positions already over 10% of the portfolio. "Ripe" means at least 4 points '
        .'including a price signal; "Watch" means 3. Mutual funds are skipped (their prices drop on distribution dates, which isn\'t a dip). Delayed, unofficial data; a prompt to look closer, not a recommendation.';

    public function __construct(private readonly MarketQuotes $quotes, private readonly MarketAnalysts $analysts, private readonly array $kinds = []) {}

    /**
     * @param list<array<string, mixed>> $positions portfolio positions (symbol, name, quantity, value, cost_basis, asset_class)
     * @return array{enabled: bool, candidates: list<array<string, mixed>>, checked: int, method: string}
     */
    public function screen(array $positions, float $total, int $analystLookups = 6): array
    {
        $held = $this->held($positions);
        if (! $held) {
            return ['enabled' => (bool) config('legacy.market.quotes_enabled'), 'candidates' => [], 'checked' => 0, 'method' => self::METHOD];
        }
        $kinds = array_map(fn ($h) => $h['crypto'] ? 'crypto' : 'security', $held);
        $closes = $this->quotes->dailyCloses($kinds);
        $live = $this->quotes->quotes($kinds)['quotes'] ?? [];
        $rows = [];
        foreach ($held as $sym => $h) {
            if (! isset($closes[$sym])) {
                continue;
            }
            $rows[] = $this->evaluate($sym, $h, $closes[$sym], $live[$sym] ?? null, $total, null);
        }
        usort($rows, fn ($a, $b) => [$b['score'], -$b['change_pct']] <=> [$a['score'], -$a['change_pct']]);
        // Analyst targets only for the leading candidates, to keep outside calls few.
        foreach ($rows as $i => $r) {
            if ($i >= $analystLookups || $r['score'] < 3 || ! $held[$r['symbol']]['stock']) {
                continue;
            }
            $rows[$i] = $this->evaluate($r['symbol'], $held[$r['symbol']], $closes[$r['symbol']], $live[$r['symbol']] ?? null, $total, $this->analysts->forecast($r['symbol']));
        }
        $out = array_values(array_filter($rows, fn ($r) => $r['verdict'] !== null));
        usort($out, fn ($a, $b) => [$b['score'], -$b['change_pct']] <=> [$a['score'], -$a['change_pct']]);

        return ['enabled' => true, 'candidates' => $out, 'checked' => count($rows), 'method' => self::METHOD];
    }

    /** The full checklist for one held security, met or not. */
    public function check(string $symbol, array $positions, float $total): ?array
    {
        $held = $this->held($positions);
        $sym = strtoupper($symbol);
        if (! isset($held[$sym])) {
            return null;
        }
        $kind = [$sym => $held[$sym]['crypto'] ? 'crypto' : 'security'];
        $closes = $this->quotes->dailyCloses($kind)[$sym] ?? null;
        if (! $closes) {
            return null;
        }
        $live = $this->quotes->quotes($kind)['quotes'][$sym] ?? null;

        return $this->evaluate($sym, $held[$sym], $closes, $live, $total, $held[$sym]['stock'] ? $this->analysts->forecast($sym) : null) + ['method' => self::METHOD];
    }

    /** Held symbols (stocks, funds, crypto) with quantity, value and cost combined across accounts. */
    private function held(array $positions): array
    {
        $out = [];
        foreach ($positions as $p) {
            $sym = strtoupper(trim((string) ($p['symbol'] ?? '')));
            if ($sym === '' || $sym === 'CASH' || in_array($p['asset_class'] ?? null, ['cash', 'bonds', 'munis', 'tips'], true)
                || ($this->kinds[$sym] ?? null) === 'mutual_fund' || preg_match('/^[A-Z]{4}X$/', $sym)) {
                continue;
            }
            $out[$sym] ??= ['name' => $p['name'] ?? null, 'quantity' => 0.0, 'value' => 0.0, 'cost' => 0.0, 'cost_known' => true,
                'crypto' => ($p['asset_class'] ?? null) === 'crypto', 'stock' => false];
            $out[$sym]['quantity'] += (float) $p['quantity'];
            $out[$sym]['value'] += (float) $p['value'];
            $p['cost_basis'] === null ? $out[$sym]['cost_known'] = false : $out[$sym]['cost'] += (float) $p['cost_basis'];
        }
        // Funds have no analyst coverage. Use the instrument kind when recorded, else the name.
        foreach ($out as $sym => $h) {
            $kind = $this->kinds[$sym] ?? null;
            $out[$sym]['stock'] = ! $h['crypto'] && ($kind !== null ? in_array($kind, ['equity', 'reit'], true)
                : ! preg_match('/\b(ETF|FUND|INDEX|TRUST|SHARES|PORTFOLIO|ADMIRAL|INSTL?|VANGUARD|ISHARES|SPDR)\b/i', (string) $h['name']));
        }

        return $out;
    }

    private function evaluate(string $sym, array $h, array $closes, ?array $quote, float $total, ?array $analyst): array
    {
        $price = $quote['price'] ?? end($closes);
        $prev = $quote['previous_close'] ?? ($closes[count($closes) - 2] ?? $price);
        $change = $prev ? ($price - $prev) / $prev : 0.0;
        $series = $closes;
        $series[] = $price;
        $high = max($series);
        $drawdown = $high > 0 ? ($price - $high) / $high : 0.0;
        $ma = fn (int $n, int $back = 0) => count($series) >= $n + $back ? array_sum(array_slice($series, -$n - $back, $n)) / $n : null;
        $ma50 = $ma(50);
        $ma200 = $ma(200);
        $ma200Prior = $ma(200, 21);
        $rsi = self::rsi($series, 14);
        $fund = ! $h['stock'] && ! $h['crypto'];
        $dayCut = $fund ? -0.015 : -0.025;
        $checks = [];
        $add = function (string $code, string $label, bool $met, int $points, string $detail, string $kind = 'signal') use (&$checks) {
            $checks[] = ['code' => $code, 'label' => $label, 'met' => $met, 'points' => $met ? $points : 0, 'detail' => $detail, 'kind' => $kind];
        };
        $pct = fn (float $v, int $d = 1) => number_format($v * 100, $d).'%';
        $add('down_day', 'Sharp down day', $change <= $dayCut, $change <= 2 * $dayCut ? 2 : 1,
            ($change < 0 ? 'Down '.$pct(-$change) : 'Up '.$pct($change)).' today'.($change <= $dayCut ? '' : ' (a dip day is down '.$pct(-$dayCut).' or more)'));
        $add('pullback', 'Pulled back from the 52-week high', $drawdown <= -0.10, $drawdown <= -0.20 ? 2 : 1, $pct(-$drawdown).' below the 52-week high of $'.number_format($high, 2));
        if ($rsi !== null) {
            $add('oversold', 'Oversold (RSI)', $rsi < 30, $rsi < 25 ? 2 : 1, '14-day RSI '.number_format($rsi, 0).' (under 30 is oversold, over 70 overbought)');
        }
        if ($ma50) {
            $gap = ($price - $ma50) / $ma50;
            $add('below_50', 'Below its 50-day average', $gap <= -0.05, 1, ($gap < 0 ? $pct(-$gap).' below' : $pct($gap).' above').' the 50-day average of $'.number_format($ma50, 2));
        }
        $rising = $ma200 && $ma200Prior && $ma200 > $ma200Prior;
        if ($ma200) {
            $gap200 = ($price - $ma200) / $ma200;
            $add('uptrend', 'Long-term uptrend intact', $rising && $gap200 >= -0.10, 1,
                '200-day average is '.($rising ? 'rising' : 'falling').'; price is '.($gap200 < 0 ? $pct(-$gap200).' below' : $pct($gap200).' above').' it', 'quality');
        }
        $upside = $analyst && ($analyst['target']['mean'] ?? null) ? $analyst['target']['mean'] / $price - 1 : null;
        if ($upside !== null) {
            $add('analysts', 'Analysts see upside', $upside >= 0.15, 1, $analyst['analysts'].' analysts\' average 12-month target $'.number_format($analyst['target']['mean'], 2).' is '
                .($upside >= 0 ? $pct($upside).' above' : $pct(-$upside).' below').' the price', 'quality');
        }
        $cautions = [];
        if ($ma200 && ! $rising && ($price - $ma200) / $ma200 <= -0.15) {
            $cautions[] = ['code' => 'falling_knife', 'detail' => 'Falling knife: '.$pct(-($price - $ma200) / $ma200).' below a falling 200-day average; dips in a downtrend often keep going.'];
        }
        $weight = $total > 0 ? $h['value'] / $total : 0.0;
        if ($weight > 0.10) {
            $cautions[] = ['code' => 'concentrated', 'detail' => 'Already '.$pct($weight).' of the portfolio; buying more adds concentration.'];
        }
        if ($upside !== null && $upside < 0) {
            $cautions[] = ['code' => 'analysts_below', 'detail' => 'Analysts\' average target is below the current price.'];
        }
        $score = array_sum(array_column($checks, 'points')) - (isset($cautions[0]) && $cautions[0]['code'] === 'falling_knife' ? 1 : 0);
        $priceSignal = (bool) array_filter($checks, fn ($c) => $c['met'] && $c['kind'] === 'signal');
        $verdict = ! $priceSignal ? null : ($score >= 4 ? 'ripe' : ($score >= 3 ? 'watch' : null));
        $avg = $h['cost_known'] && $h['quantity'] > 0 ? $h['cost'] / $h['quantity'] : null;

        return ['symbol' => $sym, 'name' => $h['name'], 'price' => round($price, 4), 'change_pct' => round($change, 6), 'drawdown' => round($drawdown, 6), 'high_52w' => round($high, 4),
            'rsi' => $rsi === null ? null : round($rsi, 1), 'ma50' => $ma50 ? round($ma50, 4) : null, 'ma200' => $ma200 ? round($ma200, 4) : null,
            'average_cost' => $avg ? round($avg, 4) : null, 'below_cost' => $avg ? $price < $avg : null, 'value' => round($h['value'], 2), 'weight' => round($weight, 6),
            'analyst_upside' => $upside === null ? null : round($upside, 6), 'analysts' => $analyst['analysts'] ?? null,
            'score' => $score, 'verdict' => $verdict, 'checks' => $checks, 'cautions' => $cautions, 'live' => $quote !== null];
    }

    /** Wilder's 14-day relative strength index from daily closes. */
    public static function rsi(array $closes, int $n = 14): ?float
    {
        if (count($closes) <= $n) {
            return null;
        }
        $gain = $loss = 0.0;
        for ($i = 1; $i <= $n; $i++) {
            $d = $closes[$i] - $closes[$i - 1];
            $d > 0 ? $gain += $d : $loss -= $d;
        }
        $gain /= $n;
        $loss /= $n;
        for ($i = $n + 1, $m = count($closes); $i < $m; $i++) {
            $d = $closes[$i] - $closes[$i - 1];
            $gain = ($gain * ($n - 1) + max($d, 0)) / $n;
            $loss = ($loss * ($n - 1) + max(-$d, 0)) / $n;
        }

        return $loss == 0.0 ? 100.0 : 100 - 100 / (1 + $gain / $loss);
    }
}

<?php

namespace App\Services;

/**
 * "Buy the dip" screen over the securities the family already holds. A dip is measured from the stock's own recent
 * peak (highest close in the last three months): how far it has fallen, over how many days, and how unusual that fall
 * is for this stock's normal volatility. Points come from that pullback, a sharp down day, an oversold RSI and trading
 * under the 50-day average; a rising 200-day average (dip inside an uptrend) and analyst upside add confidence.
 * Cautions flag falling knives and large positions. Delayed, unofficial prices; a prompt to look closer, not advice.
 */
final class DipService
{
    private const PEAK_DAYS = 63;
    private const CHART_DAYS = 130;

    public const METHOD = 'A dip is measured from the stock\'s own recent peak: the highest close in the last three months. Points: a pullback of 8% or more '
        .'from that peak (+1, +2 at 15%), a fall that is unusually large for how much this stock normally moves (2 or more standard deviations of its daily moves '
        .'over the same number of days, +1), a sharp down day (2.5% or more for a stock, 1.5% for a fund; double counts double), an oversold 14-day RSI under 30 '
        .'(+1, +2 under 25) and trading 5% or more below the 50-day average (+1). Confidence: the 200-day average still rising, so it is a dip inside an uptrend '
        .'(+1), and analysts\' average target 15% or more above the price (+1). Cautions: a falling knife (well below a falling 200-day average, -1) and a position '
        .'already over 10% of the portfolio. "Ripe" is 4 or more points with a pullback or down day; "Watch" is 3. Mutual funds are skipped (their prices drop on '
        .'distribution dates, which isn\'t a dip). Delayed, unofficial prices; a prompt to look closer, not a recommendation.';

    public function __construct(private readonly MarketQuotes $quotes, private readonly MarketAnalysts $analysts, private readonly array $kinds = []) {}

    /**
     * @param list<array<string, mixed>> $positions portfolio positions (symbol, name, quantity, value, cost_basis, asset_class)
     * @return array{enabled: bool, candidates: list<array<string, mixed>>, checked: int, method: string}
     */
    public function screen(array $positions, float $total, int $analystLookups = 8): array
    {
        $held = $this->held($positions);
        if (! $held) {
            return ['enabled' => (bool) config('legacy.market.quotes_enabled'), 'candidates' => [], 'checked' => 0, 'method' => self::METHOD];
        }
        $kinds = array_map(fn ($h) => $h['crypto'] ? 'crypto' : 'security', $held);
        $daily = $this->quotes->dailyCloses($kinds);
        $live = $this->quotes->quotes($kinds)['quotes'] ?? [];
        $rows = [];
        foreach ($held as $sym => $h) {
            if (isset($daily[$sym]) && ($row = $this->evaluate($sym, $h, $daily[$sym], $live[$sym] ?? null, $total, null))) {
                $rows[] = $row;
            }
        }
        $rank = fn ($a, $b) => [$b['score'], -$b['dip']['depth']] <=> [$a['score'], -$a['dip']['depth']];
        usort($rows, $rank);
        // Analyst targets only for the leading candidates, to keep outside calls few.
        foreach ($rows as $i => $r) {
            if ($i < $analystLookups && $r['score'] >= 3 && $held[$r['symbol']]['stock']) {
                $rows[$i] = $this->evaluate($r['symbol'], $held[$r['symbol']], $daily[$r['symbol']], $live[$r['symbol']] ?? null, $total, $this->analysts->forecast($r['symbol'])) ?? $r;
            }
        }
        $out = array_values(array_filter($rows, fn ($r) => $r['verdict'] !== null));
        usort($out, $rank);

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
        $daily = $this->quotes->dailyCloses($kind)[$sym] ?? null;
        if (! $daily) {
            return null;
        }
        $live = $this->quotes->quotes($kind)['quotes'][$sym] ?? null;

        $row = $this->evaluate($sym, $held[$sym], $daily, $live, $total, $held[$sym]['stock'] ? $this->analysts->forecast($sym) : null);

        return $row ? $row + ['method' => self::METHOD] : null;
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

    /** @param array{dates: list<string>, closes: list<float>} $daily */
    private function evaluate(string $sym, array $h, array $daily, ?array $quote, float $total, ?array $analyst): ?array
    {
        $closes = $daily['closes'];
        $dates = $daily['dates'];
        $keep = array_keys(array_filter($closes, fn ($c) => $c > 0));
        $closes = array_values(array_intersect_key($closes, array_flip($keep)));
        $dates = array_values(array_intersect_key($dates, array_flip($keep)));
        $today = now()->toDateString();
        $price = (float) ($quote['price'] ?? 0) > 0 ? (float) $quote['price'] : (float) end($closes);
        if (count($closes) < 30 || $price <= 0) {
            return null;
        }
        // Today's live price replaces (or extends) the last daily close.
        if (end($dates) === $today) {
            $closes[count($closes) - 1] = $price;
        } else {
            $closes[] = $price;
            $dates[] = $today;
        }
        $n = count($closes);
        $prev = (float) ($quote['previous_close'] ?? $closes[$n - 2] ?? $price);
        $change = $prev ? ($price - $prev) / $prev : 0.0;
        $high52 = max($closes);
        $ma = fn (int $k, int $back = 0) => $n >= $k + $back ? array_sum(array_slice($closes, $n - $k - $back, $k)) / $k : null;
        $ma50 = $ma(50);
        $ma200 = $ma(200);
        $ma200Prior = $ma(200, 21);
        $rsi = self::rsi($closes, 14);

        // The dip: from the highest close in the last three months to today.
        $from = max(0, $n - self::PEAK_DAYS);
        $peakIdx = $from;
        for ($i = $from; $i < $n; $i++) {
            if ($closes[$i] >= $closes[$peakIdx]) {
                $peakIdx = $i;
            }
        }
        $peak = $closes[$peakIdx];
        $depth = $peak > 0 ? $price / $peak - 1 : 0.0;
        $days = $n - 1 - $peakIdx;
        $lowIdx = $peakIdx;
        for ($i = $peakIdx; $i < $n; $i++) {
            if ($closes[$i] <= $closes[$lowIdx]) {
                $lowIdx = $i;
            }
        }
        $rets = [];
        for ($i = max(1, $n - 250); $i < $n; $i++) {
            if ($closes[$i] > 0 && $closes[$i - 1] > 0) {
                $rets[] = log($closes[$i] / $closes[$i - 1]);
            }
        }
        $sd = self::stdev($rets);
        $sigma = $days > 0 && $sd > 0 && $price > 0 && $peak > 0 ? log($price / $peak) / ($sd * sqrt($days)) : 0.0;
        $fund = ! $h['stock'] && ! $h['crypto'];
        $dayCut = $fund ? -0.015 : -0.025;
        $pct = fn (float $v, int $d = 1) => number_format(abs($v) * 100, $d).'%';
        $usd = fn (float $v) => '$'.number_format($v, 2);
        $when = fn (int $i) => date('M j', strtotime($dates[$i]));

        $checks = [];
        $add = function (string $code, string $label, bool $met, int $points, string $detail, string $kind = 'signal') use (&$checks) {
            $checks[] = ['code' => $code, 'label' => $label, 'met' => $met, 'points' => $met ? $points : 0, 'detail' => $detail, 'kind' => $kind];
        };
        $add('pullback', 'Pulled back from its recent peak', $depth <= -0.08, $depth <= -0.15 ? 2 : 1,
            $days ? "Down {$pct($depth)} from {$usd($peak)} on {$when($peakIdx)}, {$days} trading day".($days === 1 ? '' : 's').' ago' : 'At its three-month high today');
        $add('unusual', 'Unusually large fall', $sigma <= -2, 1, $days ? 'A '.number_format(abs($sigma), 1).'× standard-deviation move for this stock over '.$days.' day'.($days === 1 ? '' : 's')
            .' (it typically moves about '.$pct($sd, 1).' a day)' : 'No fall from the recent peak');
        $add('down_day', 'Sharp down day', $change <= $dayCut, $change <= 2 * $dayCut ? 2 : 1,
            ($change < 0 ? 'Down '.$pct($change) : 'Up '.$pct($change)).' today'.($change <= $dayCut ? '' : ' (a dip day is down '.$pct($dayCut).' or more)'));
        if ($rsi !== null) {
            $add('oversold', 'Oversold', $rsi < 30, $rsi < 25 ? 2 : 1, '14-day RSI '.number_format($rsi, 0).' (under 30 is oversold, over 70 overbought)');
        }
        if ($ma50) {
            $gap = ($price - $ma50) / $ma50;
            $add('below_50', 'Below its 50-day average', $gap <= -0.05, 1, $pct($gap).($gap < 0 ? ' below' : ' above').' the 50-day average of '.$usd($ma50));
        }
        $rising = $ma200 && $ma200Prior && $ma200 > $ma200Prior;
        if ($ma200) {
            $gap200 = ($price - $ma200) / $ma200;
            $add('uptrend', 'Long-term uptrend intact', $rising && $gap200 >= -0.10, 1,
                'The 200-day average is '.($rising ? 'rising' : 'falling').' and the price is '.$pct($gap200).($gap200 < 0 ? ' below' : ' above').' it', 'quality');
        }
        $upside = $analyst && ($analyst['target']['mean'] ?? null) ? $analyst['target']['mean'] / $price - 1 : null;
        if ($upside !== null) {
            $add('analysts', 'Analysts see upside', $upside >= 0.15, 1, $analyst['analysts'].' analysts\' average 12-month target '.$usd($analyst['target']['mean']).' is '
                .$pct($upside).($upside >= 0 ? ' above' : ' below').' the price', 'quality');
        }
        $cautions = [];
        $knife = $ma200 && ! $rising && ($price - $ma200) / $ma200 <= -0.15;
        if ($knife) {
            $cautions[] = ['code' => 'falling_knife', 'detail' => 'Falling knife: '.$pct(($price - $ma200) / $ma200).' below a falling 200-day average; dips in a downtrend often keep going.'];
        }
        $weight = $total > 0 ? $h['value'] / $total : 0.0;
        if ($weight > 0.10) {
            $cautions[] = ['code' => 'concentrated', 'detail' => 'Already '.$pct($weight).' of the portfolio; buying more adds concentration.'];
        }
        if ($upside !== null && $upside < 0) {
            $cautions[] = ['code' => 'analysts_below', 'detail' => 'Analysts\' average target is below the current price.'];
        }
        $score = array_sum(array_column($checks, 'points')) - ($knife ? 1 : 0);
        $trigger = (bool) array_filter($checks, fn ($c) => $c['met'] && in_array($c['code'], ['pullback', 'down_day'], true));
        $verdict = ! $trigger ? null : ($score >= 4 ? 'ripe' : ($score >= 3 ? 'watch' : null));
        $avg = $h['cost_known'] && $h['quantity'] > 0 ? $h['cost'] / $h['quantity'] : null;
        $c0 = max(0, $n - self::CHART_DAYS);
        $maSeries = fn (int $k) => array_map(fn ($i) => $i + 1 >= $k ? round(array_sum(array_slice($closes, $i + 1 - $k, $k)) / $k, 4) : null, range($c0, $n - 1));

        return ['symbol' => $sym, 'name' => $h['name'], 'price' => round($price, 4), 'change_pct' => round($change, 6), 'high_52w' => round($high52, 4),
            'drawdown' => $high52 > 0 ? round($price / $high52 - 1, 6) : 0.0, 'rsi' => $rsi === null ? null : round($rsi, 1), 'ma50' => $ma50 ? round($ma50, 4) : null, 'ma200' => $ma200 ? round($ma200, 4) : null,
            'dip' => ['depth' => round($depth, 6), 'peak' => round($peak, 4), 'peak_on' => $dates[$peakIdx], 'days' => $days, 'low' => round($closes[$lowIdx], 4), 'low_on' => $dates[$lowIdx],
                'bounce' => $closes[$lowIdx] > 0 ? round($price / $closes[$lowIdx] - 1, 6) : 0.0, 'sigma' => round($sigma, 2), 'daily_vol' => round($sd, 6),
                'to_peak' => $price > 0 ? round($peak / $price - 1, 6) : null],
            'average_cost' => $avg ? round($avg, 4) : null, 'below_cost' => $avg ? $price < $avg : null, 'quantity' => round($h['quantity'], 6), 'value' => round($h['value'], 2), 'weight' => round($weight, 6),
            'analyst_upside' => $upside === null ? null : round($upside, 6), 'analysts' => $analyst['analysts'] ?? null, 'analyst_target' => $analyst['target']['mean'] ?? null,
            'score' => $score, 'verdict' => $verdict, 'checks' => $checks, 'cautions' => $cautions, 'live' => $quote !== null,
            'chart' => ['dates' => array_slice($dates, $c0), 'closes' => array_slice($closes, $c0), 'ma50' => $maSeries(50), 'ma200' => $maSeries(200)]];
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

    private static function stdev(array $xs): float
    {
        $k = count($xs);
        if ($k < 2) {
            return 0.0;
        }
        $mean = array_sum($xs) / $k;

        return sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $xs)) / ($k - 1));
    }
}

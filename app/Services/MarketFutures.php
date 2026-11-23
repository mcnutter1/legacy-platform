<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Equity index futures for the pre-open view: quotes for E-mini S&P 500, Nasdaq-100, Dow and Russell 2000, shown only
 * while CME equity futures trade and the U.S. cash market is closed. Quotes are delayed; nothing user-specific is sent.
 */
final class MarketFutures
{
    public const CONTRACTS = [
        'ES' => ['symbol' => 'ES=F', 'index' => 'S&P 500'],
        'NQ' => ['symbol' => 'NQ=F', 'index' => 'Nasdaq-100'],
        'YM' => ['symbol' => 'YM=F', 'index' => 'Dow Jones'],
    ];

    /** Quotes older than this (e.g. during a halt) don't count as live trading. */
    private const FRESH_MINUTES = 20;

    public function snapshot(?Carbon $now = null): array
    {
        $now ??= now();
        $session = self::session($now);
        if (! config('legacy.market.futures_enabled')) {
            return ['enabled' => false, 'active' => false, 'session' => $session, 'quotes' => []];
        }
        // Only fetch while the window is open, so nothing leaves the server during market hours or weekends.
        $quotes = $session['window'] ? Cache::remember('market:futures', (int) config('legacy.market.cache_seconds', 60), fn () => $this->fetch()) : [];
        $fresh = array_filter($quotes, fn ($q) => $q['time'] !== null && $now->getTimestamp() - $q['time'] <= self::FRESH_MINUTES * 60);

        return ['enabled' => true, 'active' => $session['window'] && count($fresh) > 0, 'session' => $session, 'quotes' => array_values($quotes),
            'as_of' => $quotes ? date(DATE_ATOM, max(array_map(fn ($q) => $q['time'] ?? 0, $quotes))) : null,
            'source' => 'CME equity index futures via Yahoo Finance; delayed and unofficial, for orientation only'];
    }

    /**
     * CME equity futures trade Sunday 6 pm to Friday 5 pm ET with a daily 5-6 pm break; NYSE regular hours are 9:30-4 ET
     * on weekdays. The pre-open view is the window when futures trade and the cash market is closed.
     */
    public static function session(Carbon $now): array
    {
        $et = $now->copy()->setTimezone('America/New_York');
        $dow = (int) $et->dayOfWeek; // 0 = Sunday
        $min = $et->hour * 60 + $et->minute;
        $futures = match (true) {
            $dow === 6 => false,
            $dow === 0 => $min >= 18 * 60,
            $dow === 5 => $min < 17 * 60,
            default => $min < 17 * 60 || $min >= 18 * 60,
        };
        $cash = $dow >= 1 && $dow <= 5 && $min >= 9 * 60 + 30 && $min < 16 * 60;
        // The pre-open view starts with the evening futures session; the 4-6 pm hours after the close belong to the day just ended.
        $evening = $dow === 0 || $min >= 18 * 60 || $min < 9 * 60 + 30;
        $open = $et->copy()->setTime(9, 30);
        if ($min >= 9 * 60 + 30 || $dow === 6 || $dow === 0) {
            $open->addDay();
        }
        while ($open->dayOfWeek === 6 || $open->dayOfWeek === 0) {
            $open->addDay();
        }

        return ['futures_open' => $futures, 'cash_open' => $cash, 'window' => $futures && ! $cash && $evening, 'next_cash_open' => $open->toAtomString(), 'now_et' => $et->toAtomString()];
    }

    private function fetch(): array
    {
        $out = [];
        foreach (self::CONTRACTS as $code => $c) {
            try {
                $r = Http::timeout((int) config('legacy.market.timeout', 4))->withHeaders(['User-Agent' => 'Mozilla/5.0 (McNutt Legacy)', 'Accept' => 'application/json'])
                    ->withoutRedirecting()->get(config('legacy.market.futures_url').rawurlencode($c['symbol']), ['range' => '1d', 'interval' => '5m']);
                $meta = $r->successful() ? ($r->json('chart.result.0.meta') ?? null) : null;
                $closes = $r->successful() ? array_values(array_filter((array) ($r->json('chart.result.0.indicators.quote.0.close') ?? []), 'is_numeric')) : [];
            } catch (\Throwable $e) {
                Log::warning('futures quote failed', ['symbol' => $c['symbol'], 'error' => $e->getMessage()]);
                $meta = null;
                $closes = [];
            }
            $price = is_numeric($meta['regularMarketPrice'] ?? null) ? (float) $meta['regularMarketPrice'] : null;
            $prev = is_numeric($meta['previousClose'] ?? $meta['chartPreviousClose'] ?? null) ? (float) ($meta['previousClose'] ?? $meta['chartPreviousClose']) : null;
            $out[] = ['code' => $code, 'index' => $c['index'], 'contract' => (string) ($meta['shortName'] ?? $c['symbol']), 'price' => $price, 'previous_close' => $prev,
                'change' => $price !== null && $prev ? round($price - $prev, 2) : null, 'change_pct' => $price !== null && $prev ? round(($price - $prev) / $prev, 6) : null,
                'time' => is_numeric($meta['regularMarketTime'] ?? null) ? (int) $meta['regularMarketTime'] : null,
                'spark' => array_map(fn ($v) => round((float) $v, 2), array_slice($closes, -60))];
        }

        return $out;
    }
}

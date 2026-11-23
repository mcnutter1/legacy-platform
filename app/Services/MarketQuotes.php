<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Delayed quotes for the securities the family holds, for today's move and movers on Investments.
 * Only ticker symbols leave the server (no quantities, values, accounts or names).
 */
final class MarketQuotes
{
    private const BATCH = 20;

    /** @param array<string, string> $symbols holding symbol => instrument kind */
    public function quotes(array $symbols, ?Carbon $now = null): array
    {
        $session = MarketFutures::session($now ?? now());
        $wanted = $this->remoteSymbols($symbols);
        if (! config('legacy.market.quotes_enabled') || ! $wanted) {
            return ['enabled' => (bool) config('legacy.market.quotes_enabled'), 'session' => $session, 'as_of' => null, 'quotes' => []];
        }
        $ttl = $session['cash_open'] ? (int) config('legacy.market.cache_seconds', 60) : 600;
        $raw = Cache::remember('market:quotes:'.hash('sha256', implode(',', $wanted)), $ttl, fn () => $this->fetch(array_values($wanted)));
        $out = [];
        foreach ($wanted as $sym => $remote) {
            if (isset($raw[$remote])) {
                $out[$sym] = $raw[$remote];
            }
        }
        $times = array_filter(array_column($out, 'time'));

        return ['enabled' => true, 'session' => $session, 'as_of' => $times ? date(DATE_ATOM, max($times)) : null, 'quotes' => $out,
            'source' => 'Yahoo Finance, delayed and unofficial; mutual funds price once a day after the close'];
    }

    /**
     * Intraday closes per held symbol: '1d' at 5-minute bars, '5d' at 30-minute bars.
     *
     * @param array<string, string> $symbols holding symbol => instrument kind
     */
    public function history(array $symbols, string $range): array
    {
        $range = $range === '5d' ? '5d' : '1d';
        $wanted = $this->remoteSymbols($symbols);
        if (! config('legacy.market.quotes_enabled') || ! $wanted) {
            return ['enabled' => (bool) config('legacy.market.quotes_enabled'), 'range' => $range, 'series' => []];
        }
        $open = MarketFutures::session(now())['cash_open'];
        $ttl = $range === '1d' ? ($open ? (int) config('legacy.market.cache_seconds', 60) : 600) : ($open ? 600 : 1800);
        $interval = $range === '1d' ? '5m' : '30m';
        $raw = Cache::remember("market:history:{$range}:".hash('sha256', implode(',', $wanted)), $ttl, function () use ($wanted, $range, $interval) {
            $out = [];
            foreach (array_chunk(array_values($wanted), self::BATCH) as $chunk) {
                try {
                    $r = Http::timeout((int) config('legacy.market.timeout', 4))->withHeaders(['User-Agent' => 'Mozilla/5.0 (McNutt Legacy)', 'Accept' => 'application/json'])
                        ->withoutRedirecting()->get((string) config('legacy.market.quotes_url'), ['symbols' => implode(',', $chunk), 'range' => $range, 'interval' => $interval]);
                    $body = $r->successful() ? (array) $r->json() : [];
                } catch (\Throwable $e) {
                    Log::warning('market history failed', ['count' => count($chunk), 'error' => $e->getMessage()]);
                    $body = [];
                }
                foreach ($chunk as $sym) {
                    $q = $body[$sym] ?? null;
                    if (! is_array($q)) {
                        continue;
                    }
                    $times = [];
                    $closes = [];
                    foreach ((array) ($q['timestamp'] ?? []) as $i => $t) {
                        $c = $q['close'][$i] ?? null;
                        if (is_numeric($t) && is_numeric($c)) {
                            $times[] = (int) $t;
                            $closes[] = round((float) $c, 4);
                        }
                    }
                    $prev = is_numeric($q['chartPreviousClose'] ?? null) ? (float) $q['chartPreviousClose'] : (is_numeric($q['previousClose'] ?? null) ? (float) $q['previousClose'] : null);
                    if (count($times) > 1) {
                        $out[$sym] = ['times' => $times, 'closes' => $closes, 'previous_close' => $prev === null ? null : round($prev, 4)];
                    }
                }
            }

            return $out;
        });
        $series = [];
        foreach ($wanted as $sym => $remote) {
            if (isset($raw[$remote])) {
                $series[$sym] = $raw[$remote];
            }
        }

        return ['enabled' => true, 'range' => $range, 'series' => $series, 'source' => 'Yahoo Finance, delayed and unofficial'];
    }

    /** Held symbol => the symbol the quote source uses; cash and money-market funds are skipped. */
    private function remoteSymbols(array $symbols): array
    {
        $wanted = [];
        foreach ($symbols as $sym => $kind) {
            $sym = strtoupper(trim((string) $sym));
            if ($sym === '' || $sym === 'CASH' || ! preg_match('/^[A-Z0-9][A-Z0-9.\-]{0,11}$/', $sym) || preg_match('/^[A-Z]{3}XX$/', $sym)) {
                continue;
            }
            $wanted[$sym] = $kind === 'crypto' && ! str_contains($sym, '-') ? $sym.'-USD' : str_replace('.', '-', $sym);
        }
        ksort($wanted);

        return $wanted;
    }

    private function fetch(array $remote): array
    {
        $out = [];
        foreach (array_chunk($remote, self::BATCH) as $chunk) {
            try {
                $r = Http::timeout((int) config('legacy.market.timeout', 4))->withHeaders(['User-Agent' => 'Mozilla/5.0 (McNutt Legacy)', 'Accept' => 'application/json'])
                    ->withoutRedirecting()->get((string) config('legacy.market.quotes_url'), ['symbols' => implode(',', $chunk), 'range' => '1d', 'interval' => '5m']);
                $body = $r->successful() ? (array) $r->json() : [];
            } catch (\Throwable $e) {
                Log::warning('market quotes failed', ['count' => count($chunk), 'error' => $e->getMessage()]);
                $body = [];
            }
            foreach ($chunk as $sym) {
                $q = $body[$sym] ?? null;
                if (! is_array($q)) {
                    continue;
                }
                $closes = array_values(array_filter((array) ($q['close'] ?? []), 'is_numeric'));
                $times = array_values(array_filter((array) ($q['timestamp'] ?? []), 'is_numeric'));
                $prev = is_numeric($q['previousClose'] ?? null) ? (float) $q['previousClose'] : (is_numeric($q['chartPreviousClose'] ?? null) ? (float) $q['chartPreviousClose'] : null);
                $price = $closes ? (float) end($closes) : null;
                // Funds without intraday prints have no live price; their daily NAV isn't today's move.
                if ($price === null || ! $prev || ! $times) {
                    continue;
                }
                $out[$sym] = ['price' => round($price, 4), 'previous_close' => round($prev, 4), 'change' => round($price - $prev, 4),
                    'change_pct' => round(($price - $prev) / $prev, 6), 'time' => (int) end($times),
                    'spark' => array_map(fn ($v) => round((float) $v, 4), array_slice($closes, -80))];
            }
        }

        return $out;
    }
}

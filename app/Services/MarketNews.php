<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Headlines for the holdings moving the portfolio most today, plus broad-market headlines. Only ticker symbols leave the
 * server; titles are shown as plain text and links only when they are https.
 */
final class MarketNews
{
    private const MARKET = '^GSPC';

    /** @param list<array{symbol: string, change_pct: float, gain: float}> $movers already ranked by dollar impact */
    public function digest(array $movers, int $limit = 4): array
    {
        if (! config('legacy.market.news_enabled')) {
            return ['enabled' => false, 'movers' => [], 'market' => []];
        }
        $out = [];
        foreach (array_slice($movers, 0, $limit) as $m) {
            $items = $this->headlines($m['symbol'], 3);
            if ($items) {
                $out[] = $m + ['headlines' => $items];
            }
        }

        return ['enabled' => true, 'movers' => $out, 'market' => $this->headlines(self::MARKET, 4),
            'source' => 'Yahoo Finance headlines; third-party reporting, not advice'];
    }

    private function headlines(string $symbol, int $n): array
    {
        if (! preg_match('/^\^?[A-Z0-9][A-Z0-9.\-]{0,11}$/', $symbol)) {
            return [];
        }

        return Cache::remember('market:news:'.$symbol, 1800, function () use ($symbol, $n) {
            try {
                $r = Http::timeout((int) config('legacy.market.timeout', 4))->withHeaders(['User-Agent' => 'Mozilla/5.0 (McNutt Legacy)', 'Accept' => 'application/json'])
                    ->withoutRedirecting()->get((string) config('legacy.market.news_url'), ['q' => $symbol, 'quotesCount' => 0, 'newsCount' => $n + 2]);
                $news = $r->successful() ? (array) ($r->json('news') ?? []) : [];
            } catch (\Throwable $e) {
                Log::warning('market news failed', ['symbol' => $symbol, 'error' => $e->getMessage()]);
                $news = [];
            }
            $items = [];
            foreach ($news as $x) {
                $title = is_string($x['title'] ?? null) ? trim(mb_substr(strip_tags($x['title']), 0, 200)) : '';
                $link = is_string($x['link'] ?? null) && str_starts_with($x['link'], 'https://') ? mb_substr($x['link'], 0, 500) : null;
                if ($title === '') {
                    continue;
                }
                $items[] = ['title' => $title, 'publisher' => is_string($x['publisher'] ?? null) ? mb_substr($x['publisher'], 0, 60) : null, 'url' => $link,
                    'published_at' => is_numeric($x['providerPublishTime'] ?? null) ? date(DATE_ATOM, (int) $x['providerPublishTime']) : null];
            }

            return array_slice($items, 0, $n);
        });
    }
}

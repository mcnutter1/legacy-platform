<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sell-side analyst consensus for one held stock: 12-month price targets, the buy/hold/sell mix and recent rating changes.
 * Only the ticker symbol leaves the server. Third-party opinions, shown for orientation, not advice.
 */
final class MarketAnalysts
{
    private const UA = ['User-Agent' => 'Mozilla/5.0 (McNutt Legacy)', 'Accept' => 'application/json'];

    public function forecast(string $symbol): ?array
    {
        $sym = strtoupper(trim($symbol));
        if (! config('legacy.market.analysts_enabled') || ! preg_match('/^[A-Z0-9][A-Z0-9.\-]{0,11}$/', $sym)) {
            return null;
        }
        $remote = str_replace('.', '-', $sym);
        $key = "market:analysts:v1:{$remote}";
        if (($hit = Cache::get($key)) !== null) {
            return $hit === false ? null : $hit;
        }
        $raw = $this->summary($remote) ?? $this->summary($remote, true);
        $out = $raw === null ? null : $this->shape($raw);
        Cache::put($key, $out ?? false, $raw === null ? 1800 : 43200);

        return $out;
    }

    private function shape(array $r): ?array
    {
        $f = (array) ($r['financialData'] ?? []);
        $n = fn (string $k) => is_numeric($f[$k]['raw'] ?? null) ? round((float) $f[$k]['raw'], 4) : null;
        $trend = [];
        foreach ((array) ($r['recommendationTrend']['trend'] ?? []) as $t) {
            if (! is_string($t['period'] ?? null)) {
                continue;
            }
            $trend[] = ['period' => $t['period'], 'strong_buy' => (int) ($t['strongBuy'] ?? 0), 'buy' => (int) ($t['buy'] ?? 0), 'hold' => (int) ($t['hold'] ?? 0),
                'sell' => (int) ($t['sell'] ?? 0), 'strong_sell' => (int) ($t['strongSell'] ?? 0)];
        }
        $changes = [];
        $since = now()->subMonths(6)->getTimestamp();
        foreach ((array) ($r['upgradeDowngradeHistory']['history'] ?? []) as $h) {
            if (! is_numeric($h['epochGradeDate'] ?? null) || (int) $h['epochGradeDate'] < $since || count($changes) >= 8) {
                continue;
            }
            $s = fn ($k) => is_string($h[$k] ?? null) ? mb_substr(strip_tags($h[$k]), 0, 60) : null;
            $changes[] = ['date' => gmdate('Y-m-d', (int) $h['epochGradeDate']), 'firm' => $s('firm'), 'action' => $s('action'), 'from' => $s('fromGrade'), 'to' => $s('toGrade'),
                'target' => is_numeric($h['currentPriceTarget'] ?? null) && (float) $h['currentPriceTarget'] > 0 ? round((float) $h['currentPriceTarget'], 2) : null];
        }
        $count = is_numeric($f['numberOfAnalystOpinions']['raw'] ?? null) ? (int) $f['numberOfAnalystOpinions']['raw'] : 0;
        if (! $count && ! $trend) {
            return null;
        }

        return ['current' => $n('currentPrice'), 'analysts' => $count,
            'target' => ['mean' => $n('targetMeanPrice'), 'median' => $n('targetMedianPrice'), 'high' => $n('targetHighPrice'), 'low' => $n('targetLowPrice')],
            'rating' => ['key' => is_string($f['recommendationKey'] ?? null) ? mb_substr($f['recommendationKey'], 0, 20) : null, 'mean' => $n('recommendationMean')],
            'trend' => $trend, 'changes' => $changes, 'as_of' => now()->toAtomString(),
            'source' => 'Analyst consensus via Yahoo Finance; delayed, unofficial third-party opinions, not advice'];
    }

    private function summary(string $remote, bool $fresh = false): ?array
    {
        $session = $this->session($fresh);
        if (! $session) {
            return null;
        }
        try {
            $r = Http::timeout((int) config('legacy.market.timeout', 4) + 2)->withHeaders(self::UA + ['Cookie' => $session['cookie']])->withoutRedirecting()
                ->get(config('legacy.market.analysts_url').rawurlencode($remote), ['modules' => 'financialData,recommendationTrend,upgradeDowngradeHistory', 'crumb' => $session['crumb']]);
            if ($r->status() === 401) {
                Cache::forget('market:yahoo-session');

                return null;
            }

            return $r->successful() ? ((array) ($r->json('quoteSummary.result.0') ?? []) ?: null) : null;
        } catch (\Throwable $e) {
            Log::warning('analyst forecast failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** The quote source wants a session cookie plus a matching crumb for this endpoint; both are cached for six hours. */
    private function session(bool $fresh): ?array
    {
        if ($fresh) {
            Cache::forget('market:yahoo-session');
        }

        return Cache::remember('market:yahoo-session', 21600, function () {
            try {
                $r = Http::timeout((int) config('legacy.market.timeout', 4))->withHeaders(self::UA)->withoutRedirecting()->get((string) config('legacy.market.session_url'));
                $cookie = collect($r->headers()['Set-Cookie'] ?? [])->map(fn ($c) => trim(explode(';', $c)[0]))->filter(fn ($c) => preg_match('/^[A-Za-z0-9_]+=/', $c))->implode('; ');
                if ($cookie === '') {
                    return null;
                }
                $crumb = trim(Http::timeout((int) config('legacy.market.timeout', 4))->withHeaders(['User-Agent' => self::UA['User-Agent'], 'Cookie' => $cookie])->withoutRedirecting()
                    ->get((string) config('legacy.market.crumb_url'))->body());

                return preg_match('#^[A-Za-z0-9./_\-]{5,32}$#', $crumb) ? ['cookie' => $cookie, 'crumb' => $crumb] : null;
            } catch (\Throwable $e) {
                Log::warning('quote session failed', ['error' => $e->getMessage()]);

                return null;
            }
        });
    }
}

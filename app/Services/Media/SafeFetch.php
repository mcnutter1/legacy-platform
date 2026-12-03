<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Http;

/**
 * Outbound GET for public images and image-source APIs. HTTPS only, public addresses only (every redirect hop is
 * re-checked and the connection is pinned to the vetted IP), bounded size and time. Responses are data.
 */
final class SafeFetch
{
    public const UA = 'McNuttLegacy/1.0 (+https://legacy.mcnutt.cloud; family office image fetcher)';

    /** @return array{status: int, body: string, type: string, url: string}|null null when blocked, failed or too large */
    /** Test hook: fn (string $host): string[] replaces DNS lookups. */
    public static ?\Closure $resolver = null;

    public static function get(string $url, array $headers = [], ?int $maxBytes = null, int $redirects = 3): ?array
    {
        $maxBytes ??= (int) config('legacy.media.max_download_bytes');
        for ($hop = 0; $hop <= $redirects; $hop++) {
            [$ok, $host, $ip] = self::vet($url);
            if (! $ok) {
                return null;
            }
            $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
            try {
                $res = Http::withHeaders($headers)->withUserAgent(self::UA)->timeout((int) config('legacy.media.timeout'))->connectTimeout(8)
                    ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"], CURLOPT_MAXFILESIZE => $maxBytes]])
                    ->get($url);
            } catch (\Throwable) {
                return null;
            }
            if ($res->status() >= 300 && $res->status() < 400 && ($loc = $res->header('Location'))) {
                $url = self::absolute($url, $loc);

                continue;
            }
            $body = $res->body();
            if (strlen($body) > $maxBytes) {
                return null;
            }

            return ['status' => $res->status(), 'body' => $body, 'type' => strtolower(trim(explode(';', (string) $res->header('Content-Type'))[0])), 'url' => $url];
        }

        return null;
    }

    public static function json(string $url, array $headers = []): ?array
    {
        $r = self::get($url, $headers + ['Accept' => 'application/json'], 4 * 1024 * 1024);
        if (! $r || $r['status'] !== 200) {
            return null;
        }
        $j = json_decode($r['body'], true);

        return is_array($j) ? $j : null;
    }

    /** @return array{0: bool, 1: string, 2: string} */
    public static function vet(string $url): array
    {
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        if (($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['user']) || isset($p['pass'])) {
            return [false, $host, ''];
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [self::publicIp($host), $host, $host];
        }
        if (! str_contains($host, '.') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || $host === 'localhost') {
            return [false, $host, ''];
        }
        $ips = (self::$resolver ? (self::$resolver)($host) : @gethostbynamel($host)) ?: [];
        foreach ($ips as $ip) {
            if (! self::publicIp($ip)) {
                return [false, $host, ''];
            }
        }

        return [$ips !== [], $host, $ips[0] ?? ''];
    }

    public static function publicIp(string $ip): bool
    {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    private static function absolute(string $base, string $loc): string
    {
        if (preg_match('#^https?://#i', $loc)) {
            return $loc;
        }
        $p = parse_url($base);
        $root = 'https://'.$p['host'];

        return str_starts_with($loc, '/') ? $root.$loc : $root.rtrim(dirname($p['path'] ?? '/'), '/').'/'.$loc;
    }
}

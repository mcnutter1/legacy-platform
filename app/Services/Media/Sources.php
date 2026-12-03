<?php

namespace App\Services\Media;

/**
 * Where images come from. Each finder returns candidates (best first) as
 * {url, source, page_url?, license?, attribution?, headers?}; nothing is generated. Wikidata/Wikimedia give logos
 * (P154) and freely licensed photos, Logo.dev brand logos by domain/ticker/name when keys are set, a public favicon
 * service the site's own icon, and Google Street View a home's street-level photo (relayed, never stored).
 */
final class Sources
{
    private const WIKIDATA = 'https://www.wikidata.org/w/api.php';

    private const COMMONS = 'https://commons.wikimedia.org/w/api.php';

    /** Free licenses accepted for Commons photos (logos on Commons are free or public-domain text logos by policy). */
    private const FREE = '/^(cc0|public domain|pd|cc[ -]by(-sa)?[ -]?[0-9.]*|attribution|gfdl)/i';

    public function __construct(private readonly array $keys = []) {}

    // ------------------------------------------------------------ logos

    /** @return list<array> */
    public function logos(string $name, ?string $domain, ?string $ticker, ?string $instrumentKind = null): array
    {
        $out = [];
        $pk = $this->keys['logo_dev']['publishable'] ?? null;
        $domain ??= $this->domainFor($name);
        if ($pk) {
            $q = http_build_query(['token' => $pk, 'size' => 256, 'format' => 'png', 'retina' => 'true', 'fallback' => '404']);
            if ($ticker) {
                $path = $instrumentKind === 'crypto' ? 'crypto/'.rawurlencode(strtolower($ticker)) : 'ticker/'.rawurlencode(strtoupper($ticker));
                $out[] = ['url' => "https://img.logo.dev/{$path}?{$q}", 'source' => 'logo_dev', 'page_url' => 'https://logo.dev', 'attribution' => 'Logos provided by Logo.dev'];
            }
            if ($domain) {
                $out[] = ['url' => 'https://img.logo.dev/'.rawurlencode($domain)."?{$q}", 'source' => 'logo_dev', 'page_url' => 'https://logo.dev', 'attribution' => 'Logos provided by Logo.dev'];
            }
        }
        $entities = $ticker ? $this->wikidata($name, $ticker) : [];
        foreach ($ticker ? [] : self::variants($name) as $v) {
            if ($entities = $this->wikidata($v, null)) {
                break;
            }
        }
        foreach ($entities as $e) {
            if ($e['logo']) {
                $f = $this->commonsFile($e['logo'], 512);
                if ($f) {
                    $out[] = $f + ['source' => 'wikimedia'];
                }
            }
            $domain ??= $e['domain'];
        }
        if ($domain) {
            $out[] = ['url' => 'https://www.google.com/s2/favicons?'.http_build_query(['domain' => $domain, 'sz' => 256]), 'source' => 'favicon', 'page_url' => "https://{$domain}",
                'attribution' => "Site icon of {$domain}"];
        }

        return $out;
    }

    /** The company's web domain from Logo.dev search (when a secret key is set), else from Wikidata's official website — only for a result with the same name. */
    public function domainFor(string $name): ?string
    {
        $sk = $this->keys['logo_dev']['secret'] ?? null;
        foreach (self::variants($name) as $name) {
            if ($sk) {
                $r = SafeFetch::json('https://api.logo.dev/search?'.http_build_query(['q' => $name]), ['Authorization' => "Bearer {$sk}"]);
                foreach (is_array($r) ? array_slice($r, 0, 5) : [] as $hit) {
                    $d = strtolower((string) ($hit['domain'] ?? ''));
                    if (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $d) && self::sameName($name, (string) ($hit['name'] ?? ''), $d)) {
                        return $d;
                    }
                }
            }
            foreach ($this->wikidata($name, null) as $e) {
                if ($e['domain']) {
                    return $e['domain'];
                }
            }
        }

        return null;
    }

    /** "Acme Co / Parent" → both names; "Legal Name d/b/a Brand" → the brand. */
    public static function variants(string $name): array
    {
        $name = trim(preg_replace('/\s*\([^)]*\)/', '', $name));
        if (preg_match('/\b(?:d\/b\/a|dba)\b\s*(.+)$/i', $name, $m)) {
            $name = trim($m[1]);
        }

        $out = [];
        foreach (preg_split('/\s+\/\s+/', $name) as $part) {
            $out[] = trim($part);
            // "Bank Name - Personal": the label after the dash is the account's, not the company's.
            if (preg_match('/^(.+?)\s+[-–—]\s+.+$/u', $part, $m)) {
                $out[] = trim($m[1]);
            }
        }

        return array_values(array_unique(array_filter($out, fn ($v) => $v !== '')));
    }

    private const STOP = ['inc', 'llc', 'ltd', 'co', 'corp', 'corporation', 'company', 'the', 'of', 'and', 'plc', 'na', 'lp', 'llp', 'pc', 'a'];

    private const GENERIC = ['insurance', 'bank', 'mortgage', 'services', 'service', 'financial', 'finance', 'credit', 'union', 'group', 'holdings', 'technologies',
        'technology', 'servicing', 'saving', 'trust', 'investment', 'national', 'federal', 'mutual', 'loan', 'association', 'companie', 'partner', 'personal'];

    /** @return list<string> */
    private static function tokens(string $s): array
    {
        $s = mb_strtolower(preg_replace('/\.(com|net|org|io|co|us)\b/i', '', $s));
        $t = preg_split('/[^a-z0-9]+/', str_replace(['&', "'"], [' ', ''], $s), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(array_map(fn ($w) => strlen($w) > 4 && str_ends_with($w, 's') ? substr($w, 0, -1) : $w, $t), fn ($w) => ! in_array($w, self::STOP, true)));
    }

    /**
     * Whether a search hit names the same organisation: its words are all in the query and it has every distinctive
     * (non-generic) word of the query — so "New Jersey" is not "New Jersey Molding" and "Andrea" is not "Schwab".
     */
    public static function sameName(string $query, string $candidate, ?string $domain = null): bool
    {
        $q = self::tokens($query);
        $n = self::tokens($candidate);
        if (! $q) {
            return false;
        }
        $sld = $domain ? preg_replace('/[^a-z0-9]/', '', explode('.', $domain)[0]) : null;
        if (implode('', $q) === implode('', $n) || ($sld && $sld === implode('', $q))) {
            return true;
        }
        if (! $n) {
            return false;
        }
        $distinct = array_values(array_diff($q, self::GENERIC)) ?: $q;
        if (array_diff(array_diff($n, self::GENERIC), $q) || array_diff($distinct, $n)) {
            return false;
        }
        if (! array_diff($q, $n)) {
            // Same words, or the hit only adds generic ones ("Group"); added words must be on a US-style domain.
            return ! array_diff($n, $q) || ! $domain || (bool) preg_match('/\.(com|net|org|us)$/', $domain);
        }

        // The hit drops words ("Examplco" for "Examplco Insurance"): only its own exact domain proves it is the company.
        return $sld !== null && $sld === implode('', $n);
    }

    /**
     * Organisations on Wikidata matching a name (or listed with a ticker): logo file and web domain.
     *
     * @return list<array{id: string, label: string, logo: ?string, domain: ?string}>
     */
    public function wikidata(string $name, ?string $ticker): array
    {
        static $memo = [];
        $k = mb_strtolower($name).'|'.$ticker;
        if (isset($memo[$k])) {
            return $memo[$k];
        }
        $ids = [];
        if ($ticker) {
            $r = SafeFetch::json(self::WIKIDATA.'?'.http_build_query(['action' => 'query', 'list' => 'search', 'srsearch' => 'haswbstatement:P249='.strtoupper($ticker), 'srlimit' => 3, 'format' => 'json']));
            foreach ($r['query']['search'] ?? [] as $hit) {
                $ids[] = (string) $hit['title'];
            }
        }
        if (! $ids && trim($name) !== '') {
            $r = SafeFetch::json(self::WIKIDATA.'?'.http_build_query(['action' => 'wbsearchentities', 'search' => mb_substr($name, 0, 120), 'language' => 'en', 'type' => 'item', 'limit' => 5, 'format' => 'json']));
            foreach ($r['search'] ?? [] as $hit) {
                $ids[] = (string) $hit['id'];
            }
        }
        if (! $ids) {
            return $memo[$k] = [];
        }
        $r = SafeFetch::json(self::WIKIDATA.'?'.http_build_query(['action' => 'wbgetentities', 'ids' => implode('|', array_slice($ids, 0, 5)), 'props' => 'claims|labels', 'languages' => 'en', 'format' => 'json']));
        $out = [];
        foreach ($ids as $id) {
            $e = $r['entities'][$id] ?? null;
            if (! $e) {
                continue;
            }
            $claim = fn (string $p) => $e['claims'][$p][0]['mainsnak']['datavalue']['value'] ?? null;
            $instances = array_map(fn ($c) => $c['mainsnak']['datavalue']['value']['id'] ?? null, $e['claims']['P31'] ?? []);
            if (in_array('Q5', $instances, true)) {
                continue; // a person, not an organisation
            }
            $site = $claim('P856');
            $host = is_string($site) ? strtolower((string) parse_url($site, PHP_URL_HOST)) : null;
            $out[] = ['id' => $id, 'label' => (string) ($e['labels']['en']['value'] ?? $id), 'logo' => is_string($claim('P154')) ? $claim('P154') : null,
                'domain' => $host ? preg_replace('/^www\./', '', $host) : null];
        }

        if (! $ticker) {
            $out = array_values(array_filter($out, fn ($e) => self::sameName($name, $e['label'], $e['domain'])));
        }
        // Names are ambiguous ("Travelers"): prefer the organisation with a logo and a website, then an exact name match.
        $norm = fn (string $x) => preg_replace('/[^a-z0-9]+/', '', mb_strtolower($x));
        usort($out, fn ($a, $b) => (($b['logo'] ? 2 : 0) + ($b['domain'] ? 1 : 0) + ($norm($b['label']) === $norm($name) ? 2 : 0))
            <=> (($a['logo'] ? 2 : 0) + ($a['domain'] ? 1 : 0) + ($norm($a['label']) === $norm($name) ? 2 : 0)));

        return $memo[$k] = $out;
    }

    // ------------------------------------------------------------ photos

    /** Freely licensed Commons photos for a search (vehicle or boat make/model/year), largest landscape first. */
    public function commonsPhotos(string $query, int $limit = 3, array $mustContain = []): array
    {
        $r = SafeFetch::json(self::COMMONS.'?'.http_build_query(['action' => 'query', 'generator' => 'search', 'gsrsearch' => $query.' filetype:bitmap', 'gsrnamespace' => 6,
            'gsrlimit' => 12, 'prop' => 'imageinfo', 'iiprop' => 'url|size|extmetadata', 'iiurlwidth' => 1600, 'format' => 'json']));
        $pages = array_values($r['query']['pages'] ?? []);
        // A reference photo should show the whole thing from the front/side, not its interior, engine or a badge.
        $rank = fn (array $p) => ($p['index'] ?? 99)
            + (preg_match('/interior|dashboard|cockpit|engine|motor|seat|badge|emblem|logo|wheel|rim|detail|console|trunk|cabin|helm/i', (string) ($p['title'] ?? '')) ? 50 : 0)
            + (preg_match('/rear|back view|heck/i', (string) ($p['title'] ?? '')) ? 20 : 0)
            - (preg_match('/front|side|exterior|profile|3\/4|three quarter/i', (string) ($p['title'] ?? '')) ? 5 : 0);
        usort($pages, fn ($a, $b) => $rank($a) <=> $rank($b));
        $out = [];
        foreach ($pages as $p) {
            $ii = $p['imageinfo'][0] ?? null;
            if (! $ii || ($ii['width'] ?? 0) < 800 || ($ii['width'] ?? 0) < ($ii['height'] ?? 0)) {
                continue;
            }
            $title = mb_strtolower(str_replace(['_', '-'], ' ', (string) ($p['title'] ?? '')));
            foreach ($mustContain as $w) {
                if (! str_contains($title, mb_strtolower(str_replace(['_', '-'], ' ', (string) $w)))) {
                    continue 2;
                }
            }
            $c = $this->fromImageInfo($ii);
            if ($c) {
                $out[] = $c + ['source' => 'wikimedia'];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Street-level photo of an address when a Google key is set and imagery exists there. */
    public function streetView(string $address): ?array
    {
        $key = $this->keys['google_maps']['api_key'] ?? null;
        if (! $key || trim($address) === '') {
            return null;
        }
        $meta = SafeFetch::json('https://maps.googleapis.com/maps/api/streetview/metadata?'.http_build_query(['location' => $address, 'source' => 'outdoor', 'key' => $key]));
        if (($meta['status'] ?? '') !== 'OK') {
            return null;
        }

        return ['url' => 'https://maps.googleapis.com/maps/api/streetview?'.http_build_query(['size' => '640x400', 'scale' => 2, 'location' => $address, 'fov' => 75, 'source' => 'outdoor', 'key' => $key]),
            'source' => 'streetview', 'attribution' => '© Google'.(isset($meta['copyright']) ? ' · '.str_replace('© ', '', (string) $meta['copyright']) : ''), 'license' => 'Google Maps Platform terms',
            'date' => $meta['date'] ?? null];
    }

    // ------------------------------------------------------------ helpers

    private function commonsFile(string $file, int $width): ?array
    {
        $r = SafeFetch::json(self::COMMONS.'?'.http_build_query(['action' => 'query', 'titles' => 'File:'.$file, 'prop' => 'imageinfo', 'iiprop' => 'url|size|extmetadata', 'iiurlwidth' => $width, 'format' => 'json']));
        $ii = array_values($r['query']['pages'] ?? [])[0]['imageinfo'][0] ?? null;

        return $ii ? $this->fromImageInfo($ii, true) : null;
    }

    private function fromImageInfo(array $ii, bool $logo = false): ?array
    {
        $m = $ii['extmetadata'] ?? [];
        $license = trim(strip_tags((string) ($m['LicenseShortName']['value'] ?? '')));
        if (! $logo && ! preg_match(self::FREE, $license)) {
            return null;
        }
        $artist = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($m['Artist']['value'] ?? ''))));
        $url = (string) ($ii['thumburl'] ?? $ii['url'] ?? '');
        if (! str_starts_with($url, 'https://') || ! str_ends_with(strtolower((string) parse_url($url, PHP_URL_HOST)), '.wikimedia.org')) {
            return null;
        }

        return ['url' => $url, 'page_url' => (string) ($ii['descriptionurl'] ?? ''), 'license' => $license ?: null,
            'attribution' => trim(($artist !== '' ? $artist.' · ' : '').($license ?: 'Wikimedia Commons').' · Wikimedia Commons')];
    }
}

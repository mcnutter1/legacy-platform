<?php

namespace App\Services\Media;

use App\Resources\Registry;
use App\Services\Integrations\InstitutionRules;
use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Logos and photos for records. Which records get one, how each is looked up, the person's choices (pinned image,
 * pasted link, upload, none) and authorized reads. Lookups run in the `media.resolve` background job only.
 */
final class MediaService
{
    /** type => [role, domain]. */
    public const SUBJECTS = [
        'accounts' => ['logo', 'ledger'], 'liabilities' => ['logo', 'debt'], 'insurance_policies' => ['logo', 'insurance'],
        'employments' => ['logo', 'compensation'], 'contacts' => ['logo', 'governance'], 'person_programs' => ['logo', 'household'],
        'instruments' => ['logo', 'portfolio'], 'properties' => ['photo', 'real_estate'], 'assets' => ['photo', 'assets'],
    ];

    /** Fields that change what a record's image search looks for. */
    public const LOOKUP_FIELDS = ['name', 'institution', 'lender', 'payee', 'carrier', 'employer_name', 'organization', 'email', 'program', 'symbol', 'kind',
        'address_line', 'city', 'state', 'postal_code', 'make', 'model', 'model_year'];

    public const PROVIDERS = [
        'logo_dev' => ['label' => 'Logo.dev', 'fields' => ['publishable' => 'Publishable key (pk_…)', 'secret' => 'Secret key (sk_…)'], 'url' => 'https://logo.dev'],
        'google_maps' => ['label' => 'Google Street View', 'fields' => ['api_key' => 'Maps API key (Street View Static API enabled)'], 'url' => 'https://developers.google.com/maps/documentation/streetview'],
    ];

    private const FREE_MAIL = ['gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'aol.com', 'icloud.com', 'me.com', 'msn.com', 'live.com', 'comcast.net', 'verizon.net', 'optonline.net', 'proton.me', 'protonmail.com'];

    /** Fund families by a word in the fund's name, for funds whose ticker the logo services don't know. */
    private const FUND_FAMILIES = [
        'franklin' => 'franklintempleton.com', 'templeton' => 'franklintempleton.com', 'first trust' => 'ftportfolios.com', 'mfs ' => 'mfs.com',
        'victory' => 'vcm.com', 'aristotle' => 'aristotlecap.com', 'stone ridge' => 'stoneridgeam.com', 'locorr' => 'locorrfunds.com',
        'private shares fund' => 'privatesharesfund.com', 'vanguard' => 'vanguard.com', 'fidelity' => 'fidelity.com', 'ishares' => 'ishares.com',
        'schwab' => 'schwab.com', 'spdr' => 'ssga.com', 'invesco' => 'invesco.com', 'pimco' => 'pimco.com', 'blackrock' => 'blackrock.com',
        't. rowe' => 'troweprice.com', 't rowe' => 'troweprice.com', 'american funds' => 'capitalgroup.com', 'jpmorgan' => 'jpmorgan.com',
        'goldman sachs' => 'gsam.com', 'nuveen' => 'nuveen.com', 'dimensional' => 'dimensional.com', 'dfa ' => 'dimensional.com',
        'wisdomtree' => 'wisdomtree.com', 'vaneck' => 'vaneck.com', 'global x' => 'globalxetfs.com', 'ark ' => 'ark-funds.com',
        'janus' => 'janushenderson.com', 'columbia' => 'columbiathreadneedleus.com', 'putnam' => 'putnam.com', 'hartford' => 'hartfordfunds.com',
        'principal' => 'principal.com', 'lord abbett' => 'lordabbett.com', 'eaton vance' => 'eatonvance.com', 'john hancock' => 'jhinvestments.com',
        'tiaa' => 'tiaa.org', 'dodge & cox' => 'dodgeandcox.com', 'oakmark' => 'oakmark.com', 'pgim' => 'pgim.com', 'northern' => 'northerntrust.com',
    ];

    /** Loyalty-program brands by a pattern on the program name → the brand's website (its logo is the program's). */
    private const PROGRAM_BRANDS = [
        '/united|mileageplus/i' => 'united.com', '/delta|skymiles/i' => 'delta.com', '/aadvantage|american airlines/i' => 'aa.com', '/southwest|rapid rewards/i' => 'southwest.com',
        '/alaska air|mileage plan|atmos/i' => 'alaskaair.com', '/jetblue|trueblue/i' => 'jetblue.com', '/frontier/i' => 'flyfrontier.com', '/spirit/i' => 'spirit.com',
        '/aeroplan|air canada/i' => 'aircanada.com', '/british airways|executive club|avios/i' => 'britishairways.com', '/flying blue|air france/i' => 'airfrance.us',
        '/emirates|skywards/i' => 'emirates.com', '/virgin atlantic|flying club/i' => 'virginatlantic.com', '/krisflyer|singapore airlines/i' => 'singaporeair.com',
        '/membership rewards|american express|\\bamex\\b/i' => 'americanexpress.com', '/ultimate rewards|\\bchase\\b/i' => 'chase.com', '/thankyou|\\bciti/i' => 'citi.com',
        '/discover/i' => 'discover.com', '/capital one/i' => 'capitalone.com', '/wells fargo/i' => 'wellsfargo.com', '/\\bbilt\\b/i' => 'biltrewards.com',
        '/hilton/i' => 'hilton.com', '/marriott|bonvoy/i' => 'marriott.com', '/hyatt/i' => 'hyatt.com', '/\\bihg\\b|intercontinental/i' => 'ihg.com', '/wyndham/i' => 'wyndhamhotels.com',
        '/choice privileges|choice hotels/i' => 'choicehotels.com', '/accor|live limitless/i' => 'accor.com', '/best western/i' => 'bestwestern.com',
        '/hertz/i' => 'hertz.com', '/national|emerald club/i' => 'nationalcar.com', '/enterprise/i' => 'enterprise.com', '/\\bavis\\b/i' => 'avis.com', '/budget/i' => 'budget.com',
        '/amtrak/i' => 'amtrak.com', '/costco/i' => 'costco.com', '/best buy/i' => 'bestbuy.com', '/\\btsa\\b|precheck|known trav/i' => 'tsa.gov', '/global entry|nexus/i' => 'cbp.gov',
        '/\\bclear\\b/i' => 'clearme.com', '/priority pass/i' => 'prioritypass.com', '/opentable/i' => 'opentable.com', '/amazon/i' => 'amazon.com', '/starbucks/i' => 'starbucks.com',
    ];

    public static function programBrand(string $program): ?string
    {
        foreach (self::PROGRAM_BRANDS as $re => $domain) {
            if (preg_match($re, $program)) {
                return $domain;
            }
        }

        return null;
    }

    public static function fundFamily(string $name): ?string
    {
        $n = ' '.mb_strtolower($name).' ';
        foreach (self::FUND_FAMILIES as $word => $domain) {
            if (str_contains($n, ' '.$word)) {
                return $domain;
            }
        }

        return null;
    }

    private const PIPELINE = 2;

    private const NO_LOGO_INSTRUMENTS = ['cash', 'cd', 'treasury', 'bond', 'money_market', 'option', 'private', 'other'];

    public function __construct(private readonly AccessContext $ctx) {}

    // ------------------------------------------------------------ reads

    /** Adds `_image` {url, role, source, attribution} to already-authorized presented rows. */
    public static function attach(string $type, array $rows): array
    {
        if (! isset(self::SUBJECTS[$type]) || ! $rows || ! ($ws = AccessContext::current()?->workspace->id)) {
            return $rows;
        }
        $links = self::linksFor($ws, $type, array_column($rows, 'id'));
        foreach ($rows as &$r) {
            $r['_image'] = $links[$r['id'] ?? ''] ?? null;
        }

        return $rows;
    }

    /** id => image for every visible record of a type that has one (for pages not built from resource lists). */
    public function map(string $type): array
    {
        [, $domain] = self::SUBJECTS[$type] ?? throw ApiError::notFound();
        if (! $this->ctx->canAny($domain)) {
            return [];
        }
        $q = DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', $type)->whereNotNull('media_id')->where('status', '!=', 'none');
        $ids = $q->pluck('subject_id')->all();
        if (! $ids) {
            return $type === 'properties' ? $this->streetViewMap() : [];
        }
        $visible = $this->visible($type, $ids);
        $out = array_intersect_key(self::linksFor($this->ctx->workspace->id, $type, $visible), array_flip($visible)) + ($type === 'properties' ? $this->streetViewMap() : []);
        if ($type === 'instruments') {
            // Lists of movers and dividends know only the ticker.
            foreach (DB::table('instruments')->whereIn('id', array_keys($out))->pluck('symbol', 'id') as $iid => $sym) {
                $out['sym:'.strtoupper((string) $sym)] ??= $out[$iid];
            }
        }

        return $out;
    }

    /** Current image, the other candidates found, and the search used, for the change-image dialog. */
    public function detail(string $type, string $id): array
    {
        $row = $this->subject($type, $id, 'read');
        $rm = DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', $type)->where('subject_id', $row->id)->first();
        $cands = [];
        foreach (json_decode((string) ($rm->candidates ?? '[]'), true) ?: [] as $mid) {
            $m = DB::table('media')->where('workspace_id', $this->ctx->workspace->id)->where('id', $mid)->first();
            if ($m) {
                $cands[] = self::present($m, $rm->role);
            }
        }
        [$query, $domain] = $this->lookupTerms($type, $row);

        return ['role' => self::SUBJECTS[$type][0], 'status' => $rm->status ?? 'auto', 'current' => (self::linksFor($this->ctx->workspace->id, $type, [$row->id])[$row->id] ?? null),
            'candidates' => $cands, 'query' => $rm->query ?? $query, 'domain' => $rm->domain ?? $domain, 'resolved_at' => $rm->resolved_at ?? null, 'error' => $rm->error ?? null];
    }

    /** The media row if any record the caller can read uses it. */
    public function readable(string $mediaId): object
    {
        $m = DB::table('media')->where('workspace_id', $this->ctx->workspace->id)->where('id', $mediaId)->first() ?? throw ApiError::notFound();
        foreach (DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where(fn ($q) => $q->where('media_id', $m->id)->orWhere('candidates', 'like', '%'.$m->id.'%'))
            ->get(['subject_type', 'subject_id']) as $l) {
            if (isset(self::SUBJECTS[$l->subject_type]) && $this->visible($l->subject_type, [$l->subject_id])) {
                return $m;
            }
        }

        throw ApiError::notFound();
    }

    // ------------------------------------------------------------ choices

    public function setFromUrl(string $type, string $id, string $url): array
    {
        $row = $this->subject($type, $id, 'write');
        $role = self::SUBJECTS[$type][0];
        $r = SafeFetch::get($url);
        if (! $r || $r['status'] !== 200) {
            throw new ApiError('fetch_failed', 'That link could not be downloaded (it must be a public https image).', 422);
        }
        $mid = ImageStore::store($this->ctx->workspace->id, $r['body'], $role, ['source' => 'link', 'source_url' => mb_substr($url, 0, 2000), 'page_url' => $url, 'license' => 'Chosen by the owner']);
        if (! $mid) {
            throw new ApiError('not_an_image', 'That link is not a usable image (JPEG, PNG, WebP or GIF, large enough to show).', 422);
        }

        return $this->choose($type, $row, $mid, 'pinned', 'media.linked');
    }

    public function setFromUpload(string $type, string $id, string $bytes, string $filename): array
    {
        $row = $this->subject($type, $id, 'write');
        $mid = ImageStore::store($this->ctx->workspace->id, $bytes, self::SUBJECTS[$type][0], ['source' => 'upload', 'license' => 'Owner’s photo', 'attribution' => mb_substr(basename($filename), 0, 120)]);
        if (! $mid) {
            throw new ApiError('not_an_image', 'Upload a JPEG, PNG, WebP or GIF image that is large enough to show.', 422);
        }

        return $this->choose($type, $row, $mid, 'pinned', 'media.uploaded');
    }

    /** Pick one of the found candidates, hide the image, go back to automatic, or change the search terms. */
    public function update(string $type, string $id, array $in): array
    {
        $row = $this->subject($type, $id, 'write');
        $rm = $this->link($type, $row);
        if (isset($in['media_id'])) {
            if (! in_array($in['media_id'], json_decode((string) $rm->candidates, true) ?: [], true)) {
                throw ApiError::notFound();
            }

            return $this->choose($type, $row, (string) $in['media_id'], 'pinned', 'media.pinned');
        }
        $set = ['updated_at' => now()];
        if (array_key_exists('query', $in) || array_key_exists('domain', $in)) {
            $domain = $in['domain'] ?? null;
            if ($domain !== null && $domain !== '' && ! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain = strtolower(preg_replace('#^https?://(www\.)?|/.*$#i', '', (string) $domain)))) {
                throw new ApiError('validation_failed', 'Enter a web domain such as example.com.', 422, ['domain' => ['invalid']]);
            }
            $set += ['query' => isset($in['query']) ? (mb_substr(trim((string) $in['query']), 0, 255) ?: null) : $rm->query, 'domain' => $domain ?: null, 'fingerprint' => null, 'status' => 'auto'];
        }
        if (($in['status'] ?? null) === 'none') {
            $set += ['status' => 'none', 'media_id' => null];
        } elseif (($in['status'] ?? null) === 'auto') {
            $set += ['status' => 'auto', 'fingerprint' => null];
        }
        DB::table('record_media')->where('id', $rm->id)->update($set);
        Audit::log('media.updated', $type, $row->id, ['status' => $set['status'] ?? $rm->status], scopeId: $row->scope_id ?? null);

        return $this->detail($type, $row->id);
    }

    // ------------------------------------------------------------ resolution (background job)

    /** Records that need a search: never searched, terms changed, or a failed search due for retry. */
    public function pending(?string $type = null, int $limit = 0): array
    {
        $limit = $limit ?: (int) config('legacy.media.batch');
        $out = [];
        foreach ($type ? [$type => self::SUBJECTS[$type]] : self::SUBJECTS as $t => [, $domain]) {
            if (! $this->ctx->canAny($domain)) {
                continue;
            }
            $def = Registry::get($t);
            $q = DB::table($def['table'] ?? $t)->whereNull('archived_at');
            if (! ($def['unscoped'] ?? false)) {
                $this->ctx->constrain($q, $domain, 'write');
            } else {
                $q->where('workspace_id', $this->ctx->workspace->id);
            }
            $links = DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', $t)->get()->keyBy('subject_id');
            foreach ($q->get() as $row) {
                $l = $links[$row->id] ?? null;
                if ($l && ($l->status !== 'auto' || ($l->fingerprint === $this->fingerprint($t, $row, $l) && ($l->media_id || ($l->resolved_at && $l->resolved_at > now()->subDays((int) config('legacy.media.retry_days')))))) ) {
                    continue;
                }
                $out[] = [$t, $row];
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }

    /** @return array{found: bool, source: ?string} */
    public function resolve(string $type, object $row): array
    {
        $rm = $this->link($type, $row);
        if ($rm->status !== 'auto') {
            return ['found' => (bool) $rm->media_id, 'source' => null];
        }
        $role = self::SUBJECTS[$type][0];
        [$query, $domain, $ticker, $kind] = $this->lookupTerms($type, $row, $rm);
        $sources = new Sources($this->keys());
        $found = [];
        $error = null;
        $candidates = [];
        try {
            if ($role === 'logo') {
                if ($query !== '' || $ticker || $domain) {
                    $ck = 'media:brand:v5:'.$this->ctx->workspace->id.':'.sha1(mb_strtolower($query).'|'.$domain.'|'.$ticker);
                    $cached = Cache::get($ck);
                    $found = is_array($cached) ? $cached : $this->fetchAll($sources->logos($query, $domain, $ticker, $kind), $role, 3);
                    Cache::put($ck, $found, now()->addDays(30));
                }
            } elseif ($type === 'properties') {
                if ($sv = $sources->streetView($this->address($row))) {
                    $candidates[] = ['streetview' => true] + $sv;
                }
            } elseif ($query !== '') {
                // The file must be about this make and model, not just mention the words.
                $found = $this->fetchAll($sources->commonsPhotos($query, 3, array_filter([$row->make ?? null, strtok((string) ($row->model ?? ''), ' ') ?: null])), $role, 3);
            }
        } catch (\Throwable $e) {
            report($e);
            $error = 'Search failed; it will be retried.';
        }
        $ids = array_values(array_filter(array_column($found, 'id')));
        // query/domain hold only the owner's own search words: storing the automatic ones would freeze the lookup.
        DB::table('record_media')->where('id', $rm->id)->update(['media_id' => $ids[0] ?? null, 'candidates' => json_encode($ids),
            'fingerprint' => $this->fingerprint($type, $row, $rm), 'resolved_at' => now(), 'error' => $error ?? ($ids || $candidates ? null : 'No image found'), 'updated_at' => now()]);

        return ['found' => (bool) $ids || (bool) $candidates, 'source' => $found[0]['source'] ?? ($candidates ? 'streetview' : null)];
    }

    /**
     * Queue a search: one record (an explicit refresh), or the shared batch for everything still missing an image
     * (skipped when one is already waiting). Never fails the caller.
     */
    public static function queue(AccessContext $ctx, ?string $type = null, ?string $id = null, bool $force = false): ?array
    {
        try {
            if (! $id && DB::table('compute_jobs')->where('workspace_id', $ctx->workspace->id)->where('type', 'media.resolve')->where('status', 'queued')->whereNull('subject_id')->exists()) {
                return null;
            }
            $job = app(\App\Jobs\JobService::class)->enqueue($ctx, 'media.resolve', array_filter(['subject_type' => $id ? $type : null, 'subject_id' => $id, 'force' => $force ?: null]), $id ? $type : null, $id, null, 200);

            return ['id' => $job->id, 'type' => $job->type, 'status' => $job->status];
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    // ------------------------------------------------------------ provider keys

    public function providers(): array
    {
        $rows = DB::table('media_providers')->where('workspace_id', $this->ctx->workspace->id)->get()->keyBy('provider');
        $out = [];
        foreach (self::PROVIDERS as $k => $p) {
            $r = $rows[$k] ?? null;
            $out[] = ['provider' => $k, 'label' => $p['label'], 'url' => $p['url'], 'fields' => $p['fields'], 'configured' => (bool) ($r?->credential_encrypted),
                'enabled' => $r ? (bool) $r->enabled : false, 'hint' => $r?->credential_hint, 'edit_version' => (int) ($r->edit_version ?? 0)];
        }
        $stats = DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->selectRaw("subject_type, count(*) n, sum(media_id is not null) found, sum(status = 'pinned') pinned")
            ->groupBy('subject_type')->get()->keyBy('subject_type');

        return ['providers' => $out, 'coverage' => collect(self::SUBJECTS)->map(fn ($v, $t) => ['type' => $t, 'label' => Registry::get($t)['label'] ?? $t, 'role' => $v[0],
            'searched' => (int) ($stats[$t]->n ?? 0), 'found' => (int) ($stats[$t]->found ?? 0), 'pinned' => (int) ($stats[$t]->pinned ?? 0)])->values()->all(),
            'free_sources' => ['Wikidata & Wikimedia Commons (logos and freely licensed photos)', 'Company website icons (public favicon service)']];
    }

    public function saveProvider(string $provider, array $in): array
    {
        $p = self::PROVIDERS[$provider] ?? throw ApiError::notFound();
        $row = DB::table('media_providers')->where('workspace_id', $this->ctx->workspace->id)->where('provider', $provider)->first();
        $cred = $row?->credential_encrypted ? (json_decode(Crypt::decryptString($row->credential_encrypted), true) ?: []) : [];
        foreach (array_keys($p['fields']) as $f) {
            if (isset($in[$f]) && is_string($in[$f])) {
                $v = trim($in[$f]);
                $v === '' ? ($cred[$f] = null) : ($cred[$f] = mb_substr($v, 0, 300));
            }
        }
        $cred = array_filter($cred);
        $hint = $cred ? implode(' · ', array_map(fn ($v) => mb_substr($v, 0, 6).'…', $cred)) : null;
        $vals = ['credential_encrypted' => $cred ? Crypt::encryptString(json_encode($cred)) : null, 'credential_hint' => $hint, 'enabled' => (bool) ($in['enabled'] ?? ($row ? $row->enabled : true)), 'updated_at' => now()];
        if ($row) {
            DB::table('media_providers')->where('id', $row->id)->update($vals + ['edit_version' => $row->edit_version + 1]);
        } else {
            DB::table('media_providers')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $this->ctx->workspace->id, 'provider' => $provider, 'created_at' => now(), 'edit_version' => 1]);
        }
        // New sources can find images that were missing before.
        DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where('status', 'auto')->whereNull('media_id')->update(['fingerprint' => null]);
        Audit::log('media.provider_saved', 'media_provider', $provider, ['configured' => (bool) $cred, 'fields' => array_keys($cred)]);

        return $this->providers();
    }

    /** Decrypted keys of enabled providers. */
    public function keys(): array
    {
        $out = [];
        foreach (DB::table('media_providers')->where('workspace_id', $this->ctx->workspace->id)->where('enabled', true)->whereNotNull('credential_encrypted')->get() as $r) {
            $out[$r->provider] = json_decode(Crypt::decryptString($r->credential_encrypted), true) ?: [];
        }

        return $out;
    }

    // ------------------------------------------------------------ internals

    /** @return array{0: string, 1: ?string, 2: ?string, 3: ?string} query, domain, ticker, instrument kind */
    private function lookupTerms(string $type, object $row, ?object $rm = null): array
    {
        $domain = $rm?->domain;
        $ticker = null;
        $kind = null;
        $query = match ($type) {
            // Account names are nicknames ("Crypto", "Rob's Wealth"); only the institution names a company.
            'accounts' => (string) ($row->institution ?? ''),
            'liabilities' => (string) ($row->lender ?: ($row->payee ?? '')),
            'insurance_policies' => (string) ($row->carrier ?? ''),
            'employments' => (string) $row->employer_name,
            // A person's name is never a brand; agents, bankers and advisors get their firm's logo.
            'contacts' => (string) ($row->organization ?: (in_array($row->kind, ['vendor', 'contractor', 'custodian'], true) ? $row->name : '')),
            'person_programs' => trim(preg_replace('/\s*\(.*\)\s*$/', '', (string) $row->program)),
            'instruments' => (string) ($row->name ?: $row->symbol),
            'properties' => '',
            'assets' => in_array($row->kind, ['vehicle', 'boat', 'aircraft', 'trailer'], true) && ($row->make ?? null) && ($row->model ?? null)
                ? trim(implode(' ', array_filter([$row->model_year ?? null, $row->make, $row->model]))) : '',
            default => '',
        };
        if ($type === 'person_programs') {
            $domain ??= self::programBrand((string) $row->program);
        }
        if ($type === 'instruments') {
            $kind = $row->kind;
            $domain ??= self::fundFamily((string) $row->name);
            $ticker = in_array($row->kind, self::NO_LOGO_INSTRUMENTS, true) || ! preg_match('/^[A-Z0-9.\-]{1,10}$/i', (string) $row->symbol) ? null : (string) $row->symbol;
            if (in_array($row->kind, self::NO_LOGO_INSTRUMENTS, true)) {
                $query = '';
            }
        }
        if ($type === 'contacts' && ! $domain && $query !== '' && ($email = $this->plain($row->email ?? null))) {
            $d = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
            $domain = $d && ! in_array($d, self::FREE_MAIL, true) ? $d : null;
        }
        // Institution rules: what the family calls the institution and which website its logo comes from.
        if ($type === 'accounts' || $type === 'liabilities') {
            [$inst, $ruleDomain] = $type === 'accounts'
                ? InstitutionRules::logoTerms($this->ctx->workspace->id, $this->providerOf($row->connection_id ?? null), $row->institution ?? null, $row->name ?? null)
                : InstitutionRules::logoTerms($this->ctx->workspace->id, null, $query, null);
            $query = $inst;
            $domain ??= $ruleDomain;
        }
        if ($rm?->query) {
            $query = $rm->query;
        }

        return [trim($query), $domain, $ticker, $kind];
    }

    private function fingerprint(string $type, object $row, ?object $rm): string
    {
        // Bump PIPELINE when stored images should be rebuilt (e.g. a quality change).
        return sha1(json_encode([self::PIPELINE, $this->lookupTerms($type, $row, $rm), $type === 'properties' ? $this->address($row) : null, array_keys($this->keys())]));
    }

    /** @var array<string, string>|null connection id => provider */
    private ?array $providers = null;

    private function providerOf(?string $connectionId): ?string
    {
        $this->providers ??= DB::table('source_connections')->where('workspace_id', $this->ctx->workspace->id)->pluck('provider', 'id')->all();

        return $connectionId ? ($this->providers[$connectionId] ?? null) : null;
    }

    /** Download candidates until $max images are stored. @return list<array{id: string, source: string}> */
    private function fetchAll(array $candidates, string $role, int $max): array
    {
        $out = [];
        foreach ($candidates as $c) {
            $r = SafeFetch::get($c['url'], $c['headers'] ?? []);
            if (! $r || $r['status'] !== 200 || ! str_starts_with($r['type'], 'image/')) {
                continue;
            }
            $id = ImageStore::store($this->ctx->workspace->id, $r['body'], $role, ['source' => $c['source'], 'source_url' => self::redact($c['url']), 'page_url' => $c['page_url'] ?? null,
                'license' => $c['license'] ?? null, 'attribution' => $c['attribution'] ?? null]);
            if ($id && ! in_array($id, array_column($out, 'id'), true)) {
                $out[] = ['id' => $id, 'source' => $c['source']];
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /** Never keep API keys in stored source URLs. */
    private static function redact(string $url): string
    {
        return preg_replace('/([?&](token|key)=)[^&]+/i', '$1…', $url);
    }

    private function choose(string $type, object $row, string $mediaId, string $status, string $action): array
    {
        $rm = $this->link($type, $row);
        $cands = json_decode((string) $rm->candidates, true) ?: [];
        if (! in_array($mediaId, $cands, true)) {
            array_unshift($cands, $mediaId);
        }
        DB::table('record_media')->where('id', $rm->id)->update(['media_id' => $mediaId, 'status' => $status, 'candidates' => json_encode(array_slice($cands, 0, 8)), 'error' => null, 'updated_at' => now()]);
        Audit::log($action, $type, $row->id, [], scopeId: $row->scope_id ?? null);

        return $this->detail($type, $row->id);
    }

    private function link(string $type, object $row): object
    {
        $q = fn () => DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', $type)->where('subject_id', $row->id)->first();
        if (! $q()) {
            DB::table('record_media')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $this->ctx->workspace->id, 'subject_type' => $type, 'subject_id' => $row->id,
                'role' => self::SUBJECTS[$type][0], 'status' => 'auto', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $q();
    }

    private function subject(string $type, string $id, string $action): object
    {
        [, $domain] = self::SUBJECTS[$type] ?? throw ApiError::notFound();
        $def = Registry::get($type);
        $q = DB::table($def['table'] ?? $type)->where('id', $id)->whereNull('archived_at');
        ($def['unscoped'] ?? false) ? $q->where('workspace_id', $this->ctx->workspace->id) : $this->ctx->constrain($q, $domain, $action);
        if (($def['unscoped'] ?? false) && ! $this->ctx->canAny($domain, $action)) {
            throw ApiError::notFound();
        }

        return $q->first() ?? throw ApiError::notFound();
    }

    /** @return list<string> */
    private function visible(string $type, array $ids): array
    {
        [, $domain] = self::SUBJECTS[$type];
        $def = Registry::get($type);
        if (! $this->ctx->canAny($domain)) {
            return [];
        }
        $q = DB::table($def['table'] ?? $type)->whereIn('id', $ids)->whereNull('archived_at');
        ($def['unscoped'] ?? false) ? $q->where('workspace_id', $this->ctx->workspace->id) : $this->ctx->constrain($q, $domain);

        return $q->pluck('id')->all();
    }

    private static function linksFor(string $ws, string $type, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $out = [];
        foreach (DB::table('record_media as l')->join('media as m', 'm.id', '=', 'l.media_id')->where('l.workspace_id', $ws)->where('l.subject_type', $type)->whereIn('l.subject_id', $ids)
            ->where('l.status', '!=', 'none')->get(['l.subject_id', 'l.role', 'l.status', 'm.*']) as $m) {
            $out[$m->subject_id] = self::present($m, $m->role) + ['pinned' => $m->status === 'pinned'];
        }
        if ($type === 'properties') {
            foreach (DB::table('record_media')->where('workspace_id', $ws)->where('subject_type', 'properties')->whereIn('subject_id', $ids)->whereNull('media_id')->where('status', 'auto')
                ->whereNotNull('resolved_at')->whereNull('error')->pluck('subject_id') as $pid) {
                $out[$pid] ??= ['id' => null, 'url' => "media/streetview/{$pid}", 'role' => 'photo', 'source' => 'streetview', 'attribution' => '© Google', 'license' => null, 'page_url' => null,
                    'width' => 1280, 'height' => 800, 'pinned' => false];
            }
        }

        return $out;
    }

    private function streetViewMap(): array
    {
        $ids = DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', 'properties')->whereNull('media_id')->where('status', 'auto')
            ->whereNotNull('resolved_at')->whereNull('error')->pluck('subject_id')->all();
        $visible = $ids ? $this->visible('properties', $ids) : [];

        return $visible ? self::linksFor($this->ctx->workspace->id, 'properties', $visible) : [];
    }

    private static function present(object $m, string $role): array
    {
        return ['id' => $m->id, 'url' => "media/{$m->id}", 'role' => $role, 'source' => $m->source, 'attribution' => $m->attribution, 'license' => $m->license,
            'page_url' => $m->page_url, 'width' => (int) $m->width, 'height' => (int) $m->height, 'backdrop' => $m->backdrop ?? null];
    }

    public function address(object $p): string
    {
        return trim(implode(', ', array_filter([$p->address_line ?? null, $p->city ?? null, trim(($p->state ?? '').' '.($p->postal_code ?? '')), $p->country ?? null])), ', ');
    }

    /** Street View for a visible property, relayed live (Google's terms don't allow storing it). */
    public function streetViewBytes(string $propertyId): ?string
    {
        $p = $this->subject('properties', $propertyId, 'read');
        $rm = DB::table('record_media')->where('workspace_id', $this->ctx->workspace->id)->where('subject_type', 'properties')->where('subject_id', $p->id)->first();
        if (! $rm || $rm->status === 'none' || $rm->media_id) {
            return null;
        }
        $sv = (new Sources($this->keys()))->streetView($this->address($p));
        $r = $sv ? SafeFetch::get($sv['url']) : null;

        return $r && $r['status'] === 200 && str_starts_with($r['type'], 'image/') ? $r['body'] : null;
    }

    private function plain(?string $v): ?string
    {
        $v = \App\Support\Confidential::open($v);

        return $v && str_contains($v, '@') ? $v : null;
    }
}

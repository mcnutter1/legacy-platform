<?php

namespace App\Services\Tax;

use App\Models\Workspace;
use App\Support\AccessContext;
use App\Support\Audit;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spending in tax-relevant categories (medical, charity, child care, ...) taken from aggregator transactions.
 * Only transactions whose category maps to a bucket are kept, one row each, so the totals can be traced back.
 * The category → bucket map has defaults that the workspace can override.
 */
final class Deductions
{
    public const BUCKETS = [
        'medical' => ['label' => 'Medical & dental', 'form' => 'Schedule A, line 1', 'feeds' => 'itemized.medical',
            'note' => 'Deductible only above 7.5% of AGI and only if you itemize. Insurance-reimbursed and HSA/FSA-paid costs do not count.'],
        'charity' => ['label' => 'Charitable gifts (cash)', 'form' => 'Schedule A, line 11', 'feeds' => 'itemized.charitable_cash',
            'note' => 'Gifts of $250 or more need a written acknowledgment from the charity.'],
        'child_care' => ['label' => 'Child & dependent care', 'form' => 'Form 2441', 'feeds' => null,
            'note' => 'Work-related care for children under 13. The credit depends on qualifying expenses net of any dependent-care FSA.'],
        'education' => ['label' => 'Education', 'form' => 'Form 8863', 'feeds' => null,
            'note' => 'Only qualified tuition and required fees count toward education credits; review each item.'],
        'nj_529' => ['label' => 'NJ 529 contributions', 'form' => 'NJ-1040', 'feeds' => 'nj.529_contributions',
            'note' => 'NJ deduction up to $10,000 per taxpayer when NJ gross income is $200,000 or less.'],
        'property_tax' => ['label' => 'Property tax payments', 'form' => 'Schedule A, line 5b', 'feeds' => null,
            'note' => 'Property taxes are taken from each property; shown here to reconcile.'],
        'vehicle_registration' => ['label' => 'Vehicle registration', 'form' => 'Schedule A, line 5c', 'feeds' => 'itemized.personal_property_tax',
            'note' => 'Only the part of a registration fee based on the vehicle’s value is deductible (personal property tax, within the $10,000 SALT cap). New Jersey fees are set by weight and age, not value — set the amount that counts to the value-based portion shown on the renewal, or exclude it.'],
        'taxes_paid' => ['label' => 'Income tax payments', 'form' => 'Schedule A, line 5a', 'feeds' => null,
            'note' => 'Record estimated payments under the tax unit so they count as payments.'],
        'business' => ['label' => 'Business expenses', 'form' => 'Schedule C', 'feeds' => null,
            'note' => 'Tag the transaction to a business to reach Schedule C.'],
        'dividends' => ['label' => 'Dividends', 'form' => 'Schedule B / 1099-DIV', 'feeds' => 'income.dividends', 'kind' => 'income',
            'note' => 'Dividends and fund capital-gain distributions paid into taxable accounts. Retirement, HSA and 529 accounts are left out. A 1099-DIV for the year replaces these totals.'],
        'interest' => ['label' => 'Interest', 'form' => 'Schedule B / 1099-INT', 'feeds' => 'income.interest', 'kind' => 'income',
            'note' => 'Bank, money-market and bond interest from taxable accounts. A 1099-INT for the year replaces these totals.'],
        'other_income' => ['label' => 'Other income', 'form' => 'Schedule 1, line 8', 'feeds' => 'income.other', 'kind' => 'income',
            'note' => 'Miscellaneous taxable income (prizes, jury duty, one-off payments). Card rewards, refunds and reimbursements are not income. A catch-all category like "Misc Income" is not counted unless you map it under Category rules.'],
    ];

    public const SHELTERED_BUCKETS = ['pretax', 'roth', 'hsa', 'education', 'tax_exempt'];

    public static function kindOf(string $bucket): string
    {
        return self::BUCKETS[$bucket]['kind'] ?? 'deduction';
    }

    /** Ids of accounts whose income is sheltered (retirement, HSA, education) by tax bucket or kind. */
    public static function shelteredAccounts(): \Illuminate\Database\Query\Builder
    {
        return DB::table('accounts')->where(fn ($a) => $a->whereIn('tax_bucket', self::SHELTERED_BUCKETS)
            ->orWhereIn('kind', \App\Services\Integrations\Providers\Provider::SHELTERED_KINDS))->select('id');
    }

    /** Income received in a sheltered account is not taxable when received; spending is unaffected. */
    public static function excludeSheltered(\Illuminate\Database\Query\Builder $q): \Illuminate\Database\Query\Builder
    {
        $income = array_keys(array_filter(self::BUCKETS, fn ($b) => ($b['kind'] ?? null) === 'income'));

        return $q->where(fn ($w) => $w->whereNotIn('bucket', $income)->orWhereNull('account_id')->orWhereNotIn('account_id', self::shelteredAccounts()));
    }

    /** Default matches on the aggregator's category name. Off by default: business (needs an entity). */
    private const DEFAULTS = [
        'medical' => '/\b(medical|dental|dentist|doctor|physician|pharmacy|prescriptions?|hospital|eye ?care|optometr\w*|vision care|therapy|chiropract\w*|orthodont\w*|health ?care)\b/i',
        'charity' => '/\b(charity|charitable|donations?|church|tithe)\b/i',
        'child_care' => '/\b(child ?care|day ?care|babysit\w*|nanny)\b/i',
        'education' => '/\b(tuition|education)\b/i',
        'nj_529' => '/\b529\b/',
        'property_tax' => '/\bproperty tax/i',
        'vehicle_registration' => '/\b((car|auto|vehicle|boat) registration|registration fees?|dmv|motor vehicle (fees?|commission))\b/i',
        'taxes_paid' => '/^(taxes|income tax(es)?|federal tax(es)?|state tax(es)?)$/i',
        'dividends' => '/\bdividends?\b|\bcapital gains? distributions?\b/i',
        'interest' => '/^interest( income| earned)?$/i',
        'other_income' => '/^(other income|prizes?( & awards)?|gambling winnings|jury duty)$/i',
    ];

    public static function overrides(string $workspaceId): array
    {
        $s = json_decode((string) DB::table('workspaces')->where('id', $workspaceId)->value('settings'), true) ?: [];

        return (array) ($s['deduction_category_map'] ?? []);
    }

    public static function bucketFor(?string $category, array $overrides): ?string
    {
        $cat = trim((string) $category);
        if ($cat === '') {
            return null;
        }
        $o = $overrides[mb_strtolower($cat)] ?? null;
        if ($o !== null) {
            return $o === 'none' ? null : $o;
        }
        foreach (self::DEFAULTS as $bucket => $re) {
            if (preg_match($re, $cat)) {
                return $bucket;
            }
        }

        return null;
    }

    /**
     * Keep the deductible transactions from a sync. $rows: [['account' => object|null, 't' => normalized transaction]].
     * Manual bucket or exclusion choices survive re-syncs.
     */
    public static function ingest(AccessContext $ctx, object $c, array $rows): array
    {
        $overrides = self::overrides($c->workspace_id);
        $seen = [];
        $stats = ['deductible_items' => 0, 'deductible_new' => 0];
        foreach ($rows as ['account' => $account, 't' => $t]) {
            if ($t['pending'] || $t['kind'] === 'transfer' || ! $t['external_id']) {
                continue;
            }
            if ($t['category']) {
                $seen[$t['category']] = true;
            }
            $bucket = self::bucketFor($t['category'], $overrides)
                ?? (! $t['category'] ? ['dividend' => 'dividends', 'interest' => 'interest'][$t['kind']] ?? null : null);
            // Income lands in asset accounts; on a card or loan an "interest" or "dividend" line is a charge or a miscategorized credit.
            if ($bucket && self::kindOf($bucket) === 'income'
                && (($account->is_liability ?? false) || in_array($account->kind ?? null, ['credit_card', 'loan', 'mortgage', 'heloc'], true)
                    || ($bucket === 'interest' && Dec::cmp(Dec::norm($t['amount']), '0') <= 0))) {
                $bucket = null;
            }
            $ext = mb_substr($c->provider.':'.$t['external_id'], 0, 191);
            $existing = DB::table('deductible_items')->where('workspace_id', $c->workspace_id)->where('external_id', $ext)->first();
            // The same payout seen through two connections is kept once.
            if (! $existing && $bucket && self::kindOf($bucket) === 'income' && ($account->id ?? null)
                && DB::table('deductible_items')->where('workspace_id', $c->workspace_id)->where('account_id', $account->id)->where('bucket', $bucket)->whereNull('archived_at')
                    ->where('posted_on', $t['posted_on'])->where('amount', Dec::norm($t['amount']))->where('external_id', 'not like', $c->provider.':%')->exists()) {
                continue;
            }
            if (! $bucket && (! $existing || $existing->bucket_source === 'map')) {
                if ($existing && ! $existing->archived_at) {
                    DB::table('deductible_items')->where('id', $existing->id)->update(['archived_at' => now(), 'updated_at' => now()]);
                }

                continue;
            }
            // Spending is stored as a positive cost; income as the positive amount received.
            $signed = $bucket && self::kindOf($bucket) === 'income' ? Dec::norm($t['amount']) : Dec::neg(Dec::norm($t['amount']));
            $vals = ['tax_year' => (int) substr($t['posted_on'], 0, 4), 'posted_on' => $t['posted_on'], 'amount' => $signed,
                'merchant' => $t['merchant'] ? mb_substr($t['merchant'], 0, 255) : null, 'description' => $t['description'] ? mb_substr($t['description'], 0, 255) : null,
                'source_category' => $t['category'], 'account_id' => $account->id ?? null, 'updated_at' => now()];
            if ($existing) {
                DB::table('deductible_items')->where('id', $existing->id)->update($vals + ($existing->bucket_source === 'map' ? ['bucket' => $bucket] : [])
                    + ['archived_at' => null, 'edit_version' => $existing->edit_version + 1]);
            } else {
                DB::table('deductible_items')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $c->workspace_id, 'scope_id' => $account->scope_id ?? $c->scope_id,
                    'bucket' => $bucket, 'connection_id' => $c->id, 'external_id' => $ext, 'created_by' => $ctx->user->id, 'created_at' => now(), 'edit_version' => 1]);
                $stats['deductible_new']++;
            }
            $stats['deductible_items']++;
        }
        if ($seen) {
            $ws = Workspace::find($c->workspace_id);
            $s = (array) ($ws->settings ?? []);
            $s['seen_categories'] = array_values(array_unique(array_merge((array) ($s['seen_categories'] ?? []), array_keys($seen))));
            sort($s['seen_categories']);
            DB::table('workspaces')->where('id', $ws->id)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        }

        return $stats;
    }

    /**
     * Fill dividend gaps from the investments view: where Snowball's monthly dividends for a taxable account exceed the
     * dividend transactions on file, add one "summary" item for the difference (and drop it once transactions catch up).
     */
    public static function reconcileDividends(AccessContext $ctx, string $workspaceId): array
    {
        $sheltered = self::shelteredAccounts()->where('workspace_id', $workspaceId)->pluck('id')->flip();
        $latest = DB::table('portfolio_metrics')->where('workspace_id', $workspaceId)->whereNull('archived_at')->whereNotNull('dividends_monthly')
            ->orderByDesc('as_of')->get(['account_id', 'dividends_monthly'])->unique('account_id');
        $stats = ['dividend_topups' => 0];
        $kept = [];
        $today = now()->toDateString();
        foreach ($latest as $m) {
            $acct = DB::table('accounts')->where('id', $m->account_id)->first(['id', 'name', 'scope_id', 'visibility', 'connection_id']);
            // Hidden accounts are composites or duplicates of accounts already counted.
            if (! $acct || $acct->visibility !== 'visible' || isset($sheltered[$acct->id])) {
                continue;
            }
            foreach ((array) json_decode((string) $m->dividends_monthly, true) as $month => $amount) {
                if (! preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
                    continue;
                }
                $ext = "snowball:divsum:{$acct->id}:{$month}";
                $from = "{$month}-01";
                $to = date('Y-m-t', strtotime($from));
                $have = (string) (DB::table('deductible_items')->where('workspace_id', $workspaceId)->where('account_id', $acct->id)->where('bucket', 'dividends')
                    ->whereNull('archived_at')->whereBetween('posted_on', [$from, $to])->where('external_id', '!=', $ext)->sum('amount') ?: '0');
                $gap = Dec::sub(Dec::norm((string) $amount), Dec::norm($have));
                $existing = DB::table('deductible_items')->where('workspace_id', $workspaceId)->where('external_id', $ext)->first();
                if (Dec::cmp($gap, '1') < 0) {
                    if ($existing && ! $existing->archived_at) {
                        DB::table('deductible_items')->where('id', $existing->id)->update(['archived_at' => now(), 'updated_at' => now()]);
                    }

                    continue;
                }
                $vals = ['tax_year' => (int) substr($month, 0, 4), 'posted_on' => min($to, $today), 'amount' => Dec::round($gap, 2), 'merchant' => $acct->name,
                    'description' => 'Dividends reported by Snowball for '.date('M Y', strtotime($from)).' not matched to transactions', 'source_category' => 'Dividends (Snowball summary)',
                    'account_id' => $acct->id, 'archived_at' => null, 'updated_at' => now()];
                if ($existing) {
                    DB::table('deductible_items')->where('id', $existing->id)->update($vals + ['edit_version' => $existing->edit_version + 1]);
                } else {
                    DB::table('deductible_items')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $workspaceId, 'scope_id' => $acct->scope_id, 'bucket' => 'dividends',
                        'connection_id' => DB::table('source_connections')->where('workspace_id', $workspaceId)->where('provider', 'snowball')->value('id'),
                        'external_id' => $ext, 'created_by' => $ctx->user->id, 'created_at' => now(), 'edit_version' => 1]);
                }
                $kept[] = $ext;
                $stats['dividend_topups']++;
            }
        }
        DB::table('deductible_items')->where('workspace_id', $workspaceId)->where('external_id', 'like', 'snowball:divsum:%')->whereNull('archived_at')
            ->whereNotIn('external_id', $kept ?: ['-'])->update(['archived_at' => now(), 'updated_at' => now()]);

        return $stats;
    }

    /** Included totals per bucket for a year, as the tax forecast uses them. @return array<string, array{amount: string, count: int}> */
    public static function totals(AccessContext $ctx, int $year): array
    {
        if (! $ctx->canAny('tax')) {
            return [];
        }
        $out = [];
        $q = $ctx->constrain(DB::table('deductible_items'), 'tax', 'read')->where('tax_year', $year)->where('status', 'included')->whereNull('archived_at');
        foreach (self::excludeSheltered($q)->selectRaw('bucket, SUM(COALESCE(amount_override, amount)) as total, COUNT(*) as n')->groupBy('bucket')->get() as $r) {
            $out[$r->bucket] = ['amount' => Dec::round(Dec::norm((string) $r->total), 2), 'count' => (int) $r->n];
        }

        return $out;
    }

    /** Tax › Deductions: each bucket with merchant line items and their transactions, plus the category map. */
    public static function summary(AccessContext $ctx, int $year, ?string $unitId = null, string $kind = 'deduction'): array
    {
        $mine = array_filter(self::BUCKETS, fn ($m) => ($m['kind'] ?? 'deduction') === $kind);
        $items = $ctx->constrain(DB::table('deductible_items'), 'tax', 'read')->where('tax_year', $year)->whereNull('archived_at')->whereIn('bucket', array_keys($mine))
            ->orderByDesc('posted_on')->get(['id', 'bucket', 'bucket_source', 'status', 'posted_on', 'amount', 'amount_override', 'merchant', 'description', 'source_category',
                'account_id', 'notes', 'external_id', 'edit_version'])
            ->each(fn ($r) => $r->effective = Dec::norm((string) ($r->amount_override ?? $r->amount)));
        $accounts = DB::table('accounts')->whereIn('id', $items->pluck('account_id')->filter()->unique())->pluck('name', 'id');
        $sheltered = $kind === 'income' ? self::shelteredAccounts()->whereIn('id', $accounts->keys())->pluck('id')->flip() : collect();
        foreach ($items as $r) {
            $r->sheltered = $r->account_id !== null && isset($sheltered[$r->account_id]);
        }
        $kv = $unitId ? DB::table('tax_inputs')->where('tax_unit_id', $unitId)->whereNull('archived_at')->pluck('amount', 'key') : collect();
        $buckets = [];
        foreach ($mine as $key => $meta) {
            $rows = $items->where('bucket', $key);
            if ($rows->isEmpty() && ! $meta['feeds']) {
                continue;
            }
            $included = $rows->where('status', 'included')->where('sheltered', false);
            $lines = $rows->groupBy(fn ($r) => mb_strtolower(trim((string) ($r->merchant ?: $r->description ?: 'Unknown'))))->map(function ($g) use ($accounts) {
                $inc = $g->where('status', 'included');

                return ['label' => (string) ($g->first()->merchant ?: $g->first()->description ?: 'Unknown'),
                    'amount' => Dec::round(array_reduce($inc->pluck('effective')->all(), fn ($c, $v) => Dec::add($c, $v), '0'), 2),
                    'count' => $inc->count(), 'excluded' => $g->count() - $inc->count(),
                    'transactions' => $g->map(fn ($r) => ['id' => $r->id, 'posted_on' => $r->posted_on, 'amount' => Dec::round(Dec::norm((string) $r->amount), 2),
                        'description' => $r->description, 'category' => $r->source_category, 'account' => $accounts[$r->account_id] ?? null, 'status' => $r->status,
                        'bucket_source' => $r->bucket_source, 'notes' => $r->notes])->values()];
            })->sortByDesc(fn ($l) => (float) $l['amount'])->values();
            $total = Dec::round(array_reduce($included->pluck('effective')->all(), fn ($c, $v) => Dec::add($c, $v), '0'), 2);
            $override = $meta['feeds'] && isset($kv[$meta['feeds']]) ? Dec::round(Dec::norm((string) $kv[$meta['feeds']]), 2) : null;
            $buckets[] = ['key' => $key] + $meta + ['total' => $total, 'count' => $included->count(), 'excluded' => $rows->count() - $included->count(),
                'sheltered' => $rows->where('sheltered', true)->count(), 'override' => $override, 'lines' => $lines]
                + ($kind === 'income' ? ['forecast' => self::forecastUse($ctx, $year, $key, $total)] : []);
        }
        $overrides = self::overrides($ctx->workspace->id);
        $seen = (array) ((json_decode((string) DB::table('workspaces')->where('id', $ctx->workspace->id)->value('settings'), true) ?: [])['seen_categories'] ?? []);
        $cats = array_values(array_filter(array_map(fn ($cat) => ['name' => $cat, 'bucket' => self::bucketFor($cat, $overrides), 'overridden' => isset($overrides[mb_strtolower($cat)])], $seen),
            fn ($c) => $c['bucket'] === null || self::kindOf($c['bucket']) === $kind));

        return ['year' => $year, 'kind' => $kind, 'buckets' => $buckets,
            'items' => $items->map(fn ($r) => ['id' => $r->id, 'bucket' => $r->bucket, 'bucket_source' => $r->bucket_source, 'status' => $r->status, 'posted_on' => $r->posted_on,
                'amount' => Dec::round(Dec::norm((string) $r->amount), 2), 'amount_override' => $r->amount_override !== null ? Dec::round(Dec::norm((string) $r->amount_override), 2) : null,
                'effective' => Dec::round($r->effective, 2), 'merchant' => $r->merchant, 'description' => $r->description, 'category' => $r->source_category,
                'account' => $accounts[$r->account_id] ?? null, 'notes' => $r->notes, 'source' => self::isManual($r->external_id) ? 'manual' : strtok((string) $r->external_id, ':'),
                'url' => self::sourceUrl((string) $r->external_id), 'edit_version' => (int) $r->edit_version, 'sheltered' => $r->sheltered])->values(),
            'connections' => $ctx->canAny('ledger') ? $ctx->constrain(DB::table('source_connections'), 'ledger')->whereNull('archived_at')
                ->whereIn('provider', $kind === 'income' ? ['monarch', 'snowball'] : ['monarch'])->get(['id', 'label', 'status', 'last_success_at', 'last_error'])->values() : [],
            'categories' => $cats,
            'bucket_options' => array_map(fn ($k, $m) => ['key' => $k, 'label' => $m['label']], array_keys($mine), $mine)];
    }

    private const INCOME_FORMS = ['dividends' => ['1099-DIV', 'box1a'], 'interest' => ['1099-INT', 'box1'], 'other_income' => null];

    /**
     * What the tax forecast uses for an income bucket (shared by the forecast and Tax › Income): an approved 1099 for the
     * year when there is one, else received to date plus the rest of the year as last year.
     *
     * @return array{received: string, rest: string, used: string, source: string, document_total: ?string, form: ?string}
     */
    public static function forecastUse(AccessContext $ctx, int $year, string $bucket, ?string $received = null): array
    {
        $received ??= self::totals($ctx, $year)[$bucket]['amount'] ?? '0.00';
        [$form, $box] = self::INCOME_FORMS[$bucket] ?? [null, null];
        $docs = $form && $ctx->canAny('tax') ? $ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->where('form', $form)->where('tax_year', $year)
            ->where('status', 'approved')->whereNull('archived_at')->get(['id', 'boxes', 'supersedes_id']) : collect();
        if ($docs->isNotEmpty()) {
            $superseded = $docs->pluck('supersedes_id')->filter()->all();
            $doc = array_reduce($docs->reject(fn ($d) => in_array($d->id, $superseded, true))->all(),
                fn ($c, $d) => Dec::add($c, Dec::tryNorm((json_decode((string) $d->boxes, true) ?: [])[$box] ?? null) ?? '0'), '0');

            return ['received' => $received, 'rest' => '0.00', 'used' => Dec::round($doc, 2), 'source' => 'document', 'document_total' => Dec::round($doc, 2), 'form' => $form];
        }
        $rest = Dec::cmp($received, '0') > 0 ? self::projectRest($ctx, $year, $bucket) : '0.00';

        return ['received' => $received, 'rest' => $rest, 'used' => Dec::round(Dec::add($received, $rest), 2), 'source' => 'transactions', 'document_total' => null, 'form' => $form];
    }

    /** For the current year: what the same bucket received over the rest of the year last year (0 for other years). */
    public static function projectRest(AccessContext $ctx, int $year, string $bucket): string
    {
        if ($year !== (int) now()->format('Y')) {
            return '0';
        }
        $q = $ctx->constrain(DB::table('deductible_items'), 'tax', 'read')->where('bucket', $bucket)->where('status', 'included')->whereNull('archived_at')
            ->where('posted_on', '>', ($year - 1).'-'.now()->format('m-d'))->where('posted_on', '<=', ($year - 1).'-12-31');

        return Dec::round(Dec::norm((string) (self::excludeSheltered($q)->sum(DB::raw('COALESCE(amount_override, amount)')) ?: '0')), 2);
    }

    /**
     * Share of dividends treated as qualified: the workspace setting, else last year's approved 1099-DIVs (box 1b ÷ 1a), else none.
     *
     * @return array{0: string, 1: string} share 0–1 and where it came from
     */
    public static function qualifiedShare(AccessContext $ctx, int $year): array
    {
        $set = (json_decode((string) DB::table('workspaces')->where('id', $ctx->workspace->id)->value('settings'), true) ?: [])['dividend_qualified_share'] ?? null;
        if (is_numeric($set) && $set >= 0 && $set <= 1) {
            return [Dec::norm((string) $set, 4), 'your setting'];
        }
        $a = '0';
        $b = '0';
        foreach ($ctx->canAny('tax') ? $ctx->constrain(DB::table('tax_documents'), 'tax', 'read', 'tax_year')->where('form', '1099-DIV')->where('tax_year', $year - 1)
            ->where('status', 'approved')->whereNull('archived_at')->pluck('boxes') : [] as $boxes) {
            $x = json_decode((string) $boxes, true) ?: [];
            $a = Dec::add($a, Dec::tryNorm($x['box1a'] ?? null) ?? '0');
            $b = Dec::add($b, Dec::tryNorm($x['box1b'] ?? null) ?? '0');
        }
        if (Dec::cmp($a, '0') > 0) {
            return [Dec::round(Dec::div($b, $a, 6), 4), ($year - 1).' 1099-DIVs'];
        }

        return ['0', 'none known: set the qualified share on Tax › Income'];
    }

    public static function isManual(?string $externalId): bool
    {
        return str_starts_with((string) $externalId, 'manual:');
    }

    /** Link to the transaction in the aggregator's web app, when its id is a plain token. */
    public static function sourceUrl(string $externalId): ?string
    {
        [$provider, $id] = array_pad(explode(':', $externalId, 2), 2, '');

        return $provider === 'monarch' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) ? 'https://app.monarch.com/transactions/'.$id : null;
    }

    /** Save category choices; re-file kept items and have the next sync re-read the history for newly included categories. */
    public static function saveMap(AccessContext $ctx, array $map): array
    {
        $current = self::overrides($ctx->workspace->id);
        foreach ($map as $cat => $bucket) {
            $k = mb_strtolower(trim((string) $cat));
            if ($k === '') {
                continue;
            }
            if ($bucket === null || $bucket === '') {
                unset($current[$k]);
            } else {
                $current[$k] = $bucket;
            }
        }
        $ws = Workspace::find($ctx->workspace->id);
        $s = (array) ($ws->settings ?? []);
        $s['deduction_category_map'] = $current;
        DB::table('workspaces')->where('id', $ws->id)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        $moved = 0;
        foreach (DB::table('deductible_items')->where('workspace_id', $ws->id)->where('bucket_source', 'map')->get(['id', 'bucket', 'source_category', 'archived_at']) as $i) {
            $b = self::bucketFor($i->source_category, $current);
            if ($b !== $i->bucket || ($b && $i->archived_at)) {
                DB::table('deductible_items')->where('id', $i->id)->update($b ? ['bucket' => $b, 'archived_at' => null, 'updated_at' => now()] : ['archived_at' => now(), 'updated_at' => now()]);
                $moved++;
            }
        }
        foreach (DB::table('source_connections')->where('workspace_id', $ws->id)->whereNull('archived_at')->get(['id', 'config']) as $c) {
            $cfg = json_decode((string) $c->config, true) ?: [];
            if (isset($cfg['deductions_through'])) {
                unset($cfg['deductions_through']);
                DB::table('source_connections')->where('id', $c->id)->update(['config' => json_encode($cfg), 'updated_at' => now()]);
            }
        }
        Audit::log('tax.deduction_map_saved', 'workspace', $ws->id, ['categories' => count($map)]);

        return ['map' => $current, 'items_refiled' => $moved];
    }
}

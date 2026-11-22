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
    ];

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
            $bucket = self::bucketFor($t['category'], $overrides);
            $ext = mb_substr($c->provider.':'.$t['external_id'], 0, 191);
            $existing = DB::table('deductible_items')->where('workspace_id', $c->workspace_id)->where('external_id', $ext)->first();
            if (! $bucket && (! $existing || $existing->bucket_source === 'map')) {
                if ($existing && ! $existing->archived_at) {
                    DB::table('deductible_items')->where('id', $existing->id)->update(['archived_at' => now(), 'updated_at' => now()]);
                }

                continue;
            }
            $vals = ['tax_year' => (int) substr($t['posted_on'], 0, 4), 'posted_on' => $t['posted_on'], 'amount' => Dec::neg(Dec::norm($t['amount'])),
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

    /** Included totals per bucket for a year, as the tax forecast uses them. @return array<string, array{amount: string, count: int}> */
    public static function totals(AccessContext $ctx, int $year): array
    {
        if (! $ctx->canAny('tax')) {
            return [];
        }
        $out = [];
        foreach ($ctx->constrain(DB::table('deductible_items'), 'tax', 'read')->where('tax_year', $year)->where('status', 'included')->whereNull('archived_at')
            ->selectRaw('bucket, SUM(COALESCE(amount_override, amount)) as total, COUNT(*) as n')->groupBy('bucket')->get() as $r) {
            $out[$r->bucket] = ['amount' => Dec::round(Dec::norm((string) $r->total), 2), 'count' => (int) $r->n];
        }

        return $out;
    }

    /** Tax › Deductions: each bucket with merchant line items and their transactions, plus the category map. */
    public static function summary(AccessContext $ctx, int $year, ?string $unitId = null): array
    {
        $items = $ctx->constrain(DB::table('deductible_items'), 'tax', 'read')->where('tax_year', $year)->whereNull('archived_at')
            ->orderByDesc('posted_on')->get(['id', 'bucket', 'bucket_source', 'status', 'posted_on', 'amount', 'amount_override', 'merchant', 'description', 'source_category',
                'account_id', 'notes', 'external_id', 'edit_version'])
            ->each(fn ($r) => $r->effective = Dec::norm((string) ($r->amount_override ?? $r->amount)));
        $accounts = DB::table('accounts')->whereIn('id', $items->pluck('account_id')->filter()->unique())->pluck('name', 'id');
        $kv = $unitId ? DB::table('tax_inputs')->where('tax_unit_id', $unitId)->whereNull('archived_at')->pluck('amount', 'key') : collect();
        $buckets = [];
        foreach (self::BUCKETS as $key => $meta) {
            $rows = $items->where('bucket', $key);
            if ($rows->isEmpty() && ! $meta['feeds']) {
                continue;
            }
            $included = $rows->where('status', 'included');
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
                'override' => $override, 'lines' => $lines];
        }
        $overrides = self::overrides($ctx->workspace->id);
        $seen = (array) ((json_decode((string) DB::table('workspaces')->where('id', $ctx->workspace->id)->value('settings'), true) ?: [])['seen_categories'] ?? []);

        return ['year' => $year, 'buckets' => $buckets,
            'items' => $items->map(fn ($r) => ['id' => $r->id, 'bucket' => $r->bucket, 'bucket_source' => $r->bucket_source, 'status' => $r->status, 'posted_on' => $r->posted_on,
                'amount' => Dec::round(Dec::norm((string) $r->amount), 2), 'amount_override' => $r->amount_override !== null ? Dec::round(Dec::norm((string) $r->amount_override), 2) : null,
                'effective' => Dec::round($r->effective, 2), 'merchant' => $r->merchant, 'description' => $r->description, 'category' => $r->source_category,
                'account' => $accounts[$r->account_id] ?? null, 'notes' => $r->notes, 'source' => self::isManual($r->external_id) ? 'manual' : strtok((string) $r->external_id, ':'),
                'url' => self::sourceUrl((string) $r->external_id), 'edit_version' => (int) $r->edit_version])->values(),
            'connections' => $ctx->canAny('ledger') ? $ctx->constrain(DB::table('source_connections'), 'ledger')->whereNull('archived_at')->where('provider', 'monarch')
                ->get(['id', 'label', 'status', 'last_success_at', 'last_error'])->values() : [],
            'categories' => array_map(fn ($cat) => ['name' => $cat, 'bucket' => self::bucketFor($cat, $overrides), 'overridden' => isset($overrides[mb_strtolower($cat)])], $seen),
            'bucket_options' => array_map(fn ($k, $m) => ['key' => $k, 'label' => $m['label']], array_keys(self::BUCKETS), self::BUCKETS)];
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

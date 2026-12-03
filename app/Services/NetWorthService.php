<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Net worth and liquidity with source precedence that counts each fact once: a residence contributes its
 * accepted market valuation once; its mortgage once (liability record wins over a mirrored liability account);
 * whole life counts net surrender value. Missing values are listed as unvalued — never treated as zero.
 */
final class NetWorthService
{
    public function compute(AccessContext $ctx, ?string $asOf = null, string|array|null $personIds = null): array
    {
        $asOf ??= now()->toDateString();
        $scope = new OwnershipScope($ctx, is_string($personIds) ? [$personIds] : $personIds, $asOf);
        $issues = [];
        $items = [];
        $unvalued = [];
        $add = function (string $category, string $label, string $type, string $id, ?string $value, string $method, ?string $asOfValue, bool $liquid, string $section = 'assets', array $extra = []) use (&$items, &$unvalued, $scope, &$issues) {
            if ($value === null) {
                $unvalued[] = ['category' => $category, 'label' => $label, 'type' => $type, 'id' => $id];

                return;
            }
            [$share, $assumed] = $scope->share($type, $id, $issues);
            if (bccomp($share, '0', 12) === 0) {
                return;
            }
            $items[] = ['section' => $section, 'category' => $category, 'label' => $label, 'type' => $type, 'id' => $id,
                'value' => Dec::round(bcmul($value, $share, 6), 2), 'share' => $share, 'assumed_owner' => $assumed, 'method' => $method, 'as_of' => $asOfValue, 'liquid' => $liquid] + $extra;
        };

        // Accounts (assets and mirrored liabilities)
        if ($ctx->canAny('ledger') || $ctx->canAny('portfolio')) {
            $accounts = $ctx->constrain(DB::table('accounts')->whereNull('archived_at')->where('status', '!=', 'closed')->where('visibility', 'visible'), 'ledger', 'read');
            $linkedLiabilityAccounts = DB::table('liabilities')->where('workspace_id', $ctx->workspace->id)->whereNotNull('account_id')->whereNull('archived_at')->pluck('account_id')->all();
            $policyAccounts = InsuranceService::linkedAccounts($ctx);
            foreach ($accounts->get() as $a) {
                if (in_array($a->id, $policyAccounts, true)) {
                    continue;
                }
                [$val, $method, $vdate] = $this->accountValue($a->id, $asOf);
                if ($a->is_liability || in_array($a->kind, ['credit_card', 'loan', 'mortgage', 'heloc'], true)) {
                    if (in_array($a->id, $linkedLiabilityAccounts, true)) {
                        continue;
                    }
                    $add('Credit & loans', $a->name, 'account', $a->id, $val === null ? null : Dec::abs($val), $method, $vdate, false, 'liabilities');
                    continue;
                }
                $cat = match (true) {
                    in_array($a->kind, ['checking', 'savings', 'money_market', 'cd', 'treasury'], true) => 'Cash & equivalents',
                    in_array($a->tax_bucket, ['pretax', 'roth'], true) || in_array($a->kind, ['ira', 'roth_ira', '401k', 'roth_401k', '403b', '457b', 'sep_ira', 'solo_401k'], true) => 'Retirement',
                    in_array($a->kind, ['hsa', '529', 'utma'], true) => 'Education & health',
                    in_array($a->kind, ['private_fund', 'business'], true) => 'Private & business',
                    default => 'Investments',
                };
                $liquid = in_array($a->liquidity, ['daily', 't_plus'], true) && $cat !== 'Private & business';
                $add($cat, $a->name, 'account', $a->id, $val, $method, $vdate, $liquid, 'assets', ['tax_bucket' => $a->tax_bucket]);
            }
        }
        // Real estate
        if ($ctx->canAny('real_estate')) {
            foreach ($ctx->constrain(DB::table('properties')->whereNull('archived_at')->where('status', 'owned'), 'real_estate', 'read')->get() as $p) {
                [$val, $method, $vdate] = $this->valuation('property', $p->id, $asOf);
                if ($val === null && $p->acquired_on && $asOf < substr((string) $p->acquired_on, 0, 10)) {
                    continue;
                }
                [$val, $method, $vdate] = $val === null ? $this->earliestValuation('property', $p->id, $asOf) ?? [null, $method, $vdate] : [$val, $method, $vdate];
                if ($val === null && $p->purchase_price !== null) {
                    [$val, $method, $vdate] = [Dec::norm($p->purchase_price), 'cost (no current valuation)', $p->acquired_on];
                    $issues[] = ['code' => 'stale_valuation', 'message' => "{$p->name} has no accepted market valuation; shown at cost."];
                }
                $add('Real estate', $p->name, 'property', $p->id, $val, $method, $vdate, false);
            }
        }
        // Personal & business assets
        if ($ctx->canAny('assets')) {
            foreach ($ctx->constrain(DB::table('assets')->whereNull('archived_at')->where('status', 'owned'), 'assets', 'read')->get() as $x) {
                [$val, $method, $vdate] = $this->valuation('asset', $x->id, $asOf);
                [$val, $method, $vdate] = $val === null ? $this->earliestValuation('asset', $x->id, $asOf) ?? [null, $method, $vdate] : [$val, $method, $vdate];
                if ($val === null && $x->cost !== null) {
                    [$val, $method, $vdate] = [Dec::norm($x->cost), 'cost (no current valuation)', $x->acquired_on];
                }
                $add(in_array($x->kind, ['business_interest', 'private_fund'], true) ? 'Private & business' : 'Personal property', $x->name, 'asset', $x->id, $val, $method, $vdate, false);
            }
        }
        // Insurance cash value (net surrender), never alongside death benefit.
        if ($ctx->canAny('insurance')) {
            foreach ($ctx->constrain(DB::table('insurance_policies')->whereNull('archived_at')->where('status', 'active')->whereIn('kind', InsuranceService::CASH_VALUE_KINDS), 'insurance', 'read')->get() as $pol) {
                $cv = app(InsuranceService::class)->cashValue($ctx, $pol, $asOf);
                if ($cv === null) {
                    $add('Insurance cash value', $pol->name, 'policy', $pol->id, null, 'missing', null, false);
                    continue;
                }
                $add('Insurance cash value', $pol->name, 'policy', $pol->id, $cv['value'], $cv['method'], $cv['as_of'], false);
            }
        }
        // Liabilities
        $contingent = [];
        if ($ctx->canAny('debt')) {
            foreach ($ctx->constrain(DB::table('liabilities')->whereNull('archived_at')->where('status', 'active'), 'debt', 'read')->get() as $l) {
                if ($l->contingent || $l->kind === 'guarantee') {
                    $contingent[] = ['label' => $l->name, 'amount' => $l->current_balance !== null ? Dec::norm($l->current_balance) : null, 'kind' => $l->kind];
                    continue;
                }
                $cat = in_array($l->kind, ['mortgage', 'heloc'], true) ? 'Mortgages' : 'Loans & lines';
                [$bal, $how, $on] = [$l->current_balance !== null ? Dec::norm($l->current_balance) : null, 'statement balance', $l->balance_as_of];
                if ($bal !== null && $asOf < substr((string) ($l->balance_as_of ?: now()->toDateString()), 0, 10)) {
                    if ($l->origination_on && $asOf < substr((string) $l->origination_on, 0, 10)) {
                        continue;
                    }
                    $past = $this->balanceOn($l, $asOf);
                    if ($past !== null) {
                        [$bal, $how, $on] = [$past, 'amortization schedule', $asOf];
                    }
                }
                $add($cat, $l->name, 'liability', $l->id, $bal, $how, $on, false, 'liabilities');
            }
        }
        // Equity compensation (vested, at latest company valuation) is shown separately and excluded from totals.
        $equity = [];
        if ($ctx->canAny('compensation')) {
            foreach ($ctx->constrain(DB::table('equity_grants')->whereNull('archived_at')->whereIn('status', ['active', 'fully_vested']), 'compensation', 'read')->get() as $g) {
                $tr = DB::table('equity_tranches')->where('grant_id', $g->id)->whereNull('archived_at')->orderBy('vest_date')->get();
                $px = DB::table('company_valuations')->where('workspace_id', $ctx->workspace->id)->where('company_name', $g->company_name)->where('as_of', '<=', $asOf)->orderByDesc('as_of')->first();
                [$price, $source] = $px ? [(float) $px->price_per_share, $px->as_of] : EquityService::sharePrice($ctx, $g);
                $v = EquityService::grantValue($g, $tr, $price, $asOf);
                $equity[] = ['grant_id' => $g->id, 'company' => $g->company_name, 'type' => $g->grant_type, 'vested_units' => $v['vested_units'],
                    'price' => $price === null ? null : Dec::norm(number_format($price, 8, '.', ''), 8), 'price_as_of' => $px?->as_of, 'price_source' => $px ? null : $source,
                    'intrinsic_value' => $v['vested_value']];
            }
        }

        $sum = fn (array $rows, ?callable $f = null) => array_reduce(array_filter($rows, $f ?? fn () => true), fn ($c, $r) => Dec::add($c, $r['value']), '0');
        $assets = array_values(array_filter($items, fn ($r) => $r['section'] === 'assets'));
        $liabs = array_values(array_filter($items, fn ($r) => $r['section'] === 'liabilities'));
        $totalAssets = $sum($assets);
        $totalLiabs = $sum($liabs);
        $liquid = $sum($assets, fn ($r) => $r['liquid']);
        $byCat = [];
        foreach ($items as $r) {
            $k = $r['section'].'|'.$r['category'];
            $byCat[$k] ??= ['section' => $r['section'], 'category' => $r['category'], 'value' => '0', 'items' => []];
            $byCat[$k]['value'] = Dec::add($byCat[$k]['value'], $r['value']);
            $byCat[$k]['items'][] = $r;
        }

        if ($scope->assumed) {
            $issues[] = ['code' => 'ownership_assumed', 'message' => "{$scope->assumed} item(s) have no recorded owner and are split evenly between the adults; set who owns them to make individual views exact."];
        }

        return [
            'as_of' => $asOf, 'view' => $scope->all ? 'consolidated' : 'personal', 'person_ids' => $scope->all ? null : $scope->people, 'assumed_owner_items' => $scope->assumed, 'currency' => $ctx->workspace->base_currency,
            'total_assets' => $totalAssets, 'total_liabilities' => $totalLiabs, 'net_worth' => Dec::sub($totalAssets, $totalLiabs),
            'liquid_assets' => $liquid, 'categories' => array_values($byCat), 'unvalued' => $unvalued, 'contingent_liabilities' => $contingent,
            'equity_compensation' => $equity, 'issues' => $issues,
            'coverage' => ['valued_items' => count($items), 'unvalued_items' => count($unvalued)],
            'methodology' => 'Latest statement, holding or accepted valuation on or before the as-of date. Each asset and liability is counted once; '
                .'unvested equity, contingent liabilities and death benefits are excluded; whole life counts net surrender value. '
                .($scope->all ? 'Consolidated view includes 100% of records you can access.' : 'Ownership view applies recorded legal-title ownership (looking through entities) for the selected people; items with no recorded owner are split evenly between the adults.'),
        ];
    }

    /** @var array<string, array|null> */
    private array $schedules = [];

    /** A loan's balance on a past date, walked back along its amortization schedule. */
    private function balanceOn(object $l, string $date): ?string
    {
        $s = $this->schedules[$l->id] ??= \App\Services\DebtSchedule::build($l, '0', ((int) substr($date, 0, 4) - 5).'-01-01');
        if (! $s || ! $s['amortizing']) {
            return null;
        }
        $bal = $s['opening_balance'];
        foreach ($s['rows'] as $row) {
            if ($row['kind'] !== 'history' || $row['due'] > $date) {
                break;
            }
            $bal = $row['balance'];
        }

        return $bal;
    }

    /**
     * Net worth at each month end (and today) since records begin, by category. Past debt balances follow the
     * amortization schedule; accounts use the balance or holdings on file at each date.
     *
     * @return list<array{date: string, net_worth: string, assets: string, liabilities: string, categories: array<string, string>}>
     */
    /** Tables whose rows feed the net worth figures; any change to them invalidates cached history. */
    private const HISTORY_INPUTS = ['balance_snapshots', 'holdings', 'accounts', 'assets', 'valuations', 'liabilities', 'liability_payments', 'properties',
        'insurance_policies', 'policy_values', 'equity_grants', 'equity_tranches', 'company_valuations', 'ownership_interests', 'access_grants', 'memberships'];

    private const HISTORY_FRESH_SECONDS = 600;

    /**
     * History served from cache so trend charts render with the page. The cache is per member (access differs) and
     * request; an entry is current while the inputs' fingerprint and the date are unchanged. A stale entry is still
     * returned at once and recomputed after the response is sent (`defer`); with no entry it is computed inline.
     */
    public function cachedHistory(AccessContext $ctx, int $months = 24, ?array $personIds = null, ?int $days = null, int $step = 3): array
    {
        $key = 'nw-history:'.$ctx->workspace->id.':'.$ctx->membership->id.':'.hash('sha256', json_encode([$months, $personIds, $days, $step]));
        $fp = $this->historyFingerprint($ctx);
        $hit = Cache::get($key);
        $compute = function () use ($ctx, $months, $personIds, $days, $step, $key, $fp) {
            $data = $this->history($ctx, $months, $personIds, $days, $step);
            Cache::put($key, ['fp' => $fp, 'at' => time(), 'data' => $data], now()->addDays(7));

            return $data;
        };
        if (! is_array($hit) || ! isset($hit['data'])) {
            return $compute();
        }
        if ($hit['fp'] !== $fp || time() - (int) $hit['at'] > self::HISTORY_FRESH_SECONDS) {
            if (Cache::add($key.':refresh', 1, 120)) {
                \Illuminate\Support\defer(function () use ($compute, $key) {
                    try {
                        $compute();
                    } finally {
                        Cache::forget($key.':refresh');
                    }
                });
            }
        }

        return $hit['data'];
    }

    private function historyFingerprint(AccessContext $ctx): string
    {
        $parts = [now()->toDateString()];
        foreach (self::HISTORY_INPUTS as $t) {
            $r = DB::table($t)->where('workspace_id', $ctx->workspace->id)->selectRaw('max(updated_at) m, count(*) c')->first();
            $parts[] = "{$t}:{$r->m}:{$r->c}";
        }

        return hash('sha256', implode('|', $parts));
    }

    public function history(AccessContext $ctx, int $months = 24, ?array $personIds = null, ?int $days = null, int $step = 3): array
    {
        $first = $ctx->constrain(DB::table('balance_snapshots'), 'ledger', 'read')->whereNull('archived_at')->min('as_of');
        if (! $first) {
            return [];
        }
        $dates = [];
        // Recent window: a point every $step days back to $days ago (e.g. the last 30 days).
        for ($i = $days ?? 0; $days !== null && $i >= 1; $i -= $step) {
            $d = now()->subDays($i)->toDateString();
            if ($d >= $first) {
                $dates[] = $d;
            }
        }
        for ($i = $days === null ? $months : 0; $i >= 1; $i--) {
            $d = now()->startOfMonth()->subMonths($i - 1)->subDay()->toDateString();
            if ($d >= $first) {
                $dates[] = $d;
            }
        }
        $dates[] = now()->toDateString();
        $out = [];
        foreach ($dates as $d) {
            $r = $this->compute($ctx, $d, $personIds);
            $cats = [];
            foreach ($r['categories'] as $c) {
                $cats[$c['category']] = $c['section'] === 'liabilities' ? Dec::sub('0', $c['value']) : $c['value'];
            }
            $out[] = ['date' => $d, 'net_worth' => $r['net_worth'], 'assets' => $r['total_assets'], 'liabilities' => $r['total_liabilities'], 'liquid' => $r['liquid_assets'], 'categories' => $cats];
        }

        return $out;
    }

    public function accountValue(string $accountId, string $asOf): array
    {
        // Each source role belongs to one connection; another connection's figures must not override it.
        $acct = DB::table('accounts')->where('id', $accountId)->first(['id', 'connection_id', 'source_roles']);
        $roles = $acct ? \App\Services\Integrations\SyncService::effectiveRoles($acct) : [];
        $snaps = DB::table('balance_snapshots')->where('account_id', $accountId)->where('as_of', '<=', $asOf)->whereNull('archived_at');
        $held = DB::table('holdings')->where('account_id', $accountId)->where('as_of', '<=', $asOf)->whereNull('archived_at');
        $owner = $roles['balance'] ?? null;
        if ($owner && ((clone $snaps)->where('source_ref', $owner)->exists() || (clone $held)->where('source_ref', $owner)->exists())) {
            $snaps->where(fn ($q) => $q->where('source_ref', $owner)->orWhere('source', 'manual'));
        }
        if (($roles['holdings'] ?? null) && (clone $held)->where('source_ref', $roles['holdings'])->exists()) {
            $held->where(fn ($q) => $q->where('source_ref', $roles['holdings'])->orWhere('source', 'manual'));
        }
        $h = (clone $held)->max('as_of');
        $b = $snaps->orderByDesc('as_of')->first();
        // Same-day positions from a different source than the balance may be partial (e.g. no cash line); trust the reported balance then.
        $sameDayOtherSource = $h && $b && $h === $b->as_of && $b->source_ref !== null
            && ! (clone $held)->where('as_of', $h)->where('source_ref', $b->source_ref)->exists();
        if ($h && (! $b || $h >= $b->as_of) && ! $sameDayOtherSource) {
            $rows = (clone $held)->where('as_of', $h)->get();
            if ($rows->contains(fn ($r) => $r->market_value === null && $r->price === null)) {
                return [null, 'holdings (unpriced)', $h];
            }
            $v = $rows->reduce(fn ($c, $r) => Dec::add($c, $r->market_value !== null ? Dec::norm($r->market_value) : Dec::mul(Dec::norm($r->quantity, 10), Dec::norm($r->price, 8))), '0');

            return [$v, 'holdings', $h];
        }
        if ($b) {
            return [Dec::norm($b->balance), 'balance snapshot', $b->as_of];
        }

        return [null, 'missing', null];
    }

    public function valuation(string $subjectType, string $id, string $asOf, string $purpose = 'market'): array
    {
        $v = DB::table('valuations')->where('subject_type', $subjectType)->where('subject_id', $id)->where('purpose', $purpose)
            ->where('status', 'accepted')->where('as_of', '<=', $asOf)->whereNull('archived_at')->orderByDesc('as_of')->first();

        return $v ? [Dec::norm($v->value), $v->method, $v->as_of] : [null, 'missing', null];
    }

    /** For a past date before the first valuation: the first valuation, so history doesn't fall back to cost. */
    private function earliestValuation(string $subjectType, string $id, string $asOf): ?array
    {
        if ($asOf >= now()->toDateString()) {
            return null;
        }
        $v = DB::table('valuations')->where('subject_type', $subjectType)->where('subject_id', $id)->where('purpose', 'market')
            ->where('status', 'accepted')->where('as_of', '>', $asOf)->whereNull('archived_at')->orderBy('as_of')->first();

        return $v ? [Dec::norm($v->value), $v->method.' (earliest on file)', $v->as_of] : null;
    }
}

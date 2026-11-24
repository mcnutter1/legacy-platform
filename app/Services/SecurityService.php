<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\ApiError;
use App\Support\Dec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Drill-downs for Investments: one security across accounts (positions, lots, history, activity, dividends) and the
 * dividend breakdown. Money totals use decimal strings; ratios, growth and estimated payment dates are floats
 * (planning estimates) and are labelled as such.
 */
final class SecurityService
{
    public function __construct(private readonly AccessContext $ctx) {}

    /** Instruments matching a symbol (any kind) or an instrument id in this workspace. */
    public function instruments(string $key): Collection
    {
        $q = fn () => DB::table('instruments')->where('workspace_id', $this->ctx->workspace->id)->whereNull('archived_at');
        $rows = Str::isUlid($key) ? $q()->where('id', $key)->get() : collect();
        $symbol = $rows->first()->symbol ?? $key;
        $rows = $rows->merge($q()->whereRaw('upper(symbol) = ?', [strtoupper(trim($symbol))])->get())->unique('id')->values();
        if (! $this->ctx->canAny('portfolio') || $rows->isEmpty() || mb_strlen($key) > 32) {
            throw ApiError::notFound();
        }

        return $rows;
    }

    public function detail(string $key, ?array $personIds, ?string $asOf = null): array
    {
        $inst = $this->instruments($key);
        $ids = $inst->pluck('id')->all();
        $i = $inst->first();
        $sum = app(PortfolioService::class)->summary($this->ctx, $asOf, $personIds);
        $asOf = $sum['as_of'];
        $scope = new OwnershipScope($this->ctx, $personIds, $asOf);
        $shares = [];
        $shareOf = function (string $a) use ($scope, &$shares): float {
            $issues = [];

            return $shares[$a] ??= (float) $scope->share('account', $a, $issues)[0];
        };
        $pos = array_values(array_filter($sum['positions'], fn ($p) => in_array($p['instrument_id'], $ids, true)));
        $value = '0';
        $cost = '0';
        $qty = '0';
        $costMissing = 0;
        $m = ['day_change' => 0.0, 'total_return' => 0.0, 'dividends_received' => 0.0, 'dividend_forecast_1y' => 0.0];
        $price = null;
        $priceAsOf = null;
        foreach ($pos as $p) {
            $value = Dec::add($value, $p['value']);
            $qty = Dec::add($qty, $p['quantity']);
            $p['cost_basis'] === null ? $costMissing++ : $cost = Dec::add($cost, $p['cost_basis']);
            foreach ($m as $k => $_) {
                $m[$k] += (float) ($p['metrics'][$k] ?? 0);
            }
            if ($p['price'] !== null && ($priceAsOf === null || $p['price_as_of'] > $priceAsOf)) {
                [$price, $priceAsOf] = [$p['price'], $p['price_as_of']];
            }
        }
        $price ??= $i->last_price !== null ? Dec::norm($i->last_price, 8) : null;
        $value = Dec::round($value, 2);
        $cost = Dec::round($cost, 2);
        $priceAsOf ??= $i->last_price_on;
        $hasCost = $pos && $costMissing < count($pos);
        $received = $this->trackerDividends([$i->symbol], $shareOf)[strtoupper((string) $i->symbol)] ?? [];
        $f = (float) $value;
        $class = AssetClassifier::classify($i->asset_class, $i->kind, $i->symbol, $i->name, $i->sector, $i->country) ?? 'unclassified';

        return [
            'as_of' => $asOf, 'scope' => $sum['scope'],
            'instrument' => ['id' => $i->id, 'ids' => $ids, 'symbol' => $i->symbol, 'name' => $i->name, 'kind' => $i->kind, 'asset_class' => $class, 'sector' => $i->sector,
                'issuer' => $i->issuer, 'country' => $i->country, 'currency' => $i->currency, 'quotable' => $this->quotable($i)],
            'totals' => ['quantity' => $qty, 'value' => $value, 'cost_basis' => $hasCost ? $cost : null, 'cost_missing' => $costMissing,
                'unrealized' => $hasCost ? Dec::sub($value, $cost) : null, 'average_cost' => $hasCost && Dec::cmp($qty, '0') > 0 ? Dec::div($cost, $qty, 4) : null,
                'price' => $price, 'price_as_of' => $priceAsOf, 'weight' => (float) $sum['total_value'] > 0 ? round($f / (float) $sum['total_value'], 6) : null,
                'accounts' => count($pos), 'sheltered_value' => Dec::round(array_reduce($pos, fn ($c, $p) => $p['sheltered'] ? Dec::add($c, $p['value']) : $c, '0'), 2),
                'day_change' => round($m['day_change'], 2), 'total_return' => round($m['total_return'], 2), 'dividends_received' => round($m['dividends_received'], 2),
                'dividend_forecast_1y' => round($m['dividend_forecast_1y'], 2), 'dividends_12m' => round(array_sum($received), 2),
                'dividend_yield' => $f > 0 ? round($m['dividend_forecast_1y'] / $f, 6) : null,
                'yield_on_cost' => $hasCost && (float) $cost > 0 ? round($m['dividend_forecast_1y'] / (float) $cost, 6) : null],
            'positions' => array_map(fn ($p) => $p + ['dividends_12m' => isset($received[$p['account_id']]) ? round($received[$p['account_id']], 2) : null], $pos),
            'lots' => $this->lots($ids, $shareOf, $price, $asOf),
            'history' => $this->history($ids, $shareOf, $asOf),
            'activity' => $this->activity($ids, $shareOf),
            'methodology' => 'Positions are the latest holding snapshot per account, scaled by the selected owners\' share. Returns and dividends come from the portfolio tracker (Snowball); '
                .'lots come from recorded tax lots. Price history and per-share dividends are delayed, unofficial Yahoo Finance data.',
        ];
    }

    /** The full dividend picture: received vs forecast, by month, year, holding, sector and account, plus estimated upcoming payments. */
    public function dividends(?array $personIds, ?string $asOf = null): array
    {
        if (! $this->ctx->canAny('portfolio')) {
            throw ApiError::forbidden();
        }
        $sum = app(PortfolioService::class)->summary($this->ctx, $asOf, $personIds);
        $d = $sum['dividends'];
        $total12 = fn (array $x) => (float) $x['taxable'] + (float) $x['sheltered'];
        $received12 = [];
        foreach ($d['by_ticker'] as $t) {
            $received12[strtoupper($t['symbol'])] = (float) $t['amount'];
        }
        $acctIds = array_unique(array_merge(array_column($sum['positions'], 'account_id'), array_column($sum['accounts_performance'], 'account_id')));
        $acct = DB::table('accounts')->where('workspace_id', $this->ctx->workspace->id)->whereIn('id', $acctIds ?: ['-'])->get(['id', 'kind', 'tax_bucket'])->keyBy('id');
        $bucketOf = fn (string $id) => self::taxBucket($acct[$id]->tax_bucket ?? null, $acct[$id]->kind ?? null);
        $scope = new OwnershipScope($this->ctx, $personIds, $sum['as_of']);
        $shares = [];
        $byAcct = $this->trackerDividends(array_keys($received12), function (string $a) use ($scope, &$shares): float {
            $issues = [];

            return $shares[$a] ??= (float) $scope->share('account', $a, $issues)[0];
        });
        $received12Sheltered = [];
        $bucketReceived = [];
        foreach ($byAcct as $sym => $accts) {
            foreach ($accts as $a => $amt) {
                $b = $bucketOf($a);
                $bucketReceived[$b] = ($bucketReceived[$b] ?? 0) + $amt;
                $received12Sheltered[$sym] = ($received12Sheltered[$sym] ?? 0) + ($b === 'taxable' ? 0 : $amt);
            }
        }
        $buckets = [];
        $h = [];
        foreach ($sum['positions'] as $p) {
            if ($p['symbol'] === 'CASH' || $p['asset_class'] === 'cash') {
                continue;
            }
            $k = strtoupper((string) ($p['symbol'] ?? $p['name'] ?? '?'));
            $fc = (float) ($p['metrics']['dividend_forecast_1y'] ?? 0);
            $h[$k] ??= ['symbol' => $p['symbol'], 'instrument_id' => $p['instrument_id'], 'name' => $p['name'], 'sector' => $p['sector'], 'asset_class' => $p['asset_class'],
                'kind' => $p['asset_class'] === 'crypto' ? 'crypto' : 'security', 'value' => 0.0, 'cost_basis' => 0.0, 'cost_known' => true, 'quantity' => 0.0,
                'forecast_1y' => 0.0, 'forecast_taxable' => 0.0, 'value_sheltered' => 0.0, 'received_all_time' => 0.0, 'accounts' => []];
            $b = $bucketOf($p['account_id']);
            $buckets[$b]['value'] = ($buckets[$b]['value'] ?? 0) + (float) $p['value'];
            $buckets[$b]['forecast_1y'] = ($buckets[$b]['forecast_1y'] ?? 0) + $fc;
            $buckets[$b]['accounts'][$p['account_id']] = true;
            $h[$k]['value_sheltered'] += $b === 'taxable' ? 0 : (float) $p['value'];
            $h[$k]['value'] += (float) $p['value'];
            $h[$k]['quantity'] += (float) $p['quantity'];
            $p['cost_basis'] === null ? $h[$k]['cost_known'] = false : $h[$k]['cost_basis'] += (float) $p['cost_basis'];
            $h[$k]['forecast_1y'] += $fc;
            $h[$k]['forecast_taxable'] += $b === 'taxable' ? $fc : 0;
            $h[$k]['received_all_time'] += (float) ($p['metrics']['dividends_received'] ?? 0);
            $h[$k]['accounts'][] = $p['account'];
        }
        $payers = array_filter($h, fn ($x, $k) => $x['forecast_1y'] > 0 || ($received12[$k] ?? 0) > 0, ARRAY_FILTER_USE_BOTH);
        uasort($payers, fn ($a, $b) => $b['forecast_1y'] <=> $a['forecast_1y']);
        $events = app(MarketQuotes::class)->dividendHistory(array_map(fn ($x) => $x['kind'], array_column(array_slice($payers, 0, 60, true), null, 'symbol')));
        $today = strtotime($sum['as_of']);
        $fwd = $total12($d['next_12m']) ?: array_sum(array_column($payers, 'forecast_1y'));
        $byHolding = array_sum(array_column($payers, 'forecast_1y'));
        $upcoming = [];
        $rows = [];
        foreach ($payers as $k => $x) {
            $ev = $events[strtoupper(trim((string) $x['symbol']))] ?? [];
            $stats = self::dividendStats($ev, $today);
            foreach ($stats['next'] as $n) {
                $upcoming[] = ['symbol' => $x['symbol'], 'instrument_id' => $x['instrument_id'], 'name' => $x['name'], 'ex_date' => $n, 'per_share' => $stats['last_amount'],
                    'amount' => round($stats['last_amount'] * $x['quantity'], 2), 'taxable_share' => $x['forecast_1y'] > 0 ? round($x['forecast_taxable'] / $x['forecast_1y'], 4) : null];
            }
            $rows[] = ['symbol' => $x['symbol'], 'instrument_id' => $x['instrument_id'], 'name' => $x['name'], 'sector' => $x['sector'], 'asset_class' => $x['asset_class'],
                'value' => round($x['value'], 2), 'quantity' => round($x['quantity'], 6), 'cost_basis' => $x['cost_known'] ? round($x['cost_basis'], 2) : null,
                'forecast_1y' => round($x['forecast_1y'], 2), 'received_12m' => round($received12[$k] ?? 0, 2), 'received_all_time' => round($x['received_all_time'], 2),
                'yield' => $x['value'] > 0 ? round($x['forecast_1y'] / $x['value'], 6) : null,
                'yield_on_cost' => $x['cost_known'] && $x['cost_basis'] > 0 ? round($x['forecast_1y'] / $x['cost_basis'], 6) : null,
                'share_of_income' => $byHolding > 0 ? round($x['forecast_1y'] / $byHolding, 6) : null, 'taxable_share' => $x['forecast_1y'] > 0 ? round($x['forecast_taxable'] / $x['forecast_1y'], 4) : null,
                'forecast_taxable' => round($x['forecast_taxable'], 2), 'forecast_sheltered' => round($x['forecast_1y'] - $x['forecast_taxable'], 2),
                'value_sheltered' => round($x['value_sheltered'], 2), 'received_12m_sheltered' => round($received12Sheltered[$k] ?? 0, 2),
                'accounts' => count(array_unique($x['accounts']))] + array_diff_key($stats, ['next' => 1]);
        }
        usort($upcoming, fn ($a, $b) => strcmp($a['ex_date'], $b['ex_date']));
        $group = function (string $field) use ($rows) {
            $out = [];
            foreach ($rows as $r) {
                $k = $r[$field] ?: 'unclassified';
                $out[$k] = ($out[$k] ?? 0) + $r['forecast_1y'];
            }
            arsort($out);

            return array_map(fn ($k, $v) => ['key' => $k, 'forecast_1y' => round($v, 2)], array_keys($out), $out);
        };
        $years = [];
        foreach ($d['monthly'] as $mo) {
            $y = substr($mo['month'], 0, 4);
            $years[$y]['received'] = ($years[$y]['received'] ?? 0) + $total12($mo);
            $years[$y]['received_sheltered'] = ($years[$y]['received_sheltered'] ?? 0) + (float) $mo['sheltered'];
        }
        foreach ($d['forecast'] as $mo) {
            $y = substr($mo['month'], 0, 4);
            $years[$y]['forecast'] = ($years[$y]['forecast'] ?? 0) + $total12($mo);
            $years[$y]['forecast_sheltered'] = ($years[$y]['forecast_sheltered'] ?? 0) + (float) $mo['sheltered'];
        }
        ksort($years);
        $ytd = fn (string $y) => array_sum(array_map($total12, array_filter($d['monthly'], fn ($mo) => str_starts_with($mo['month'], $y) && substr($mo['month'], 5) <= date('m', $today))));
        $invested = array_sum(array_column($h, 'value'));
        $costed = array_filter($h, fn ($x) => $x['cost_known']);
        $weighted = array_filter($rows, fn ($r) => $r['growth_1y'] !== null && $r['forecast_1y'] > 0);
        $wSum = array_sum(array_column($weighted, 'forecast_1y'));

        return [
            'as_of' => $sum['as_of'], 'scope' => $sum['scope'], 'quotes_enabled' => (bool) config('legacy.market.quotes_enabled'),
            'summary' => [
                'forward_12m' => round($fwd, 2), 'forward_taxable' => round((float) $d['next_12m']['taxable'], 2), 'forward_sheltered' => round((float) $d['next_12m']['sheltered'], 2),
                'trailing_12m' => round($total12($d['trailing_12m']), 2), 'trailing_taxable' => round((float) $d['trailing_12m']['taxable'], 2), 'trailing_sheltered' => round((float) $d['trailing_12m']['sheltered'], 2),
                'ytd' => round($ytd(date('Y', $today)), 2), 'last_year_same_period' => round($ytd((string) ((int) date('Y', $today) - 1)), 2),
                'received_all_time' => $sum['performance'] ? round((float) $sum['performance']['dividends_received'], 2) : null,
                'yield' => $invested > 0 ? round($fwd / $invested, 6) : null,
                'yield_on_cost' => ($c = array_sum(array_column($costed, 'cost_basis'))) > 0 ? round(array_sum(array_column($costed, 'forecast_1y')) / $c, 6) : null,
                'monthly_average' => round($fwd / 12, 2), 'payers' => count($rows), 'holdings' => count($h),
                'growth_1y' => $wSum > 0 ? round(array_sum(array_map(fn ($r) => $r['growth_1y'] * $r['forecast_1y'], $weighted)) / $wSum, 6) : null,
            ],
            'monthly' => $d['monthly'], 'forecast' => $d['forecast'],
            'annual' => array_map(fn ($y, $v) => ['year' => (int) $y, 'received' => round($v['received'] ?? 0, 2), 'forecast' => round($v['forecast'] ?? 0, 2),
                'received_sheltered' => round($v['received_sheltered'] ?? 0, 2), 'forecast_sheltered' => round($v['forecast_sheltered'] ?? 0, 2)], array_keys($years), $years),
            'holdings' => $rows,
            'sectors' => $group('sector'), 'asset_classes' => $group('asset_class'),
            'tax_buckets' => array_values(array_map(fn ($b) => ['key' => $b, 'sheltered' => $b !== 'taxable', 'value' => round($buckets[$b]['value'] ?? 0, 2),
                'forecast_1y' => round($buckets[$b]['forecast_1y'] ?? 0, 2), 'received_12m' => round($bucketReceived[$b] ?? 0, 2), 'accounts' => count($buckets[$b]['accounts'] ?? [])],
                array_filter(self::BUCKETS, fn ($b) => ($buckets[$b]['forecast_1y'] ?? 0) > 0 || ($bucketReceived[$b] ?? 0) > 0))),
            'accounts' => array_values(array_map(fn ($a) => ['account_id' => $a['account_id'], 'name' => $a['name'], 'sheltered' => $a['sheltered'], 'tax_bucket' => $bucketOf($a['account_id']), 'market_value' => $a['market_value'],
                'dividend_forecast_1y' => $a['dividend_forecast_1y'], 'dividends_received' => $a['dividends_received'], 'dividend_yield' => $a['dividend_yield']],
                array_filter($sum['accounts_performance'], fn ($a) => (float) $a['dividend_forecast_1y'] > 0 || (float) $a['dividends_received'] > 0))),
            'upcoming' => array_slice($upcoming, 0, 60),
            'methodology' => 'Received and forecast income come from the portfolio tracker (Snowball), scaled by the selected owners\' share. Per-share history, growth, frequency and '
                .'upcoming ex-dates are estimated from delayed, unofficial Yahoo Finance data: the next date repeats the usual gap and the amount repeats the last dividend at today\'s share count.',
        ];
    }

    public const BUCKETS = ['taxable', 'pretax', 'roth', 'hsa', 'education', 'tax_exempt'];

    /** How an account's income is taxed: its tax bucket, or one inferred from a retirement/HSA/529 account kind. */
    public static function taxBucket(?string $bucket, ?string $kind): string
    {
        if ($bucket && $bucket !== 'taxable' && in_array($bucket, self::BUCKETS, true)) {
            return $bucket;
        }
        if (in_array($kind, \App\Services\Integrations\Providers\Provider::SHELTERED_KINDS, true)) {
            return str_starts_with((string) $kind, 'roth') ? 'roth' : ($kind === 'hsa' ? 'hsa' : ($kind === '529' ? 'education' : 'pretax'));
        }

        return 'taxable';
    }

    /** Frequency, growth, streak and the next estimated ex-dates (12 months) from a per-share dividend history. */
    public static function dividendStats(array $events, int $today): array
    {
        $out = ['frequency' => null, 'per_year' => null, 'last_ex_date' => null, 'last_amount' => 0.0, 'ttm_per_share' => null, 'growth_1y' => null, 'cagr_5y' => null,
            'streak' => null, 'history' => [], 'next' => []];
        if (! $events) {
            return $out;
        }
        $day = 86400;
        $within = fn (int $from, int $to) => array_sum(array_map(fn ($e) => $e['amount'], array_filter($events, fn ($e) => ($t = strtotime($e['date'])) > $today - $from * $day && $t <= $today - $to * $day)));
        $count = count(array_filter($events, fn ($e) => strtotime($e['date']) > $today - 365 * $day));
        $out['frequency'] = match (true) { $count >= 11 => 'monthly', $count >= 3 => 'quarterly', $count === 2 => 'semiannual', $count === 1 => 'annual', default => 'irregular' };
        $out['per_year'] = ['monthly' => 12, 'quarterly' => 4, 'semiannual' => 2, 'annual' => 1][$out['frequency']] ?? null;
        $last = end($events);
        $out['last_ex_date'] = $last['date'];
        $out['last_amount'] = $last['amount'];
        $ttm = $within(365, 0);
        $prev = $within(730, 365);
        $five = $within(5 * 365 + 365, 5 * 365);
        $out['ttm_per_share'] = round($ttm, 6);
        $out['growth_1y'] = $prev > 0 && $ttm > 0 ? round($ttm / $prev - 1, 6) : null;
        $out['cagr_5y'] = $five > 0 && $ttm > 0 ? round(($ttm / $five) ** (1 / 5) - 1, 6) : null;
        $years = [];
        foreach ($events as $e) {
            $years[(int) substr($e['date'], 0, 4)] = ($years[(int) substr($e['date'], 0, 4)] ?? 0) + $e['amount'];
        }
        ksort($years);
        $out['history'] = array_map(fn ($y, $v) => ['year' => $y, 'per_share' => round($v, 6)], array_keys($years), $years);
        $streak = 0;
        for ($y = (int) date('Y', $today) - 1; isset($years[$y], $years[$y - 1]) && $years[$y] > $years[$y - 1] * 1.0001; $y--) {
            $streak++;
        }
        $out['streak'] = $streak;
        $dates = array_map(fn ($e) => strtotime($e['date']), array_slice($events, -5));
        $gaps = [];
        for ($k = 1; $k < count($dates); $k++) {
            $gaps[] = ($dates[$k] - $dates[$k - 1]) / $day;
        }
        sort($gaps);
        $gap = $gaps ? $gaps[intdiv(count($gaps), 2)] : null;
        // Only project a schedule that is still active (last ex-date within ~1.5 gaps).
        if ($gap && $gap >= 20 && $out['frequency'] !== 'irregular' && strtotime($last['date']) > $today - 1.5 * $gap * $day) {
            $t = strtotime($last['date']);
            while (count($out['next']) < 13 && ($t += (int) round($gap) * $day) <= $today + 365 * $day) {
                if ($t > $today) {
                    $out['next'][] = date('Y-m-d', $t);
                }
            }
        }

        return $out;
    }

    private function quotable(object $i): bool
    {
        return (bool) config('legacy.market.quotes_enabled') && ! in_array($i->kind, ['cash', 'money_market', 'private', 'cd', 'treasury', 'bond', 'other'], true)
            && (bool) preg_match('/^[A-Z0-9][A-Z0-9.\-]{0,11}$/', strtoupper((string) $i->symbol)) && strtoupper((string) $i->symbol) !== 'CASH';
    }

    /** Last-12-month dividends per symbol and account from the tracker, scaled by ownership. */
    private function trackerDividends(array $symbols, callable $shareOf): array
    {
        $want = array_map('strtoupper', array_filter($symbols));
        $q = DB::table('portfolio_metrics as m')->join('accounts as a', 'a.id', '=', 'm.account_id')->whereNull('m.archived_at')->whereNull('a.archived_at')
            ->where('a.visibility', 'visible')->where('m.as_of', '>=', now()->subDays(10)->toDateString());
        $this->ctx->constrain($q, 'portfolio', 'read', null, 'm');
        $out = [];
        foreach ($q->orderByDesc('m.as_of')->get(['m.account_id', 'm.dividends_by_ticker'])->unique('account_id') as $r) {
            $s = $shareOf($r->account_id);
            foreach ((json_decode((string) $r->dividends_by_ticker, true) ?: []) as $t => $amt) {
                if ($s > 0 && in_array(strtoupper((string) $t), $want, true)) {
                    $out[strtoupper((string) $t)][$r->account_id] = ($out[strtoupper((string) $t)][$r->account_id] ?? 0) + (float) $amt * $s;
                }
            }
        }

        return $out;
    }

    private function lots(array $ids, callable $shareOf, ?string $price, string $asOf): array
    {
        $q = DB::table('lots as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->whereIn('l.instrument_id', $ids)->whereNull('l.archived_at')
            ->whereNull('a.archived_at')->where('a.visibility', 'visible');
        $this->ctx->constrain($q, 'portfolio', 'read', null, 'l');
        $out = ['open' => [], 'closed' => [], 'short_term_gain' => 0.0, 'long_term_gain' => 0.0];
        $yearAgo = strtotime($asOf.' -1 year');
        foreach ($q->orderBy('l.acquired_on')->orderBy('l.id')->get(['l.*', 'a.name as account_name']) as $l) {
            $s = $shareOf($l->account_id);
            if ($s <= 0 || (float) $l->quantity <= 0) {
                continue;
            }
            $per = ((float) $l->cost_basis + (float) ($l->basis_adjustment ?? 0)) / (float) $l->quantity;
            $rem = (float) $l->remaining_quantity * $s;
            $long = strtotime($l->acquired_on) <= $yearAgo;
            $row = ['id' => $l->id, 'account_id' => $l->account_id, 'account' => $l->account_name, 'acquired_on' => $l->acquired_on, 'origin' => $l->origin,
                'quantity' => round((float) $l->quantity * $s, 6), 'remaining' => round($rem, 6), 'cost_per_share' => round($per, 4),
                'cost_basis' => round($per * $rem, 2), 'term' => $long ? 'long' : 'short', 'long_term_on' => date('Y-m-d', strtotime($l->acquired_on.' +1 year +1 day')),
                'closed_on' => $l->closed_on, 'wash_sale_disallowed' => $l->wash_sale_disallowed !== null ? round((float) $l->wash_sale_disallowed * $s, 2) : null];
            if ($rem > 0) {
                $row['value'] = $price !== null ? round($rem * (float) $price, 2) : null;
                $row['gain'] = $row['value'] !== null ? round($row['value'] - $row['cost_basis'], 2) : null;
                if ($row['gain'] !== null) {
                    $out[$long ? 'long_term_gain' : 'short_term_gain'] += $row['gain'];
                }
                $out['open'][] = $row;
            } else {
                $out['closed'][] = $row;
            }
        }
        $out['short_term_gain'] = round($out['short_term_gain'], 2);
        $out['long_term_gain'] = round($out['long_term_gain'], 2);

        return $out;
    }

    /** Shares and value held over time from synced holding snapshots (each account carried forward up to a week). */
    private function history(array $ids, callable $shareOf, string $asOf): array
    {
        $q = DB::table('holdings as h')->join('accounts as a', 'a.id', '=', 'h.account_id')->whereIn('h.instrument_id', $ids)->whereNull('h.archived_at')
            ->whereNull('a.archived_at')->where('a.visibility', 'visible')->where('h.as_of', '<=', $asOf);
        $this->ctx->constrain($q, 'portfolio', 'read', null, 'h');
        $rows = $q->orderBy('h.as_of')->get(['h.account_id', 'h.as_of', 'h.quantity', 'h.market_value', 'h.price', 'h.cost_basis']);
        $by = [];
        foreach ($rows as $r) {
            $s = $shareOf($r->account_id);
            if ($s > 0) {
                $v = $r->market_value !== null ? (float) $r->market_value : ($r->price !== null ? (float) $r->quantity * (float) $r->price : null);
                $by[$r->as_of][$r->account_id] = [(float) $r->quantity * $s, $v === null ? null : $v * $s, $r->cost_basis === null ? null : (float) $r->cost_basis * $s];
            }
        }
        $dates = array_keys($by);
        if (count($dates) > 260) {
            $weekly = [];
            foreach ($dates as $dt) {
                $weekly[date('o-W', strtotime($dt))] = $dt;
            }
            $dates = array_values($weekly);
        }
        $last = [];
        $points = [];
        foreach (array_keys($by) as $dt) {
            foreach ($by[$dt] as $a => $v) {
                $last[$a] = [$dt, $v];
            }
            if (! in_array($dt, $dates, true)) {
                continue;
            }
            $qty = $val = $cost = 0.0;
            foreach ($last as [$seen, $v]) {
                if (strtotime($dt) - strtotime($seen) <= 7 * 86400) {
                    $qty += $v[0];
                    $val += $v[1] ?? 0;
                    $cost += $v[2] ?? 0;
                }
            }
            $points[] = ['date' => $dt, 'quantity' => round($qty, 6), 'value' => round($val, 2), 'cost_basis' => round($cost, 2)];
        }

        return $points;
    }

    /** Buys, sells, reinvestments and dividends recorded against the security. */
    private function activity(array $ids, callable $shareOf): array
    {
        if (! $this->ctx->canAny('ledger')) {
            return [];
        }
        $q = DB::table('transactions as t')->join('accounts as a', 'a.id', '=', 't.account_id')->whereIn('t.instrument_id', $ids)->whereNull('t.archived_at')
            ->whereNull('t.superseded_by_id')->whereNull('a.archived_at')->where('a.visibility', 'visible');
        $this->ctx->constrain($q, 'ledger', 'read', null, 't');

        return $q->orderByDesc('t.posted_on')->limit(200)->get(['t.id', 't.account_id', 'a.name as account', 't.posted_on', 't.kind', 't.description', 't.quantity', 't.price', 't.amount'])
            ->map(function ($t) use ($shareOf) {
                $s = $shareOf($t->account_id);

                return $s <= 0 ? null : ['id' => $t->id, 'account_id' => $t->account_id, 'account' => $t->account, 'posted_on' => $t->posted_on, 'kind' => $t->kind, 'description' => $t->description,
                    'quantity' => $t->quantity !== null ? round((float) $t->quantity * $s, 6) : null, 'price' => $t->price !== null ? Dec::norm($t->price, 4) : null,
                    'amount' => Dec::round(bcmul(Dec::norm($t->amount), number_format($s, 12, '.', ''), 6), 2)];
            })->filter()->values()->all();
    }
}

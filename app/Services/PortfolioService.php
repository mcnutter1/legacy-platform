<?php

namespace App\Services;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/** Positions, lots, allocation/concentration and performance (time- vs money-weighted reported separately). */
final class PortfolioService
{
    /** FIFO lot relief for a sale; returns realized gain components. */
    public function relieveLots(string $workspaceId, string $accountId, string $instrumentId, string $quantity, string $date): array
    {
        $remaining = Dec::abs($quantity);
        $basis = '0';
        $lots = DB::table('lots')->where('workspace_id', $workspaceId)->where('account_id', $accountId)->where('instrument_id', $instrumentId)
            ->whereNull('archived_at')->where('remaining_quantity', '>', 0)->orderBy('acquired_on')->orderBy('id')->lockForUpdate()->get();
        $short = '0';
        $long = '0';
        foreach ($lots as $lot) {
            if (Dec::cmp($remaining, '0') <= 0) {
                break;
            }
            $rq = Dec::norm($lot->remaining_quantity, 10);
            $take = Dec::cmp($rq, $remaining) <= 0 ? $rq : $remaining;
            $per = Dec::div(Dec::add(Dec::norm($lot->cost_basis), Dec::norm($lot->basis_adjustment ?? '0')), Dec::norm($lot->quantity, 10), 8);
            $b = Dec::mul($per, $take);
            $basis = Dec::add($basis, $b);
            if (strtotime($date) - strtotime($lot->acquired_on) > 365 * 86400) {
                $long = Dec::add($long, $b);
            } else {
                $short = Dec::add($short, $b);
            }
            $left = bcsub($rq, $take, 10);
            DB::table('lots')->where('id', $lot->id)->update(['remaining_quantity' => $left, 'closed_on' => bccomp($left, '0', 10) === 0 ? $date : null, 'updated_at' => now()]);
            $remaining = bcsub($remaining, $take, 10);
        }

        return ['basis_relieved' => $basis, 'short_term_basis' => $short, 'long_term_basis' => $long, 'unmatched_quantity' => $remaining];
    }

    public function summary(AccessContext $ctx, ?string $asOf = null, ?array $personIds = null): array
    {
        $asOf ??= now()->toDateString();
        $scope = new OwnershipScope($ctx, $personIds, $asOf);
        $shares = [];
        $issues = [];
        $shareOf = function (string $accountId) use ($scope, &$shares, &$issues) {
            return $shares[$accountId] ??= $scope->share('account', $accountId, $issues)[0];
        };
        $q = DB::table('holdings as h')->join('accounts as a', 'a.id', '=', 'h.account_id')->leftJoin('instruments as i', 'i.id', '=', 'h.instrument_id')
            ->whereNull('h.archived_at')->whereNull('a.archived_at')->where('a.visibility', 'visible')->where('h.as_of', '<=', $asOf);
        $ctx->constrain($q, 'portfolio', 'read', null, 'h');
        $rows = $q->select('h.*', 'a.name as account_name', 'a.tax_bucket', 'a.kind as account_kind', 'i.symbol', 'i.name as instrument_name', 'i.asset_class',
            'i.kind as instrument_kind', 'i.country', 'i.sector', 'i.issuer', 'i.currency as instrument_currency', 'i.last_price', 'i.last_price_on')->orderByDesc('h.as_of')->get();
        $latest = [];
        // A sync writes an account's full set of positions per day (one source supplies them), so a position missing from
        // the account's latest synced snapshot was closed (sold or moved); manual positions carry forward from their own entry.
        $snapshot = [];
        foreach ($rows as $r) {
            if ($r->source !== 'manual') {
                $snapshot[$r->account_id] = max($snapshot[$r->account_id] ?? '', (string) $r->as_of);
            }
        }
        foreach ($rows as $r) {
            $k = $r->account_id.'|'.$r->instrument_id;
            if (isset($latest[$k])) {
                continue;
            }
            if ($r->source !== 'manual' && (string) $r->as_of < $snapshot[$r->account_id]) {
                continue;
            }
            $latest[$k] = $r;
        }
        $total = '0';
        $positions = [];
        $unvalued = [];
        $stale = [];
        $groups = ['asset_class' => [], 'sector' => [], 'issuer' => [], 'currency' => [], 'tax_bucket' => []];
        foreach ($latest as $r) {
            $share = $shareOf($r->account_id);
            if (bccomp($share, '0', 12) === 0) {
                continue;
            }
            $scale = fn (?string $v, int $dp = 6) => $v === null ? null : (bccomp($share, '1', 12) === 0 ? $v : Dec::round(bcmul($v, $share, 12), $dp));
            $value = $r->market_value !== null ? Dec::norm($r->market_value)
                : ($r->price !== null ? Dec::mul(Dec::norm($r->quantity, 10), Dec::norm($r->price, 8)) : null);
            $value = $scale($value, 2);
            $priceDate = $r->price_as_of ?? $r->as_of;
            if ($value === null) {
                $unvalued[] = ['account' => $r->account_name, 'symbol' => $r->symbol];
                continue;
            }
            if ((strtotime($asOf) - strtotime((string) $priceDate)) > 7 * 86400) {
                $stale[] = ['account' => $r->account_name, 'symbol' => $r->symbol, 'price_as_of' => $priceDate];
            }
            $total = Dec::add($total, $value);
            $metrics = json_decode((string) ($r->metrics ?? ''), true) ?: null;
            if ($metrics && bccomp($share, '1', 12) !== 0) {
                foreach (['day_change', 'total_return', 'dividends_received', 'dividend_forecast_1y'] as $k) {
                    if (isset($metrics[$k]) && is_numeric($metrics[$k])) {
                        $metrics[$k] = (string) round((float) $metrics[$k] * (float) $share, 2);
                    }
                }
            }
            $cost = $scale($r->cost_basis !== null ? Dec::norm($r->cost_basis) : null, 2);
            $class = AssetClassifier::classify($r->asset_class, $r->instrument_kind, $r->symbol, $r->instrument_name, $r->sector, $r->country) ?? 'unclassified';
            $positions[] = ['account_id' => $r->account_id, 'account' => $r->account_name, 'instrument_id' => $r->instrument_id, 'symbol' => $r->symbol,
                'name' => $r->instrument_name, 'quantity' => $scale(Dec::norm($r->quantity, 10), 10), 'price' => $r->price !== null ? Dec::norm($r->price, 8) : null,
                'value' => $value, 'cost_basis' => $cost, 'share' => $share,
                'unrealized' => $cost !== null ? Dec::sub($value, $cost) : null,
                'as_of' => $r->as_of, 'price_as_of' => $priceDate, 'asset_class' => $class, 'asset_class_inferred' => ! $r->asset_class && $class !== 'unclassified',
                'tax_bucket' => $r->tax_bucket, 'sector' => $r->sector, 'metrics' => $metrics,
                'sheltered' => in_array($r->tax_bucket, \App\Services\Tax\Deductions::SHELTERED_BUCKETS, true) || in_array($r->account_kind, \App\Services\Integrations\Providers\Provider::SHELTERED_KINDS, true)];
            foreach (['asset_class' => $class, 'sector' => $r->sector ?: 'unclassified', 'issuer' => $r->issuer ?: ($r->symbol ?: 'unknown'),
                'currency' => $r->currency ?: 'USD', 'tax_bucket' => $r->tax_bucket ?: 'taxable'] as $g => $key) {
                $groups[$g][$key] = Dec::add($groups[$g][$key] ?? '0', $value);
            }
        }
        $exposure = [];
        foreach ($groups as $g => $vals) {
            arsort($vals);
            $exposure[$g] = array_map(fn ($k, $v) => ['key' => $k, 'value' => $v, 'weight' => Dec::cmp($total, '0') > 0 ? Dec::div($v, $total, 6) : '0'], array_keys($vals), $vals);
        }
        $flags = [];
        foreach ($exposure['issuer'] as $e) {
            if (Dec::cmp($e['weight'], '0.10') > 0) {
                $flags[] = ['code' => 'concentration', 'message' => "{$e['key']} is ".round((float) $e['weight'] * 100, 1).'% of the portfolio.'];
            }
        }
        usort($positions, fn ($a, $b) => Dec::cmp($b['value'], $a['value']));
        $analytics = $this->analytics($ctx, $shareOf);
        // Accounts with holdings but no tracker analytics (e.g. synced only from Monarch) still get a row, valued from their positions.
        $tracked = array_column($analytics['accounts_performance'], 'account_id');
        foreach (collect($positions)->groupBy('account_id') as $id => $ps) {
            if (in_array($id, $tracked, true)) {
                continue;
            }
            $cost = $ps->every(fn ($p) => $p['cost_basis'] !== null) ? Dec::round($ps->reduce(fn ($c, $p) => Dec::add($c, $p['cost_basis']), '0'), 2) : null;
            $mv = Dec::round($ps->reduce(fn ($c, $p) => Dec::add($c, $p['value']), '0'), 2);
            $analytics['accounts_performance'][] = ['account_id' => $id, 'name' => $ps[0]['account'], 'sheltered' => $ps[0]['sheltered'], 'as_of' => $ps->max('as_of'),
                'market_value' => $mv, 'cost_basis' => $cost, 'total_return' => $cost !== null ? Dec::sub($mv, $cost) : null,
                'total_return_pct' => $cost !== null && Dec::cmp($cost, '0') > 0 ? Dec::div(Dec::sub($mv, $cost), $cost, 6) : null, 'realized_gain' => null,
                'dividends_received' => null, 'dividend_forecast_1y' => null, 'dividend_yield' => null, 'daily_change' => null, 'daily_change_pct' => null, 'cash' => null, 'returns' => null];
        }

        return ['as_of' => $asOf, 'total_value' => $total, 'positions' => $positions, 'exposure' => $exposure, 'flags' => $flags,
            'scope' => ['all' => $scope->all, 'person_ids' => $scope->all ? null : $scope->people, 'assumed_accounts' => $scope->assumed],
            'coverage' => ['positions' => count($positions), 'unvalued' => $unvalued, 'stale_prices' => $stale]] + $analytics + [
            'methodology' => 'Latest holding snapshot per account and instrument on or before the as-of date. Book value; look-through exposures are reported separately when available.'];
    }

    /** Account returns and dividend income from tracker analytics (latest per account), split taxable vs. sheltered. */
    private function analytics(AccessContext $ctx, callable $shareOf): array
    {
        $q = DB::table('portfolio_metrics as m')->join('accounts as a', 'a.id', '=', 'm.account_id')->whereNull('m.archived_at')->whereNull('a.archived_at')
            ->where('a.visibility', 'visible')->where('m.as_of', '>=', now()->subDays(10)->toDateString());
        $ctx->constrain($q, 'portfolio', 'read', null, 'm');
        $rows = $q->orderByDesc('m.as_of')->get(['m.*', 'a.name', 'a.kind', 'a.tax_bucket'])->unique('account_id')
            ->map(function ($r) use ($shareOf) {
                $s = (float) $shareOf($r->account_id);
                if ($s === 1.0 || $s === 0.0) {
                    return $s === 0.0 ? null : $r;
                }
                foreach (['market_value', 'cost_basis', 'total_return', 'realized_gain', 'dividends_received', 'dividend_forecast_1y', 'daily_change', 'cash'] as $k) {
                    $r->{$k} = $r->{$k} === null ? null : (string) round((float) $r->{$k} * $s, 2);
                }
                foreach (['dividends_monthly', 'dividends_forecast', 'dividends_by_ticker'] as $k) {
                    $r->{$k} = json_encode(array_map(fn ($v) => round((float) $v * $s, 2), json_decode((string) $r->{$k}, true) ?: []));
                }

                return $r;
            })->filter()->values();
        $sum = fn (array $xs) => Dec::round(array_reduce($xs, fn ($c, $v) => $v === null ? $c : Dec::add($c, Dec::norm((string) $v)), '0'), 2);
        $accounts = [];
        $hist = [];
        $fc = [];
        $tick = [];
        foreach ($rows as $r) {
            $sheltered = in_array($r->tax_bucket, \App\Services\Tax\Deductions::SHELTERED_BUCKETS, true) || in_array($r->kind, \App\Services\Integrations\Providers\Provider::SHELTERED_KINDS, true);
            $side = $sheltered ? 'sheltered' : 'taxable';
            $accounts[] = ['account_id' => $r->account_id, 'name' => $r->name, 'sheltered' => $sheltered, 'as_of' => $r->as_of, 'market_value' => $r->market_value,
                'cost_basis' => $r->cost_basis, 'total_return' => $r->total_return, 'total_return_pct' => $r->total_return_pct, 'realized_gain' => $r->realized_gain,
                'dividends_received' => $r->dividends_received, 'dividend_forecast_1y' => $r->dividend_forecast_1y, 'dividend_yield' => $r->dividend_yield,
                'daily_change' => $r->daily_change, 'daily_change_pct' => $r->daily_change_pct, 'cash' => $r->cash, 'returns' => json_decode((string) $r->returns, true) ?: null];
            foreach ((json_decode((string) $r->dividends_monthly, true) ?: []) as $m => $amt) {
                $hist[$m][$side] = Dec::add($hist[$m][$side] ?? '0', (string) $amt);
            }
            foreach ((json_decode((string) $r->dividends_forecast, true) ?: []) as $m => $amt) {
                $fc[$m][$side] = Dec::add($fc[$m][$side] ?? '0', (string) $amt);
            }
            foreach ((json_decode((string) $r->dividends_by_ticker, true) ?: []) as $t => $amt) {
                $tick[$t] = Dec::add($tick[$t] ?? '0', (string) $amt);
            }
        }
        ksort($hist);
        ksort($fc);
        arsort($tick, SORT_NUMERIC);
        $from = date('Y-m', strtotime('first day of -11 months'));
        $months = fn (array $by, callable $keep) => array_values(array_map(fn ($m) => ['month' => $m, 'taxable' => Dec::round($by[$m]['taxable'] ?? '0', 2),
            'sheltered' => Dec::round($by[$m]['sheltered'] ?? '0', 2)], array_filter(array_keys($by), $keep)));
        $side = fn (array $by, string $s, callable $keep) => $sum(array_map(fn ($m) => $by[$m][$s] ?? '0', array_filter(array_keys($by), $keep)));
        $recent = fn ($m) => $m >= $from;

        return [
            'performance' => $rows->isEmpty() ? null : ['market_value' => $sum($rows->pluck('market_value')->all()), 'cost_basis' => $sum($rows->pluck('cost_basis')->all()),
                'total_return' => $sum($rows->pluck('total_return')->all()), 'daily_change' => $sum($rows->pluck('daily_change')->all()),
                'dividends_received' => $sum($rows->pluck('dividends_received')->all()), 'dividend_forecast_1y' => $sum($rows->pluck('dividend_forecast_1y')->all()), 'accounts' => count($accounts)],
            'accounts_performance' => $accounts,
            'dividends' => ['monthly' => $months($hist, fn () => true), 'forecast' => $months($fc, fn () => true),
                'by_ticker' => array_map(fn ($t, $v) => ['symbol' => $t, 'amount' => Dec::round($v, 2)], array_slice(array_keys($tick), 0, 200), array_slice(array_values($tick), 0, 200)),
                'trailing_12m' => ['taxable' => $side($hist, 'taxable', $recent), 'sheltered' => $side($hist, 'sheltered', $recent)],
                'next_12m' => ['taxable' => $side($fc, 'taxable', fn () => true), 'sheltered' => $side($fc, 'sheltered', fn () => true)]],
        ];
    }

    /** Time-weighted (Modified Dietz chained monthly) and money-weighted (XIRR) returns for one account. */
    public function performance(AccessContext $ctx, string $accountId, string $from, string $to): array
    {
        $acct = DB::table('accounts')->where('workspace_id', $ctx->workspace->id)->where('id', $accountId)->first();
        if (! $acct || ! $ctx->can('portfolio', 'read', $acct->scope_id)) {
            throw \App\Support\ApiError::notFound();
        }
        $value = function (string $d) use ($accountId): ?float {
            $snap = DB::table('balance_snapshots')->where('account_id', $accountId)->where('as_of', '<=', $d)->whereNull('archived_at')->orderByDesc('as_of')->value('balance');
            if ($snap !== null) {
                return (float) $snap;
            }
            $h = DB::table('holdings')->where('account_id', $accountId)->where('as_of', '<=', $d)->whereNull('archived_at')->orderByDesc('as_of')->first();
            if (! $h) {
                return null;
            }

            return (float) DB::table('holdings')->where('account_id', $accountId)->where('as_of', $h->as_of)->sum('market_value');
        };
        $flows = DB::table('transactions')->where('account_id', $accountId)->whereNull('archived_at')->whereBetween('posted_on', [$from, $to])
            ->whereIn('kind', ['contribution', 'withdrawal', 'transfer'])->orderBy('posted_on')->get(['posted_on', 'amount']);
        $start = $value($from);
        $end = $value($to);
        if ($start === null || $end === null) {
            return ['status' => 'insufficient_data', 'message' => 'Balances are needed at both the start and end dates.'];
        }
        // Monthly Modified Dietz chain.
        $twr = 1.0;
        $cursor = $from;
        $periods = 0;
        while (strtotime($cursor) < strtotime($to)) {
            $next = min(date('Y-m-t', strtotime($cursor)), $to);
            if ($next === $cursor) {
                $next = date('Y-m-d', strtotime($cursor.' +1 day'));
            }
            $v0 = $value($cursor);
            $v1 = $value($next);
            if ($v0 === null || $v1 === null) {
                return ['status' => 'insufficient_data', 'message' => "Missing balance around {$cursor}."];
            }
            $days = max(1, (strtotime($next) - strtotime($cursor)) / 86400);
            $cf = 0.0;
            $wcf = 0.0;
            foreach ($flows as $f) {
                if ($f->posted_on > $cursor && $f->posted_on <= $next) {
                    $w = (strtotime($next) - strtotime($f->posted_on)) / 86400 / $days;
                    $cf += (float) $f->amount;
                    $wcf += (float) $f->amount * $w;
                }
            }
            $den = $v0 + $wcf;
            if (abs($den) > 1e-9) {
                $twr *= 1 + ($v1 - $v0 - $cf) / $den;
            }
            $periods++;
            $cursor = $next;
        }
        // XIRR from the investor perspective.
        $cfs = [[$from, -$start]];
        foreach ($flows as $f) {
            $cfs[] = [$f->posted_on, -(float) $f->amount];
        }
        $cfs[] = [$to, $end];
        $rate = 0.05;
        for ($i = 0; $i < 100; $i++) {
            $npv = 0.0;
            $d = 0.0;
            foreach ($cfs as [$dt, $amt]) {
                $t = (strtotime($dt) - strtotime($from)) / 86400 / 365.0;
                $npv += $amt / (1 + $rate) ** $t;
                $d -= $t * $amt / (1 + $rate) ** ($t + 1);
            }
            if (abs($d) < 1e-12) {
                break;
            }
            $newRate = $rate - $npv / $d;
            if (abs($newRate - $rate) < 1e-9) {
                $rate = $newRate;
                break;
            }
            $rate = max(-0.99, $newRate);
        }
        $years = max(1 / 365, (strtotime($to) - strtotime($from)) / 86400 / 365);

        return ['status' => 'ok', 'from' => $from, 'to' => $to, 'start_value' => round($start, 2), 'end_value' => round($end, 2),
            'net_flows' => round(array_sum(array_map(fn ($f) => (float) $f->amount, $flows->all())), 2),
            'time_weighted' => ['cumulative' => round($twr - 1, 6), 'annualized' => $years >= 1 ? round($twr ** (1 / $years) - 1, 6) : null, 'periods' => $periods],
            'money_weighted' => ['irr_annualized' => round($rate, 6)],
            'explanation' => 'Time-weighted return removes the effect of contribution timing (manager skill); money-weighted return reflects your actual dollar experience including timing.'];
    }
}

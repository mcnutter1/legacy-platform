<?php

namespace App\Services;

use App\Services\Integrations\Providers\Provider;
use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;

/** Accounts as a portfolio view: latest balance, change over standard periods and a year of history per account and group. */
final class AccountsOverviewService
{
    public const GROUPS = ['cash' => 'Cash', 'investments' => 'Investments', 'retirement' => 'Retirement', 'education' => 'Education & HSA',
        'other' => 'Other assets', 'credit' => 'Credit cards', 'loans' => 'Loans & mortgages'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** @param int $weeks history length in weeks (-1 = since the earliest snapshot, up to 20 years); $step 'week' or 'day' */
    public function build(?string $today = null, int $weeks = 52, string $step = 'week'): array
    {
        $today ??= now()->toDateString();
        $accts = $this->ctx->constrain(DB::table('accounts'), 'ledger', 'read')->whereNull('archived_at')->where('visibility', 'visible')->orderBy('name')->get();
        $ids = $accts->pluck('id');
        if ($weeks < 0) {
            $first = DB::table('balance_snapshots')->whereIn('account_id', $ids)->whereNull('archived_at')->min('as_of');
            $weeks = $first ? min(1040, max(52, (int) floor((strtotime($today) - strtotime(substr((string) $first, 0, 10))) / 604800))) : 52;
        }
        $since = date('Y-m-d', strtotime($today.' -'.max(400, $weeks * 7 + 31).' days'));
        $series = [];
        $raw = DB::table('balance_snapshots')->whereIn('account_id', $ids)->whereNull('archived_at')->where('as_of', '>=', $since)->where('as_of', '<=', $today)
            ->orderBy('as_of')->orderBy('updated_at')->get(['account_id', 'as_of', 'balance', 'source', 'source_ref'])->groupBy('account_id');
        $nw = app(NetWorthService::class);
        $metrics = DB::table('portfolio_metrics')->whereIn('account_id', $ids)->whereNull('archived_at')->orderByDesc('as_of')->get()->unique('account_id')->keyBy('account_id');
        foreach ($accts as $a) {
            // Once the source that owns the balance starts reporting, other sources' figures no longer count (same rule as net worth).
            $owner = \App\Services\Integrations\SyncService::effectiveRoles($a)['balance'] ?? null;
            $rows = $raw[$a->id] ?? collect();
            // The tracker's period start values (1 month, YTD, 1 year ago) extend the owner's own history backwards.
            $anchors = [];
            $m = $metrics[$a->id] ?? null;
            if ($owner && $m && $m->connection_id === $owner) {
                foreach ((json_decode((string) $m->returns, true) ?: []) as $r) {
                    $d = substr((string) ($r['start_date'] ?? ''), 0, 10);
                    if ($d !== '' && $d >= $since && isset($r['start_value']) && is_numeric($r['start_value'])) {
                        $anchors[$d] = Dec::norm((string) $r['start_value']);
                    }
                }
            }
            $ownerFrom = collect([$owner ? $rows->where('source_ref', $owner)->min('as_of') : null, $anchors ? min(array_keys($anchors)) : null])->filter()->min();
            foreach ($rows as $s) {
                if ($ownerFrom && $s->source_ref !== $owner && $s->source !== 'manual' && $s->as_of >= $ownerFrom) {
                    continue;
                }
                $series[$a->id][substr((string) $s->as_of, 0, 10)] = [Dec::norm($s->balance), $s->source];
            }
            foreach ($anchors as $d => $v) {
                $series[$a->id][$d] ??= [$v, 'tracker history'];
            }
            if (isset($series[$a->id])) {
                ksort($series[$a->id]);
            }
            [$val, $method, $vdate] = $nw->accountValue($a->id, $today);
            if ($val !== null) {
                $d = substr((string) ($vdate ?? $today), 0, 10);
                foreach (array_keys($series[$a->id] ?? []) as $k) {
                    if ($k > $d) {
                        unset($series[$a->id][$k]);
                    }
                }
                $series[$a->id][$d] = [$a->is_liability && Dec::cmp($val, '0') > 0 ? Dec::sub('0', $val) : $val, $method === 'holdings' ? 'holdings' : ($series[$a->id][$d][1] ?? $method)];
                ksort($series[$a->id]);
            }
        }
        $positions = DB::table('holdings')->whereIn('account_id', $ids)->whereNull('archived_at')->where('as_of', '>=', date('Y-m-d', strtotime($today.' -10 days')))
            ->selectRaw('account_id, count(distinct instrument_id) as n')->groupBy('account_id')->pluck('n', 'account_id');
        $periods = ['1d' => date('Y-m-d', strtotime($today.' -1 day')), '1m' => date('Y-m-d', strtotime($today.' -1 month')), '3m' => date('Y-m-d', strtotime($today.' -3 months')),
            'ytd' => ((int) substr($today, 0, 4) - 1).'-12-31', '1y' => date('Y-m-d', strtotime($today.' -1 year'))];
        $grid = [];
        if ($step === 'day') {
            for ($i = $weeks * 7; $i >= 0; $i--) {
                $grid[] = date('Y-m-d', strtotime($today." -{$i} days"));
            }
        } else {
            for ($i = $weeks; $i >= 0; $i--) {
                $grid[] = date('Y-m-d', strtotime($today." -{$i} weeks"));
            }
        }
        $at = function (array $pts, string $date): ?string {
            $v = null;
            foreach ($pts as $d => [$bal]) {
                if ($d > $date) {
                    break;
                }
                $v = $bal;
            }

            return $v;
        };
        $groups = [];
        $net = array_fill(0, count($grid), null);
        $assets = $net;
        $liabs = $net;
        foreach ($accts as $a) {
            $pts = $series[$a->id] ?? [];
            $last = $pts ? array_key_last($pts) : null;
            $balance = $last ? $pts[$last][0] : null;
            $changes = [];
            foreach ($periods as $k => $d) {
                $start = $balance !== null ? $at($pts, $d) : null;
                $changes[$k] = $start === null ? null : ['amount' => Dec::round(Dec::sub($balance, $start), 2),
                    'pct' => Dec::cmp(Dec::abs($start), '0.01') > 0 ? Dec::round(Dec::div(Dec::sub($balance, $start), Dec::abs($start), 8), 6) : null];
            }
            $spark = [];
            $keys = array_keys($pts);
            $k = -1;
            foreach ($grid as $d) {
                while ($k + 1 < count($keys) && $keys[$k + 1] <= $d) {
                    $k++;
                }
                $spark[] = $k < 0 ? null : round((float) $pts[$keys[$k]][0], 2);
            }
            foreach ($spark as $i => $v) {
                if ($v !== null) {
                    $net[$i] = ($net[$i] ?? 0) + $v;
                    if ($v < 0) {
                        $liabs[$i] = ($liabs[$i] ?? 0) + $v;
                    } else {
                        $assets[$i] = ($assets[$i] ?? 0) + $v;
                    }
                }
            }
            $m = $metrics[$a->id] ?? null;
            $g = self::group($a);
            $groups[$g][] = ['id' => $a->id, 'name' => $a->name, 'institution' => $a->institution, 'mask' => $a->mask, 'kind' => $a->kind, 'tax_bucket' => $a->tax_bucket,
                'is_liability' => (bool) $a->is_liability, 'balance' => $balance !== null ? Dec::round($balance, 2) : null, 'as_of' => $last, 'source' => $last ? $pts[$last][1] : null,
                'history_points' => count($pts), 'changes' => $changes, 'spark' => $spark, 'positions' => (int) ($positions[$a->id] ?? 0),
                'performance' => $m ? ['total_return' => $m->total_return, 'total_return_pct' => $m->total_return_pct, 'dividend_yield' => $m->dividend_yield,
                    'dividends_received' => $m->dividends_received, 'daily_change' => $m->daily_change, 'daily_change_pct' => $m->daily_change_pct,
                    'returns' => json_decode((string) $m->returns, true) ?: null, 'as_of' => $m->as_of] : null];
        }
        $out = [];
        $total = ['assets' => '0', 'liabilities' => '0'];
        foreach (self::GROUPS as $key => $label) {
            if (empty($groups[$key])) {
                continue;
            }
            $rows = $groups[$key];
            $bal = array_reduce($rows, fn ($c, $r) => $r['balance'] !== null ? Dec::add($c, $r['balance']) : $c, '0');
            $changes = [];
            foreach (array_keys($periods) as $k) {
                $with = array_filter($rows, fn ($r) => $r['changes'][$k] !== null);
                $amt = array_reduce($with, fn ($c, $r) => Dec::add($c, $r['changes'][$k]['amount']), '0');
                $startSum = array_reduce($with, fn ($c, $r) => Dec::add($c, Dec::sub($r['balance'], $r['changes'][$k]['amount'])), '0');
                $changes[$k] = $with ? ['amount' => Dec::round($amt, 2), 'pct' => Dec::cmp(Dec::abs($startSum), '0.01') > 0 ? Dec::round(Dec::div($amt, Dec::abs($startSum), 8), 6) : null,
                    'accounts' => count($with)] : null;
            }
            $spark = array_map(fn ($i) => array_reduce($rows, fn ($c, $r) => $r['spark'][$i] === null ? $c : ($c ?? 0) + $r['spark'][$i], null), array_keys($grid));
            $out[] = ['key' => $key, 'label' => $label, 'balance' => Dec::round($bal, 2), 'changes' => $changes, 'spark' => $spark, 'accounts' => $rows];
            $key = Dec::cmp($bal, '0') < 0 ? 'liabilities' : 'assets';
            $total[$key] = Dec::add($total[$key], $bal);
        }
        $netChanges = [];
        foreach (array_keys($periods) as $k) {
            $with = array_filter($out, fn ($g) => $g['changes'][$k] !== null);
            $netChanges[$k] = $with ? ['amount' => Dec::round(array_reduce($with, fn ($c, $g) => Dec::add($c, $g['changes'][$k]['amount']), '0'), 2)] : null;
        }

        return ['as_of' => $today, 'totals' => ['assets' => Dec::round($total['assets'], 2), 'liabilities' => Dec::round($total['liabilities'], 2),
            'net' => Dec::round(Dec::add($total['assets'], $total['liabilities']), 2), 'changes' => $netChanges],
            'series' => ['dates' => $grid, 'net' => $net, 'assets' => $assets, 'liabilities' => $liabs], 'groups' => $out,
            'note' => 'Balances are the latest snapshot per account. History comes from Monarch net-worth history, Snowball period values and daily syncs; changes compare with the latest balance on or before each date, so accounts without history that far back are left out of that change.'];
    }

    public static function group(object $a): string
    {
        return match (true) {
            $a->kind === 'credit_card' => 'credit',
            in_array($a->kind, ['loan', 'mortgage', 'heloc'], true) || ((bool) $a->is_liability && $a->kind !== 'credit_card') => 'loans',
            in_array($a->kind, ['529', 'hsa'], true) || in_array($a->tax_bucket, ['education', 'hsa'], true) => 'education',
            in_array($a->kind, Provider::SHELTERED_KINDS, true) || in_array($a->tax_bucket, ['pretax', 'roth'], true) => 'retirement',
            in_array($a->kind, ['checking', 'savings', 'money_market', 'cd', 'treasury'], true) => 'cash',
            in_array($a->kind, ['brokerage', 'crypto', 'private_fund', 'utma'], true) => 'investments',
            default => 'other',
        };
    }
}

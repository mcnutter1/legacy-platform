<?php

namespace App\Services\Integrations;

use App\Support\AccessContext;
use App\Support\Dec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Daily portfolio analytics from a tracker that computes them (Snowball): returns by period, dividends received and
 * forecast, yield and day change per account. Period start values double as dated balances for the account's history.
 */
final class PortfolioInsights
{
    private const PERIODS = ['1m', 'YTD', '1y'];

    public function __construct(private readonly AccessContext $ctx) {}

    /** @param array<string, mixed> $cfg connection config; insights_on is set when the day's refresh completes */
    public function refresh(object $c, array &$cfg): array
    {
        $today = now()->toDateString();
        $tools = array_column(json_decode((string) $c->tool_catalog, true) ?: [], 'name');
        if (($cfg['insights_on'] ?? null) === $today || ! in_array('GetPortfolioSummary', $tools, true)) {
            return [];
        }
        $client = IntegrationService::client($c);
        $n = 0;
        $issues = [];
        $limited = false;
        $done = DB::table('portfolio_metrics')->where('connection_id', $c->id)->where('as_of', $today)->pluck('account_id')->flip();
        foreach (DB::table('external_links')->where('connection_id', $c->id)->where('entity_type', 'account')->whereNull('archived_at')->get(['external_id', 'entity_id']) as $l) {
            $a = DB::table('accounts')->whereNull('archived_at')->find($l->entity_id);
            if (! $a || $a->visibility === 'ignored' || isset($done[$a->id]) || ! $this->ctx->can('portfolio', 'write', $a->scope_id)) {
                continue;
            }
            $roles = SyncService::effectiveRoles($a);
            if (($roles['holdings'] ?? null) !== $c->id && ($roles['balance'] ?? null) !== $c->id) {
                continue;
            }
            try {
                $this->one($client, $tools, $c, $a, (string) $l->external_id, $today, ($roles['balance'] ?? null) === $c->id);
                $n++;
            } catch (IntegrationError $e) {
                if ($e->reason === 'unauthorized') {
                    throw $e;
                }
                if ($e->reason === 'rate_limited') {
                    // Finish the remaining accounts on the next sync.
                    $limited = true;
                    break;
                }
                $issues[] = "{$a->name}: {$e->getMessage()}";
            }
        }
        if (! $limited) {
            $cfg['insights_on'] = $today;
        }

        return ['portfolio_insights' => $n] + ($limited ? ['insights_deferred' => true] : []) + ($issues ? ['insight_issues' => array_slice($issues, 0, 5)] : []);
    }

    private function one(McpClient $client, array $tools, object $c, object $a, string $pid, string $today, bool $balances): void
    {
        $num = fn ($v) => is_numeric($v) ? Dec::norm((string) $v) : null;
        $pct = fn ($v) => is_numeric($v) ? Dec::div(Dec::norm((string) $v, 8), '100', 8) : null;
        $sum = (array) $client->call('GetPortfolioSummary', ['portfolioId' => $pid]);
        $returns = [];
        if (in_array('GetPeriodPerformance', $tools, true)) {
            foreach (self::PERIODS as $period) {
                $res = $client->call('GetPeriodPerformance', ['portfolioId' => $pid, 'period' => $period, 'limitItems' => 1]);
                $s = is_array($res) ? (array) ($res['summary'] ?? []) : [];
                if (! $s) {
                    continue;
                }
                $start = substr((string) ($s['startDate'] ?? ''), 0, 10);
                $returns[strtolower($period)] = ['start_date' => $start ?: null, 'start_value' => $num($s['startValue'] ?? null), 'end_value' => $num($s['endValue'] ?? null),
                    'return' => $num($s['totalReturnAmount'] ?? null), 'return_pct' => $pct($s['totalReturnPercent'] ?? null),
                    'annualized_pct' => $pct($s['annualizedReturnPercent'] ?? null), 'dividends' => $num($s['dividendsReceived'] ?? null), 'price_gain' => $num($s['priceGainAmount'] ?? null)];
                if ($balances && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) && $start < $today && is_numeric($s['startValue'] ?? null)) {
                    $this->snapshot($c, $a, $start, Dec::norm((string) $s['startValue']));
                }
            }
        }
        $monthly = $forecast = $byTicker = [];
        if (in_array('GetDividendSummary', $tools, true)) {
            $groups = fn ($r) => collect(is_array($r) ? (array) ($r['groups'] ?? []) : [])->filter(fn ($g) => is_array($g) && isset($g['label']) && is_numeric($g['amount'] ?? null))
                ->mapWithKeys(fn ($g) => [mb_substr((string) $g['label'], 0, 32) => Dec::round(Dec::norm((string) $g['amount']), 2)])->all();
            $monthly = $groups($client->call('GetDividendSummary', ['portfolioId' => $pid, 'mode' => 'historical', 'groupBy' => 'month',
                'customPeriodFrom' => (now()->year - 1).'-01-01T00:00:00Z', 'customPeriodTo' => $today.'T23:59:59Z']));
            $forecast = $groups($client->call('GetDividendSummary', ['portfolioId' => $pid, 'mode' => 'forecast', 'period' => '12m', 'groupBy' => 'month']));
            $byTicker = $groups($client->call('GetDividendSummary', ['portfolioId' => $pid, 'mode' => 'historical', 'period' => '1y', 'groupBy' => 'ticker']));
        }
        $vals = ['market_value' => $num($sum['totalMarketValue'] ?? null), 'cost_basis' => $num($sum['totalCostBasis'] ?? null), 'total_return' => $num($sum['totalReturnAmount'] ?? null),
            'total_return_pct' => $pct($sum['totalReturnPercent'] ?? null), 'price_gain' => $num($sum['priceGainAmount'] ?? null), 'realized_gain' => $num($sum['realizedGainAmount'] ?? null),
            'dividends_received' => $num($sum['totalDividendsReceived'] ?? null), 'dividend_forecast_1y' => $num($sum['dividendForecast1y'] ?? null),
            'dividend_yield' => $pct($sum['dividendYield'] ?? null), 'daily_change' => $num($sum['dailyChangeAmount'] ?? null), 'daily_change_pct' => $pct($sum['dailyChangePercent'] ?? null),
            'cash' => $num($sum['cashBalance'] ?? null), 'returns' => json_encode($returns), 'dividends_monthly' => json_encode($monthly ?: new \stdClass),
            'dividends_forecast' => json_encode($forecast ?: new \stdClass), 'dividends_by_ticker' => json_encode($byTicker ?: new \stdClass),
            'connection_id' => $c->id, 'archived_at' => null, 'updated_at' => now()];
        $existing = DB::table('portfolio_metrics')->where('account_id', $a->id)->where('as_of', $today)->first();
        if ($existing) {
            DB::table('portfolio_metrics')->where('id', $existing->id)->update($vals + ['edit_version' => $existing->edit_version + 1]);
        } else {
            DB::table('portfolio_metrics')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $a->workspace_id, 'scope_id' => $a->scope_id, 'account_id' => $a->id,
                'as_of' => $today, 'created_by' => $this->ctx->user->id, 'created_at' => now(), 'edit_version' => 1]);
        }
        $this->cash($c, $a, $today, $vals['cash'], $vals['market_value'], $balances);
    }

    /**
     * Snowball's position list leaves out uninvested cash (and margin debit), but its portfolio value includes it.
     * Record it as a cash position beside today's holdings, and keep today's balance at the portfolio value.
     */
    public function cash(object $c, object $a, string $today, ?string $cash, ?string $total, bool $balances): void
    {
        $hasPositions = DB::table('holdings')->where('account_id', $a->id)->where('as_of', $today)->where('source_ref', $c->id)->whereNull('archived_at')->exists();
        if ($hasPositions && $cash !== null) {
            $inst = DB::table('instruments')->where('workspace_id', $a->workspace_id)->where('symbol', 'CASH')->where('kind', 'cash')->first();
            $instId = $inst->id ?? (string) Str::ulid();
            if (! $inst) {
                DB::table('instruments')->insert(['id' => $instId, 'workspace_id' => $a->workspace_id, 'symbol' => 'CASH', 'name' => 'Cash', 'kind' => 'cash', 'asset_class' => 'cash',
                    'currency' => 'USD', 'last_price' => '1', 'last_price_on' => $today, 'price_source' => $c->provider, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
            }
            $row = DB::table('holdings')->where('account_id', $a->id)->where('as_of', $today)->where('instrument_id', $instId)->first();
            $vals = ['quantity' => Dec::norm($cash, 10), 'price' => '1', 'market_value' => Dec::norm($cash), 'cost_basis' => Dec::norm($cash), 'currency' => 'USD', 'price_as_of' => $today,
                'source' => $c->provider, 'source_ref' => $c->id, 'value_state' => 'actual', 'archived_at' => Dec::cmp($cash, '0') === 0 ? now() : null, 'updated_at' => now()];
            if ($row) {
                DB::table('holdings')->where('id', $row->id)->update($vals + ['edit_version' => $row->edit_version + 1]);
            } elseif (Dec::cmp($cash, '0') !== 0) {
                DB::table('holdings')->insert($vals + ['id' => (string) Str::ulid(), 'workspace_id' => $a->workspace_id, 'scope_id' => $a->scope_id, 'account_id' => $a->id,
                    'instrument_id' => $instId, 'as_of' => $today, 'created_by' => $this->ctx->user->id, 'created_at' => now(), 'edit_version' => 1]);
            }
        }
        if ($balances && $total !== null) {
            DB::table('balance_snapshots')->where('account_id', $a->id)->where('as_of', $today)->where('source_ref', $c->id)->whereNull('archived_at')
                ->update(['balance' => Dec::norm($total), 'updated_at' => now()]);
        }
    }

    /** A dated balance where the account has none for that day. */
    private function snapshot(object $c, object $a, string $date, string $balance): void
    {
        if (DB::table('balance_snapshots')->where('account_id', $a->id)->where('as_of', $date)->whereNull('archived_at')->exists()) {
            return;
        }
        DB::table('balance_snapshots')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $a->workspace_id, 'scope_id' => $a->scope_id, 'account_id' => $a->id,
            'as_of' => $date, 'balance' => $balance, 'currency' => $a->currency ?? 'USD', 'source' => $c->provider, 'source_ref' => $c->id, 'value_state' => 'actual',
            'created_by' => $this->ctx->user->id, 'created_at' => now(), 'updated_at' => now(), 'edit_version' => 1]);
    }
}

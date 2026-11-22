import { useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Money, Notice, PageHeader, Query, Stat } from '../components/ui';
import { ChartFrame, Donut, LineChart, StackedBarChart, color } from '../components/charts';
import { ResourceSection } from '../components/resource';
import { date, humanize, money, num, pct } from '../lib/format';

interface HoldingMetrics { avg_price?: string; day_change?: string; day_change_pct?: string; total_return?: string; total_return_pct?: string; dividend_yield?: string; dividends_received?: string; dividend_forecast_1y?: string; expense_ratio?: string }
interface Position { account_id: string; account: string; symbol: string | null; name: string | null; quantity: string; price: string | null; value: string; cost_basis: string | null; unrealized: string | null; price_as_of: string; asset_class: string; tax_bucket: string; sector: string | null; sheltered: boolean; metrics: HoldingMetrics | null }
interface PeriodReturn { start_date: string | null; return: string | null; return_pct: string | null; dividends: string | null }
interface AccountPerf { account_id: string; name: string; sheltered: boolean; market_value: string | null; cost_basis: string | null; total_return: string | null; total_return_pct: string | null; dividends_received: string | null; dividend_forecast_1y: string | null; dividend_yield: string | null; daily_change: string | null; daily_change_pct: string | null; returns: Record<string, PeriodReturn> | null }
interface Month { month: string; taxable: string; sheltered: string }
interface PortfolioData {
  as_of: string; total_value: string; positions: Position[];
  exposure: Record<string, { key: string; value: string; weight: string }[]>;
  flags: { code: string; message: string }[];
  coverage: { positions: number; unvalued: { account: string; symbol: string }[]; stale_prices: { account: string; symbol: string; price_as_of: string }[] };
  performance: { market_value: string; cost_basis: string; total_return: string; daily_change: string; dividends_received: string; dividend_forecast_1y: string; accounts: number } | null;
  accounts_performance: AccountPerf[];
  dividends: { monthly: Month[]; forecast: Month[]; by_ticker: { symbol: string; amount: string }[]; trailing_12m: { taxable: string; sheltered: string }; next_12m: { taxable: string; sheltered: string } };
  methodology: string;
}
interface Overview { series: { dates: string[] }; groups: { key: string; spark: (number | null)[] }[] }

const p100 = (v: string | undefined | null) => (v == null ? null : Number(v) / 100);
const tone = (v: number | null | undefined) => (v == null ? '' : v >= 0 ? 'text-positive' : 'text-negative');
const signedPct = (v: number | null | undefined, d = 1) => (v == null ? '—' : `${v > 0 ? '+' : v < 0 ? '−' : ''}${pct(Math.abs(v), d)}`);
const MONTH = (m: string) => new Date(`${m}-15`).toLocaleString('en-US', { month: 'short', year: '2-digit' });

export default function Portfolio() {
  const { path } = useWorkspace();
  const q = useWsQuery<PortfolioData>(['portfolio'], 'portfolio');
  const ov = useWsQuery<Overview>(['accounts-overview'], 'accounts/overview');
  const [search, setSearch] = useState('');
  const [bySecurity, setBySecurity] = useState(false);
  const [scope, setScope] = useState<'all' | 'taxable' | 'sheltered'>('all');
  const trend = useMemo(() => {
    const o = ov.data;
    if (!o) return null;
    const gs = o.groups.filter((g) => ['investments', 'retirement', 'education'].includes(g.key));
    return { labels: o.series.dates.map((d) => d.slice(5)), values: o.series.dates.map((_, i) => gs.reduce<number | null>((s, g) => (g.spark[i] == null ? s : (s ?? 0) + (g.spark[i] as number)), null)) };
  }, [ov.data]);
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Wealth" title="Investments" description="Holdings, prices, performance and dividend income across brokerage, retirement and education accounts. Prices and analytics refresh with each Snowball and Monarch sync." />
      <Query q={q}>
        {(d) => {
          const perf = d.performance;
          const totalPct = perf && Number(perf.cost_basis) ? Number(perf.total_return) / Number(perf.cost_basis) : null;
          const t12 = Number(d.dividends.trailing_12m.taxable) + Number(d.dividends.trailing_12m.sheltered);
          const n12 = Number(d.dividends.next_12m.taxable) + Number(d.dividends.next_12m.sheltered);
          const visible = d.positions.filter((p) => (scope === 'all' || (scope === 'sheltered') === p.sheltered)
            && (!search || `${p.symbol} ${p.name} ${p.account}`.toLowerCase().includes(search.toLowerCase())));
          const rows = bySecurity ? Object.values(visible.reduce<Record<string, Position & { accounts: number }>>((m, p) => {
            const k = p.symbol ?? p.name ?? '?';
            const e = m[k];
            m[k] = e ? { ...e, quantity: String(Number(e.quantity) + Number(p.quantity)), value: String(Number(e.value) + Number(p.value)),
              cost_basis: e.cost_basis != null && p.cost_basis != null ? String(Number(e.cost_basis) + Number(p.cost_basis)) : null,
              unrealized: e.unrealized != null && p.unrealized != null ? String(Number(e.unrealized) + Number(p.unrealized)) : null,
              metrics: { ...e.metrics, dividend_forecast_1y: String(Number(e.metrics?.dividend_forecast_1y ?? 0) + Number(p.metrics?.dividend_forecast_1y ?? 0)) }, accounts: e.accounts + 1, account: `${e.accounts + 1} accounts` } : { ...p, accounts: 1 };
            return m;
          }, {})).sort((a, b) => Number(b.value) - Number(a.value)) : visible;
          const hist = d.dividends.monthly.slice(-24);
          const months = [...hist.map((m) => ({ ...m, f: false })), ...d.dividends.forecast.filter((m) => !hist.some((h) => h.month === m.month)).map((m) => ({ ...m, f: true }))];
          return (
            <>
              <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
                <Stat label="Portfolio value" value={money(d.total_value)} hint={`${d.coverage.positions} positions · ${date(d.as_of)}`} />
                <Stat label="Total return" value={perf ? `${Number(perf.total_return) >= 0 ? '+' : '−'}${money(Math.abs(Number(perf.total_return)))}` : '—'} tone={perf ? (Number(perf.total_return) >= 0 ? 'positive' : 'negative') : 'neutral'}
                  hint={perf ? `${signedPct(totalPct)} on ${money(perf.cost_basis)} invested` : 'Connect Snowball for returns'} />
                <Stat label="Today" value={perf ? `${Number(perf.daily_change) >= 0 ? '+' : '−'}${money(Math.abs(Number(perf.daily_change)))}` : '—'} tone={perf ? (Number(perf.daily_change) >= 0 ? 'positive' : 'negative') : 'neutral'}
                  hint={perf && Number(perf.market_value) ? signedPct(Number(perf.daily_change) / (Number(perf.market_value) - Number(perf.daily_change)), 2) : undefined} />
                <Stat label="Dividends · last 12 months" value={money(t12)} hint={`${money(d.dividends.trailing_12m.taxable)} taxable · ${money(d.dividends.trailing_12m.sheltered)} tax-advantaged`} />
                <Stat label="Dividends · next 12 months" value={money(n12)} hint={Number(d.total_value) ? `${pct(n12 / Number(d.total_value), 2)} forward yield` : undefined} />
              </div>
              {d.flags.length > 0 && <Notice tone="warning">{d.flags.map((f) => f.message).join(' ')}</Notice>}
              {d.coverage.stale_prices.length > 0 && <Notice tone="warning">{d.coverage.stale_prices.length} position(s) have prices older than 7 days; they refresh on the next sync.</Notice>}

              <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
                <Card title="Value over time" subtitle="Investment, retirement and education accounts, weekly.">
                  {trend && trend.values.filter((v) => v != null).length > 1
                    ? <ChartFrame title="Invested value" chart={<LineChart labels={trend.labels} series={[{ label: 'Value', values: trend.values, color: color(0) }]} />}
                      table={<table className="data-table"><tbody>{trend.labels.map((l, i) => <tr key={l}><td className="num">{l}</td><td className="text-right"><Money value={trend.values[i]} /></td></tr>)}</tbody></table>} />
                    : <p className="text-sm text-muted">History builds from each sync; Monarch's balance history and Snowball's period values fill in the past.</p>}
                </Card>
                <Card title="Dividend income" subtitle="Paid by month (solid) and forecast for the next 12 months (light); taxable vs. tax-advantaged accounts.">
                  {months.length ? (
                    <ChartFrame title="Dividends by month"
                      chart={<StackedBarChart labels={months.map((m) => MONTH(m.month))} series={[
                        { label: 'Taxable', values: months.map((m) => (m.f ? 0 : Number(m.taxable))), color: color(1) },
                        { label: 'Tax-advantaged', values: months.map((m) => (m.f ? 0 : Number(m.sheltered))), color: color(0) },
                        { label: 'Taxable (forecast)', values: months.map((m) => (m.f ? Number(m.taxable) : 0)), color: color(1), dashed: true },
                        { label: 'Tax-advantaged (forecast)', values: months.map((m) => (m.f ? Number(m.sheltered) : 0)), color: color(0), dashed: true }]} />}
                      table={<table className="data-table"><thead><tr><th>Month</th><th className="text-right">Taxable</th><th className="text-right">Tax-advantaged</th><th /></tr></thead>
                        <tbody>{months.map((m) => <tr key={m.month}><td className="num">{m.month}</td><td className="text-right"><Money value={m.taxable} cents /></td><td className="text-right"><Money value={m.sheltered} cents /></td><td className="text-xs text-muted">{m.f ? 'forecast' : ''}</td></tr>)}</tbody></table>} />
                  ) : <p className="text-sm text-muted">No dividend history yet.</p>}
                  <p className="mt-2 text-xs">Taxable dividends flow to <Link className="link" to={path('tax/income')}>Tax › Dividends &amp; income</Link> and the tax forecast.</p>
                </Card>
              </div>

              {d.accounts_performance.length > 0 && (
                <Card title="Performance by account" pad={false}>
                  <div className="table-wrap">
                    <table className="data-table">
                      <thead><tr><th>Account</th><th className="text-right">Value</th><th className="text-right">Today</th><th className="text-right">1M</th><th className="text-right">YTD</th><th className="text-right">1Y</th>
                        <th className="text-right">Total return</th><th className="text-right">Dividends received</th><th className="text-right">Yield</th></tr></thead>
                      <tbody>{[...d.accounts_performance].sort((a, b) => Number(b.market_value) - Number(a.market_value)).map((a) => {
                        const r = (k: string) => (a.returns?.[k]?.return_pct != null ? Number(a.returns[k]!.return_pct) : null);
                        return (
                          <tr key={a.account_id}>
                            <td><Link className="link" to={path(`accounts/${a.account_id}`)}>{a.name}</Link><span className="block text-xs text-muted">{a.sheltered ? 'Tax-advantaged' : 'Taxable'}</span></td>
                            <td className="text-right"><Money value={a.market_value} /></td>
                            <td className={`num text-right ${tone(a.daily_change_pct != null ? Number(a.daily_change_pct) : null)}`}>{signedPct(a.daily_change_pct != null ? Number(a.daily_change_pct) : null, 2)}</td>
                            {['1m', 'ytd', '1y'].map((k) => <td key={k} className={`num text-right ${tone(r(k))}`}>{signedPct(r(k))}</td>)}
                            <td className={`text-right ${tone(a.total_return != null ? Number(a.total_return) : null)}`}><Money value={a.total_return} sign /><span className="block text-xs">{signedPct(a.total_return_pct != null ? Number(a.total_return_pct) : null)}</span></td>
                            <td className="text-right"><Money value={a.dividends_received} /></td>
                            <td className="num text-right">{a.dividend_yield != null ? pct(a.dividend_yield, 2) : '—'}</td>
                          </tr>
                        );
                      })}</tbody>
                    </table>
                  </div>
                  <p className="px-5 py-3 text-xs text-muted">Period returns are total returns (price change plus dividends) as computed by Snowball. Time- and money-weighted returns from your own balances are on each account's Performance tab.</p>
                </Card>
              )}

              <Card title="Positions" pad={false}
                actions={<span className="text-sm text-muted">{rows.length} shown · <Money value={rows.reduce((s, p) => s + Number(p.value), 0)} /></span>}>
                <div className="flex flex-wrap items-end gap-3 border-b border-line px-5 py-3">
                  <label className="field min-w-56 flex-1"><span className="sr-only">Search</span><input type="search" placeholder="Search symbol, name or account" value={search} onChange={(e) => setSearch(e.target.value)} /></label>
                  <label className="field"><span className="sr-only">Accounts</span>
                    <select value={scope} onChange={(e) => setScope(e.target.value as typeof scope)}><option value="all">All accounts</option><option value="taxable">Taxable only</option><option value="sheltered">Tax-advantaged only</option></select></label>
                  <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={bySecurity} onChange={(e) => setBySecurity(e.target.checked)} /> Combine by security</label>
                </div>
                <div className="table-wrap">
                  <table className="data-table">
                    <thead><tr><th>Security</th><th>Account</th><th className="text-right">Shares</th><th className="text-right">Price</th><th className="text-right">Today</th><th className="text-right">Value</th>
                      <th className="text-right">Cost basis</th><th className="text-right">Gain / loss</th><th className="text-right">Yield</th><th className="text-right">Div. next 12m</th></tr></thead>
                    <tbody>
                      {rows.map((p, i) => {
                        const day = p100(p.metrics?.day_change_pct);
                        const gainPct = p.unrealized != null && p.cost_basis && Number(p.cost_basis) ? Number(p.unrealized) / Number(p.cost_basis) : null;
                        return (
                          <tr key={`${p.account_id}-${p.symbol}-${i}`}>
                            <td><span className="font-medium">{p.symbol}</span><span className="block max-w-56 truncate text-xs text-muted">{p.name}{p.sector ? ` · ${p.sector}` : ''}</span></td>
                            <td className="text-sm text-muted">{bySecurity ? p.account : <Link className="hover:underline" to={path(`accounts/${p.account_id}`)}>{p.account}</Link>}</td>
                            <td className="num text-right">{num(p.quantity, 4)}</td>
                            <td className="num text-right">{money(p.price, { cents: true })}<span className="block text-xs text-muted">{date(p.price_as_of)}</span></td>
                            <td className={`num text-right ${tone(day)}`}>{signedPct(day, 2)}</td>
                            <td className="text-right"><Money value={p.value} /></td>
                            <td className="text-right"><Money value={p.cost_basis} /></td>
                            <td className={`text-right ${tone(p.unrealized != null ? Number(p.unrealized) : null)}`}><Money value={p.unrealized} sign /><span className="block text-xs">{signedPct(gainPct)}</span></td>
                            <td className="num text-right">{p.metrics?.dividend_yield != null ? pct(p100(p.metrics.dividend_yield), 2) : '—'}</td>
                            <td className="text-right">{p.metrics?.dividend_forecast_1y ? <Money value={p.metrics.dividend_forecast_1y} cents /> : '—'}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              </Card>

              <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
                {(['asset_class', 'sector', 'tax_bucket'] as const).map((k) => (
                  <Card key={k} title={`By ${humanize(k === 'tax_bucket' ? 'tax treatment' : k)}`}>
                    <ChartFrame title={`Exposure by ${humanize(k)}`} chart={<Donut items={(d.exposure[k] ?? []).slice(0, 8).map((e) => ({ label: humanize(e.key), value: Number(e.value) }))} />}
                      table={<table className="data-table"><tbody>{(d.exposure[k] ?? []).map((e) => <tr key={e.key}><td>{humanize(e.key)}</td><td className="text-right"><Money value={e.value} /></td><td className="num text-right">{pct(e.weight)}</td></tr>)}</tbody></table>} />
                  </Card>
                ))}
              </div>

              {d.dividends.by_ticker.length > 0 && (
                <Card title="Top dividend payers · last 12 months" pad={false}>
                  <div className="table-wrap">
                    <table className="data-table"><thead><tr><th>Symbol</th><th className="text-right">Received</th></tr></thead>
                      <tbody>{d.dividends.by_ticker.map((t) => <tr key={t.symbol}><td className="font-medium">{t.symbol}</td><td className="text-right"><Money value={t.amount} cents /></td></tr>)}</tbody></table>
                  </div>
                </Card>
              )}
              <p className="text-xs text-muted">{d.methodology}</p>
            </>
          );
        }}
      </Query>
      <details className="rounded-xl border border-line bg-surface">
        <summary className="cursor-pointer px-5 py-4 font-medium">Securities &amp; valuations</summary>
        <div className="space-y-6 border-t border-line p-5">
          <ResourceSection type="instruments" description="Securities master: classification drives allocation and concentration." />
          <ResourceSection type="valuations" filter={{}} title="Valuations" description="Accepted valuations by purpose (market, tax, replacement, estate). Proposed values require acceptance." />
        </div>
      </details>
    </div>
  );
}

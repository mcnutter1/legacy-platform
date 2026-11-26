import { Fragment, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { useResourceList, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { ScopeControls, useOwners } from '../components/ownerScope';
import { PreOpen } from '../components/futures';
import { Card, Money, Notice, PageHeader, Query, Stat, Tabs } from '../components/ui';
import { ChartFrame, Donut, Sparkline, StackedBarChart, color } from '../components/charts';
import { Segmented, TrendChart } from '../components/trendChart';
import { Movers, accountHistory, intradayHistory, liveDay, quoteTime, useLiveQuotes, type AccountsOverview, type LiveQuote, type MarketHistory } from '../components/movers';
import { ResourceSection } from '../components/resource';
import { SecurityLink } from '../components/investments';
import { DipCard, useDips } from '../components/dips';
import { date, humanize, money, num, pct } from '../lib/format';

interface HoldingMetrics { avg_price?: string; day_change?: string; day_change_pct?: string; total_return?: string; total_return_pct?: string; dividend_yield?: string; dividends_received?: string; dividend_forecast_1y?: string; expense_ratio?: string }
interface Position { account_id: string; account: string; instrument_id?: string; symbol: string | null; name: string | null; quantity: string; price: string | null; value: string; cost_basis: string | null; unrealized: string | null; price_as_of: string; asset_class: string; tax_bucket: string; sector: string | null; sheltered: boolean; share?: string; metrics: HoldingMetrics | null }
interface PeriodReturn { start_date: string | null; return: string | null; return_pct: string | null; dividends: string | null }
interface AccountPerf { account_id: string; name: string; sheltered: boolean; market_value: string | null; cost_basis: string | null; total_return: string | null; total_return_pct: string | null; dividends_received: string | null; dividend_forecast_1y: string | null; dividend_yield: string | null; daily_change: string | null; daily_change_pct: string | null; cash: string | null; returns: Record<string, PeriodReturn> | null }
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
  scope?: { all: boolean; person_ids: string[] | null; assumed_accounts: number };
}
type Overview = AccountsOverview;
type Holding = Position & { lines: Position[] };

const p100 = (v: string | undefined | null) => (v == null ? null : Number(v) / 100);
const tone = (v: number | null | undefined) => (v == null ? '' : v >= 0 ? 'text-positive' : 'text-negative');
const signedPct = (v: number | null | undefined, d = 1) => (v == null || !Number.isFinite(v) ? '—' : `${v > 0 ? '+' : v < 0 ? '−' : ''}${pct(Math.abs(v), d)}`);
const signedMoney = (v: number) => `${v >= 0 ? '+' : '−'}${money(Math.abs(v), { compact: true })}`;
const MONTH = (m: string) => new Date(`${m}-15`).toLocaleString('en-US', { month: 'short', year: '2-digit' });
const isCash = (p: Position) => p.symbol === 'CASH' || p.asset_class === 'cash';

/** One row per security across accounts, with the account lines kept for drill-down. */
function combine(ps: Position[]): Holding[] {
  const by: Record<string, Holding> = {};
  for (const p of ps) {
    const k = p.symbol ?? p.name ?? '?';
    const e = by[k];
    if (!e) { by[k] = { ...p, lines: [p] }; continue; }
    const sum = (a: string | null, b: string | null) => (a != null && b != null ? String(Number(a) + Number(b)) : null);
    by[k] = { ...e, quantity: String(Number(e.quantity) + Number(p.quantity)), value: String(Number(e.value) + Number(p.value)), cost_basis: sum(e.cost_basis, p.cost_basis),
      unrealized: sum(e.unrealized, p.unrealized), account: `${e.lines.length + 1} accounts`, sheltered: e.sheltered && p.sheltered,
      metrics: { ...e.metrics, dividend_forecast_1y: String(Number(e.metrics?.dividend_forecast_1y ?? 0) + Number(p.metrics?.dividend_forecast_1y ?? 0)) }, lines: [...e.lines, p] };
  }
  return Object.values(by);
}

type Tab = 'overview' | 'holdings' | 'performance' | 'allocation' | 'income' | 'opportunities' | 'data';

export default function Portfolio() {
  const [owners, setOwners] = useOwners();
  const q = useWsQuery<PortfolioData>(['portfolio'], 'portfolio', { query: { owners: owners.join(',') || undefined } });
  const ov = useWsQuery<Overview>(['accounts-overview'], 'accounts/overview');
  const people = useResourceList('persons', { limit: 100 });
  const names = owners.map((id) => String((people.data?.data ?? []).find((p) => p.id === id)?._title ?? '').split(' ')[0]).filter(Boolean);
  const scopeLabel = names.length ? `${names.length > 2 ? `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}` : names.join(' & ')}'s portfolio` : 'the family portfolio';
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Wealth" title="Investments" description="Holdings, performance, allocation, income and opportunities across brokerage, retirement and education accounts. Prices refresh live while the market is open; analytics with each Snowball and Monarch sync."
        actions={<ScopeControls owners={owners} onOwners={setOwners} assumed={q.data?.scope?.assumed_accounts ?? 0} />} />
      <Query q={q}>{(d) => <Body d={d} ov={ov.data ?? null} scopeLabel={scopeLabel} />}</Query>
    </div>
  );
}

function Body({ d, ov, scopeLabel }: { d: PortfolioData; ov: Overview | null; scopeLabel: string }) {
  const [params, setParams] = useSearchParams();
  const tab = (params.get('tab') ?? 'overview') as Tab;
  const go = (t: string) => { const next = new URLSearchParams(params); if (t === 'overview') next.delete('tab'); else next.set('tab', t); setParams(next, { replace: true }); window.scrollTo({ top: 0, behavior: 'smooth' }); };
  const total = Number(d.total_value);
  const perf = d.performance;
  const withBasis = d.positions.filter((p) => p.cost_basis != null && !isCash(p));
  const basis = withBasis.reduce((t, p) => t + Number(p.cost_basis), 0);
  const unreal = withBasis.reduce((t, p) => t + Number(p.unrealized ?? 0), 0);
  const t12 = Number(d.dividends.trailing_12m.taxable) + Number(d.dividends.trailing_12m.sheltered);
  const n12 = Number(d.dividends.next_12m.taxable) + Number(d.dividends.next_12m.sheltered);
  const weighted = (k: string) => {
    const xs = d.accounts_performance.filter((a) => a.returns?.[k]?.return_pct != null && Number(a.market_value) > 0);
    const w = xs.reduce((t, a) => t + Number(a.market_value), 0);
    return w ? xs.reduce((t, a) => t + Number(a.returns![k]!.return_pct) * Number(a.market_value), 0) / w : null;
  };
  const ytd = weighted('ytd'), oneYear = weighted('1y');
  const nAccts = new Set(d.positions.map((p) => p.account_id)).size;
  const live = useLiveQuotes();
  // Until live quotes answer, the last-sync figure is a stale day; only fall back to it if quotes are off or failed.
  const quotesPending = live.isLoading;
  const day = live.data?.enabled && Object.keys(live.data.quotes).length ? liveDay(d.positions, live.data.quotes) : null;
  const dayGain = day ? day.gain : quotesPending ? null : perf ? Number(perf.daily_change) : null;
  const asOf = day ? quoteTime(live.data) : perf ? 'As of the last Snowball sync' : null;
  const dips = useDips();
  const holdings = new Set(d.positions.map((p) => p.symbol ?? p.name)).size;
  const tabs: { id: Tab; label: string; count?: number }[] = [
    { id: 'overview', label: 'Overview' }, { id: 'holdings', label: 'Holdings', count: holdings }, { id: 'performance', label: 'Performance' },
    { id: 'allocation', label: 'Allocation' }, { id: 'income', label: 'Income' },
    { id: 'opportunities', label: 'Opportunities', ...(dips.data?.candidates.length ? { count: dips.data.candidates.length } : {}) }, { id: 'data', label: 'Securities & data' },
  ];
  return (
    <>
      <div className="stat-strip lg:grid lg:grid-cols-5 lg:gap-4">
        <Stat label="Portfolio value" value={money(total, { compact: total >= 1e7 })} hint={`${d.coverage.positions} positions in ${nAccts} account${nAccts === 1 ? '' : 's'} · ${date(d.as_of)}`} />
        <Stat label={live.data?.session.cash_open ? 'Today' : 'Day\'s change'} value={quotesPending ? <span className="animate-pulse text-muted" aria-label="Loading live quotes">…</span> : dayGain != null ? signedMoney(dayGain) : '—'}
          tone={dayGain == null ? 'neutral' : dayGain >= 0 ? 'positive' : 'negative'}
          hint={quotesPending ? 'Loading live quotes…' : dayGain != null && total ? <>{signedPct(dayGain / (total - dayGain), 2)}{asOf && <span className="block text-muted">{live.data?.session.cash_open && <span aria-hidden className="mr-1 inline-block h-1.5 w-1.5 animate-pulse rounded-full bg-positive align-middle" />}{asOf}</span>}</> : undefined} />
        <Stat label="Return this year" value={signedPct(ytd)} tone={ytd == null ? 'neutral' : ytd >= 0 ? 'positive' : 'negative'} hint={`1 year ${signedPct(oneYear)} · value-weighted, with dividends`} />
        <Stat label="Unrealized gain" value={signedMoney(unreal)} tone={unreal >= 0 ? 'positive' : 'negative'} hint={basis ? `${signedPct(unreal / basis)} on ${money(basis, { compact: true })} cost` : 'No cost basis on file'} />
        <Stat label="Dividends" value={<button className="hover:underline" onClick={() => go('income')}>{money(n12, { compact: true })}/yr</button>} hint={<>{total ? pct(n12 / total, 2) : '—'} forward yield · {money(t12, { compact: true })} last 12 months</>} />
      </div>

      <div className="sticky top-14 z-20 -mx-4 bg-canvas/95 px-4 pt-1 backdrop-blur sm:-mx-8 sm:px-8">
        <Tabs value={tab} onChange={go} tabs={tabs} />
      </div>

      {tab === 'overview' && <OverviewTab d={d} ov={ov} scopeLabel={scopeLabel} live={live.data} go={go} />}
      {tab === 'holdings' && <Positions d={d} quotes={live.data?.quotes ?? {}} pending={live.isLoading} />}
      {tab === 'performance' && <PerformanceTab d={d} ov={ov} day={day} live={live.data} quotesPending={quotesPending} />}
      {tab === 'allocation' && <Allocation d={d} />}
      {tab === 'income' && <IncomeTab d={d} />}
      {tab === 'opportunities' && <DipCard />}
      {tab === 'data' && (
        <div className="space-y-6">
          <ResourceSection type="instruments" description="Securities master: classification drives allocation and concentration." />
          <ResourceSection type="valuations" filter={{}} title="Valuations" description="Accepted valuations by purpose (market, tax, replacement, estate). Proposed values require acceptance." />
          <p className="text-xs text-muted">{d.methodology} Cash and margin balances count as a CASH position so account totals match Snowball.</p>
        </div>
      )}
    </>
  );
}

function OverviewTab({ d, ov, scopeLabel, live, go }: { d: PortfolioData; ov: Overview | null; scopeLabel: string; live: ReturnType<typeof useLiveQuotes>['data']; go: (t: string) => void }) {
  const total = Number(d.total_value);
  const perf = d.performance;
  const cash = d.positions.filter(isCash).reduce((t, p) => t + Number(p.value), 0);
  const sheltered = d.positions.filter((p) => p.sheltered).reduce((t, p) => t + Number(p.value), 0);
  return (
    <div className="space-y-6">
      {d.flags.length > 0 && <Notice tone="warning">{d.flags.map((f) => f.message).join(' ')}</Notice>}
      {d.coverage.stale_prices.length > 0 && <Notice tone="warning">{d.coverage.stale_prices.length} position(s) have prices older than 7 days; they refresh on the next sync.</Notice>}
      <PreOpen positions={d.positions} scopeLabel={scopeLabel} />
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
        <Card title="Value over time" className="xl:col-span-3"><ValueChart d={d} ov={ov} /></Card>
        <Card title="At a glance" className="xl:col-span-2">
          <dl className="grid grid-cols-2 gap-x-6 gap-y-3 text-sm">
            <div><dt className="text-ink-soft">Invested</dt><dd className="font-semibold"><Money value={total - cash} /></dd></div>
            <div><dt className="text-ink-soft">Cash and margin</dt><dd className={`font-semibold ${cash < 0 ? 'text-negative' : ''}`}><Money value={cash} /></dd></div>
            <div><dt className="text-ink-soft">Tax-advantaged</dt><dd className="font-semibold"><Money value={sheltered} /> <span className="text-xs font-normal text-muted">{pct(sheltered / (total || 1), 0)}</span></dd></div>
            <div><dt className="text-ink-soft">Taxable</dt><dd className="font-semibold"><Money value={total - sheltered} /> <span className="text-xs font-normal text-muted">{pct((total - sheltered) / (total || 1), 0)}</span></dd></div>
            <div><dt className="text-ink-soft">Total return (all time)</dt><dd className={`font-semibold ${tone(perf ? Number(perf.total_return) : null)}`}>{perf ? signedMoney(Number(perf.total_return)) : '—'}</dd></div>
            <div><dt className="text-ink-soft">Dividends received (all time)</dt><dd className="font-semibold">{perf ? <Money value={perf.dividends_received} /> : '—'}</dd></div>
          </dl>
          <TopHoldings positions={d.positions} total={total} />
          <button className="btn-ghost btn-sm mt-2" onClick={() => go('holdings')}>All holdings →</button>
        </Card>
      </div>
      <Movers positions={d.positions} live={live} />
      <OpportunitiesTeaser go={go} />
    </div>
  );
}

/** Overview: the top buy-the-dip ideas in one line each, linking to the full Opportunities tab. */
function OpportunitiesTeaser({ go }: { go: (t: string) => void }) {
  const q = useDips();
  const c = q.data?.candidates ?? [];
  if (!q.data?.enabled || !c.length) return null;
  return (
    <Card title="Opportunities" subtitle={`${c.filter((x) => x.verdict === 'ripe').length} holdings look ripe to buy on a dip`} actions={<button className="btn-secondary btn-sm" onClick={() => go('opportunities')}>See all {c.length} →</button>} pad={false}>
      <ul className="divide-y divide-line">{c.slice(0, 3).map((x) => (
        <li key={x.symbol}>
          <button className="flex w-full items-center gap-3 px-5 py-3 text-left hover:bg-sunken/50" onClick={() => go('opportunities')}>
            <span className="w-16 shrink-0 font-semibold">{x.symbol}</span>
            <span className="min-w-0 flex-1"><span className="block truncate text-sm">{x.name}</span><span className="block text-xs text-muted">{x.dip.days} trading days from its {date(x.dip.peak_on)} high{x.analyst_upside != null ? ` · analysts ${signedPct(x.analyst_upside, 0)}` : ''}</span></span>
            <span className="hidden w-28 sm:block"><Sparkline values={x.chart.closes.slice(-60)} positive={false} /></span>
            <span className="num w-16 shrink-0 text-right font-semibold text-negative">{signedPct(x.dip.depth, 1)}</span>
          </button>
        </li>
      ))}</ul>
    </Card>
  );
}

function PerformanceTab({ d, ov, day, live, quotesPending }: { d: PortfolioData; ov: Overview | null; day: ReturnType<typeof liveDay> | null; live: ReturnType<typeof useLiveQuotes>['data']; quotesPending: boolean }) {
  const { path } = useWorkspace();
  const total = Number(d.total_value);
  return (
    <div className="space-y-6">
      <Card title="Value over time"><ValueChart d={d} ov={ov} /></Card>
      {d.accounts_performance.length > 0 && (
        <Card title="Performance by account" pad={false}>
          <div className="table-wrap">
            <table className="data-table">
              <thead><tr><th>Account</th><th className="text-right">Value</th><th className="text-right">Weight</th><th className="text-right">Today</th><th className="text-right">1M</th><th className="text-right">YTD</th><th className="text-right">1Y</th>
                <th className="text-right">Total return</th><th className="text-right">Cash</th><th className="text-right">Yield</th></tr></thead>
              <tbody>{[...d.accounts_performance].filter((a) => Number(a.market_value) > 1).sort((a, b) => Number(b.market_value) - Number(a.market_value)).map((a) => {
                const r = (k: string) => (a.returns?.[k]?.return_pct != null ? Number(a.returns[k]!.return_pct) : null);
                const f = (v: string | null) => (v == null ? null : Number(v));
                const liveAcct = day && live ? liveDay(d.positions.filter((p) => p.account_id === a.account_id), live.quotes) : null;
                const today = liveAcct && liveAcct.quotedValue ? liveAcct.gain / (liveAcct.quotedValue - liveAcct.gain) : quotesPending ? null : f(a.daily_change_pct);
                return (
                  <tr key={a.account_id}>
                    <td><Link className="link" to={path(`accounts/${a.account_id}`)}>{a.name}</Link><span className="block text-xs text-muted">{a.sheltered ? 'Tax-advantaged' : 'Taxable'}</span></td>
                    <td className="text-right"><Money value={a.market_value} /></td>
                    <td className="num text-right text-muted">{pct(Number(a.market_value) / (total || 1), 1)}</td>
                    <td className={`num text-right ${tone(today)}`}>{signedPct(today, 2)}</td>
                    {['1m', 'ytd', '1y'].map((k) => <td key={k} className={`num text-right ${tone(r(k))}`}>{signedPct(r(k))}</td>)}
                    <td className={`text-right ${tone(a.total_return != null ? Number(a.total_return) : null)}`}><Money value={a.total_return} sign /><span className="block text-xs">{signedPct(f(a.total_return_pct))}</span></td>
                    <td className={`text-right ${Number(a.cash) < 0 ? 'text-negative' : ''}`}><Money value={a.cash} /></td>
                    <td className="num text-right">{a.dividend_yield != null ? pct(a.dividend_yield, 2) : '—'}</td>
                  </tr>
                );
              })}</tbody>
            </table>
          </div>
          <p className="px-5 py-3 text-xs text-muted">Returns are total returns (price change plus dividends) as computed by Snowball; accounts without Snowball analytics show their value only. Negative cash is margin borrowing. Time- and money-weighted returns from your own balances are on each account's Performance tab.</p>
        </Card>
      )}
    </div>
  );
}

function IncomeTab({ d }: { d: PortfolioData }) {
  return <Dividends d={d} />;
}

type Range = '1d' | '5d' | '1m' | '3m' | '6m' | '1y' | '3y' | '5y' | 'max';
const RANGES: [Range, string][] = [['1d', '1D'], ['5d', '5D'], ['1m', '1M'], ['3m', '3M'], ['6m', '6M'], ['1y', '1Y'], ['3y', '3Y'], ['5y', '5Y'], ['max', 'Lifetime']];
/** Weekly points shown from the standard (1 year) overview. */
const WEEKS: Partial<Record<Range, number>> = { '3m': 14, '6m': 27, '1y': 53 };

/** The same accounts as the positions, so the latest point equals the portfolio value. */
function ValueChart({ d, ov }: { d: PortfolioData; ov: Overview | null }) {
  const [range, setRange] = useState<Range>('1y');
  const intraday = range === '1d' || range === '5d';
  const longer = !intraday && !WEEKS[range];
  const ovr = useWsQuery<Overview>(['accounts-overview', range], 'accounts/overview', { query: { range }, enabled: longer });
  const mh = useWsQuery<MarketHistory>(['market-history', range], 'market/history', { query: { range }, enabled: intraday, retry: false, refetchInterval: range === '1d' ? 120_000 : false });
  const source = longer ? ovr.data ?? null : ov;
  const hist = useMemo(() => (source ? accountHistory(d.positions, source) : null), [source, d]);
  const live = useMemo(() => (intraday && mh.data ? intradayHistory(d.positions, mh.data) : null), [intraday, mh.data, d]);
  if (intraday ? mh.isLoading : !hist) return <p className="text-sm text-muted">Loading history…</p>;
  let times: number[] = [], values: (number | null)[] = [];
  if (intraday) {
    if (live) ({ times, values } = live);
  } else {
    const n = WEEKS[range] ?? hist!.times.length;
    times = hist!.times.slice(-n);
    values = hist!.values.slice(-n);
  }
  const firstV = values.find((v) => v != null) ?? null, lastV = values[values.length - 1] ?? null;
  const since = range === '1d' ? 'since the previous close' : range === '5d' ? 'over 5 trading days' : times.length ? `since ${date(new Date(times[0]!).toISOString().slice(0, 10))}` : '';
  const title = intraday ? 'Portfolio value, intraday' : range === '1m' ? 'Portfolio value, daily' : 'Portfolio value, weekly';
  return (
    <div>
      <div className="mb-2 flex flex-wrap items-center gap-3 text-xs">
        <Segmented value={range} onChange={setRange} options={RANGES} label="Range" />
        {firstV != null && lastV != null && <span className={`ml-auto ${tone(lastV - firstV)}`}>{signedMoney(lastV - firstV)} ({signedPct((lastV - firstV) / Math.abs(firstV || 1))}) {since}</span>}
      </div>
      {intraday && !live
        ? <p className="py-10 text-center text-sm text-muted">{mh.data?.enabled === false ? 'Live quotes are turned off.' : 'No intraday prices for these holdings right now.'}</p>
        : <TrendChart title={title} summary={`${money(lastV ?? 0)} now`} legend={false} intraday={intraday} times={times} lines={[{ label: 'Portfolio value', values }]} />}
      {intraday
        ? live && <p className="mt-2 text-xs text-muted">Today's share counts of {live.symbols} quoted securit{live.symbols === 1 ? 'y' : 'ies'} priced at delayed {range === '1d' ? '5' : '30'}-minute quotes (Yahoo Finance, unofficial). Cash and funds without intraday prices are held at their latest value ({money(live.flat)}).</p>
        : hist && <p className="mt-2 text-xs text-muted">{range === '1m' ? 'Day-end' : 'Week-end'} values of the {hist.accounts} accounts that hold these positions. Includes deposits and withdrawals, so it isn't a return.
          {longer && range !== '1m' && ' Goes back as far as recorded balances do.'}
          {hist.carried > 0 && ` ${hist.carried} account${hist.carried === 1 ? ' has' : 's have'} no earlier history and ${hist.carried === 1 ? 'is' : 'are'} held at ${hist.carried === 1 ? 'its' : 'their'} first value.`}
          {hist.differ.length > 0 && ` The chart uses each account's balance as on Accounts and Net worth; ${hist.differ.map((x) => `${x.name} shows ${money(x.balance)} there vs ${money(x.held)} in positions`).join('; ')} (its balance comes from another source; change it on the account's Sources).`}</p>}
    </div>
  );
}

function TopHoldings({ positions, total }: { positions: Position[]; total: number }) {
  const top = combine(positions.filter((p) => !isCash(p))).sort((a, b) => Number(b.value) - Number(a.value)).slice(0, 8);
  const max = Number(top[0]?.value ?? 1);
  return (
    <div className="mt-5">
      <p className="text-sm font-medium">Largest holdings</p>
      <ul className="mt-2 space-y-1.5 text-sm">{top.map((h) => (
        <li key={h.symbol ?? h.name} className="grid grid-cols-[4.5rem_1fr_auto] items-center gap-2">
          <span className="truncate" title={h.name ?? ''}><SecurityLink symbol={h.symbol} id={h.instrument_id}>{h.symbol ?? h.name}</SecurityLink></span>
          <span className="h-2 rounded-full bg-sunken"><span className="block h-2 rounded-full bg-pine" style={{ width: `${(Number(h.value) / max) * 100}%` }} /></span>
          <span className="num text-right text-xs"><Money value={h.value} /> <span className="text-muted">{pct(Number(h.value) / (total || 1), 1)}</span></span>
        </li>
      ))}</ul>
    </div>
  );
}

const DIMENSIONS: [string, string][] = [['asset_class', 'Asset class'], ['sector', 'Sector'], ['account', 'Account'], ['tax_bucket', 'Tax treatment']];

function Allocation({ d }: { d: PortfolioData }) {
  const [dim, setDim] = useState('asset_class');
  const [mode, setMode] = useState<'pct' | 'amount'>('pct');
  const total = Number(d.total_value) || 1;
  const items = dim === 'account'
    ? Object.entries(d.positions.reduce<Record<string, number>>((m, p) => ({ ...m, [p.account]: (m[p.account] ?? 0) + Number(p.value) }), {})).map(([k, v]) => ({ key: k, value: v })).sort((a, b) => b.value - a.value)
    : (d.exposure[dim] ?? []).map((e) => ({ key: humanize(e.key), value: Number(e.value) }));
  const shown = items.slice(0, 9);
  const rest = items.slice(9).reduce((t, x) => t + x.value, 0);
  const donut = [...shown, ...(rest ? [{ key: 'Other', value: rest }] : [])].filter((x) => x.value > 0).map((x) => ({ label: x.key, value: x.value }));
  return (
    <Card title="Allocation" actions={<div className="flex flex-wrap gap-2">
      <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label="Group by">
        {DIMENSIONS.map(([k, l]) => <button key={k} className={`rounded-md px-2 py-0.5 text-xs ${dim === k ? 'bg-pine text-white' : 'text-ink-soft'}`} aria-pressed={dim === k} onClick={() => setDim(k)}>{l}</button>)}
      </div>
      <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label="Values as">
        {([['pct', '%'], ['amount', '$']] as const).map(([k, l]) => <button key={k} className={`rounded-md px-2 py-0.5 text-xs ${mode === k ? 'bg-pine text-white' : 'text-ink-soft'}`} aria-pressed={mode === k} onClick={() => setMode(k)}>{l}</button>)}
      </div>
    </div>}>
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <ChartFrame title={`By ${DIMENSIONS.find(([k]) => k === dim)![1].toLowerCase()}`} chart={<Donut items={donut} mode={mode} size={200} />}
          table={<table className="data-table"><tbody>{items.map((e) => <tr key={e.key}><td>{e.key}</td><td className="text-right"><Money value={e.value} /></td><td className="num text-right">{pct(e.value / total, 1)}</td></tr>)}</tbody></table>} />
        <ul className="space-y-2 self-center text-sm">{items.slice(0, 10).map((e, i) => (
          <li key={e.key}>
            <div className="flex justify-between"><span className="truncate">{e.key}</span><span className="num">{mode === 'pct' ? pct(e.value / total, 1) : money(e.value)}</span></div>
            <div className="mt-0.5 h-1.5 rounded-full bg-sunken"><div className="h-1.5 rounded-full" style={{ width: `${Math.max(0, (e.value / (items[0]?.value || 1)) * 100)}%`, background: color(i) }} /></div>
          </li>
        ))}</ul>
      </div>
    </Card>
  );
}

type SortKey = 'value' | 'gain' | 'gain_pct' | 'day' | 'yield' | 'income';

function Positions({ d, quotes, pending }: { d: PortfolioData; quotes: Record<string, LiveQuote>; pending?: boolean }) {
  const { path } = useWorkspace();
  const [search, setSearch] = useState('');
  const [bySecurity, setBySecurity] = useState(true);
  const [scope, setScope] = useState<'all' | 'taxable' | 'sheltered'>('all');
  const [sort, setSort] = useState<SortKey>('value');
  const [open, setOpen] = useState<string | null>(null);
  const total = Number(d.total_value) || 1;
  const visible = d.positions.filter((p) => (scope === 'all' || (scope === 'sheltered') === p.sheltered) && (!search || `${p.symbol} ${p.name} ${p.account}`.toLowerCase().includes(search.toLowerCase())));
  const rows: Holding[] = bySecurity ? combine(visible) : visible.map((p) => ({ ...p, lines: [p] }));
  const gainPct = (p: Position) => (p.unrealized != null && p.cost_basis && Number(p.cost_basis) ? Number(p.unrealized) / Number(p.cost_basis) : null);
  const dayOf = (p: Position) => quotes[(p.symbol ?? '').toUpperCase()]?.change_pct ?? (pending ? null : p100(p.metrics?.day_change_pct));
  const key: Record<SortKey, (p: Position) => number> = {
    value: (p) => Number(p.value), gain: (p) => Number(p.unrealized ?? -Infinity), gain_pct: (p) => gainPct(p) ?? -Infinity, day: (p) => dayOf(p) ?? -Infinity,
    yield: (p) => Number(p.metrics?.dividend_yield ?? -Infinity), income: (p) => Number(p.metrics?.dividend_forecast_1y ?? -Infinity),
  };
  rows.sort((a, b) => key[sort](b) - key[sort](a));
  const sum = rows.reduce((s, p) => s + Number(p.value), 0);
  const th = (k: SortKey, label: string) => (
    <th className="text-right"><button className={`text-right ${sort === k ? 'font-semibold text-ink' : ''}`} aria-sort={sort === k ? 'descending' : undefined} onClick={() => setSort(k)}>{label}{sort === k ? ' ↓' : ''}</button></th>
  );
  return (
    <Card title="Positions" pad={false} actions={<span className="text-xs text-muted sm:text-sm">{rows.length} shown · <Money value={sum} /> · {pct(sum / total, 0)} of the portfolio</span>}>
      <div className="flex flex-wrap items-end gap-3 border-b border-line px-5 py-3">
        <label className="field min-w-0 flex-1 sm:min-w-56"><span className="sr-only">Search</span><input type="search" placeholder="Search symbol, name or account" value={search} onChange={(e) => setSearch(e.target.value)} /></label>
        <label className="field"><span className="sr-only">Accounts</span>
          <select value={scope} onChange={(e) => setScope(e.target.value as typeof scope)}><option value="all">All accounts</option><option value="taxable">Taxable only</option><option value="sheltered">Tax-advantaged only</option></select></label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={bySecurity} onChange={(e) => setBySecurity(e.target.checked)} /> Combine by security</label>
        <label className="field sm:hidden"><span className="sr-only">Sort by</span>
          <select value={sort} onChange={(e) => setSort(e.target.value as SortKey)}>{([['value', 'Largest first'], ['day', 'Best today'], ['gain', 'Biggest gain ($)'], ['gain_pct', 'Biggest gain (%)'], ['yield', 'Highest yield'], ['income', 'Most income']] as const).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
      </div>
      <ul className="divide-y divide-line sm:hidden">
        {rows.map((p, i) => {
          const day = dayOf(p);
          const g = p.unrealized != null ? Number(p.unrealized) : null;
          const lq = quotes[(p.symbol ?? '').toUpperCase()];
          return (
            <li key={`m-${p.symbol ?? p.name}-${i}`} className="flex items-start justify-between gap-3 px-4 py-3">
              <div className="min-w-0">
                <SecurityLink symbol={p.symbol} id={p.lines[0]?.instrument_id} />
                <span className="block truncate text-xs text-muted">{p.name}</span>
                <span className="block text-xs text-muted">{num(p.quantity, 2)} × {money(lq?.price ?? p.price, { cents: true })} · {bySecurity && p.lines.length > 1 ? `${p.lines.length} accounts` : p.lines[0]!.account}</span>
              </div>
              <div className="shrink-0 text-right">
                <p className="num font-semibold"><Money value={p.value} /></p>
                <p className={`num text-xs ${tone(day)}`}>{signedPct(day, 2)} today</p>
                {g != null && <p className={`num text-xs ${tone(g)}`}>{signedMoney(g)} ({signedPct(gainPct(p))})</p>}
              </div>
            </li>
          );
        })}
      </ul>
      <div className="table-wrap hidden sm:block">
        <table className="data-table">
          <thead><tr><th>Security</th><th>{bySecurity ? 'Held in' : 'Account'}</th><th className="text-right">Shares</th><th className="text-right">Price</th>{th('day', 'Today')}{th('value', 'Value')}<th className="text-right">Weight</th>
            <th className="text-right">Cost basis</th>{th('gain', 'Gain / loss')}{th('yield', 'Yield')}{th('income', 'Income / yr')}</tr></thead>
          <tbody>
            {rows.map((p, i) => {
              const day = dayOf(p);
              const lq = quotes[(p.symbol ?? '').toUpperCase()];
              const k = `${p.symbol ?? p.name}-${bySecurity ? '' : p.account_id}-${i}`;
              const multi = bySecurity && p.lines.length > 1;
              return (
                <Fragment key={k}>
                  <tr>
                    <td><SecurityLink symbol={p.symbol} id={p.lines[0]?.instrument_id} /><span className="block max-w-56 truncate text-xs text-muted">{p.name}{p.sector ? ` · ${p.sector}` : ''}</span></td>
                    <td className="text-sm text-muted">{multi ? <button className="link" aria-expanded={open === k} onClick={() => setOpen(open === k ? null : k)}>{p.lines.length} accounts</button>
                      : <Link className="hover:underline" to={path(`accounts/${p.account_id}`)}>{p.lines[0]!.account}</Link>}</td>
                    <td className="num text-right">{num(p.quantity, 4)}</td>
                    <td className="num text-right">{lq ? <>{money(lq.price, { cents: true })}<span className="block text-xs text-muted">live</span></> : <>{money(p.price, { cents: true })}<span className="block text-xs text-muted">{date(p.price_as_of)}</span></>}</td>
                    <td className={`num text-right ${tone(day)}`}>{signedPct(day, 2)}</td>
                    <td className="text-right"><Money value={p.value} /></td>
                    <td className="num text-right text-muted">{pct(Number(p.value) / total, 1)}</td>
                    <td className="text-right"><Money value={p.cost_basis} /></td>
                    <td className={`text-right ${tone(p.unrealized != null ? Number(p.unrealized) : null)}`}><Money value={p.unrealized} sign /><span className="block text-xs">{signedPct(gainPct(p))}</span></td>
                    <td className="num text-right">{p.metrics?.dividend_yield != null ? pct(p100(p.metrics.dividend_yield), 2) : '—'}</td>
                    <td className="text-right">{p.metrics?.dividend_forecast_1y && Number(p.metrics.dividend_forecast_1y) ? <Money value={p.metrics.dividend_forecast_1y} /> : '—'}</td>
                  </tr>
                  {open === k && p.lines.map((l) => (
                    <tr key={`${k}-${l.account_id}`} className="bg-sunken/40 text-sm">
                      <td /><td><Link className="hover:underline" to={path(`accounts/${l.account_id}`)}>{l.account}</Link></td><td className="num text-right">{num(l.quantity, 4)}</td><td /><td />
                      <td className="text-right"><Money value={l.value} /></td><td /><td className="text-right"><Money value={l.cost_basis} /></td>
                      <td className={`text-right ${tone(l.unrealized != null ? Number(l.unrealized) : null)}`}><Money value={l.unrealized} sign /></td><td /><td />
                    </tr>
                  ))}
                </Fragment>
              );
            })}
          </tbody>
        </table>
      </div>
    </Card>
  );
}

function Dividends({ d }: { d: PortfolioData }) {
  const { path } = useWorkspace();
  const hist = d.dividends.monthly.slice(-24);
  const months = [...hist.map((m) => ({ ...m, f: false })), ...d.dividends.forecast.filter((m) => !hist.some((h) => h.month === m.month)).map((m) => ({ ...m, f: true }))];
  return (
    <div className="grid grid-cols-1 gap-6 xl:grid-cols-3">
      <Card title="Dividend income" className="xl:col-span-2" subtitle="Paid by month and forecast for the next 12 months; taxable vs. tax-advantaged accounts."
        actions={<Link className="btn-secondary btn-sm" to={path('portfolio/dividends')}>Full breakdown →</Link>}>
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
      <Card title="Top payers · last 12 months" pad={false} actions={<Link className="link text-sm" to={path('portfolio/dividends')}>All →</Link>}>
        {d.dividends.by_ticker.length ? (
          <div className="table-wrap max-h-96 overflow-y-auto">
            <table className="data-table"><tbody>{d.dividends.by_ticker.slice(0, 15).map((t) => <tr key={t.symbol}><td><SecurityLink symbol={t.symbol} /></td><td className="text-right"><Money value={t.amount} cents /></td></tr>)}</tbody></table>
          </div>
        ) : <p className="px-5 py-4 text-sm text-muted">None yet.</p>}
      </Card>
    </div>
  );
}

import { useMemo, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { ScopeControls, useOwners } from '../components/ownerScope';
import { Card, Empty, KeyValue, Money, Notice, PageHeader, Query, Stat, Tabs } from '../components/ui';
import { BarChart, ChartFrame } from '../components/charts';
import { Segmented, TrendChart } from '../components/trendChart';
import { useLiveQuotes } from '../components/movers';
import { signedMoney, signedPct, tone } from '../components/investments';
import { AnalystCard, DipChecklist, useOutlook } from '../components/dips';
import { date, humanize, money, num, pct } from '../lib/format';
import { RecordMark } from '../components/media';

interface Metrics { day_change?: string; day_change_pct?: string; total_return?: string; total_return_pct?: string; dividend_yield?: string; dividends_received?: string; dividend_forecast_1y?: string }
interface Pos { account_id: string; account: string; quantity: string; price: string | null; value: string; cost_basis: string | null; unrealized: string | null; share: string;
  price_as_of: string; sheltered: boolean; tax_bucket: string | null; metrics: Metrics | null; dividends_12m: number | null }
interface Lot { id: string; account_id: string; account: string; acquired_on: string; origin: string | null; quantity: number; remaining: number; cost_per_share: number; cost_basis: number;
  term: 'long' | 'short'; long_term_on: string; closed_on: string | null; wash_sale_disallowed: number | null; value?: number | null; gain?: number | null }
interface Activity { id: string; account_id: string; account: string; posted_on: string; kind: string; description: string | null; quantity: number | null; price: string | null; amount: string }
export interface DivStats { frequency: string | null; per_year: number | null; last_ex_date: string | null; last_amount: number; ttm_per_share: number | null; growth_1y: number | null; cagr_5y: number | null; streak: number | null; next: string[] }
interface Detail {
  as_of: string; scope: { all: boolean; assumed_accounts: number } | null;
  instrument: { id: string; symbol: string; name: string | null; kind: string; asset_class: string; sector: string | null; issuer: string | null; country: string | null; currency: string; quotable: boolean };
  totals: { quantity: string; value: string; cost_basis: string | null; cost_missing: number; unrealized: string | null; average_cost: string | null; price: string | null; price_as_of: string | null;
    weight: number | null; accounts: number; sheltered_value: string; day_change: number; total_return: number; dividends_received: number; dividend_forecast_1y: number; dividends_12m: number;
    dividend_yield: number | null; yield_on_cost: number | null };
  positions: Pos[]; lots: { open: Lot[]; closed: Lot[]; short_term_gain: number; long_term_gain: number };
  history: { date: string; quantity: number; value: number; cost_basis: number }[]; activity: Activity[]; methodology: string;
}
interface Chart { enabled: boolean; range: string; times: number[]; closes: number[]; source?: string; dividends: { date: string; amount: number }[]; stats: DivStats | null;
  meta: { price: number | null; previous_close: number | null; high_52w: number | null; low_52w: number | null; currency: string | null; exchange: string | null; name: string | null } | null }

type Range = '1m' | '6m' | 'ytd' | '1y' | '5y' | 'max';
const RANGES: [Range, string][] = [['1m', '1M'], ['6m', '6M'], ['ytd', 'YTD'], ['1y', '1Y'], ['5y', '5Y'], ['max', 'Max']];
const FREQ: Record<string, string> = { monthly: 'Monthly', quarterly: 'Quarterly', semiannual: 'Twice a year', annual: 'Once a year', irregular: 'Irregular' };

export default function Security() {
  const { key = '' } = useParams();
  const [owners, setOwners] = useOwners();
  const q = useWsQuery<Detail>(['security', key], `portfolio/securities/${encodeURIComponent(key)}`, { query: { owners: owners.join(',') || undefined } });
  const five = useWsQuery<Chart>(['security-chart', key, '5y'], `portfolio/securities/${encodeURIComponent(key)}/chart`, { query: { range: '5y' }, retry: false, enabled: !!q.data?.instrument.quotable });
  const [params] = useSearchParams();
  const [tab, setTab] = useState(params.get('tab') ?? 'overview');
  return (
    <Query q={q}>
      {(d) => {
        const i = d.instrument;
        const name = i.name ?? five.data?.meta?.name ?? i.symbol;
        return (
          <div className="space-y-6">
            <PageHeader leading={<RecordMark type="instruments" id={i.id} name={name} />} eyebrow={[i.symbol, humanize(i.asset_class), i.sector].filter(Boolean).join(' · ')} title={name}
              description={<>{humanize(i.kind)}{five.data?.meta?.exchange ? ` on ${five.data.meta.exchange}` : ''}{i.issuer && i.issuer !== name ? ` · ${i.issuer}` : ''} · as of {date(d.as_of)}</>}
              scope={<ScopeControls owners={owners} onOwners={setOwners} assumed={d.scope?.assumed_accounts ?? 0} />} />
            <Headline d={d} chart={five.data ?? null} />
            {d.positions.length === 0 && <Notice>Not held {d.scope?.all === false ? 'by the selected owners' : 'in any visible account'} right now. History, lots and dividends below still show what was recorded.</Notice>}
            <Tabs value={tab} onChange={setTab} tabs={[{ id: 'overview', label: 'Overview' }, { id: 'lots', label: 'Tax lots', count: d.lots.open.length + d.lots.closed.length },
              { id: 'dividends', label: 'Dividends' }, ...(d.activity.length ? [{ id: 'activity', label: 'Activity', count: d.activity.length }] : [])]} />
            {tab === 'overview' && <Overview d={d} five={five.data ?? null} />}
            {tab === 'lots' && <Lots d={d} />}
            {tab === 'dividends' && <DividendsTab d={d} chart={five.data ?? null} loading={five.isLoading} />}
            {tab === 'activity' && <ActivityTab d={d} />}
            <p className="text-xs text-muted">{d.methodology}</p>
          </div>
        );
      }}
    </Query>
  );
}

function Headline({ d, chart }: { d: Detail; chart: Chart | null }) {
  const t = d.totals;
  const live = useLiveQuotes();
  const lq = live.data?.quotes[d.instrument.symbol.toUpperCase()];
  const value = Number(t.value);
  const day = lq ? lq.change * Number(t.quantity) : t.day_change || null;
  const gainPct = t.unrealized != null && t.cost_basis && Number(t.cost_basis) ? Number(t.unrealized) / Number(t.cost_basis) : null;
  const retPct = t.cost_basis && Number(t.cost_basis) ? t.total_return / Number(t.cost_basis) : null;
  const price = lq?.price ?? chart?.meta?.price ?? (t.price != null ? Number(t.price) : null);
  return (
    <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
      <Stat label="Value held" value={money(value)} hint={`${num(t.quantity, 4)} shares · ${t.weight != null ? `${pct(t.weight, 1)} of the portfolio` : ''}`} />
      <Stat label="Price" value={price != null ? money(price, { cents: true }) : '—'} tone="neutral"
        hint={lq ? <span className={tone(lq.change_pct)}>{signedPct(lq.change_pct, 2)} today · live</span> : t.price_as_of ? `As of ${date(t.price_as_of)}` : undefined} />
      <Stat label="Today" value={day != null ? signedMoney(day) : '—'} tone={day == null ? 'neutral' : day >= 0 ? 'positive' : 'negative'} hint={lq ? 'Delayed quote × shares held' : 'From the last sync'} />
      <Stat label="Unrealized gain" value={t.unrealized != null ? signedMoney(Number(t.unrealized)) : '—'} tone={t.unrealized == null ? 'neutral' : Number(t.unrealized) >= 0 ? 'positive' : 'negative'}
        hint={t.unrealized != null ? <>{signedPct(gainPct)} on {money(t.cost_basis, { compact: true })} cost{t.total_return ? <> · total return {signedMoney(t.total_return)} ({signedPct(retPct)}) with dividends</> : null}</> : 'No cost basis on file'} />
      <Stat label="Dividend income" value={t.dividend_forecast_1y ? `${money(t.dividend_forecast_1y, { compact: true })}/yr` : '—'}
        hint={t.dividend_forecast_1y ? `${t.dividend_yield != null ? `${pct(t.dividend_yield, 2)} yield` : ''}${t.yield_on_cost != null ? ` · ${pct(t.yield_on_cost, 2)} on cost` : ''}` : 'No dividends forecast'} />
    </div>
  );
}

/** Price and total return (dividends added back, not reinvested) from weekly closes. */
function returns(c: Chart | null) {
  if (!c?.times.length) return [];
  const last = c.closes[c.closes.length - 1]!, lastT = c.times[c.times.length - 1]!;
  const y = (n: number) => lastT - n * 365.25 * 86400000;
  const periods: [string, number, number][] = [['1 month', lastT - 30 * 86400000, 0], ['3 months', lastT - 91 * 86400000, 0], ['Year to date', Date.UTC(new Date(lastT).getUTCFullYear(), 0, 1), 0],
    ['1 year', y(1), 0], ['3 years', y(3), 3], ['5 years', y(5), 5]];
  return periods.map(([label, from, years]) => {
    const idx = c.times.findIndex((t) => t >= from);
    if (idx < 0 || (years && c.times[0]! > from + 14 * 86400000)) return { label, price: null, total: null, years };
    const start = c.closes[idx]!;
    const divs = c.dividends.filter((e) => new Date(e.date).getTime() > c.times[idx]!).reduce((s, e) => s + e.amount, 0);
    const ann = (r: number) => (years ? (1 + r) ** (1 / years) - 1 : r);
    return { label, price: ann(last / start - 1), total: ann((last + divs) / start - 1), years };
  });
}

function Overview({ d, five }: { d: Detail; five: Chart | null }) {
  const { path } = useWorkspace();
  const t = d.totals;
  const rets = useMemo(() => returns(five), [five]);
  const m = five?.meta;
  const lq = useLiveQuotes().data?.quotes[d.instrument.symbol.toUpperCase()];
  const prev = lq?.previous_close ?? null;
  const px = lq?.price ?? m?.price ?? (t.price != null ? Number(t.price) : null);
  const total = Number(t.value) || 1;
  const outlook = useOutlook(d.instrument.symbol, d.instrument.quotable);
  const o = outlook.data;
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
        <Card title="Price" className="min-w-0 xl:col-span-3">{d.instrument.quotable ? <PriceChart d={d} five={five} /> : <p className="text-sm text-muted">No market price history for {humanize(d.instrument.kind).toLowerCase()} holdings.</p>}</Card>
        <Card title="Key facts" className="xl:col-span-2">
          <KeyValue items={[
            ['Shares held', num(t.quantity, 4)], ['Average cost', t.average_cost != null ? money(t.average_cost, { cents: true }) : '—'],
            ['Cost basis', t.cost_basis != null ? <><Money value={t.cost_basis} />{t.cost_missing ? <span className="block text-xs text-muted">{t.cost_missing} account(s) without cost</span> : null}</> : '—'],
            ['Weight in portfolio', t.weight != null ? pct(t.weight, 2) : '—'],
            ['Previous close', prev != null ? money(prev, { cents: true }) : '—'],
            ['52-week range', m?.low_52w != null && m.high_52w != null ? <Range52 lo={m.low_52w} hi={m.high_52w} px={px} /> : '—'],
            ['Tax-advantaged', `${pct(Number(t.sheltered_value) / (Number(t.value) || 1), 0)} of the position`],
            ['Held in', `${t.accounts} account${t.accounts === 1 ? '' : 's'}`],
          ]} />
        </Card>
      </div>
      {o?.analysts && <AnalystCard a={o.analysts} closes={five?.closes ?? []} times={five?.times ?? []} price={px} />}
      {o && o.covered && !o.analysts && <Notice>No analyst price targets are published for {d.instrument.symbol}.</Notice>}
      {o?.dip && <DipChecklist d={o.dip} />}
      {rets.length > 0 && (
        <Card title="Returns" subtitle="Price return, and total return with dividends added back (not reinvested). 3- and 5-year figures are annualized." pad={false}>
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">Returns for {d.instrument.symbol}</caption>
              <thead><tr><th /> {rets.map((r) => <th key={r.label} className="text-right">{r.label}</th>)}</tr></thead>
              <tbody>
                <tr><th scope="row" className="text-left font-normal">Price</th>{rets.map((r) => <td key={r.label} className={`num text-right ${tone(r.price)}`}>{signedPct(r.price)}</td>)}</tr>
                <tr><th scope="row" className="text-left font-normal">With dividends</th>{rets.map((r) => <td key={r.label} className={`num text-right ${tone(r.total)}`}>{signedPct(r.total)}</td>)}</tr>
              </tbody>
            </table>
          </div>
        </Card>
      )}
      {d.history.length > 1 && <PositionHistory d={d} />}
      <Card title="By account" pad={false}>
        {d.positions.length === 0 ? <p className="p-5 text-sm text-muted">No current positions in this view.</p> : (
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">{d.instrument.symbol} by account</caption>
              <thead><tr><th>Account</th><th className="text-right">Shares</th><th className="text-right">Value</th><th className="text-right">Share of position</th><th className="text-right">Cost basis</th>
                <th className="text-right">Gain / loss</th><th className="text-right">Income / yr</th><th className="text-right">Dividends, 12 mo</th></tr></thead>
              <tbody>{d.positions.map((p) => {
                const g = p.unrealized != null ? Number(p.unrealized) : null;
                return (
                  <tr key={p.account_id}>
                    <td><Link className="link" to={path(`accounts/${p.account_id}`)}>{p.account}</Link><span className="block text-xs text-muted">{p.sheltered ? 'Tax-advantaged' : 'Taxable'}{Number(p.share) < 1 ? ` · ${pct(p.share, 0)} owned` : ''}</span></td>
                    <td className="num text-right">{num(p.quantity, 4)}</td>
                    <td className="text-right"><Money value={p.value} /></td>
                    <td className="num text-right text-muted">{pct(Number(p.value) / total, 1)}</td>
                    <td className="text-right"><Money value={p.cost_basis} /></td>
                    <td className={`text-right ${tone(g)}`}><Money value={p.unrealized} sign />{g != null && p.cost_basis && Number(p.cost_basis) ? <span className="block text-xs">{signedPct(g / Number(p.cost_basis))}</span> : null}</td>
                    <td className="text-right">{p.metrics?.dividend_forecast_1y && Number(p.metrics.dividend_forecast_1y) ? <Money value={p.metrics.dividend_forecast_1y} /> : '—'}</td>
                    <td className="text-right">{p.dividends_12m != null ? <Money value={p.dividends_12m} cents /> : '—'}</td>
                  </tr>
                );
              })}</tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  );
}

type HistRange = '1m' | '3m' | '6m' | 'ytd' | '1y' | 'all';
const HIST_RANGES: [HistRange, string][] = [['1m', '1M'], ['3m', '3M'], ['6m', '6M'], ['ytd', 'YTD'], ['1y', '1Y'], ['all', 'All']];

function PositionHistory({ d }: { d: Detail }) {
  const [range, setRange] = useState<HistRange>('1y');
  const since = (() => {
    const t = new Date();
    if (range === 'all') return '';
    if (range === 'ytd') return `${t.getFullYear()}-01-01`;
    t.setMonth(t.getMonth() - { '1m': 1, '3m': 3, '6m': 6, '1y': 12 }[range]);
    return t.toISOString().slice(0, 10);
  })();
  const pts = d.history.filter((h) => h.date >= since);
  const first = pts[0], last = pts[pts.length - 1];
  const change = first && last && first !== last ? last.value - first.value : null;
  return (
    <Card title="Your position over time" subtitle="Value and cost of the shares held, from each sync. Changes include buys and sells, so they aren't a return.">
      <div className="mb-2 flex flex-wrap items-center gap-3 text-xs">
        <Segmented value={range} onChange={setRange} options={HIST_RANGES} label="Range" />
        {change != null && <span className={`ml-auto ${tone(change)}`}>{signedMoney(change)}{first!.value ? ` (${signedPct(change / first!.value)})` : ''} since {date(first!.date)}
          {Math.abs(last!.quantity - first!.quantity) > 1e-6 ? ` · shares ${num(first!.quantity, 4)} → ${num(last!.quantity, 4)}` : ''}</span>}
      </div>
      {pts.length < 2 ? <p className="py-10 text-center text-sm text-muted">Not enough syncs in this range{d.history[0] ? `; history starts ${date(d.history[0].date)}` : ''}.</p> : (
        <TrendChart title={`${d.instrument.symbol} position value`} summary={`${money(last!.value)} now`} times={pts.map((h) => new Date(`${h.date}T12:00:00Z`).getTime())}
          lines={[{ label: 'Value', values: pts.map((h) => h.value) }, { label: 'Cost basis', values: pts.map((h) => h.cost_basis || null), dashed: true }]} height={220}
          baseline={{ value: first!.value, label: `Start ${money(first!.value, { compact: true })}` }} />
      )}
    </Card>
  );
}

function Range52({ lo, hi, px }: { lo: number; hi: number; px: number | null }) {
  const at = px != null && hi > lo ? Math.min(1, Math.max(0, (px - lo) / (hi - lo))) : null;
  return (
    <span className="block">
      <span className="num text-xs">{money(lo, { cents: true })} – {money(hi, { cents: true })}</span>
      {at != null && <span className="relative mt-1 block h-1.5 rounded-full bg-sunken" aria-label={`Now ${pct(at, 0)} of the way from the low to the high`}>
        <span className="absolute -top-0.5 h-2.5 w-1 rounded bg-pine" style={{ left: `calc(${at * 100}% - 2px)` }} /></span>}
    </span>
  );
}

function PriceChart({ d, five }: { d: Detail; five: Chart | null }) {
  const [range, setRange] = useState<Range>('1y');
  const q = useWsQuery<Chart>(['security-chart', d.instrument.symbol, range], `portfolio/securities/${encodeURIComponent(d.instrument.symbol)}/chart`, { query: { range }, retry: false, enabled: range !== '5y' });
  const c = range === '5y' ? five : q.data ?? null;
  const avg = d.totals.average_cost != null ? Number(d.totals.average_cost) : null;
  if (!c && (q.isLoading || !five)) return <p className="py-10 text-center text-sm text-muted">Loading prices…</p>;
  const first = c?.closes[0], last = c?.closes[c.closes.length - 1];
  return (
    <div>
      <div className="mb-2 flex flex-wrap items-center gap-3 text-xs">
        <Segmented value={range} onChange={setRange} options={RANGES} label="Range" />
        {first != null && last != null && <span className={`ml-auto ${tone(last - first)}`}>{signedPct(last / first - 1)} over the period</span>}
      </div>
      {!c?.enabled ? <p className="py-10 text-center text-sm text-muted">Market data is turned off.</p> : !c.times.length ? <p className="py-10 text-center text-sm text-muted">No price history available right now.</p> : (
        <TrendChart title={`${d.instrument.symbol} price`} summary={`${money(last ?? 0, { cents: true })} last`} legend={avg != null} times={c.times}
          lines={[{ label: 'Price', values: c.closes }, ...(avg != null ? [{ label: 'Your average cost', values: c.times.map(() => avg), dashed: true }] : [])]}
          baseline={first != null ? { value: first, label: `Start ${money(first, { cents: true })}` } : null} />
      )}
      {c?.source && <p className="mt-2 text-xs text-muted">{c.source}. {range === '5y' ? 'Weekly' : range === 'max' ? 'Monthly' : 'Daily'} closes.</p>}
    </div>
  );
}

function Lots({ d }: { d: Detail }) {
  const { path } = useWorkspace();
  const L = d.lots;
  if (!L.open.length && !L.closed.length) {
    return <Card><Empty title="No tax lots recorded">Lots are created by equity vesting and exercise events and by imports that include purchase history. Cost basis above comes from the account's holdings.</Empty></Card>;
  }
  const today = new Date().toISOString().slice(0, 10);
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Open lots" value={String(L.open.length)} hint={`${num(L.open.reduce((s, l) => s + l.remaining, 0), 4)} shares`} />
        <Stat label="Short-term gain" value={signedMoney(L.short_term_gain)} tone={L.short_term_gain >= 0 ? 'positive' : 'negative'} hint="Held one year or less; taxed as ordinary income" />
        <Stat label="Long-term gain" value={signedMoney(L.long_term_gain)} tone={L.long_term_gain >= 0 ? 'positive' : 'negative'} hint="Held more than a year; capital-gain rates" />
        <Stat label="Turning long-term soon" value={String(L.open.filter((l) => l.term === 'short' && l.long_term_on <= new Date(Date.now() + 90 * 86400000).toISOString().slice(0, 10)).length)} hint="Within 90 days" />
      </div>
      <Card title="Open lots" pad={false}>
        <div className="table-wrap">
          <table className="data-table">
            <caption className="sr-only">Open tax lots</caption>
            <thead><tr><th>Acquired</th><th>Account</th><th>Term</th><th className="text-right">Shares</th><th className="text-right">Cost / share</th><th className="text-right">Cost basis</th><th className="text-right">Value</th><th className="text-right">Gain / loss</th></tr></thead>
            <tbody>{L.open.map((l) => (
              <tr key={l.id}>
                <td className="num">{date(l.acquired_on)}{l.origin && l.origin !== 'purchase' ? <span className="block text-xs text-muted">{humanize(l.origin)}</span> : null}</td>
                <td><Link className="hover:underline" to={path(`accounts/${l.account_id}`)}>{l.account}</Link></td>
                <td>{l.term === 'long' ? <span className="badge bg-positive/10 text-positive">Long-term</span>
                  : <><span className="badge bg-gold-tint text-warning">Short-term</span><span className="block text-xs text-muted">Long-term {l.long_term_on <= today ? 'now' : `on ${date(l.long_term_on)}`}</span></>}</td>
                <td className="num text-right">{num(l.remaining, 4)}{l.remaining !== l.quantity ? <span className="block text-xs text-muted">of {num(l.quantity, 4)}</span> : null}</td>
                <td className="text-right"><Money value={l.cost_per_share} cents /></td>
                <td className="text-right"><Money value={l.cost_basis} /></td>
                <td className="text-right"><Money value={l.value} /></td>
                <td className={`text-right ${tone(l.gain)}`}><Money value={l.gain} sign />{l.gain != null && l.cost_basis ? <span className="block text-xs">{signedPct(l.gain / l.cost_basis)}</span> : null}</td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      </Card>
      {L.closed.length > 0 && (
        <Card title="Closed lots" pad={false}>
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">Closed tax lots</caption>
              <thead><tr><th>Acquired</th><th>Closed</th><th>Account</th><th className="text-right">Shares</th><th className="text-right">Cost / share</th><th className="text-right">Wash sale disallowed</th></tr></thead>
              <tbody>{L.closed.map((l) => (
                <tr key={l.id}><td className="num">{date(l.acquired_on)}</td><td className="num">{l.closed_on ? date(l.closed_on) : '—'}</td><td>{l.account}</td>
                  <td className="num text-right">{num(l.quantity, 4)}</td><td className="text-right"><Money value={l.cost_per_share} cents /></td><td className="text-right">{l.wash_sale_disallowed ? <Money value={l.wash_sale_disallowed} /> : '—'}</td></tr>
              ))}</tbody>
            </table>
          </div>
        </Card>
      )}
    </div>
  );
}

function DividendsTab({ d, chart, loading }: { d: Detail; chart: Chart | null; loading: boolean }) {
  const { path } = useWorkspace();
  const t = d.totals;
  const s = chart?.stats ?? null;
  const ev = chart?.dividends ?? [];
  const years = useMemo(() => {
    const by: Record<string, number> = {};
    for (const e of ev) by[e.date.slice(0, 4)] = (by[e.date.slice(0, 4)] ?? 0) + e.amount;
    return Object.entries(by).sort(([a], [b]) => a.localeCompare(b)).map(([y, v]) => ({ label: y, value: v }));
  }, [ev]);
  const qty = Number(t.quantity);
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
        <Stat label="Annual income" value={t.dividend_forecast_1y ? money(t.dividend_forecast_1y) : '—'} hint={t.dividend_forecast_1y ? `${money(t.dividend_forecast_1y / 12)} a month on average` : 'No forecast from the tracker'} />
        <Stat label="Yield" value={t.dividend_yield != null ? pct(t.dividend_yield, 2) : '—'} hint={t.yield_on_cost != null ? `${pct(t.yield_on_cost, 2)} on your cost` : undefined} />
        <Stat label="Received, 12 months" value={money(t.dividends_12m)} hint={t.dividends_received ? `${money(t.dividends_received, { compact: true })} all time` : undefined} />
        <Stat label="Paid" value={s?.frequency ? FREQ[s.frequency] ?? humanize(s.frequency) : '—'} hint={s?.last_ex_date ? `Last ${money(s.last_amount, { cents: true })}/share, ex ${date(s.last_ex_date)}` : undefined} />
        <Stat label="Dividend growth" value={s?.growth_1y != null ? signedPct(s.growth_1y) : '—'} tone={s?.growth_1y == null ? 'neutral' : s.growth_1y >= 0 ? 'positive' : 'negative'}
          hint={[s?.cagr_5y != null ? `${signedPct(s.cagr_5y)} a year over 5 years` : null, s?.streak ? `${s.streak}-year raise streak` : null].filter(Boolean).join(' · ') || 'Per share, last 12 months vs the 12 before'} />
      </div>
      {loading ? <p className="text-sm text-muted">Loading dividend history…</p> : !ev.length ? (
        <Card><Empty title="No per-share dividend history">{d.instrument.quotable ? 'This security has no dividends in the market data, or market data is turned off.' : 'Not available for this kind of holding.'}</Empty></Card>
      ) : (
        <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
          <Card title="Dividends per share by year" className="xl:col-span-3">
            <ChartFrame title="Dividends per share by year" chart={<BarChart items={years} format={(v) => money(v, { cents: true })} />}
              table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Per share</th><th className="text-right">At today's shares</th></tr></thead>
                <tbody>{years.map((y) => <tr key={y.label}><td className="num">{y.label}</td><td className="text-right"><Money value={y.value} cents /></td><td className="text-right"><Money value={y.value * qty} /></td></tr>)}</tbody></table>} />
            <p className="mt-2 text-xs text-muted">The current year is partial. Delayed, unofficial Yahoo Finance data.</p>
          </Card>
          <Card title="Payments" className="xl:col-span-2" pad={false}
            subtitle={s?.next.length ? `Next ex-date estimated ${date(s.next[0]!)} · about ${money(s.last_amount * qty)} at today's shares` : undefined}>
            <div className="table-wrap max-h-96 overflow-y-auto">
              <table className="data-table">
                <caption className="sr-only">Dividend payments per share</caption>
                <thead><tr><th>Ex-date</th><th className="text-right">Per share</th><th className="text-right">At today's shares</th></tr></thead>
                <tbody>
                  {(s?.next ?? []).slice(0, 2).map((n) => <tr key={n} className="text-muted"><td className="num">{date(n)} <span className="text-xs">est.</span></td><td className="text-right"><Money value={s!.last_amount} cents /></td><td className="text-right"><Money value={s!.last_amount * qty} /></td></tr>)}
                  {[...ev].reverse().slice(0, 40).map((e) => <tr key={e.date}><td className="num">{date(e.date)}</td><td className="text-right"><Money value={e.amount} cents /></td><td className="text-right"><Money value={e.amount * qty} /></td></tr>)}
                </tbody>
              </table>
            </div>
          </Card>
        </div>
      )}
      <p className="text-xs"><Link className="link" to={path('portfolio?tab=income')}>All dividends →</Link></p>
    </div>
  );
}

function ActivityTab({ d }: { d: Detail }) {
  const { path } = useWorkspace();
  return (
    <Card title="Activity" subtitle="Buys, sells, reinvestments and dividends recorded against this security." pad={false}>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">Activity</caption>
          <thead><tr><th>Date</th><th>Account</th><th>Type</th><th>Description</th><th className="text-right">Shares</th><th className="text-right">Price</th><th className="text-right">Amount</th></tr></thead>
          <tbody>{d.activity.map((a) => (
            <tr key={a.id}><td className="num">{date(a.posted_on)}</td><td><Link className="hover:underline" to={path(`accounts/${a.account_id}`)}>{a.account}</Link></td><td>{humanize(a.kind)}</td>
              <td className="max-w-72 truncate" title={a.description ?? ''}>{a.description ?? '—'}</td><td className="num text-right">{a.quantity != null ? num(a.quantity, 4) : '—'}</td>
              <td className="text-right">{a.price != null ? <Money value={a.price} cents /> : '—'}</td><td className="text-right"><Money value={a.amount} cents /></td></tr>
          ))}</tbody>
        </table>
      </div>
    </Card>
  );
}

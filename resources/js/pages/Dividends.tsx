import { useMemo, useState } from 'react';
import { Link, Navigate, useSearchParams } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Empty, Money, Notice, Query, StatPanel } from '../components/ui';
import { ChartFrame, Donut, StackedBarChart, color } from '../components/charts';
import { Segmented } from '../components/trendChart';
import { SecurityLink, signedPct, tone } from '../components/investments';
import { date, humanize, money, pct } from '../lib/format';

interface Month { month: string; taxable: string; sheltered: string }
interface Holding { symbol: string | null; instrument_id: string; name: string | null; sector: string | null; asset_class: string; value: number; quantity: number; cost_basis: number | null;
  forecast_1y: number; received_12m: number; received_all_time: number; yield: number | null; yield_on_cost: number | null; share_of_income: number | null; taxable_share: number | null; accounts: number;
  forecast_taxable: number; forecast_sheltered: number; value_sheltered: number; received_12m_sheltered: number;
  frequency: string | null; per_year: number | null; last_ex_date: string | null; last_amount: number; ttm_per_share: number | null; growth_1y: number | null; cagr_5y: number | null; streak: number | null }
interface Upcoming { symbol: string | null; instrument_id: string; name: string | null; ex_date: string; per_share: number; amount: number; taxable_share: number | null }
interface Data {
  as_of: string; scope: { all: boolean; assumed_accounts: number } | null; quotes_enabled: boolean;
  summary: { forward_12m: number; forward_taxable: number; forward_sheltered: number; trailing_12m: number; trailing_taxable: number; trailing_sheltered: number; ytd: number; last_year_same_period: number;
    received_all_time: number | null; yield: number | null; yield_on_cost: number | null; monthly_average: number; payers: number; holdings: number; growth_1y: number | null };
  monthly: Month[]; forecast: Month[]; annual: { year: number; received: number; forecast: number; received_sheltered: number; forecast_sheltered: number }[]; holdings: Holding[];
  sectors: { key: string; forecast_1y: number }[]; asset_classes: { key: string; forecast_1y: number }[];
  tax_buckets: { key: string; sheltered: boolean; value: number; forecast_1y: number; received_12m: number; accounts: number }[];
  accounts: { account_id: string; name: string; sheltered: boolean; tax_bucket: string; market_value: string | null; dividend_forecast_1y: string | null; dividends_received: string | null; dividend_yield: string | null }[];
  upcoming: Upcoming[]; methodology: string;
}

const BUCKET: Record<string, [string, string]> = {
  taxable: ['Taxable', 'Taxed in the year paid: qualified dividends at capital-gain rates, the rest as ordinary income.'],
  pretax: ['Tax-deferred (IRA, 401(k))', 'Not taxed now; withdrawals are taxed as ordinary income.'],
  roth: ['Roth', 'Tax-free, including qualified withdrawals.'],
  hsa: ['HSA', 'Tax-free when spent on qualified medical costs.'],
  education: ['529 / education', 'Tax-free when spent on qualified education.'],
  tax_exempt: ['Tax-exempt', 'Not taxed.'],
};
const bucketLabel = (k: string) => BUCKET[k]?.[0] ?? humanize(k);
type Side = 'all' | 'taxable' | 'sheltered';

/** A holding's figures for one tax side (taxable or tax-advantaged accounts). */
function sideOf(h: Holding, side: Side) {
  if (side === 'all') return { value: h.value, forecast: h.forecast_1y, received: h.received_12m };
  const s = side === 'sheltered';
  return { value: s ? h.value_sheltered : h.value - h.value_sheltered, forecast: s ? h.forecast_sheltered : h.forecast_taxable,
    received: s ? h.received_12m_sheltered : h.received_12m - h.received_12m_sheltered };
}

function TaxBadge({ share }: { share: number | null }) {
  if (share == null) return <span className="text-muted">—</span>;
  if (share >= 0.999) return <span className="badge bg-gold-tint text-warning">Taxable</span>;
  if (share <= 0.001) return <span className="badge bg-positive/10 text-positive">Tax-advantaged</span>;
  return <span className="badge bg-sunken text-ink-soft" title={`${pct(share, 0)} of the income is in taxable accounts`}>Mixed · {pct(share, 0)} taxable</span>;
}

const FREQ: Record<string, string> = { monthly: 'Monthly', quarterly: 'Quarterly', semiannual: 'Semiannual', annual: 'Annual', irregular: 'Irregular' };
const MONTH = (m: string) => new Date(`${m}-15`).toLocaleString('en-US', { month: 'short', year: '2-digit' });

/** The old standalone page now lives in Investments › Income. */
export default function Dividends() {
  const { path } = useWorkspace();
  const [params] = useSearchParams();
  const owners = params.get('owners');
  return <Navigate replace to={`${path('portfolio')}?tab=income${owners ? `&owners=${owners}` : ''}`} />;
}

/** Investments › Income: everything about dividend income for the owners in view. */
export function DividendsPanel({ owners }: { owners: string[] }) {
  const q = useWsQuery<Data>(['portfolio-dividends', owners.join(',')], 'portfolio/dividends', { query: { owners: owners.join(',') || undefined } });
  return (
    <div className="space-y-6">
      <Query q={q}>{(d) => (d.summary.payers === 0 && !d.monthly.length
        ? <Card><Empty title="No dividend income yet">Dividends appear after the portfolio tracker (Snowball) syncs holdings that pay them.</Empty></Card>
        : <Body d={d} />)}</Query>
    </div>
  );
}

function Body({ d }: { d: Data }) {
  const { path } = useWorkspace();
  const s = d.summary;
  const ytdChange = s.last_year_same_period ? s.ytd / s.last_year_same_period - 1 : null;
  return (
    <>
      <StatPanel items={[
        { label: 'Next 12 months', value: money(s.forward_12m), hint: `${money(s.monthly_average)} a month · ${s.forward_12m ? pct(s.forward_taxable / s.forward_12m, 0) : '—'} taxable` },
        { label: 'Last 12 months', value: money(s.trailing_12m, { compact: true }), hint: `${money(s.trailing_taxable, { compact: true })} taxable · ${money(s.trailing_sheltered, { compact: true })} tax-advantaged${s.received_all_time != null ? ` · ${money(s.received_all_time, { compact: true })} all time` : ''}` },
        { label: 'Yield', value: s.yield != null ? pct(s.yield, 2) : '—', hint: s.yield_on_cost != null ? `${pct(s.yield_on_cost, 2)} on cost` : 'Forward income ÷ invested value' },
        { label: 'This year so far', value: money(s.ytd, { compact: true }), hint: ytdChange != null ? <span className={tone(ytdChange)}>{signedPct(ytdChange)} vs the same months last year</span> : undefined },
        { label: 'Dividend growth', value: s.growth_1y != null ? signedPct(s.growth_1y) : '—', tone: s.growth_1y == null ? 'neutral' : s.growth_1y >= 0 ? 'positive' : 'negative',
          hint: `Per share, income-weighted · ${s.payers} of ${s.holdings} holdings pay` },
      ]} />
      {!d.quotes_enabled && <Notice>Market data is off, so payment schedules, growth and upcoming ex-dates aren't shown.</Notice>}
      <IncomeChart d={d} />
      <TaxTreatment d={d} />
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
        <UpcomingCard d={d} />
        <Breakdown d={d} />
      </div>
      <HoldingsTable d={d} />
      {d.accounts.length > 0 && (
        <Card title="By account" pad={false}>
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">Dividend income by account</caption>
              <thead><tr><th>Account</th><th>Tax treatment</th><th className="text-right">Value</th><th className="text-right">Yield</th><th className="text-right">Income / yr</th><th className="text-right">Received, all time</th></tr></thead>
              {([['Taxable accounts', false], ['Tax-advantaged accounts', true]] as const).map(([label, sheltered]) => {
                const rows = d.accounts.filter((a) => (a.tax_bucket !== 'taxable') === sheltered).sort((a, b) => Number(b.dividend_forecast_1y) - Number(a.dividend_forecast_1y));
                if (!rows.length) return null;
                const tot = (k: 'market_value' | 'dividend_forecast_1y' | 'dividends_received') => rows.reduce((s, a) => s + Number(a[k] ?? 0), 0);
                return (
                  <tbody key={label}>
                    <tr className="bg-sunken/50"><th colSpan={2} scope="colgroup" className="text-left text-xs font-semibold uppercase tracking-wide">{label}</th>
                      <td className="text-right text-xs font-semibold"><Money value={tot('market_value')} /></td><td />
                      <td className="text-right text-xs font-semibold"><Money value={tot('dividend_forecast_1y')} /></td><td className="text-right text-xs font-semibold"><Money value={tot('dividends_received')} /></td></tr>
                    {rows.map((a) => (
                      <tr key={a.account_id}>
                        <td><Link className="link" to={path(`accounts/${a.account_id}`)}>{a.name}</Link></td>
                        <td className="text-sm text-muted">{bucketLabel(a.tax_bucket)}</td>
                        <td className="text-right"><Money value={a.market_value} /></td><td className="num text-right">{a.dividend_yield != null ? pct(a.dividend_yield, 2) : '—'}</td>
                        <td className="text-right"><Money value={a.dividend_forecast_1y} /></td><td className="text-right"><Money value={a.dividends_received} /></td>
                      </tr>
                    ))}
                  </tbody>
                );
              })}
            </table>
          </div>
        </Card>
      )}
      <p className="text-xs text-muted">{d.methodology} Taxable dividends also feed <Link className="link" to={path('tax/income')}>Tax › Dividends &amp; income</Link>.</p>
    </>
  );
}

function IncomeChart({ d }: { d: Data }) {
  const [view, setView] = useState<'month' | 'year'>('month');
  const hist = d.monthly.slice(-24);
  const months = [...hist.map((m) => ({ ...m, f: false })), ...d.forecast.filter((m) => !hist.some((h) => h.month === m.month)).map((m) => ({ ...m, f: true }))];
  return (
    <Card title="Income over time" subtitle={view === 'month' ? 'Paid by month and forecast for the next 12; taxable vs. tax-advantaged accounts.' : 'Received and forecast by calendar year; taxable vs. tax-advantaged accounts.'}
      actions={<Segmented value={view} onChange={setView} options={[['month', 'Monthly'], ['year', 'Yearly']]} label="Group by" />}>
      {view === 'month' ? (
        <ChartFrame title="Dividends by month"
          chart={<StackedBarChart labels={months.map((m) => MONTH(m.month))} series={[
            { label: 'Taxable', values: months.map((m) => (m.f ? 0 : Number(m.taxable))), color: color(1) },
            { label: 'Tax-advantaged', values: months.map((m) => (m.f ? 0 : Number(m.sheltered))), color: color(0) },
            { label: 'Taxable (forecast)', values: months.map((m) => (m.f ? Number(m.taxable) : 0)), color: color(1), dashed: true },
            { label: 'Tax-advantaged (forecast)', values: months.map((m) => (m.f ? Number(m.sheltered) : 0)), color: color(0), dashed: true }]} />}
          table={<table className="data-table"><thead><tr><th>Month</th><th className="text-right">Taxable</th><th className="text-right">Tax-advantaged</th><th className="text-right">Total</th><th /></tr></thead>
            <tbody>{months.map((m) => <tr key={m.month}><td className="num">{MONTH(m.month)}</td><td className="text-right"><Money value={m.taxable} cents /></td><td className="text-right"><Money value={m.sheltered} cents /></td>
              <td className="text-right"><Money value={Number(m.taxable) + Number(m.sheltered)} cents /></td><td className="text-xs text-muted">{m.f ? 'forecast' : ''}</td></tr>)}</tbody></table>} />
      ) : (
        <ChartFrame title="Dividends by year"
          chart={<StackedBarChart labels={d.annual.map((y) => y.year)} series={[{ label: 'Received, taxable', values: d.annual.map((y) => y.received - y.received_sheltered), color: color(1) },
            { label: 'Received, tax-advantaged', values: d.annual.map((y) => y.received_sheltered), color: color(0) },
            { label: 'Forecast, taxable', values: d.annual.map((y) => y.forecast - y.forecast_sheltered), color: color(1), dashed: true },
            { label: 'Forecast, tax-advantaged', values: d.annual.map((y) => y.forecast_sheltered), color: color(0), dashed: true }]} />}
          table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Received</th><th className="text-right">of which tax-advantaged</th><th className="text-right">Forecast</th><th className="text-right">Total</th></tr></thead>
            <tbody>{d.annual.map((y) => <tr key={y.year}><td className="num">{y.year}</td><td className="text-right"><Money value={y.received} /></td><td className="text-right"><Money value={y.received_sheltered} /></td><td className="text-right"><Money value={y.forecast} /></td><td className="text-right"><Money value={y.received + y.forecast} /></td></tr>)}</tbody></table>} />
      )}
      <div className="mt-2 flex flex-wrap gap-4 text-xs text-muted">
        <span><span aria-hidden className="mr-1 inline-block h-2.5 w-2.5 rounded-sm align-middle" style={{ background: color(1) }} />Taxable</span>
        <span><span aria-hidden className="mr-1 inline-block h-2.5 w-2.5 rounded-sm align-middle" style={{ background: color(0) }} />Tax-advantaged</span>
        <span>Lighter bars are forecast</span>
      </div>
    </Card>
  );
}

/** How much income lands in taxable vs. tax-advantaged accounts, by account type, with what that means for tax. */
function TaxTreatment({ d }: { d: Data }) {
  const { path } = useWorkspace();
  const s = d.summary;
  const fwdBuckets = d.tax_buckets.reduce((t, b) => t + b.forecast_1y, 0) || 1;
  const bar = (label: string, taxable: number, sheltered: number) => {
    const total = taxable + sheltered || 1;
    return (
      <div>
        <div className="flex justify-between text-sm"><span className="font-medium">{label}</span><span className="num">{money(taxable + sheltered)}</span></div>
        <div className="mt-1 flex h-3 overflow-hidden rounded-full bg-sunken" role="img" aria-label={`${label}: ${money(taxable)} taxable, ${money(sheltered)} tax-advantaged`}>
          <span style={{ width: `${(taxable / total) * 100}%`, background: color(1) }} /><span style={{ width: `${(sheltered / total) * 100}%`, background: color(0) }} />
        </div>
        <div className="mt-1 flex justify-between text-xs text-muted"><span>{money(taxable)} taxable · {pct(taxable / total, 0)}</span><span>{money(sheltered)} tax-advantaged · {pct(sheltered / total, 0)}</span></div>
      </div>
    );
  };
  return (
    <Card title="Taxable vs. tax-advantaged" subtitle="Where the income lands decides when it's taxed. Only the taxable share counts toward this year's tax.">
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
        <div className="space-y-5 lg:col-span-2">
          {bar('Next 12 months', s.forward_taxable, s.forward_sheltered)}
          {bar('Last 12 months', s.trailing_taxable, s.trailing_sheltered)}
          <p className="text-xs text-muted">Taxable dividends flow to <Link className="link" to={path('tax/income')}>Tax › Dividends &amp; income</Link>, where the qualified share and 1099-DIVs set the tax.</p>
        </div>
        <div className="table-wrap lg:col-span-3">
          <table className="data-table">
            <caption className="sr-only">Dividend income by account type</caption>
            <thead><tr><th>Account type</th><th className="text-right">Accounts</th><th className="text-right">Value</th><th className="text-right">Income / yr</th><th className="text-right">Received, 12 mo</th></tr></thead>
            <tbody>{d.tax_buckets.map((b) => (
              <tr key={b.key}>
                <td><span className="inline-flex items-center gap-2"><span aria-hidden className="inline-block h-2.5 w-2.5 rounded-sm" style={{ background: color(b.sheltered ? 0 : 1) }} /><span className="font-medium">{bucketLabel(b.key)}</span></span>
                  <span className="block min-w-56 text-xs text-muted">{BUCKET[b.key]?.[1]}</span></td>
                <td className="num text-right">{b.accounts}</td>
                <td className="text-right"><Money value={b.value} /></td>
                <td className="text-right"><Money value={b.forecast_1y} /><span className="block text-xs text-muted">{pct(b.forecast_1y / fwdBuckets, 0)}</span></td>
                <td className="text-right"><Money value={b.received_12m} /></td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      </div>
    </Card>
  );
}

function UpcomingCard({ d }: { d: Data }) {
  const soon = d.upcoming.filter((u) => u.ex_date <= new Date(Date.now() + 92 * 86400000).toISOString().slice(0, 10));
  const groups = soon.reduce<Record<string, Upcoming[]>>((m, u) => ({ ...m, [u.ex_date.slice(0, 7)]: [...(m[u.ex_date.slice(0, 7)] ?? []), u] }), {});
  return (
    <Card title="Upcoming payments" className="xl:col-span-2" pad={false}
      subtitle={soon.length ? `About ${money(soon.reduce((s, u) => s + u.amount, 0))} over the next 3 months · estimated` : 'Estimated from each holding\'s payment history'}>
      {!soon.length ? <p className="px-5 py-4 text-sm text-muted">{d.quotes_enabled ? 'No ex-dates expected in the next 3 months.' : 'Needs market data.'}</p> : (
        <div className="max-h-[28rem] overflow-y-auto">
          {Object.entries(groups).map(([m, us]) => (
            <section key={m}>
              <h3 className="sticky top-0 flex justify-between bg-sunken px-5 py-1.5 text-xs font-semibold uppercase tracking-wide text-muted">
                <span>{new Date(`${m}-15`).toLocaleString('en-US', { month: 'long', year: 'numeric' })}</span><span className="num">{money(us.reduce((s, u) => s + u.amount, 0))}</span></h3>
              <ul className="divide-y divide-line text-sm">{us.map((u) => (
                <li key={`${u.symbol}${u.ex_date}`} className="flex items-center justify-between gap-3 px-5 py-2">
                  <span className="min-w-0"><SecurityLink symbol={u.symbol} id={u.instrument_id} /><span className="block truncate text-xs text-muted">Ex {date(u.ex_date)} · {money(u.per_share, { cents: true })}/share</span></span>
                  <span className="num shrink-0 text-right"><Money value={u.amount} />{u.taxable_share != null && u.taxable_share < 0.999 && <span className="block text-xs text-positive">{u.taxable_share <= 0.001 ? 'tax-advantaged' : `${pct(1 - u.taxable_share, 0)} tax-advantaged`}</span>}</span>
                </li>
              ))}</ul>
            </section>
          ))}
        </div>
      )}
    </Card>
  );
}

const DIMS: [string, string][] = [['sector', 'Sector'], ['asset_class', 'Asset class'], ['holding', 'Holding'], ['tax', 'Account type']];

function Breakdown({ d }: { d: Data }) {
  const [dim, setDim] = useState('sector');
  const items = dim === 'holding'
    ? d.holdings.map((h) => ({ key: h.symbol ?? h.name ?? '?', value: h.forecast_1y }))
    : dim === 'tax' ? d.tax_buckets.map((b) => ({ key: bucketLabel(b.key), value: b.forecast_1y })).sort((a, b) => b.value - a.value)
    : (dim === 'sector' ? d.sectors : d.asset_classes).map((x) => ({ key: humanize(x.key), value: x.forecast_1y }));
  const total = items.reduce((s, x) => s + x.value, 0) || 1;
  const top = items.filter((x) => x.value > 0).slice(0, 8);
  const rest = items.slice(8).reduce((s, x) => s + x.value, 0);
  return (
    <Card title="Where the income comes from" subtitle="Forward 12-month dividend income" className="xl:col-span-3" actions={<Segmented value={dim} onChange={setDim} options={DIMS} label="Group by" />}>
      <ChartFrame title={`By ${DIMS.find(([k]) => k === dim)![1].toLowerCase()}`}
        chart={(
          <div className="flex flex-col items-center gap-6 sm:flex-row sm:items-center">
            <div className="shrink-0"><Donut items={[...top, ...(rest > 0 ? [{ key: 'Other', value: rest }] : [])].map((x) => ({ label: x.key, value: x.value }))} size={170} mode="amount" legend={false} /></div>
            <ul className="w-full min-w-0 flex-1 space-y-2.5 text-sm">{[...top, ...(rest > 0 ? [{ key: 'Other', value: rest }] : [])].map((x, i) => (
              <li key={x.key}>
                <div className="flex items-baseline justify-between gap-3">
                  <span className="flex min-w-0 items-center gap-2"><span aria-hidden className="inline-block h-2.5 w-2.5 shrink-0 rounded-sm" style={{ background: color(i) }} /><span className="truncate">{x.key}</span></span>
                  <span className="num shrink-0">{money(x.value)} <span className="inline-block w-9 text-right text-xs text-muted">{pct(x.value / total, 0)}</span></span>
                </div>
                <div className="mt-1 h-1.5 rounded-full bg-sunken"><div className="h-1.5 rounded-full" style={{ width: `${(x.value / total) * 100}%`, background: color(i) }} /></div>
              </li>
            ))}</ul>
          </div>
        )}
        table={<table className="data-table"><tbody>{items.map((x) => <tr key={x.key}><td>{x.key}</td><td className="text-right"><Money value={x.value} /></td><td className="num text-right">{pct(x.value / total, 1)}</td></tr>)}</tbody></table>} />
    </Card>
  );
}

type Sort = 'forecast_1y' | 'yield' | 'yield_on_cost' | 'received_12m' | 'growth_1y' | 'cagr_5y' | 'streak' | 'value';

function HoldingsTable({ d }: { d: Data }) {
  const [sort, setSort] = useState<Sort>('forecast_1y');
  const [search, setSearch] = useState('');
  const [side, setSide] = useState<Side>('all');
  const rows = useMemo(() => d.holdings.filter((h) => (!search || `${h.symbol} ${h.name} ${h.sector}`.toLowerCase().includes(search.toLowerCase()))
      && (side === 'all' || sideOf(h, side).value > 0.5 || sideOf(h, side).received > 0))
    .sort((a, b) => {
      const pick = (h: Holding) => (sort === 'forecast_1y' ? sideOf(h, side).forecast : sort === 'value' ? sideOf(h, side).value : sort === 'received_12m' ? sideOf(h, side).received : h[sort]);
      return (pick(b) ?? -Infinity) - (pick(a) ?? -Infinity);
    }), [d.holdings, sort, search, side]);
  const sideTotal = rows.reduce((s, h) => s + sideOf(h, side).forecast, 0) || 1;
  const maxShare = Math.max(...rows.map((h) => sideOf(h, side).forecast / sideTotal), 0.0001);
  const th = (k: Sort, label: string) => (
    <th className="text-right" aria-sort={sort === k ? 'descending' : undefined}><button className={sort === k ? 'font-semibold text-ink' : ''} onClick={() => setSort(k)}>{label}{sort === k ? ' ↓' : ''}</button></th>
  );
  return (
    <Card title="Income by holding" pad={false} actions={<span className="text-sm text-muted">{rows.length} paying holdings{side !== 'all' ? ` · ${money(rows.reduce((s, h) => s + sideOf(h, side).forecast, 0))}/yr in ${side === 'taxable' ? 'taxable' : 'tax-advantaged'} accounts` : ''}</span>}>
      <div className="flex flex-wrap items-end gap-3 border-b border-line px-5 py-3">
        <label className="field min-w-56 max-w-sm flex-1"><span className="sr-only">Search holdings</span><input type="search" placeholder="Search symbol, name or sector" value={search} onChange={(e) => setSearch(e.target.value)} /></label>
        <Segmented value={side} onChange={setSide} options={[['all', 'All accounts'], ['taxable', 'Taxable'], ['sheltered', 'Tax-advantaged']]} label="Accounts" />
      </div>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">Dividend income by holding</caption>
          <thead><tr><th>Holding</th><th>Held in</th>{th('value', 'Value')}{th('yield', 'Yield')}{th('yield_on_cost', 'Yield on cost')}{th('forecast_1y', 'Income / yr')}<th className="text-right">Share of income</th>
            {th('received_12m', 'Received, 12 mo')}<th>Paid</th><th className="text-right">Last ex-date</th>{th('growth_1y', '1Y growth')}{th('cagr_5y', '5Y growth / yr')}{th('streak', 'Raise streak')}</tr></thead>
          <tbody>{rows.map((h) => {
            const v = sideOf(h, side);
            const share = v.forecast / sideTotal;
            return (
            <tr key={h.instrument_id}>
              <td><SecurityLink symbol={h.symbol} id={h.instrument_id} /><span className="block max-w-52 truncate text-xs text-muted" title={h.name ?? ''}>{h.name}{h.sector ? ` · ${h.sector}` : ''}</span></td>
              <td><TaxBadge share={h.forecast_1y > 0 ? h.taxable_share : h.value ? 1 - h.value_sheltered / h.value : null} /></td>
              <td className="text-right"><Money value={v.value} /></td>
              <td className="num text-right">{h.yield != null ? pct(h.yield, 2) : '—'}</td>
              <td className="num text-right">{h.yield_on_cost != null ? pct(h.yield_on_cost, 2) : '—'}</td>
              <td className="text-right font-medium"><Money value={v.forecast} /></td>
              <td className="text-right"><span className="inline-flex items-center gap-2"><span className="hidden h-1.5 w-16 rounded-full bg-sunken sm:inline-block"><span className="block h-1.5 rounded-full bg-pine" style={{ width: `${(share / maxShare) * 100}%` }} /></span><span className="num">{pct(share, 1)}</span></span></td>
              <td className="text-right"><Money value={v.received} /></td>
              <td className="text-sm">{h.frequency ? FREQ[h.frequency] ?? humanize(h.frequency) : '—'}</td>
              <td className="num text-right">{h.last_ex_date ? <>{date(h.last_ex_date)}<span className="block text-xs text-muted">{money(h.last_amount, { cents: true })}/sh</span></> : '—'}</td>
              <td className={`num text-right ${tone(h.growth_1y)}`}>{signedPct(h.growth_1y)}</td>
              <td className={`num text-right ${tone(h.cagr_5y)}`}>{signedPct(h.cagr_5y)}</td>
              <td className="num text-right">{h.streak ? `${h.streak} yr` : '—'}</td>
            </tr>
            );
          })}</tbody>
        </table>
      </div>
    </Card>
  );
}

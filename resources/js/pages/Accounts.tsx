import { Fragment, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Money, PageHeader, Query, Stat } from '../components/ui';
import { Sparkline } from '../components/charts';
import { Segmented, TrendChart } from '../components/trendChart';
import { ResourceSection } from '../components/resource';
import { DuplicatesPanel } from '../components/accountCuration';
import { date, humanize, money, pct } from '../lib/format';
import { MarkFor } from '../components/media';

type Period = '1d' | '1m' | '3m' | 'ytd' | '1y';
interface Change { amount: string; pct: string | null; accounts?: number }
interface Row {
  id: string; name: string; institution: string | null; mask: string | null; kind: string; tax_bucket: string; is_liability: boolean; balance: string | null; as_of: string | null;
  source: string | null; history_points: number; changes: Record<Period, Change | null>; spark: (number | null)[]; positions: number;
  performance: { total_return: string | null; total_return_pct: string | null; dividend_yield: string | null; daily_change_pct: string | null } | null;
}
interface Group { key: string; label: string; balance: string; changes: Record<Period, Change | null>; spark: (number | null)[]; accounts: Row[] }
interface Overview {
  as_of: string; totals: { assets: string; liabilities: string; net: string; changes: Record<Period, { amount: string } | null> };
  series: { dates: string[]; net: (number | null)[]; assets: (number | null)[]; liabilities: (number | null)[] }; groups: Group[]; note: string;
}
const PERIODS: { id: Period; label: string }[] = [{ id: '1d', label: '1D' }, { id: '1m', label: '1M' }, { id: '3m', label: '3M' }, { id: 'ytd', label: 'YTD' }, { id: '1y', label: '1Y' }];
const TAX: Record<string, string> = { taxable: 'Taxable', pretax: 'Pre-tax', roth: 'Roth', hsa: 'HSA', education: '529 / education', tax_exempt: 'Tax-exempt', none: '' };
type Range = '1m' | '3m' | '6m' | '1y' | '3y' | '5y' | 'max';
const RANGES: [Range, string][] = [['1m', '1M'], ['3m', '3M'], ['6m', '6M'], ['1y', '1Y'], ['3y', '3Y'], ['5y', '5Y'], ['max', 'Lifetime']];
/** Ranges cut from the default (1-year weekly) series; the others load their own. */
const WEEKS: Partial<Record<Range, number>> = { '3m': 14, '6m': 27, '1y': 53 };
type Series = 'net' | 'assets' | 'liabilities';
const SERIES: [Series, string][] = [['net', 'Net worth'], ['assets', 'Assets'], ['liabilities', 'Debts']];

function ChangeCell({ c }: { c: Change | null | undefined }) {
  if (!c) return <span className="text-xs text-muted">—</span>;
  const n = Number(c.amount);
  // Debts are stored as negative balances, so paying one down is a positive change.
  const good = n >= 0;
  return (
    <span className={`num whitespace-nowrap ${n === 0 ? 'text-muted' : good ? 'text-positive' : 'text-negative'}`}>
      {n > 0 ? '+' : n < 0 ? '−' : ''}{money(Math.abs(n))}
      {c.pct !== null && <span className="block text-xs">{n > 0 ? '+' : n < 0 ? '−' : ''}{pct(Math.abs(Number(c.pct)), 1)}</span>}
    </span>
  );
}

/** Account groups as bars: assets by share of total assets, then debts by share of total debt, each with its change. */
function GroupSummary({ groups, period, assets, liabilities }: { groups: Group[]; period: Period; assets: number; liabilities: number }) {
  const owned = groups.filter((g) => Number(g.balance) > 0).sort((a, b) => Number(b.balance) - Number(a.balance));
  const owed = groups.filter((g) => Number(g.balance) < 0).sort((a, b) => Number(a.balance) - Number(b.balance));
  const rows = (list: Group[], total: number, tone: string) => (
    <ul className="space-y-2.5 text-sm">{list.map((g) => {
      const v = Math.abs(Number(g.balance));
      const c = g.changes[period];
      const n = c ? Number(c.amount) : null;
      return (
        <li key={g.key}>
          <div className="flex items-baseline justify-between gap-2">
            <span className="truncate">{g.label} <span className="text-xs text-muted">· {g.accounts.length}</span></span>
            <span className="num whitespace-nowrap"><Money value={String(v)} /> <span className="text-xs text-muted">{pct(v / (total || 1), 0)}</span></span>
          </div>
          <div className="mt-1 flex items-center gap-2">
            <span className="h-1.5 flex-1 rounded-full bg-sunken"><span className={`block h-1.5 rounded-full ${tone}`} style={{ width: `${Math.min(100, (v / (total || 1)) * 100)}%` }} /></span>
            <span className={`num w-20 text-right text-xs ${n === null || n === 0 ? 'text-muted' : n > 0 ? 'text-positive' : 'text-negative'}`}>
              {n === null ? '—' : `${n > 0 ? '+' : n < 0 ? '−' : ''}${money(Math.abs(n), { compact: true })}`}</span>
          </div>
        </li>
      );
    })}</ul>
  );
  return (
    <div className="space-y-5">
      {owned.length > 0 && <div><p className="eyebrow mb-2">Assets · {money(assets, { compact: true })}</p>{rows(owned, assets, 'bg-pine')}</div>}
      {owed.length > 0 && <div><p className="eyebrow mb-2">Debts · {money(liabilities, { compact: true })}</p>{rows(owed, liabilities, 'bg-negative')}</div>}
      {!owned.length && !owed.length && <p className="text-sm text-muted">No balances yet.</p>}
    </div>
  );
}

/** The standard value-over-time chart (as on Investments): one filled line split at the starting value, range above. */
function NetTrend({ d }: { d: Overview }) {
  const [range, setRange] = useState<Range>('1y');
  const [series, setSeries] = useState<Series>('net');
  const own = !WEEKS[range];
  const q = useWsQuery<Overview>(['accounts-overview', range], 'accounts/overview', { query: { range }, enabled: own });
  const src = own ? q.data : d;
  if (!src) return <p className="py-10 text-center text-sm text-muted">Loading history…</p>;
  const n = WEEKS[range] ?? src.series.dates.length;
  const times = src.series.dates.slice(-n).map((x) => new Date(`${x}T12:00:00`).getTime());
  // Debts are negative balances; show what is owed as a positive amount (falling is good).
  const raw = src.series[series].slice(-n);
  const values = series === 'liabilities' ? raw.map((v) => (v == null ? null : Math.abs(v))) : raw;
  const firstI = values.findIndex((v) => v != null);
  const firstV = firstI >= 0 ? values[firstI]! : null, lastV = [...values].reverse().find((v) => v != null) ?? null;
  const change = firstV != null && lastV != null ? lastV - firstV : null;
  const good = change == null ? null : series === 'liabilities' ? change <= 0 : change >= 0;
  const label = SERIES.find(([k]) => k === series)![1];
  return (
    <div>
      <div className="mb-2 flex flex-wrap items-center gap-3 text-xs">
        <Segmented value={range} onChange={setRange} options={RANGES} label="Range" />
        <Segmented value={series} onChange={setSeries} options={SERIES} label="Show" />
        {change != null && firstI >= 0 && times.length > 1 && <span className={`ml-auto ${good ? 'text-positive' : 'text-negative'}`}>
          {change >= 0 ? '+' : '−'}{money(Math.abs(change), { compact: true })} ({change >= 0 ? '+' : '−'}{pct(Math.abs(change) / Math.abs(firstV || 1), 1)}) since {date(new Date(times[firstI]!).toISOString().slice(0, 10))}</span>}
      </div>
      <TrendChart title={`${label}, ${range === '1m' ? 'daily' : 'weekly'}`} summary={`${label} ${money(lastV ?? 0)} now`} legend={false} times={times} lines={[{ label, values }]}
        baseline={series !== 'liabilities' && firstV != null ? { value: firstV, label: `Start ${money(firstV, { compact: true })}`, short: 'start' } : null} />
      <p className="mt-2 text-xs text-muted">{range === '1m' ? 'Day-end' : 'Week-end'} balances of every account, from each one's balance history. Includes deposits and withdrawals, so it isn't a return.</p>
    </div>
  );
}

export default function Accounts() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const [period, setPeriod] = useState<Period>('1m');
  const [open, setOpen] = useState<Record<string, boolean>>({});
  const [manage, setManage] = useState(false);
  const [showAll, setShowAll] = useState(false);
  const [dupes, setDupes] = useState(false);
  const q = useWsQuery<Overview>(['accounts-overview'], 'accounts/overview');
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Wealth" title="Accounts" description="Every bank, brokerage, retirement, education, card and loan account with its latest balance and how it has moved. Open an account for its history, holdings, performance and transactions."
        actions={<>
          <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label="Change period">
            {PERIODS.map((p) => <button key={p.id} className={`rounded-md px-2.5 py-1 text-sm ${period === p.id ? 'bg-pine text-white' : 'text-ink-soft'}`} aria-pressed={period === p.id} onClick={() => setPeriod(p.id)}>{p.label}</button>)}
          </div>
          <button className="btn-secondary" aria-expanded={dupes} onClick={() => setDupes(!dupes)}>{dupes ? 'Close duplicate finder' : 'Find duplicates'}</button>
        </>} />
      {dupes && <DuplicatesPanel />}
      <Query q={q}>
        {(d) => {
          const net = d.totals.changes[period];
          return (
            <>
              <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <Stat label="Net worth (accounts)" value={money(d.totals.net)} hint={<>As of {date(d.as_of)} · homes and assets are on <Link className="link" to={path('net-worth')}>Net worth</Link></>} />
                <Stat label="Assets" value={money(d.totals.assets)} />
                <Stat label="Liabilities" value={money(d.totals.liabilities)} tone="negative" />
                <Stat label={`Change · ${PERIODS.find((p) => p.id === period)?.label}`} value={net ? `${Number(net.amount) >= 0 ? '+' : '−'}${money(Math.abs(Number(net.amount)))}` : '—'}
                  tone={net ? (Number(net.amount) >= 0 ? 'positive' : 'negative') : 'neutral'} hint={net ? 'Accounts with history over the period' : 'Not enough history yet'} />
              </div>
              <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
                <Card title="Value over time" className="xl:col-span-3"><NetTrend d={d} /></Card>
                <Card title="Where it sits" subtitle={`By account type · change over ${PERIODS.find((p) => p.id === period)?.label}`} className="xl:col-span-2">
                  <GroupSummary groups={d.groups} period={period} assets={Number(d.totals.assets)} liabilities={Math.abs(Number(d.totals.liabilities))} />
                </Card>
              </div>
              <Card pad={false}>
                <div className="table-wrap">
                  <table className="data-table">
                    <caption className="sr-only">Accounts by group with balance and change</caption>
                    <thead><tr><th>Account</th><th>Type</th><th className="text-right">Balance</th><th className="text-right">Change ({PERIODS.find((p) => p.id === period)?.label})</th><th className="text-right">Return</th><th className="text-center">1-year trend</th></tr></thead>
                    <tbody>
                      {d.groups.map((g) => {
                        const collapsed = open[g.key] === false;
                        return (
                          <Fragment key={g.key}>
                            <tr className="bg-sunken/60">
                              <th scope="rowgroup" className="text-left">
                                <button className="flex items-center gap-2 font-semibold" aria-expanded={!collapsed} onClick={() => setOpen({ ...open, [g.key]: collapsed })}>
                                  <span aria-hidden="true">{collapsed ? '▸' : '▾'}</span>{g.label} <span className="font-normal text-muted">· {g.accounts.length}</span>
                                </button>
                              </th>
                              <td />
                              <td className="text-right font-semibold"><Money value={g.balance} /></td>
                              <td className="text-right"><ChangeCell c={g.changes[period]} /></td>
                              <td />
                              <td className="text-center"><Sparkline values={g.spark} /></td>
                            </tr>
                            {!collapsed && g.accounts.map((a) => (
                              <tr key={a.id} className="cursor-pointer hover:bg-sunken/30" onClick={() => nav(path(`accounts/${a.id}`))}>
                                <td>
                                  <span className="flex items-center gap-3"><MarkFor type="accounts" id={a.id} name={a.institution || a.name} size={30} /><span className="min-w-0">
                                    <Link className="font-medium hover:underline" to={path(`accounts/${a.id}`)} onClick={(e) => e.stopPropagation()}>{a.name}</Link>
                                    <span className="block text-xs text-muted">{[a.institution, a.mask ? `••${a.mask}` : null, a.positions ? `${a.positions} positions` : null].filter(Boolean).join(' · ')}</span>
                                  </span></span>
                                </td>
                                <td className="text-sm">{humanize(a.kind)}{TAX[a.tax_bucket] ? <span className="block text-xs text-muted">{TAX[a.tax_bucket]}</span> : null}</td>
                                <td className="text-right"><Money value={a.balance} />{a.as_of && a.as_of < d.as_of && <span className="block text-xs text-muted">{date(a.as_of)}</span>}</td>
                                <td className="text-right"><ChangeCell c={a.changes[period]} /></td>
                                <td className="text-right">{a.performance?.total_return_pct != null
                                  ? <span className={`num ${Number(a.performance.total_return_pct) >= 0 ? 'text-positive' : 'text-negative'}`}>{pct(a.performance.total_return_pct, 1)}<span className="block text-xs text-muted">{a.performance.dividend_yield ? `${pct(a.performance.dividend_yield, 2)} yield` : 'total'}</span></span>
                                  : <span className="text-xs text-muted">—</span>}</td>
                                <td className="text-center"><Sparkline values={a.spark} /></td>
                              </tr>
                            ))}
                          </Fragment>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
                <p className="px-5 py-3 text-xs text-muted">{d.note} Return is since purchase (cost basis), from Snowball where it tracks the account.</p>
              </Card>
            </>
          );
        }}
      </Query>
      <details className="rounded-xl border border-line bg-surface" open={manage} onToggle={(e) => setManage((e.target as HTMLDetailsElement).open)}>
        <summary className="cursor-pointer px-5 py-4 font-medium">Manage accounts <span className="font-normal text-muted">· edit, add, hide or ignore accounts and data sources</span></summary>
        {manage && (
          <div className="space-y-6 border-t border-line p-5">
            <ResourceSection type="accounts" filter={showAll ? {} : { visibility: 'visible' }} onOpen={(r) => nav(path(`accounts/${r.id}`))}
              description={showAll ? 'Showing every account, including hidden and ignored ones.' : 'Hidden and ignored accounts are not listed or counted.'}
              extraActions={<label className="inline-flex items-center gap-2 text-sm"><input type="checkbox" className="h-4 w-4 min-h-0" checked={showAll} onChange={(e) => setShowAll(e.target.checked)} />Show hidden &amp; ignored</label>} />
            <ResourceSection type="source_connections" title="Data sources" description="File profiles and live connections. Read-only synchronization; nothing is ever sent to an institution."
              extraActions={<button className="btn-secondary btn-sm" onClick={() => nav(path('integrations'))}>Manage live integrations</button>} />
          </div>
        )}
      </details>
    </div>
  );
}

import { Fragment, useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useResourceList, useWsQuery } from '../api/hooks';
import type { AnyRecord, NetWorth as NW } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { IssueText, ScopeControls, useOwners } from '../components/ownerScope';
import { Card, Money, Notice, PageHeader, Query, Stat } from '../components/ui';
import { ChartFrame, Donut } from '../components/charts';
import { TrendChart } from '../components/trendChart';
import { defaultConfig, effectiveConfig, initialConfig, simulate, type ForecastConfig, type Seed } from '../lib/forecast';
import { date, humanize, money, pct, today } from '../lib/format';

const LINK: Record<string, string> = { account: 'accounts', property: 'real-estate', asset: 'assets', liability: 'debts', policy: 'insurance' };
interface Point { date: string; net_worth: string; assets: string; liabilities: string; categories: Record<string, string> }

export default function NetWorth() {
  const [asOf, setAsOf] = useState(today());
  const [owners, setOwners] = useOwners();
  const scoped = owners.join(',') || undefined;
  const q = useWsQuery<NW & { person_ids?: string[] | null; assumed_owner_items?: number }>(['net-worth'], 'net-worth', { query: { as_of: asOf, owners: scoped } });
  const hist = useWsQuery<Point[]>(['net-worth-history'], 'net-worth/history', { query: { months: 36, owners: scoped } });
  const assumed = q.data?.assumed_owner_items ?? 0;
  return (
    <div>
      <PageHeader eyebrow="Wealth" title="Net worth" description="Where your wealth sits, how it has moved, and where your forecast says it is heading. Every figure drills to its source."
        scope={<ScopeControls asOf={asOf} onAsOf={setAsOf} owners={owners} onOwners={setOwners} assumed={assumed} />} />
      <Query q={q}>{(d) => <Body d={d} history={hist.data ?? null} personal={d.view === 'personal'} />}</Query>
    </div>
  );
}

function change(history: Point[] | null, monthsBack: number, key: (p: Point) => number): number | null {
  if (!history || history.length < 2) return null;
  const last = history[history.length - 1]!;
  const target = new Date(last.date);
  target.setMonth(target.getMonth() - monthsBack);
  const t = target.toISOString().slice(0, 10);
  const base = [...history].reverse().find((p) => p.date <= t);
  return base ? key(last) - key(base) : null;
}

function Body({ d, history, personal }: { d: NW; history: Point[] | null; personal: boolean }) {
  const [mixMode, setMixMode] = useState<'pct' | 'amount'>('pct');
  const [mixSide, setMixSide] = useState<'assets' | 'liabilities'>('assets');
  const [open, setOpen] = useState<string | null>(null);
  const projection = useProjection(personal);
  const assets = d.categories.filter((c) => c.section === 'assets').sort((a, b) => Number(b.value) - Number(a.value));
  const liabs = d.categories.filter((c) => c.section === 'liabilities').sort((a, b) => Number(b.value) - Number(a.value));
  const total = Number(d.total_assets) || 1;
  const nw = Number(d.net_worth);
  const m1 = change(history, 1, (p) => Number(p.net_worth));
  const y1 = change(history, 12, (p) => Number(p.net_worth));
  const catChange = (cat: string) => change(history, 12, (p) => Math.abs(Number(p.categories[cat] ?? 0)));
  const tenYear = projection.data?.points.find((p) => p.year === new Date().getFullYear() + 10);
  const mix = (mixSide === 'assets' ? assets : liabs).map((c) => ({ label: c.category, value: Number(c.value) }));
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Net worth" value={money(nw)} tone={nw < 0 ? 'negative' : 'neutral'}
          hint={m1 != null ? <span className={m1 < 0 ? 'text-negative' : 'text-positive'}>{m1 >= 0 ? '+' : ''}{money(m1, { compact: true })} this month{y1 != null ? ` · ${y1 >= 0 ? '+' : ''}${money(y1, { compact: true })} in a year` : ''}</span> : `${d.view === 'personal' ? 'Personal share' : 'Consolidated'} · ${date(d.as_of)}`} />
        <Stat label="Assets" value={money(d.total_assets, { compact: true })} hint={`${pct(Number(d.liquid_assets) / total, 0)} liquid (${money(d.liquid_assets, { compact: true })})`} />
        <Stat label="Liabilities" value={money(d.total_liabilities, { compact: true })} hint={`${pct(Number(d.total_liabilities) / total, 0)} of assets`} />
        <Stat label="In 10 years" value={tenYear ? money(tenYear.value, { compact: true }) : '—'}
          hint={projection.data ? `Forecast "${projection.data.name}", future dollars` : personal ? 'Family view only' : projection.error ? 'Needs access to Planning' : 'Loading forecast…'} />
      </div>
      {d.issues.length > 0 && <details className="rounded-xl border border-gold/30 bg-gold-tint px-4 py-2 text-sm text-warning"><summary className="cursor-pointer">{d.issues.length} thing{d.issues.length === 1 ? '' : 's'} to check</summary>
        <ul className="mt-1 list-disc pl-5">{d.issues.map((i, k) => <li key={k}><IssueText issue={i} /></li>)}</ul></details>}

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <Card title="Mix" actions={<div className="flex gap-2">
          <Toggle value={mixSide} onChange={setMixSide} options={[['assets', 'Assets'], ['liabilities', 'Debts']]} label="Show" />
          <Toggle value={mixMode} onChange={setMixMode} options={[['pct', '%'], ['amount', '$']]} label="Values as" />
        </div>}>
          <ChartFrame title={`${mixSide === 'assets' ? 'Assets' : 'Debts'} by category`} chart={<Donut items={mix} mode={mixMode} />}
            table={<table className="data-table"><tbody>{mix.map((c) => <tr key={c.label}><td>{c.label}</td><td className="text-right"><Money value={c.value} /></td>
              <td className="text-right">{pct(c.value / Math.max(1, mix.reduce((t, x) => t + x.value, 0)), 1)}</td></tr>)}</tbody></table>} />
        </Card>
        <Card title="Trend and projection" className="lg:col-span-2">
          <Trend history={history} projection={projection.data} nowValue={nw} />
        </Card>
      </div>

      <Card title="Summary" subtitle="Grouped by category; open a group to see what's in it" pad={false}>
        <div className="table-wrap">
          <table className="data-table">
            <thead><tr><th>Category</th><th className="text-right">Items</th><th className="text-right">Value</th><th className="text-right">Share</th><th className="text-right">1-year change</th></tr></thead>
            <tbody>
              {[...assets, ...liabs].map((c) => {
                const key = c.section + c.category;
                const liability = c.section === 'liabilities';
                const ch = catChange(c.category);
                return (
                  <Fragment key={key}>
                    <tr>
                      <td><button className="flex items-center gap-2 text-left" aria-expanded={open === key} onClick={() => setOpen(open === key ? null : key)}>
                        <span aria-hidden className="w-3 text-muted">{open === key ? '▾' : '▸'}</span>{c.category}{liability && <span className="text-xs text-muted">debt</span>}</button></td>
                      <td className="num text-right text-muted">{c.items.length}</td>
                      <td className="text-right font-medium"><Money value={liability ? -Number(c.value) : c.value} /></td>
                      <td className="num text-right text-muted">{liability ? '' : pct(Number(c.value) / total, 1)}</td>
                      <td className="text-right">{ch == null ? <span className="text-muted">—</span> : <span className={(liability ? -ch : ch) < 0 ? 'text-negative' : 'text-positive'}>{ch >= 0 ? '+' : ''}{money(liability ? -ch : ch, { compact: true })}</span>}</td>
                    </tr>
                    {open === key && <tr><td colSpan={5} className="bg-sunken/40 p-0"><ItemList items={c.items} /></td></tr>}
                  </Fragment>
                );
              })}
              <tr className="font-semibold"><td>Net worth</td><td /><td className="text-right"><Money value={nw} /></td><td /><td className="text-right">{y1 != null && <span className={y1 < 0 ? 'text-negative' : 'text-positive'}>{y1 >= 0 ? '+' : ''}{money(y1, { compact: true })}</span>}</td></tr>
            </tbody>
          </table>
        </div>
      </Card>

      {(d.unvalued.length > 0 || d.equity_compensation.length > 0 || d.contingent_liabilities.length > 0) && (
        <Card title="Not in the total">
          <div className="grid grid-cols-1 gap-6 text-sm md:grid-cols-3">
            <div><p className="font-medium">Missing a value</p>{d.unvalued.length ? <ul className="mt-1 space-y-0.5 text-ink-soft">{d.unvalued.map((u) => <li key={u.type + u.id}>{u.label} <span className="text-muted">· {u.category}</span></li>)}</ul> : <p className="text-muted">Everything has a value.</p>}</div>
            <div><p className="font-medium">Vested equity compensation</p>{d.equity_compensation.length ? <ul className="mt-1 space-y-0.5">{d.equity_compensation.map((g) => <li key={g.grant_id} className="flex justify-between"><span>{g.company} {humanize(g.type)}</span><Money value={g.intrinsic_value} /></li>)}</ul> : <p className="text-muted">No grants.</p>}</div>
            <div><p className="font-medium">Contingent liabilities</p>{d.contingent_liabilities.length ? <ul className="mt-1 space-y-0.5">{d.contingent_liabilities.map((c, i) => <li key={i} className="flex justify-between"><span>{c.label}</span><Money value={c.amount} /></li>)}</ul> : <p className="text-muted">None recorded.</p>}</div>
          </div>
        </Card>
      )}
      <p className="text-xs text-muted">{d.methodology} Trend: month-end values from the balances, holdings and valuations on file at each date; past loan balances follow their amortization schedules. Projection: your primary forecast with every account and property counted, in future dollars.</p>
    </div>
  );
}

function Toggle<T extends string>({ value, onChange, options, label }: { value: T; onChange: (v: T) => void; options: [T, string][]; label: string }) {
  return (
    <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label={label}>
      {options.map(([k, l]) => <button key={k} className={`rounded-md px-2 py-0.5 text-xs ${value === k ? 'bg-pine text-white' : 'text-ink-soft'}`} aria-pressed={value === k} onClick={() => onChange(k)}>{l}</button>)}
    </div>
  );
}

function ItemList({ items }: { items: NW['categories'][number]['items'] }) {
  const { path } = useWorkspace();
  const [all, setAll] = useState(false);
  const sorted = [...items].sort((a, b) => Number(b.value) - Number(a.value));
  const shown = all ? sorted : sorted.slice(0, 6);
  return (
    <div className="px-8 py-2">
      <ul className="divide-y divide-line text-sm">{shown.map((i) => (
        <li key={i.type + i.id} className="flex items-center justify-between gap-4 py-1.5">
          <span>{LINK[i.type] ? <Link className="link" to={path(`${LINK[i.type]}${i.type === 'account' || i.type === 'property' ? `/${i.id}` : ''}`)}>{i.label}</Link> : i.label}
            {i.share !== '1' && <span className="ml-1 text-xs text-muted">({pct(i.share, 0)} share)</span>}
            <span className="ml-2 text-xs text-muted">{i.method}{i.as_of ? ` · ${date(i.as_of)}` : ''}</span></span>
          <Money value={i.value} />
        </li>
      ))}</ul>
      {sorted.length > 6 && <button className="link mt-1 text-xs" onClick={() => setAll(!all)}>{all ? 'Show fewer' : `Show all ${sorted.length}`}</button>}
    </div>
  );
}

/** Yearly net worth from the primary forecast, counting every account and property like this page does. */
function useProjection(personal: boolean) {
  const seed = useWsQuery<Seed>(['forecast-seed'], 'planning/forecast/seed', { retry: false, enabled: !personal });
  const list = useResourceList('forecast_scenarios', { limit: 50 });
  const data = useMemo(() => {
    const s = seed.data;
    if (!s || !list.data) return null;
    const sc = (list.data.data as AnyRecord[]).find((x) => x.is_primary) ?? list.data.data[0];
    const base: ForecastConfig = sc ? effectiveConfig(s, { ...defaultConfig(s), ...(sc.config as Partial<ForecastConfig>) }) : initialConfig(s);
    const cfg: ForecastConfig = { ...base, accounts: Object.fromEntries(s.accounts.map((a) => [a.id, { ...base.accounts[a.id], include: true }])),
      property: Object.fromEntries(s.property.map((p) => [p.id, { ...base.property[p.id], include: true }])) };
    const res = simulate(s, cfg);
    return { name: sc ? String(sc.name) : 'today’s records', points: res.rows.map((r) => ({ year: r.year, value: r.net_worth, shortfall: r.shortfall > 1 })) };
  }, [seed.data, list.data]);
  return { data: personal ? null : data, error: seed.isError || personal };
}

const RANGES: [string, number | null][] = [['1Y', 12], ['3Y', 36], ['All', null]];
const AHEAD: [string, number][] = [['Off', 0], ['5Y', 5], ['10Y', 10], ['20Y', 20], ['Plan', 99]];

function Trend({ history, projection, nowValue }: { history: Point[] | null; projection: { name: string; points: { year: number; value: number; shortfall: boolean }[] } | null; nowValue: number }) {
  const [range, setRange] = useState<string>('All');
  const [ahead, setAhead] = useState<number>(10);
  const nowT = Date.now();
  const months = RANGES.find(([k]) => k === range)![1];
  const hist = (history ?? []).filter((p) => months == null || new Date(p.date).getTime() >= nowT - months * 30.44 * 86400000)
    .map((p) => ({ t: new Date(p.date).getTime(), v: Number(p.net_worth), label: date(p.date), kind: 'history' as const }));
  if (!hist.length || nowT - hist[hist.length - 1]!.t > 3 * 86400000) hist.push({ t: nowT, v: nowValue, label: date(today()), kind: 'history' });
  const thisYear = new Date().getFullYear();
  const proj = ahead && projection ? [{ t: nowT, v: nowValue, label: 'Today', kind: 'projection' as const },
    ...projection.points.filter((p) => p.year <= thisYear + ahead).map((p) => ({ t: Date.UTC(p.year, 11, 31), v: p.value, label: `End of ${p.year}`, kind: 'projection' as const }))] : [];
  const first = hist[0], lastHist = hist[hist.length - 1]!;
  const growth = first && lastHist.t - first.t > 20 * 86400000 ? lastHist.v - first.v : null;
  return (
    <div>
      <div className="mb-2 flex flex-wrap items-center gap-3 text-xs">
        <span className="text-ink-soft">History</span><Toggle value={range} onChange={setRange} options={RANGES.map(([k]) => [k, k])} label="History range" />
        <span className="text-ink-soft">Projection</span><Toggle value={String(ahead)} onChange={(v) => setAhead(Number(v))} options={AHEAD.map(([k, n]) => [String(n), k])} label="Projection horizon" />
        {growth != null && <span className="ml-auto text-muted">{growth >= 0 ? '+' : ''}{money(growth, { compact: true })} since {first!.label}</span>}
      </div>
      <TrendChart title="Net worth over time" summary={`Net worth ${money(nowValue)} today${proj.length ? `; projected ${money(proj[proj.length - 1]!.v)} by ${proj[proj.length - 1]!.label}` : ''}.`}
        times={hist.map((p) => p.t)} lines={[{ label: 'Net worth', values: hist.map((p) => p.v) }]}
        projection={proj.length > 1 ? { label: `Projected (${projection!.name})`, points: proj.slice(1) } : null}
        footer={history && history.length <= 2 ? <li className="text-muted">History builds as balances are imported each month.</li> : null} />
      {projection?.points.some((p) => p.shortfall && p.year <= thisYear + ahead) && <Notice tone="warning">The forecast runs short of money within this horizon; see Forecasting.</Notice>}
    </div>
  );
}

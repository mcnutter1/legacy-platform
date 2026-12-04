import { useId, useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { ChartFrame } from './charts';
import { ImageDialog, Photo, useMediaMap } from './media';
import { EstimateTools, SecuredLoansCard, ValuationsPanel } from './property';
import { JobStatus } from './security';
import { Segmented } from './trendChart';
import { Card, Notice, Query, usePageTitle } from './ui';
import { RATE_SOURCE, RateDialog, signedPct, type ValueRate } from './assetValue';
import { date, humanize, money, pct } from '../lib/format';

type Kind = 'property' | 'asset';
interface Loan {
  id: string; name: string; kind: string; lender: string | null; balance: string | null; balance_as_of: string | null; rate: number | null; payment: string | null;
  original: string | null; paid_down: number | null; maturity_on: string | null; payoff_on: string | null; start_year: number;
}
interface YearRow { year: number; value: number | null; owed: number; equity: number | null; ltv: number | null; projected: boolean }
export interface ValueEquity {
  type: Kind; id: string; name: string; kind: string; value: string | null; method: string; as_of: string | null; low: string | null; high: string | null;
  cost: string | null; acquired_on: string | null; owed: string; equity: string | null; ltv: string | null; rate: ValueRate; loans: Loan[]; loans_visible: boolean;
  history: { as_of: string; value: number; source: string }[]; series: YearRow[]; year: number; proposed_valuations: number; note: string;
  insurance: { value: string | null; purpose: string | null; method: string | null; as_of: string | null; appraisal: boolean; appraised_on: string | null; limit: string | null; short: string | null;
    visible: boolean; lines: { policy_id: string; policy: string; kind: string; coverage: string; limit: string | null }[] } | null;
  ai: { enabled: boolean; last_run: string | null; error: string | null; pending: boolean; rationale: string | null; confidence: number | null; basis: string;
    proposed: { id: string; value: string; as_of: string } | null; refresh_days: number } | null;
}

const METHOD: Record<string, string> = {
  model: 'AI estimate', ai_estimate: 'AI estimate', appraisal: 'Appraisal', owner_override: 'Your value', comps: 'Comparable sales', licensed_feed: 'Market data', statement: 'Statement',
  baseline: 'Estimated from cost and age', cost: 'Cost', 'purchase price': 'Purchase price', missing: 'No value yet',
};
const methodLabel = (m: string) => METHOD[m] ?? humanize(m);
const GREEN = '#2f7d5b', RUST = '#b4532a', INK = '#1f3a33', GOLD = '#a8823a', GRID = '#ebe8e1', AXIS = '#6b716c';

export function useValueEquity(type: Kind, id: string) {
  return useWsQuery<ValueEquity>(['value-equity', type, id], `value-equity/${type}/${id}`, { retry: false });
}

function niceMax(v: number) {
  if (v <= 0) return 1;
  const p = 10 ** Math.floor(Math.log10(v));
  const n = v / p;
  return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * p;
}

/** Equity (green) stacked on what is owed (rust), the line being total value; projected years are lighter, with LTV labels. */
function EquityStack({ rows, year }: { rows: YearRow[]; year: number }) {
  const [hover, setHover] = useState<number | null>(null);
  const clip = useId();
  const data = rows.filter((r) => r.value !== null || r.owed > 0);
  if (data.length < 2) return <p className="py-10 text-center text-sm text-muted">Add a purchase price or a valuation to see equity over time.</p>;
  const W = 760, H = 260, L = 64, R = 16, T = 18, B = 28;
  const max = niceMax(Math.max(...data.map((d) => Math.max(d.value ?? 0, d.owed))));
  const x = (i: number) => L + (i / (data.length - 1)) * (W - L - R);
  const y = (v: number) => T + (1 - v / max) * (H - T - B);
  const todayI = data.findIndex((d) => d.year === year);
  const val = (d: YearRow) => d.value ?? d.owed;
  const owedTop = (d: YearRow) => Math.min(d.owed, val(d));
  const path = (top: (d: YearRow) => number, bottom: (d: YearRow) => number) =>
    `M${data.map((d, i) => `${x(i).toFixed(1)},${y(top(d)).toFixed(1)}`).join(' L')} L${[...data].reverse().map((d, j) => `${x(data.length - 1 - j).toFixed(1)},${y(bottom(d)).toFixed(1)}`).join(' L')} Z`;
  const ticks = [0, 0.25, 0.5, 0.75, 1].map((f) => f * max);
  const every = Math.max(1, Math.ceil(data.length / 8));
  const ltvEvery = Math.max(2, Math.ceil(data.length / 6));
  const h = hover !== null ? data[hover] : null;
  const splitX = todayI >= 0 ? x(todayI) : W;
  return (
    <div className="relative">
      <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label="Equity and loan balance by year"
        onMouseMove={(e) => { const r = (e.currentTarget as SVGSVGElement).getBoundingClientRect(); const px = ((e.clientX - r.left) / r.width) * W; setHover(Math.max(0, Math.min(data.length - 1, Math.round(((px - L) / (W - L - R)) * (data.length - 1))))); }}
        onMouseLeave={() => setHover(null)}>
        <defs><clipPath id={`${clip}-past`}><rect x={0} y={0} width={splitX} height={H} /></clipPath><clipPath id={`${clip}-future`}><rect x={splitX} y={0} width={W - splitX} height={H} /></clipPath></defs>
        {ticks.map((t) => <g key={t}><line x1={L} x2={W - R} y1={y(t)} y2={y(t)} stroke={GRID} /><text x={L - 8} y={y(t) + 3} fontSize="10" fill={AXIS} textAnchor="end">{money(t, { compact: true })}</text></g>)}
        {[['past', 0.32, 0.28], ['future', 0.16, 0.14]].map(([k, eq, ow]) => (
          <g key={k as string} clipPath={`url(#${clip}-${k})`}>
            <path d={path(owedTop, () => 0)} fill={RUST} opacity={ow as number} />
            <path d={path(val, owedTop)} fill={GREEN} opacity={eq as number} />
          </g>
        ))}
        <polyline fill="none" stroke={INK} strokeWidth="2" clipPath={`url(#${clip}-past)`} points={data.map((d, i) => `${x(i)},${y(val(d))}`).join(' ')} />
        <polyline fill="none" stroke={INK} strokeWidth="2" strokeDasharray="5 4" clipPath={`url(#${clip}-future)`} points={data.map((d, i) => `${x(i)},${y(val(d))}`).join(' ')} />
        {todayI >= 0 && <><line x1={splitX} x2={splitX} y1={T - 6} y2={H - B} stroke={GOLD} strokeDasharray="3 3" /><text x={splitX + 4} y={T} fontSize="10" fill={GOLD}>Today</text></>}
        {data.map((d, i) => i > 0 && (i % ltvEvery === 0 || i === todayI) && d.ltv !== null && d.owed > 0 && (
          <text key={`l${d.year}`} x={x(i)} y={y(val(d)) - 6} fontSize="10" fill={INK} textAnchor="middle">LTV {Math.round(d.ltv * 100)}%</text>
        ))}
        {data.map((d, i) => i % every === 0 && <text key={d.year} x={x(i)} y={H - 8} fontSize="10" fill={AXIS} textAnchor="middle">{d.year}</text>)}
        {hover !== null && <line x1={x(hover)} x2={x(hover)} y1={T} y2={H - B} stroke={AXIS} strokeOpacity="0.4" />}
      </svg>
      {h && (
        <div className="pointer-events-none absolute top-2 rounded-lg border border-line bg-surface px-3 py-2 text-xs shadow-sm" style={{ left: `${Math.min(70, (x(hover!) / W) * 100)}%` }}>
          <p className="font-medium">{h.year}{h.projected ? ' · projected' : h.year === year ? ' · today' : ''}</p>
          <p>Value <span className="num">{h.value !== null ? money(h.value) : '—'}</span></p>
          <p className="text-negative">Owed <span className="num">{money(h.owed)}</span></p>
          <p className="text-positive">Equity <span className="num">{h.equity !== null ? money(h.equity) : '—'}</span></p>
          {h.ltv !== null && h.owed > 0 && <p className="text-muted">LTV {pct(h.ltv, 0)}</p>}
        </div>
      )}
      <div className="mt-1 flex flex-wrap gap-4 text-xs text-ink-soft">
        <span className="flex items-center gap-1.5"><span className="h-2.5 w-3 rounded-sm" style={{ background: GREEN, opacity: 0.5 }} />Equity</span>
        <span className="flex items-center gap-1.5"><span className="h-2.5 w-3 rounded-sm" style={{ background: RUST, opacity: 0.45 }} />Owed</span>
        <span className="flex items-center gap-1.5"><span className="h-0.5 w-4" style={{ background: INK }} />Value (dashed: projected)</span>
      </div>
    </div>
  );
}

function SeriesTable({ rows }: { rows: YearRow[] }) {
  return (
    <div className="table-wrap"><table className="data-table">
      <caption className="sr-only">Value, owed, equity and loan-to-value by year</caption>
      <thead><tr><th>Year</th><th className="text-right">Value</th><th className="text-right">Owed</th><th className="text-right">Equity</th><th className="text-right">LTV</th></tr></thead>
      <tbody>{rows.filter((r) => r.value !== null || r.owed > 0).map((r) => (
        <tr key={r.year}><td className="num">{r.year}{r.projected ? <span className="text-xs text-muted"> · projected</span> : null}</td>
          <td className="num text-right">{r.value !== null ? money(r.value) : '—'}</td><td className="num text-right">{money(r.owed)}</td>
          <td className="num text-right">{r.equity !== null ? money(r.equity) : '—'}</td><td className="num text-right">{r.ltv !== null && r.owed > 0 ? pct(r.ltv, 0) : '—'}</td></tr>
      ))}</tbody>
    </table></div>
  );
}

const HORIZON: [string, string][] = [['5', '5Y'], ['10', '10Y'], ['20', '20Y']];

/** The first tab on a home or an asset: value, equity and loans over time, AI estimate, rate, loans and valuation history. */
export function ValueEquityTab({ type, id }: { type: Kind; id: string }) {
  const q = useValueEquity(type, id);
  const [ahead, setAhead] = useState('10');
  return (
    <Query q={q}>
      {(v) => {
        const rows = v.series.filter((r) => r.year <= v.year + Number(ahead));
        const now = v.series.find((r) => r.year === v.year);
        const end = rows[rows.length - 1];
        return (
          <div className="grid gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
            <div className="min-w-0 space-y-6">
              <Card title="Equity over time" subtitle="Green is your equity, rust what is owed; the line is total value, dashed after today."
                actions={<Segmented label="Projection" value={ahead} onChange={setAhead} options={HORIZON} />}>
                <ChartFrame title={`Value, owed and equity, ${rows[0]?.year ?? v.year}–${end?.year ?? v.year}`}
                  summary={`Value ${money(v.value)} today, ${money(v.owed)} owed; projected ${end?.value != null ? money(end.value) : '—'} value and ${end?.equity != null ? money(end.equity) : '—'} equity in ${end?.year}.`}
                  chart={<EquityStack rows={rows} year={v.year} />} table={<SeriesTable rows={rows} />} />
                <p className="mt-2 text-xs text-muted">{v.note}{now && end && now.owed > 0 && end.owed === 0 ? ' Loans are paid off within this horizon.' : ''}</p>
              </Card>
              {v.loans_visible && <SecuredLoansCard type={type} id={id} />}
              <ValuationsPanel type={type} id={id} />
            </div>
            <aside className="space-y-4">
              <ValueSummary v={v} />
              {v.ai && <AiCard v={v} />}
              <RateCard v={v} />
              {v.loans.map((l) => <LoanCard key={l.id} l={l} />)}
            </aside>
          </div>
        );
      }}
    </Query>
  );
}

function ValueSummary({ v }: { v: ValueEquity }) {
  const ltv = v.ltv !== null ? Number(v.ltv) : null;
  return (
    <div className="rounded-xl border border-line bg-surface p-5">
      <p className="text-xs uppercase tracking-wide text-muted">Value today</p>
      <p className="text-3xl font-semibold num">{v.value !== null ? money(v.value) : '—'}</p>
      <p className="text-xs text-muted">{methodLabel(v.method)}{v.as_of ? ` · ${date(v.as_of)}` : ''}{v.low && v.high ? ` · range ${money(v.low, { compact: true })}–${money(v.high, { compact: true })}` : ''}</p>
      {v.cost && <p className="text-xs text-muted">Paid {money(v.cost)}{v.acquired_on ? ` in ${v.acquired_on.slice(0, 4)}` : ''}</p>}
      <div className="mt-4 space-y-1 text-sm">
        <p className="flex justify-between"><span className="text-muted">Owed</span><span className="num text-negative">{money(v.owed)}</span></p>
        <p className="flex justify-between"><span className="text-muted">Equity</span><span className="num text-positive">{v.equity !== null ? money(v.equity) : '—'}</span></p>
        <p className="flex justify-between"><span className="text-muted">Loan-to-value</span><span className="num">{ltv !== null ? pct(ltv, 0) : '—'}</span></p>
      </div>
      {ltv !== null && ltv > 0 && <div className="mt-2 h-1.5 rounded-full bg-sunken" role="img" aria-label={`Loan-to-value ${Math.round(ltv * 100)}%`}>
        <div className={`h-1.5 rounded-full ${ltv > 0.8 ? 'bg-negative' : ltv > 0.6 ? 'bg-gold' : 'bg-positive'}`} style={{ width: `${Math.min(100, ltv * 100)}%` }} /></div>}
      {v.insurance && <InsuranceValue v={v} />}
      {v.proposed_valuations > 0 && <p className="mt-3 text-xs text-warning">{v.proposed_valuations} proposed valuation{v.proposed_valuations === 1 ? '' : 's'} to review in the history.</p>}
      <div className="mt-4 border-t border-line pt-4"><EstimateTools type={v.type} id={v.id} /></div>
    </div>
  );
}

/** Replacement / insured value: its own number, used for coverage, never for net worth. */
function InsuranceValue({ v, bare }: { v: ValueEquity; bare?: boolean }) {
  const { path } = useWorkspace();
  const i = v.insurance!;
  const isProperty = v.type === 'property';
  return (
    <div className={bare ? 'text-sm' : 'mt-4 border-t border-line pt-4 text-sm'}>
      {!bare && <p className="text-xs uppercase tracking-wide text-muted">{isProperty ? 'Insurance: rebuild cost' : 'Insurance value'}</p>}
      <p className="flex items-baseline justify-between gap-2">
        <span className="text-xl font-semibold num">{i.value ? money(i.value) : '—'}</span>
        {i.value && <span className={`badge ${i.appraisal ? 'bg-positive/10 text-positive' : 'bg-gold-tint text-warning'}`}>{i.appraisal ? 'Appraisal' : 'Estimate'}</span>}
      </p>
      <p className="text-xs text-muted">{i.value ? `${humanize(String(i.purpose))} value${i.as_of ? ` · ${date(i.as_of)}` : ''} · separate from market value; not in net worth` : 'No replacement or insurance value recorded. Record one with purpose “Replacement”.'}</p>
      {i.visible && (
        <div className="mt-2 space-y-1">
          {i.lines.length === 0 ? <p className="text-xs text-ink-soft">{isProperty ? 'No dwelling coverage line names this home.' : 'Not scheduled on a policy.'}</p>
            : i.lines.map((l) => <p key={l.policy_id + l.coverage} className="flex justify-between gap-2 text-xs"><Link className="link truncate" to={path(`insurance/${l.policy_id}`)}>{l.policy} · {l.coverage}</Link>
              <span className="num">{l.limit ? money(l.limit) : 'no limit'}</span></p>)}
          {i.short && <p className="text-xs text-negative">{isProperty ? 'Dwelling limit' : 'Scheduled limit'} is {money(i.short)} below the {isProperty ? 'rebuild' : 'replacement'} value.</p>}
          {!isProperty && i.value && !i.appraisal && <p className="text-xs text-muted">Insurers schedule valuables at a certified appraisal{i.appraised_on ? ` (last ${date(i.appraised_on)})` : ''}.</p>}
        </div>
      )}
    </div>
  );
}

/** The insurance track on its own card (an asset's or property's Insurance tab), beside market value. */
export function InsuranceValueCard({ type, id }: { type: Kind; id: string }) {
  const q = useValueEquity(type, id);
  const v = q.data;
  if (!v) return null;
  return (
    <Card title={type === 'property' ? 'Insurance value: rebuild cost' : 'Insurance value'}
      subtitle={`What it would cost to replace, used for coverage and scheduling. Market value (${v.value ? money(v.value) : '—'}) is what it would sell for and is what counts in net worth.`}>
      {v.insurance ? <InsuranceValue v={v} bare />
        : <p className="text-sm text-muted">No replacement or insurance value recorded. On the Value tab, use “Record an estimate” and choose “Replacement cost” or “Insurance appraisal”.</p>}
    </Card>
  );
}

/** One line for summary cards: the insurance value and whether it's an appraisal or an estimate. */
export function insuranceValueText(v: ValueEquity | undefined): string {
  const i = v?.insurance;
  return i?.value ? `${money(i.value)} (${i.appraisal ? 'appraisal' : 'estimate'}${i.as_of ? `, ${date(i.as_of)}` : ''})` : '—';
}

function AiCard({ v }: { v: ValueEquity }) {
  const ai = v.ai!;
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const revalue = useCommand<Record<string, never>, { job: { id: string } | null }>(`assets/${v.id}/revalue`);
  const accept = useCommand<{ valuation: string }>((b) => `assets/${v.id}/valuations/${b.valuation}/accept`);
  const [job, setJob] = useState<string | null>(null);
  return (
    <div className="rounded-xl border border-line bg-surface p-4 text-sm">
      <div className="flex items-center justify-between gap-2"><p className="font-medium">AI estimate</p>
        {ai.enabled && <button className="btn-secondary btn-sm" disabled={revalue.isPending || ai.pending || !!job} onClick={() => revalue.mutate({}, { onSuccess: (r) => setJob(r.job?.id ?? null) })}>
          {ai.pending || job ? 'Estimating…' : 'Re-value'}</button>}</div>
      {ai.rationale ? <p className="mt-2 text-ink-soft">{ai.rationale}</p> : <p className="mt-2 text-muted">{ai.enabled ? 'No AI estimate yet. Add the make, model and year (and specs), then Re-value.' : 'AI estimates are off on this server.'}</p>}
      {ai.confidence !== null && <p className="mt-1 text-xs text-muted">{Math.round(ai.confidence * 100)}% confidence</p>}
      {ai.proposed && (
        <Notice tone="info">An AI estimate of {money(ai.proposed.value)} ({date(ai.proposed.as_of)}) was kept aside because a recent appraisal or your own value is on file.
          <button className="btn-ghost btn-sm ml-2" disabled={accept.isPending} onClick={() => accept.mutate({ valuation: ai.proposed!.id })}>Use it</button></Notice>
      )}
      {job && <JobStatus jobId={job} label="Estimating value" onDone={() => { setJob(null); void qc.invalidateQueries({ queryKey: [wsId] }); }} />}
      {ai.error && <p className="mt-2 text-xs text-warning">{ai.error}</p>}
      {ai.enabled && <p className="mt-2 text-xs text-muted">Claude on AWS Bedrock · refreshes every {ai.refresh_days} days{ai.last_run ? `; last ${date(ai.last_run)}` : ''}. Not a dealer quote; an appraisal or your own value takes precedence.</p>}
    </div>
  );
}

function RateCard({ v }: { v: ValueEquity }) {
  const [edit, setEdit] = useState(false);
  return (
    <div className="flex items-center justify-between gap-3 rounded-xl border border-line bg-surface px-4 py-3 text-sm">
      <div className="min-w-0"><p><span className={`font-semibold num ${v.rate.rate >= 0 ? 'text-positive' : 'text-negative'}`}>{signedPct(v.rate.rate)}</span> a year <span className="text-muted">· {RATE_SOURCE[v.rate.source]}</span></p>
        {v.rate.note && <p className="mt-0.5 text-xs text-muted">{v.rate.note}</p>}</div>
      <button className="btn-ghost btn-sm shrink-0" onClick={() => setEdit(true)}>Change</button>
      {edit && <RateDialog endpoint={v.type === 'asset' ? `assets/${v.id}/value-rate` : `properties/${v.id}/value-rate`} current={v.rate}
        fallback={v.type === 'asset' ? (v.ai?.last_run ? "the AI estimate's rate" : 'the typical rate for this kind') : 'the default 3%'}
        min={v.type === 'asset' ? -0.6 : -0.3} max={v.type === 'asset' ? 0.5 : 0.3} onClose={() => setEdit(false)} />}
    </div>
  );
}

function LoanCard({ l }: { l: Loan }) {
  const { path } = useWorkspace();
  return (
    <div className="rounded-xl border border-line bg-surface p-4 text-sm">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0"><Link className="font-medium hover:underline" to={path(`debts/${l.id}`)}>{l.name}</Link>
          <p className="text-xs text-muted">{[l.lender, l.rate !== null ? pct(l.rate, 2) : null, l.payment ? `${money(l.payment)}/mo` : null].filter(Boolean).join(' · ')}</p></div>
        <p className="num shrink-0 font-semibold text-negative">{l.balance !== null ? `−${money(l.balance)}` : '—'}</p>
      </div>
      {l.paid_down !== null && <div className="mt-3"><div className="flex justify-between text-xs"><span className="text-muted">Paid down</span><span className="num">{pct(l.paid_down, 0)}</span></div>
        <div className="mt-1 h-1.5 rounded-full bg-sunken"><div className="h-1.5 rounded-full bg-pine" style={{ width: `${Math.max(0, Math.min(100, l.paid_down * 100))}%` }} /></div></div>}
      <p className="mt-2 text-xs text-muted">{l.payoff_on ? `Paid off ${date(l.payoff_on)}` : l.maturity_on ? `Matures ${date(l.maturity_on)}` : 'No payoff date'}{l.balance_as_of ? ` · balance as of ${date(l.balance_as_of)}` : ''}</p>
    </div>
  );
}

/* ---------------- Summary card (photo inside, side by side) ---------------- */

function SidePhoto({ type, id, name }: { type: string; id: string; name: string }) {
  const map = useMediaMap(type);
  const [open, setOpen] = useState(false);
  const img = map.data?.[id];
  return (
    <div className="relative min-h-[220px] bg-sunken md:min-h-full">
      {img ? <Photo image={img} alt={name} className="absolute inset-0 h-full w-full" />
        : <div className="absolute inset-0 flex items-center justify-center text-sm text-muted">{map.isLoading ? '' : 'No photo yet'}</div>}
      <button type="button" className="btn-secondary btn-sm absolute right-3 top-3 shadow-sm" onClick={() => setOpen(true)}>{img ? 'Change photo' : 'Add photo'}</button>
      {open && <ImageDialog type={type} id={id} name={name} open={open} onClose={() => setOpen(false)} />}
    </div>
  );
}

/** A home's or asset's header: photo on the left; name, value headline, status chips and the key facts on the right. */
export function SummaryCard({ type, id, eyebrow, title, subtitle, actions, chips, facts }: {
  type: Kind; id: string; eyebrow: string; title: string; subtitle?: string | null; actions?: ReactNode; chips?: ReactNode; facts: ReactNode;
}) {
  usePageTitle(title);
  const v = useValueEquity(type, id).data;
  const change = v?.value && v.cost ? Number(v.value) - Number(v.cost) : null;
  return (
    <section className="card overflow-hidden">
      <div className="grid md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <SidePhoto type={type === 'property' ? 'properties' : 'assets'} id={id} name={title} />
        <div className="min-w-0 p-6">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0"><p className="eyebrow">{eyebrow}</p><h1 className="mt-1 text-3xl">{title}</h1>{subtitle && <p className="text-sm text-muted">{subtitle}</p>}</div>
            <div className="flex shrink-0 gap-2">{actions}</div>
          </div>
          {v && v.value !== null && (
            <div className="mt-3 flex flex-wrap items-baseline gap-x-3 gap-y-1">
              <span className="text-2xl font-semibold num">{money(v.value)}</span>
              <span className="text-xs text-muted">{methodLabel(v.method)}{change !== null ? ` · ${change >= 0 ? '+' : '−'}${money(Math.abs(change), { compact: true })} since purchase` : ''}</span>
            </div>
          )}
          <div className="mt-3 flex flex-wrap gap-2">
            {chips}
            {v && Number(v.owed) > 0 && <span className="rounded-full bg-negative/10 px-2.5 py-1 text-xs font-medium text-negative">Loan {money(v.owed, { compact: true })}{v.ltv ? ` · LTV ${pct(v.ltv, 0)}` : ''}</span>}
          </div>
          <div className="mt-5 border-t border-line pt-4">{facts}</div>
        </div>
      </div>
    </section>
  );
}

export function Chip({ children }: { children: ReactNode }) {
  return <span className="rounded-full bg-sunken px-2.5 py-1 text-xs font-medium text-ink-soft">{children}</span>;
}

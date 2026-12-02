import { Fragment, useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Money, Query } from './ui';
import { Segmented, TrendChart } from './trendChart';
import { date, money, relative } from '../lib/format';

export interface Reductions {
  run_id: string; created_at: string; status: string; deduction_type: 'standard' | 'itemized' | null; total_income: string; taxable_income: string; total: string; credits: string;
  parts: { key: string; label: string; amount: string; note: string | null; items: { label: string; amount: string }[] }[];
  schedule_a: { total: string | null; standard: string | null; itemized: string | null; rows: { key: string; label: string; paid: string; counts: string | null; source: string }[] } | null;
}

const n = (v: string | number | null | undefined) => Number(v ?? 0);

/** Everything between gross income and federal taxable income, line by line, so the headline figure reconciles. */
export function ReductionsBreakdown({ r, compact = false }: { r: Reductions; compact?: boolean }) {
  const { path } = useWorkspace();
  const [open, setOpen] = useState<string | null>(null);
  const sa = r.schedule_a;
  const itemizing = r.deduction_type === 'itemized';
  return (
    <div className="space-y-4">
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">From total income to taxable income</caption>
          <thead><tr><th>Step</th><th className="text-right">Amount</th></tr></thead>
          <tbody>
            <tr><th scope="row">Total income (gross pay, business, rentals, investments)</th><td className="text-right"><Money value={r.total_income} /></td></tr>
            {r.parts.map((p) => (
              <Fragment key={p.key}>
                <tr>
                  <th scope="row" className="font-normal">
                    {p.items.length > 0
                      ? <button type="button" className="link text-left" aria-expanded={open === p.key} onClick={() => setOpen(open === p.key ? null : p.key)}>− {p.label}</button>
                      : <>− {p.label}</>}
                    {p.note && !compact && <span className="block text-xs text-muted">{p.note}</span>}
                  </th>
                  <td className="text-right"><Money value={-n(p.amount)} /></td>
                </tr>
                {open === p.key && p.items.map((i) => (
                  <tr key={i.label} className="bg-sunken/40"><td className="pl-8 text-sm">{i.label}</td><td className="text-right text-sm"><Money value={-n(i.amount)} /></td></tr>
                ))}
              </Fragment>
            ))}
            <tr className="font-semibold"><th scope="row">Federal taxable income</th><td className="text-right"><Money value={r.taxable_income} /></td></tr>
          </tbody>
        </table>
      </div>
      <p className="text-sm text-muted">
        Deductions &amp; exclusions total <strong className="text-ink">{money(r.total)}</strong>.
        {n(r.credits) > 0 && <> Separately, <strong className="text-ink">{money(r.credits)}</strong> in credits come off the tax itself (not off income).</>}
      </p>
      {sa && (
        <div>
          <h3 className="text-sm font-medium">Itemized spending: paid vs what counts</h3>
          <p className="mt-1 text-xs text-muted">
            {itemizing
              ? `The return itemizes: Schedule A ${money(sa.itemized ?? sa.total)} beats the standard deduction${sa.standard ? ` of ${money(sa.standard)}` : ''}.`
              : `The return takes the standard deduction${sa.standard ? ` (${money(sa.standard)})` : ''}. Itemizing would total ${money(sa.itemized ?? sa.total)}, so the spending below doesn’t change your federal tax unless it grows past the standard deduction.`}
          </p>
          <div className="table-wrap mt-2">
            <table className="data-table">
              <caption className="sr-only">Schedule A amounts paid and counted</caption>
              <thead><tr><th>Category</th><th className="text-right">Paid</th><th className="text-right">Counts on Schedule A</th><th>Comes from</th></tr></thead>
              <tbody>
                {sa.rows.map((x) => (
                  <tr key={x.key}>
                    <th scope="row" className="font-normal">{x.label}</th>
                    <td className="text-right"><Money value={x.paid} /></td>
                    <td className="text-right">{x.counts === null ? <span className="text-xs text-muted">Recompute to see</span> : <Money value={x.counts} />}</td>
                    <td className="text-xs text-muted">{x.source}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
      <p className="text-xs text-muted">From the calculation of {date(r.created_at)} ({relative(r.created_at)}) · <Link className="link" to={path(`tax/runs/${r.run_id}`)}>line-by-line trace</Link></p>
    </div>
  );
}

interface Figures { net: string; total_tax: string; total_income: string; agi: string; taxable_income: string; reductions: string; pretax: string; deduction: string; deduction_type: string | null }
interface Change { key: string; label: string; money: boolean; from: string | null; to: string | null; delta: string | null }
interface ChangeRun { run_id: string; created_at: string; kind: string; status: string; cause: string; figures: Figures; changes: Change[] | null; more: number }

type Metric = 'net' | 'total_tax' | 'reductions' | 'taxable_income';
const METRICS: [Metric, string][] = [['net', 'Refund / due'], ['total_tax', 'Total tax'], ['reductions', 'Deductions'], ['taxable_income', 'Taxable income']];
const FIGURES: [keyof Figures, string][] = [['net', 'Refund (+) / due (−)'], ['total_tax', 'Total tax'], ['reductions', 'Deductions & exclusions'], ['taxable_income', 'Taxable income']];

const signed = (v: number) => `${v > 0 ? '+' : v < 0 ? '−' : ''}${money(Math.abs(v))}`;

function ChangeValue({ c }: { c: Change }) {
  if (c.money) return <><Money value={c.from} /> → <Money value={c.to} /> <span className={n(c.delta) > 0 ? 'text-positive' : 'text-negative'}>({signed(n(c.delta))})</span></>;
  if (c.key.startsWith('missing.')) return <>{c.from === 'missing' && c.to === null ? 'provided' : 'now missing'}</>;
  return <>{c.from ?? '—'} → {c.to ?? '—'}</>;
}

/** How the year's calculation moved over time and which inputs changed between each recalculation. */
export function TaxChanges({ year, unit, refreshKey }: { year: number; unit?: string; refreshKey?: string }) {
  const q = useWsQuery<{ unit_id: string | null; runs: ChangeRun[] }>(['earnings-changes', year, unit, refreshKey], 'earnings/changes', { query: { year, unit } });
  const [metric, setMetric] = useState<Metric>('net');
  const [showAll, setShowAll] = useState(false);
  const label = METRICS.find(([k]) => k === metric)![1];
  const chart = useMemo(() => {
    const runs = q.data?.runs ?? [];
    return { times: runs.map((r) => new Date(r.created_at).getTime()), values: runs.map((r) => n(r.figures[metric])) };
  }, [q.data, metric]);
  return (
    <Card title="How the calculation has changed" subtitle="Every recalculation this year — after new paychecks, synced spending, tax forms or edits — and the inputs that moved it.">
      <Query q={q}>
        {(d) => {
          if (d.runs.length === 0) return <p className="text-sm text-muted">No calculations yet.</p>;
          const latest = d.runs[d.runs.length - 1]!;
          const first = d.runs[0]!;
          const change = n(latest.figures[metric]) - n(first.figures[metric]);
          const log = [...d.runs].reverse().filter((r) => r.changes !== null);
          return (
            <div className="space-y-5">
              <div>
                <Segmented label="Figure" value={metric} onChange={setMetric} options={METRICS} />
                <div className="mt-2">
                  <TrendChart title={`${label} over time`} height={200} legend={false} format={metric === 'net' ? 'signed' : 'money'}
                    summary={`${label} ${metric === 'net' ? signed(n(latest.figures.net)) : money(latest.figures[metric])} now; ${signed(change)} since ${date(first.created_at)}.`}
                    times={chart.times} lines={[{ label, values: chart.values }]} reference={metric === 'net' ? { value: 0, label: 'Break even' } : null} />
                </div>
              </div>
              {log.length === 0 ? <p className="text-sm text-muted">Only one calculation so far; changes appear after the next one.</p> : (
                <ol className="space-y-3">
                  {(showAll ? log : log.slice(0, 5)).map((r) => {
                    const prev = d.runs[d.runs.indexOf(r) - 1]!;
                    const moved = FIGURES.filter(([k]) => Math.abs(n(r.figures[k]) - n(prev.figures[k])) >= 1);
                    return (
                      <li key={r.run_id} className="rounded-lg border border-line p-3">
                        <p className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                          <span><strong>{r.cause}</strong> <span className="text-muted">· {date(r.created_at)} ({relative(r.created_at)})</span></span>
                          {prev.figures.deduction_type !== r.figures.deduction_type && <span className="badge">Switched to {r.figures.deduction_type} deduction</span>}
                        </p>
                        {moved.length > 0 ? (
                          <p className="mt-1 text-sm">
                            {moved.map(([k, l], i) => <span key={k}>{i > 0 && ' · '}{l} {k === 'net' ? signed(n(prev.figures.net)) : money(prev.figures[k])} → <strong>{k === 'net' ? signed(n(r.figures.net)) : money(r.figures[k])}</strong></span>)}
                          </p>
                        ) : <p className="mt-1 text-sm text-muted">Results unchanged.</p>}
                        {r.changes && r.changes.length > 0 && (
                          <details className="mt-2">
                            <summary className="cursor-pointer text-xs text-muted">{r.changes.length + r.more} input{r.changes.length + r.more === 1 ? '' : 's'} changed</summary>
                            <ul className="mt-2 space-y-1 text-sm">
                              {r.changes.map((c) => <li key={c.key} className="flex flex-wrap justify-between gap-2"><span>{c.label}</span><span className="num"><ChangeValue c={c} /></span></li>)}
                              {r.more > 0 && <li className="text-xs text-muted">…and {r.more} more</li>}
                            </ul>
                          </details>
                        )}
                      </li>
                    );
                  })}
                </ol>
              )}
              {log.length > 5 && <button type="button" className="btn-ghost btn-sm" onClick={() => setShowAll(!showAll)}>{showAll ? 'Show fewer' : `Show all ${log.length} changes`}</button>}
            </div>
          );
        }}
      </Query>
    </Card>
  );
}

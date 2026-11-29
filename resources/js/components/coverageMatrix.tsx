import { useState } from 'react';
import { Link } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { money } from '../lib/format';

export type CellStatus = 'covered' | 'partial' | 'gap' | 'review' | 'optional' | 'na';
export interface MatrixCell { status: CellStatus; limit?: string; deductible?: string; text?: string; note?: string; policies?: { id: string; name: string; starts: string | null }[] }
export interface MatrixSection { id: string; label: string; description: string; columns: { id: string; label: string }[]; rows: { id: string; label: string; sublabel: string | null; link: string | null; cells: Record<string, MatrixCell> }[] }
export interface Recommendation { priority: 'high' | 'medium' | 'low'; area: string; title: string; detail: string; subject?: { type: string; id: string; name: string }; policy_id?: string }
export interface CoverageMatrixData { sections: MatrixSection[]; recommendations: Recommendation[]; summary: { covered: number; partial: number; gap: number; review: number }; note: string }

export const STATUS: Record<CellStatus, { label: string; mark: string; cls: string }> = {
  covered: { label: 'Covered', mark: '✓', cls: 'bg-positive/10 text-positive border-positive/25' },
  partial: { label: 'Partial', mark: '◐', cls: 'bg-gold-tint text-warning border-warning/30' },
  gap: { label: 'Gap', mark: '✕', cls: 'bg-negative/10 text-negative border-negative/25' },
  review: { label: 'Confirm', mark: '?', cls: 'bg-info/10 text-info border-info/25' },
  optional: { label: 'Optional', mark: '–', cls: 'bg-sunken/60 text-muted border-line' },
  na: { label: 'n/a', mark: '', cls: 'text-muted/60 border-transparent' },
};

const PRIORITY: Record<Recommendation['priority'], { label: string; cls: string }> = {
  high: { label: 'High', cls: 'bg-negative/10 text-negative' },
  medium: { label: 'Medium', cls: 'bg-gold-tint text-warning' },
  low: { label: 'Low', cls: 'bg-sunken text-ink-soft' },
};

const SUBJECT_PATH: Record<string, string> = { property: 'real-estate', asset: 'assets', person: 'family/people' };

function describe(c: MatrixCell): string {
  return [STATUS[c.status].label, c.limit ? `limit ${money(c.limit)}` : null, c.deductible ? `deductible ${money(c.deductible)}` : null, c.text, c.note,
    c.policies?.length ? `on ${c.policies.map((p) => p.name + (p.starts ? ` (starts ${p.starts})` : '')).join(', ')}` : null].filter(Boolean).join(' · ');
}

function Cell({ c }: { c: MatrixCell }) {
  const s = STATUS[c.status];
  if (c.status === 'na') return <span className="text-xs text-muted/60" aria-label="Not applicable">—</span>;
  const starts = c.policies?.find((p) => p.starts)?.starts;
  return (
    <div className={`min-w-[6.5rem] rounded-md border px-2 py-1 text-left ${s.cls}`} title={describe(c)}>
      <span className="flex items-center gap-1 text-xs font-medium"><span aria-hidden>{s.mark}</span>{c.limit ? <span className="num">{money(c.limit, { compact: true })}</span> : s.label}</span>
      {(c.note || c.text || c.deductible || starts) && (
        <span className="block truncate text-[11px] leading-tight opacity-80">{c.note ?? (starts ? `Starts ${starts}` : c.text ?? `${money(c.deductible!, { compact: true })} ded.`)}</span>
      )}
      <span className="sr-only">{describe(c)}</span>
    </div>
  );
}

export function Legend() {
  return (
    <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-ink-soft" aria-label="Legend">
      {(['covered', 'partial', 'gap', 'review', 'optional'] as CellStatus[]).map((k) => (
        <li key={k} className="flex items-center gap-1.5"><span className={`inline-flex h-4 w-4 items-center justify-center rounded border text-[10px] ${STATUS[k].cls}`} aria-hidden>{STATUS[k].mark}</span>{STATUS[k].label}</li>
      ))}
    </ul>
  );
}

/** One area of the matrix: rows are the homes, vehicles or people it covers; columns the coverages that area needs. */
export function MatrixTable({ s }: { s: MatrixSection }) {
  const { path } = useWorkspace();
  return (
    <section className="card" aria-labelledby={`mx-${s.id}`}>
      <div className="border-b border-line px-5 py-3">
        <h3 id={`mx-${s.id}`} className="text-base">{s.label}</h3>
        <p className="text-xs text-muted">{s.description}</p>
      </div>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">{s.label} coverage</caption>
          <thead><tr><th scope="col" className="min-w-40">{s.rows.length === 1 && !s.rows[0]!.link ? '' : 'Item'}</th>{s.columns.map((c) => <th key={c.id} scope="col" className="whitespace-nowrap">{c.label}</th>)}</tr></thead>
          <tbody>
            {s.rows.map((r) => (
              <tr key={r.id}>
                <th scope="row" className="text-left font-normal">
                  {r.link ? <Link className="link font-medium" to={path(r.link)}>{r.label}</Link> : <span className="font-medium">{r.label}</span>}
                  {r.sublabel && <span className="block text-xs text-muted">{r.sublabel}</span>}
                </th>
                {s.columns.map((c) => <td key={c.id} className="align-top">{r.cells[c.id] ? <Cell c={r.cells[c.id]!} /> : null}</td>)}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  );
}

export function Recommendations({ items }: { items: Recommendation[] }) {
  const { path } = useWorkspace();
  const [area, setArea] = useState('all');
  const [all, setAll] = useState(false);
  const areas = [...new Set(items.map((r) => r.area))];
  const matching = items.filter((r) => area === 'all' || r.area === area);
  const shown = all ? matching : matching.slice(0, 8);
  if (!items.length) return <p className="text-sm text-muted">No gaps found in the coverage on file.</p>;
  return (
    <div className="space-y-3">
      {areas.length > 1 && (
        <div className="flex flex-wrap gap-2" role="group" aria-label="Area">
          {['all', ...areas].map((a) => (
            <button key={a} type="button" aria-pressed={area === a} onClick={() => setArea(a)}
              className={`rounded-full border px-3 py-0.5 text-xs ${area === a ? 'border-pine bg-pine text-white' : 'border-line text-ink-soft hover:border-pine/50'}`}>
              {a === 'all' ? 'All' : a} <span className={area === a ? 'text-white/80' : 'text-muted'}>{a === 'all' ? items.length : items.filter((r) => r.area === a).length}</span>
            </button>
          ))}
        </div>
      )}
      <ul className="divide-y divide-line">
        {shown.map((r, i) => (
          <li key={i} className="flex items-start gap-3 py-2.5">
            <span className={`badge mt-0.5 shrink-0 ${PRIORITY[r.priority].cls}`}>{PRIORITY[r.priority].label}</span>
            <div className="min-w-0 text-sm">
              <p className="font-medium text-ink">{r.title}</p>
              <p className="text-ink-soft">{r.detail}</p>
              <p className="mt-0.5 text-xs text-muted">{r.area}
                {r.subject && SUBJECT_PATH[r.subject.type] && <> · <Link className="link" to={path(`${SUBJECT_PATH[r.subject.type]}/${r.subject.id}`)}>{r.subject.name}</Link></>}
                {r.policy_id && <> · <Link className="link" to={path(`insurance/${r.policy_id}`)}>Open policy</Link></>}</p>
            </div>
          </li>
        ))}
      </ul>
      {matching.length > 8 && <button type="button" className="btn-ghost btn-sm" onClick={() => setAll(!all)}>{all ? 'Show fewer' : `Show all ${matching.length}`}</button>}
    </div>
  );
}

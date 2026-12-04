import { useState } from 'react';
import { Link } from 'react-router';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError } from './ui';
import { money } from '../lib/format';

export type CellStatus = 'covered' | 'partial' | 'gap' | 'review' | 'optional' | 'na';
export interface MatrixCell { status: CellStatus; limit?: string; deductible?: string; text?: string; note?: string; policies?: { id: string; name: string; starts: string | null }[] }
export interface MatrixSection { id: string; label: string; description: string; columns: { id: string; label: string }[]; rows: { id: string; label: string; sublabel: string | null; link: string | null; cells: Record<string, MatrixCell> }[] }
export interface Recommendation { key: string; priority: 'high' | 'medium' | 'low'; area: string; title: string; detail: string; subject?: { type: string; id: string; name: string }; policy_id?: string; note?: string | null }
export interface CoverageMatrixData { sections: MatrixSection[]; recommendations: Recommendation[]; excluded: Recommendation[]; summary: { covered: number; partial: number; gap: number; review: number }; note: string }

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

const SUBJECT_PATH: Record<string, string> = { property: 'real-estate', asset: 'assets', person: 'family/people', entity: 'family/entities' };

function describe(c: MatrixCell): string {
  return [STATUS[c.status].label, c.limit ? `limit ${money(c.limit)}` : null, c.deductible ? `deductible ${money(c.deductible)}` : null, c.text, c.note,
    c.policies?.length ? `on ${c.policies.map((p) => p.name + (p.starts ? ` (starts ${p.starts})` : '')).join(', ')}` : null].filter(Boolean).join(' · ');
}

/** Every cell is the same two-line box (status or limit, then a detail line) so rows and sections line up; hover for the full text. */
function Cell({ c, fill }: { c: MatrixCell; fill?: boolean }) {
  const s = STATUS[c.status];
  const box = `${fill ? 'w-full' : 'w-[7.5rem]'} flex h-11 flex-col justify-center rounded-md border px-2 text-left`;
  if (c.status === 'na') return <div className={`${box} items-center border-dashed border-line/70 text-xs text-muted/60`} aria-label="Not applicable">—</div>;
  const starts = c.policies?.find((p) => p.starts)?.starts;
  const detail = c.note ?? (starts ? `Starts ${starts}` : c.text ?? (c.deductible ? `${money(c.deductible, { compact: true })} ded.` : c.limit ? s.label : null));
  return (
    <div className={`${box} ${s.cls}`} title={describe(c)}>
      <span className="flex items-center gap-1 truncate text-xs font-medium"><span aria-hidden>{s.mark}</span>{c.limit ? <span className="num">{money(c.limit, { compact: true })}</span> : s.label}</span>
      <span className="block truncate text-[11px] leading-tight opacity-80" aria-hidden>{detail ?? '\u00a0'}</span>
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
          <thead><tr><th scope="col" className="w-56 min-w-56">{s.rows.length === 1 && !s.rows[0]!.link ? '' : 'Item'}</th>{s.columns.map((c) => <th key={c.id} scope="col" className="w-[8.5rem] min-w-[8.5rem] whitespace-normal align-bottom leading-tight">{c.label}</th>)}</tr></thead>
          <tbody>
            {s.rows.map((r) => (
              <tr key={r.id}>
                <th scope="row" className="w-56 min-w-56 text-left align-middle font-normal">
                  {r.link ? <Link className="link font-medium" to={path(r.link)}>{r.label}</Link> : <span className="font-medium">{r.label}</span>}
                  {r.sublabel && <span className="block text-xs text-muted">{r.sublabel}</span>}
                </th>
                {s.columns.map((c) => <td key={c.id} className="align-middle"><Cell c={r.cells[c.id] ?? { status: 'na' }} /></td>)}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  );
}

/** A business's row of the coverage matrix and its open recommendations; hidden without insurance access. */
export function EntityCoverage({ entityId, revenue, card, section }: { entityId: string; revenue?: string | number | null; card?: boolean; section?: boolean }) {
  return <SubjectCoverage sectionId="business" subject={{ type: 'entity', id: entityId }} revenue={revenue} card={card} section={section} />;
}

/** One row of the coverage matrix (a home, vehicle, business…) with its open recommendations; hidden without insurance access. */
export function SubjectCoverage({ sectionId, subject, revenue, card, section }: { sectionId: string; subject: { type: string; id: string }; revenue?: string | number | null; card?: boolean; section?: boolean }) {
  const { path } = useWorkspace();
  const q = useWsQuery<CoverageMatrixData>(['insurance-matrix'], 'insurance/matrix', { retry: false });
  const s = q.data?.sections.find((x) => x.id === sectionId);
  const row = s?.rows.find((r) => r.id === subject.id);
  if (!s || !row) return null;
  const recs = q.data!.recommendations.filter((r) => r.subject?.type === subject.type && r.subject.id === subject.id);
  const homeBusiness = row.cells.cyber?.note === 'Home-business endorsement';
  const body = (
    <div className="space-y-3">
      <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
        {s.columns.map((c) => row.cells[c.id] && row.cells[c.id]!.status !== 'na' && (
          <div key={c.id} className="min-w-0"><dt className="mb-1 truncate text-xs text-muted">{c.label}</dt><dd><Cell c={row.cells[c.id]!} fill /></dd></div>
        ))}
      </dl>
      {homeBusiness && revenue != null && Number(revenue) >= 100000 && (
        <p className="rounded-md bg-gold-tint px-3 py-2 text-xs text-warning">Revenue of {money(revenue, { compact: true })} is over the $100,000 home-business limit on the cyber policy; that cover no longer applies. A small-business cyber policy is needed.</p>
      )}
      {recs.length > 0 && (
        <ul className="space-y-1.5 text-sm">
          {recs.map((r) => <li key={r.key} className="flex items-start gap-2"><span className={`badge shrink-0 ${PRIORITY[r.priority].cls}`}>{PRIORITY[r.priority].label}</span><span>{r.title}</span></li>)}
        </ul>
      )}
      <p className="text-xs"><Link className="link" to={path('insurance?tab=coverage')}>Coverage matrix</Link> · <Link className="link" to={path('insurance?tab=recommendations')}>Recommendations</Link></p>
    </div>
  );
  if (section) return <div className="mt-5 border-t border-line pt-4"><h3 className="mb-2 text-sm font-semibold">Insurance</h3>{body}</div>;
  return card ? <Card title="Insurance coverage" className="xl:col-span-2">{body}</Card> : body;
}

export function Recommendations({ items, excluded = [] }: { items: Recommendation[]; excluded?: Recommendation[] }) {
  const { path } = useWorkspace();
  const [area, setArea] = useState('all');
  const [all, setAll] = useState(false);
  const [excluding, setExcluding] = useState<Recommendation | null>(null);
  const [note, setNote] = useState('');
  const [showExcluded, setShowExcluded] = useState(false);
  const cmd = useCommand<{ key: string; note?: string; restore?: boolean }>('insurance/recommendations/exclude');
  const areas = [...new Set(items.map((r) => r.area))];
  const matching = items.filter((r) => area === 'all' || r.area === area);
  const shown = all ? matching : matching.slice(0, 8);
  const about = (r: Recommendation) => (
    <>{r.area}
      {r.subject && SUBJECT_PATH[r.subject.type] && <> · <Link className="link" to={path(`${SUBJECT_PATH[r.subject.type]}/${r.subject.id}`)}>{r.subject.name}</Link></>}
      {r.policy_id && <> · <Link className="link" to={path(`insurance/${r.policy_id}`)}>Open policy</Link></>}</>
  );
  return (
    <div className="space-y-3">
      {!items.length && <p className="text-sm text-muted">No open gaps in the coverage on file.</p>}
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
        {shown.map((r) => (
          <li key={r.key} className="flex items-start gap-3 py-2.5">
            <span className={`badge mt-0.5 shrink-0 ${PRIORITY[r.priority].cls}`}>{PRIORITY[r.priority].label}</span>
            <div className="min-w-0 flex-1 text-sm">
              <p className="font-medium text-ink">{r.title}</p>
              <p className="text-ink-soft">{r.detail}</p>
              <p className="mt-0.5 text-xs text-muted">{about(r)}</p>
            </div>
            <button type="button" className="btn-ghost btn-sm shrink-0" onClick={() => { setNote(''); setExcluding(r); }} aria-label={`Exclude: ${r.title}`}>Exclude</button>
          </li>
        ))}
      </ul>
      {matching.length > 8 && <button type="button" className="btn-ghost btn-sm" onClick={() => setAll(!all)}>{all ? 'Show fewer' : `Show all ${matching.length}`}</button>}
      {excluded.length > 0 && (
        <div className="border-t border-line pt-3">
          <button type="button" className="text-xs text-ink-soft hover:text-ink" aria-expanded={showExcluded} onClick={() => setShowExcluded(!showExcluded)}>
            {showExcluded ? '▾' : '▸'} {excluded.length} excluded
          </button>
          {showExcluded && (
            <ul className="mt-2 divide-y divide-line">
              {excluded.map((r) => (
                <li key={r.key} className="flex items-start gap-3 py-2 text-sm">
                  <div className="min-w-0 flex-1"><p className="text-ink-soft line-through decoration-muted/50">{r.title}</p>
                    <p className="text-xs text-muted">{r.note ? `“${r.note}” · ` : ''}{about(r)}</p></div>
                  <button type="button" className="btn-ghost btn-sm shrink-0" disabled={cmd.isPending} onClick={() => cmd.mutate({ key: r.key, restore: true })}>Restore</button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
      <Dialog open={!!excluding} onClose={() => setExcluding(null)} title="Exclude this recommendation">
        {excluding && (
          <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); cmd.mutate({ key: excluding.key, note: note.trim() || undefined }, { onSuccess: () => setExcluding(null) }); }}>
            <p className="text-sm text-ink-soft">{excluding.title}. It moves to the excluded list for everyone in the household and the matrix shows it as not needed. You can restore it any time.</p>
            <label className="field"><span>Why (optional)</span><input value={note} maxLength={200} onChange={(e) => setNote(e.target.value)} placeholder="e.g. Not in a flood zone; self-insuring" /></label>
            <FormError error={cmd.error} />
            <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={() => setExcluding(null)}>Cancel</button><button className="btn-primary" disabled={cmd.isPending}>Exclude</button></div>
          </form>
        )}
      </Dialog>
    </div>
  );
}

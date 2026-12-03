import { useState, type ReactNode } from 'react';
import { useWsQuery } from '../api/hooks';
import { Card, Empty, Query } from './ui';
import { CardGrid, SectionHeader, ViewToggle, useView } from './resource';
import { color } from './charts';
import { humanize, money } from '../lib/format';

export interface Holdings<T> { type: string; rows: T[]; by_kind: { kind: string; count: number; value: string }[]; totals: Record<string, string | number | null> }

export function useHoldings<T>(type: 'property' | 'asset' | 'liability') {
  return useWsQuery<Holdings<T>>(['holdings', type], `holdings/${type}`);
}

/** Share of the total by kind, as labelled bars (readable without a chart). */
export function KindBreakdown({ title, items, labels = {} }: { title: string; items: Holdings<unknown>['by_kind']; labels?: Record<string, string> }) {
  const total = items.reduce((s, i) => s + Number(i.value), 0);
  return (
    <Card title={title}>
      {items.length === 0 ? <p className="text-sm text-muted">Nothing recorded yet.</p> : (
        <ul className="space-y-3">
          {items.map((i, k) => {
            const share = total ? Number(i.value) / total : 0;
            return (
              <li key={i.kind}>
                <div className="flex items-baseline justify-between gap-3 text-sm">
                  <span>{labels[i.kind] ?? humanize(i.kind)} <span className="text-xs text-muted">· {i.count}</span></span>
                  <span className="num font-medium">{money(i.value, { compact: true })} <span className="text-xs font-normal text-muted">{Math.round(share * 100)}%</span></span>
                </div>
                <div className="mt-1 h-1.5 rounded-full bg-sunken" aria-hidden><div className="h-1.5 rounded-full" style={{ width: `${Math.max(share * 100, 1)}%`, background: color(k) }} /></div>
              </li>
            );
          })}
        </ul>
      )}
    </Card>
  );
}

/** Loan-to-value bar: green under 60%, gold to 80%, red above. `basis` notes a value that isn't a valuation (e.g. "at cost"). */
export function LtvBar({ ltv, basis }: { ltv: string | number | null; basis?: string | null }) {
  if (ltv == null) return null;
  const v = Number(ltv);
  const tone = v > 0.8 ? 'bg-negative' : v > 0.6 ? 'bg-gold' : 'bg-positive';
  const label = `Loan to value${basis ? ` (${basis})` : ''}`;
  return (
    <div>
      <div className="flex justify-between text-xs"><span className="text-muted">{label}</span><span className="num">{Math.round(v * 100)}%</span></div>
      <div className="mt-1 h-1.5 rounded-full bg-sunken" role="img" aria-label={`${label} ${Math.round(v * 100)}%`}><div className={`h-1.5 rounded-full ${tone}`} style={{ width: `${Math.min(v * 100, 100)}%` }} /></div>
    </div>
  );
}

export interface Column<T> { label: string; render: (r: T) => ReactNode; align?: 'right' }

/** The main list on an overview page: Cards | Table (remembered), ended records hidden unless asked for, click to open. */
export function OverviewList<T extends { id: string; name: string; status: string }>({ viewKey, title, description, q, active, card, columns, onOpen, onAdd, addLabel, endedLabel = 'Show sold' }: {
  viewKey: string; title: string; description?: ReactNode; q: ReturnType<typeof useHoldings<T>>; active: (r: T) => boolean;
  card: (r: T) => ReactNode; columns: Column<T>[]; onOpen: (r: T) => void; onAdd?: () => void; addLabel: string; endedLabel?: string;
}) {
  const [view, setView] = useView(viewKey, 'cards');
  const [ended, setEnded] = useState(false);
  return (
    <section className="card">
      <SectionHeader title={title} description={description}>
        <label className="flex items-center gap-1.5 text-xs text-ink-soft"><input type="checkbox" checked={ended} onChange={(e) => setEnded(e.target.checked)} />{endedLabel}</label>
        <ViewToggle label={`${title} view`} view={view} onChange={setView} />
        {onAdd && <button className="btn-primary btn-sm" onClick={onAdd}>Add</button>}
      </SectionHeader>
      <div className="card-pad">
        <Query q={q}>
          {(d) => {
            const rows = d.rows.filter((r) => ended || active(r));
            const hidden = d.rows.length - rows.length;
            if (!rows.length) return <Empty title={`No ${title.toLowerCase()} yet`} action={onAdd ? <button className="btn-primary" onClick={onAdd}>{addLabel}</button> : undefined}>{hidden ? `${hidden} hidden.` : 'Add the first one to get started.'}</Empty>;
            return (
              <>
                {view === 'cards' ? <CardGrid items={rows} card={card} onOpen={onOpen} openLabel={(r) => `Open ${r.name}`} onAdd={onAdd} addLabel={addLabel} /> : (
                  <div className="table-wrap">
                    <table className="data-table">
                      <caption className="sr-only">{title}</caption>
                      <thead><tr>{columns.map((c) => <th key={c.label} className={c.align === 'right' ? 'text-right' : ''}>{c.label}</th>)}</tr></thead>
                      <tbody>{rows.map((r) => (
                        <tr key={r.id} className="cursor-pointer hover:bg-sunken/40" tabIndex={0} onClick={() => onOpen(r)} onKeyDown={(e) => { if (e.key === 'Enter') onOpen(r); }}>
                          {columns.map((c) => <td key={c.label} className={c.align === 'right' ? 'text-right' : ''}>{c.render(r)}</td>)}
                        </tr>
                      ))}</tbody>
                    </table>
                  </div>
                )}
                {!ended && hidden > 0 && <p className="mt-3 text-xs text-muted">{hidden} hidden ({endedLabel.replace(/^Show /, '')}).</p>}
              </>
            );
          }}
        </Query>
      </div>
    </section>
  );
}

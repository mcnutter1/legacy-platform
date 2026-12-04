import { useEffect, useId, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { useCommand, useResourceList, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { today } from '../lib/format';
import { Dialog, FormError, Money } from './ui';

const KEY = (ws: string) => `legacy:owners:${ws}`;

/** Selected owners for summary pages (empty = the whole family); kept in the URL and remembered across pages. */
export function useOwners(): [string[], (ids: string[]) => void] {
  const { id: ws } = useWorkspace();
  const [params, setParams] = useSearchParams();
  const fromUrl = params.get('owners');
  const [ids, setIds] = useState<string[]>(() => (fromUrl ?? localStorage.getItem(KEY(ws)) ?? '').split(',').filter(Boolean));
  useEffect(() => { if (fromUrl != null) setIds(fromUrl.split(',').filter(Boolean)); }, [fromUrl]);
  const set = (next: string[]) => {
    setIds(next);
    localStorage.setItem(KEY(ws), next.join(','));
    const p = new URLSearchParams(params);
    if (next.length) p.set('owners', next.join(',')); else p.delete('owners');
    setParams(p, { replace: true });
  };
  return [ids, set];
}

interface Person { id: string; name: string; birth_date?: string | null }

/**
 * Standard scope controls for summary pages, placed in PageHeader `actions`:
 * an optional as-of date followed by the ownership dropdown.
 */
export function ScopeControls({ asOf, onAsOf, owners, onOwners, assumed }: {
  asOf?: string; onAsOf?: (d: string) => void; owners: string[]; onOwners: (ids: string[]) => void; assumed?: number;
}) {
  return (
    <div className="flex w-full flex-nowrap items-end justify-between gap-2 sm:w-auto sm:justify-end">
      {asOf !== undefined && onAsOf && (
        <label className="field w-40 shrink-0"><span className="sr-only">As of</span>
          <input type="date" value={asOf} max={today()} onChange={(e) => e.target.value && onAsOf(e.target.value)} /></label>
      )}
      <div className="ml-auto shrink-0"><OwnerScope value={owners} onChange={onOwners} assumed={assumed} /></div>
    </div>
  );
}

const first = (name: string) => name.split(' ')[0] ?? name;

/** Ownership dropdown: everyone checked is the family view; uncheck people to see the others' share. */
export function OwnerScope({ value, onChange, assumed = 0 }: { value: string[]; onChange: (ids: string[]) => void; assumed?: number }) {
  const people = useResourceList('persons', { limit: 100 });
  const [open, setOpen] = useState(false);
  const [edit, setEdit] = useState(false);
  const root = useRef<HTMLDivElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);
  const panelId = useId();
  const list: Person[] = (people.data?.data ?? []).map((p) => ({ id: String(p.id), name: String(p._title ?? p.display_name ?? ''), birth_date: p.birth_date as string | null }));
  const valid = value.filter((id) => list.some((p) => p.id === id));
  const everyone = !valid.length || valid.length === list.length;
  const checked = (id: string) => everyone || valid.includes(id);
  const set = (ids: string[]) => onChange(ids.length === list.length ? [] : ids);
  const toggle = (id: string) => {
    const current = everyone ? list.map((p) => p.id) : valid;
    const next = current.includes(id) ? current.filter((x) => x !== id) : [...current, id];
    if (next.length) set(next);
  };

  useEffect(() => {
    if (!open) return;
    const away = (e: MouseEvent) => { if (!root.current?.contains(e.target as Node)) setOpen(false); };
    const esc = (e: KeyboardEvent) => { if (e.key === 'Escape') { setOpen(false); trigger.current?.focus(); } };
    document.addEventListener('mousedown', away);
    document.addEventListener('keydown', esc);
    return () => { document.removeEventListener('mousedown', away); document.removeEventListener('keydown', esc); };
  }, [open]);

  if (list.length < 2) return null;
  const names = list.filter((p) => checked(p.id)).map((p) => first(p.name));
  const label = everyone ? 'Family' : names.length <= 2 ? names.join(' & ') : `${names.length} people`;
  return (
    <div className="dropdown" ref={root}>
      <button ref={trigger} type="button" className="dropdown-trigger" aria-haspopup="true" aria-expanded={open} aria-controls={panelId}
        aria-label={`Whose wealth: ${everyone ? 'whole family' : names.join(', ')}`} onClick={() => setOpen((o) => !o)}>
        <span className="flex min-w-0 items-center gap-2">
          <span aria-hidden className="text-muted">{everyone ? '◎' : '◐'}</span>
          <span className="truncate">{label}</span>
          {!everyone && assumed > 0 && <span aria-hidden className="h-1.5 w-1.5 shrink-0 rounded-full bg-gold" title={`${assumed} without a recorded owner`} />}
        </span>
      </button>
      {open && (
        <div id={panelId} className="dropdown-panel">
          <fieldset className="py-1">
            <legend className="sr-only">Whose wealth to show</legend>
            <label className="dropdown-option font-medium">
              <input type="checkbox" checked={everyone} ref={(el) => { if (el) el.indeterminate = !everyone; }} onChange={() => onChange([])} />
              <span className="flex-1">Family</span><span className="text-xs font-normal text-muted">everyone</span>
            </label>
            <div className="mx-4 border-t border-line" />
            {list.map((p) => (
              <div key={p.id} className="group flex items-center">
                <label className="dropdown-option flex-1">
                  <input type="checkbox" checked={checked(p.id)} onChange={() => toggle(p.id)} />
                  <span className="truncate">{p.name}</span>
                </label>
                <button type="button" className="mr-2 rounded px-2 py-1 text-xs text-pine opacity-0 hover:bg-sunken focus:opacity-100 group-hover:opacity-100"
                  onClick={() => { set([p.id]); setOpen(false); }} aria-label={`Only ${p.name}`}>Only</button>
              </div>
            ))}
          </fieldset>
          <div className="dropdown-footer space-y-1">
            {!everyone && assumed > 0 && <p>{assumed} item{assumed === 1 ? '' : 's'} without a recorded owner {assumed === 1 ? 'is' : 'are'} split evenly between the adults.</p>}
            <button type="button" className="link" onClick={() => { setOpen(false); setEdit(true); }}>Who owns what…</button>
          </div>
        </div>
      )}
      {edit && <OwnershipDialog people={list} onClose={() => setEdit(false)} />}
    </div>
  );
}

interface Item { type: string; id: string; label: string; category: string; section: string; value: string; owners: { person_id: string; fraction: number }[]; source: 'recorded' | 'account' | 'none' }

function OwnershipDialog({ people, onClose }: { people: Person[]; onClose: () => void }) {
  return (
    <Dialog open onClose={onClose} title="Who owns what" wide>
      <div className="space-y-3 px-6 py-4">
        <OwnershipEditor people={people} />
        <div className="flex justify-end"><button className="btn-primary" onClick={onClose}>Done</button></div>
      </div>
    </Dialog>
  );
}

/** A summary caveat; the missing-owner one links to the list of items without a recorded owner. */
export function IssueText({ issue }: { issue: { code?: string; message: string } }) {
  const { path } = useWorkspace();
  return (
    <>
      {issue.message}
      {issue.code === 'ownership_assumed' && <> <Link className="link whitespace-nowrap" to={path('family?view=ownership')}>Set owners →</Link></>}
    </>
  );
}

/** Set the owner of each item in net worth: one person or joint; unowned items are split between the adults. */
export function OwnershipEditor({ people: given }: { people?: Person[] }) {
  const persons = useResourceList('persons', { limit: 100 }, !given);
  const people: Person[] = given ?? (persons.data?.data ?? []).map((p) => ({ id: String(p.id), name: String(p._title ?? p.display_name ?? ''), birth_date: p.birth_date as string | null }));
  const items = useWsQuery<Item[]>(['ownership-items'], 'ownership/items');
  const assign = useCommand<{ subject_type: string; subject_id: string; owners: { person_id: string; fraction: number }[] }>('ownership/assign');
  const [onlyMissing, setOnlyMissing] = useState(true);
  const adults = people.filter((p) => !p.birth_date || new Date().getFullYear() - Number(p.birth_date.slice(0, 4)) >= 18);
  const options: { key: string; label: string; owners: { person_id: string; fraction: number }[] }[] = [
    ...people.map((p) => ({ key: p.id, label: p.name, owners: [{ person_id: p.id, fraction: 1 }] })),
    ...(adults.length === 2 ? [{ key: 'joint', label: `Joint (${adults.map((a) => a.name.split(' ')[0]).join(' & ')}, 50/50)`, owners: adults.map((a) => ({ person_id: a.id, fraction: 0.5 })) }] : []),
  ];
  const keyOf = (i: Item) => {
    if (!i.owners.length) return '';
    if (i.owners.length === 1) return i.owners[0]!.person_id;
    return adults.length === 2 && i.owners.length === 2 && i.owners.every((o) => adults.some((a) => a.id === o.person_id) && Math.abs(o.fraction - 0.5) < 0.001) ? 'joint' : 'custom';
  };
  const rows = (items.data ?? []).filter((i) => !onlyMissing || i.source === 'none');
  return (
    <div className="space-y-3 text-sm">
      <p className="text-ink-soft">Ownership decides each person's share on Net worth and Investments. Anything without an owner is split evenly between the adults until you set it. This records legal title; it doesn't change the account itself.</p>
      <label className="flex items-center gap-2"><input type="checkbox" checked={onlyMissing} onChange={(e) => setOnlyMissing(e.target.checked)} /> Only items without a recorded owner ({(items.data ?? []).filter((i) => i.source === 'none').length})</label>
      <FormError error={assign.error} />
      <div className="max-h-[55vh] overflow-y-auto rounded-lg border border-line">
        <table className="data-table text-sm">
          <thead className="sticky top-0 bg-surface"><tr><th>Item</th><th className="text-right">Value</th><th>Owner</th></tr></thead>
          <tbody>{rows.map((i) => (
            <tr key={i.type + i.id}>
              <td>{i.label}<span className="block text-xs text-muted">{i.category}{i.source === 'account' ? ' · owner from the account' : ''}</span></td>
              <td className="text-right"><Money value={i.section === 'liabilities' ? -Number(i.value) : i.value} /></td>
              <td><select aria-label={`Owner of ${i.label}`} value={keyOf(i)} disabled={assign.isPending}
                onChange={(e) => { const o = options.find((x) => x.key === e.target.value); if (o) assign.mutate({ subject_type: i.type, subject_id: i.id, owners: o.owners }); }}>
                <option value="" disabled>Not recorded</option>{keyOf(i) === 'custom' && <option value="custom" disabled>Custom split</option>}
                {options.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}</select></td>
            </tr>
          ))}</tbody>
        </table>
        {!rows.length && <p className="px-4 py-6 text-center text-muted">{items.isLoading ? 'Loading…' : 'Every item has an owner.'}</p>}
      </div>
    </div>
  );
}

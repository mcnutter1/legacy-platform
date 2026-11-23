import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
import { useCommand, useResourceList, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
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

/** Family / individual picker: "Family" shows everything; pick one or more people to see their share. */
export function OwnerScope({ value, onChange, assumed = 0 }: { value: string[]; onChange: (ids: string[]) => void; assumed?: number }) {
  const people = useResourceList('persons', { limit: 100 });
  const [edit, setEdit] = useState(false);
  const list: Person[] = (people.data?.data ?? []).map((p) => ({ id: String(p.id), name: String(p._title ?? p.display_name ?? ''), birth_date: p.birth_date as string | null }));
  const valid = value.filter((id) => list.some((p) => p.id === id));
  const everyone = !valid.length || valid.length === list.length;
  const toggle = (id: string) => {
    const next = everyone ? [id] : valid.includes(id) ? valid.filter((x) => x !== id) : [...valid, id];
    onChange(next.length === list.length ? [] : next);
  };
  const chip = (on: boolean) => `rounded-full border px-3 py-1 text-xs transition ${on ? 'border-pine bg-pine text-white' : 'border-line bg-surface text-ink-soft hover:border-pine/50'}`;
  if (list.length < 2) return null;
  return (
    <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Whose wealth">
      <button className={chip(everyone)} aria-pressed={everyone} onClick={() => onChange([])}>Family</button>
      {list.map((p) => <button key={p.id} className={chip(!everyone && valid.includes(p.id))} aria-pressed={!everyone && valid.includes(p.id)} onClick={() => toggle(p.id)}>{p.name.split(' ')[0]}</button>)}
      {!everyone && assumed > 0 && <button className="link text-xs" onClick={() => setEdit(true)}>{assumed} without a recorded owner · set owners</button>}
      {everyone && <button className="link text-xs text-muted" onClick={() => setEdit(true)}>Who owns what</button>}
      {edit && <OwnershipDialog people={list} onClose={() => setEdit(false)} />}
    </div>
  );
}

interface Item { type: string; id: string; label: string; category: string; section: string; value: string; owners: { person_id: string; fraction: number }[]; source: 'recorded' | 'account' | 'none' }

function OwnershipDialog({ people, onClose }: { people: Person[]; onClose: () => void }) {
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
    <Dialog open onClose={onClose} title="Who owns what" wide>
      <div className="space-y-3 px-6 py-4 text-sm">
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
        <div className="flex justify-end"><button className="btn-primary" onClick={onClose}>Done</button></div>
      </div>
    </Dialog>
  );
}

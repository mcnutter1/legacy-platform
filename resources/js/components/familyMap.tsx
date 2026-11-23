import { useState, type FormEvent, type ReactElement } from 'react';
import { Link } from 'react-router';
import { useArchiveResource, useCommand } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Dialog, FormError } from './ui';
import { Avatar } from './people';
import { COUPLE, PARENT, layoutFamily, type MapEdge } from '../lib/familyLayout';
import { humanize } from '../lib/format';

export interface MapNode { id: string; name: string; birth_date: string | null; age: number | null; stage: string; expired?: number; expiring?: number }
export interface Edge extends MapEdge { edit_version: number; stored_kind: string }

const W = 188, H = 76, GX = 40, GY = 92;
const first = (n: string) => n.split(' ')[0] ?? n;

/** "Riley is Alex's child" for any edge. */
export function describe(e: Edge, name: (id: string) => string) {
  if (PARENT.has(e.kind)) return `${name(e.from)} is ${first(name(e.to))}'s ${humanize(e.kind).toLowerCase()}`;
  if (e.kind === 'grandparent') return `${name(e.from)} is ${first(name(e.to))}'s grandparent`;
  return `${name(e.from)} and ${name(e.to)}: ${humanize(e.kind).toLowerCase()}${e.current ? '' : ' (past)'}`;
}

/** Generational family tree: couples side by side, children under their parents. */
export function FamilyMap({ people, edges, onAdd }: { people: MapNode[]; edges: Edge[]; onAdd: (anchorId: string) => void }) {
  const { path } = useWorkspace();
  const L = layoutFamily(people, edges);
  const byId = Object.fromEntries(people.map((p) => [p.id, p]));
  const width = Math.max(560, ...L.rows.map((r) => r.length * W + (r.length - 1) * GX));
  const xy: Record<string, { x: number; y: number }> = {};
  L.rows.forEach((row, g) => {
    const start = (width - (row.length * W + (row.length - 1) * GX)) / 2;
    row.forEach((id, i) => { xy[id] = { x: start + i * (W + GX), y: g * (H + GY) }; });
  });
  const height = Math.max(H, L.rows.length * (H + GY) - GY);
  const cx = (id: string) => xy[id]!.x + W / 2;
  const lines: ReactElement[] = [];
  for (const e of edges) {
    const a = xy[e.from], b = xy[e.to];
    if (!a || !b) continue;
    if ((COUPLE.has(e.kind) || e.kind === 'former_spouse') && a.y === b.y) {
      const [l, r] = a.x < b.x ? [a, b] : [b, a];
      lines.push(<line key={e.id} x1={l.x + W} x2={r.x} y1={a.y + H / 2} y2={a.y + H / 2} stroke="#a8823a" strokeWidth={2.5} strokeDasharray={e.kind === 'former_spouse' || !e.current ? '5 4' : undefined} />);
    } else if (e.kind === 'grandparent') {
      lines.push(<path key={e.id} d={`M${cx(e.from)},${a.y + H} C${cx(e.from)},${a.y + H + GY} ${cx(e.to)},${b.y - GY} ${cx(e.to)},${b.y}`} fill="none" stroke="#6b716c" strokeDasharray="3 4" />);
    } else if (!PARENT.has(e.kind)) {
      const top = Math.min(a.y, b.y) - 14;
      lines.push(<path key={e.id} d={`M${cx(e.from)},${a.y} Q${(cx(e.from) + cx(e.to)) / 2},${top} ${cx(e.to)},${b.y}`} fill="none" stroke="#6b716c" strokeDasharray="2 4" />);
    }
  }
  L.units.forEach((u, i) => {
    const ps = u.parents.filter((p) => xy[p]), ks = u.children.filter((c) => xy[c]);
    if (!ps.length || !ks.length) return;
    const couple = ps.length === 2 && xy[ps[0]!]!.y === xy[ps[1]!]!.y;
    const px = ps.reduce((t, p) => t + cx(p), 0) / ps.length;
    const py = couple ? xy[ps[0]!]!.y + H / 2 : Math.max(...ps.map((p) => xy[p]!.y)) + H;
    const top = Math.min(...ks.map((k) => xy[k]!.y));
    const mid = top - GY / 2;
    const xs = ks.map(cx);
    lines.push(<path key={`u${i}`} d={`M${px},${py} V${mid} M${Math.min(px, ...xs)},${mid} H${Math.max(px, ...xs)} ${xs.map((x, k) => `M${x},${mid} V${xy[ks[k]!]!.y}`).join(' ')}`} fill="none" stroke="#1f3a33" strokeOpacity={0.55} strokeWidth={1.75} />);
  });
  const node = (id: string, style?: React.CSSProperties) => {
    const p = byId[id]!;
    return (
      <div key={id} className="group absolute" style={style ?? { left: xy[id]!.x, top: xy[id]!.y, width: W, height: H }}>
        <Link to={path(`family/people/${id}`)} className="flex h-full items-center gap-2.5 rounded-xl border border-line bg-surface px-3 shadow-sm transition hover:border-pine/50 hover:shadow">
          <Avatar name={p.name} stage={p.stage} />
          <span className="min-w-0"><span className="block truncate text-sm font-medium">{p.name}</span>
            <span className="block text-xs text-muted">{p.age != null ? `${p.age}` : 'Age not set'}{p.expired ? ' · ID expired' : p.expiring ? ' · renew ID' : ''}</span></span>
        </Link>
        <button type="button" onClick={() => onAdd(id)} aria-label={`Add a relative to ${p.name}`} title="Add a relative"
          className="absolute -right-2 -top-2 flex h-6 w-6 items-center justify-center rounded-full bg-pine text-sm text-white opacity-0 shadow transition focus:opacity-100 group-hover:opacity-100">+</button>
      </div>
    );
  };
  return (
    <div className="space-y-4">
      {L.rows.length > 0 ? (
        <div className="overflow-x-auto rounded-xl bg-sunken/40 p-6">
          <div className="relative mx-auto" style={{ width, height }} role="img" aria-label="Family tree">
            <svg className="absolute inset-0" width={width} height={height} aria-hidden>{lines}</svg>
            {L.rows.flat().map((id) => node(id))}
          </div>
        </div>
      ) : <p className="text-sm text-muted">No relationships yet. Use the + on anyone below to add a spouse, child or parent.</p>}
      {L.loose.length > 0 && (
        <div>
          <p className="eyebrow mb-2">Not linked yet</p>
          <div className="flex flex-wrap gap-4">{L.loose.map((id) => <div key={id} className="relative" style={{ width: W, height: H }}>{node(id, { left: 0, top: 0, width: W, height: H })}</div>)}</div>
        </div>
      )}
      <ul className="flex flex-wrap gap-4 text-xs text-ink-soft">
        <li className="flex items-center gap-1"><span className="inline-block w-5 border-t-2 border-gold" />Spouse or partner</li>
        <li className="flex items-center gap-1"><span className="inline-block w-5 border-t-2 border-pine/60" />Parent and child</li>
        <li className="flex items-center gap-1"><span className="inline-block w-5 border-t border-dashed border-muted" />Grandparent, sibling, other</li>
      </ul>
    </div>
  );
}

/** The relationships as sentences, each removable. */
export function RelationshipList({ edges, name }: { edges: Edge[]; name: (id: string) => string }) {
  const remove = useArchiveResource('relationships');
  return (
    <ul className="divide-y divide-line">{edges.map((e) => (
      <li key={e.id} className="flex items-center gap-3 py-2 text-sm">
        <span className="flex-1">{describe(e, name)}</span>
        <button type="button" className="link text-xs text-negative" disabled={remove.isPending} onClick={() => { if (confirm(`Remove: ${describe(e, name)}?`)) remove.mutate({ id: e.id, version: e.edit_version }); }}>Remove</button>
      </li>
    ))}</ul>
  );
}

const RELATIONS: [string, string][] = [['spouse', 'Spouse'], ['domestic_partner', 'Partner'], ['child', 'Child'], ['parent', 'Parent'], ['sibling', 'Sibling'], ['grandchild', 'Grandchild'],
  ['grandparent', 'Grandparent'], ['stepchild', 'Stepchild'], ['stepparent', 'Stepparent'], ['in_law', 'In-law'], ['guardian', 'Guardian'], ['ward', 'Ward'], ['former_spouse', 'Former spouse'], ['other', 'Other']];

/** Add a spouse, child, parent or other relative to someone, as a new person or one already in the family. */
export function AddRelativeDialog({ anchor, people, edges, onClose }: { anchor: MapNode; people: MapNode[]; edges: Edge[]; onClose: () => void }) {
  const add = useCommand<Record<string, unknown>, { person_id: string; created: boolean; relationships: number }>('family/relatives');
  const [relation, setRelation] = useState('child');
  const [who, setWho] = useState<'new' | 'existing'>('new');
  const [existing, setExisting] = useState('');
  const [form, setForm] = useState({ display_name: '', birth_date: '', email: '' });
  const partners = edges.filter((e) => COUPLE.has(e.kind) && e.current && (e.from === anchor.id || e.to === anchor.id)).map((e) => (e.from === anchor.id ? e.to : e.from));
  const siblings = edges.filter((e) => e.kind === 'sibling' && (e.from === anchor.id || e.to === anchor.id)).map((e) => (e.from === anchor.id ? e.to : e.from));
  const coIds = relation === 'child' ? partners : relation === 'parent' ? siblings : [];
  const [also, setAlso] = useState<Record<string, boolean>>({});
  const name = (id: string) => people.find((p) => p.id === id)?.name ?? '';
  const otherName = who === 'new' ? form.display_name || 'They' : name(existing) || 'They';
  const label = RELATIONS.find(([k]) => k === relation)![1].toLowerCase();
  const submit = (e: FormEvent) => {
    e.preventDefault();
    add.mutate({ anchor_id: anchor.id, relation, ...(who === 'new' ? { person: { display_name: form.display_name, birth_date: form.birth_date || null, email: form.email || null } } : { person_id: existing }),
      also_ids: coIds.filter((id) => also[id] ?? true) }, { onSuccess: onClose });
  };
  return (
    <Dialog open onClose={onClose} title={`Add a relative to ${anchor.name}`} wide>
      <form onSubmit={submit} className="space-y-5">
        <fieldset>
          <legend className="mb-2 text-sm font-medium text-ink-soft">Relationship to {first(anchor.name)}</legend>
          <div className="flex flex-wrap gap-2">{RELATIONS.map(([k, l]) => (
            <button key={k} type="button" aria-pressed={relation === k} onClick={() => setRelation(k)}
              className={`rounded-full border px-3 py-1.5 text-sm transition ${relation === k ? 'border-pine bg-pine text-white' : 'border-line-strong bg-surface hover:border-pine/60'}`}>{l}</button>
          ))}</div>
        </fieldset>
        <fieldset>
          <legend className="mb-2 text-sm font-medium text-ink-soft">Who</legend>
          <div className="inline-flex rounded-lg border border-line p-0.5" role="group">
            {(['new', 'existing'] as const).map((k) => <button key={k} type="button" aria-pressed={who === k} onClick={() => setWho(k)} className={`rounded-md px-3 py-1 text-sm ${who === k ? 'bg-pine text-white' : 'text-ink-soft'}`}>{k === 'new' ? 'Someone new' : 'Already in the family'}</button>)}
          </div>
          {who === 'new' ? (
            <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
              <label className="field sm:col-span-1"><span>Name *</span><input value={form.display_name} onChange={(e) => setForm({ ...form, display_name: e.target.value })} required autoFocus /></label>
              <label className="field"><span>Birth date</span><input type="date" value={form.birth_date} onChange={(e) => setForm({ ...form, birth_date: e.target.value })} /></label>
              <label className="field"><span>Email</span><input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} /></label>
            </div>
          ) : (
            <label className="field mt-3"><span>Person</span><select value={existing} onChange={(e) => setExisting(e.target.value)} required>
              <option value="">— Select —</option>{people.filter((p) => p.id !== anchor.id).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
          )}
        </fieldset>
        {coIds.length > 0 && (
          <fieldset className="space-y-1">
            <legend className="mb-1 text-sm font-medium text-ink-soft">Also</legend>
            {coIds.map((id) => <label key={id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={also[id] ?? true} onChange={(e) => setAlso({ ...also, [id]: e.target.checked })} />
              {relation === 'child' ? `${first(name(id))}'s child too` : `${first(name(id))}'s parent too`}</label>)}
          </fieldset>
        )}
        <p className="rounded-lg bg-sunken/60 px-3 py-2 text-sm">{otherName} is {first(anchor.name)}'s {label}{coIds.some((id) => also[id] ?? true) ? ` (and ${coIds.filter((id) => also[id] ?? true).map((id) => first(name(id))).join(' & ')}'s)` : ''}.</p>
        <FormError error={add.error} />
        <div className="flex justify-end gap-2 border-t border-line pt-4">
          <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
          <button className="btn-primary" disabled={add.isPending}>{add.isPending ? 'Adding…' : 'Add relative'}</button>
        </div>
      </form>
    </Dialog>
  );
}

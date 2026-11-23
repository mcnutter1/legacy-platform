import { useState } from 'react';
import { Link } from 'react-router';
import { useArchiveResource, useResourceList, useSaveResource, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Empty, FormError, Query } from './ui';
import { ResourceForm, useMetaFor } from './resource';
import { Avatar } from './people';
import { humanize } from '../lib/format';

interface Person { id: string; name: string; stage: string }
const ROLES = ['head', 'spouse', 'dependent', 'member'];

/** Households as cards: address and who lives there, with members added or removed in place. */
export function Households({ people }: { people: Person[] }) {
  const { path } = useWorkspace();
  const hh = useResourceList('households', { limit: 50, full: 1 });
  const members = useResourceList('household_members', { limit: 500 });
  const meta = useMetaFor('households');
  const save = useSaveResource('household_members');
  const remove = useArchiveResource('household_members');
  const [edit, setEdit] = useState<AnyRecord | 'new' | null>(null);
  const [pick, setPick] = useState<Record<string, { person: string; role: string }>>({});
  const today = new Date().toISOString().slice(0, 10);
  const name = (id: string) => people.find((p) => p.id === id);
  return (
    <div className="space-y-4">
      <div className="flex justify-end"><button className="btn-primary btn-sm" onClick={() => setEdit('new')}>Add household</button></div>
      <Query q={hh} empty={<Empty title="No households yet" action={<button className="btn-primary" onClick={() => setEdit('new')}>Add household</button>}>A household is where people live together: its address is used for residency, mail and the emergency binder.</Empty>}>{(list) => (
        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">{list.data.map((h) => {
          const mine = (members.data?.data ?? []).filter((m) => m.household_id === h.id && (!m.effective_to || String(m.effective_to) >= today));
          const free = people.filter((p) => !mine.some((m) => m.person_id === p.id));
          const sel = pick[h.id] ?? { person: '', role: 'member' };
          const addr = (h._redacted ?? []).includes('address_line') ? '•••' : h.address_line ? String(h.address_line) : null;
          return (
            <Card key={h.id} title={String(h.name)} subtitle={[addr, [h.city, h.state].filter(Boolean).join(', '), h.postal_code].filter(Boolean).join(' · ') || 'No address'}
              actions={<button className="btn-ghost btn-sm" onClick={() => setEdit(h)}>Edit</button>}>
              {mine.length ? <ul className="flex flex-wrap gap-2">{mine.map((m) => {
                const p = name(String(m.person_id));
                return (
                  <li key={m.id} className="flex items-center gap-2 rounded-full border border-line bg-surface py-1 pl-1 pr-2 text-sm">
                    {p && <Avatar name={p.name} stage={p.stage} />}
                    <Link className="hover:underline" to={path(`family/people/${m.person_id}`)}>{p?.name ?? 'Restricted'}</Link>
                    <span className="text-xs text-muted">{humanize(String(m.role ?? 'member'))}</span>
                    <button type="button" className="text-muted hover:text-negative" aria-label={`Remove ${p?.name ?? 'member'} from ${String(h.name)}`} onClick={() => remove.mutate({ id: m.id, version: Number(m.edit_version) })}>×</button>
                  </li>
                );
              })}</ul> : <p className="text-sm text-muted">No one added yet.</p>}
              {free.length > 0 && (
                <form className="mt-4 flex flex-wrap items-end gap-2 border-t border-line pt-3" onSubmit={(e) => { e.preventDefault(); save.mutate({ data: { scope_id: h.scope_id, household_id: h.id, person_id: sel.person, role: sel.role } }, { onSuccess: () => setPick({ ...pick, [h.id]: { person: '', role: 'member' } }) }); }}>
                  <label className="field min-w-40 flex-1"><span>Add someone</span><select value={sel.person} onChange={(e) => setPick({ ...pick, [h.id]: { ...sel, person: e.target.value } })} required>
                    <option value="">— Select —</option>{free.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
                  <label className="field"><span>Role</span><select value={sel.role} onChange={(e) => setPick({ ...pick, [h.id]: { ...sel, role: e.target.value } })}>{ROLES.map((r) => <option key={r} value={r}>{humanize(r)}</option>)}</select></label>
                  <button className="btn-secondary" disabled={!sel.person || save.isPending}>Add</button>
                </form>
              )}
            </Card>
          );
        })}</div>
      )}</Query>
      <FormError error={save.error ?? remove.error} />
      <Dialog open={!!edit} onClose={() => setEdit(null)} title={edit === 'new' ? 'Add household' : 'Edit household'} wide>
        {meta && edit && <ResourceForm meta={meta} record={edit === 'new' ? undefined : edit} onSaved={() => setEdit(null)} onCancel={() => setEdit(null)} />}
      </Dialog>
    </div>
  );
}

interface ContactUse { id: string; name: string; kind: string; organization: string | null; emergency: boolean; edit_version: number; used_by: { label: string; link: string }[] }
const kindLabel = (k: string) => (k === 'cpa' ? 'CPA' : humanize(k));

/** Advisors, professionals and emergency contacts grouped by role, with where each one is named. */
export function Advisors() {
  const { path } = useWorkspace();
  const q = useWsQuery<ContactUse[]>(['family-contacts'], 'family/contacts');
  const details = useResourceList('contacts', { limit: 300, full: 1 });
  const meta = useMetaFor('contacts');
  const [edit, setEdit] = useState<AnyRecord | 'new' | null>(null);
  const [kind, setKind] = useState('all');
  return (
    <div className="space-y-4">
      <Query q={q}>{(rows) => {
        const kinds = [...new Set(rows.map((r) => r.kind))];
        const shown = rows.filter((r) => kind === 'all' || (kind === 'emergency' ? r.emergency : r.kind === kind));
        return (
          <>
            <div className="flex flex-wrap items-center gap-2">
              {['all', 'emergency', ...kinds].map((k) => <button key={k} type="button" aria-pressed={kind === k} onClick={() => setKind(k)}
                className={`rounded-full border px-3 py-1 text-sm ${kind === k ? 'border-pine bg-pine text-white' : 'border-line-strong bg-surface hover:border-pine/60'}`}>{k === 'all' ? `All (${rows.length})` : k === 'emergency' ? 'Emergency' : kindLabel(k)}</button>)}
              <button className="btn-primary btn-sm ml-auto" onClick={() => setEdit('new')}>Add contact</button>
            </div>
            {shown.length === 0 ? <Empty title="No contacts here yet">Add your CPA, attorney, advisors, physicians and emergency contacts. They can then be named as executors, guardians or a person's doctor.</Empty>
              : <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">{shown.map((c) => {
                const d = (details.data?.data ?? []).find((x) => x.id === c.id);
                const hidden = (f: string) => (d?._redacted ?? []).includes(f);
                return (
                  <div key={c.id} className="card card-pad">
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0"><p className="eyebrow">{kindLabel(c.kind)}</p><p className="mt-1 truncate font-medium">{c.name}</p>{c.organization && <p className="truncate text-sm text-ink-soft">{c.organization}</p>}</div>
                      <div className="flex items-center gap-2">{c.emergency && <span className="badge bg-negative/10 text-negative">Emergency</span>}<button className="btn-ghost btn-sm" onClick={() => d && setEdit(d)} disabled={!d}>Edit</button></div>
                    </div>
                    <div className="mt-2 space-y-0.5 text-sm">
                      {d?.email && !hidden('email') ? <a className="link block truncate" href={`mailto:${String(d.email)}`}>{String(d.email)}</a> : null}
                      {d?.phone && !hidden('phone') ? <a className="link block" href={`tel:${String(d.phone).replace(/[^\d+]/g, '')}`}>{String(d.phone)}</a> : null}
                    </div>
                    <div className="mt-3 border-t border-line pt-2 text-xs">
                      {c.used_by.length ? <ul className="space-y-0.5">{c.used_by.map((u, i) => <li key={i}><Link className="link" to={path(u.link)}>{u.label}</Link></li>)}</ul>
                        : <p className="text-muted">Not named anywhere yet</p>}
                    </div>
                  </div>
                );
              })}</div>}
          </>
        );
      }}</Query>
      <Dialog open={!!edit} onClose={() => setEdit(null)} title={edit === 'new' ? 'Add contact' : 'Edit contact'} wide>
        {meta && edit && <ResourceForm meta={meta} record={edit === 'new' ? undefined : edit} onSaved={() => setEdit(null)} onCancel={() => setEdit(null)} />}
      </Dialog>
    </div>
  );
}

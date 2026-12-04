import { useState, type ReactNode } from 'react';
import { Link, useNavigate } from 'react-router';
import { useResourceList, useSaveResource } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Dialog, FormError } from './ui';
import { CardGrid, SectionHeader, ViewToggle, useView } from './resource';
import { Logo, useMediaMap, type MediaImage } from './media';
import { AddCoveredItemDialog, LIFE_KINDS, coveredEntities, coveredItems, lineLimit, protectedPeople, useCoverageCommands, type CoveredType, type Policy, type PolicyLine } from './insurance';
import { humanize } from '../lib/format';

type Row = { id: string; _title: string; _image: MediaImage | null; kind: string | null; link: string; lines: PolicyLine[]; detail: ReactNode; remove?: () => void; removeLabel?: string };

const TRUST_KINDS = ['trust', 'estate', 'foundation'];
const KIND_LABEL: Record<CoveredType, Record<string, string>> = {
  property: { primary: 'Primary home', second_home: 'Second home', rental_ltr: 'Long-term rental', rental_str: 'Short-term rental', mixed: 'Mixed use', commercial: 'Commercial', land: 'Land' },
  asset: {},
  entity: { llc: 'LLC', s_corp: 'S corporation', c_corp: 'C corporation', sole_prop: 'Sole proprietorship' },
};

/** Which kinds of item a policy normally covers, so their sections show even before anything is linked. */
const EXPECTS: Record<CoveredType, string[]> = {
  property: ['homeowners', 'flood', 'umbrella'],
  asset: ['auto', 'boat', 'jewelry', 'valuable_articles', 'homeowners', 'umbrella'],
  entity: ['cyber', 'general_liability', 'professional_liability', 'business_owners', 'workers_comp', 'umbrella'],
};
const GROUPS: { type: CoveredType; title: string; description: string; noun: string; media: string }[] = [
  { type: 'property', title: 'Homes & property', description: 'Homes, rentals and land this policy insures.', noun: 'home', media: 'properties' },
  { type: 'asset', title: 'Vehicles & assets', description: 'Vehicles, boats and valuables on this policy, including scheduled items.', noun: 'vehicle or asset', media: 'assets' },
  { type: 'entity', title: 'Businesses', description: 'Companies whose operations, liability or data this policy covers.', noun: 'business', media: 'legal_entities' },
];

/** The top limits on an item, largest first, with a count of the rest. */
function LineSummary({ lines }: { lines: PolicyLine[] }) {
  const real = lines.filter((l) => !l.placeholder && l.line_kind === 'coverage');
  if (!real.length) return <p className="mt-2 text-xs text-muted">Covered by the policy; no limits recorded for it yet.</p>;
  const top = [...real].sort((a, b) => Number(b.limit_amount ?? 0) - Number(a.limit_amount ?? 0)).slice(0, 3);
  return (
    <dl className="mt-3 space-y-1 text-sm">
      {top.map((l) => <div key={l.id} className="flex items-baseline justify-between gap-3"><dt className="min-w-0 truncate text-ink-soft">{l.coverage}</dt><dd className="shrink-0">{lineLimit(l)}</dd></div>)}
      {real.length > 3 && <p className="text-xs text-muted">+{real.length - 3} more coverage line{real.length - 3 === 1 ? '' : 's'}</p>}
    </dl>
  );
}

function RemoveButton({ r }: { r: Row }) {
  if (!r.remove) return null;
  return <button type="button" className="btn-ghost btn-sm pointer-events-auto relative z-10 -ml-2 mt-3" aria-label={r.removeLabel} onClick={(e) => { e.stopPropagation(); r.remove!(); }}>Remove</button>;
}

function Section({ title, description, view, setView, rows, noun, onAdd, people }: {
  title: string; description: string; view: 'cards' | 'table'; setView: (v: 'cards' | 'table') => void; rows: Row[]; noun: string; onAdd: () => void; people?: boolean;
}) {
  const nav = useNavigate();
  const { path } = useWorkspace();
  return (
    <section className="card">
      <SectionHeader title={<>{title} <span className="ml-1 text-sm font-normal text-muted">{rows.length}</span></>} description={description}>
        <ViewToggle view={view} onChange={setView} label={`${title} view`} />
        <button type="button" className="btn-secondary btn-sm" onClick={onAdd}>{people ? 'Edit people' : `Add ${noun}`}</button>
      </SectionHeader>
      <div className={view === 'cards' ? 'card-pad' : ''}>
        {view === 'cards' ? (
          <CardGrid items={rows} onOpen={(r) => nav(path(r.link))} openLabel={(r) => `Open ${r._title}`} onAdd={onAdd} addLabel={people ? 'Add or remove people' : `Add a ${noun}`}
            card={(r) => (
              <div>
                <h3 className="text-base font-semibold">{r._title}</h3>
                {r.kind && <p className="text-xs text-muted">{r.kind}</p>}
                {r.detail}
                {!people && <LineSummary lines={r.lines} />}
                <RemoveButton r={r} />
              </div>
            )} />
        ) : rows.length === 0 ? <p className="px-5 py-4 text-sm text-muted sm:px-6">None recorded.</p> : (
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">{title}</caption>
              <thead><tr><th scope="col">Name</th><th scope="col">Type</th>{people ? <th scope="col">On the policy</th> : <><th scope="col" className="text-right">Coverage lines</th><th scope="col" className="text-right">Largest limit</th></>}<th scope="col"><span className="sr-only">Actions</span></th></tr></thead>
              <tbody>{rows.map((r) => {
                const real = r.lines.filter((l) => !l.placeholder && l.line_kind === 'coverage');
                const top = [...real].sort((a, b) => Number(b.limit_amount ?? 0) - Number(a.limit_amount ?? 0))[0];
                return (
                  <tr key={r.id}>
                    <td><span className="flex items-center gap-2"><Logo image={r._image} name={r._title} size={24} /><Link className="link" to={path(r.link)}>{r._title}</Link></span></td>
                    <td className="text-sm text-ink-soft">{r.kind ?? '—'}</td>
                    {people ? <td className="text-sm">{r.detail}</td> : <>
                      <td className="text-right num">{real.length}</td>
                      <td className="text-right">{top ? <>{lineLimit(top)}<span className="block text-xs text-muted">{top.coverage}</span></> : <span className="text-muted">—</span>}</td>
                    </>}
                    <td className="text-right">{r.remove && <button type="button" className="btn-ghost btn-sm" aria-label={r.removeLabel} onClick={r.remove}>Remove</button>}</td>
                  </tr>
                );
              })}</tbody>
            </table>
          </div>
        )}
      </div>
    </section>
  );
}

/** Choose the people a policy insures (stored on the policy as `insured`). */
function InsuredDialog({ p, onClose }: { p: Policy; onClose: () => void }) {
  const people = useResourceList('persons', { limit: 200 });
  const save = useSaveResource('insurance_policies');
  const [ids, setIds] = useState<string[]>(p.insured.map((i) => i.person_id).filter((x): x is string => !!x));
  const unlinked = p.insured.filter((i) => !i.person_id);
  return (
    <Dialog open onClose={onClose} title={`Insured people — ${p.name}`}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save.mutate({ id: p.id, version: p.edit_version, data: { insured: [...ids.map((person_id) => ({ person_id })), ...unlinked] } }, { onSuccess: onClose }); }}>
        <fieldset>
          <legend className="mb-2 text-sm font-medium">Who this policy insures</legend>
          <div className="grid grid-cols-1 gap-1 sm:grid-cols-2">
            {(people.data?.data ?? []).map((x) => (
              <label key={x.id} className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={ids.includes(x.id)} onChange={(e) => setIds(e.target.checked ? [...ids, x.id] : ids.filter((i) => i !== x.id))} />{x._title}
              </label>
            ))}
          </div>
        </fieldset>
        {unlinked.length > 0 && <p className="text-xs text-muted">Also listed without a family record: {unlinked.map((u) => u.name).join(', ')}.</p>}
        <FormError error={save.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save</button></div>
      </form>
    </Dialog>
  );
}

const age = (birth: unknown) => {
  if (typeof birth !== 'string' || !birth) return null;
  const b = new Date(`${birth}T12:00:00`), n = new Date();
  return n.getFullYear() - b.getFullYear() - (n < new Date(n.getFullYear(), b.getMonth(), b.getDate()) ? 1 : 0);
};

/** Policy › Who & what's covered: people, homes, vehicles and assets, and businesses, each as cards or a table. */
export function PolicyCovered({ p }: { p: Policy }) {
  const life = LIFE_KINDS.includes(p.kind);
  const [view, setView] = useView('policy-covered', 'cards');
  const [adding, setAdding] = useState<CoveredType | null>(null);
  const [editPeople, setEditPeople] = useState(false);
  const { unlink } = useCoverageCommands();
  const persons = useResourceList('persons', { limit: 200, full: 1 });
  const lists: Record<CoveredType, ReturnType<typeof useResourceList>> = {
    property: useResourceList('properties', { limit: 200 }, !life),
    asset: useResourceList('assets', { limit: 200 }, !life),
    entity: useResourceList('legal_entities', { limit: 200 }, !life),
  };
  // Homes and assets have photos; people and businesses show initials.
  const media: Record<string, ReturnType<typeof useMediaMap> | undefined> = { properties: useMediaMap('properties', !life), assets: useMediaMap('assets', !life) };
  const byId = (type: CoveredType, id: string) => (lists[type].data?.data ?? []).find((r) => r.id === id) as AnyRecord | undefined;
  const insuredIds = new Set(p.insured.map((i) => i.person_id).filter(Boolean));
  const confirmUnlink = (type: CoveredType, id: string, name: string) => {
    if (window.confirm(`Remove ${name} from ${p.name}? Its coverage lines stay on the policy.`)) unlink.mutate({ policy: p.id, subject_type: type, subject_id: id });
  };

  const people: Row[] = protectedPeople(p).map((x, k) => {
    const rec = x.id ? (persons.data?.data ?? []).find((r) => r.id === x.id) : undefined;
    const a = age(rec?.birth_date);
    return { id: x.id ?? `unlinked-${k}`, _title: x.name, _image: null, link: x.id ? `family/people/${x.id}` : 'family',
      kind: a !== null ? `Age ${a}` : null,
      lines: p.coverages.filter((c) => c.subject_type === 'person' && c.subject_id === x.id),
      detail: <p className="mt-2 text-xs text-muted">{x.id && insuredIds.has(x.id) ? (life ? 'Insured life' : 'Named insured') : 'Named on a coverage line'}</p> };
  });

  const subjects = (type: CoveredType): Row[] => {
    const items = type === 'entity' ? coveredEntities(p).map((e) => ({ ...e, type })) : coveredItems(p).filter((i) => i.type === type);
    const group = GROUPS.find((g) => g.type === type)!;
    return items.map((i) => {
      const rec = byId(type, i.id);
      const kind = rec?.kind ? String(rec.kind) : null;
      return { id: i.id, _title: i.name, _image: media[group.media]?.data?.[i.id] ?? null,
        kind: kind ? KIND_LABEL[type][kind] ?? humanize(kind) : null,
        link: type === 'property' ? `real-estate/${i.id}` : type === 'asset' ? `assets/${i.id}` : kind && TRUST_KINDS.includes(kind) ? `family/entities/${i.id}` : `businesses/${i.id}`,
        lines: p.coverages.filter((c) => (c.subject_type === type || (type === 'asset' && c.subject_type === 'vehicle')) && c.subject_id === i.id),
        detail: null, remove: () => confirmUnlink(type, i.id, i.name), removeLabel: `Remove ${i.name} from ${p.name}` };
    });
  };
  const groups = life ? [] : GROUPS.map((g) => ({ ...g, rows: subjects(g.type) }));
  const shown = groups.filter((g) => g.rows.length || EXPECTS[g.type].includes(p.kind));
  const others = groups.filter((g) => !shown.includes(g));
  const linked = groups.flatMap((g) => g.rows.map((r) => r.id));

  return (
    <div className="space-y-6">
      <Section title={life ? 'Insured lives' : 'People'} description={life ? 'Whose life this policy insures.' : 'Named insureds, drivers and household members.'}
        view={view} setView={setView} rows={people} noun="person" onAdd={() => setEditPeople(true)} people />
      {shown.map((g) => <Section key={g.type} title={g.title} description={g.description} view={view} setView={setView} rows={g.rows} noun={g.noun} onAdd={() => setAdding(g.type)} />)}
      {others.length > 0 && (
        <div className="flex flex-wrap items-center gap-2 text-sm text-muted">
          <span>Also covers</span>
          {others.map((g) => <button key={g.type} type="button" className="btn-secondary btn-sm" onClick={() => setAdding(g.type)}>+ {humanize(g.noun)}</button>)}
        </div>
      )}
      <FormError error={unlink.error} />
      {adding && <AddCoveredItemDialog policy={p} only={adding} exclude={linked} lines={p.coverages.filter((c) => !c.subject_id && c.line_kind === 'coverage')} onClose={() => setAdding(null)} />}
      {editPeople && <InsuredDialog p={p} onClose={() => setEditPeople(false)} />}
    </div>
  );
}

import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { useTabCounts, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Empty, PageHeader, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { ResourceForm, ResourceSection, useMetaFor } from '../components/resource';
import { Avatar, DueChip, IdDocumentsSection, Readiness } from '../components/people';
import { AddRelativeDialog, FamilyMap, RelationshipList, type Edge } from '../components/familyMap';
import { Advisors, Households } from '../components/familyDirectory';
import { OwnershipEditor } from '../components/ownerScope';
import { isBusiness } from '../components/business';
import { date, humanize } from '../lib/format';

export interface PersonCard {
  id: string; name: string; legal_name: string | null; birth_date: string | null; death_date: string | null; age: number | null; stage: 'minor' | 'adult' | 'senior' | 'deceased';
  is_us_citizen: boolean; citizenship: string | null; scope_id: string; next_birthday: string | null;
}
export interface EntityCard {
  id: string; name: string; kind: string; status: string | null; jurisdiction: string | null; formed_on: string | null; tax_classification: string | null; trust_type: string | null;
  edit_version: number; people: { person_id: string; name: string | null; role: string }[]; next_filing: { title: string; due_on: string; overdue: boolean } | null;
}
interface Attention { kind: string; person_id?: string | null; entity_id?: string | null; person?: string | null; label: string; date: string; status: 'expired' | 'expiring'; link: string }
interface Overview {
  people: (PersonCard & { documents: number; expiring: number; expired: number; readiness: number; missing: string[] })[];
  entities: EntityCard[]; attention: Attention[]; edges: Edge[];
  totals: { people: number; entities: number; documents: number; expiring: number; expired: number; readiness: number | null };
}

export const STAGE: Record<string, string> = { minor: 'Child', adult: 'Adult', senior: 'Senior', deceased: 'Deceased' };

export default function Family() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const q = useWsQuery<Overview>(['family'], 'family');
  const [adding, setAdding] = useState<'persons' | 'legal_entities' | null>(null);
  const [params, setParams] = useSearchParams();
  const view = params.get('view') ?? 'overview';
  const setView = (v: string) => { const p = new URLSearchParams(params); p.set('view', v); setParams(p, { replace: true }); };
  const [anchor, setAnchor] = useState<string | null>(null);
  const [records, setRecords] = useState('relationships');
  const meta = useMetaFor(adding ?? 'persons');
  const contacts = useWsQuery<unknown[]>(['family-contacts'], 'family/contacts');
  const counts = useTabCounts({ households: { type: 'households' } });
  const inRecords = view === 'records';
  const recordCounts = useTabCounts({ relationships: { type: 'relationships', enabled: inRecords }, ids: { type: 'person_documents', enabled: inRecords }, people: { type: 'persons', enabled: inRecords },
    entities: { type: 'legal_entities', enabled: inRecords }, roles: { type: 'control_roles', enabled: inRecords }, filings: { type: 'legal_obligations', enabled: inRecords }, ownership: { type: 'ownership_interests', enabled: inRecords } });
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Family" title="People & entities" description="Everyone in the family and every entity you hold things through: IDs and vital records with expirations, readiness, and everything linked to each of them."
        actions={<>
          <button className="btn-secondary" onClick={() => setAdding('legal_entities')}>Add entity</button>
          <button className="btn-primary" onClick={() => setAdding('persons')}>Add person</button>
        </>} />
      <Query q={q}>{(d) => {
        const nodes = d.people.map((p) => ({ id: p.id, name: p.name, birth_date: p.birth_date, age: p.age, stage: p.stage, expired: p.expired, expiring: p.expiring }));
        const nameOf = (id: string) => d.people.find((p) => p.id === id)?.name ?? 'Someone';
        const anchorNode = nodes.find((n) => n.id === anchor);
        const entities = d.entities.filter((e) => !isBusiness(e.kind));
        const businesses = d.entities.filter((e) => isBusiness(e.kind));
        return (
        <>
          <Tabs value={view} onChange={setView} tabs={[{ id: 'overview', label: 'Overview' }, { id: 'map', label: 'Family map', count: d.edges.length },
            { id: 'households', label: 'Households', count: counts.households }, { id: 'advisors', label: 'Advisors & contacts', count: contacts.data?.length }, { id: 'ownership', label: 'Who owns what' }, { id: 'records', label: 'All records' }]} />
          {view === 'map' && (
            <div className="space-y-6">
              <Card title="Family map" subtitle="Hover anyone and press + to add a spouse, child, parent or other relative. Click a person to open their profile."
                actions={<button className="btn-secondary btn-sm" onClick={() => setAnchor(nodes[0]?.id ?? null)} disabled={!nodes.length}>Add relationship</button>}>
                <FamilyMap people={nodes} edges={d.edges} onAdd={setAnchor} />
              </Card>
              {d.edges.length > 0 && <Card title="Relationships" subtitle="These drive estate heirs, guardianship checks, dependents and the family-only views"><RelationshipList edges={d.edges} name={nameOf} /></Card>}
            </div>
          )}
          {view === 'households' && <Households people={d.people} />}
          {view === 'advisors' && <Advisors />}
          {view === 'ownership' && <Card title="Who owns what" subtitle="Recorded legal title drives each person's share on Net worth, Investments and their profile"><OwnershipEditor /></Card>}
          {view === 'records' && (
            <Card title="All records" subtitle="The underlying tables, for bulk edits">
              <Tabs value={records} onChange={setRecords} tabs={[{ id: 'relationships', label: 'Relationships', count: recordCounts.relationships }, { id: 'ids', label: 'IDs & records', count: recordCounts.ids }, { id: 'people', label: 'People', count: recordCounts.people },
                { id: 'entities', label: 'Entities', count: recordCounts.entities }, { id: 'roles', label: 'Entity roles', count: recordCounts.roles }, { id: 'filings', label: 'Filings', count: recordCounts.filings }, { id: 'ownership', label: 'Ownership interests', count: recordCounts.ownership }]} />
              {records === 'relationships' && <ResourceSection type="relationships" />}
              {records === 'ids' && <IdDocumentsSection />}
              {records === 'people' && <ResourceSection type="persons" onOpen={(r) => nav(path(`family/people/${r.id}`))} description="People can exist without a login. Link a login under Access when someone joins." />}
              {records === 'entities' && <ResourceSection type="legal_entities" onOpen={(r) => nav(path(`${isBusiness(String(r.kind)) ? 'businesses' : 'family/entities'}/${r.id}`))} />}
              {records === 'roles' && <ResourceSection type="control_roles" description="Managers, officers, trustees and signatories." />}
              {records === 'filings' && <ResourceSection type="legal_obligations" view="table" columns={['title', 'entity_id', 'form', 'due_on', 'fee', 'status']} description="Annual reports, returns, payroll and sales tax filings for every business and trust. Each business's Filings tab keeps its calendar current and prepares each filing." />}
              {records === 'ownership' && <ResourceSection type="ownership_interests" description="Effective-dated fractional ownership of accounts, properties, assets and entities." />}
            </Card>
          )}
          {anchorNode && <AddRelativeDialog anchor={anchorNode} people={nodes} edges={d.edges} onClose={() => setAnchor(null)} />}
          {view === 'overview' && <>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Stat label="People" value={String(d.totals.people)} hint={`${d.people.filter((p) => p.stage === 'minor').length} children`} />
            <Stat label="Entities & trusts" value={String(entities.length)} hint={`${entities.filter((e) => e.kind === 'trust').length} trusts${businesses.length ? ` · ${businesses.length} business${businesses.length === 1 ? '' : 'es'}` : ''}`} />
            <Stat label="IDs & records" value={String(d.totals.documents)} tone={d.totals.expired ? 'negative' : 'neutral'}
              hint={d.totals.expired || d.totals.expiring ? `${d.totals.expired} expired · ${d.totals.expiring} due for renewal` : 'Nothing expiring'} />
            <Stat label="Family readiness" value={d.totals.readiness != null ? `${d.totals.readiness}%` : '—'} hint="Key documents and designations on file" />
          </div>

          {d.attention.length > 0 && (
            <Card title="Needs attention" subtitle="Expired or due for renewal, filings due within 60 days and estate documents due for review" pad={false}>
              <ul className="divide-y divide-line">{d.attention.map((a, i) => (
                <li key={i}><Link to={path(a.link)} className="flex items-center gap-4 px-5 py-3 hover:bg-sunken/40">
                  <DueChip date={a.date} status={a.status} />
                  <span className="min-w-0 flex-1"><span className="font-medium">{a.label}</span>{a.person && <span className="text-muted"> · {a.person}</span>}
                    <span className="block text-xs text-muted">{humanize(a.kind)} · {date(a.date)}</span></span>
                  <span aria-hidden className="text-muted">›</span>
                </Link></li>
              ))}</ul>
            </Card>
          )}

          <section aria-labelledby="people-h" className="space-y-3">
            <h2 id="people-h" className="text-lg">People</h2>
            {d.people.length === 0 ? <Empty title="No one added yet" action={<button className="btn-primary" onClick={() => setAdding('persons')}>Add person</button>}>Add each family member to track their IDs, documents and plans.</Empty>
              : <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">{d.people.map((p) => (
                <Link key={p.id} to={path(`family/people/${p.id}`)} className="card card-pad group block transition hover:border-pine/40 hover:shadow-sm">
                  <div className="flex items-start gap-3">
                    <Avatar name={p.name} stage={p.stage} />
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-serif text-lg group-hover:text-pine">{p.name}</p>
                      <p className="text-xs text-muted">{STAGE[p.stage]}{p.age != null ? ` · ${p.age}` : ''}{p.next_birthday ? ` · birthday ${date(p.next_birthday)}` : ''}</p>
                    </div>
                    {(p.expired > 0 || p.expiring > 0) && <span className={`badge ${p.expired ? 'bg-negative/10 text-negative' : 'bg-gold-tint text-warning'}`}>{p.expired ? `${p.expired} expired` : `${p.expiring} renew`}</span>}
                  </div>
                  <Readiness score={p.readiness} className="mt-4" />
                  <p className="mt-2 text-xs text-muted">{p.documents} ID{p.documents === 1 ? '' : 's'} & records{p.missing.length ? ` · missing ${p.missing.slice(0, 2).join(', ')}${p.missing.length > 2 ? ` +${p.missing.length - 2}` : ''}` : ' · all set'}</p>
                </Link>
              ))}</div>}
          </section>

          {(entities.length > 0 || businesses.length > 0) && (
            <section aria-labelledby="entities-h" className="space-y-3">
              <div className="flex items-baseline justify-between gap-3">
                <h2 id="entities-h" className="text-lg">Entities & trusts</h2>
                {businesses.length > 0 && <Link className="link text-sm" to={path('businesses')}>{businesses.length} business{businesses.length === 1 ? '' : 'es'} ({businesses.map((e) => e.name).join(', ')}) are under Businesses ›</Link>}
              </div>
              <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">{entities.map((e) => (
                <Link key={e.id} to={path(`family/entities/${e.id}`)} className="card card-pad group block transition hover:border-pine/40 hover:shadow-sm">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0"><p className="eyebrow">{e.trust_type ? `${humanize(e.trust_type)} trust` : humanize(e.kind)}{e.jurisdiction ? ` · ${e.jurisdiction}` : ''}</p>
                      <p className="mt-1 truncate font-serif text-lg group-hover:text-pine">{e.name}</p></div>
                    {e.status && <StatusBadge status={e.status} />}
                  </div>
                  <p className="mt-2 text-xs text-muted">{e.people.length ? e.people.slice(0, 3).map((r) => `${r.name} (${humanize(r.role).toLowerCase()})`).join(', ') : 'No people with roles yet'}</p>
                  {e.next_filing && <p className={`mt-1 text-xs ${e.next_filing.overdue ? 'text-negative' : 'text-ink-soft'}`}>Next filing: {e.next_filing.title} · {date(e.next_filing.due_on)}</p>}
                </Link>
              ))}</div>
            </section>
          )}
          </>}
        </>
        );
      }}</Query>

      <Dialog open={!!adding} onClose={() => setAdding(null)} title={adding === 'legal_entities' ? 'Add entity or trust' : 'Add person'} wide>
        {meta && adding && <ResourceForm meta={meta} onSaved={(r) => { const to = adding === 'persons' ? 'people' : 'entities'; setAdding(null); nav(path(`family/${to}/${r.id}`)); }} onCancel={() => setAdding(null)} />}
      </Dialog>
    </div>
  );
}

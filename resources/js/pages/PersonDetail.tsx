import { useEffect, useMemo, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router';
import { useArchiveResource, useResource, useResourceList, useSaveResource, useTabCounts, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, DecimalInput, Dialog, FormError, KeyValue, Money, Notice, PageHeader, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { RefLabel, ResourceForm, ResourceSection, useMetaFor } from '../components/resource';
import { BarChart, ChartFrame, StackedBarChart, color } from '../components/charts';
import { Avatar, Readiness } from '../components/people';
import { KeyDocumentsSection, ProgramsSection } from '../components/keyDocuments';
import { DocumentsSection, type VaultDoc } from '../components/documents';
import { AddRelativeDialog, type Edge } from '../components/familyMap';
import { ActionList, useActionItems } from '../components/actionItems';
import { projectCollege } from '../lib/college';
import { date, humanize, money, num, pct } from '../lib/format';
import { STAGE, type PersonCard } from './Family';
import type { JobSummary } from './Employment';

interface IdDoc { id: string; person_id: string; kind: string; label: string; issuing_authority: string | null; issued_on: string | null; expires_on: string | null; status: string;
  document_id: string | null; original_location: string | null; days_left: number | null; renew_from: string | null; expiry: 'expired' | 'expiring' | 'ok' | 'none' | 'inactive'; travel_warning: boolean }
interface Check { key: string; label: string; tab: string; done: boolean }
interface Policy { id: string; name: string; kind: string; carrier: string | null; status: string; face_amount: string | null; premium: string | null; premium_frequency: string; term_end: string | null;
  employer: string | null; employment_id: string | null; roles: string[] }
interface Ss { has_record: boolean; birth_year: number; profile_id?: string; method?: string; pia?: number; computed_pia?: number; statement_pia?: number | null; fra?: { months: number; label: string; year: number };
  credits?: number; insured?: boolean; years_counted?: number; zero_years?: number; missing_years?: number[]; claim_options?: { age: number; factor: number; monthly: number; annual: number }[];
  years?: { year: number; earnings: number; source: string; counted: boolean }[]; assumptions?: string[]; sources?: string[] }
interface College { age: number | null; birth_year: number | null; default_start_year: number; accounts: { id: string; name: string; kind: string; institution?: string | null; share?: number; total?: number; value: number }[]; plans: AnyRecord[];
  defaults: Record<string, number>; defaults_source: string }
interface Detail extends PersonCard {
  relations: { id: string; person_id: string; name: string; kind: string; age: number | null; current: boolean; edit_version: number }[];
  documents: IdDoc[]; checklist: { score: number; done: number; total: number; items: Check[] }; vault: VaultDoc[];
  money: { net_worth: number | null; assumed?: number; owned: { type: string; id: string; label: string; category: string; share: number; value: number }[];
    for: { id: string; name: string; kind: string; value: number | null }[]; beneficiary_of: { subject_type: string; subject_id: string; name: string; tier: string | null; share: number; value: number | null }[] };
  jobs: (JobSummary & { benefits: { id: string; kind: string; name: string; provider: string | null; coverage_level: string | null }[] })[];
  insurance: Policy[];
  estate: { visible: boolean; documents?: { id: string; title: string; kind: string; status: string; executed_on: string | null; review_due_on: string | null; document_id: string | null; original_location: string | null }[];
    serves_as?: { id: string; kind: string; for: string; order: number | null }[]; acting_for?: { id: string; kind: string; holder: string | null; order: number | null }[] };
  entities: { entity_id: string; name: string; role: string; current: boolean }[];
  social_security: Ss | null; college: College | null;
}

const LINK: Record<string, string> = { account: 'accounts', property: 'real-estate', asset: 'assets', liability: 'debts', policy: 'insurance' };
const LIFE = /life/;
const HEALTH = ['health', 'disability', 'long_term_care'];

export default function PersonDetail() {
  const { id = '' } = useParams();
  const [params, setParams] = useSearchParams();
  const q = useWsQuery<Detail>(['family-person', id], `family/people/${id}`);
  const rec = useResource('persons', id);
  const meta = useMetaFor('persons');
  const [edit, setEdit] = useState(false);
  const counts = useTabCounts({ ids: { type: 'person_documents', filter: { person_id: id } }, programs: { type: 'person_programs', filter: { person_id: id } } });
  const tab = params.get('tab') ?? 'overview';
  const setTab = (t: string) => { const p = new URLSearchParams(params); p.set('tab', t); setParams(p, { replace: true }); };
  return (
    <Query q={q}>{(d) => {
      const tabs = [['overview', 'Overview'], ['ids', 'IDs & vitals'], ['documents', 'Documents'], ['programs', 'Programs'], ['health', 'Health'], ['money', 'Money & work'], ['insurance', 'Insurance'], ['estate', 'Estate & roles'],
        ...(d.social_security ? [['social', 'Social Security']] : []), ...(d.college ? [['college', 'Education & college']] : [])] as [string, string][];
      const due = d.documents.filter((x) => x.expiry === 'expired' || x.expiry === 'expiring');
      const life = d.insurance.filter((p) => LIFE.test(p.kind) && p.roles.includes('insured') && p.status === 'active').reduce((t, p) => t + Number(p.face_amount ?? 0), 0);
      return (
        <div className="space-y-6">
          <PageHeader eyebrow="People & entities" title={d.name}
            description={<span className="flex flex-wrap items-center gap-x-2">{[STAGE[d.stage], d.age != null ? `${d.age} years old` : null, d.birth_date ? `born ${date(d.birth_date)}` : null, d.legal_name && d.legal_name !== d.name ? `legal name ${d.legal_name}` : null].filter(Boolean).join(' · ')}
              <WsLink to="family">All people</WsLink></span>}
            actions={<><Avatar name={d.name} stage={d.stage} size="lg" /><button className="btn-secondary btn-sm self-center" onClick={() => setEdit(true)}>Edit</button></>} />
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <div className="card card-pad"><p className="eyebrow">Readiness</p><p className="num mt-2 font-serif text-3xl">{d.checklist.score}%</p><p className="mt-1 text-xs text-muted">{d.checklist.done} of {d.checklist.total} on file</p></div>
            <Stat label="IDs & records" value={String(d.documents.length)} tone={due.some((x) => x.expiry === 'expired') ? 'negative' : 'neutral'} hint={due.length ? `${due.length} need${due.length === 1 ? 's' : ''} renewing` : 'Nothing expiring'} />
            <Stat label="Net worth share" value={d.money.net_worth != null ? money(d.money.net_worth, { compact: true }) : '—'} hint={d.money.assumed ? `${d.money.assumed} items split by assumption` : 'Recorded ownership'} />
            <Stat label="Life insurance on them" value={life ? money(life, { compact: true }) : '—'} hint={`${d.insurance.length} polic${d.insurance.length === 1 ? 'y' : 'ies'} linked`} />
          </div>
          <Tabs value={tab} onChange={setTab} tabs={tabs.map(([k, l]) => ({ id: k, label: l, count: k === 'ids' || k === 'programs' ? counts[k] : k === 'documents' ? d.vault.length : k === 'insurance' ? d.insurance.length : undefined }))} />
          {tab === 'overview' && <Overview d={d} rec={rec.data} onTab={setTab} />}
          {tab === 'ids' && <KeyDocumentsSection type="person_documents" parentId={d.id} scopeId={d.scope_id} subjectKind={d.stage === 'deceased' ? undefined : d.stage} title="IDs & vital records"
            description="Passports, licenses, Social Security and Medicare cards, certificates and trusted-traveler programs. Only the last 4 characters of a number are kept. Open one for its details, scan and earlier versions; renew it when a new one is issued." />}
          {tab === 'documents' && <DocumentsSection subjectType="person" subjectId={d.id} scopeId={d.scope_id} docs={d.vault} />}
          {tab === 'programs' && <ProgramsSection personId={d.id} scopeId={d.scope_id} />}
          {tab === 'health' && <Health d={d} />}
          {tab === 'money' && <MoneyTab d={d} />}
          {tab === 'insurance' && <InsuranceTab d={d} />}
          {tab === 'estate' && <EstateTab d={d} />}
          {tab === 'social' && d.social_security && <SocialTab d={d} ss={d.social_security} />}
          {tab === 'college' && d.college && <CollegeTab d={d} c={d.college} />}
          <Dialog open={edit} onClose={() => setEdit(false)} title={`Edit ${d.name}`} wide>
            {meta && rec.data && <ResourceForm meta={meta} record={rec.data} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
      );
    }}</Query>
  );
}

function WsLink({ to, children }: { to: string; children: React.ReactNode }) {
  const { path } = useWorkspace();
  return <Link className="link" to={path(to)}>{children}</Link>;
}

function Overview({ d, rec, onTab }: { d: Detail; rec: AnyRecord | undefined; onTab: (t: string) => void }) {
  const [adding, setAdding] = useState(false);
  const fam = useWsQuery<{ people: (PersonCard & { age: number | null })[]; edges: Edge[] }>(['family'], 'family', { enabled: adding });
  const unlink = useArchiveResource('relationships');
  const upcoming = d.documents.filter((x) => x.expires_on && x.expiry !== 'inactive').slice(0, 5);
  const actions = useActionItems({ subject_type: 'person', subject_id: d.id });
  const redacted = (k: string) => (rec?._redacted ?? []).includes(k);
  const show = (k: string) => (redacted(k) ? '•••' : rec?.[k as keyof AnyRecord] ? String(rec[k as keyof AnyRecord]) : '—');
  return (
    <div className="grid grid-cols-1 gap-6 xl:grid-cols-3">
      <div className="space-y-6 xl:col-span-2">
        <Card title="Profile">
          <KeyValue items={[['Legal name', d.legal_name ?? d.name], ['Born', d.birth_date ? `${date(d.birth_date)}${d.age != null ? ` (${d.age})` : ''}` : '—'],
            ['Citizenship', d.is_us_citizen ? 'U.S. citizen' : d.citizenship ?? '—'], ['SSN', redacted('ssn_last4') ? '•••' : rec?.ssn_last4 ? `•••-••-${String(rec.ssn_last4)}` : '—'],
            ['Email', show('email')], ['Phone', show('phone')], ...(d.death_date ? [['Died', date(d.death_date)] as [string, string]] : [])]} />
        </Card>
        <Card title="Family" actions={<button className="btn-secondary btn-sm" onClick={() => setAdding(true)}>Add relative</button>}>
          {d.relations.length ? <ul className="grid grid-cols-1 gap-2 sm:grid-cols-2">{d.relations.map((r) => (
            <li key={r.id} className="group flex items-center gap-2"><WsLink to={`family/people/${r.person_id}`}>{r.name}</WsLink> <span className="text-sm text-muted">· {humanize(r.kind)}{r.age != null ? `, ${r.age}` : ''}{r.current ? '' : ' (past)'}</span>
              <button type="button" className="text-xs text-muted opacity-0 hover:text-negative focus:opacity-100 group-hover:opacity-100" aria-label={`Remove relationship with ${r.name}`}
                onClick={() => { if (confirm(`Remove ${r.name} as ${d.name}'s ${humanize(r.kind).toLowerCase()}?`)) unlink.mutate({ id: r.id, version: r.edit_version }); }}>Remove</button></li>
          ))}</ul> : <p className="text-sm text-muted">No relationships yet. Add a spouse, child or parent so estate heirs, guardianship and dependents are right.</p>}
          {fam.data && adding && <AddRelativeDialog anchor={{ id: d.id, name: d.name, birth_date: d.birth_date, age: d.age, stage: d.stage }}
            people={fam.data.people.map((p) => ({ id: p.id, name: p.name, birth_date: p.birth_date, age: p.age, stage: p.stage }))} edges={fam.data.edges} onClose={() => setAdding(false)} />}
        </Card>
        <Card title="Action items" subtitle="Renewals and expirations for this person; open one to renew or snooze it">
          <ActionList items={actions.data ?? []} empty={upcoming.length ? `Nothing due. Next: ${upcoming[0]!.label}, renew from ${date(upcoming[0]!.renew_from)}.` : 'Nothing with an expiry date yet.'} />
        </Card>
      </div>
      <Card title="Checklist" subtitle="What a family office keeps on file at this stage of life">
        <Readiness score={d.checklist.score} />
        <ul className="mt-4 space-y-1">{d.checklist.items.map((i) => (
          <li key={i.key}><button className="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-sunken" onClick={() => onTab(i.tab)}>
            <span aria-hidden className={`inline-flex h-5 w-5 items-center justify-center rounded-full text-xs ${i.done ? 'bg-positive text-white' : 'border border-line-strong text-muted'}`}>{i.done ? '✓' : ''}</span>
            <span className={`flex-1 ${i.done ? 'text-ink-soft' : 'font-medium'}`}>{i.label}</span><span className="sr-only">{i.done ? 'on file' : 'missing'}</span><span aria-hidden className="text-muted">›</span>
          </button></li>
        ))}</ul>
      </Card>
    </div>
  );
}

function Health({ d }: { d: Detail }) {
  const med = useResourceList('person_medical', { filter: { person_id: d.id }, limit: 1 });
  const m = med.data?.data[0];
  const policies = d.insurance.filter((p) => HEALTH.includes(p.kind));
  const red = (k: string) => (m?._redacted ?? []).includes(k) ? '•••' : (m?.[k as keyof AnyRecord] as string | undefined) || '—';
  return (
    <div className="space-y-6">
      {m && (
        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
          <Card title="Emergency medical summary">
            <KeyValue items={[['Blood type', red('blood_type')], ['Allergies', red('allergies')], ['Medications', red('medications')], ['Conditions', red('conditions')],
              ['Organ donor', m.organ_donor == null ? '—' : m.organ_donor ? 'Yes' : 'No'], ['Preferred hospital', String(m.preferred_hospital ?? '—')]]} />
          </Card>
          <Card title="Care team">
            <KeyValue items={[['Primary physician', <RefLabel key="p" type="contacts" id={m.primary_physician_contact_id as string} />], ['Dentist', <RefLabel key="d" type="contacts" id={m.dentist_contact_id as string} />],
              ['Emergency notes', red('emergency_notes')]]} />
          </Card>
        </div>
      )}
      <ResourceSection type="person_medical" title="Medical & emergency info" filter={{ person_id: d.id }} defaults={{ scope_id: d.scope_id }} description="What a first responder or caregiver would need. Visible only to members with identity access." />
      <Card title="Health coverage" subtitle="Health, disability and long-term-care policies covering this person, including through work" pad={false}>
        {policies.length ? <PolicyTable rows={policies} /> : <p className="px-5 py-4 text-sm text-muted">None linked. Add employer plans on the job's Benefits tab, or policies on Insurance.</p>}
      </Card>
    </div>
  );
}

function PolicyTable({ rows }: { rows: Policy[] }) {
  return (
    <div className="table-wrap"><table className="data-table">
      <thead><tr><th>Policy</th><th>Kind</th><th>Role</th><th className="text-right">Coverage</th><th className="text-right">Premium</th><th>Through</th><th>Status</th></tr></thead>
      <tbody>{rows.map((p) => <tr key={p.id}><td className="font-medium"><WsLink to="insurance">{p.name}</WsLink><span className="block text-xs text-muted">{p.carrier ?? ''}</span></td><td>{humanize(p.kind)}</td>
        <td>{p.roles.map(humanize).join(' & ')}</td><td className="text-right"><Money value={p.face_amount} /></td>
        <td className="text-right">{p.premium ? <>{money(p.premium)}<span className="block text-xs text-muted">{humanize(p.premium_frequency)}</span></> : '—'}</td>
        <td>{p.employment_id ? <WsLink to={`employment/${p.employment_id}?tab=benefits`}>{p.employer ?? 'Employer'}</WsLink> : 'Individual'}</td><td><StatusBadge status={p.status} /></td></tr>)}</tbody>
    </table></div>
  );
}

function MoneyTab({ d }: { d: Detail }) {
  const { path } = useWorkspace();
  const m = d.money;
  return (
    <div className="space-y-6">
      {d.jobs.length > 0 && <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">{d.jobs.map((j) => (
        <Link key={j.id} to={path(`employment/${j.id}`)} className="card card-pad block transition hover:border-pine/40">
          <p className="eyebrow">{j.current ? 'Current job' : 'Past job'}</p><p className="mt-1 font-serif text-lg">{j.employer_name}</p><p className="text-sm text-ink-soft">{j.title ?? 'Role not set'}</p>
          <dl className="mt-3 grid grid-cols-3 gap-3 text-sm">
            <div><dt className="text-xs text-muted">Base salary</dt><dd className="num font-semibold">{money(j.base_salary, { compact: true })}</dd></div>
            <div><dt className="text-xs text-muted">Paid this year</dt><dd className="num font-semibold">{money(j.pay.ytd_gross, { compact: true })}</dd></div>
            <div><dt className="text-xs text-muted">Equity</dt><dd className="num font-semibold">{j.equity.grants ? money(Number(j.equity.vested_value) + Number(j.equity.unvested_value) + Number(j.equity.contingent_value ?? 0), { compact: true }) : '—'}</dd></div>
          </dl>
          {j.benefits.length > 0 && <p className="mt-2 text-xs text-muted">Benefits: {j.benefits.map((b) => b.name).join(', ')}</p>}
        </Link>
      ))}</div>}
      <Card title="What they own" subtitle="Their recorded share of each item in net worth" actions={<Link className="btn-secondary btn-sm" to={path(`net-worth?owners=${d.id}`)}>Open their net worth</Link>} pad={false}>
        {m.owned.length ? <div className="table-wrap"><table className="data-table">
          <thead><tr><th>Item</th><th>Category</th><th className="text-right">Share</th><th className="text-right">Their value</th></tr></thead>
          <tbody>{m.owned.map((i) => <tr key={i.type + i.id}><td>{LINK[i.type] ? <WsLink to={`${LINK[i.type]}${i.type === 'account' || i.type === 'property' || i.type === 'asset' || i.type === 'liability' ? `/${i.id}` : ''}`}>{i.label}</WsLink> : i.label}</td>
            <td className="text-sm text-muted">{i.category}</td><td className="num text-right">{pct(i.share, 0)}</td><td className="text-right"><Money value={i.value} /></td></tr>)}</tbody>
        </table></div> : <p className="px-5 py-4 text-sm text-muted">Nothing with a recorded owner. Set owners from Net worth › Who owns what.</p>}
      </Card>
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <Card title="Held for them" subtitle="529, UTMA and other accounts where they're the beneficiary" pad={false}>
          {m.for.length ? <ul className="divide-y divide-line">{m.for.map((a) => <li key={a.id} className="flex justify-between px-5 py-2.5"><WsLink to={`accounts/${a.id}`}>{a.name}</WsLink><Money value={a.value} /></li>)}</ul>
            : <p className="px-5 py-4 text-sm text-muted">None. Set "Beneficiary person" on a 529 or custodial account.</p>}
        </Card>
        <Card title="Named as beneficiary" subtitle="Accounts, policies and trusts that name them" pad={false}>
          {m.beneficiary_of.length ? <ul className="divide-y divide-line">{m.beneficiary_of.map((b, i) => <li key={i} className="flex justify-between gap-3 px-5 py-2.5"><span>{b.name}<span className="block text-xs text-muted">{humanize(b.subject_type)} · {b.tier ?? 'primary'} · {pct(b.share, 0)}</span></span><Money value={b.value} /></li>)}</ul>
            : <p className="px-5 py-4 text-sm text-muted">Not named anywhere yet.</p>}
        </Card>
      </div>
      {d.entities.length > 0 && <Card title="Roles in entities" pad={false}><ul className="divide-y divide-line">{d.entities.map((e, i) => <li key={i} className="flex justify-between px-5 py-2.5"><WsLink to={`family/entities/${e.entity_id}`}>{e.name}</WsLink><span className="text-sm text-muted">{humanize(e.role)}{e.current ? '' : ' (past)'}</span></li>)}</ul></Card>}
    </div>
  );
}

function InsuranceTab({ d }: { d: Detail }) {
  const life = d.insurance.filter((p) => LIFE.test(p.kind) && p.roles.includes('insured') && p.status === 'active');
  const work = life.filter((p) => p.employment_id).reduce((t, p) => t + Number(p.face_amount ?? 0), 0);
  const own = life.filter((p) => !p.employment_id).reduce((t, p) => t + Number(p.face_amount ?? 0), 0);
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Life cover" value={money(work + own, { compact: true })} hint="Active policies on their life" />
        <Stat label="Through work" value={money(work, { compact: true })} hint="Ends when the job does" />
        <Stat label="Individual" value={money(own, { compact: true })} />
        <Stat label="Policies" value={String(d.insurance.length)} hint="Insured or owner" />
      </div>
      <Card title="Policies" pad={false}>{d.insurance.length ? <PolicyTable rows={d.insurance} /> : <p className="px-5 py-4 text-sm text-muted">No policies list this person as insured or owner.</p>}</Card>
    </div>
  );
}

function EstateTab({ d }: { d: Detail }) {
  if (!d.estate.visible) return <Notice>Estate records need estate access.</Notice>;
  const e = d.estate;
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <Card title="Who acts for them" subtitle="Guardians, agents under a power of attorney and healthcare proxies" pad={false}>
          {e.acting_for?.length ? <ul className="divide-y divide-line">{e.acting_for.map((r) => <li key={r.id} className="flex justify-between px-5 py-2.5"><span>{r.holder ?? '—'}</span><span className="text-sm text-muted">{humanize(r.kind)}{r.order ? ` #${r.order}` : ''}</span></li>)}</ul>
            : <p className="px-5 py-4 text-sm text-muted">No one named yet.</p>}
        </Card>
        <Card title="Roles they hold" subtitle="Executor, trustee, guardian or agent for others" pad={false}>
          {e.serves_as?.length ? <ul className="divide-y divide-line">{e.serves_as.map((r) => <li key={r.id} className="flex justify-between px-5 py-2.5"><span>{r.for}</span><span className="text-sm text-muted">{humanize(r.kind)}{r.order ? ` #${r.order}` : ''}</span></li>)}</ul>
            : <p className="px-5 py-4 text-sm text-muted">None.</p>}
        </Card>
      </div>
      <ResourceSection type="estate_documents" title="Estate documents" filter={{ person_id: d.id }} defaults={{ status: 'executed', scope_id: d.scope_id }}
        description="Will, powers of attorney, healthcare directive and proxy, letters of instruction. Note where each original is kept." />
      <ResourceSection type="authority_roles" title="People named for them" filter={{ subject_type: 'person', subject_id: d.id }} defaults={{ scope_id: d.scope_id }} />
    </div>
  );
}

function SocialTab({ d, ss }: { d: Detail; ss: Ss }) {
  if (!ss.has_record) return (
    <div className="space-y-6">
      <Notice>No Social Security earnings record yet. Download the statement at ssa.gov/myaccount and enter the earnings history (or the estimated benefit at full retirement age) below; Retirement and Forecasting use it too.</Notice>
      <ResourceSection type="ss_profiles" title="Social Security record" filter={{ person_id: d.id }} defaults={{ source: 'ssa_statement', scope_id: d.scope_id }} />
    </div>
  );
  const years = (ss.years ?? []).filter((y) => y.source !== 'none');
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Benefit at full retirement age" value={`${money((ss.pia ?? 0), { cents: false })}/mo`} hint={ss.method === 'statement' ? 'From the SSA statement' : 'Computed from earnings'} />
        <Stat label="Full retirement age" value={ss.fra?.label ?? '—'} hint={ss.fra ? `In ${ss.fra.year}` : undefined} />
        <Stat label="Credits" value={String(ss.credits ?? 0)} tone={ss.insured ? 'positive' : 'negative'} hint={ss.insured ? 'Fully insured (40+)' : 'Needs 40 to qualify'} />
        <Stat label="Years counted" value={String(ss.years_counted ?? 0)} hint={ss.zero_years ? `${ss.zero_years} zero years in the top 35` : 'Top 35 years'} />
      </div>
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
        <Card title="When to claim" className="xl:col-span-2" pad={false}>
          <div className="table-wrap"><table className="data-table">
            <thead><tr><th>Claim at</th><th className="text-right">Monthly</th><th className="text-right">Yearly</th><th className="text-right">vs FRA</th></tr></thead>
            <tbody>{(ss.claim_options ?? []).map((o) => <tr key={o.age} className={o.factor === 1 ? 'font-semibold' : ''}><td>{o.age}</td><td className="text-right"><Money value={o.monthly} /></td><td className="text-right"><Money value={o.annual} /></td><td className="num text-right">{pct(o.factor, 0)}</td></tr>)}</tbody>
          </table></div>
          <p className="px-5 py-3 text-xs text-muted">Today's dollars, before tax. The spouse benefit and survivor options are in Retirement.</p>
        </Card>
        <Card title="Earnings record" className="xl:col-span-3">
          {years.length ? <ChartFrame title="Earnings by year" summary={`${years.length} years`}
            chart={<BarChart items={years.map((y) => ({ label: String(y.year), value: y.earnings, color: y.source === 'projected' ? color(2) : y.counted ? color(0) : '#b8b4aa' }))} height={200} />}
            table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Earnings</th><th>Source</th><th>In top 35</th></tr></thead>
              <tbody>{[...years].reverse().map((y) => <tr key={y.year}><td>{y.year}</td><td className="text-right"><Money value={y.earnings} /></td><td>{humanize(y.source)}</td><td>{y.counted ? 'Yes' : ''}</td></tr>)}</tbody></table>} />
            : <p className="text-sm text-muted">No yearly earnings entered; the estimate uses the statement benefit.</p>}
          {ss.missing_years && ss.missing_years.length > 0 && <p className="mt-2 text-xs text-warning">Missing years: {ss.missing_years.join(', ')}. Check them against your SSA statement.</p>}
        </Card>
      </div>
      <ResourceSection type="ss_profiles" title="Social Security record" filter={{ person_id: d.id }} />
      {ss.sources && <p className="text-xs text-muted">{(ss.assumptions ?? []).join(' ')} Sources: {ss.sources.join(', ')}.</p>}
    </div>
  );
}

function CollegeTab({ d, c }: { d: Detail; c: College }) {
  const save = useSaveResource('college_plans');
  const plan = c.plans[0];
  const balance = c.accounts.reduce((t, a) => t + Number(a.value ?? 0), 0);
  const init = useMemo(() => ({
    startYear: Number(plan?.start_year ?? c.default_start_year), years: Number(plan?.years ?? 4), school: String(plan?.school_type ?? 'in_state_public'),
    annualCost: Number(plan?.annual_cost ?? c.defaults.in_state_public), inflation: Number(plan?.cost_inflation ?? 0.04), aid: Number(plan?.expected_aid ?? 0),
    returnRate: Number(plan?.return_rate ?? 0.05), monthly: Number(plan?.monthly_contribution ?? 0), goal: Number(plan?.coverage_goal ?? 1),
  }), [plan, c]);
  const [f, setF] = useState(init);
  useEffect(() => setF(init), [init]);
  const p = projectCollege({ ...f, balance, currentYear: new Date().getFullYear() });
  const set = (k: keyof typeof f, v: string | number) => setF({ ...f, [k]: v });
  const pickSchool = (s: string) => setF({ ...f, school: s, annualCost: c.defaults[s] ?? f.annualCost });
  const data = { person_id: d.id, start_year: f.startYear, years: f.years, school_type: f.school, annual_cost: String(Math.round(f.annualCost)), cost_inflation: String(f.inflation),
    expected_aid: String(Math.round(f.aid)), return_rate: String(f.returnRate), monthly_contribution: String(Math.round(f.monthly)), coverage_goal: String(f.goal) };
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Projected cost" value={money(p.totalNet, { compact: true })} hint={`${f.years} years from ${f.startYear}, after aid`} />
        <Stat label="Saved so far" value={money(balance, { compact: true })} hint={`${c.accounts.length} account${c.accounts.length === 1 ? '' : 's'} for them`} />
        <Stat label="On track" value={pct(p.funded, 0)} tone={p.funded >= 0.95 ? 'positive' : p.funded >= 0.6 ? 'neutral' : 'negative'} hint={`${money(p.savingsAtStart, { compact: true })} projected by ${f.startYear}`} />
        <Stat label="Monthly to stay on track" value={money(p.monthlyNeeded)} hint={p.extraMonthly > 1 ? `${money(p.extraMonthly)} more than today` : 'Current saving covers it'} />
      </div>
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
        <Card title="College plan" className="xl:col-span-2" subtitle={plan ? 'Changes are previewed; save to keep them' : 'Not saved yet'}>
          <div className="grid grid-cols-2 gap-3">
            <label className="field"><span>Starts</span><input type="number" value={f.startYear} onChange={(e) => set('startYear', Number(e.target.value))} /></label>
            <label className="field"><span>Years</span><input type="number" min={1} max={8} value={f.years} onChange={(e) => set('years', Number(e.target.value))} /></label>
            <label className="field col-span-2"><span>School</span><select value={f.school} onChange={(e) => pickSchool(e.target.value)}>
              <option value="in_state_public">Public, in state</option><option value="out_of_state_public">Public, out of state</option><option value="private">Private</option><option value="custom">Custom</option></select></label>
            <label className="field"><span>Cost per year (today)</span><DecimalInput value={f.annualCost} onChange={(v) => setF({ ...f, annualCost: v ?? 0, school: 'custom' })} /></label>
            <label className="field"><span>Aid per year (today)</span><DecimalInput value={f.aid} onChange={(v) => set('aid', v ?? 0)} /></label>
            <label className="field"><span>Cost inflation %</span><DecimalInput value={+(f.inflation * 100).toFixed(4)} onChange={(v) => set('inflation', (v ?? 0) / 100)} /></label>
            <label className="field"><span>Return %</span><DecimalInput value={+(f.returnRate * 100).toFixed(4)} onChange={(v) => set('returnRate', (v ?? 0) / 100)} /></label>
            <label className="field"><span>Saving per month</span><DecimalInput value={f.monthly} onChange={(v) => set('monthly', v ?? 0)} /></label>
            <label className="field"><span>Cover % of cost</span><DecimalInput value={+(f.goal * 100).toFixed(4)} onChange={(v) => set('goal', (v ?? 0) / 100)} /></label>
          </div>
          <div className="mt-4 flex flex-wrap items-center gap-2">
            <button className="btn-primary btn-sm" disabled={save.isPending} onClick={() => save.mutate(plan ? { id: String(plan.id), version: Number(plan.edit_version), data } : { data: { ...data, scope_id: d.scope_id } })}>{plan ? 'Save plan' : 'Create plan'}</button>
            {p.extraMonthly > 1 && <button className="btn-secondary btn-sm" onClick={() => set('monthly', Math.ceil(p.monthlyNeeded))}>Use {money(Math.ceil(p.monthlyNeeded))}/mo</button>}
            <FormError error={save.error} />
          </div>
          <p className="mt-3 text-xs text-muted">{c.defaults_source} Saving grows at the return rate until college starts; the rest stays invested while each year is paid. Planning estimate, not tax advice.</p>
        </Card>
        <Card title="Cost by year" className="xl:col-span-3">
          <ChartFrame title="College cost by year (future dollars)" summary={`${money(p.totalCost)} before aid`}
            chart={<StackedBarChart labels={p.rows.map((r) => r.year)} series={[{ label: 'You pay', values: p.rows.map((r) => r.net), color: color(0) }, { label: 'Aid', values: p.rows.map((r) => r.aid), color: color(2) }]} />}
            table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Cost</th><th className="text-right">Aid</th><th className="text-right">Net</th></tr></thead>
              <tbody>{p.rows.map((r) => <tr key={r.year}><td>{r.year}</td><td className="text-right"><Money value={r.cost} /></td><td className="text-right"><Money value={r.aid} /></td><td className="text-right"><Money value={r.net} /></td></tr>)}</tbody></table>} />
          <dl className="mt-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            <div><dt className="text-xs text-muted">Needed at start</dt><dd className="num font-semibold">{money(p.needAtStart, { compact: true })}</dd></div>
            <div><dt className="text-xs text-muted">Projected savings</dt><dd className="num font-semibold">{money(p.savingsAtStart, { compact: true })}</dd></div>
            <div><dt className="text-xs text-muted">Gap</dt><dd className={`num font-semibold ${p.gap > 0 ? 'text-negative' : 'text-positive'}`}>{money(p.gap, { compact: true })}</dd></div>
            <div><dt className="text-xs text-muted">Years to go</dt><dd className="num font-semibold">{num(p.yearsToStart, 0)}</dd></div>
          </dl>
        </Card>
      </div>
      <Card title="Accounts for college" pad={false}>
        {c.accounts.length ? <ul className="divide-y divide-line">{c.accounts.map((a) => <li key={a.id} className="flex justify-between px-5 py-2.5">
          <span><WsLink to={`accounts/${a.id}`}>{a.name}</WsLink><span className="block text-xs text-muted">{[a.kind === '529' ? '529 plan' : humanize(a.kind), a.institution].filter(Boolean).join(' · ')}</span></span>
          <span className="text-right"><Money value={a.value} />{a.share != null && a.share < 1 && <span className="block text-xs text-muted">{Math.round(a.share * 100)}% share of <Money value={a.total} /></span>}</span></li>)}</ul>
          : <p className="px-5 py-4 text-sm text-muted">No 529 or other education account linked. Open the account and set its beneficiary to {d.name}, or record {d.name}'s share under ownership.</p>}
      </Card>
      <ResourceSection type="education_records" title="Education history" filter={{ person_id: d.id }} defaults={{ scope_id: d.scope_id }} description="Schools, programs and graduation years, with annual tuition for private K-12." />
    </div>
  );
}

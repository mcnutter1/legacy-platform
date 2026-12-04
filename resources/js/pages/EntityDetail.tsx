import { useState } from 'react';
import { Link, Navigate, useLocation, useParams, useSearchParams } from 'react-router';
import { useResource, useTabCounts, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, KeyValue, Money, Notice, PageHeader, PrintButton, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { ResourceForm, ResourceSection, useMetaFor } from '../components/resource';
import { DueChip } from '../components/people';
import { DocumentsSection, type VaultDoc } from '../components/documents';
import { EntityCoverage } from '../components/coverageMatrix';
import { EntityFilings } from '../components/entityFilings';
import { ProfitAndLoss, ScheduleCView, change, eligible, isBusiness, type Business, type Pnl } from '../components/business';
import { date, humanize, money, pct, relative } from '../lib/format';
import type { EntityCard } from './Family';

interface Detail extends EntityCard {
  roles: { id: string; person_id: string; person: string | null; role: string; effective_from: string | null; effective_to: string | null; current: boolean }[];
  owners: { owner_type: string; owner_id: string; name: string; fraction: number; basis: string | null; units: string | null }[];
  holdings: { subject_type: string; subject_id: string; name: string; fraction: number; value: number | null }[];
  accounts: { id: string; name: string; kind: string; institution: string | null; value: number | null }[];
  policies: { id: string; name: string; kind: string; face_amount: string | null; status: string }[];
  obligations: { id: string; title: string; kind: string; due_on: string; status: string; recurrence: string | null; overdue: boolean; responsible: string | null }[];
  trust: { id: string; trust_type: string; revocable: boolean; grantor_trust: boolean; funding_status: string | null; governing_law: string | null; gst_exempt: boolean; settlors: { id: string; name: string | null }[] } | null;
  beneficiary_of: { subject_type: string; subject_id: string; name: string; tier: string | null; share: number }[];
  vault: VaultDoc[]; value: number; scope_id?: string;
}
const LINK: Record<string, string> = { account: 'accounts', property: 'real-estate', asset: 'assets', entity: 'family/entities' };

export default function EntityDetail() {
  const { id = '' } = useParams();
  return <EntityView id={id} />;
}

/** One entity; businesses add their P&L, taxes, transactions and insurance (see BusinessDetail). */
export function EntityView({ id, business = false }: { id: string; business?: boolean }) {
  const { path } = useWorkspace();
  const loc = useLocation();
  const [params, setParams] = useSearchParams();
  const thisYear = new Date().getFullYear();
  const year = Number(params.get('year')) || thisYear;
  const q = useWsQuery<Detail>(['family-entity', id], `family/entities/${id}`);
  const bq = useWsQuery<Business & { pnl: Pnl }>(['business', id, year], `businesses/${id}`, { query: { year }, enabled: business });
  const rec = useResource('legal_entities', id);
  const meta = useMetaFor('legal_entities');
  const [edit, setEdit] = useState(false);
  const counts = useTabCounts({ transactions: business ? { type: 'business_ledger_lines', filter: { entity_id: id } } : undefined, people: { type: 'control_roles', filter: { entity_id: id } },
    filings: { type: 'legal_obligations', filter: { entity_id: id } } });
  const tab = params.get('tab') ?? 'overview';
  const setTab = (t: string) => { const p = new URLSearchParams(params); p.set('tab', t); setParams(p, { replace: true }); };
  const setYear = (y: number) => { const p = new URLSearchParams(params); p.set('year', String(y)); setParams(p, { replace: true }); };
  return (
    <Query q={q}>{(d) => {
      if (!business && isBusiness(d.kind)) return <Navigate to={`${path(`businesses/${id}`)}${loc.search}`} replace />;
      const isTrust = d.kind === 'trust' || !!d.trust;
      const openFilings = d.obligations.filter((o) => o.status === 'open');
      const b = business ? bq.data : undefined;
      const warn = b ? eligible(b) : null;
      const growth = b ? change(b.book.income, b.prior_book?.income) : null;
      const years = [...new Set([thisYear, thisYear - 1, thisYear - 2, ...(b?.pnl.years ?? [])])].sort((x, y) => y - x);
      const tabs = business
        ? [{ id: 'overview', label: 'Overview' }, { id: 'pnl', label: 'P&L' }, { id: 'taxes', label: 'Taxes' }, { id: 'transactions', label: 'Transactions', count: counts.transactions },
          { id: 'people', label: 'People & roles', count: counts.people }, { id: 'ownership', label: 'Ownership & holdings' },
          { id: 'filings', label: 'Filings', count: counts.filings }, { id: 'insurance', label: 'Insurance' }, { id: 'documents', label: 'Documents', count: d.vault.length }]
        : [{ id: 'overview', label: 'Overview' }, { id: 'people', label: 'People & roles', count: counts.people },
          { id: 'ownership', label: 'Ownership & holdings' }, { id: 'filings', label: 'Filings', count: counts.filings }, ...(isTrust ? [{ id: 'trust', label: 'Trust terms' }] : []),
          { id: 'documents', label: 'Documents', count: d.vault.length }];
      return (
        <div className="space-y-6">
          <PageHeader eyebrow={business ? `Business · ${d.kind === 'llc' ? 'LLC' : humanize(d.kind)}` : d.trust_type ? `${humanize(d.trust_type)} trust` : humanize(d.kind)} title={d.name}
            description={<>{[d.jurisdiction, d.formed_on ? `formed ${date(d.formed_on)}` : null, d.tax_classification ? `taxed as ${humanize(d.tax_classification).toLowerCase()}` : null].filter(Boolean).join(' · ')} · {business
              ? <Link className="link" to={path('businesses')}>All businesses</Link> : <Link className="link" to={path('family')}>All people & entities</Link>}</>}
            actions={<>{business && (
              <label className="field"><span className="sr-only">Year</span>
                <select value={year} onChange={(e) => setYear(Number(e.target.value))}>{years.map((y) => <option key={y} value={y}>{y}</option>)}</select></label>
            )}{d.status && <StatusBadge status={d.status} />}{business && <PrintButton subject="business" id={id} />}<button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button></>} />
          {business ? (
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
              <Stat label={`Revenue ${year}`} value={b ? money(b.book.income, { compact: true }) : '—'}
                hint={growth != null ? `${growth >= 0 ? '+' : ''}${(growth * 100).toFixed(0)}% vs ${year - 1}` : b?.connection?.last_success_at ? `Synced ${relative(b.connection.last_success_at)}` : undefined} />
              <Stat label="Net profit" value={b ? money(b.book.net, { compact: true }) : '—'} tone={b && Number(b.book.net) < 0 ? 'negative' : 'neutral'}
                hint={b && Number(b.book.income) ? `${((Number(b.book.net) / Number(b.book.income)) * 100).toFixed(0)}% margin` : undefined} />
              <Stat label="Owners" value={String(d.owners.length)} hint={d.owners.map((o) => `${o.name} ${pct(o.fraction, 0)}`).join(', ') || 'Not recorded'} />
              <Stat label="Next filing" value={openFilings[0] ? date(openFilings[0].due_on) : '—'} tone={openFilings.some((o) => o.overdue) ? 'negative' : 'neutral'} hint={openFilings[0]?.title} />
            </div>
          ) : (
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Stat label="Holds" value={money(d.value, { compact: true })} hint={`${d.holdings.length + d.accounts.length} item${d.holdings.length + d.accounts.length === 1 ? '' : 's'}`} />
            <Stat label="People with roles" value={String(d.roles.filter((r) => r.current).length)} hint={d.roles.filter((r) => r.current).slice(0, 2).map((r) => r.person).join(', ') || undefined} />
            <Stat label="Owners" value={String(d.owners.length)} hint={d.owners.map((o) => `${o.name} ${pct(o.fraction, 0)}`).join(', ') || 'Not recorded'} />
            <Stat label="Next filing" value={openFilings[0] ? date(openFilings[0].due_on) : '—'} tone={openFilings.some((o) => o.overdue) ? 'negative' : 'neutral'} hint={openFilings[0]?.title} />
          </div>
          )}
          <Tabs value={tab} onChange={setTab} tabs={tabs} />
          {business && tab === 'overview' && (
            <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
              {d.status !== 'dissolved' && warn && <div className="xl:col-span-2"><Notice tone="warning">{warn}</Notice></div>}
              <Card title={`Books, ${year}`} subtitle={b ? `Cash basis · ${b.lines} cash events${b.connection ? ` · ${b.connection.label}` : ''}` : undefined}
                actions={<button className="btn-ghost btn-sm" onClick={() => setTab('pnl')}>Open P&amp;L</button>}>
                {b ? <KeyValue items={[
                  ['Income', <span key="i"><Money value={b.book.income} cents />{b.prior_book && <span className="ml-2 text-xs text-muted">{year - 1}: <Money value={b.prior_book.income} /></span>}</span>],
                  ['Cost of goods sold', <Money key="c" value={b.book.cogs} cents />],
                  ['Expenses', <span key="e"><Money value={b.book.expense} cents />{b.prior_book && <span className="ml-2 text-xs text-muted">{year - 1}: <Money value={b.prior_book.expense} /></span>}</span>],
                  ['Net profit', <span key="n" className="font-semibold"><Money value={b.book.net} cents />{b.prior_book && <span className="ml-2 text-xs font-normal text-muted">{year - 1}: <Money value={b.prior_book.net} /></span>}</span>],
                  ['Schedule C net', <button key="s" className="link" onClick={() => setTab('taxes')}><Money value={b.schedule_c.net} cents /></button>],
                ]} /> : <p className="text-sm text-muted">Loading books…</p>}
              </Card>
              <Card title="Details"><KeyValue items={[['Kind', humanize(d.kind)], ['Jurisdiction', d.jurisdiction ?? '—'], ['Formed', date(d.formed_on)], ['Tax classification', humanize(d.tax_classification ?? '—')],
                ['EIN', (rec.data?._redacted ?? []).includes('ein_last4') ? '•••' : rec.data?.ein_last4 ? `••-•••${String(rec.data.ein_last4)}` : '—'], ['Registered agent', String(rec.data?.registered_agent ?? '—')],
                ['Fiscal year end', String(rec.data?.fiscal_year_end ?? '—')], ['Accounting', humanize(String(rec.data?.accounting_basis ?? '—'))],
                ['People', d.roles.filter((r) => r.current).map((r) => `${r.person} (${humanize(r.role).toLowerCase()})`).join(', ') || '—']]} /></Card>
              <Card title="Upcoming filings" pad={false} actions={<button className="btn-ghost btn-sm" onClick={() => setTab('filings')}>All filings</button>}>{openFilings.length ? <ul className="divide-y divide-line">{openFilings.slice(0, 6).map((o) => (
                <li key={o.id} className="flex items-center gap-3 px-5 py-2.5"><DueChip date={o.due_on} status={o.overdue ? 'expired' : 'expiring'} /><span className="flex-1">{o.title}<span className="block text-xs text-muted">{humanize(o.kind)}{o.responsible ? ` · ${o.responsible}` : ''}</span></span></li>
              ))}</ul> : <p className="px-5 py-4 text-sm text-muted">No open filings.</p>}</Card>
              <Card title="Accounts & policies" pad={false} actions={<button className="btn-ghost btn-sm" onClick={() => setTab('insurance')}>Insurance</button>}>{d.accounts.length + d.policies.length ? <ul className="divide-y divide-line">
                {d.accounts.map((a) => <li key={a.id} className="flex justify-between px-5 py-2.5"><span><Link className="link" to={path(`accounts/${a.id}`)}>{a.name}</Link><span className="block text-xs text-muted">{a.institution ?? humanize(a.kind)}</span></span><Money value={a.value} /></li>)}
                {d.policies.map((p) => <li key={p.id} className="flex justify-between px-5 py-2.5"><span><Link className="link" to={path(`insurance/${p.id}`)}>{p.name}</Link><span className="block text-xs text-muted">{humanize(p.kind)}</span></span><StatusBadge status={p.status} /></li>)}
              </ul> : <p className="px-5 py-4 text-sm text-muted">No accounts or policies titled to this business. Coverage that names it is on the Insurance tab.</p>}</Card>
            </div>
          )}
          {business && tab === 'pnl' && <Card title={`Profit & loss · ${d.name}`}><Query q={bq}>{(x) => <ProfitAndLoss pnl={x.pnl} name={d.name} />}</Query></Card>}
          {business && tab === 'taxes' && (
            <div className="space-y-6">
              <Query q={bq}>{(x) => (
                <Card title={`Schedule C view, ${year}`} subtitle="How the tax engine sees these books">
                  {warn && <div className="mb-3"><Notice tone="warning">{warn}</Notice></div>}
                  <ScheduleCView b={x} />
                </Card>
              )}</Query>
              <ResourceSection type="tax_documents" title="Tax forms" filter={{ entity_id: id }} defaults={{ entity_id: id }} description="1099-NEC, 1099-K, K-1 and other forms issued to or by this business." />
              <ResourceSection type="entity_classifications" title="Classification history" filter={{ entity_id: id }} description="Tax classification over time (e.g. disregarded → S corporation) with effective dates and elections." />
            </div>
          )}
          {business && tab === 'transactions' && <ResourceSection type="business_ledger_lines" title="Cash events" filter={{ entity_id: id }} description="Read-only lines imported from the business's books." />}
          {business && tab === 'insurance' && (
            <div className="space-y-6">
              <EntityCoverage entityId={id} revenue={b?.book.income} card />
              {d.policies.length > 0 && <Card title="Policies it owns" pad={false}><ul className="divide-y divide-line">{d.policies.map((p) => <li key={p.id} className="flex justify-between px-5 py-2.5"><span><Link className="link" to={path(`insurance/${p.id}`)}>{p.name}</Link><span className="block text-xs text-muted">{humanize(p.kind)}</span></span><Money value={p.face_amount} /></li>)}</ul></Card>}
            </div>
          )}
          {!business && tab === 'overview' && (
            <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
              <Card title="Details"><KeyValue items={[['Kind', humanize(d.kind)], ['Jurisdiction', d.jurisdiction ?? '—'], ['Formed', date(d.formed_on)], ['Tax classification', humanize(d.tax_classification ?? '—')],
                ['EIN', (rec.data?._redacted ?? []).includes('ein_last4') ? '•••' : rec.data?.ein_last4 ? `••-•••${String(rec.data.ein_last4)}` : '—'], ['Registered agent', String(rec.data?.registered_agent ?? '—')],
                ['Fiscal year end', String(rec.data?.fiscal_year_end ?? '—')], ['Accounting', humanize(String(rec.data?.accounting_basis ?? '—'))]]} /></Card>
              <Card title="Upcoming filings" pad={false}>{openFilings.length ? <ul className="divide-y divide-line">{openFilings.slice(0, 6).map((o) => (
                <li key={o.id} className="flex items-center gap-3 px-5 py-2.5"><DueChip date={o.due_on} status={o.overdue ? 'expired' : 'expiring'} /><span className="flex-1">{o.title}<span className="block text-xs text-muted">{humanize(o.kind)}{o.responsible ? ` · ${o.responsible}` : ''}</span></span></li>
              ))}</ul> : <p className="px-5 py-4 text-sm text-muted">No open filings.</p>}</Card>              {!isTrust && <EntityCoverage entityId={id} card />}              {isTrust && d.trust && <Card title="Trust summary" className="xl:col-span-2"><KeyValue items={[['Type', humanize(d.trust.trust_type)], ['Revocable', d.trust.revocable ? 'Yes' : 'No'], ['Grantor trust', d.trust.grantor_trust ? 'Yes' : 'No'],
                ['Funding', humanize(d.trust.funding_status ?? 'unknown')], ['Settlors', d.trust.settlors.map((s) => s.name).join(', ') || '—'], ['GST exempt', d.trust.gst_exempt ? 'Yes' : 'No']]} /></Card>}
            </div>
          )}
          {tab === 'people' && (
            <div className="space-y-6">
              {d.roles.length > 0 && <Card title="People" subtitle="One person can hold several roles; each is a separate record below." pad={false}><ul className="divide-y divide-line">
                {[...new Set(d.roles.map((r) => r.person_id))].map((pid) => {
                  const mine = d.roles.filter((r) => r.person_id === pid);
                  return (
                    <li key={pid} className="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5"><Link className="link" to={path(`family/people/${pid}`)}>{mine[0]!.person}</Link>
                      <span className="flex flex-wrap justify-end gap-1.5">{mine.map((r) => (
                        <span key={r.id} className={`badge ${r.current ? 'bg-sunken text-ink-soft' : 'bg-sunken text-muted line-through'}`}
                          title={`${humanize(r.role)}${r.effective_from ? ` since ${date(r.effective_from)}` : ''}${r.current ? '' : ` until ${date(r.effective_to)}`}`}>{humanize(r.role)}</span>
                      ))}</span></li>
                  );
                })}</ul></Card>}
              <ResourceSection type="control_roles" title="Roles" filter={{ entity_id: id }} description="Managers, members, officers, directors, trustees, successor trustees, protectors and signatories." />
            </div>
          )}
          {tab === 'ownership' && (
            <div className="space-y-6">
              <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <Card title="Owned by" pad={false}>{d.owners.length ? <ul className="divide-y divide-line">{d.owners.map((o, i) => (
                  <li key={i} className="flex justify-between px-5 py-2.5">{o.owner_type === 'person' ? <Link className="link" to={path(`family/people/${o.owner_id}`)}>{o.name}</Link> : <Link className="link" to={path(`family/entities/${o.owner_id}`)}>{o.name}</Link>}
                    <span className="num">{pct(o.fraction, 1)}{o.basis ? <span className="ml-1 text-xs text-muted">{humanize(o.basis)}</span> : null}</span></li>
                ))}</ul> : <p className="px-5 py-4 text-sm text-muted">Owners not recorded.</p>}</Card>
                <Card title="What it holds" pad={false}>{d.holdings.length + d.accounts.length ? <ul className="divide-y divide-line">
                  {d.holdings.map((h, i) => <li key={i} className="flex justify-between px-5 py-2.5"><span>{LINK[h.subject_type] ? <Link className="link" to={path(`${LINK[h.subject_type]}/${h.subject_id}`)}>{h.name}</Link> : h.name}<span className="block text-xs text-muted">{humanize(h.subject_type)} · {pct(h.fraction, 0)}</span></span><Money value={h.value != null ? h.value * h.fraction : null} /></li>)}
                  {d.accounts.map((a) => <li key={a.id} className="flex justify-between px-5 py-2.5"><span><Link className="link" to={path(`accounts/${a.id}`)}>{a.name}</Link><span className="block text-xs text-muted">{a.institution ?? humanize(a.kind)}</span></span><Money value={a.value} /></li>)}
                </ul> : <p className="px-5 py-4 text-sm text-muted">Nothing titled to this entity yet.</p>}</Card>
              </div>
              {d.policies.length > 0 && <Card title="Policies it owns" pad={false}><ul className="divide-y divide-line">{d.policies.map((p) => <li key={p.id} className="flex justify-between px-5 py-2.5"><span>{p.name}<span className="block text-xs text-muted">{humanize(p.kind)}</span></span><Money value={p.face_amount} /></li>)}</ul></Card>}
              {d.beneficiary_of.length > 0 && <Card title="Named as beneficiary" pad={false}><ul className="divide-y divide-line">{d.beneficiary_of.map((b, i) => <li key={i} className="flex justify-between px-5 py-2.5"><span>{b.name}<span className="block text-xs text-muted">{humanize(b.subject_type)} · {b.tier ?? 'primary'}</span></span><span className="num">{pct(b.share, 0)}</span></li>)}</ul></Card>}
              <ResourceSection type="ownership_interests" title="Ownership records" filter={{ subject_type: 'entity', subject_id: id }} description="Who owns this entity, with fractions that total 100%." />
            </div>
          )}
          {tab === 'filings' && <EntityFilings entityId={id} scopeId={String(rec.data?.scope_id ?? d.scope_id ?? '')} />}
          {tab === 'trust' && (
            <div className="space-y-6">
              <ResourceSection type="trust_details" title="Trust terms" filter={{ entity_id: id }} />
              <ResourceSection type="estate_documents" title="Trust documents" filter={{ entity_id: id }} />
            </div>
          )}
          {tab === 'documents' && (
            <div className="space-y-6">
              <DocumentsSection subjectType="entity" subjectId={id} scopeId={String(rec.data?.scope_id ?? '')} docs={d.vault} />
              {!business && <ResourceSection type="entity_classifications" title="Classification history" filter={{ entity_id: id }} description="Tax classification over time (e.g. disregarded → S corporation) with effective dates and elections." />}
            </div>
          )}
          <Dialog open={edit} onClose={() => setEdit(false)} title={`Edit ${d.name}`} wide>
            {meta && rec.data && <ResourceForm meta={meta} record={rec.data} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
      );
    }}</Query>
  );
}

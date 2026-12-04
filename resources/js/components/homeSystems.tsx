import { Fragment, useState, type ReactNode } from 'react';
import { Link, useSearchParams } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { useArchiveResource, useResource, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { ResourceForm, ResourceSection, SectionHeader, useMetaFor, useView, ViewToggle } from './resource';
import { Card, Dialog, ErrorState, Loading, Money, Notice, Query, StatPanel } from './ui';
import { DocumentsSection } from './documents';
import { date, humanize, money } from '../lib/format';

export interface SystemWarranty { id: string; kind: string; coverage: string | null; covers: string | null; provider: string; starts_on: string; ends_on: string | null; status: 'active' | 'lifetime' | 'expired' | 'future' }
export interface HomeSystem {
  id: string; edit_version: number; scope_id: string; name: string; kind: string; category: string; location: string | null; manufacturer: string | null; model: string | null;
  capacity: string | null; fuel: string | null; origin: string | null; installed_on: string | null; install_date_estimated: boolean; improvement_id: string | null;
  quality_tier: string; coverage_class: string | null; installation?: string | null; condition: string | null; status: string; removed_on: string | null; purchase_cost: string | null; age_years: number | null;
  life: { low: number; high: number; expected: number; source: string; end_on: string | null; used_pct: number | null; status: 'ok' | 'plan' | 'past' | 'unknown' } | null;
  warranty: { status: 'active' | 'lifetime' | 'none'; until: string | null; provider: string | null; count: number }; warranties: SystemWarranty[];
  service: { status: 'overdue' | 'due' | 'scheduled' | 'no_history' | 'none'; interval_months: number | null; task: string | null; next_on: string | null; count: number;
    last_on: string | null; last_summary: string | null; total_cost: string; out_of_pocket: string; covered: string };
  replacement: { value: string; low: string | null; high: string | null; method: string; as_of: string | null; source: 'record' | 'estimate' | 'catalog'; basis: string | null } | null;
  acv: string | null;
}
export interface HomeContents { total: string; count: number; unvalued: number; scheduled: number;
  items: { id: string; name: string; kind: string; value: string | null; basis: string | null; scheduled: boolean }[] }

interface ClassTotal { label: string; count: number; replacement: string; acv: string; unpriced: number }
export interface HomeInventory {
  property: { id: string; name: string; kind: string };
  systems: HomeSystem[];
  summary: { count: number; retired: number; needs_repair: number; under_warranty: number; service_due: number; end_of_life: number; service_cost: string; out_of_pocket: string;
    covered_by_others: string; replacement: string; by_class: Record<string, ClassTotal> };
  missing: { label: string; kinds: string[] }[];
  coverage: { policies: { id: string; name: string }[]; classes: Record<string, { limit: string | null; inventory: string; share_pct: number | null; belongings?: string }>; equipment_breakdown: boolean } | null;
  contents: HomeContents | null;
  categories: Record<string, string>;
  note: string;
}

/** Systems shown by default (retired / replaced ones sit behind "Show retired"). */
export const isActiveSystem = (s: { status: string }) => s.status === 'in_service' || s.status === 'needs_repair';

export function useHomeInventory(propertyId: string) {
  return useWsQuery<HomeInventory>(['home-systems', propertyId], `properties/${propertyId}/systems`);
}

const METHOD: Record<string, string> = { catalog_estimate: 'catalog estimate', indexed_purchase: 'price paid, indexed', quote: 'quote', receipt: 'receipt', ai_research: 'AI-researched', appraisal: 'appraisal', owner: 'owner estimate' };

function Chip({ tone, children }: { tone: 'ok' | 'warn' | 'bad' | 'muted'; children: ReactNode }) {
  const cls = { ok: 'bg-positive/10 text-positive', warn: 'bg-gold-tint text-warning', bad: 'bg-negative/10 text-negative', muted: 'bg-sunken text-muted' }[tone];
  return <span className={`badge ${cls}`}>{children}</span>;
}

/** Age against expected life as a bar, with the numbers in text for screen readers and the table view. */
function LifeBar({ s }: { s: HomeSystem }) {
  if (!s.life) return <span className="text-xs text-muted">No typical life for this kind</span>;
  if (s.age_years === null) return <span className="text-xs text-muted">Typical life {s.life.low}–{s.life.high} yrs · add the install date</span>;
  const pct = Math.min(100, s.life.used_pct ?? 0);
  const color = s.life.status === 'past' ? 'bg-negative' : s.life.status === 'plan' ? 'bg-warning' : 'bg-pine';
  const label = `${s.age_years} of about ${s.life.expected} years${s.install_date_estimated ? ' (install date estimated)' : ''}`;
  return (
    <div className="space-y-1">
      <div className="h-1.5 w-full rounded-full bg-sunken" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct} aria-label={`Life used: ${label}`}>
        <div className={`h-1.5 rounded-full ${color}`} style={{ width: `${pct}%` }} />
      </div>
      <p className="text-xs text-muted">{s.age_years} yrs{s.install_date_estimated ? ' (est.)' : ''} · typical {s.life.low}–{s.life.high}{s.life.status === 'past' ? ' · past expected life' : s.life.status === 'plan' ? ' · plan replacement' : ''}</p>
    </div>
  );
}

function WarrantyChip({ s }: { s: HomeSystem }) {
  if (s.warranty.status === 'lifetime') return <Chip tone="ok">Lifetime warranty</Chip>;
  if (s.warranty.status === 'active') return <Chip tone="ok">Warranty to {date(s.warranty.until)}</Chip>;
  return s.warranty.count ? <Chip tone="muted">Warranty expired</Chip> : null;
}

function ServiceChip({ s }: { s: HomeSystem }) {
  const st = s.service.status;
  if (st === 'overdue') return <Chip tone="bad">Service overdue {date(s.service.next_on)}</Chip>;
  if (st === 'due') return <Chip tone="warn">Service due {date(s.service.next_on)}</Chip>;
  if (st === 'scheduled') return <Chip tone="muted">Next service {date(s.service.next_on)}</Chip>;
  if (st === 'no_history') return <Chip tone="muted">No service on record</Chip>;
  return null;
}

function Replacement({ s, inline }: { s: HomeSystem; inline?: boolean }) {
  if (!s.replacement) return <span className="text-xs text-muted">Not priced</span>;
  const how = METHOD[s.replacement.method] ?? humanize(s.replacement.method);
  return inline ? <span><Money value={s.replacement.value} /> <span className="text-xs text-muted">{how}</span></span> : (
    <div className="text-right">
      <p className="num font-medium"><Money value={s.replacement.value} /></p>
      <p className="text-xs text-muted">to replace · {how}</p>
    </div>
  );
}

function SystemCard({ s }: { s: HomeSystem }) {
  const sub = [humanize(s.kind), s.installation === 'built_in' ? 'Built in' : s.installation === 'freestanding' ? 'Freestanding' : null,
    [s.manufacturer, s.model].filter(Boolean).join(' '), s.location].filter(Boolean).join(' · ');
  return (
    <div className="space-y-3">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="truncate font-medium">{s.name}</p>
          <p className="truncate text-xs text-muted">{sub}</p>
        </div>
        <Replacement s={s} />
      </div>
      <LifeBar s={s} />
      <div className="flex flex-wrap gap-1.5">
        {s.status === 'needs_repair' && <Chip tone="bad">Needs repair</Chip>}
        <WarrantyChip s={s} />
        <ServiceChip s={s} />
      </div>
    </div>
  );
}

function SystemTable({ rows, onOpen }: { rows: HomeSystem[]; onOpen: (s: HomeSystem) => void }) {
  return (
    <div className="table-wrap">
      <table className="data-table">
        <thead><tr><th scope="col">System</th><th scope="col">Installed</th><th scope="col">Life</th><th scope="col">Warranty</th><th scope="col">Service</th><th scope="col" className="text-right">Replacement</th></tr></thead>
        <tbody>{rows.map((s) => (
          <tr key={s.id} className="cursor-pointer" onClick={() => onOpen(s)}>
            <td><button type="button" className="link text-left" onClick={(e) => { e.stopPropagation(); onOpen(s); }}>{s.name}</button>
              <span className="block text-xs text-muted">{[humanize(s.kind), s.installation === 'built_in' ? 'Built in' : s.installation === 'freestanding' ? 'Freestanding' : null, s.manufacturer, s.location].filter(Boolean).join(' · ')}</span></td>
            <td>{s.installed_on ? `${date(s.installed_on)}${s.install_date_estimated ? ' (est.)' : ''}` : '—'}</td>
            <td>{s.life && s.age_years !== null ? `${s.age_years} / ${s.life.low}–${s.life.high} yrs` : '—'}</td>
            <td>{s.warranty.status === 'lifetime' ? 'Lifetime' : s.warranty.status === 'active' ? `To ${date(s.warranty.until)}` : s.warranty.count ? 'Expired' : '—'}</td>
            <td>{s.service.next_on ? `${s.service.status === 'overdue' ? 'Overdue ' : ''}${date(s.service.next_on)}` : s.service.status === 'no_history' ? 'No record' : '—'}</td>
            <td className="text-right">{s.replacement ? <Money value={s.replacement.value} /> : '—'}</td>
          </tr>
        ))}</tbody>
      </table>
    </div>
  );
}

/** One system: what the app knows about it, its edit form, warranties, service visits and documents. */
function SystemDialog({ id, inv, scopeId, propertyId, onClose, defaults }: { id: string | 'new'; inv: HomeInventory; scopeId: string; propertyId: string; onClose: () => void; defaults?: Record<string, unknown> }) {
  const meta = useMetaFor('home_systems');
  const rec = useResource('home_systems', id === 'new' ? undefined : id);
  const archive = useArchiveResource('home_systems');
  const s = inv.systems.find((x) => x.id === id);
  const hidden = ['property_id'];
  const title = id === 'new' ? 'Add a system or fixture' : s?.name ?? 'System';
  return (
    <Dialog open onClose={onClose} title={title} wide>
      {!meta ? <Loading /> : id === 'new' ? (
        <ResourceForm meta={meta} defaults={{ property_id: propertyId, scope_id: scopeId, quality_tier: 'standard', status: 'in_service', ...defaults }} hidden={hidden} onSaved={onClose} onCancel={onClose} />
      ) : rec.isLoading ? <Loading /> : !rec.data ? <ErrorState error={rec.error} retry={() => rec.refetch()} /> : (
        <div className="space-y-6">
          {s && (
            <dl className="grid grid-cols-1 gap-3 rounded-lg bg-sunken/50 p-4 text-sm sm:grid-cols-3">
              <div><dt className="text-xs text-muted">Age and life</dt><dd>{s.age_years !== null && s.life ? `${s.age_years} yrs of ~${s.life.expected}` : 'Add the install date'}{s.life?.end_on ? ` · replace ~${date(s.life.end_on)}` : ''}</dd></div>
              <div><dt className="text-xs text-muted">Replacement cost</dt><dd><Replacement s={s} inline />{s.acv && <span className="block text-xs text-muted">Actual cash value ~{money(s.acv)}</span>}{s.replacement?.basis && <span className="block text-xs text-muted">{s.replacement.basis}</span>}</dd></div>
              <div><dt className="text-xs text-muted">Service</dt><dd>{s.service.count ? `${s.service.count} visit${s.service.count === 1 ? '' : 's'} · ${money(s.service.out_of_pocket)} out of pocket` : 'No visits recorded'}
                {Number(s.service.covered) > 0 && <span className="block text-xs text-muted">{money(s.service.covered)} paid by warranties or others</span>}
                {s.service.task && <span className="block text-xs text-muted">{s.service.task}{s.service.interval_months ? ` · every ${s.service.interval_months} months` : ''}</span>}</dd></div>
            </dl>
          )}
          <ResourceForm key={rec.data.id} meta={meta} record={rec.data} hidden={hidden} onSaved={onClose} onCancel={onClose} />
          <ResourceSection type="home_system_services" filter={{ system_id: id }} compact noun="service visit" title="Service history"
            columns={['service_on', 'kind', 'summary', 'cost', 'paid_by', 'out_of_pocket']} defaults={{ service_on: new Date().toISOString().slice(0, 10), kind: 'repair', scope_id: rec.data.scope_id }}
            description="Maintenance, repairs and inspections: what was done, what it cost and who paid. Warranty work is paid by the warranty with anything you paid as out of pocket. A repair on a system marked as needing repair puts it back in service." />
          <ResourceSection type="home_system_warranties" filter={{ system_id: id }} compact noun="warranty" title="Warranties"
            columns={['kind', 'coverage', 'covers', 'provider', 'starts_on', 'ends_on']} defaults={{ starts_on: rec.data.installed_on ?? undefined, scope_id: rec.data.scope_id }}
            description="Manufacturer, installer, extended and home-warranty cover. Record parts and labor separately when they end on different dates; an action item comes up 60 days before each ends." />
          <DocumentsSection subjectType="home_system" subjectId={id} scopeId={String(rec.data.scope_id ?? scopeId)} docType="manual" title="Manuals, receipts & warranty papers"
            description="They also appear under the property's documents." />
          <div className="flex items-center justify-between border-t border-line pt-4 text-xs text-muted">
            <span>Version {rec.data.edit_version} · updated {date(rec.data.updated_at)}</span>
            <button className="btn-danger btn-sm" disabled={archive.isPending}
              onClick={() => { const r = rec.data!; if (confirm('Archive this system? Use status Replaced or Removed instead to keep its history in the inventory.')) archive.mutate({ id: r.id, version: r.edit_version }, { onSuccess: onClose }); }}>Archive</button>
          </div>
        </div>
      )}
    </Dialog>
  );
}

function CoverageTable({ inv }: { inv: HomeInventory }) {
  const c = inv.coverage;
  if (!c) return null;
  const classes = Object.entries(inv.summary.by_class);
  return (
    <Card title="Inventory against the homeowners policy" subtitle={c.policies.length ? `Limits from ${c.policies.map((p) => p.name).join(', ')}` : 'No homeowners policy covering this home is on file'}>
      <div className="table-wrap">
        <table className="data-table">
          <thead><tr><th scope="col">Coverage</th><th scope="col" className="text-right">Systems</th><th scope="col" className="text-right">Replacement cost</th><th scope="col" className="text-right">Actual cash value</th><th scope="col" className="text-right">Policy limit</th><th scope="col" className="text-right">Share of limit</th></tr></thead>
          <tbody>{classes.map(([k, t]) => {
            const row = c.classes[k];
            const kept = k === 'personal_property' ? inv.contents : null;
            const pct = row?.share_pct ?? null;
            const shareCls = `text-right num ${pct !== null && pct >= (k === 'personal_property' ? 50 : 100) ? 'text-negative' : ''}`;
            if (kept) return (
              <Fragment key={k}>
                <tr>
                  <th scope="row" className="font-normal">{t.label}<span className="block text-xs text-muted">Freestanding appliances</span></th>
                  <td className="text-right num">{t.count}{t.unpriced ? <span className="block text-xs text-muted">{t.unpriced} not priced</span> : null}</td>
                  <td className="text-right"><Money value={t.replacement} /></td>
                  <td className="text-right"><Money value={t.acv} /></td>
                  <td className="text-right" rowSpan={2}>{row?.limit ? <Money value={row.limit} /> : <span className="text-muted">Not recorded</span>}</td>
                  <td className={shareCls} rowSpan={2}>{pct !== null ? `${pct}%` : '—'}</td>
                </tr>
                <tr>
                  <th scope="row" className="font-normal pl-6 text-ink-soft">Belongings stored here<span className="block text-xs text-muted">From Assets</span></th>
                  <td className="text-right num">{kept.count}{kept.unvalued ? <span className="block text-xs text-muted">{kept.unvalued} not valued</span> : null}</td>
                  <td className="text-right"><Money value={kept.total} /></td>
                  <td className="text-right text-muted">—</td>
                </tr>
              </Fragment>
            );
            return (
              <tr key={k}>
                <th scope="row" className="font-normal">{t.label}</th>
                <td className="text-right num">{t.count}{t.unpriced ? <span className="block text-xs text-muted">{t.unpriced} not priced</span> : null}</td>
                <td className="text-right"><Money value={t.replacement} /></td>
                <td className="text-right"><Money value={t.acv} /></td>
                <td className="text-right">{row?.limit ? <Money value={row.limit} /> : <span className="text-muted">Not recorded</span>}</td>
                <td className={shareCls}>{pct !== null ? `${pct}%` : '—'}</td>
              </tr>
            );
          })}</tbody>
        </table>
      </div>
      <p className="mt-3 text-xs text-muted">Built-in systems are rebuilt under the dwelling limit, which should cover the whole house. Freestanding appliances count against personal property together with
        belongings — {inv.contents ? 'the items recorded in Assets as stored here are included above, at their replacement appraisal, market value or cost; anything not recorded still counts' : 'furniture, clothing and electronics; set an asset\'s "Stored at" to this home to include it'}.
        Vehicles and boats kept here are insured on their own policies and are not counted.
        {!c.equipment_breakdown && ' No equipment breakdown coverage is recorded: it pays for mechanical and electrical failure, which the base policy excludes.'}</p>
    </Card>
  );
}

/** Personal-property assets whose "Stored at" is this home, with the value counted toward its contents limit. */
function BelongingsCard({ contents }: { contents: HomeContents }) {
  const { path } = useWorkspace();
  return (
    <Card title="Belongings stored here" subtitle={`${contents.count} item${contents.count === 1 ? '' : 's'} from Assets · ${money(contents.total)} counted toward personal property`
      + (contents.scheduled ? ` · ${contents.scheduled} also scheduled on a valuables policy` : '')}>
      <div className="table-wrap">
        <table className="data-table">
          <thead><tr><th scope="col">Item</th><th scope="col">Kind</th><th scope="col" className="text-right">Value</th><th scope="col">Based on</th></tr></thead>
          <tbody>{contents.items.map((i) => (
            <tr key={i.id}>
              <td><Link className="font-medium hover:underline" to={path(`assets/${i.id}`)}>{i.name}</Link>{i.scheduled && <span className="ml-2 badge bg-sunken text-ink-soft">Scheduled</span>}</td>
              <td>{humanize(i.kind)}</td>
              <td className="text-right">{i.value ? <Money value={i.value} /> : <span className="text-muted">Not valued</span>}</td>
              <td className="text-sm text-muted">{i.basis ? humanize(i.basis) : 'Add a cost or appraisal'}</td>
            </tr>
          ))}</tbody>
        </table>
      </div>
    </Card>
  );
}

/** The Systems & fixtures tab: the home inventory with life, warranty and service status, and replacement value against coverage. */
export function HomeSystemsPanel({ property }: { property: AnyRecord }) {
  const propertyId = String(property.id);
  const scopeId = String(property.scope_id ?? '');
  const q = useHomeInventory(propertyId);
  const [params, setParams] = useSearchParams();
  const [view, setView] = useView('home_systems', 'cards');
  const [adding, setAdding] = useState<Record<string, unknown> | null>(null);
  const [showRetired, setShowRetired] = useState(false);
  const open = params.get('system');
  const setOpen = (id: string | null) => setParams((p) => { const n = new URLSearchParams(p); if (id) n.set('system', id); else n.delete('system'); return n; }, { replace: true });
  return (
    <Query q={q}>
      {(inv) => {
        const active = inv.systems.filter(isActiveSystem);
        const retired = inv.systems.filter((s) => !active.includes(s));
        const groups = Object.entries(inv.categories).map(([k, label]) => ({ k, label, rows: active.filter((s) => s.category === k) })).filter((g) => g.rows.length);
        const sm = inv.summary;
        return (
          <div className="space-y-6">
            <StatPanel items={[
              { label: 'Replacement cost', value: <Money value={sm.replacement} />, hint: `${sm.count} system${sm.count === 1 ? '' : 's'} in service` },
              { label: 'Under warranty', value: String(sm.under_warranty) },
              { label: 'Service due', value: String(sm.service_due), tone: sm.service_due ? 'negative' : undefined },
              { label: 'Near end of life', value: String(sm.end_of_life), hint: 'Within 2 years or past typical life' },
              { label: 'Service paid', value: <Money value={sm.out_of_pocket} />, hint: Number(sm.covered_by_others) > 0 ? `${money(sm.covered_by_others)} covered by warranties` : 'Out of pocket, all visits' },
            ]} />
            {sm.needs_repair > 0 && <Notice tone="warning">{sm.needs_repair} system{sm.needs_repair === 1 ? ' needs' : 's need'} repair. Log the repair on the system when it is done.</Notice>}
            <section className="card">
              <SectionHeader title="Systems & fixtures"
                description="Mechanical systems, appliances and fixtures in the home: where each came from, its age against typical life, warranties and service. Open one to log a service visit, add a warranty or attach its manual. Lifespans and replacement costs without your own figure are catalog estimates.">
                <ViewToggle label="Systems view" view={view} onChange={setView} />
                <button className="btn-primary btn-sm" onClick={() => setAdding({})}>Add</button>
              </SectionHeader>
              <div className="card-pad space-y-6">
                {inv.missing.length > 0 && (
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    <span className="text-muted">Not yet recorded:</span>
                    {inv.missing.map((m) => (
                      <button key={m.label} type="button" className="btn-secondary btn-sm" onClick={() => setAdding({ kind: m.kinds[0], name: m.label })}>+ {m.label}</button>
                    ))}
                  </div>
                )}
                {active.length === 0 ? <p className="text-sm text-muted">Nothing recorded yet. Add the furnace, water heater, appliances and other systems, or ask the assistant to build the inventory from the improvement invoices and manuals in the vault.</p>
                  : groups.map((g) => (
                    <section key={g.k} aria-label={g.label}>
                      <div className="mb-2 flex items-baseline justify-between gap-2 border-b border-line pb-1">
                        <h3 className="font-medium">{g.label} <span className="text-xs font-normal text-muted">{g.rows.length}</span></h3>
                        <span className="num text-sm text-muted"><Money value={String(g.rows.reduce((t, s) => t + Number(s.replacement?.value ?? 0), 0))} /></span>
                      </div>
                      {view === 'cards' ? (
                        <ul className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                          {g.rows.map((s) => (
                            <li key={s.id} className="relative rounded-xl border border-line bg-surface transition hover:border-pine/50 hover:shadow-sm focus-within:border-pine">
                              <button type="button" onClick={() => setOpen(s.id)} aria-label={`Open ${s.name}`} className="absolute inset-0 rounded-xl focus:outline-none" />
                              <div className="pointer-events-none relative p-5"><SystemCard s={s} /></div>
                            </li>
                          ))}
                        </ul>
                      ) : <SystemTable rows={g.rows} onOpen={(s) => setOpen(s.id)} />}
                    </section>
                  ))}
                {retired.length > 0 && (
                  <div>
                    <button type="button" className="link text-sm" aria-expanded={showRetired} onClick={() => setShowRetired(!showRetired)}>{showRetired ? 'Hide' : 'Show'} {retired.length} replaced or removed</button>
                    {showRetired && <div className="mt-3"><SystemTable rows={retired} onOpen={(s) => setOpen(s.id)} /></div>}
                  </div>
                )}
              </div>
            </section>
            <CoverageTable inv={inv} />
            {inv.contents && <BelongingsCard contents={inv.contents} />}
            <p className="text-xs text-muted">{inv.note}</p>
            {open && <SystemDialog id={open} inv={inv} scopeId={scopeId} propertyId={propertyId} onClose={() => setOpen(null)} />}
            {adding && <SystemDialog id="new" inv={inv} scopeId={scopeId} propertyId={propertyId} defaults={adding} onClose={() => setAdding(null)} />}
          </div>
        );
      }}
    </Query>
  );
}

/** Systems that came from an improvement, shown on the improvement. */
export function ImprovementSystems({ improvementId, propertyId }: { improvementId: string; propertyId: string }) {
  return (
    <ResourceSection type="home_systems" filter={{ improvement_id: improvementId }} compact noun="system" title="Systems & fixtures from this improvement"
      defaults={{ property_id: propertyId, origin: 'improvement' }} hidden={['property_id']} columns={['name', 'kind', 'manufacturer', 'installed_on', 'status']}
      description="Appliances and equipment this work installed. Their warranties and service are on the property's Systems & fixtures tab." />
  );
}

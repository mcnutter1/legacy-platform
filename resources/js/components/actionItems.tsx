import { useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useArchiveResource, useCommand, useMeta, useResource, useSaveResource, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Dialog, FormError, Money } from './ui';
import { DocumentField } from './upload';
import { date, humanize } from '../lib/format';
import { recordPath } from '../lib/paths';

export interface ActionItem {
  key: string; kind: string; title: string; detail: string | null; due_on: string | null; days_left: number | null; urgency: 'now' | 'soon' | 'info';
  subject: { type: string; id: string | null; label: string }; record: { type: string; id: string; version: number | null; scope_id: string | null };
  amount: string | null; snoozed_until: string | null; context?: Record<string, string | null>; link?: string; category?: string;
  review?: { kind: string; domain: string; severity: string; reason: string | null; evidence: Record<string, unknown> | null; created_at: string };
}

export function useActionItems(params: { subject_type?: string; subject_id?: string; snoozed?: boolean } = {}) {
  const query = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined).map(([k, v]) => [k, typeof v === 'boolean' ? (v ? '1' : '0') : v]));
  return useWsQuery<ActionItem[]>(['action-items', query], 'action-items', { query });
}

export const CATEGORY_LABEL: Record<string, string> = { tax: 'Tax', property: 'Property & assets', insurance: 'Insurance', family: 'Family & IDs', estate: 'Estate & entities',
  work: 'Work & equity', accounts: 'Accounts & data', tasks: 'Tasks & decisions' };

const SUBJECT_PATH: Record<string, (id: string) => string> = {
  deductions: () => 'tax/deductions',
  person: (id) => `family/people/${id}`, entity: (id) => `family/entities/${id}`, asset: (id) => `assets/${id}`, property: (id) => `real-estate/${id}`,
  policy: (id) => `insurance/${id}`, tax: (id) => `tax/units/${id}`, governance: () => 'governance', grant: (id) => `employment/grants/${id}`, account: (id) => `accounts/${id}`,
  source: () => 'integrations', insurance: () => 'insurance',
};

const addDays = (iso: string | null | undefined, days: number) => {
  const d = iso ? new Date(`${iso}T12:00:00`) : new Date();
  d.setDate(d.getDate() + days);
  return d.toISOString().slice(0, 10);
};
const addYears = (iso: string | null | undefined, years: number) => {
  const d = iso ? new Date(`${iso}T12:00:00`) : new Date();
  d.setFullYear(d.getFullYear() + years);
  return d.toISOString().slice(0, 10);
};
const today = () => new Date().toISOString().slice(0, 10);

/** "3d overdue" / "Today" / "In 12d" chip coloured by urgency. */
export function WhenChip({ item }: { item: ActionItem }) {
  const d = item.days_left;
  const text = d === null ? 'Missing info' : d < 0 ? `${-d}d overdue` : d === 0 ? 'Today' : d < 60 ? `In ${d}d` : `In ${Math.round(d / 30.4)} mo`;
  const tone = d !== null && d < 0 ? 'bg-negative/10 text-negative' : item.urgency === 'now' ? 'bg-gold-tint text-warning' : item.urgency === 'soon' ? 'bg-info/10 text-info' : 'bg-sunken text-muted';
  return <span className={`badge min-w-20 shrink-0 justify-center ${tone}`}>{text}</span>;
}

/** Clickable action items; each opens the quick-action dialog. */
export function ActionList({ items, empty, limit }: { items: ActionItem[]; empty?: ReactNode; limit?: number }) {
  const [open, setOpen] = useState<ActionItem | null>(null);
  const shown = limit ? items.slice(0, limit) : items;
  return (
    <>
      {shown.length === 0 ? <p className="text-sm text-muted">{empty ?? 'Nothing needs attention.'}</p> : (
        <ul className="divide-y divide-line">{shown.map((i) => (
          <li key={i.key}>
            <button type="button" onClick={() => setOpen(i)} className="flex w-full items-center gap-3 rounded-md px-1 py-2.5 text-left text-sm hover:bg-sunken/50">
              <WhenChip item={i} />
              <span className="min-w-0 flex-1"><span className="block truncate font-medium">{i.title}</span>
                <span className="block truncate text-xs text-muted">{[i.category ? CATEGORY_LABEL[i.category] : null, i.detail, i.due_on ? date(i.due_on) : null, i.snoozed_until ? `snoozed until ${date(i.snoozed_until)}` : null].filter(Boolean).join(' · ')}</span></span>
              {i.amount && <span className="num shrink-0"><Money value={i.amount} /></span>}
              <span aria-hidden className="text-muted">›</span>
            </button>
          </li>
        ))}</ul>
      )}
      {open && <ActionDialog item={open} onClose={() => setOpen(null)} />}
    </>
  );
}

function SnoozeControls({ item, onDone }: { item: ActionItem; onDone: () => void }) {
  const snooze = useCommand<{ key: string; until: string }>('action-items/snooze');
  const unsnooze = useCommand<{ key: string }>('action-items/unsnooze');
  const [custom, setCustom] = useState('');
  const go = (until: string) => snooze.mutate({ key: item.key, until }, { onSuccess: onDone });
  return (
    <div className="space-y-2 border-t border-line pt-4">
      <p className="text-xs font-medium text-ink-soft">{item.snoozed_until ? `Snoozed until ${date(item.snoozed_until)}` : 'Not now? Snooze it'}</p>
      <div className="flex flex-wrap items-center gap-2">
        {[['1 week', 7], ['2 weeks', 14], ['1 month', 30], ['3 months', 91]].map(([l, n]) => (
          <button key={l} type="button" className="btn-secondary btn-sm" disabled={snooze.isPending} onClick={() => go(addDays(null, Number(n)))}>{l}</button>
        ))}
        <input type="date" className="input min-h-9 w-40" aria-label="Snooze until date" min={addDays(null, 1)} value={custom} onChange={(e) => setCustom(e.target.value)} />
        <button type="button" className="btn-ghost btn-sm" disabled={!custom || snooze.isPending} onClick={() => go(custom)}>Snooze</button>
        {item.snoozed_until && <button type="button" className="btn-ghost btn-sm" onClick={() => unsnooze.mutate({ key: item.key }, { onSuccess: onDone })}>Unsnooze</button>}
      </div>
      <FormError error={snooze.error ?? unsnooze.error} />
    </div>
  );
}

/** Quick action for one item: renew, upload the new scan or declarations, mark paid/filed/done, or snooze. */
export function ActionDialog({ item, onClose }: { item: ActionItem; onClose: () => void }) {
  const { path } = useWorkspace();
  const subjectPath = (item.subject.id || item.subject.type === 'insurance') && SUBJECT_PATH[item.subject.type] ? path(SUBJECT_PATH[item.subject.type]!(item.subject.id ?? '')) : null;
  return (
    <Dialog open onClose={onClose} title={item.title} wide>
      <div className="space-y-5">
        <div className="flex flex-wrap items-center gap-3 text-sm">
          <WhenChip item={item} />
          <span className="text-ink-soft">{[item.detail, item.due_on ? `Due ${date(item.due_on)}` : null].filter(Boolean).join(' · ')}</span>
          {item.amount && <span className="num font-medium"><Money value={item.amount} /></span>}
          {subjectPath && <Link className="link ml-auto text-xs" to={subjectPath} onClick={onClose}>Open {item.subject.label}</Link>}
        </div>
        <QuickAction item={item} onDone={onClose} />
        <SnoozeControls item={item} onDone={onClose} />
      </div>
    </Dialog>
  );
}

function QuickAction({ item, onDone }: { item: ActionItem; onDone: () => void }) {
  const direct = item.kind === 'missing_value' || item.kind === 'review' || item.kind === 'insurance_gap' || !!item.link;
  const rec = useResource(item.record.type, direct ? undefined : item.record.id);
  const { path } = useWorkspace();
  if (item.kind === 'review') return <ReviewAction item={item} onDone={onDone} />;
  if (item.kind === 'insurance_gap') return <InsuranceGap item={item} onDone={onDone} />;
  if (item.link) {
    return <div className="flex flex-wrap items-center justify-between gap-3"><p className="text-sm text-ink-soft">{item.detail ?? 'Open it to take care of this.'}</p>
      <Link className="btn-primary btn-sm" to={path(item.link)} onClick={onDone}>Open</Link></div>;
  }
  if (item.kind === 'missing_value') {
    const to = item.subject.type === 'asset' ? `assets/${item.subject.id}?tab=valuations` : `real-estate/${item.subject.id}?tab=valuations`;
    return <p className="text-sm">Record a Zillow/Redfin figure, an appraisal or your own estimate on the Valuations tab. <Link className="btn-primary btn-sm ml-2" to={path(to)} onClick={onDone}>Open valuations</Link></p>;
  }
  if (rec.isLoading) return <p className="text-sm text-muted">Loading…</p>;
  if (!rec.data) return <p className="text-sm text-muted">This record isn't available to you.</p>;
  const r = rec.data;
  switch (item.kind) {
    case 'id_renewal': return <IdRenewal r={r} onDone={onDone} />;
    case 'policy_renewal': return <PolicyRenewal r={r} onDone={onDone} />;
    case 'missing_document': return <PolicyDocument r={r} onDone={onDone} />;
    case 'registration_renewal': return <RegistrationRenewal r={r} onDone={onDone} />;
    case 'tax_payment': return <TaxPaid r={r} onDone={onDone} />;
    case 'filing': return <FilingDone r={r} onDone={onDone} />;
    case 'task': return <TaskDone r={r} onDone={onDone} />;
    case 'estate_review': return <EstateReviewed r={r} onDone={onDone} />;
    case 'vest_confirm': return <VestConfirm item={item} r={r} onDone={onDone} />;
    case 'system_service': return <LogService item={item} r={r} kind="maintenance" onDone={onDone} />;
    case 'system_repair': return <LogService item={item} r={r} kind="repair" onDone={onDone} />;
    case 'points_expiring': return <PointsExpiring r={r} onDone={onDone} />;
    case 'status_expiring': return <StatusExpiring r={r} onDone={onDone} />;
    case 'redeemable_expiring': return <RedeemableExpiring r={r} onDone={onDone} />;
    default: return null;
  }
}

interface ProposedChange { action: 'create' | 'update' | 'renew' | 'archive'; type: string; record_id?: string; fields?: Record<string, unknown>; current?: Record<string, unknown>; title?: string | null; attach?: string[] }

/** A connected assistant's proposed create/update/archive, shown as a diff and applied with one click. */
function ProposedChangeView({ change }: { change: ProposedChange }) {
  const meta = useMeta();
  const def = meta.data?.resources[change.type];
  const label = (f: string) => humanize(f);
  const show = (v: unknown) => (v == null || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));
  const rows = Object.entries(change.fields ?? {});
  const diff = change.action === 'update' || change.action === 'renew';
  return (
    <div className="rounded-lg border border-line">
      <p className="border-b border-line bg-sunken/50 px-3 py-2 text-sm"><strong>{humanize(change.action)}</strong> {def?.label.replace(/s$/, '').toLowerCase() ?? humanize(change.type)}{change.title ? `: ${change.title}` : ''}</p>
      {change.action === 'archive' ? <p className="px-3 py-2 text-sm text-ink-soft">The record will be archived (kept in history and audit trails).</p> : (
        <table className="data-table text-sm">
          <thead><tr><th>Field</th>{diff && <th>Now</th>}<th>{diff ? 'Proposed' : 'Value'}</th></tr></thead>
          <tbody>{rows.map(([k, v]) => (
            <tr key={k}><td>{label(k)}</td>{diff && <td className="text-muted">{show(change.current?.[k])}</td>}<td className="font-medium">{show(v)}</td></tr>
          ))}</tbody>
        </table>
      )}
      {change.action === 'renew' && <p className="border-t border-line px-3 py-2 text-xs text-muted">The current details move to this document's history.</p>}
      {(change.attach?.length ?? 0) > 0 && <p className="border-t border-line px-3 py-2 text-xs text-ink-soft">Attaches {change.attach!.length} uploaded document{change.attach!.length === 1 ? '' : 's'} to the record when applied.</p>}
    </div>
  );
}

/** Decisions raised by extraction, tax, estate runs and MCP proposals: approve in place, confirm, resolve or dismiss. */
function ReviewAction({ item, onDone }: { item: ActionItem; onDone: () => void }) {
  const { path } = useWorkspace();
  const resolve = useCommand<{ status: string; note?: string }>(`review/${item.record.id}/resolve`);
  const apply = useCommand<Record<string, never>>(`review/${item.record.id}/apply`);
  const [note, setNote] = useState('');
  const r = item.review;
  const change = (r?.evidence as { change?: ProposedChange } | null)?.change;
  const target = item.subject.type && item.subject.id ? recordPath(item.subject.type, item.subject.id) : null;
  const extraction = r?.kind === 'extraction_review';
  const go = (status: string) => resolve.mutate({ status, note: note || undefined }, { onSuccess: onDone });
  return (
    <div className="space-y-4">
      {r?.reason && <p className="text-sm text-ink-soft">{r.reason}</p>}
      <p className="text-xs text-muted">{[r ? humanize(r.domain) : null, r ? humanize(r.kind) : null, r ? `raised ${date(r.created_at)}` : null].filter(Boolean).join(' · ')}</p>
      {change && <ProposedChangeView change={change} />}
      {r?.evidence && Object.keys(r.evidence).length > 0 && (
        <details className="text-xs"><summary className="cursor-pointer text-pine">Evidence</summary><pre className="mt-1 max-h-48 overflow-auto rounded bg-sunken p-2">{JSON.stringify(r.evidence, null, 2)}</pre></details>
      )}
      <label className="field"><span>Note (optional)</span><input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} placeholder={extraction ? 'Why discard this draft?' : 'Why resolve or dismiss?'} /></label>
      <FormError error={resolve.error ?? apply.error} />
      <div className="flex flex-wrap justify-end gap-2">
        <button type="button" className="btn-ghost" disabled={resolve.isPending} onClick={() => go('dismissed')}>{extraction ? 'Discard draft' : 'Dismiss'}</button>
        {extraction ? (target && <Link className="btn-primary" to={path(target)} onClick={onDone}>Review &amp; approve</Link>) : change ? <>
          {target && <Link className="btn-secondary" to={path(target)} onClick={onDone}>Open</Link>}
          <button type="button" className="btn-primary" disabled={apply.isPending} onClick={() => apply.mutate({}, { onSuccess: onDone })}>Apply change</button>
        </> : <>
          {target && <Link className="btn-secondary" to={path(target)} onClick={onDone}>Open</Link>}
          <button type="button" className="btn-primary" disabled={resolve.isPending} onClick={() => go('resolved')}>{r?.kind === 'carryforward_proposal' ? 'Confirm' : 'Resolve'}</button>
        </>}
      </div>
    </div>
  );
}

function useUpdate(type: string, r: AnyRecord, onDone: () => void) {
  const save = useSaveResource(type);
  const links = useSaveResource('document_links');
  const [err, setErr] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  const run = async (data: Record<string, unknown>, extra?: () => Promise<unknown>) => {
    setBusy(true); setErr(null);
    try { await save.mutateAsync({ id: r.id, data, version: r.edit_version }); if (extra) await extra(); onDone(); } catch (x) { setErr(x); } finally { setBusy(false); }
  };
  /** Keep the replaced scan or declarations reachable from the record. */
  const keep = (documentId: unknown, subjectType: string, subjectId: string, role: string) =>
    documentId ? links.mutateAsync({ data: { scope_id: r.scope_id, document_id: documentId, subject_type: subjectType, subject_id: subjectId, role } }) : Promise.resolve();
  return { run, keep, err, busy };
}

const Field = ({ label, children, wide }: { label: string; children: ReactNode; wide?: boolean }) => <label className={`field ${wide ? 'sm:col-span-2' : ''}`}><span>{label}</span>{children}</label>;

function IdRenewal({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('person_documents', r, onDone);
  const [v, setV] = useState({ expires_on: '', issued_on: today(), number_last4: '', document_id: '' });
  const label = String(r.label || humanize(String(r.kind)));
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void u.run({ expires_on: v.expires_on, issued_on: v.issued_on || null, status: 'current',
      ...(v.number_last4 ? { number_last4: v.number_last4 } : {}), ...(v.document_id ? { document_id: v.document_id } : {}) },
      () => (v.document_id && r.document_id && r.document_id !== v.document_id ? u.keep(r.document_id, 'person', String(r.person_id), `Previous ${label}`.slice(0, 32)) : Promise.resolve())); }}>
      <p className="text-sm text-ink-soft">Got the new one? Enter its dates and add a photo or scan. The old scan stays linked to the person.</p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label="New expiry date *"><input type="date" required value={v.expires_on} onChange={(e) => setV({ ...v, expires_on: e.target.value })} /></Field>
        <Field label="Issued on"><input type="date" value={v.issued_on} onChange={(e) => setV({ ...v, issued_on: e.target.value })} /></Field>
        <Field label="Number (last 4)"><input value={v.number_last4} maxLength={4} pattern="[A-Za-z0-9]{2,4}" onChange={(e) => setV({ ...v, number_last4: e.target.value })} /></Field>
      </div>
      <div className="field"><span>New scan or photo</span><DocumentField value={v.document_id} onChange={(x) => setV({ ...v, document_id: x })} scopeId={String(r.scope_id ?? '')} docType="id" title={label} /></div>
      <FormError error={u.err} />
      <div className="flex flex-wrap justify-end gap-2">
        {r.status !== 'renewing' && <button type="button" className="btn-secondary" disabled={u.busy} onClick={() => void u.run({ status: 'renewing' })}>Renewal in progress</button>}
        <button type="button" className="btn-ghost" disabled={u.busy} onClick={() => void u.run({ status: 'replaced' })}>No longer needed</button>
        <button className="btn-primary" disabled={u.busy || !v.expires_on}>Save renewal</button>
      </div>
    </form>
  );
}

function PolicyRenewal({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('insurance_policies', r, onDone);
  const start = String(r.term_end ?? today());
  const [v, setV] = useState({ term_start: start, term_end: addYears(start, 1), premium: String(r.premium ?? ''), document_id: '' });
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void u.run({ term_start: v.term_start, term_end: v.term_end, premium: v.premium || null, status: 'active',
      ...(v.document_id ? { document_id: v.document_id } : {}) },
      () => (v.document_id && r.document_id && r.document_id !== v.document_id ? u.keep(r.document_id, 'policy', r.id, `Declarations to ${String(r.term_end ?? '')}`.slice(0, 32)) : Promise.resolve())); }}>
      <p className="text-sm text-ink-soft">Renewed? Set the new term and premium and drop in the new declarations page. The previous one stays linked.</p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label="New term starts *"><input type="date" required value={v.term_start} onChange={(e) => setV({ ...v, term_start: e.target.value })} /></Field>
        <Field label="New term ends *"><input type="date" required value={v.term_end} onChange={(e) => setV({ ...v, term_end: e.target.value })} /></Field>
        <Field label="Premium"><input inputMode="decimal" value={v.premium} onChange={(e) => setV({ ...v, premium: e.target.value.replace(/[$,\s]/g, '') })} /></Field>
      </div>
      <div className="field"><span>New declarations page</span><DocumentField value={v.document_id} onChange={(x) => setV({ ...v, document_id: x })} scopeId={String(r.scope_id ?? '')} docType="declarations" title={`${String(r.name)} declarations ${v.term_start.slice(0, 4)}`} /></div>
      <FormError error={u.err} />
      <div className="flex flex-wrap justify-end gap-2">
        <button type="button" className="btn-ghost" disabled={u.busy} onClick={() => { if (confirm('Mark this policy as not renewing? It will be set to cancelled.')) void u.run({ status: 'cancelled' }); }}>Not renewing</button>
        <button className="btn-primary" disabled={u.busy}>Save renewal</button>
      </div>
    </form>
  );
}

function PolicyDocument({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('insurance_policies', r, onDone);
  const [doc, setDoc] = useState('');
  return (
    <div className="space-y-4">
      <div className="field"><span>Declarations page or policy</span><DocumentField value={doc} onChange={setDoc} scopeId={String(r.scope_id ?? '')} docType="declarations" title={`${String(r.name)} declarations`} /></div>
      <FormError error={u.err} />
      <div className="flex justify-end"><button type="button" className="btn-primary" disabled={!doc || u.busy} onClick={() => void u.run({ document_id: doc })}>Attach</button></div>
    </div>
  );
}

function RegistrationRenewal({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('assets', r, onDone);
  const [v, setV] = useState({ registration_expires_on: addYears(String(r.registration_expires_on ?? today()), 1), document_id: '' });
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void u.run({ registration_expires_on: v.registration_expires_on }, () => u.keep(v.document_id || null, 'asset', r.id, 'registration')); }}>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label="New registration expiry *"><input type="date" required value={v.registration_expires_on} onChange={(e) => setV({ ...v, registration_expires_on: e.target.value })} /></Field>
      </div>
      <div className="field"><span>New registration card</span><DocumentField value={v.document_id} onChange={(x) => setV({ ...v, document_id: x })} scopeId={String(r.scope_id ?? '')} docType="title" title={`${String(r.name)} registration ${v.registration_expires_on.slice(0, 4)}`} /></div>
      <FormError error={u.err} />
      <div className="flex justify-end"><button className="btn-primary" disabled={u.busy}>Save renewal</button></div>
    </form>
  );
}

function TaxPaid({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('tax_payments', r, onDone);
  const [v, setV] = useState({ paid_on: today(), amount: String(r.amount ?? '') });
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void u.run({ status: 'paid', paid_on: v.paid_on, amount: v.amount }); }}>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label="Paid on *"><input type="date" required value={v.paid_on} onChange={(e) => setV({ ...v, paid_on: e.target.value })} /></Field>
        <Field label="Amount paid *"><input inputMode="decimal" required value={v.amount} onChange={(e) => setV({ ...v, amount: e.target.value.replace(/[$,\s]/g, '') })} /></Field>
      </div>
      <FormError error={u.err} />
      <div className="flex justify-end"><button className="btn-primary" disabled={u.busy}>Mark paid</button></div>
    </form>
  );
}

function FilingDone({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const create = useSaveResource('legal_obligations');
  const recurs = r.recurrence === 'annual' || r.recurrence === 'quarterly' || r.recurrence === 'monthly';
  const next = r.recurrence === 'annual' ? addYears(String(r.due_on), 1) : r.recurrence === 'quarterly' ? addDays(String(r.due_on), 91) : addDays(String(r.due_on), 30);
  const u = useUpdate('legal_obligations', r, onDone);
  const [scheduleNext, setScheduleNext] = useState(recurs);
  return (
    <div className="space-y-4">
      {recurs && <label className="flex items-center gap-3 text-sm"><input type="checkbox" className="h-5 w-5 min-h-0" checked={scheduleNext} onChange={(e) => setScheduleNext(e.target.checked)} />
        Schedule the next one ({humanize(String(r.recurrence))}, due {date(next)})</label>}
      <FormError error={u.err} />
      <div className="flex justify-end gap-2">
        <button type="button" className="btn-ghost" disabled={u.busy} onClick={() => void u.run({ status: 'waived' })}>Not required</button>
        <button type="button" className="btn-primary" disabled={u.busy} onClick={() => void u.run({ status: 'filed' }, () => (scheduleNext ? create.mutateAsync({ data: { scope_id: r.scope_id, title: r.title, kind: r.kind,
          entity_id: r.entity_id ?? null, jurisdiction: r.jurisdiction ?? null, due_on: next, recurrence: r.recurrence, status: 'open', responsible_person_id: r.responsible_person_id ?? null } }) : Promise.resolve()))}>Mark filed</button>
      </div>
    </div>
  );
}

function VestConfirm({ item, r, onDone }: { item: ActionItem; r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('equity_tranches', r, onDone);
  const { path } = useWorkspace();
  return (
    <div className="space-y-4">
      <p className="text-sm text-ink-soft">{item.detail}</p>
      <FormError error={u.err} />
      <div className="flex flex-wrap justify-end gap-2">
        <Link className="btn-ghost" to={path(`employment/grants/${String(r.grant_id)}`)} onClick={onDone}>Open grant</Link>
        <button type="button" className="btn-secondary" disabled={u.busy} onClick={() => void u.run({ status: 'forfeited' })}>Forfeited</button>
        <button type="button" className="btn-primary" disabled={u.busy} onClick={() => void u.run({ status: 'vested' })}>Vested</button>
      </div>
    </div>
  );
}

const GAP_TAB: Record<string, (id: string) => string> = {
  asset: (id) => `assets/${id}?tab=insurance`, property: (id) => `real-estate/${id}?tab=insurance`, policy: (id) => `insurance/${id}`,
};

/** A coverage gap from the insurance matrix: fix it on the record, or exclude it for the household (same as on the Insurance page). */
function InsuranceGap({ item, onDone }: { item: ActionItem; onDone: () => void }) {
  const { path } = useWorkspace();
  const [note, setNote] = useState('');
  const cmd = useCommand<{ key: string; note?: string }>('insurance/recommendations/exclude');
  const key = item.context?.rec_key;
  const to = item.subject.id && GAP_TAB[item.subject.type] ? GAP_TAB[item.subject.type]!(item.subject.id) : 'insurance?tab=recommendations';
  return (
    <div className="space-y-4">
      <p className="text-sm text-ink-soft">
        {item.context?.priority === 'high' ? 'High priority' : 'Medium priority'} · {item.context?.area}. Read from the policies and coverage lines on file; it may just be
        missing from the record. Check the declarations page or talk to your agent before buying anything.
      </p>
      <label className="field"><span>Not needed? Why (optional)</span>
        <input value={note} maxLength={200} onChange={(e) => setNote(e.target.value)} placeholder="e.g. Covered under the umbrella; self-insuring" /></label>
      <FormError error={cmd.error} />
      <div className="flex flex-wrap justify-end gap-2">
        {key && <button type="button" className="btn-secondary" disabled={cmd.isPending}
          onClick={() => cmd.mutate({ key, note: note.trim() || undefined }, { onSuccess: onDone })}>Not needed — exclude</button>}
        <Link className="btn-primary" to={path(to)} onClick={onDone}>Review coverage</Link>
      </div>
    </div>
  );
}

function TaskDone({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('tasks', r, onDone);
  return (
    <div className="space-y-4">
      {r.description ? <p className="text-sm text-ink-soft">{String(r.description)}</p> : null}
      <FormError error={u.err} />
      <div className="flex justify-end gap-2">
        {r.status !== 'in_progress' && <button type="button" className="btn-secondary" disabled={u.busy} onClick={() => void u.run({ status: 'in_progress' })}>Start</button>}
        <button type="button" className="btn-primary" disabled={u.busy} onClick={() => void u.run({ status: 'done' })}>Mark done</button>
      </div>
    </div>
  );
}

function EstateReviewed({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('estate_documents', r, onDone);
  const [nextReview, setNextReview] = useState(addYears(null, 3));
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void u.run({ review_due_on: nextReview }); }}>
      <p className="text-sm text-ink-soft">Reviewed with your attorney and nothing changed? Set the next review. If it was amended, add the new document on the Estate page.</p>
      <Field label="Next review *"><input type="date" required value={nextReview} onChange={(e) => setNextReview(e.target.value)} /></Field>
      <FormError error={u.err} />
      <div className="flex justify-end"><button className="btn-primary" disabled={u.busy}>Mark reviewed</button></div>
    </form>
  );
}

/** Log the service visit (or repair) on a home system: what was done, what it cost and who paid. */
function LogService({ item, r, kind, onDone }: { item: ActionItem; r: AnyRecord; kind: 'maintenance' | 'repair'; onDone: () => void }) {
  const save = useSaveResource('home_system_services');
  const [v, setV] = useState({ service_on: today(), kind, summary: kind === 'maintenance' ? String(item.context?.task ?? 'Routine service') : '', parts: '', cost: '', paid_by: 'out_of_pocket', out_of_pocket: '', next_due_on: '', document_id: '' });
  const num = (x: string) => x.replace(/[$,\s]/g, '');
  const covered = ['warranty', 'home_warranty', 'insurance', 'no_charge'].includes(v.paid_by);
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save.mutate({ data: { scope_id: r.scope_id, system_id: r.id, service_on: v.service_on, kind: v.kind, summary: v.summary,
      parts: v.parts || null, cost: v.cost || null, paid_by: v.paid_by, out_of_pocket: v.out_of_pocket || (covered ? '0' : v.cost || null), next_due_on: v.next_due_on || null,
      document_id: v.document_id || null } }, { onSuccess: onDone }); }}>
      <p className="text-sm text-ink-soft">{kind === 'repair' ? 'Repaired? Record what was fixed and who paid; the system goes back in service.' : 'Done? Record the visit; the next one is scheduled from it.'}</p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label="Date *"><input type="date" required value={v.service_on} onChange={(e) => setV({ ...v, service_on: e.target.value })} /></Field>
        <Field label="Type"><select value={v.kind} onChange={(e) => setV({ ...v, kind: e.target.value as typeof kind })}>{['maintenance', 'repair', 'inspection', 'replacement', 'recall'].map((k) => <option key={k} value={k}>{humanize(k)}</option>)}</select></Field>
        <Field label="Next due"><input type="date" value={v.next_due_on} onChange={(e) => setV({ ...v, next_due_on: e.target.value })} /></Field>
        <Field label="What was done *" wide><input required maxLength={200} value={v.summary} onChange={(e) => setV({ ...v, summary: e.target.value })} /></Field>
        <Field label="Parts"><input maxLength={200} value={v.parts} onChange={(e) => setV({ ...v, parts: e.target.value })} placeholder="e.g. inducer motor" /></Field>
        <Field label="Total cost"><input inputMode="decimal" value={v.cost} onChange={(e) => setV({ ...v, cost: num(e.target.value) })} /></Field>
        <Field label="Paid by"><select value={v.paid_by} onChange={(e) => setV({ ...v, paid_by: e.target.value })}>{['out_of_pocket', 'warranty', 'home_warranty', 'insurance', 'split', 'no_charge'].map((k) => <option key={k} value={k}>{humanize(k)}</option>)}</select></Field>
        <Field label="You paid"><input inputMode="decimal" value={v.out_of_pocket} placeholder={covered ? '0' : v.cost} onChange={(e) => setV({ ...v, out_of_pocket: num(e.target.value) })} /></Field>
      </div>
      <div className="field"><span>Invoice or receipt</span><DocumentField value={v.document_id} onChange={(x) => setV({ ...v, document_id: x })} scopeId={String(r.scope_id ?? '')} docType="receipt" title={`${String(r.name)} ${v.kind} ${v.service_on}`} /></div>
      <FormError error={save.error} />
      <div className="flex justify-end"><button className="btn-primary" disabled={save.isPending}>Save</button></div>
    </form>
  );
}

const SYNCED_NOTE = 'Synced from AwardWallet: the next sync refreshes balances and dates from the program.';

/** Earned or redeemed to keep points alive: record the new expiry (and balance). */
function PointsExpiring({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('person_programs', r, onDone);
  const [v, setV] = useState({ points_expire_on: addYears(String(r.points_expire_on ?? today()), 1), balance: r.balance != null ? String(r.balance) : '' });
  const unit = r.currency && r.currency !== 'other' && r.currency !== 'dollars' ? String(r.currency) : 'points';
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void u.run({ points_expire_on: v.points_expire_on || null, expiring_balance: null, ...(v.balance !== '' ? { balance: Number(v.balance) } : {}) }); }}>
      <p className="text-sm text-ink-soft">Earning or redeeming any amount resets the clock in most programs (a small purchase through the program's shopping portal or a transfer works). Done? Record the new expiry date.</p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label="New expiry date"><input type="date" value={v.points_expire_on} onChange={(e) => setV({ ...v, points_expire_on: e.target.value })} /></Field>
        <Field label={`Balance (${unit})`}><input inputMode="numeric" value={v.balance} onChange={(e) => setV({ ...v, balance: e.target.value.replace(/[^\d]/g, '') })} /></Field>
      </div>
      {r.source === 'awardwallet' && <p className="text-xs text-muted">{SYNCED_NOTE}</p>}
      <FormError error={u.err} />
      <div className="flex flex-wrap justify-end gap-2">
        <button type="button" className="btn-ghost" disabled={u.busy} onClick={() => void u.run({ points_expire_on: null, expiring_balance: null })}>They don't expire</button>
        <button className="btn-primary" disabled={u.busy}>Save</button>
      </div>
    </form>
  );
}

/** Elite status ending: record the requalified tier and new end date, or the tier it drops to. */
function StatusExpiring({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('person_programs', r, onDone);
  const [v, setV] = useState({ status_level: String(r.status_level ?? ''), status_expires_on: addYears(String(r.status_expires_on ?? today()), 1) });
  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void u.run({ status_level: v.status_level || null, status_expires_on: v.status_expires_on || null }); }}>
      <p className="text-sm text-ink-soft">{r.next_level && r.points_to_next_level != null ? `${Number(r.points_to_next_level).toLocaleString()} more to reach ${String(r.next_level)}. ` : ''}Requalified, extended or downgraded? Update the tier and when it ends.</p>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label="Status"><input maxLength={120} value={v.status_level} onChange={(e) => setV({ ...v, status_level: e.target.value })} /></Field>
        <Field label="Valid through"><input type="date" value={v.status_expires_on} onChange={(e) => setV({ ...v, status_expires_on: e.target.value })} /></Field>
      </div>
      {r.source === 'awardwallet' && <p className="text-xs text-muted">{SYNCED_NOTE}</p>}
      <FormError error={u.err} />
      <div className="flex justify-end"><button className="btn-primary" disabled={u.busy}>Save</button></div>
    </form>
  );
}

/** A gift card, voucher or certificate about to expire: used it, or got it extended. */
function RedeemableExpiring({ r, onDone }: { r: AnyRecord; onDone: () => void }) {
  const u = useUpdate('person_programs', r, onDone);
  const archive = useArchiveResource('person_programs');
  const [until, setUntil] = useState('');
  return (
    <div className="space-y-4">
      <p className="text-sm text-ink-soft">{String(r.status_level ?? 'Voucher')}{r.card_last4 ? ` ending ${String(r.card_last4)}` : ''}{r.face_value != null ? <> worth <Money value={String(r.face_value)} cents /></> : ''}. Use it before it expires, or record a new expiry if it was extended.</p>
      <div className="flex flex-wrap items-end gap-2">
        <Field label="Extended to"><input type="date" value={until} min={today()} onChange={(e) => setUntil(e.target.value)} /></Field>
        <button type="button" className="btn-secondary" disabled={!until || u.busy} onClick={() => void u.run({ points_expire_on: until })}>Save new date</button>
      </div>
      <FormError error={u.err ?? archive.error} />
      <div className="flex justify-end"><button type="button" className="btn-primary" disabled={archive.isPending} onClick={() => archive.mutate({ id: r.id, version: r.edit_version }, { onSuccess: onDone })}>Used it</button></div>
    </div>
  );
}

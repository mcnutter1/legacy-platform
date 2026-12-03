import { useState } from 'react';
import { Link, useNavigate } from 'react-router';
import type { AnyRecord, ResourceMeta } from '../api/types';
import { useResourceList } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Dialog, Money } from './ui';
import { CardLink, RefLabel, ResourceForm, ResourceSection, useMetaFor } from './resource';
import { DocThumb } from './documents';
import { DueChip, idExpiry } from './people';
import { SourceIcon } from './sources';
import { date, humanize, relative } from '../lib/format';

export type KeyType = 'person_documents' | 'asset_documents' | 'property_documents';

/** Where each kind of key document hangs: its parent field and record, and the number field. */
export const KEY: Record<KeyType, { parent: string; number: string; subject: string; path: string; noun: string }> = {
  person_documents: { parent: 'person_id', number: 'number_last4', subject: 'persons', path: 'family/people', noun: 'ID or vital record' },
  asset_documents: { parent: 'asset_id', number: 'number', subject: 'assets', path: 'assets', noun: 'key document' },
  property_documents: { parent: 'property_id', number: 'number', subject: 'properties', path: 'real-estate', noun: 'key document' },
};

const ACTIVE = ['current', 'renewing', 'expired'];

export function kindLabel(kind: string) {
  return humanize(kind).replace(/^Owners /, "Owner's ").replace(/^Hoa /, 'HOA ');
}

/** Number as shown: person IDs keep only the last 4; others in full unless restricted. */
export function shownNumber(type: KeyType, r: AnyRecord) {
  const f = KEY[type].number;
  if ((r._redacted ?? []).includes(f)) return '•••';
  const v = r[f as keyof AnyRecord];
  return v ? (type === 'person_documents' ? `••••${String(v)}` : String(v)) : null;
}

function KeyDocumentCard({ type, r, meta }: { type: KeyType; r: AnyRecord; meta: ResourceMeta | undefined }) {
  const e = idExpiry(r);
  const kind = kindLabel(String(r.kind));
  const label = String(r.label || kind);
  const fields = Object.entries(meta?.variants?.kinds[String(r.kind)] ?? {}).filter(([f]) => f !== 'renew_reminder_days');
  const details = Object.entries(meta?.variants?.details?.[String(r.kind)] ?? {}).filter(([k]) => (r.details as Record<string, unknown> | null)?.[k]);
  const value = (f: string) => (f === KEY[type].number ? shownNumber(type, r) ?? '—' : f === 'issued_on' || f === 'expires_on' ? (r[f] ? date(String(r[f])) : f === 'expires_on' ? 'Never' : '—') : String(r[f as keyof AnyRecord] ?? '—'));
  const history = Array.isArray(r.history) ? r.history.length : 0;
  return (
    <>
      {r.document_id
        ? <DocThumb d={{ id: String(r.document_id), title: label, doc_type: 'id', status: null, created_at: '', role: null }} />
        : <div className="flex h-40 flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-line-strong bg-sunken/40 text-muted">
            <span aria-hidden className="text-2xl">▣</span><span className="text-xs">No scan yet — open to add one</span></div>}
      <div className="mt-3 flex items-start justify-between gap-2">
        <div className="min-w-0"><p className="eyebrow truncate">{kind}</p><p className="mt-1 truncate font-medium" title={label}>{label}</p></div>
        <DueChip date={r.expires_on ? String(r.expires_on) : null} status={e.status} />
      </div>
      <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
        {[...fields.map(([f, l]) => [l, value(f)] as [string, string]), ...details.map(([k, l]) => [l, String((r.details as Record<string, unknown>)[k])] as [string, string])].slice(0, 4).map(([l, v]) => (
          <div key={l} className="min-w-0"><dt className="truncate text-muted">{l.replace(/ \(last 4\)$/, '')}</dt><dd className="truncate">{v}</dd></div>
        ))}
      </dl>
      {e.travelWarning && <p className="mt-2 text-xs text-warning">Under 6 months left: many countries won't admit you on this passport.</p>}
      <div className="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
        <span>{['lost', 'replaced', 'renewing'].includes(String(r.status)) ? humanize(String(r.status)) : history ? `${history} earlier version${history === 1 ? '' : 's'}` : r.issued_on ? `Issued ${date(String(r.issued_on))}` : ''}</span>
        {r.document_id ? <CardLink to={`vault/${String(r.document_id)}`} className="shrink-0">Scan</CardLink> : null}
      </div>
    </>
  );
}

/**
 * The key documents for one person, asset or property: what's expected for its kind (and whether each is on file and
 * valid), then a card per document that opens its own page with details, validity and history.
 */
export function KeyDocumentsSection({ type, parentId, scopeId, subjectKind, title, description }: {
  type: KeyType; parentId: string; scopeId?: string; subjectKind?: string; title?: string; description?: string;
}) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const meta = useMetaFor(type);
  const k = KEY[type];
  const rows = useResourceList(type, { filter: { [k.parent]: parentId }, limit: 100, full: 1 });
  const [adding, setAdding] = useState<string | null>(null);
  const expected = (subjectKind && meta?.variants?.expected?.[subjectKind]) || [];
  const have = (rows.data?.data ?? []).filter((r) => ACTIVE.includes(String(r.status)));
  const state = (kind: string) => {
    const r = have.find((x) => x.kind === kind);
    if (!r) return { label: 'Missing', tone: 'border-dashed border-line-strong text-muted', r: null };
    const e = idExpiry(r);
    return e.status === 'expired' ? { label: 'Expired', tone: 'border-negative/30 bg-negative/10 text-negative', r } : e.status === 'expiring' ? { label: 'Renew soon', tone: 'border-warning/30 bg-gold-tint text-warning', r }
      : { label: 'On file', tone: 'border-positive/30 bg-positive/10 text-positive', r };
  };
  const done = expected.filter((x) => state(x).r && state(x).label !== 'Expired').length;
  return (
    <div className="space-y-4">
      {expected.length > 0 && (
        <section className="card card-pad" aria-label="Expected documents">
          <div className="flex flex-wrap items-baseline justify-between gap-2">
            <p className="text-sm font-medium">Expected for {humanize(subjectKind ?? '').toLowerCase()}s</p>
            <p className="text-xs text-muted">{done} of {expected.length} on file and valid</p>
          </div>
          <ul className="mt-3 flex flex-wrap gap-2">
            {expected.map((x) => {
              const s = state(x);
              return (
                <li key={x}>
                  <button type="button" className={`flex items-center gap-2 rounded-full border px-3 py-1 text-xs ${s.tone}`}
                    onClick={() => (s.r ? nav(path(`key-documents/${type}/${s.r.id}`)) : setAdding(x))}>
                    <span className="font-medium">{kindLabel(x)}</span><span className="opacity-80">{s.r ? s.label : 'Add'}</span>
                  </button>
                </li>
              );
            })}
          </ul>
        </section>
      )}
      <ResourceSection type={type} title={title} noun={k.noun} filter={{ [k.parent]: parentId }} defaults={{ [k.parent]: parentId, status: 'current', ...(scopeId ? { scope_id: scopeId } : {}) }}
        card={(r) => <KeyDocumentCard type={type} r={r} meta={meta} />} onOpen={(r) => nav(path(`key-documents/${type}/${r.id}`))}
        description={description} />
      <Dialog open={adding !== null} onClose={() => setAdding(null)} title={`Add ${kindLabel(adding ?? '')}`} wide>
        {meta && adding && <ResourceForm meta={meta} defaults={{ [k.parent]: parentId, kind: adding, status: 'current', ...(scopeId ? { scope_id: scopeId } : {}) }} hidden={[k.parent]}
          onSaved={(r) => { setAdding(null); nav(path(`key-documents/${type}/${r.id}`)); }} onCancel={() => setAdding(null)} />}
      </Dialog>
    </div>
  );
}

const daysUntil = (iso: unknown) => (iso ? Math.round((new Date(`${String(iso).slice(0, 10)}T12:00:00`).getTime() - Date.now()) / 86_400_000) : null);
const CURRENCY_UNIT: Record<string, string> = { miles: 'miles', points: 'points', nights: 'nights', credits: 'credits', dollars: '', other: '' };

function ProgramCard({ r }: { r: AnyRecord }) {
  const num = (r._redacted ?? []).includes('member_number') ? '•••' : r.member_number ? String(r.member_number) : null;
  const voucher = r.kind === 'voucher';
  const unit = CURRENCY_UNIT[String(r.currency ?? '')] ?? '';
  const balance = r.balance != null ? Number(r.balance) : null;
  const pointsLeft = daysUntil(r.points_expire_on);
  const statusLeft = daysUntil(r.status_expires_on);
  const expiring = balance !== null || voucher ? pointsLeft : null;
  const earned = r.status_points != null ? Number(r.status_points) : null;
  const needed = r.points_to_next_level != null ? Number(r.points_to_next_level) : null;
  const pct = earned !== null && needed !== null && earned + needed > 0 ? Math.round((earned / (earned + needed)) * 100) : null;
  return (
    <>
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="eyebrow truncate">{humanize(String(r.kind))}{r.alliance ? ` · ${String(r.alliance)}` : ''}</p>
          <p className="mt-1 truncate font-medium" title={String(r.program)}>{String(r.program)}</p>
        </div>
        {r.status_level ? <span className={`badge shrink-0 ${Number(r.status_rank ?? 1) > 0 && !voucher ? 'bg-gold-tint text-warning' : 'bg-sunken text-ink-soft'}`}>{String(r.status_level)}</span> : null}
      </div>
      <div className="mt-3 flex items-baseline justify-between gap-3">
        <p className="num text-lg font-semibold">
          {voucher && r.face_value != null ? <Money value={String(r.face_value)} cents /> : balance !== null
            ? <>{r.currency === 'dollars' ? '$' : ''}{balance.toLocaleString()}{unit ? <span className="ml-1 text-xs font-normal text-muted">{unit}</span> : null}</> : '—'}
        </p>
        {r.estimated_value != null && !voucher && <p className="text-xs text-muted">≈ <Money value={String(r.estimated_value)} />{r.point_value_cents ? ` at ${Number(r.point_value_cents)}¢` : ''}</p>}
      </div>
      {pct !== null && r.next_level ? (
        <div className="mt-2">
          <div className="h-1.5 w-full rounded-full bg-sunken" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct} aria-label={`Progress to ${String(r.next_level)}`}>
            <div className="h-1.5 rounded-full bg-pine" style={{ width: `${pct}%` }} />
          </div>
          <p className="mt-1 text-xs text-muted">{needed?.toLocaleString()} to {String(r.next_level)}</p>
        </div>
      ) : r.next_level ? <p className="mt-2 text-xs text-muted">Next: {String(r.next_level)}</p> : null}
      {expiring !== null && expiring <= 90 && (
        <p className="mt-2 text-xs text-warning">{expiring < 0 ? 'Expired' : `${r.expiring_balance ? `${Number(r.expiring_balance).toLocaleString()} ${unit || 'points'} expire` : voucher ? 'Expires' : 'Balance expires'} ${expiring === 0 ? 'today' : `in ${expiring}d`}`} · {date(String(r.points_expire_on))}</p>
      )}
      {statusLeft !== null && statusLeft <= 60 && Number(r.status_rank ?? 1) > 0 && r.status_level && (
        <p className="mt-1 text-xs text-warning">{statusLeft < 0 ? 'Status ended' : `Status ends in ${statusLeft}d`} · {date(String(r.status_expires_on))}</p>
      )}
      {r.sync_error ? <p className="mt-1 text-xs text-negative">{String(r.sync_error)}</p> : null}
      <div className="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
        <span className="num truncate">{voucher ? (r.card_last4 && !(r._redacted ?? []).includes('card_last4') ? `••••${String(r.card_last4)}` : '') : num ? `No. ${num}` : ''}</span>
        {r.synced_at ? <span className="flex shrink-0 items-center gap-1"><SourceIcon provider={String(r.source ?? 'awardwallet')} size={14} />Synced {relative(String(r.synced_at))}</span> : null}
      </div>
    </>
  );
}

/** Programs & memberships (airline, hotel, card rewards, CLEAR…) for one person, with their estimated value (not counted in net worth). */
export function ProgramsSection({ personId, scopeId }: { personId: string; scopeId?: string }) {
  const { path } = useWorkspace();
  const rows = useResourceList('person_programs', { filter: { person_id: personId }, limit: 200 });
  const list = rows.data?.data ?? [];
  const total = list.reduce((t, r) => t + Number(r.estimated_value ?? 0), 0);
  const valued = list.filter((r) => r.estimated_value != null).length;
  return (
    <ResourceSection type="person_programs" title="Programs & memberships" noun="program" filter={{ person_id: personId }}
      defaults={{ person_id: personId, ...(scopeId ? { scope_id: scopeId } : {}) }}
      card={(r) => <ProgramCard r={r} />}
      description={<>
        Frequent-flyer, hotel and car-rental programs, card rewards, vouchers and memberships like CLEAR or Priority Pass, with status, balances and expiring points. Member numbers are kept encrypted and shown only to people with identity access. Connect AwardWallet under <Link className="link" to={path('integrations')}>Integrations</Link> to keep them current.
        {valued > 0 && <span className="mt-1 block text-ink"><strong>Estimated value <Money value={total} /></strong> across {valued} program{valued === 1 ? '' : 's'} — published point valuations unless you set your own; not counted in net worth.</span>}
      </>} />
  );
}

export function SubjectLink({ type, r }: { type: KeyType; r: AnyRecord }) {
  const k = KEY[type];
  const id = String(r[k.parent as keyof AnyRecord] ?? '');
  return <CardLink to={`${k.path}/${id}`}><RefLabel type={k.subject} id={id} /></CardLink>;
}

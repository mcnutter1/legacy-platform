import { useState } from 'react';
import { useNavigate } from 'react-router';
import type { AnyRecord, ResourceMeta } from '../api/types';
import { useResourceList } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Dialog } from './ui';
import { CardLink, RefLabel, ResourceForm, ResourceSection, useMetaFor } from './resource';
import { DocThumb } from './documents';
import { DueChip, idExpiry } from './people';
import { date, humanize } from '../lib/format';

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

/** Programs & memberships (airline, hotel, card rewards, CLEAR…) for one person. */
export function ProgramsSection({ personId, scopeId }: { personId: string; scopeId?: string }) {
  return (
    <ResourceSection type="person_programs" title="Programs & memberships" noun="program" filter={{ person_id: personId }}
      defaults={{ person_id: personId, ...(scopeId ? { scope_id: scopeId } : {}) }}
      card={(r) => {
        const num = (r._redacted ?? []).includes('member_number') ? '•••' : r.member_number ? String(r.member_number) : null;
        return (
          <>
            <p className="eyebrow">{humanize(String(r.kind))}</p>
            <p className="mt-1 truncate font-medium">{String(r.program)}</p>
            <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
              <div className="min-w-0"><dt className="text-xs text-muted">Member no.</dt><dd className="num truncate">{num ?? '—'}</dd></div>
              <div className="min-w-0"><dt className="text-xs text-muted">Status</dt><dd className="truncate">{r.status_level ? String(r.status_level) : '—'}</dd></div>
              {r.balance != null && <div className="min-w-0"><dt className="text-xs text-muted">Balance</dt><dd className="num">{Number(r.balance).toLocaleString()}{r.balance_as_of ? <span className="block text-xs text-muted">as of {date(String(r.balance_as_of))}</span> : null}</dd></div>}
              {r.status_expires_on ? <div className="min-w-0"><dt className="text-xs text-muted">Valid through</dt><dd className="num">{date(String(r.status_expires_on))}</dd></div> : null}
            </dl>
          </>
        );
      }}
      description="Frequent-flyer, hotel and car-rental numbers, card rewards and memberships like CLEAR or Priority Pass, with status and balances. Member numbers are kept encrypted and shown only to people with identity access." />
  );
}

export function SubjectLink({ type, r }: { type: KeyType; r: AnyRecord }) {
  const k = KEY[type];
  const id = String(r[k.parent as keyof AnyRecord] ?? '');
  return <CardLink to={`${k.path}/${id}`}><RefLabel type={k.subject} id={id} /></CardLink>;
}

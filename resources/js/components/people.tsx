import { useState } from 'react';
import { Link } from 'react-router';
import { useArchiveResource, useSaveResource, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import type { AnyRecord } from '../api/types';
import { Card, FormError, StatusBadge } from './ui';
import { CardLink, RecordPicker, RefLabel, ResourceSection } from './resource';
import { Dropzone, ImageEditor, isEditableImage, useVaultUpload } from './upload';
import { date, humanize } from '../lib/format';

const TONES: Record<string, string> = { minor: 'bg-gold-tint text-warning', adult: 'bg-pine-tint text-pine', senior: 'bg-info/10 text-info', deceased: 'bg-sunken text-muted' };

export function Avatar({ name, stage, size = 'md' }: { name: string; stage?: string; size?: 'md' | 'lg' }) {
  const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]!.toUpperCase()).join('');
  return <span aria-hidden className={`inline-flex shrink-0 items-center justify-center rounded-full font-serif ${TONES[stage ?? 'adult']} ${size === 'lg' ? 'h-16 w-16 text-2xl' : 'h-11 w-11 text-base'}`}>{initials}</span>;
}

/** "Expired 3 days ago" / "In 45 days" chip for anything with a due or expiry date. */
export function DueChip({ date: d, status }: { date: string | null; status: string }) {
  if (!d) return <span className="badge bg-sunken text-muted">No expiry</span>;
  const days = Math.round((new Date(`${d}T12:00:00`).getTime() - Date.now()) / 86400000);
  const text = days < 0 ? `${-days}d overdue` : days === 0 ? 'Today' : days < 60 ? `In ${days}d` : days < 730 ? `In ${Math.round(days / 30.4)} mo` : `In ${Math.round(days / 365)} yrs`;
  const tone = status === 'expired' ? 'bg-negative/10 text-negative' : status === 'expiring' ? 'bg-gold-tint text-warning' : status === 'inactive' ? 'bg-sunken text-muted' : 'bg-positive/10 text-positive';
  return <span className={`badge min-w-20 justify-center ${tone}`}>{status === 'expired' && days < 0 ? 'Expired' : text}</span>;
}

export function Readiness({ score, className = '' }: { score: number; className?: string }) {
  const tone = score >= 80 ? 'bg-positive' : score >= 50 ? 'bg-gold' : 'bg-negative';
  return (
    <div className={className}>
      <div className="flex justify-between text-xs"><span className="text-ink-soft">Readiness</span><span className="num font-medium">{score}%</span></div>
      <div className="mt-1 h-1.5 rounded-full bg-sunken" role="img" aria-label={`Readiness ${score}%`}><div className={`h-1.5 rounded-full ${tone}`} style={{ width: `${score}%` }} /></div>
    </div>
  );
}

// Mirrors PeopleService::RENEW_DAYS (days before expiry to start renewing).
const RENEW_DAYS: Record<string, number> = { passport: 270, passport_card: 270, global_entry: 180, tsa_precheck: 180, nexus: 180, green_card: 180, visa: 180,
  professional_license: 90, firearm_license: 90, drivers_license: 60, real_id: 60, state_id: 60 };

/** Expiry status of an ID record, as the family overview computes it. */
export function idExpiry(r: AnyRecord) {
  const expires = r.expires_on ? String(r.expires_on) : null;
  const renew = Number(r.renew_reminder_days ?? RENEW_DAYS[String(r.kind)] ?? 60);
  const left = expires ? Math.round((new Date(`${expires}T12:00:00`).getTime() - Date.now()) / 86400000) : null;
  const status = ['lost', 'replaced'].includes(String(r.status)) ? 'inactive' : left === null ? 'none' : left < 0 ? 'expired' : left <= renew ? 'expiring' : 'ok';
  const renewFrom = expires ? new Date(new Date(`${expires}T12:00:00`).getTime() - renew * 86400000).toISOString().slice(0, 10) : null;
  return { status, left, renewFrom, travelWarning: ['passport', 'passport_card'].includes(String(r.kind)) && left !== null && left >= 0 && left < 183 };
}

function IdRecordCard({ r, showPerson }: { r: AnyRecord; showPerson: boolean }) {
  const e = idExpiry(r);
  const kind = humanize(String(r.kind));
  const label = String(r.label || kind);
  const last4 = (r._redacted ?? []).includes('number_last4') ? '•••' : r.number_last4 ? `••••${String(r.number_last4)}` : null;
  return (
    <>
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0"><p className="eyebrow">{showPerson ? <RefLabel type="persons" id={String(r.person_id)} /> : label.toLowerCase() === kind.toLowerCase() ? (r.expires_on ? 'Expires' : 'On file') : kind}</p>
          <p className="mt-1 truncate font-medium">{label}</p></div>
        <DueChip date={r.expires_on ? String(r.expires_on) : null} status={e.status} />
      </div>
      <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
        <div><dt className="text-xs text-muted">Issued by</dt><dd className="truncate">{String(r.issuing_authority ?? '—')}</dd></div>
        <div><dt className="text-xs text-muted">Expires</dt><dd>{r.expires_on ? date(String(r.expires_on)) : 'Never'}</dd></div>
        <div><dt className="text-xs text-muted">Number</dt><dd>{last4 ?? '—'}</dd></div>
        <div><dt className="text-xs text-muted">Original kept</dt><dd className="truncate">{String(r.original_location ?? '—')}</dd></div>
      </dl>
      {e.travelWarning && <p className="mt-2 text-xs text-warning">Under 6 months left: many countries won't admit you on this passport.</p>}
      {e.status === 'expiring' && <p className="mt-2 text-xs text-warning">Renewal window opened {date(e.renewFrom)}.</p>}
      <p className="mt-3 flex items-center justify-between text-xs text-muted"><span>{r.document_id ? <CardLink to={`vault/${String(r.document_id)}`}>▣ View scan</CardLink> : 'No scan attached'}</span>
        {['lost', 'replaced', 'renewing'].includes(String(r.status)) && <span>{humanize(String(r.status))}</span>}</p>
    </>
  );
}

/** IDs & vital records as cards (or a table) for one person, or everyone when no person is given. Click a card to view or edit; Add creates one. */
export function IdDocumentsSection({ personId, scopeId, title = 'IDs & vital records' }: { personId?: string; scopeId?: string; title?: string }) {
  return (
    <ResourceSection type="person_documents" title={title} noun="ID or vital record" filter={personId ? { person_id: personId } : {}} defaults={{ status: 'current', ...(scopeId ? { scope_id: scopeId } : {}) }}
      columns={personId ? ['kind', 'label', 'issuing_authority', 'expires_on', 'status'] : undefined} card={(r) => <IdRecordCard r={r} showPerson={!personId} />}
      description="Passports, licenses, Social Security and Medicare cards, certificates and trusted-traveler programs. Only the last 4 characters of a number are kept; attach the scan when adding." />
  );
}

export interface VaultDoc { id: string; title: string; doc_type: string | null; status: string | null; created_at: string; role: string | null; source?: string; link?: { id: string; version: number } | null }

const DOC_TYPES = ['title', 'deed', 'appraisal', 'receipt', 'policy', 'declarations', 'contract', 'warranty', 'statement', 'photo', 'id', 'correspondence', 'other'];
const SOURCES: Record<string, string> = { id: 'ID record', estate: 'Estate document', recorded: 'Recorded document', policy: 'Policy', ownership: 'Ownership', valuation: 'Valuation', insurance: 'Insurance policy', tax: 'Tax form' };

/** Vault documents for a record: upload (images can be cropped first) or link one already in the Vault. Lists its own documents unless `docs` is given. */
export function LinkedDocuments({ subjectType, subjectId, scopeId, docs, docType = 'other', title = 'Documents' }: {
  subjectType: string; subjectId: string; scopeId: string; docs?: VaultDoc[]; docType?: string; title?: string;
}) {
  const { path } = useWorkspace();
  const save = useSaveResource('document_links');
  const unlink = useArchiveResource('document_links');
  const upload = useVaultUpload();
  const own = useWsQuery<VaultDoc[]>(['linked-docs', subjectType, subjectId], 'vault/linked', { query: { subject_type: subjectType, subject_id: subjectId }, enabled: !docs && !!subjectId });
  const list = docs ?? own.data ?? [];
  const [doc, setDoc] = useState('');
  const [role, setRole] = useState('');
  const [type, setType] = useState(docType);
  const [editing, setEditing] = useState<File | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [err, setErr] = useState<unknown>(null);
  const link = (documentId: string) => save.mutateAsync({ data: { scope_id: scopeId, document_id: documentId, subject_type: subjectType, subject_id: subjectId, role: role || null } });
  const send = async (f: File) => {
    setEditing(null); setErr(null); setBusy(f.name);
    try { await link(await upload(f, { scopeId, docType: type, title: role || f.name })); setRole(''); } catch (x) { setErr(x); } finally { setBusy(null); }
  };
  const take = (fs: File[]) => { for (const f of fs) { if (isEditableImage(f) && fs.length === 1) setEditing(f); else void send(f); } };
  return (
    <Card title={title} subtitle="Scans and originals for this record: uploaded here, linked from the Vault, or attached to a related record" pad={false}
      actions={<Link className="btn-secondary btn-sm" to={path('vault')}>Open the Vault</Link>}>
      {own.isLoading && !docs ? <p className="px-5 py-4 text-sm text-muted">Loading…</p> : list.length ? (
        <ul className="divide-y divide-line">{list.map((d) => (
          <li key={d.id} className="flex items-center gap-3 px-5 py-3 hover:bg-sunken/40">
            <span aria-hidden className="text-muted">▣</span>
            <Link to={path(`vault/${d.id}`)} className="min-w-0 flex-1"><span className="font-medium">{d.title}</span>
              <span className="block text-xs text-muted">{[d.role ? humanize(d.role) : null, d.doc_type ? humanize(d.doc_type) : null, d.source && d.source !== 'linked' ? `via ${SOURCES[d.source] ?? d.source}` : null, `added ${date(d.created_at)}`].filter(Boolean).join(' · ')}</span></Link>
            <StatusBadge status={d.status === 'quarantined' ? 'scanning' : d.status} />
            {d.link && <button type="button" className="link text-xs text-negative" disabled={unlink.isPending} aria-label={`Unlink ${d.title}`}
              onClick={() => d.link && unlink.mutate({ id: d.link.id, version: d.link.version })}>Unlink</button>}
          </li>
        ))}</ul>
      ) : <p className="px-5 py-4 text-sm text-muted">No documents yet.</p>}
      <div className="space-y-3 border-t border-line px-5 py-4">
        {!scopeId ? <p className="text-xs text-muted">This record has no privacy scope, so documents can't be attached.</p> : (
          <>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label className="field"><span>What it is (optional)</span><input value={role} onChange={(e) => setRole(e.target.value)} placeholder="e.g. Registration, Title, Appraisal" /></label>
              <label className="field"><span>Document type</span>
                <select value={type} onChange={(e) => setType(e.target.value)}>{DOC_TYPES.map((t) => <option key={t} value={t}>{humanize(t)}</option>)}</select></label>
            </div>
            {busy ? <p className="rounded-lg border border-line px-3 py-4 text-center text-sm" role="status">Uploading {busy}… it's encrypted and scanned before anyone can open it.</p>
              : <Dropzone onFiles={take} multiple compact label="Drop scans, photos or PDFs" />}
            <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); void link(doc).then(() => { setDoc(''); setRole(''); }); }}>
              <div className="min-w-56 flex-1"><RecordPicker type="documents" value={doc} onChange={setDoc} label="Or link one already in the Vault" /></div>
              <button className="btn-secondary" disabled={!doc || save.isPending}>Link</button>
            </form>
          </>
        )}
        <FormError error={err ?? save.error ?? unlink.error} />
      </div>
      {editing && <ImageEditor file={editing} onCancel={() => setEditing(null)} onDone={(f) => void send(f)} />}
    </Card>
  );
}

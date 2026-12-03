import { useState } from 'react';
import { Link } from 'react-router';
import { useArchiveResource, useMeta, useSaveResource, useWsQuery } from '../api/hooks';
import { ws } from '../api/client';
import { useWorkspace } from '../app/workspace';
import { Dialog, Empty, FormError, KeyValue, Loading, StatusBadge } from './ui';
import { CardGrid, CardLink, RecordPicker, SectionHeader, ViewToggle, useView } from './resource';
import { Dropzone, ImageEditor, isEditableImage, useVaultUpload } from './upload';
import { date, humanize } from '../lib/format';

export interface VaultDoc { id: string; title: string; doc_type: string | null; status: string | null; created_at: string; role: string | null; source?: string; link?: { id: string; version: number } | null; mime?: string | null }

const DOC_TYPES = ['title', 'registration', 'deed', 'appraisal', 'inspection', 'certificate', 'permit', 'receipt', 'policy', 'declarations', 'contract', 'warranty', 'manual', 'statement', 'tax_form', 'photo', 'id', 'correspondence', 'other'];

// Common roles beyond a record's key-document kinds.
const EXTRA_ROLES: Record<string, string[]> = {
  asset: ['photo', 'receipt', 'manual', 'insurance_card', 'service_record', 'correspondence'],
  property: ['photo', 'receipt', 'tax_bill', 'insurance', 'inspection_report', 'floor_plan', 'correspondence'],
  person: ['medical', 'education', 'employment', 'financial', 'correspondence'],
  default: ['statement', 'contract', 'receipt', 'correspondence', 'photo'],
};
const KEY_TYPE: Record<string, string> = { asset: 'asset_documents', property: 'property_documents', person: 'person_documents' };
// The vault type a role implies.
const ROLE_DOC_TYPE: Record<string, string> = {
  registration: 'registration', coast_guard_documentation: 'registration', title: 'title', appraisal: 'appraisal', inspection: 'inspection', inspection_report: 'inspection',
  warranty: 'warranty', home_warranty: 'warranty', deed: 'deed', owners_title_policy: 'policy', insurance: 'policy', insurance_card: 'insurance_card', survey: 'survey',
  elevation_certificate: 'certificate', certificate_of_occupancy: 'certificate', certificate_of_authenticity: 'certificate', airworthiness_certificate: 'certificate',
  grading_report: 'report', rental_permit: 'permit', building_permit: 'permit', closing_disclosure: 'contract', bill_of_sale: 'receipt', receipt: 'receipt', photo: 'photo',
  manual: 'manual', tax_bill: 'tax_form', statement: 'statement', contract: 'contract', correspondence: 'correspondence',
};

/** "What it is": the record's key-document kinds and common roles, or Other with free text. */
function RoleField({ subjectType, value, onChange }: { subjectType: string; value: string; onChange: (role: string, docType?: string) => void }) {
  const meta = useMeta().data?.resources;
  const keyMeta = KEY_TYPE[subjectType] ? meta?.[KEY_TYPE[subjectType]!] : undefined;
  const opts = [...new Set([...Object.keys(keyMeta?.variants?.kinds ?? {}).filter((k) => k !== 'other'), ...(EXTRA_ROLES[subjectType] ?? EXTRA_ROLES.default!)])];
  const [other, setOther] = useState(value !== '' && !opts.includes(value));
  return (
    <div className="field">
      <span>What it is</span>
      <select value={other ? '__other' : value} onChange={(e) => { const x = e.target.value; setOther(x === '__other'); onChange(x === '__other' ? '' : x, ROLE_DOC_TYPE[x]); }}>
        <option value="">— Select —</option>
        {opts.map((o) => <option key={o} value={o}>{humanize(o)}</option>)}
        <option value="__other">Other…</option>
      </select>
      {other && <input className="mt-2" value={value} maxLength={32} onChange={(e) => onChange(e.target.value)} placeholder="Describe it" aria-label="What it is (other)" />}
    </div>
  );
}
const SOURCES: Record<string, string> = { id: 'ID record', estate: 'Estate document', recorded: 'Recorded document', policy: 'Policy', ownership: 'Ownership', valuation: 'Valuation',
  insurance: 'Insurance policy', tax: 'Tax form' };

const status = (d: VaultDoc) => (d.status === 'quarantined' ? 'scanning' : d.status);
const via = (d: VaultDoc) => (d.source && d.source !== 'linked' ? `via ${SOURCES[d.source] ?? humanize(d.source)}` : null);

const KIND_ICON: Record<string, string> = { 'application/pdf': 'PDF', 'text/csv': 'CSV', 'text/plain': 'TXT', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'XLSX' };

/** Preview of the first page or image; a typed placeholder while it's being scanned or when there is none. */
export function DocThumb({ d, className = 'h-40', fit = 'cover' }: { d: VaultDoc; className?: string; fit?: 'cover' | 'contain' }) {
  const { id: wsId } = useWorkspace();
  const [failed, setFailed] = useState(false);
  const pending = d.status === 'quarantined';
  const pdf = d.mime === 'application/pdf';
  return (
    <div className={`relative overflow-hidden rounded-lg border border-line bg-sunken ${className}`}>
      {!pending && !failed ? (
        <img src={`/api/v1/${ws(wsId, `vault/documents/${d.id}/thumbnail`)}`} alt="" loading="lazy" onError={() => setFailed(true)}
          className={`h-full w-full ${fit === 'contain' ? 'object-contain' : `object-cover ${pdf ? 'object-top' : 'object-center'}`}`} />
      ) : (
        <div className="flex h-full flex-col items-center justify-center gap-1 text-muted">
          <span aria-hidden className="text-3xl">{pending ? '⧗' : '▣'}</span>
          <span className="text-xs font-medium tracking-wide">{pending ? 'Scanning…' : (d.mime && KIND_ICON[d.mime]) ?? (d.doc_type ? humanize(d.doc_type) : 'Document')}</span>
        </div>
      )}
    </div>
  );
}

function DocCard({ d }: { d: VaultDoc }) {
  return (
    <>
      <DocThumb d={d} />
      <div className="mt-3 flex items-start justify-between gap-2">
        <div className="min-w-0"><p className="eyebrow truncate">{d.role ? humanize(d.role) : d.doc_type ? humanize(d.doc_type) : 'Document'}</p>
          <p className="mt-1 truncate font-medium" title={d.title}>{d.title}</p></div>
        <StatusBadge status={status(d)} />
      </div>
      <div className="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
        <span className="truncate">{[d.doc_type ? humanize(d.doc_type) : null, via(d), date(d.created_at)].filter(Boolean).join(' · ')}</span>
        <CardLink to={`vault/${d.id}`} className="shrink-0">Open</CardLink>
      </div>
    </>
  );
}

/**
 * Standard documents section for any record (person, entity, asset, property, debt, account, job): Cards | Table,
 * click a document for details (rename its role, unlink), Add to upload (images can be cropped) or link from the Vault.
 * Lists the record's own documents unless `docs` is given.
 */
/** Vault documents linked to a record (what `DocumentsSection` lists when it isn't handed `docs`). */
export function useLinkedDocs(subjectType: string, subjectId: string, enabled = true) {
  return useWsQuery<VaultDoc[]>(['linked-docs', subjectType, subjectId], 'vault/linked', { query: { subject_type: subjectType, subject_id: subjectId }, enabled: enabled && !!subjectId });
}

export function DocumentsSection({ subjectType, subjectId, scopeId, docs, docType = 'other', title = 'Documents', description }: {
  subjectType: string; subjectId: string; scopeId: string; docs?: VaultDoc[]; docType?: string; title?: string; description?: string;
}) {
  const { path } = useWorkspace();
  const own = useLinkedDocs(subjectType, subjectId, !docs);
  const list = docs ?? own.data ?? [];
  const [view, setView] = useView('documents', 'cards');
  const [open, setOpen] = useState<VaultDoc | null>(null);
  const [adding, setAdding] = useState(false);
  return (
    <section className="card">
      <SectionHeader title={title} description={description ?? 'Scans and originals for this record: added here, linked from the Vault, or attached to a related record.'}>
        <ViewToggle label={`${title} view`} view={view} onChange={setView} />
        <Link className="btn-ghost btn-sm" to={path('vault')}>Vault</Link>
        {scopeId && <button className="btn-primary btn-sm" onClick={() => setAdding(true)}>Add</button>}
      </SectionHeader>
      <div className="card-pad">
        {own.isLoading && !docs ? <Loading /> : list.length === 0 ? (
          <Empty title="No documents yet" action={scopeId ? <button className="btn-primary" onClick={() => setAdding(true)}>Add document</button> : undefined}>
            {scopeId ? 'Drop in a scan, photo or PDF, or link one already in the Vault.' : "This record has no privacy scope, so documents can't be attached."}</Empty>
        ) : view === 'cards' ? (
          <CardGrid items={list} card={(d) => <DocCard d={d} />} onOpen={setOpen} openLabel={(d) => `Open ${d.title}`} onAdd={scopeId ? () => setAdding(true) : undefined} addLabel="Add document" />
        ) : (
          <div className="table-wrap"><table className="data-table">
            <thead><tr><th>Document</th><th>What it is</th><th>Type</th><th>From</th><th>Added</th><th>Status</th></tr></thead>
            <tbody>{list.map((d) => (
              <tr key={d.id} className="cursor-pointer" onClick={() => setOpen(d)}>
                <td><button type="button" className="text-left font-medium underline-offset-4 hover:underline" onClick={(e) => { e.stopPropagation(); setOpen(d); }}>{d.title}</button></td>
                <td>{d.role ? humanize(d.role) : '—'}</td><td>{d.doc_type ? humanize(d.doc_type) : '—'}</td><td className="text-xs text-muted">{via(d) ?? 'Linked here'}</td>
                <td className="num">{date(d.created_at)}</td><td><StatusBadge status={status(d)} /></td>
              </tr>
            ))}</tbody>
          </table></div>
        )}
      </div>
      {open && <DocumentDialog d={open} subjectType={subjectType} onClose={() => setOpen(null)} />}
      {adding && <AddDocumentDialog subjectType={subjectType} subjectId={subjectId} scopeId={scopeId} docType={docType} onClose={() => setAdding(false)} />}
    </section>
  );
}

function DocumentDialog({ d, subjectType, onClose }: { d: VaultDoc; subjectType: string; onClose: () => void }) {
  const { path } = useWorkspace();
  const save = useSaveResource('document_links');
  const unlink = useArchiveResource('document_links');
  const [role, setRole] = useState(d.role ?? '');
  return (
    <Dialog open onClose={onClose} title={d.title}>
      <div className="space-y-4">
        <DocThumb d={d} className="h-72" fit="contain" />
        <KeyValue items={[['What it is', d.role ? humanize(d.role) : '—'], ['Type', d.doc_type ? humanize(d.doc_type) : '—'], ['From', via(d) ?? 'Linked to this record'],
          ['Added', date(d.created_at)], ['Status', <StatusBadge key="s" status={status(d)} />]]} />
        {d.link ? (
          <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate({ id: d.link!.id, data: { role: role || null }, version: d.link!.version }, { onSuccess: onClose }); }}>
            <div className="min-w-56 flex-1"><RoleField subjectType={subjectType} value={role} onChange={(r) => setRole(r)} /></div>
            <button className="btn-secondary" disabled={save.isPending || role === (d.role ?? '')}>Save</button>
          </form>
        ) : <p className="text-xs text-muted">Attached {via(d) ?? 'elsewhere'}; change or remove it on that record.</p>}
        <FormError error={save.error ?? unlink.error} />
        <div className="flex flex-wrap justify-between gap-2 border-t border-line pt-4">
          {d.link ? <button type="button" className="btn-danger btn-sm" disabled={unlink.isPending}
            onClick={() => { if (confirm('Unlink this document from the record? It stays in the Vault.')) unlink.mutate({ id: d.link!.id, version: d.link!.version }, { onSuccess: onClose }); }}>Unlink</button> : <span />}
          <Link className="btn-primary btn-sm" to={path(`vault/${d.id}`)} onClick={onClose}>Open in Vault</Link>
        </div>
      </div>
    </Dialog>
  );
}

function AddDocumentDialog({ subjectType, subjectId, scopeId, docType, onClose }: { subjectType: string; subjectId: string; scopeId: string; docType: string; onClose: () => void }) {
  const save = useSaveResource('document_links');
  const upload = useVaultUpload();
  const [doc, setDoc] = useState('');
  const [role, setRole] = useState('');
  const [type, setType] = useState(docType);
  const [taxYear, setTaxYear] = useState(String(new Date().getFullYear() - 1));
  const docMeta = useMeta().data?.resources.documents;
  const types = docMeta?.fields.find((f) => f.name === 'doc_type')?.values ?? DOC_TYPES;
  const wantsYear = !!docMeta?.variants?.kinds[type]?.tax_year;
  const needsYear = !!docMeta?.variants?.required?.[type]?.includes('tax_year');
  const yearOk = !needsYear || /^\d{4}$/.test(taxYear);
  const [editing, setEditing] = useState<File | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [done, setDone] = useState(0);
  const [err, setErr] = useState<unknown>(null);
  const link = (documentId: string) => save.mutateAsync({ data: { scope_id: scopeId, document_id: documentId, subject_type: subjectType, subject_id: subjectId, role: role || null } });
  const send = async (f: File) => {
    setEditing(null); setErr(null); setBusy(f.name);
    try { await link(await upload(f, { scopeId, docType: type, title: role ? humanize(role) : f.name, taxYear: wantsYear && /^\d{4}$/.test(taxYear) ? taxYear : undefined })); setDone((n) => n + 1); } catch (x) { setErr(x); } finally { setBusy(null); }
  };
  const take = (fs: File[]) => { for (const f of fs) { if (isEditableImage(f) && fs.length === 1) setEditing(f); else void send(f); } };
  return (
    <Dialog open onClose={onClose} title="Add document" wide>
      <div className="space-y-4">
        <div className={`grid grid-cols-1 gap-3 ${wantsYear ? 'sm:grid-cols-3' : 'sm:grid-cols-2'}`}>
          <RoleField subjectType={subjectType} value={role} onChange={(r, t) => { setRole(r); if (t && types.includes(t)) setType(t); }} />
          <label className="field"><span>Document type</span>
            <select value={type} onChange={(e) => setType(e.target.value)}>{types.map((t) => <option key={t} value={t}>{humanize(t)}</option>)}</select></label>
          {wantsYear && <label className="field"><span>{docMeta?.variants?.kinds[type]?.tax_year ?? 'Tax year'}{needsYear ? ' *' : ''}</span>
            <input inputMode="numeric" maxLength={4} value={taxYear} onChange={(e) => setTaxYear(e.target.value.replace(/\D/g, ''))} required={needsYear} /></label>}
        </div>
        {busy ? <p className="rounded-lg border border-line px-3 py-6 text-center text-sm" role="status">Uploading {busy}… it's encrypted and scanned before anyone can open it.</p>
          : <Dropzone onFiles={take} multiple label="Drop scans, photos or PDFs" disabled={!yearOk} />}
        {done > 0 && <p className="text-sm text-positive" role="status">{done} document{done === 1 ? '' : 's'} added.</p>}
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); void link(doc).then(() => { setDoc(''); setDone((n) => n + 1); }).catch(setErr); }}>
          <div className="min-w-56 flex-1"><RecordPicker type="documents" value={doc} onChange={setDoc} label="Or link one already in the Vault" /></div>
          <button className="btn-secondary" disabled={!doc || save.isPending}>Link</button>
        </form>
        <FormError error={err} />
        <div className="flex justify-end border-t border-line pt-4"><button type="button" className="btn-primary" onClick={onClose}>Done</button></div>
      </div>
      {editing && <ImageEditor file={editing} onCancel={() => setEditing(null)} onDone={(f) => void send(f)} />}
    </Dialog>
  );
}

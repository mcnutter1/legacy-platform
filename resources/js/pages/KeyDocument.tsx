import { useState, type FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { api, ws } from '../api/client';
import { useArchiveResource, useMeta, useResource, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, ErrorState, FormError, KeyValue, Loading, PageHeader, StatusBadge } from '../components/ui';
import { RefLabel, ResourceForm, useMetaFor } from '../components/resource';
import { DocThumb } from '../components/documents';
import { Dropzone, useVaultUpload } from '../components/upload';
import { DueChip, idExpiry } from '../components/people';
import { KEY, kindLabel, shownNumber, type KeyType } from '../components/keyDocuments';
import { date } from '../lib/format';
import { useQueryClient } from '@tanstack/react-query';

interface HistoryEntry { number_hint?: string; issuing_authority?: string; issued_on?: string; expires_on?: string; details?: Record<string, string>; status?: string;
  document_id?: string; version_id?: string; replaced_at: string; replaced_by?: string }
interface Version { id: string; version_no: number; original_filename: string | null; created_at: string }

const SECTION: Record<KeyType, string> = { person_documents: 'People & entities', asset_documents: 'Assets', property_documents: 'Real estate' };
const TAB: Record<KeyType, string> = { person_documents: 'ids', asset_documents: 'key', property_documents: 'key' };

/** One key document: its kind-specific details, validity, the scan, and every earlier version it replaced. */
export default function KeyDocument() {
  const { type = '', id = '' } = useParams();
  const t = type as KeyType;
  const k = KEY[t];
  const { path } = useWorkspace();
  const nav = useNavigate();
  const q = useResource(type, id);
  const meta = useMetaFor(type);
  const archive = useArchiveResource(type);
  const [edit, setEdit] = useState(false);
  const [renew, setRenew] = useState(false);
  const r = q.data;
  const owner = useResource(k?.subject ?? 'persons', r && k ? String(r[k.parent as keyof AnyRecord] ?? '') || undefined : undefined);
  const versions = useWsQuery<Version[]>(['doc-versions', r?.document_id], `vault/documents/${String(r?.document_id ?? '')}/versions`, { enabled: !!r?.document_id });
  if (!k) return <ErrorState error={new Error('Unknown document type')} />;
  if (q.isLoading || !meta) return <Loading />;
  if (!r) return <ErrorState error={q.error} />;
  const kind = String(r.kind);
  const e = idExpiry(r);
  const fields = Object.entries(meta.variants?.kinds[kind] ?? {}).filter(([f]) => f !== 'renew_reminder_days');
  const details = Object.entries(meta.variants?.details?.[kind] ?? {});
  const d = (r.details ?? {}) as Record<string, string>;
  const history = ([...(Array.isArray(r.history) ? r.history : [])] as HistoryEntry[]).reverse();
  const parentId = String(r[k.parent as keyof AnyRecord] ?? '');
  const single = meta.variants?.single?.includes(kind);
  const value = (f: string) => (f === k.number ? shownNumber(t, r) ?? '—' : f === 'issued_on' || f === 'expires_on' ? (r[f] ? date(String(r[f])) : f === 'expires_on' ? 'Does not expire' : '—') : String(r[f as keyof AnyRecord] ?? '—'));
  const versionNo = (vid?: string) => versions.data?.find((v) => v.id === vid)?.version_no;
  return (
    <div className="space-y-6">
      <PageHeader eyebrow={kindLabel(kind)} title={String(r.label || kindLabel(kind))}
        crumbs={[{ label: SECTION[t], to: k.path.split('/')[0]! }, ...(owner.data ? [{ label: String(owner.data._title ?? owner.data.name ?? owner.data.display_name ?? 'Record'), to: `${k.path}/${parentId}` }] : []),
          { label: t === 'person_documents' ? 'IDs & vital records' : 'Key documents', to: `${k.path}/${parentId}?tab=${TAB[t]}` }]}
        description={<span>For <Link className="link" to={path(`${k.path}/${parentId}?tab=${TAB[t]}`)}><RefLabel type={k.subject} id={parentId} /></Link>
          {single ? ' · one current record; renew it when a new one is issued' : ''}</span>}
        actions={<>
          <button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button>
          <button className="btn-primary btn-sm" onClick={() => setRenew(true)}>{r.expires_on ? 'Renew' : 'Replace'}</button>
        </>} />
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <div className="space-y-6 xl:col-span-2">
          <Card title="Details" actions={<span className="flex items-center gap-2"><StatusBadge status={String(r.status ?? 'current')} /><DueChip date={r.expires_on ? String(r.expires_on) : null} status={e.status} /></span>}>
            <KeyValue items={[
              ...fields.map(([f, l]) => [l, value(f)] as [string, string]),
              ...details.map(([kk, l]) => [l, d[kk] ? String(d[kk]) : '—'] as [string, string]),
              ['Original kept at', String(r.original_location ?? '—')],
              ...(r.notes ? [['Notes', String(r.notes)] as [string, string]] : []),
            ]} />
            {e.status === 'expiring' && <p className="mt-3 text-sm text-warning">Renewal window opened {date(e.renewFrom)}.</p>}
            {e.status === 'expired' && <p className="mt-3 text-sm text-negative">Expired {date(String(r.expires_on))}. Renew it to record the new one.</p>}
            {e.travelWarning && <p className="mt-3 text-sm text-warning">Under 6 months left: many countries won't admit you on this passport.</p>}
          </Card>
          <Card title="History" subtitle="Earlier versions this record replaced, newest first" pad={false}>
            {history.length === 0 ? <p className="px-5 py-4 text-sm text-muted">No earlier versions. When it's renewed, the current details and scan move here.</p> : (
              <div className="table-wrap"><table className="data-table">
                <thead><tr><th>Replaced</th><th>Issued</th><th>Expired</th><th>Number</th><th>Issued by</th><th>Scan</th></tr></thead>
                <tbody>{history.map((h, i) => (
                  <tr key={i}>
                    <td className="num">{date(h.replaced_at)}{h.replaced_by ? <span className="block text-xs text-muted">by {h.replaced_by}</span> : null}</td>
                    <td className="num">{date(h.issued_on ?? null)}</td><td className="num">{date(h.expires_on ?? null)}</td><td className="num">{h.number_hint ?? '—'}</td>
                    <td>{h.issuing_authority ?? '—'}</td>
                    <td>{h.document_id ? <Link className="link" to={path(`vault/${h.document_id}`)}>{versionNo(h.version_id) ? `Version ${versionNo(h.version_id)}` : 'Open'}</Link> : '—'}</td>
                  </tr>
                ))}</tbody>
              </table></div>
            )}
          </Card>
        </div>
        <Card title="Scan">
          {r.document_id ? (
            <div className="space-y-3">
              <DocThumb d={{ id: String(r.document_id), title: String(r.label ?? kind), doc_type: 'id', status: null, created_at: '', role: null }} className="h-80" fit="contain" />
              <div className="flex justify-between text-xs text-muted"><span>{versions.data?.length ? `${versions.data.length} version${versions.data.length === 1 ? '' : 's'}` : ''}</span>
                <Link className="link" to={path(`vault/${String(r.document_id)}`)}>Open in Vault</Link></div>
            </div>
          ) : <p className="text-sm text-muted">No scan attached. Use Edit to attach one, or Renew with the new document.</p>}
        </Card>
      </div>
      <div className="flex justify-end">
        <button type="button" className="btn-danger btn-sm" disabled={archive.isPending}
          onClick={() => { if (confirm('Archive this record? Its scan stays in the Vault.')) archive.mutate({ id: r.id, version: r.edit_version }, { onSuccess: () => nav(path(`${k.path}/${parentId}?tab=${TAB[t]}`)) }); }}>Archive</button>
      </div>
      <Dialog open={edit} onClose={() => setEdit(false)} title={`Edit ${kindLabel(kind)}`} wide>
        <ResourceForm meta={meta} record={r} hidden={[k.parent]} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />
      </Dialog>
      {renew && <RenewDialog type={t} r={r} onClose={() => setRenew(false)} />}
    </div>
  );
}

/** New details (and optionally the new scan, saved as a new version of the same Vault document); the old ones go to history. */
function RenewDialog({ type, r, onClose }: { type: KeyType; r: AnyRecord; onClose: () => void }) {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const meta = useMetaFor(type)!;
  const lists = useMeta().data?.options ?? {};
  const upload = useVaultUpload();
  const k = KEY[type];
  const kind = String(r.kind);
  const labels = meta.variants?.kinds[kind] ?? {};
  const detailDefs = meta.variants?.details?.[kind] ?? {};
  const list = meta.variants?.options?.[kind]?.issuing_authority;
  const [v, setV] = useState<Record<string, string>>({ issuing_authority: String(r.issuing_authority ?? '') });
  const [d, setD] = useState<Record<string, string>>({ ...((r.details ?? {}) as Record<string, string>) });
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<unknown>(null);
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true); setErr(null);
    try {
      const body: Record<string, unknown> = Object.fromEntries(Object.entries(v).filter(([, x]) => x !== ''));
      body.details = Object.fromEntries(Object.entries(d).filter(([, x]) => x !== ''));
      if (file) {
        const docId = await upload(file, { scopeId: String(r.scope_id), docType: type === 'person_documents' ? 'id' : 'other', title: String(r.label || kindLabel(kind)),
          documentId: r.document_id ? String(r.document_id) : undefined });
        body.document_id = docId;
      }
      await api(ws(wsId, `key-documents/${type}/${r.id}/renew`), { method: 'POST', body, ifMatch: r.edit_version });
      await qc.invalidateQueries({ queryKey: [wsId] });
      onClose();
    } catch (x) { setErr(x); } finally { setBusy(false); }
  };
  const field = (f: string, type2: 'text' | 'date' = 'text') => labels[f] && (
    <label key={f} className="field"><span>{labels[f]}{meta.variants?.required?.[kind]?.includes(f) ? ' *' : ''}</span>
      {f === 'issuing_authority' && list ? (
        <select value={v[f] ?? ''} onChange={(e) => setV({ ...v, [f]: e.target.value })}><option value="">— Select —</option>
          {(lists[list] ?? []).map(([c, l]) => <option key={c} value={c}>{l} ({c})</option>)}</select>
      ) : <input type={type2} value={v[f] ?? ''} onChange={(e) => setV({ ...v, [f]: e.target.value })} required={meta.variants?.required?.[kind]?.includes(f)} />}
    </label>
  );
  return (
    <Dialog open onClose={onClose} title={`${r.expires_on ? 'Renew' : 'Replace'} ${kindLabel(kind)}`} wide>
      <form className="space-y-4" onSubmit={(e) => void submit(e)}>
        <p className="text-sm text-ink-soft">Enter the new document's details. The current details{r.document_id ? ' and scan' : ''} move to this record's history{r.document_id ? '; a new scan is saved as a new version of the same Vault document' : ''}.</p>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          {field(k.number)}{field('issuing_authority')}{field('issued_on', 'date')}{field('expires_on', 'date')}
          {Object.entries(detailDefs).map(([kk, l]) => (
            <label key={kk} className="field"><span>{l}</span><input value={d[kk] ?? ''} onChange={(e) => setD({ ...d, [kk]: e.target.value })} /></label>
          ))}
        </div>
        {file ? <p className="text-sm">New scan: <span className="font-medium">{file.name}</span> <button type="button" className="link ml-2 text-xs" onClick={() => setFile(null)}>Remove</button></p>
          : <Dropzone onFiles={(fs) => setFile(fs[0] ?? null)} label="Drop the new scan or photo (optional)" />}
        <FormError error={err} />
        <div className="flex justify-end gap-2 border-t border-line pt-4">
          <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
          <button className="btn-primary" disabled={busy}>{busy ? 'Saving…' : 'Save new version'}</button>
        </div>
      </form>
    </Dialog>
  );
}

import { useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, Notice, PageHeader } from '../components/ui';
import { ResourceSection, useScopes } from '../components/resource';
import { Dropzone, ImageEditor, isEditableImage } from '../components/upload';

const DOC_TYPES = ['statement', 'paystub', 'w2', '1099', 'k1', 'tax_return', 'tax_form', 'receipt', 'invoice', 'contract', 'deed', 'title', 'appraisal', 'policy', 'declarations', 'will', 'trust', 'poa', 'directive', 'id', 'insurance_card', 'warranty', 'photo', 'correspondence', 'other'];

export default function Vault() {
  const { id, path } = useWorkspace();
  const nav = useNavigate();
  const qc = useQueryClient();
  const { scopes } = useScopes('vault');
  const [scope, setScope] = useState('');
  const [docType, setDocType] = useState('other');
  const [taxYear, setTaxYear] = useState('');
  const [files, setFiles] = useState<File[]>([]);
  const [editing, setEditing] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<unknown>(null);
  const [done, setDone] = useState(0);
  const upload = async (e: FormEvent) => {
    e.preventDefault();
    if (!files.length) return;
    setBusy(true); setErr(null); setDone(0);
    try {
      for (const f of files) {
        const form = new FormData();
        form.set('file', f);
        form.set('scope_id', scope || scopes[0]?.id || '');
        form.set('doc_type', docType);
        if (taxYear) form.set('tax_year', taxYear);
        await api(ws(id, 'vault/documents'), { method: 'POST', form });
        setDone((n) => n + 1);
      }
      void qc.invalidateQueries({ queryKey: [id] });
      setFiles([]);
    } catch (x) {
      setErr(x);
    } finally {
      setBusy(false);
    }
  };
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Family" title="Vault" description="Encrypted document storage with versioning, retention and legal holds. Files are scanned before anyone can open them." />
      <Card title="Upload">
        <form onSubmit={upload} className="grid grid-cols-1 gap-4 sm:grid-cols-4">
          <label className="field"><span>Scope</span><select value={scope} onChange={(e) => setScope(e.target.value)}>{scopes.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
          <label className="field"><span>Type</span><select value={docType} onChange={(e) => setDocType(e.target.value)}>{DOC_TYPES.map((t) => <option key={t} value={t}>{t.replace(/_/g, ' ')}</option>)}</select></label>
          <label className="field"><span>Tax year (optional)</span><input inputMode="numeric" value={taxYear} onChange={(e) => setTaxYear(e.target.value)} /></label>
          <div className="sm:col-span-4"><Dropzone multiple onFiles={(fs) => setFiles((cur) => [...cur, ...fs])} disabled={busy} label="Drop files here" /></div>
          {files.length > 0 && (
            <ul className="divide-y divide-line rounded-lg border border-line sm:col-span-4">{files.map((f, i) => (
              <li key={`${f.name}-${i}`} className="flex items-center gap-3 px-3 py-2 text-sm">
                <span aria-hidden className="text-muted">{isEditableImage(f) ? '▧' : '▣'}</span>
                <span className="min-w-0 flex-1 truncate">{f.name}<span className="ml-2 text-xs text-muted">{(f.size / 1024 / 1024).toFixed(f.size > 1048576 ? 1 : 2)} MB</span></span>
                {isEditableImage(f) && <button type="button" className="link text-xs" disabled={busy} onClick={() => setEditing(i)}>Crop & adjust</button>}
                <button type="button" className="link text-xs text-negative" disabled={busy} onClick={() => setFiles(files.filter((_, k) => k !== i))} aria-label={`Remove ${f.name}`}>Remove</button>
              </li>
            ))}</ul>
          )}
          <div className="flex items-center gap-3 sm:col-span-4">
            <button className="btn-primary" disabled={busy || !files.length}>{busy ? `Uploading ${done + 1} of ${files.length}…` : `Upload${files.length > 1 ? ` ${files.length} files` : ''}`}</button>
            {!busy && done > 0 && <span className="text-sm text-positive" role="status">{done} file(s) uploaded and queued for scanning.</span>}
          </div>
          <div className="sm:col-span-4"><FormError error={err} /></div>
        </form>
        <div className="mt-4"><Notice>Each file is encrypted with its own key. Downloads use short-lived single-use links and are logged.</Notice></div>
        {editing !== null && files[editing] && <ImageEditor file={files[editing]!} onCancel={() => setEditing(null)}
          onDone={(f) => { setFiles(files.map((x, k) => (k === editing ? f : x))); setEditing(null); }} />}
      </Card>
      <ResourceSection type="documents" onOpen={(r) => nav(path(`vault/${r.id}`))} />
    </div>
  );
}

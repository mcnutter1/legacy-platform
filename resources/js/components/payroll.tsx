import { useState, type FormEvent } from 'react';
import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, Money, Notice } from './ui';
import { JobStatus } from './security';
import { Dropzone, ImageEditor, isEditableImage } from './upload';
import { date, humanize } from '../lib/format';

interface Pending { id: string; engine: string; provided_by: string | null; document_id: string | null; employer: string | null; pay_date: string | null; gross: string | null; net: string | null;
  created_at: string; checks_failed: number }

/** Paystub drafts (from uploads, Claude or ChatGPT) that still need "Approve paycheck". */
export function PendingPaychecks({ employer }: { employer?: string }) {
  const { path } = useWorkspace();
  const q = useWsQuery<Pending[]>(['payroll-pending'], 'payroll/pending');
  const dismiss = useCommand<{ id: string }>((b) => `vault/extractions/${b.id}/reject`);
  const rows = (q.data ?? []).filter((r) => !employer || !r.employer || r.employer.toLowerCase() === employer.toLowerCase());
  if (rows.length === 0) return null;
  return (
    <Card title="Paychecks to approve" subtitle="Nothing reaches payroll or your tax forecast until you approve it." pad={false}>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">Paystub drafts awaiting approval</caption>
          <thead><tr><th>Pay date</th><th>Employer</th><th className="text-right">Gross</th><th className="text-right">Net</th><th>From</th><th><span className="sr-only">Action</span></th></tr></thead>
          <tbody>{rows.map((r) => (
            <tr key={r.id}>
              <td>{r.pay_date ? date(r.pay_date) : '—'}</td>
              <td>{r.employer ?? '—'}</td>
              <td className="text-right"><Money value={r.gross} cents /></td>
              <td className="text-right"><Money value={r.net} cents /></td>
              <td className="text-xs">{r.provided_by ? `Values from ${r.provided_by}` : r.document_id ? 'Read from upload' : humanize(r.engine)}
                {r.checks_failed > 0 && <span className="block text-warning">{r.checks_failed} check{r.checks_failed === 1 ? '' : 's'} to look at</span>}</td>
              <td className="text-right"><div className="flex justify-end gap-2">
                <button type="button" className="btn-ghost btn-sm" disabled={dismiss.isPending} aria-label={`Dismiss paycheck${r.pay_date ? ` dated ${date(r.pay_date)}` : ''}`}
                  onClick={() => { if (confirm('Dismiss this paycheck draft? Nothing is added to payroll; the uploaded file stays in the Vault.')) dismiss.mutate({ id: r.id }); }}>Dismiss</button>
                <Link className="btn-primary btn-sm" to={path(`extractions/${r.id}`)}>Review &amp; approve</Link>
              </div></td>
            </tr>
          ))}</tbody>
        </table>
      </div>
      {dismiss.error ? <div className="px-5 pb-4"><FormError error={dismiss.error} /></div> : null}
    </Card>
  );
}

/** Upload a paystub for one job; it's scanned, read and queued for review. */
export function PaystubUpload({ employmentId, scopeId }: { employmentId: string; scopeId: string }) {
  const { id } = useWorkspace();
  const qc = useQueryClient();
  const [file, setFile] = useState<File | null>(null);
  const [editing, setEditing] = useState<File | null>(null);
  const [job, setJob] = useState<string | null>(null);
  const [err, setErr] = useState<unknown>(null);
  const upload = async (e: FormEvent) => {
    e.preventDefault();
    if (!file) return;
    setErr(null);
    const form = new FormData();
    form.set('file', file);
    form.set('scope_id', scopeId);
    form.set('doc_type', 'paystub');
    form.set('extract', 'paystub');
    form.set('employment_id', employmentId);
    form.set('origin', /Mobi/.test(navigator.userAgent) ? 'mobile' : 'upload');
    try {
      const r = await api<{ data: { extraction_job: { id: string } } }>(ws(id, 'vault/documents'), { method: 'POST', form });
      setJob(r.data.extraction_job.id);
      void qc.invalidateQueries({ queryKey: [id] });
    } catch (x) {
      setErr(x);
    }
  };
  return (
    <Card title="Add a paystub" subtitle="Camera, PDF or photo. You review what was read before anything is saved.">
      <form onSubmit={upload} className="space-y-3">
        {file ? (
          <div className="flex flex-wrap items-center gap-3 rounded-lg border border-line px-3 py-2 text-sm">
            <span className="min-w-0 flex-1 truncate">{file.name}</span>
            {isEditableImage(file) && <button type="button" className="link text-xs" onClick={() => setEditing(file)}>Crop & adjust</button>}
            <button type="button" className="link text-xs text-negative" onClick={() => setFile(null)}>Remove</button>
          </div>
        ) : <Dropzone onFiles={(fs) => { const f = fs[0]!; if (isEditableImage(f)) setEditing(f); else setFile(f); }} accept="application/pdf,image/*" label="Drop a paystub PDF or photo" />}
        <div className="flex flex-wrap items-center gap-3">
          <button className="btn-primary" disabled={!file}>Upload &amp; read</button>
          <JobStatus jobId={job} label="Scan & extraction" />
        </div>
      </form>
      {editing && <ImageEditor file={editing} onCancel={() => { setFile(editing); setEditing(null); }} onDone={(f) => { setFile(f); setEditing(null); }} />}
      <div className="mt-3"><FormError error={err} /></div>
      <div className="mt-3"><Notice>Files are scanned and encrypted before reading. Values appear in Paychecks to approve; nothing changes until you confirm them.</Notice></div>
    </Card>
  );
}

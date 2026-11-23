import { useState, type FormEvent } from 'react';
import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, Money, Notice } from './ui';
import { JobStatus } from './security';
import { date, humanize } from '../lib/format';

interface Pending { id: string; engine: string; provided_by: string | null; document_id: string | null; employer: string | null; pay_date: string | null; gross: string | null; net: string | null;
  created_at: string; checks_failed: number }

/** Paystub drafts (from uploads, Claude or ChatGPT) that still need "Approve paycheck". */
export function PendingPaychecks({ employer }: { employer?: string }) {
  const { path } = useWorkspace();
  const q = useWsQuery<Pending[]>(['payroll-pending'], 'payroll/pending');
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
              <td className="text-right"><Link className="btn-primary btn-sm" to={path(`extractions/${r.id}`)}>Review &amp; approve</Link></td>
            </tr>
          ))}</tbody>
        </table>
      </div>
    </Card>
  );
}

/** Upload a paystub for one job; it's scanned, read and queued for review. */
export function PaystubUpload({ employmentId, scopeId }: { employmentId: string; scopeId: string }) {
  const { id } = useWorkspace();
  const qc = useQueryClient();
  const [file, setFile] = useState<File | null>(null);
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
      <form onSubmit={upload} className="flex flex-wrap items-end gap-3">
        <label className="field min-w-64 flex-1"><span>Paystub (PDF or photo)</span><input type="file" accept="application/pdf,image/*" capture="environment" onChange={(e) => setFile(e.target.files?.[0] ?? null)} required /></label>
        <button className="btn-primary" disabled={!file}>Upload &amp; read</button>
        <JobStatus jobId={job} label="Scan & extraction" />
      </form>
      <div className="mt-3"><FormError error={err} /></div>
      <div className="mt-3"><Notice>Files are scanned and encrypted before reading. Values appear in Paychecks to approve; nothing changes until you confirm them.</Notice></div>
    </Card>
  );
}

import { useState } from 'react';
import { useCommand, useMeta, useWsQuery } from '../api/hooks';
import { Card, FormError, KeyValue, Notice, Query, StatusBadge } from './ui';
import { humanize, relative } from '../lib/format';

interface Run {
  snapshot_id: string; kind: string; status: string; started_at: string; finished_at: string | null; tables: number; rows: number; bytes: number; vault_total: number; vault_new: number;
  error: string | null; verify_status: string | null; verified_at: string | null; drill_status: string | null; drilled_at: string | null;
}
interface Status { configured: boolean; store: string | null; keys: 'kms' | 'env'; latest: Run | null; last_verified: Run | null; last_drill: Run | null; runs: Run[]; schedule: Record<string, string> }
interface Preview {
  snapshot_id: string; type: string; id: string; title: string | null; state: 'present' | 'archived' | 'deleted'; changed_fields: string[] | null;
  snapshot: Record<string, unknown>; current: Record<string, unknown> | null; children: Record<string, { in_snapshot: number; missing_now: number }>;
}

const mb = (n: number) => `${(n / 1048576).toFixed(1)} MB`;
const show = (v: unknown) => (v == null || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));
const badge = (s: string | null) => (s ? <StatusBadge status={s === 'ok' ? 'active' : s === 'running' ? 'pending' : 'failed'} label={humanize(s)} /> : <span className="text-muted">—</span>);

/** Settings › Backups: key custody, offsite snapshots with daily verification and weekly drills, and single-record restores. */
export function BackupsPanel() {
  const q = useWsQuery<Status>(['backups'], 'backups', { refetchInterval: 60_000 });
  return (
    <Query q={q}>{(s) => (
      <div className="space-y-6">
        <Card title="Protection" subtitle="Keys, field encryption and offsite copies">
          {s.keys !== 'kms' && <Notice tone="warning">Application keys are still in the server's environment file. Seal them with AWS KMS (see Operations runbook).</Notice>}
          {!s.configured && <div className="mt-2"><Notice tone="warning">Offsite backups are not configured yet (BACKUP_S3_BUCKET).</Notice></div>}
          <div className="mt-3"><KeyValue items={[
            ['Key custody', s.keys === 'kms' ? 'AWS KMS (keys never stored on disk)' : 'Environment file'],
            ['Confidential fields', 'Sealed at rest (AES-256, keys held by KMS)'],
            ['Documents', 'Per-file XChaCha20-Poly1305, data keys wrapped by the vault key'],
            ['Offsite copy', s.store ?? 'Not configured'],
            ['Last snapshot', s.latest ? <span key="l">{relative(s.latest.finished_at)} · {s.latest.rows.toLocaleString()} rows in {s.latest.tables} tables · {s.latest.vault_total} files</span> : '—'],
            ['Last verified', s.last_verified ? <span key="v">{badge(s.last_verified.verify_status)} {relative(s.last_verified.verified_at)}</span> : '—'],
            ['Last restore drill', s.last_drill ? <span key="d">{badge(s.last_drill.drill_status)} {relative(s.last_drill.drilled_at)}</span> : '—'],
            ['Schedule', Object.values(s.schedule).join(' · ')],
          ]} /></div>
        </Card>
        {s.configured && <RestoreRecord runs={s.runs.filter((r) => r.status === 'ok')} />}
        {s.runs.length > 0 && (
          <Card title="Snapshots" subtitle="Newest first" pad={false}>
            <div className="table-wrap max-h-96 overflow-y-auto">
              <table className="data-table">
                <caption className="sr-only">Recent offsite snapshots</caption>
                <thead><tr><th>Snapshot</th><th>Kind</th><th>Status</th><th className="text-right">Rows</th><th className="text-right">Size</th><th className="text-right">New files</th><th>Verified</th><th>Drill</th></tr></thead>
                <tbody>{s.runs.map((r) => (
                  <tr key={r.snapshot_id}><td className="num text-xs">{r.snapshot_id}<span className="block text-muted">{relative(r.started_at)}</span></td><td>{humanize(r.kind)}</td><td>{badge(r.status)}</td>
                    <td className="num text-right">{r.rows.toLocaleString()}</td><td className="num text-right">{mb(r.bytes)}</td><td className="num text-right">{r.vault_new}</td><td>{badge(r.verify_status)}</td><td>{badge(r.drill_status)}</td></tr>
                ))}</tbody>
              </table>
            </div>
          </Card>
        )}
      </div>
    )}</Query>
  );
}

function RestoreRecord({ runs }: { runs: Run[] }) {
  const meta = useMeta();
  const [snapshot, setSnapshot] = useState(runs[0]?.snapshot_id ?? '');
  const [type, setType] = useState('accounts');
  const [id, setId] = useState('');
  const [children, setChildren] = useState(false);
  const preview = useCommand<{ snapshot_id: string; type: string; id: string; include_children: boolean }, Preview>('backups/restore/preview');
  const restore = useCommand<{ snapshot_id: string; type: string; id: string; include_children: boolean }, { children: number; vault_files?: number }>('backups/restore');
  const types = Object.entries(meta.data?.resources ?? {}).filter(([, d]) => !d.readonly).sort((a, b) => a[1].label.localeCompare(b[1].label));
  const p = preview.data;
  const body = { snapshot_id: snapshot, type, id: id.trim(), include_children: children };
  return (
    <Card title="Restore a record" subtitle="Bring one record back as it was in a snapshot: an accidental edit or a deleted record (and its deleted child records). You need write access to it; restores are audited.">
      <form className="grid grid-cols-1 gap-3 md:grid-cols-4" onSubmit={(e) => { e.preventDefault(); restore.reset(); preview.mutate(body); }}>
        <label className="field"><span>Snapshot</span><select value={snapshot} onChange={(e) => setSnapshot(e.target.value)}>{runs.map((r) => <option key={r.snapshot_id} value={r.snapshot_id}>{r.snapshot_id} ({r.kind})</option>)}</select></label>
        <label className="field"><span>Record type</span><select value={type} onChange={(e) => setType(e.target.value)}>{types.map(([t, d]) => <option key={t} value={t}>{d.label}</option>)}</select></label>
        <label className="field"><span>Record ID</span><input value={id} onChange={(e) => setId(e.target.value)} placeholder="01…" spellCheck={false} /></label>
        <div className="flex items-end gap-3">
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={children} onChange={(e) => setChildren(e.target.checked)} />Include deleted child records</label>
          <button className="btn-secondary" disabled={!snapshot || id.trim().length < 20 || preview.isPending}>Preview</button>
        </div>
      </form>
      <FormError error={preview.error ?? restore.error} />
      {p && (
        <div className="mt-4 space-y-3">
          <p className="text-sm"><strong>{p.title ?? p.id}</strong> · now {p.state === 'deleted' ? <span className="text-negative">deleted</span> : humanize(p.state)}
            {p.changed_fields && <> · {p.changed_fields.length ? `${p.changed_fields.length} field${p.changed_fields.length === 1 ? '' : 's'} differ` : 'no differences'}</>}</p>
          <div className="table-wrap max-h-80 overflow-y-auto">
            <table className="data-table text-sm">
              <thead><tr><th>Field</th><th>In snapshot</th><th>Now</th></tr></thead>
              <tbody>{Object.keys(p.snapshot).filter((k) => !k.startsWith('_') && !['id', 'type', 'scope_id', 'edit_version', 'created_at', 'updated_at'].includes(k))
                .filter((k) => !p.changed_fields || p.changed_fields.includes(k) || p.state === 'deleted').map((k) => (
                  <tr key={k}><td>{humanize(k)}</td><td className="font-medium">{show(p.snapshot[k])}</td><td className="text-muted">{p.current ? show(p.current[k]) : '—'}</td></tr>
                ))}</tbody>
            </table>
          </div>
          {Object.entries(p.children).map(([t, c]) => <p key={t} className="text-xs text-muted">{humanize(t)}: {c.in_snapshot} in the snapshot, {c.missing_now} deleted since.</p>)}
          {restore.isSuccess ? <Notice tone="success">Restored{restore.data?.children ? ` with ${restore.data.children} child record${restore.data.children === 1 ? '' : 's'}` : ''}{restore.data?.vault_files ? ` and ${restore.data.vault_files} file${restore.data.vault_files === 1 ? '' : 's'}` : ''}.</Notice>
            : <button className="btn-primary" disabled={restore.isPending || (p.changed_fields?.length === 0 && !Object.values(p.children).some((c) => c.missing_now))} onClick={() => restore.mutate(body)}>Restore this version</button>}
        </div>
      )}
    </Card>
  );
}

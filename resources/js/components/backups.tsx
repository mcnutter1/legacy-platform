import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, KeyValue, Notice, Query, StatusBadge } from './ui';
import { humanize, relative } from '../lib/format';

export interface BackupRun {
  snapshot_id: string; kind: string; status: string; started_at: string; finished_at: string | null; tables: number; rows: number; bytes: number; vault_total: number; vault_new: number; vault_bytes: number | null;
  error: string | null; verify_status: string | null; verified_at: string | null; drill_status: string | null; drilled_at: string | null;
}
export interface BackupStatus { configured: boolean; store: string | null; keys: 'kms' | 'env'; latest: BackupRun | null; last_verified: BackupRun | null; last_drill: BackupRun | null; runs: BackupRun[]; schedule: Record<string, string> }
export interface RestorePreview {
  snapshot_id: string; type: string; id: string; title: string | null; state: 'present' | 'archived' | 'deleted'; changed_fields: string[] | null;
  snapshot: Record<string, unknown>; current: Record<string, unknown> | null; children: Record<string, { in_snapshot: number; missing_now: number }>;
}

const mb = (n: number) => `${(n / 1048576).toFixed(1)} MB`;
const badge = (s: string | null) => (s ? <StatusBadge status={s === 'ok' ? 'active' : s === 'running' ? 'pending' : 'failed'} label={humanize(s)} /> : <span className="text-muted">—</span>);

/** Settings › Backups: key custody, offsite snapshots with daily verification and weekly drills, and single-record restores. */
export function BackupsPanel() {
  const { path } = useWorkspace();
  const q = useWsQuery<BackupStatus>(['backups'], 'backups', { refetchInterval: 60_000 });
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
            ['Last snapshot', s.latest ? <span key="l">{relative(s.latest.finished_at)} · {s.latest.rows.toLocaleString()} rows in {s.latest.tables} tables · {s.latest.vault_total} files{s.latest.vault_bytes != null ? ` (${mb(s.latest.vault_bytes)})` : ''} · database {mb(s.latest.bytes)}</span> : '—'],
            ['Last verified', s.last_verified ? <span key="v">{badge(s.last_verified.verify_status)} {relative(s.last_verified.verified_at)}</span> : '—'],
            ['Last restore drill', s.last_drill ? <span key="d">{badge(s.last_drill.drill_status)} {relative(s.last_drill.drilled_at)}</span> : '—'],
            ['Schedule', Object.values(s.schedule).join(' · ')],
          ]} /></div>
        </Card>
        {s.configured && (
          <Card title="Browse & restore" subtitle="Open any snapshot like a folder, compare records with how they are now, and restore one or many."
            actions={<Link className="btn-primary btn-sm" to={path('backups')}>Open backup browser</Link>}>
            <p className="text-sm text-muted">{s.runs.filter((r) => r.status === 'ok').length} snapshots available. Restores need write access to the records and are audited.</p>
          </Card>
        )}
        {s.runs.length > 0 && (
          <Card title="Snapshots" subtitle="Newest first" pad={false}>
            <div className="table-wrap max-h-96 overflow-y-auto">
              <table className="data-table">
                <caption className="sr-only">Recent offsite snapshots</caption>
                <thead><tr><th>Snapshot</th><th>Kind</th><th>Status</th><th className="text-right">Rows</th><th className="text-right">Database</th><th className="text-right">Files</th><th className="text-right">New files</th><th>Verified</th><th>Drill</th></tr></thead>
                <tbody>{s.runs.map((r) => (
                  <tr key={r.snapshot_id}><td className="num text-xs">{r.snapshot_id}<span className="block text-muted">{relative(r.started_at)}</span></td><td>{humanize(r.kind)}</td><td>{badge(r.status)}</td>
                    <td className="num text-right">{r.rows.toLocaleString()}</td><td className="num text-right">{mb(r.bytes)}</td><td className="num text-right">{r.vault_total}{r.vault_bytes != null && <span className="block text-xs text-muted">{mb(r.vault_bytes)}</span>}</td><td className="num text-right">{r.vault_new}</td><td>{badge(r.verify_status)}</td><td>{badge(r.drill_status)}</td></tr>
                ))}</tbody>
              </table>
            </div>
          </Card>
        )}
      </div>
    )}</Query>
  );
}

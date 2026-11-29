import { useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { useCommand, useMeta, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Empty, FormError, Notice, PageHeader, Query } from '../components/ui';
import { Segmented } from '../components/trendChart';
import { humanize, relative } from '../lib/format';
import type { BackupRun, BackupStatus, RestorePreview } from '../components/backups';

type Status = 'same' | 'changed' | 'deleted' | 'archived';
interface TypeNode { type: string; label: string; total: number; same: number; changed: number; deleted: number; archived: number; added: number }
interface Tree { snapshot_id: string; areas: { domain: string; changed: number; deleted: number; types: TypeNode[] }[] }
interface Row { id: string; title: string; status: Status; snapshot_updated_at: string | null; current_updated_at: string | null; current_title: string | null }
interface RecordsPage { total: number; page: number; label: string; records: Row[] }

/** Snapshot ids are UTC: 20261129T225439691Z. */
export function snapshotDate(id: string): Date {
  const m = /^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})/.exec(id);
  return m ? new Date(Date.UTC(+m[1]!, +m[2]! - 1, +m[3]!, +m[4]!, +m[5]!, +m[6]!)) : new Date(NaN);
}
const when = (id: string) => snapshotDate(id).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
const STATUS: Record<Status, [string, string]> = {
  deleted: ['Deleted since', 'bg-negative/10 text-negative'], changed: ['Changed since', 'bg-gold-tint text-warning'],
  archived: ['Archived since', 'bg-sunken text-ink-soft'], same: ['Unchanged', 'bg-sunken text-muted'],
};
const Pill = ({ s }: { s: Status }) => <span className={`badge ${STATUS[s][1]}`}>{STATUS[s][0]}</span>;
const show = (v: unknown) => (v == null || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

export default function Backups() {
  const { path } = useWorkspace();
  const [params, setParams] = useSearchParams();
  const set = (k: string, v: string | null) => { const p = new URLSearchParams(params); v ? p.set(k, v) : p.delete(k); setParams(p, { replace: true }); };
  const status = useWsQuery<BackupStatus>(['backups'], 'backups', { refetchInterval: 60_000 });
  const snapshot = params.get('snapshot');
  const type = params.get('type');
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Admin" title="Backups & restore"
        description="Browse any snapshot like a folder: pick a point in time, open an area and a record type, compare a record with how it is now, and restore it."
        actions={<Link className="btn-secondary btn-sm" to={path('settings')}>Settings</Link>} />
      <Query q={status}>{(s) => {
        const ok = s.runs.filter((r) => r.status === 'ok');
        const current = snapshot ?? ok[0]?.snapshot_id ?? null;
        if (!s.configured || !current) return <Card><Empty title="No snapshots yet">Offsite backups run hourly once S3 is configured.</Empty></Card>;
        return (
          <>
            <StatusStrip s={s} />
            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[250px_300px_minmax(0,1fr)]">
              <Timeline runs={ok} selected={current} onSelect={(id) => { const p = new URLSearchParams(params); p.set('snapshot', id); setParams(p, { replace: true }); }} />
              <TreePane snapshot={current} selected={type} onSelect={(t) => set('type', t)} />
              {type ? <RecordsPane key={`${current}:${type}`} snapshot={current} type={type} /> : (
                <Card><p className="text-sm text-muted">Choose a record type on the left to see its records in the {when(current)} snapshot, marked as changed or deleted since.</p></Card>
              )}
            </div>
          </>
        );
      }}</Query>
    </div>
  );
}

function StatusStrip({ s }: { s: BackupStatus }) {
  const item = (label: string, value: string, tone = '') => <div><p className="text-xs text-muted">{label}</p><p className={`text-sm font-medium ${tone}`}>{value}</p></div>;
  return (
    <div className="card card-pad grid grid-cols-2 gap-4 md:grid-cols-5">
      {item('Keys', s.keys === 'kms' ? 'Sealed with AWS KMS' : 'In environment file', s.keys === 'kms' ? 'text-positive' : 'text-warning')}
      {item('Offsite copy', s.store ?? '—')}
      {item('Last snapshot', s.latest ? relative(s.latest.finished_at) : '—')}
      {item('Last verified', s.last_verified ? `${humanize(s.last_verified.verify_status ?? '')} · ${relative(s.last_verified.verified_at)}` : '—', s.last_verified?.verify_status === 'ok' ? 'text-positive' : '')}
      {item('Last restore drill', s.last_drill ? `${humanize(s.last_drill.drill_status ?? '')} · ${relative(s.last_drill.drilled_at)}` : '—', s.last_drill?.drill_status === 'ok' ? 'text-positive' : '')}
    </div>
  );
}

function Timeline({ runs, selected, onSelect }: { runs: BackupRun[]; selected: string; onSelect: (id: string) => void }) {
  const [kind, setKind] = useState<'all' | 'daily' | 'monthly'>('all');
  const days = useMemo(() => {
    const list = runs.filter((r) => kind === 'all' || r.kind === kind || (kind === 'daily' && r.kind === 'monthly'));
    const out: [string, BackupRun[]][] = [];
    for (const r of list) {
      const d = snapshotDate(r.snapshot_id).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
      const last = out[out.length - 1];
      if (last && last[0] === d) last[1].push(r); else out.push([d, [r]]);
    }
    return out;
  }, [runs, kind]);
  return (
    <Card title="Snapshots" pad={false} actions={<Segmented label="Snapshot kind" value={kind} onChange={setKind} options={[['all', 'All'], ['daily', 'Daily'], ['monthly', 'Monthly']]} />}>
      <nav aria-label="Snapshots" className="max-h-[70vh] overflow-y-auto">
        {days.map(([day, rs]) => (
          <div key={day}>
            <p className="sticky top-0 bg-surface px-4 py-1.5 text-xs font-semibold text-muted">{day}</p>
            <ul>{rs.map((r) => (
              <li key={r.snapshot_id}>
                <button type="button" onClick={() => onSelect(r.snapshot_id)} aria-current={r.snapshot_id === selected}
                  className={`flex w-full items-center justify-between gap-2 px-4 py-1.5 text-left text-sm hover:bg-sunken/60 ${r.snapshot_id === selected ? 'bg-pine-tint font-semibold text-pine' : ''}`}>
                  <span>{snapshotDate(r.snapshot_id).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' })}</span>
                  <span className="flex items-center gap-1 text-xs text-muted">
                    {r.kind !== 'hourly' && <span className="badge bg-sunken">{humanize(r.kind)}</span>}
                    {r.verify_status === 'ok' && <span title="Verified" className="text-positive">✓</span>}
                    {r.drill_status === 'ok' && <span title="Restore drill passed" className="text-positive">⟲</span>}
                    {(r.verify_status === 'failed' || r.drill_status === 'failed') && <span title="A check failed" className="text-negative">!</span>}
                  </span>
                </button>
              </li>
            ))}</ul>
          </div>
        ))}
      </nav>
    </Card>
  );
}

function TreePane({ snapshot, selected, onSelect }: { snapshot: string; selected: string | null; onSelect: (t: string) => void }) {
  const meta = useMeta();
  const q = useWsQuery<Tree>(['backup-tree', snapshot], `backups/snapshots/${snapshot}/tree`, { staleTime: 60_000 });
  const [filter, setFilter] = useState('');
  const [onlyChanges, setOnlyChanges] = useState(false);
  const [open, setOpen] = useState<Record<string, boolean>>({});
  return (
    <Card title={`Contents · ${when(snapshot)}`} pad={false}>
      <div className="space-y-2 border-b border-line px-4 py-3">
        <input className="w-full" placeholder="Filter record types" value={filter} onChange={(e) => setFilter(e.target.value)} aria-label="Filter record types" />
        <label className="flex items-center gap-2 text-xs"><input type="checkbox" checked={onlyChanges} onChange={(e) => setOnlyChanges(e.target.checked)} />Only types with changes or deletions</label>
      </div>
      <Query q={q}>{(t) => (
        <ul className="max-h-[62vh] overflow-y-auto py-1" role="tree" aria-label="Snapshot contents">
          {t.areas.map((a) => {
            const types = a.types.filter((x) => (!onlyChanges || x.changed + x.deleted + x.archived > 0) && x.label.toLowerCase().includes(filter.toLowerCase()));
            if (!types.length) return null;
            const isOpen = open[a.domain] ?? (!!filter || types.some((x) => x.type === selected) || a.changed + a.deleted > 0);
            return (
              <li key={a.domain} role="treeitem" aria-expanded={isOpen}>
                <button type="button" className="flex w-full items-center justify-between px-3 py-1.5 text-left text-sm font-semibold hover:bg-sunken/60" onClick={() => setOpen((o) => ({ ...o, [a.domain]: !isOpen }))}>
                  <span>{isOpen ? '▾' : '▸'} 📁 {meta.data?.domains[a.domain] ?? humanize(a.domain)}</span>
                  <span className="text-xs font-normal text-muted">{a.deleted ? <span className="text-negative">{a.deleted} deleted </span> : null}{a.changed ? `${a.changed} changed` : ''}</span>
                </button>
                {isOpen && <ul role="group">{types.map((x) => (
                  <li key={x.type} role="treeitem" aria-selected={x.type === selected}>
                    <button type="button" onClick={() => onSelect(x.type)}
                      className={`flex w-full items-center justify-between gap-2 py-1 pl-8 pr-3 text-left text-sm hover:bg-sunken/60 ${x.type === selected ? 'bg-pine-tint text-pine' : ''}`}>
                      <span className="truncate">{x.label}</span>
                      <span className="flex shrink-0 items-center gap-1 text-xs">
                        <span className="text-muted">{x.total}</span>
                        {x.changed > 0 && <span className="badge bg-gold-tint text-warning">{x.changed}</span>}
                        {x.deleted > 0 && <span className="badge bg-negative/10 text-negative">{x.deleted}</span>}
                      </span>
                    </button>
                  </li>
                ))}</ul>}
              </li>
            );
          })}
        </ul>
      )}</Query>
      <p className="border-t border-line px-4 py-2 text-xs text-muted">Counts: in snapshot · <span className="text-warning">changed since</span> · <span className="text-negative">deleted since</span></p>
    </Card>
  );
}

function RecordsPane({ snapshot, type }: { snapshot: string; type: string }) {
  const [status, setStatus] = useState<'all' | Status>('all');
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [picked, setPicked] = useState<Record<string, boolean>>({});
  const [open, setOpen] = useState<string | null>(null);
  const list = useWsQuery<RecordsPage>(['backup-records', snapshot, type, status, q, page], `backups/snapshots/${snapshot}/records`, { query: { type, status, q, page } });
  const many = useCommand<{ snapshot_id: string; type: string; ids: string[]; overwrite: boolean }, { restored: number; rolled_back: number; skipped: number }>('backups/restore/many');
  const rows = list.data?.records ?? [];
  const ids = Object.keys(picked).filter((k) => picked[k]);
  const selectedRows = rows.filter((r) => picked[r.id]);
  const run = (overwrite: boolean) => many.mutate({ snapshot_id: snapshot, type, ids, overwrite }, { onSuccess: () => setPicked({}) });
  return (
    <Card title={list.data?.label ?? humanize(type)} subtitle={`As of ${when(snapshot)} · ${list.data?.total ?? '…'} records`} pad={false}>
      <div className="flex flex-wrap items-center gap-3 border-b border-line px-4 py-3">
        <Segmented label="Status" value={status} onChange={(v) => { setStatus(v); setPage(1); }}
          options={[['all', 'All'], ['changed', 'Changed'], ['deleted', 'Deleted'], ['archived', 'Archived'], ['same', 'Unchanged']]} />
        <input className="min-w-40 flex-1" placeholder="Search by name" value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} aria-label="Search records" />
      </div>
      {ids.length > 0 && (
        <div className="flex flex-wrap items-center gap-2 border-b border-line bg-sunken/40 px-4 py-2 text-sm">
          <span>{ids.length} selected</span>
          <button className="btn-primary btn-sm" disabled={many.isPending || !selectedRows.some((r) => r.status === 'deleted')} onClick={() => run(false)}>Restore deleted</button>
          <button className="btn-secondary btn-sm" disabled={many.isPending || !selectedRows.some((r) => r.status !== 'deleted')} onClick={() => run(true)}>Roll back to this snapshot</button>
          <button className="btn-ghost btn-sm" onClick={() => setPicked({})}>Clear</button>
        </div>
      )}
      {many.isSuccess && <div className="px-4 pt-3"><Notice tone="success">Restored {many.data?.restored ?? 0}, rolled back {many.data?.rolled_back ?? 0}{many.data?.skipped ? `, skipped ${many.data.skipped} you can't change` : ''}.</Notice></div>}
      <div className="px-4"><FormError error={many.error} /></div>
      <Query q={list}>{(d) => d.records.length === 0 ? <p className="px-4 py-6 text-sm text-muted">Nothing matches.</p> : (
        <div className="table-wrap max-h-[60vh] overflow-y-auto">
          <table className="data-table">
            <caption className="sr-only">Records in the snapshot</caption>
            <thead><tr><th className="w-8"><span className="sr-only">Select</span></th><th>Record</th><th>Status</th><th>In snapshot</th><th>Now</th><th /></tr></thead>
            <tbody>{d.records.map((r) => (
              <tr key={r.id} className="hover:bg-sunken/40">
                <td><input type="checkbox" aria-label={`Select ${r.title}`} checked={!!picked[r.id]} disabled={r.status === 'same'} onChange={(e) => setPicked((p) => ({ ...p, [r.id]: e.target.checked }))} /></td>
                <td><button type="button" className="link text-left" onClick={() => setOpen(r.id)}>{r.title}</button>
                  {r.current_title && r.current_title !== r.title && <span className="block text-xs text-muted">now “{r.current_title}”</span>}</td>
                <td><Pill s={r.status} /></td>
                <td className="text-xs text-muted">{relative(r.snapshot_updated_at)}</td>
                <td className="text-xs text-muted">{r.status === 'deleted' ? '—' : relative(r.current_updated_at)}</td>
                <td><button type="button" className="btn-ghost btn-sm" onClick={() => setOpen(r.id)}>Compare</button></td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      )}</Query>
      {(list.data?.total ?? 0) > 50 && (
        <div className="flex items-center justify-end gap-2 border-t border-line px-4 py-2 text-sm">
          <button className="btn-ghost btn-sm" disabled={page === 1} onClick={() => setPage(page - 1)}>Previous</button>
          <span>Page {page} of {Math.ceil((list.data?.total ?? 0) / 50)}</span>
          <button className="btn-ghost btn-sm" disabled={page * 50 >= (list.data?.total ?? 0)} onClick={() => setPage(page + 1)}>Next</button>
        </div>
      )}
      {open && <CompareDialog snapshot={snapshot} type={type} id={open} onClose={() => setOpen(null)} />}
    </Card>
  );
}

function CompareDialog({ snapshot, type, id, onClose }: { snapshot: string; type: string; id: string; onClose: () => void }) {
  const preview = useCommand<{ snapshot_id: string; type: string; id: string; include_children: boolean }, RestorePreview>('backups/restore/preview');
  const restore = useCommand<{ snapshot_id: string; type: string; id: string; include_children: boolean }, { children: number; vault_files?: number }>('backups/restore');
  const [children, setChildren] = useState(true);
  const [onlyDiff, setOnlyDiff] = useState(true);
  useEffect(() => { preview.mutate({ snapshot_id: snapshot, type, id, include_children: true }); }, [snapshot, type, id]); // eslint-disable-line react-hooks/exhaustive-deps
  const p = preview.data;
  const skip = ['id', 'type', 'scope_id', 'edit_version', 'created_at', 'updated_at'];
  const fields = p ? Object.keys(p.snapshot).filter((k) => !k.startsWith('_') && !skip.includes(k)) : [];
  const shown = p && onlyDiff && p.changed_fields ? fields.filter((k) => p.changed_fields!.includes(k)) : fields;
  const missingChildren = p ? Object.values(p.children).reduce((a, c) => a + c.missing_now, 0) : 0;
  return (
    <Dialog open onClose={onClose} title={p ? `${p.title ?? 'Record'} · ${when(snapshot)}` : 'Loading…'} wide>
      <FormError error={preview.error ?? restore.error} />
      {p && (
        <div className="space-y-4">
          <p className="text-sm">
            Now: {p.state === 'deleted' ? <span className="font-semibold text-negative">deleted</span> : humanize(p.state)}
            {p.changed_fields && <> · {p.changed_fields.length ? `${p.changed_fields.length} field${p.changed_fields.length === 1 ? '' : 's'} differ from the snapshot` : 'identical to the snapshot'}</>}
          </p>
          {p.state !== 'deleted' && <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={onlyDiff} onChange={(e) => setOnlyDiff(e.target.checked)} />Only show differences</label>}
          <div className="table-wrap max-h-[50vh] overflow-y-auto">
            <table className="data-table text-sm">
              <caption className="sr-only">Snapshot compared with the current record</caption>
              <thead><tr><th>Field</th><th>In snapshot ({when(snapshot)})</th><th>Now</th></tr></thead>
              <tbody>{shown.map((k) => {
                const diff = p.changed_fields?.includes(k) || p.state === 'deleted';
                return (
                  <tr key={k} className={diff ? 'bg-gold-tint/40' : ''}>
                    <th scope="row" className="font-normal">{humanize(k)}</th>
                    <td className={diff ? 'font-medium' : ''}>{show(p.snapshot[k])}</td>
                    <td className="text-muted">{p.current ? show(p.current[k]) : '—'}</td>
                  </tr>
                );
              })}</tbody>
            </table>
          </div>
          {Object.entries(p.children).length > 0 && (
            <div className="text-sm">
              {Object.entries(p.children).map(([t, c]) => <p key={t} className="text-xs text-muted">{humanize(t)}: {c.in_snapshot} in the snapshot, {c.missing_now} deleted since.</p>)}
              {missingChildren > 0 && <label className="mt-1 flex items-center gap-2"><input type="checkbox" checked={children} onChange={(e) => setChildren(e.target.checked)} />Also bring back the {missingChildren} deleted child record{missingChildren === 1 ? '' : 's'}</label>}
            </div>
          )}
          {restore.isSuccess ? <Notice tone="success">Restored{restore.data?.children ? ` with ${restore.data.children} child record${restore.data.children === 1 ? '' : 's'}` : ''}{restore.data?.vault_files ? ` and ${restore.data.vault_files} file${restore.data.vault_files === 1 ? '' : 's'}` : ''}.</Notice> : (
            <div className="flex flex-wrap justify-end gap-2">
              <button className="btn-ghost" onClick={onClose}>Cancel</button>
              <button className="btn-primary" disabled={restore.isPending || (p.changed_fields?.length === 0 && !(children && missingChildren))}
                onClick={() => restore.mutate({ snapshot_id: snapshot, type, id, include_children: children })}>
                {p.state === 'deleted' ? 'Restore this record' : 'Restore this version'}
              </button>
            </div>
          )}
          <p className="text-xs text-muted">Restoring writes the snapshot version back as a new edit (audited). Asks for your authenticator code if it hasn't been confirmed recently.</p>
        </div>
      )}
    </Dialog>
  );
}

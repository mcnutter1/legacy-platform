import { Fragment, useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { providerName, SourceIcon } from '../components/sources';
import { Card, Dialog, Empty, FormError, Notice, PageHeader, Query, StatusBadge } from '../components/ui';
import { date, humanize, relative } from '../lib/format';

interface Run { id: string; type: string; subject_id: string | null; status: string; attempts: number; trigger: 'scheduled' | 'manual'; dry_run: boolean; created_at: string | null;
  started_at: string | null; finished_at: string | null; duration_s: number | null; error: string | null; changes: Record<string, number | string> | null; subject?: string | null }
interface Scheduled { id: string; label: string; interval_hours: number; at: string | null; paused: boolean; scheduled: boolean; next_run_at: string | null; last_success_at: string | null;
  last_error: string | null; edit_version: number; can_edit: boolean; can_run: boolean; blocked_reason: string | null; runs: Run[] }
interface Source extends Scheduled { provider: string; status: string; approved: boolean; authorized: boolean; last_attempt_at: string | null }
interface TaxPortal extends Scheduled { status: string | null }
interface OnDemand { kind: string; label: string; subject_id: string; subject: string; county: string | null; can_run: boolean; blocked_reason: string | null; runs: Run[] }
interface SystemTask { task: string; label: string; cadence: string; description: string; last_started_at: string | null; last_finished_at: string | null; last_status: string | null;
  last_duration_ms: number | null; failures: number }
interface Data { now: string; sources: Source[]; tax_portals: TaxPortal[]; on_demand: OnDemand[]; system: SystemTask[]; queue: { queued: number; running: number }; history: Run[] }
interface RunDetail extends Run { params: Record<string, unknown>; result: unknown; metrics: Record<string, unknown> | null; max_attempts: number; available_at: string | null; initiated_by_you: boolean }

const ACTIVE = ['queued', 'leased', 'retryable'];
const INTERVALS = [1, 3, 6, 12, 24, 48, 168, 336, 720];
const TYPE_LABEL: Record<string, string> = { 'integration.sync': 'Data-source sync', 'property.county_records': 'County records', 'property.tax_portal': 'Tax portal refresh' };

const hoursLabel = (h: number) => (h < 24 || h % 24 !== 0 ? `${h} h` : h === 24 ? 'day' : h === 168 ? 'week' : `${h / 24} days`);

function cadence(s: Scheduled): string {
  const every = s.interval_hours === 24 ? 'Daily' : s.interval_hours === 168 ? 'Weekly' : `Every ${hoursLabel(s.interval_hours)}`;
  if (!s.at) return every;
  return s.interval_hours >= 24 ? `${every} at ${s.at} ET` : `${every} from ${s.at} ET`;
}

/** "3 balances · 2 holdings" from a run's reported counts. */
function changeText(c: Record<string, number | string> | null | undefined): string {
  if (!c) return '';
  return Object.entries(c).map(([k, v]) => `${v} ${humanize(k).toLowerCase()}`).join(' · ');
}

function when(iso: string | null, future = false): string {
  if (!iso) return '—';
  const t = new Date(iso).getTime();
  if (future && t <= Date.now()) return 'due now';
  if (future) {
    const mins = Math.round((t - Date.now()) / 60000);
    const at = new Date(iso).toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' });
    return `${at} (in ${mins < 60 ? `${mins} min` : mins < 2880 ? `${Math.round(mins / 60)} h` : `${Math.round(mins / 1440)} d`})`;
  }
  return relative(iso);
}

export default function Schedules() {
  const [openRun, setOpenRun] = useState<string | null>(null);
  const q = useWsQuery<Data>(['schedules'], 'schedules', {
    refetchInterval: (query) => {
      const d = query.state.data as Data | undefined;
      return d && (d.queue.queued + d.queue.running > 0) ? 4000 : 30000;
    },
  });
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Operations" title="Schedules"
        description="Every automated puller in one place: scheduled data-source syncs and tax-portal refreshes, on-demand public-record pulls and the system tasks that run them. Edit each schedule, run anything now and check what each run changed." />
      {openRun && <RunPanel key={openRun} id={openRun} onClose={() => setOpenRun(null)} />}
      <Query q={q}>
        {(d) => (
          <>
            {d.queue.queued + d.queue.running > 0 && <Notice>{d.queue.running} running · {d.queue.queued} waiting in this workspace's job queue. This page refreshes automatically.</Notice>}
            <SourcesCard d={d} onOpen={setOpenRun} />
            <TaxPortalsCard items={d.tax_portals} onOpen={setOpenRun} />
            <OnDemandCard items={d.on_demand} onOpen={setOpenRun} />
            <SystemCard tasks={d.system} />
            <HistoryCard runs={d.history} onOpen={setOpenRun} />
          </>
        )}
      </Query>
    </div>
  );
}

function useRun() {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const [busy, setBusy] = useState<string | null>(null);
  const [err, setErr] = useState<unknown>(null);
  const run = async (key: string, path: string, onJob: (id: string) => void) => {
    setBusy(key); setErr(null);
    try {
      const r = await api<{ data: { job: { id: string } } }>(ws(wsId, path), { body: {} });
      onJob(r.data.job.id);
      await qc.invalidateQueries({ queryKey: [wsId, 'schedules'] });
    } catch (e) { setErr(e); } finally { setBusy(null); }
  };
  return { busy, err, run };
}

function RunBadge({ r, onOpen }: { r: Run | undefined; onOpen: (id: string) => void }) {
  if (!r) return <span className="text-xs text-muted">Never run</span>;
  return (
    <button type="button" className="link text-left text-xs" onClick={() => onOpen(r.id)}>
      <StatusBadge status={r.status} label={humanize(r.status)} /> {r.dry_run ? 'preview' : r.trigger} {when(r.created_at)}{r.duration_s != null ? ` · ${r.duration_s}s` : ''}
      <span className="sr-only"> — show output</span>
    </button>
  );
}

function SourcesCard({ d, onOpen }: { d: Data; onOpen: (id: string) => void }) {
  const { path } = useWorkspace();
  return (
    <Card title="Data sources" subtitle="Synced automatically on their schedule; the scheduler checks every 5 minutes." pad={false}
      actions={<Link className="btn-secondary btn-sm" to={path('integrations')}>Manage connections</Link>}>
      {d.sources.length === 0 ? <div className="card-pad"><Empty title="No connections">Add Monarch, Snowball, the PMS or McNutt Finance on the Integrations page.</Empty></div> : (
        <ScheduleTable caption="Scheduled data-source syncs" items={d.sources} onOpen={onOpen} runPath={(s) => `integrations/${s.id}/sync`}
          name={(s) => <span className="flex items-center gap-2"><SourceIcon provider={s.provider} size={20} /><span>{s.label}<span className="block text-xs text-muted">{providerName(s.provider)} · {humanize(s.status)}</span></span></span>}
          save={(s, v) => ({ path: `integrations/${s.id}`, body: { sync_interval_hours: v.interval_hours, sync_at: v.at, schedule_paused: v.paused } })} />
      )}
    </Card>
  );
}

function TaxPortalsCard({ items, onOpen }: { items: TaxPortal[]; onOpen: (id: string) => void }) {
  const { path } = useWorkspace();
  if (items.length === 0) return null;
  return (
    <Card title="Property tax portals" subtitle="Bills, balances and payments from each property's municipal tax portal. The portal link is set on the property." pad={false}>
      <ScheduleTable caption="Scheduled property tax portal refreshes" items={items} onOpen={onOpen} runPath={(p) => `schedules/tax-portals/${p.id}/run`}
        name={(p) => <span>{p.label}<span className="block text-xs text-muted"><Link className="link" to={path(`real-estate/${p.id}?tab=taxes`)}>Portal link &amp; details</Link></span></span>}
        save={(p, v) => ({ path: `schedules/tax-portals/${p.id}`, body: { interval_hours: v.interval_hours, at: v.at, paused: v.paused } })} />
    </Card>
  );
}

interface ScheduleValues { interval_hours: number; at: string | null; paused: boolean }

function ScheduleTable<T extends Scheduled>({ caption, items, name, runPath, save, onOpen }: {
  caption: string; items: T[]; name: (s: T) => ReactNode; runPath: (s: T) => string;
  save: (s: T, v: ScheduleValues) => { path: string; body: Record<string, unknown> }; onOpen: (id: string) => void;
}) {
  const { busy, err, run } = useRun();
  const [editing, setEditing] = useState<T | null>(null);
  const [expanded, setExpanded] = useState<string | null>(null);
  return (
    <>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">{caption}</caption>
          <thead><tr><th>Source</th><th>Schedule</th><th>Last status</th><th>Next run</th><th><span className="sr-only">Actions</span></th></tr></thead>
          <tbody>{items.map((s) => {
            const running = s.runs.some((r) => ACTIVE.includes(r.status));
            const last = s.runs.find((r) => !ACTIVE.includes(r.status));
            const open = expanded === s.id;
            return (
              <Fragment key={s.id}>
                <tr>
                  <td>{name(s)}{s.last_error && <span className="mt-1 block max-w-md text-xs text-negative">{s.last_error}</span>}</td>
                  <td className="text-xs">{s.paused ? <span className="text-warning">Paused</span> : cadence(s)}</td>
                  <td className="text-xs">
                    <LastStatus r={last} onOpen={onOpen} />
                    {s.last_success_at && last?.status !== 'succeeded' ? <span className="block text-muted">Last success {relative(s.last_success_at)}</span> : null}
                    {s.runs.length > 0 && <button type="button" className="link mt-1 block" aria-expanded={open} onClick={() => setExpanded(open ? null : s.id)}>{open ? 'Hide runs' : `Last ${s.runs.length} runs`}</button>}
                  </td>
                  <td className="text-xs">{running ? 'Running…' : s.scheduled ? when(s.next_run_at, true) : <span className="text-warning">{s.paused ? 'Paused' : s.blocked_reason ?? 'Not scheduled'}</span>}</td>
                  <td className="text-right">
                    <span className="inline-flex gap-2">
                      <button className="btn-secondary btn-sm" disabled={!s.can_edit} onClick={() => setEditing(s)}>Edit<span className="sr-only"> schedule for {s.label}</span></button>
                      <button className="btn-primary btn-sm" disabled={!s.can_run || running || busy !== null} onClick={() => void run(s.id, runPath(s), onOpen)}>
                        {running ? 'Running…' : busy === s.id ? 'Starting…' : 'Run now'}</button>
                    </span>
                  </td>
                </tr>
                {open && (
                  <tr><td colSpan={5} className="bg-sunken">
                    <table className="w-full text-xs">
                      <caption className="sr-only">Recent runs for {s.label}</caption>
                      <thead><tr><th className="text-left">When</th><th className="text-left">Trigger</th><th className="text-left">Status</th><th className="text-left">Changes</th><th className="text-right">Duration</th></tr></thead>
                      <tbody>{s.runs.map((r) => (
                        <tr key={r.id}>
                          <td><button type="button" className="link" onClick={() => onOpen(r.id)} title={r.created_at ? date(r.created_at) : ''}>{when(r.created_at)}</button></td>
                          <td>{r.dry_run ? 'preview' : r.trigger}</td>
                          <td><StatusBadge status={r.status} label={humanize(r.status)} /></td>
                          <td className="whitespace-normal">{r.error ? <span className="text-negative">{r.error}</span> : changeText(r.changes) || (r.status === 'succeeded' ? 'No changes' : '—')}</td>
                          <td className="num text-right">{r.duration_s != null ? `${r.duration_s}s` : '—'}</td>
                        </tr>
                      ))}</tbody>
                    </table>
                  </td></tr>
                )}
              </Fragment>
            );
          })}</tbody>
        </table>
      </div>
      <div className="card-pad pt-0"><FormError error={err} /></div>
      {editing && <EditSchedule s={editing} save={(v) => save(editing, v)} onClose={() => setEditing(null)} />}
    </>
  );
}

function LastStatus({ r, onOpen }: { r: Run | undefined; onOpen: (id: string) => void }) {
  if (!r) return <span className="text-muted">Never run</span>;
  const changes = changeText(r.changes);
  return (
    <button type="button" className="link text-left" onClick={() => onOpen(r.id)}>
      <StatusBadge status={r.status} label={humanize(r.status)} /> {r.dry_run ? 'preview' : r.trigger} {when(r.finished_at ?? r.created_at)}
      <span className="block whitespace-normal text-muted">{r.status === 'succeeded' ? changes || 'No changes' : r.error ? r.error.slice(0, 120) : ''}</span>
      <span className="sr-only"> — show output</span>
    </button>
  );
}

function EditSchedule({ s, save, onClose }: { s: Scheduled; save: (v: ScheduleValues) => { path: string; body: Record<string, unknown> }; onClose: () => void }) {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const [hours, setHours] = useState(s.interval_hours);
  const [at, setAt] = useState(s.at ?? '');
  const [paused, setPaused] = useState(s.paused);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<unknown>(null);
  const submit = async () => {
    setBusy(true); setErr(null);
    try {
      const { path, body } = save({ interval_hours: hours, at: at || null, paused });
      await api(ws(wsId, path), { method: 'PATCH', body, ifMatch: s.edit_version });
      await qc.invalidateQueries({ queryKey: [wsId, 'schedules'] });
      onClose();
    } catch (e) { setErr(e); } finally { setBusy(false); }
  };
  return (
    <Dialog open onClose={onClose} title={`Schedule: ${s.label}`}>
      <form className="space-y-4 text-sm" onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <label className="field"><span>Run every</span>
          <select value={hours} onChange={(e) => setHours(Number(e.target.value))}>
            {[...new Set([...INTERVALS, s.interval_hours])].sort((a, b) => a - b).map((h) => <option key={h} value={h}>{hoursLabel(h)}</option>)}
          </select></label>
        <label className="field"><span>Fire time (Eastern)</span>
          <input type="time" value={at} step={300} onChange={(e) => setAt(e.target.value)} />
          <span className="text-xs text-muted">{hours >= 24 ? 'Runs at this time of day.' : 'First run of the day; later runs follow every interval after it.'} Leave blank to run on the interval from the last run.</span></label>
        <label className="flex items-center gap-2"><input type="checkbox" checked={paused} onChange={(e) => setPaused(e.target.checked)} /> Pause scheduled runs (Run now still works)</label>
        <FormError error={err} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
          <button className="btn-primary" disabled={busy}>{busy ? 'Saving…' : 'Save schedule'}</button></div>
      </form>
    </Dialog>
  );
}

function OnDemandCard({ items, onOpen }: { items: OnDemand[]; onOpen: (id: string) => void }) {
  const { busy, err, run } = useRun();
  if (items.length === 0) return null;
  return (
    <Card title="Public-record pullers" subtitle="Run on demand, one property at a time, to respect county servers." pad={false}>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">On-demand public-record pullers</caption>
          <thead><tr><th>Puller</th><th>Property</th><th>Last run</th><th><span className="sr-only">Actions</span></th></tr></thead>
          <tbody>{items.map((i) => {
            const running = i.runs.some((r) => ACTIVE.includes(r.status));
            return (
              <tr key={`${i.kind}-${i.subject_id}`}>
                <td>{i.label}{i.county ? <span className="block text-xs text-muted">{i.county} County</span> : null}</td>
                <td>{i.subject}</td>
                <td><RunBadge r={i.runs[0]} onOpen={onOpen} /></td>
                <td className="text-right">
                  {i.can_run ? <button className="btn-secondary btn-sm" disabled={running || busy !== null} onClick={() => void run(i.subject_id, `properties/${i.subject_id}/county-records`, onOpen)}>
                    {running ? 'Running…' : 'Run now'}</button> : <span className="text-xs text-muted">{i.blocked_reason}</span>}
                </td>
              </tr>
            );
          })}</tbody>
        </table>
      </div>
      <div className="card-pad pt-0"><FormError error={err} /></div>
    </Card>
  );
}

function SystemCard({ tasks }: { tasks: SystemTask[] }) {
  return (
    <Card title="System tasks" subtitle="Run by cron on the server. Shown so you can confirm the machinery is alive." pad={false}>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">System scheduled tasks</caption>
          <thead><tr><th>Task</th><th>Cadence</th><th>Last run</th><th>Result</th></tr></thead>
          <tbody>{tasks.map((t) => (
            <tr key={t.task}>
              <td>{t.label}<span className="block text-xs text-muted">{t.description}</span></td>
              <td className="text-xs">{t.cadence}</td>
              <td className="text-xs">{t.last_started_at ? <span title={date(t.last_started_at)}>{relative(t.last_started_at)}</span> : 'Not yet recorded'}</td>
              <td className="text-xs">{t.last_status ? <><StatusBadge status={t.last_status} label={humanize(t.last_status)} />{t.last_duration_ms != null ? ` ${(t.last_duration_ms / 1000).toFixed(1)}s` : ''}
                {t.failures > 1 ? <span className="block text-negative">{t.failures} failures in a row</span> : null}</> : t.last_started_at ? 'Running' : '—'}</td>
            </tr>
          ))}</tbody>
        </table>
      </div>
    </Card>
  );
}

function HistoryCard({ runs, onOpen }: { runs: Run[]; onOpen: (id: string) => void }) {
  return (
    <Card title="Run history" subtitle="Most recent 50 runs you can see. Select one for its full output." pad={false}>
      {runs.length === 0 ? <div className="card-pad"><Empty title="No runs yet" /></div> : (
        <div className="table-wrap">
          <table className="data-table">
            <caption className="sr-only">Run history</caption>
            <thead><tr><th>When</th><th>What</th><th>Trigger</th><th>Status</th><th className="text-right">Duration</th><th><span className="sr-only">Output</span></th></tr></thead>
            <tbody>{runs.map((r) => (
              <tr key={r.id}>
                <td className="text-xs"><span title={r.created_at ? date(r.created_at) : ''}>{when(r.created_at)}</span></td>
                <td>{TYPE_LABEL[r.type] ?? r.type}{r.dry_run ? ' (preview)' : ''}<span className="block text-xs text-muted">{r.subject ?? '—'}</span></td>
                <td className="text-xs">{humanize(r.trigger)}</td>
                <td><StatusBadge status={r.status} label={humanize(r.status)} />{r.attempts > 1 ? <span className="block text-xs text-muted">{r.attempts} attempts</span> : null}
                  {r.error && <span className="block max-w-sm truncate text-xs text-negative" title={r.error}>{r.error}</span>}
                  {r.changes && <span className="block max-w-sm text-xs text-muted">{changeText(r.changes) || 'No changes'}</span>}</td>
                <td className="num text-right">{r.duration_s != null ? `${r.duration_s}s` : '—'}</td>
                <td className="text-right"><button className="btn-secondary btn-sm" onClick={() => onOpen(r.id)}>Output</button></td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      )}
    </Card>
  );
}

function RunPanel({ id, onClose }: { id: string; onClose: () => void }) {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const q = useWsQuery<RunDetail>(['schedule-run', id], `schedules/runs/${id}`, {
    refetchInterval: (query) => {
      const d = query.state.data as RunDetail | undefined;
      if (d && !ACTIVE.includes(d.status)) { void qc.invalidateQueries({ queryKey: [wsId, 'schedules'] }); return false; }
      return 2000;
    },
  });
  return (
    <Card title="Run output" subtitle={id} actions={<button className="btn-secondary btn-sm" onClick={onClose}>Close</button>}>
      <Query q={q}>
        {(r) => (
          <div className="space-y-4" aria-live="polite">
            <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
              <div><dt className="eyebrow">What</dt><dd>{TYPE_LABEL[r.type] ?? r.type}{r.dry_run ? ' (preview)' : ''}</dd></div>
              <div><dt className="eyebrow">Status</dt><dd><StatusBadge status={r.status} label={humanize(r.status)} />{ACTIVE.includes(r.status) ? ' …' : ''}</dd></div>
              <div><dt className="eyebrow">Trigger</dt><dd>{humanize(r.trigger)}{r.initiated_by_you ? ' (you)' : ''}</dd></div>
              <div><dt className="eyebrow">Attempts</dt><dd>{r.attempts} of {r.max_attempts}</dd></div>
              <div><dt className="eyebrow">Queued</dt><dd>{r.created_at ? date(r.created_at) : '—'} {r.created_at ? new Date(r.created_at).toLocaleTimeString() : ''}</dd></div>
              <div><dt className="eyebrow">Started</dt><dd>{r.started_at ? new Date(r.started_at).toLocaleTimeString() : 'waiting for a worker'}</dd></div>
              <div><dt className="eyebrow">Finished</dt><dd>{r.finished_at ? new Date(r.finished_at).toLocaleTimeString() : '—'}</dd></div>
              <div><dt className="eyebrow">Duration</dt><dd>{r.duration_s != null ? `${r.duration_s}s` : '—'}</dd></div>
            </dl>
            {r.error && <Notice tone="danger">{r.error}</Notice>}
            {r.status === 'succeeded' && <p className="text-sm"><span className="font-semibold">Changes:</span> {changeText(r.changes) || 'No changes reported'}</p>}
            {r.status === 'retryable' && r.available_at && <Notice tone="warning">Will retry {when(r.available_at, true)}.</Notice>}
            <Output title="Result" value={r.result} />
            <Output title="Metrics" value={r.metrics} />
            <Output title="Parameters" value={r.params} />
          </div>
        )}
      </Query>
    </Card>
  );
}

function Output({ title, value }: { title: string; value: unknown }) {
  if (value == null || (typeof value === 'object' && Object.keys(value as object).length === 0)) return null;
  return (
    <section>
      <h3 className="mb-1 text-sm font-semibold">{title}</h3>
      <pre className="max-h-96 overflow-auto rounded-lg bg-sunken p-3 text-xs leading-relaxed" tabIndex={0}>{JSON.stringify(value, null, 2)}</pre>
    </section>
  );
}

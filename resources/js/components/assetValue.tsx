import { useState, type FormEvent } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { JobStatus } from './security';
import { Segmented, TrendChart } from './trendChart';
import { Card, Dialog, FormError, Notice, Query } from './ui';
import { date, humanize, money } from '../lib/format';

interface ValuePoint { id: string; as_of: string; value: string; low: string | null; high: string | null; purpose: string; method: string; status: string; source: string | null; confidence: number | null }
export interface AssetValue {
  asset_id: string; kind: string; supported: boolean; value: string | null; basis: string; as_of: string; low: string | null; high: string | null;
  confidence: number | null; rationale: string | null; source: string | null; cost: string | null; acquired_on: string | null;
  baseline: { value: string; rate: number; years: number } | null;
  rate: { rate: number; source: 'owner' | 'ai' | 'default'; note: string | null };
  projection: { year: number; value: number }[]; history: ValuePoint[]; proposed: ValuePoint | null;
  ai: { enabled: boolean; last_run: string | null; error: string | null; refresh_days: number; pending: boolean };
  note: string;
}

const BASIS: Record<string, string> = {
  ai_estimate: 'AI estimate', appraisal: 'Appraisal', owner_override: 'Your value', comps: 'Comparable sales', licensed_feed: 'Market data', statement: 'Statement',
  baseline: 'Estimated from cost and age', cost: 'Cost (no valuation yet)', missing: 'No value yet',
};
const RATE_SOURCE = { owner: 'set by you', ai: 'from the AI estimate', default: 'typical for this kind' };
const pct = (r: number) => `${r >= 0 ? '+' : '−'}${Math.abs(r * 100).toFixed(1)}%`;
const HORIZON: [string, string][] = [['5', '5 years'], ['10', '10 years'], ['20', '20 years']];

/** Asset detail: what it's worth today, why, and where its value is heading (planning estimate). */
export function AssetValuePanel({ id }: { id: string }) {
  const q = useWsQuery<AssetValue>(['asset-value', id], `assets/${id}/value`);
  const { id: ws } = useWorkspace();
  const qc = useQueryClient();
  const revalue = useCommand<Record<string, never>, { job: { id: string } | null }>(`assets/${id}/revalue`);
  const accept = useCommand<{ valuation: string }>((b) => `assets/${id}/valuations/${b.valuation}/accept`);
  const [job, setJob] = useState<string | null>(null);
  const [editRate, setEditRate] = useState(false);
  const [ahead, setAhead] = useState('10');
  return (
    <Query q={q}>
      {(v) => {
        if (!v.supported) return null;
        const years = Number(ahead);
        const proj = v.projection.slice(0, years + 1);
        const end = proj[proj.length - 1];
        const hist = v.history.filter((h) => h.status === 'accepted' && h.purpose === 'market');
        const times = hist.map((h) => new Date(h.as_of).getTime());
        const now = Date.now();
        if (v.value && (!times.length || now - times[times.length - 1]! > 7 * 86400000)) { times.push(now); hist.push({ ...hist[hist.length - 1]!, value: v.value, as_of: new Date().toISOString().slice(0, 10) }); }
        return (
          <Card title="Value" subtitle={`${BASIS[v.basis] ?? humanize(v.basis)}${['baseline', 'cost', 'missing'].includes(v.basis) ? '' : ` · ${date(v.as_of)}`}`}
            actions={<>
              {v.ai.enabled && <button className="btn-secondary btn-sm" disabled={revalue.isPending || v.ai.pending || !!job}
                onClick={() => revalue.mutate({}, { onSuccess: (r) => setJob(r.job?.id ?? null) })}>{v.ai.pending || job ? 'Estimating…' : 'Re-value'}</button>}
              <button className="btn-ghost btn-sm" onClick={() => setEditRate(true)}>Change rate</button>
            </>}>
            <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
              <div className="space-y-3">
                <div>
                  <p className="text-3xl font-semibold num">{v.value ? money(v.value) : '—'}</p>
                  {v.low && v.high && <p className="text-sm text-muted">Likely range {money(v.low, { compact: true })} – {money(v.high, { compact: true })}{v.confidence != null ? ` · ${Math.round(v.confidence * 100)}% confidence` : ''}</p>}
                  {v.cost && v.value && <p className="text-sm text-muted">Paid {money(v.cost)}{v.acquired_on ? ` in ${v.acquired_on.slice(0, 4)}` : ''} · <span className={Number(v.value) >= Number(v.cost) ? 'text-positive' : 'text-negative'}>{Number(v.value) >= Number(v.cost) ? '+' : '−'}{money(Math.abs(Number(v.value) - Number(v.cost)), { compact: true })}</span></p>}
                </div>
                <div className="rounded-lg border border-line p-3 text-sm">
                  <p><span className={`font-semibold num ${v.rate.rate >= 0 ? 'text-positive' : 'text-negative'}`}>{pct(v.rate.rate)}</span> a year <span className="text-muted">· {RATE_SOURCE[v.rate.source]}</span></p>
                  {v.rate.note && <p className="mt-1 text-xs text-muted">{v.rate.note}</p>}
                  {end && <p className="mt-1 text-xs text-ink-soft">About {money(end.value, { compact: true })} in {end.year}</p>}
                </div>
                {v.rationale && <p className="text-sm text-ink-soft"><span className="font-medium text-ink">Why: </span>{v.rationale}</p>}
                {v.proposed && (
                  <Notice tone="info">An AI estimate of {money(v.proposed.value)} ({date(v.proposed.as_of)}) was kept aside because a recent appraisal or your own value is on file.
                    <button className="btn-ghost btn-sm ml-2" disabled={accept.isPending} onClick={() => accept.mutate({ valuation: v.proposed!.id })}>Use it</button></Notice>
                )}
                {job && <JobStatus jobId={job} label="Estimating value" onDone={() => { setJob(null); void qc.invalidateQueries({ queryKey: [ws, 'asset-value', id] }); }} />}
                {v.ai.error && <p className="text-xs text-warning">{v.ai.error}</p>}
                <p className="text-xs text-muted">
                  {v.ai.enabled ? `AI estimates refresh every ${v.ai.refresh_days} days${v.ai.last_run ? `; last ${date(v.ai.last_run)}` : ''}.` : 'AI estimates are off on this server; values use your appraisals or the typical curve for this kind.'}{' '}
                  {v.note}
                </p>
              </div>
              <div>
                <div className="mb-2 flex items-center gap-2 text-xs"><span className="text-ink-soft">Projection</span><Segmented label="Projection horizon" value={ahead} onChange={setAhead} options={HORIZON} /></div>
                {v.value ? (
                  <TrendChart title="Value over time" height={220} legend={false}
                    summary={`Worth ${money(v.value)} today; about ${money(end?.value ?? 0)} by ${end?.year} at ${pct(v.rate.rate)} a year (planning estimate).`}
                    times={times} lines={[{ label: 'Value', values: hist.map((h) => Number(h.value)) }]}
                    projection={proj.length > 1 ? { label: 'Projected', points: proj.slice(1).map((p) => ({ t: Date.UTC(p.year, 11, 31), v: p.value, label: `End of ${p.year}` })) } : null} />
                ) : <p className="text-sm text-muted">Add what you paid, an appraisal{v.ai.enabled ? ', or the make and model and Re-value' : ''} to see its value over time.</p>}
              </div>
            </div>
            {editRate && <RateDialog id={id} current={v} onClose={() => setEditRate(false)} />}
          </Card>
        );
      }}
    </Query>
  );
}

function RateDialog({ id, current, onClose }: { id: string; current: AssetValue; onClose: () => void }) {
  const save = useCommand<{ rate: number | null; note?: string }>(`assets/${id}/value-rate`, 'PUT');
  const [rate, setRate] = useState(current.rate.source === 'owner' ? String(+(current.rate.rate * 100).toFixed(2)) : '');
  const [note, setNote] = useState(current.rate.source === 'owner' ? current.rate.note ?? '' : '');
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate({ rate: rate.trim() === '' ? null : Number(rate) / 100, note: note || undefined }, { onSuccess: onClose }); };
  return (
    <Dialog open title="Expected yearly change" onClose={onClose}>
      <form className="space-y-4" onSubmit={submit}>
        <p className="text-sm text-ink-soft">Used for this asset's projection, the forecast and the estate outlook. Leave blank to use {current.ai.last_run ? 'the AI estimate\'s rate' : 'the typical rate for this kind'}.</p>
        <label className="block"><span className="label">Yearly change (%)</span>
          <input className="input" type="number" step="0.1" min={-60} max={50} inputMode="decimal" value={rate} placeholder={(current.rate.source === 'owner' ? 0 : current.rate.rate * 100).toFixed(1)} onChange={(e) => setRate(e.target.value)} />
          <span className="mt-1 block text-xs text-muted">Negative for depreciation, e.g. −15 for a car; positive for appreciation.</span></label>
        <label className="block"><span className="label">Why (optional)</span><input className="input" maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} /></label>
        <FormError error={save.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save</button></div>
      </form>
    </Dialog>
  );
}

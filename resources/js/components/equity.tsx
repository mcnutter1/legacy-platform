import { useState } from 'react';
import { useCommand, useJob } from '../api/hooks';
import type { Job } from '../api/types';
import { Card, Money } from './ui';
import { JobStatus } from './security';
import { humanize, num } from '../lib/format';

interface Model { grants: { grant_id: string; company: string; type: string; state: Record<string, string>; scenarios: Record<string, string | null>[]; expiring_within_90_days: boolean }[] }

/** Value ranges for each grant at chosen share prices, with estimated tax at assumed marginal rates. */
export function EquityScenarios({ grantIds }: { grantIds?: string[] }) {
  const [prices, setPrices] = useState('20, 42.5, 80');
  const [job, setJob] = useState<string | null>(null);
  const model = useCommand<Record<string, unknown>, { job: Job }>('equity/model');
  const res = useJob(job);
  const m = res.data?.result as Model | undefined;
  const grants = (m?.grants ?? []).filter((g) => !grantIds || grantIds.includes(g.grant_id));
  return (
    <Card title="Scenario values" subtitle="What the grants are worth at different share prices, with estimated tax">
      <div className="flex flex-wrap items-end gap-3">
        <label className="field"><span>Share prices (comma-separated)</span><input value={prices} onChange={(e) => setPrices(e.target.value)} /></label>
        <button className="btn-primary" onClick={() => model.mutate({ price_scenarios: prices.split(',').map((p) => p.trim()).filter(Boolean) }, { onSuccess: (r) => setJob(r.job.id) })}>Model</button>
        <JobStatus jobId={job} label="Equity model" />
      </div>
      {grants.map((g) => (
        <div key={g.grant_id} className="mt-6">
          <h3 className="text-base">{g.company} · {g.type.toUpperCase()} {g.expiring_within_90_days && <span className="badge bg-negative/10 text-negative">Expires within 90 days</span>}</h3>
          <p className="mt-1 text-xs text-muted">{Object.entries(g.state).map(([k, v]) => `${humanize(k)} ${num(v, 0)}`).join(' · ')}</p>
          <div className="table-wrap mt-2">
            <table className="data-table">
              <thead><tr>{Object.keys(g.scenarios[0] ?? {}).filter((k) => k !== 'note').map((k) => <th key={k}>{humanize(k)}</th>)}</tr></thead>
              <tbody>{g.scenarios.map((s, i) => <tr key={i}>{Object.entries(s).filter(([k]) => k !== 'note').map(([k, v]) => <td key={k} className="text-right">{k.includes('shares') ? num(v ?? '', 2) : <Money value={v} />}</td>)}</tr>)}</tbody>
            </table>
          </div>
          {g.scenarios[0]?.note && <p className="mt-1 text-xs text-muted">{g.scenarios[0].note}</p>}
        </div>
      ))}
    </Card>
  );
}

import { Fragment, useState } from 'react';
import { useCommand, useResourceList, useWsQuery } from '../api/hooks';
import type { AnyRecord, Job } from '../api/types';
import { Card, Dialog, FormError, Notice, PageHeader, Query, StatusBadge } from '../components/ui';
import { useScopes } from '../components/resource';
import { JobStatus } from '../components/security';
import { date, humanize } from '../lib/format';

const KINDS: { id: string; label: string; desc: string; group: string }[] = [
  { id: 'net_worth', group: 'Wealth', label: 'Net worth statement', desc: 'Assets, liabilities, property equity and loans as of a date, with valuation methods.' },
  { id: 'real_estate_portfolio', group: 'Wealth', label: 'Real estate portfolio', desc: 'Value, basis, loans and LTV, taxes, insurance, valuations, improvements, expenses and home systems.' },
  { id: 'wealth_bridge', group: 'Wealth', label: 'Year-end wealth bridge', desc: 'Beginning-to-ending net worth with the residual.' },
  { id: 'insurance_review', group: 'Insurance', label: 'Insurance review', desc: 'Coverage matrix, gaps and recommendations, premiums, renewals and claims with payout worksheets.' },
  { id: 'insurer_package', group: 'Insurance', label: 'Insurer package', desc: 'For an agent or carrier: policies, coverage lines, properties, contents, valuables, vehicles and loss history.' },
  { id: 'cpa_package', group: 'Tax & work', label: 'CPA package', desc: 'Return lines, forms, payroll, equity, rentals, property expenses and taxes, donations, deductions and payments.' },
  { id: 'benefits_summary', group: 'Tax & work', label: 'Benefits summary', desc: 'Each job’s benefits with annual cost, employer-provided insurance and retirement plans.' },
  { id: 'retirement_report', group: 'Planning & estate', label: 'Retirement report', desc: 'Projection by year, Monte Carlo results and the assumptions behind them.' },
  { id: 'beneficiary_report', group: 'Planning & estate', label: 'Beneficiary report', desc: 'Designations by account and policy, and those with none.' },
  { id: 'counsel_binder', group: 'Planning & estate', label: 'Counsel binder', desc: 'Entities, estate documents, trusts, fiduciary roles, beneficiaries, title and the latest model.' },
  { id: 'emergency_binder', group: 'Household', label: 'Emergency binder', desc: 'Instructions, contacts, policies, accounts, key IDs and where originals are kept.' },
  { id: 'action_plan', group: 'Household', label: 'Action plan', desc: 'Everything due or missing across the household, by category.' },
];
const KIND_LABEL = Object.fromEntries(KINDS.map((k) => [k.id, k.label]));
const REDACTIONS = ['account_numbers', 'identity', 'addresses', 'beneficiaries', 'tax'];

interface ExportRow { id: string; report_manifest_id: string; recipient_name: string; recipient_email: string; expires_at: string; revoked_at: string | null; max_downloads: number; download_count: number; sent_at: string | null; created_at: string }

function ShareDialog({ manifest, onClose }: { manifest: AnyRecord; onClose: () => void }) {
  const [v, setV] = useState({ recipient_name: '', recipient_email: '', expires_in_days: '7', max_downloads: '3' });
  const create = useCommand<Record<string, unknown>, { grant_id: string; link: string; verification_code: string; expires_at: string }>(`reports/${manifest.id}/exports`);
  const send = useCommand<{ grant: string; link: string }>((b) => `exports/${b.grant}/send`);
  return (
    <Dialog open onClose={onClose} title={`Share "${manifest._title}"`}>
      {create.data ? (
        <div className="space-y-4 text-sm">
          <Notice tone="success">Link created. It expires {date(create.data.expires_at)}.</Notice>
          <p>Access code (share separately, e.g. by phone): <code className="text-lg">{create.data.verification_code}</code></p>
          <p className="break-all text-xs text-muted">{create.data.link}</p>
          <FormError error={send.error} />
          <div className="flex justify-end gap-2">
            <button className="btn-secondary" onClick={() => void navigator.clipboard?.writeText(create.data!.link)}>Copy link</button>
            <button className="btn-primary" disabled={send.isSuccess} onClick={() => send.mutate({ grant: create.data!.grant_id, link: create.data!.link })}>{send.isSuccess ? 'Sent' : 'Email link'}</button>
          </div>
        </div>
      ) : (
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); create.mutate({ ...v, expires_in_days: Number(v.expires_in_days), max_downloads: Number(v.max_downloads) }); }}>
          <label className="field"><span>Recipient name</span><input value={v.recipient_name} onChange={(e) => setV({ ...v, recipient_name: e.target.value })} required /></label>
          <label className="field"><span>Recipient email</span><input type="email" value={v.recipient_email} onChange={(e) => setV({ ...v, recipient_email: e.target.value })} required /></label>
          <div className="grid grid-cols-2 gap-4">
            <label className="field"><span>Expires in (days)</span><input inputMode="numeric" value={v.expires_in_days} onChange={(e) => setV({ ...v, expires_in_days: e.target.value })} /></label>
            <label className="field"><span>Max downloads</span><input inputMode="numeric" value={v.max_downloads} onChange={(e) => setV({ ...v, max_downloads: e.target.value })} /></label>
          </div>
          <FormError error={create.error} />
          <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary">Create link</button></div>
        </form>
      )}
    </Dialog>
  );
}

export default function Reports() {
  const { scopes } = useScopes('reports');
  const [kind, setKind] = useState('net_worth');
  const [scope, setScope] = useState('');
  const [asOf, setAsOf] = useState(new Date().toISOString().slice(0, 10));
  const [year, setYear] = useState(String(new Date().getFullYear() - 1));
  const [red, setRed] = useState<string[]>(['account_numbers']);
  const [unit, setUnit] = useState('');
  const [scenario, setScenario] = useState('');
  const [binder, setBinder] = useState('');
  const [person, setPerson] = useState('');
  const units = useResourceList('tax_units', { filter: { tax_year: year }, limit: 50 }, kind === 'cpa_package');
  const scenarios = useResourceList('plan_scenarios', { limit: 100 }, kind === 'retirement_report');
  const binders = useResourceList('emergency_binders', { limit: 50 }, kind === 'emergency_binder');
  const people = useResourceList('persons', { limit: 100 }, kind === 'net_worth');
  const params = { ...(kind === 'cpa_package' && unit ? { tax_unit_id: unit } : {}), ...(kind === 'retirement_report' && scenario ? { scenario_id: scenario } : {}),
    ...(kind === 'emergency_binder' && binder ? { binder_id: binder } : {}), ...(kind === 'net_worth' && person ? { person_id: person } : {}) };
  const [job, setJob] = useState<string | null>(null);
  const [share, setShare] = useState<AnyRecord | null>(null);
  const create = useCommand<Record<string, unknown>, { manifest_id: string; job: Job }>('reports');
  const dl = useCommand<{ id: string; format?: 'pdf' }, { url: string }>((b) => `reports/${b.id}/download`);
  const manifests = useResourceList('report_manifests', { limit: 50 });
  const exports = useWsQuery<ExportRow[]>(['exports'], 'exports');
  const revoke = useCommand<{ id: string }>((b) => `exports/${b.id}/revoke`);
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Family" title="Reports" description="Point-in-time packages stored in the vault: a formatted PDF report, every table as CSV and a manifest with hashes. Download the PDF on its own or the whole package. Share with advisors through expiring, code-protected links." />
      <Card title="Create a report">
        <div className="space-y-4">
          {[...new Set(KINDS.map((k) => k.group))].map((g) => (
            <Fragment key={g}>
              <p className="eyebrow">{g}</p>
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {KINDS.filter((k) => k.group === g).map((k) => (
                  <button key={k.id} type="button" onClick={() => { setKind(k.id); setRed(k.id === 'insurer_package' ? ['tax', 'beneficiaries', 'identity', 'account_numbers'] : ['account_numbers']); }}
                    className={`rounded-xl border p-3 text-left text-sm ${kind === k.id ? 'border-pine bg-pine-tint' : 'border-line hover:bg-sunken'}`} aria-pressed={kind === k.id}>
                    <span className="font-medium">{k.label}</span><span className="mt-1 block text-xs text-muted">{k.desc}</span>
                  </button>
                ))}
              </div>
            </Fragment>
          ))}
        </div>
        <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
          <label className="field"><span>Scope (where it is stored)</span><select value={scope} onChange={(e) => setScope(e.target.value)}><option value="">— Select —</option>{scopes.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
          <label className="field"><span>As of</span><input type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} /></label>
          {['cpa_package', 'wealth_bridge'].includes(kind) && <label className="field"><span>Tax year</span><input inputMode="numeric" value={year} onChange={(e) => setYear(e.target.value)} /></label>}
          {kind === 'cpa_package' && <label className="field"><span>Tax unit</span><select value={unit} onChange={(e) => setUnit(e.target.value)}><option value="">First unit for the year</option>
            {(units.data?.data ?? []).map((u) => <option key={u.id} value={u.id}>{u._title}</option>)}</select></label>}
          {kind === 'retirement_report' && <label className="field"><span>Scenario</span><select value={scenario} onChange={(e) => setScenario(e.target.value)}><option value="">Baseline</option>
            {(scenarios.data?.data ?? []).map((u) => <option key={u.id} value={u.id}>{u._title}</option>)}</select></label>}
          {kind === 'emergency_binder' && <label className="field"><span>Binder</span><select value={binder} onChange={(e) => setBinder(e.target.value)}><option value="">First binder</option>
            {(binders.data?.data ?? []).map((u) => <option key={u.id} value={u.id}>{u._title}</option>)}</select></label>}
          {kind === 'net_worth' && <label className="field"><span>Whose</span><select value={person} onChange={(e) => setPerson(e.target.value)}><option value="">The whole family</option>
            {(people.data?.data ?? []).map((u) => <option key={u.id} value={u.id}>{u._title}</option>)}</select></label>}
        </div>
        <fieldset className="mt-4"><legend className="text-sm font-medium">Redact</legend>
          <div className="mt-2 flex flex-wrap gap-4">{REDACTIONS.map((r) => <label key={r} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={red.includes(r)} onChange={(e) => setRed((x) => (e.target.checked ? [...x, r] : x.filter((y) => y !== r)))} />{humanize(r)}</label>)}</div>
        </fieldset>
        <div className="mt-4 flex items-center gap-3">
          <button className="btn-primary" disabled={!scope || create.isPending} onClick={() => create.mutate({ kind, scope_id: scope, as_of: asOf, year: Number(year), redactions: red, ...params }, { onSuccess: (r) => setJob(r.job.id) })}>Build report</button>
          <JobStatus jobId={job} label="Report" />
        </div>
        <FormError error={create.error} />
      </Card>
      <Card title="Reports" pad={false}>
        <Query q={manifests}>
          {(p) => p.data.length === 0 ? <p className="p-5 text-sm text-muted">No reports yet.</p> : (
            <table className="data-table">
              <thead><tr><th>Title</th><th>Type</th><th>As of</th><th>Status</th><th>Created</th><th /></tr></thead>
              <tbody>{p.data.map((m) => (
                <tr key={m.id}>
                  <td>{m._title}</td><td className="text-sm text-ink-soft">{KIND_LABEL[String(m.kind)] ?? humanize(String(m.kind))}</td><td className="num">{date(m.as_of as string)}</td><td><StatusBadge status={String(m.status)} /></td><td className="num">{date(m.created_at as string)}</td>
                  <td>{m.status === 'ready' && <div className="flex gap-2">
                    {m.pdf_document_id ? <button className="btn-primary btn-sm" onClick={() => dl.mutate({ id: m.id, format: 'pdf' }, { onSuccess: (r) => { window.location.href = r.url; } })}>PDF</button> : null}
                    <button className="btn-secondary btn-sm" title="PDF, CSV tables and manifest" onClick={() => dl.mutate({ id: m.id }, { onSuccess: (r) => { window.location.href = r.url; } })}>Package (.zip)</button>
                    <button className="btn-secondary btn-sm" onClick={() => setShare(m)}>Share</button>
                  </div>}</td>
                </tr>
              ))}</tbody>
            </table>
          )}
        </Query>
        <div className="px-5 pb-4"><FormError error={dl.error} /></div>
      </Card>
      <Card title="Shared links" pad={false}>
        <Query q={exports}>
          {(rows) => rows.length === 0 ? <p className="p-5 text-sm text-muted">Nothing shared.</p> : (
            <table className="data-table">
              <thead><tr><th>Recipient</th><th>Expires</th><th className="text-right">Downloads</th><th>Status</th><th /></tr></thead>
              <tbody>{rows.map((x) => (
                <tr key={x.id}>
                  <td>{x.recipient_name} <span className="text-xs text-muted">{x.recipient_email}</span></td><td className="num">{date(x.expires_at)}</td><td className="num text-right">{x.download_count} / {x.max_downloads}</td>
                  <td><StatusBadge status={x.revoked_at ? 'revoked' : new Date(x.expires_at) < new Date() ? 'expired' : 'active'} /></td>
                  <td>{!x.revoked_at && <button className="btn-danger btn-sm" onClick={() => revoke.mutate({ id: x.id })}>Revoke</button>}</td>
                </tr>
              ))}</tbody>
            </table>
          )}
        </Query>
      </Card>
      {share && <ShareDialog manifest={share} onClose={() => setShare(null)} />}
    </div>
  );
}

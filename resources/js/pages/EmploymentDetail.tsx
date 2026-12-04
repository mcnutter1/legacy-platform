import { useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { useArchiveResource, useResource, useResourceList, useSaveResource, useTabCounts, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, KeyValue, Money, Notice, PageHeader, PrintButton, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { ResourceForm, ResourceSection, useMetaFor } from '../components/resource';
import { ChartFrame, StackedBarChart, color } from '../components/charts';
import { TrendChart } from '../components/trendChart';
import { PaystubUpload, PendingPaychecks } from '../components/payroll';
import { EquityScenarios, ExitModelPanel, type ExitModel } from '../components/equity';
import { date, humanize, money, num, pct, sharePrice } from '../lib/format';
import { bonusTarget, tenure, type GrantSummary, type JobSummary } from './Employment';
import { DocumentsSection, useLinkedDocs } from '../components/documents';
import { Combobox, recordOption } from '../components/refPicker';
import { RecordMark } from '../components/media';

interface Role { id: string; title: string; level: string | null; department: string | null; effective_on: string; end_on: string | null; base_salary: string | null; bonus_target_pct: string | null; change_reason: string | null }
interface PayYear { year: number; paychecks: number; gross: string; net: string; bonus: string; equity: string }
interface W2 { id: string; tax_year: number; form: string; payer: string | null; status: string | null; corrected: boolean; edit_version: number; wages: string | null; federal_withheld: string | null;
  ss_wages: string | null; medicare_wages: string | null; state_wages: string | null; state_withheld: string | null; box12: Record<string, string>; paycheck_gross: string | null; difference: string | null }
interface Benefit { id: string; kind: string; name: string; provider: string | null; coverage_level: string | null; employee_cost: string | null; employer_cost: string | null; cost_frequency: string; amount: string | null; amount_text: string | null }
interface Policy { id: string; name: string; kind: string; carrier: string | null; status: string; face_amount: string | null; premium: string | null; premium_frequency: string; term_end: string | null; edit_version: number; ends_with_job: boolean }
interface Detail extends JobSummary {
  roles: Role[]; pay_by_year: PayYear[]; w2s: { visible: boolean; linked: W2[]; suggested: W2[] }; benefits: Benefit[]; policies: Policy[]; grants: GrantSummary[]; exit_models: ExitModel[];
  delete_impact: { items: { table: string; label: string; action: 'delete' | 'unlink'; count: number }[]; blocked: boolean };
  pay_profile: { base: number; bonus: number; equity: number; gross: number; take_home: number; pretax_401k: number; roth_401k: number; employer_match: number; frequency: string | null; basis: string[] } | null;
}

function DeleteJobDialog({ d, version, onClose }: { d: Detail; version: number; onClose: () => void }) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const archive = useArchiveResource('employments');
  const removed = d.delete_impact.items.filter((i) => i.action === 'delete');
  const unlinked = d.delete_impact.items.filter((i) => i.action === 'unlink');
  const blocked = d.delete_impact.blocked;
  const plural = (i: { label: string; count: number }) => `${i.count} ${i.count === 1 ? i.label : i.label.endsWith('y') ? `${i.label.slice(0, -1)}ies` : `${i.label}s`}`;
  return (
    <Dialog open onClose={onClose} title={`Delete ${d.employer_name}${d.title ? ` · ${d.title}` : ''}?`}>
      <div className="space-y-4 text-sm">
        <Notice>Changing roles at the same employer (a promotion, or moving to an advisor role)? Don’t delete — add it under <strong>Job history › Roles and salary changes</strong> on the original job, or set an end date if the job ended.</Notice>
        {d.delete_impact.items.length === 0 ? <p>Nothing else is attached to this job.</p> : (
          <>
            {removed.length > 0 && <div><p className="font-medium">Also deleted with the job</p><ul className="mt-1 list-disc pl-5">{removed.map((i) => <li key={i.table}>{plural(i)}</li>)}</ul></div>}
            {unlinked.length > 0 && <div><p className="font-medium">Kept, but no longer linked to this job</p><ul className="mt-1 list-disc pl-5">{unlinked.map((i) => <li key={i.table}>{plural(i)}</li>)}</ul></div>}
            {removed.some((i) => i.table === 'payroll_snapshots') && <p className="text-muted">Tax forecasts stop using these paychecks after the next recalculation.</p>}
          </>
        )}
        <p className="text-xs text-muted">Deleted records are archived and stay in the audit trail.</p>
        {blocked && <Notice tone="warning">This job has linked records you don’t have permission to change, so you can’t delete it. Ask someone with access.</Notice>}
        <FormError error={archive.error} />
        <div className="flex justify-end gap-2">
          <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
          <button type="button" className="btn-danger" disabled={archive.isPending || blocked}
            onClick={() => archive.mutate({ id: d.id, version }, { onSuccess: () => nav(path('employment')) })}>Delete job</button>
        </div>
      </div>
    </Dialog>
  );
}

const TABS = [['overview', 'Overview'], ['history', 'Job history'], ['pay', 'Pay & paychecks'], ['w2', 'W-2s'], ['benefits', 'Benefits & insurance'], ['equity', 'Equity'], ['documents', 'Documents']] as const;
const PER_YEAR: Record<string, number> = { weekly: 52, biweekly: 26, semimonthly: 24, monthly: 12, annual: 1 };
const rate = (v: string | number | null | undefined) => (v == null || v === '' ? '—' : pct(Number(v), 1));

export default function EmploymentDetail() {
  const { path } = useWorkspace();
  const { id = '' } = useParams();
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') ?? 'overview';
  const setTab = (t: string) => { const p = new URLSearchParams(params); p.set('tab', t); setParams(p, { replace: true }); };
  const q = useWsQuery<Detail>(['employment', id], `employment/${id}`);
  const rec = useResource('employments', id);
  const meta = useMetaFor('employments');
  const [edit, setEdit] = useState(false);
  const [removing, setRemoving] = useState(false);
  const docs = useLinkedDocs('employment', id);
  const byJob = { employment_id: id };
  const counts = useTabCounts({ history: { type: 'employment_roles', filter: byJob }, pay: { type: 'payroll_snapshots', filter: byJob }, policies: { type: 'insurance_policies', filter: byJob },
    benefits: { type: 'employment_benefits', filter: byJob }, equity: { type: 'equity_grants', filter: byJob }, documents: docs.data?.length });
  const benefits = counts.policies !== undefined && counts.benefits !== undefined ? counts.policies + counts.benefits : undefined;
  return (
    <Query q={q}>{(d) => (
      <div className="space-y-6">
        <PageHeader leading={<RecordMark type="employments" id={id} name={d.employer_name} />} eyebrow={`Employment · ${d.person ?? 'Household'}`} title={d.employer_name}
          description={<>{[d.title, d.level].filter(Boolean).join(' · ') || 'Role not set'} · {tenure(d)} · <Link className="link" to={path('employment')}>All jobs</Link></>}
          actions={<>
            <StatusBadge status={d.current || d.upcoming ? 'active' : 'closed'} label={d.upcoming ? 'Upcoming' : d.current ? 'Current' : 'Past'} />
            <PrintButton subject="employment" id={id} />
            <button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button>
            <button className="btn-ghost btn-sm text-negative" onClick={() => setRemoving(true)}>Delete</button>
          </>} />
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
          <Stat label="Base salary" value={money(d.base_salary, { compact: true })} hint={d.bonus_target_pct ? `${bonusTarget(d.base_salary, d.bonus_target_pct, true)} bonus target` : humanize(d.pay_frequency ?? '')} />
          <Stat label="Paid this year" value={money(d.pay.ytd_gross, { compact: true })} hint={`${money(d.pay.ytd_net, { compact: true })} take-home · ${d.pay.paychecks_this_year} paycheck${d.pay.paychecks_this_year === 1 ? '' : 's'}`} />
          <Stat label="Equity" value={d.equity.grants ? money(Number(d.equity.vested_value) + Number(d.equity.unvested_value) + Number(d.equity.contingent_value), { compact: true }) : '—'}
            hint={d.equity.grants ? `${money(d.equity.vested_value, { compact: true })} vested${Number(d.equity.contingent_value) > 0 ? ` · ${money(d.equity.contingent_value, { compact: true })} performance` : ''}${d.equity.next_vest ? ` · next vest ${date(d.equity.next_vest.date)}` : ''}` : 'No grants'} />
          <Stat label="Benefits" value={String(d.benefits.length + d.policies.length)} hint={`${d.policies.length} insurance · ${d.benefits.length} other`} />
        </div>
        <Tabs value={tab} onChange={setTab} tabs={TABS.map(([k, l]) => ({ id: k, label: l, count: k === 'w2' ? d.w2s.linked.length : k === 'benefits' ? benefits
          : k === 'history' || k === 'pay' || k === 'equity' || k === 'documents' ? counts[k] : undefined }))} />
        {tab === 'overview' && <OverviewTab d={d} />}
        {tab === 'history' && <HistoryTab d={d} />}
        {tab === 'pay' && <PayTab d={d} scopeId={String(rec.data?.scope_id ?? '')} />}
        {tab === 'w2' && <W2Tab d={d} />}
        {tab === 'benefits' && <BenefitsTab d={d} />}
        {tab === 'equity' && <EquityTab d={d} />}
        {tab === 'documents' && <DocumentsSection subjectType="employment" subjectId={id} scopeId={String(rec.data?.scope_id ?? '')} docType="contract" />}
        <Dialog open={edit} onClose={() => setEdit(false)} title={`Edit ${d.employer_name}`} wide>
          {meta && rec.data && <ResourceForm meta={meta} record={rec.data} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
        </Dialog>
        {removing && rec.data && <DeleteJobDialog d={d} version={Number(rec.data.edit_version)} onClose={() => setRemoving(false)} />}
      </div>
    )}</Query>
  );
}

/** Base salary over time from the role history (a step at each change), ending today. */
function salarySeries(d: Detail) {
  const roles = [...d.roles].filter((r) => r.base_salary != null).sort((a, b) => a.effective_on.localeCompare(b.effective_on));
  const pts: { t: number; v: number }[] = [];
  roles.forEach((r, i) => {
    const t = new Date(`${r.effective_on}T12:00:00`).getTime();
    if (i > 0) pts.push({ t: t - 86400000, v: Number(roles[i - 1]!.base_salary) });
    pts.push({ t, v: Number(r.base_salary) });
  });
  if (!pts.length && d.base_salary && d.start_on) pts.push({ t: new Date(`${d.start_on}T12:00:00`).getTime(), v: Number(d.base_salary) });
  const end = d.end_on ? new Date(`${d.end_on}T12:00:00`).getTime() : Date.now();
  if (pts.length) pts.push({ t: end, v: pts[pts.length - 1]!.v });
  return pts;
}

function OverviewTab({ d }: { d: Detail }) {
  const pts = salarySeries(d);
  const pp = d.pay_profile;
  const first = pts[0]?.v, last = pts[pts.length - 1]?.v;
  return (
    <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
      <Card title="Salary over time" className="xl:col-span-3"
        actions={first && last && first !== last ? <span className="text-xs text-positive">{pct(last / first - 1, 0)} since {date(new Date(pts[0]!.t).toISOString().slice(0, 10))}</span> : undefined}>
        {pts.length > 1
          ? <TrendChart title="Base salary" summary={`Base salary ${money(last ?? 0)}`} times={pts.map((p) => p.t)} lines={[{ label: 'Base salary', values: pts.map((p) => p.v) }]} legend={false} height={220} />
          : <p className="text-sm text-muted">Add roles under Job history (promotions, raises) to see salary over time.</p>}
      </Card>
      <Card title="Compensation" className="xl:col-span-2">
        <KeyValue items={[['Base salary', money(d.base_salary)], ['Bonus target', d.bonus_target_pct ? bonusTarget(d.base_salary, d.bonus_target_pct) : '—'], ['Pay frequency', humanize(d.pay_frequency ?? '—')],
          ['Work state', d.work_state ?? '—'], ['401(k) deferral', rate(d.retirement_deferral_pct)], ['Employer match', rate(d.employer_match_pct)]]} />
        {pp && <div className="mt-4 rounded-lg bg-sunken/60 p-3 text-sm">
          <p className="font-medium">Pay today</p>
          <p className="mt-1 text-ink-soft">{money(pp.gross)} a year gross · {money(pp.take_home)} take-home{pp.frequency ? ` · paid ${humanize(pp.frequency).toLowerCase()}` : ''}</p>
          {pp.basis.length > 0 && <p className="mt-1 text-xs text-muted">{pp.basis.join('; ')}.</p>}
          <p className="mt-1 text-xs text-muted">Used by Retirement and Forecasting{d.person ? ` for ${d.person}` : ''}.</p>
        </div>}
      </Card>
    </div>
  );
}

function HistoryTab({ d }: { d: Detail }) {
  const roles = [...d.roles].sort((a, b) => b.effective_on.localeCompare(a.effective_on));
  return (
    <div className="space-y-6">
      {roles.length > 0 && (
        <Card title="Timeline">
          <ol className="relative ml-2 border-l border-line">
            {roles.map((r, i) => {
              const prev = roles[i + 1];
              const raise = prev?.base_salary && r.base_salary ? Number(r.base_salary) / Number(prev.base_salary) - 1 : null;
              return (
                <li key={r.id} className="mb-6 ml-5 last:mb-0">
                  <span className={`absolute -left-1.5 mt-1.5 h-3 w-3 rounded-full border-2 border-surface ${i === 0 && d.current ? 'bg-pine' : 'bg-line-strong'}`} aria-hidden />
                  <p className="text-xs text-muted">{date(r.effective_on)}{r.end_on ? ` – ${date(r.end_on)}` : i === 0 && d.current ? ' – today' : ''}{r.change_reason ? ` · ${humanize(r.change_reason)}` : ''}</p>
                  <p className="font-medium">{r.title}{r.level ? <span className="font-normal text-muted"> · {r.level}</span> : null}{r.department ? <span className="font-normal text-muted"> · {r.department}</span> : null}</p>
                  <p className="text-sm text-ink-soft">{r.base_salary ? money(r.base_salary) : 'Salary not set'}{r.bonus_target_pct ? ` · ${bonusTarget(r.base_salary, r.bonus_target_pct)} bonus target` : ''}
                    {raise != null && Math.abs(raise) > 0.0005 && <span className={`ml-2 text-xs ${raise >= 0 ? 'text-positive' : 'text-negative'}`}>{raise >= 0 ? '+' : ''}{pct(raise, 1)}</span>}</p>
                </li>
              );
            })}
          </ol>
        </Card>
      )}
      <ResourceSection type="employment_roles" title="Roles and salary changes" filter={{ employment_id: d.id }}
        description="Add a row for each promotion, raise or role change. The latest one on or before today sets the current title and base salary." />
    </div>
  );
}

function PayTab({ d, scopeId }: { d: Detail; scopeId: string }) {
  const years = [...d.pay_by_year].sort((a, b) => a.year - b.year);
  const per = PER_YEAR[d.pay_frequency ?? ''] ?? null;
  return (
    <div className="space-y-6">
      <PendingPaychecks employer={d.employer_name} />
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
        <Card title="Pay by year" className="xl:col-span-3">
          {years.length ? <ChartFrame title="Gross pay by year" summary={`${years.length} years of approved paychecks`}
            chart={<StackedBarChart labels={years.map((y) => y.year)} series={[
              { label: 'Salary', values: years.map((y) => Number(y.gross) - Number(y.bonus) - Number(y.equity)), color: color(0) },
              { label: 'Bonus', values: years.map((y) => Number(y.bonus)), color: color(1) },
              { label: 'Stock vesting', values: years.map((y) => Number(y.equity)), color: color(2) }]} />}
            table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Paychecks</th><th className="text-right">Gross</th><th className="text-right">Bonus</th><th className="text-right">Stock</th><th className="text-right">Net</th></tr></thead>
              <tbody>{[...years].reverse().map((y) => <tr key={y.year}><td>{y.year}</td><td className="num text-right">{y.paychecks}</td><td className="text-right"><Money value={y.gross} /></td><td className="text-right"><Money value={y.bonus} /></td><td className="text-right"><Money value={y.equity} /></td><td className="text-right"><Money value={y.net} /></td></tr>)}</tbody></table>} />
            : <p className="text-sm text-muted">No approved paychecks yet. Upload a paystub to start.</p>}
          {years.length > 0 && <ul className="mt-2 flex flex-wrap gap-4 text-xs text-ink-soft">{['Salary', 'Bonus', 'Stock vesting'].map((l, i) => <li key={l} className="flex items-center gap-1"><span className="inline-block h-2.5 w-2.5 rounded-sm" style={{ background: color(i) }} />{l}</li>)}</ul>}
        </Card>
        <div className="space-y-6 xl:col-span-2">
          <Card title="This year">
            <KeyValue items={[['Gross to date', money(d.pay.ytd_gross)], ['Take-home to date', money(d.pay.ytd_net)], ['Paychecks', String(d.pay.paychecks_this_year)],
              ['Last paycheck', d.pay.last_pay_date ? `${money(d.pay.last_net)} on ${date(d.pay.last_pay_date)}` : '—'],
              ['Per paycheck (base)', per && d.base_salary ? money(Number(d.base_salary) / per) : '—']]} />
          </Card>
          {scopeId && <PaystubUpload employmentId={d.id} scopeId={scopeId} />}
        </div>
      </div>
      <ResourceSection type="payroll_snapshots" title="Paychecks" filter={{ employment_id: d.id }} defaults={{ person_id: d.person_id }} />
    </div>
  );
}

function W2Tab({ d }: { d: Detail }) {
  const save = useSaveResource('tax_documents');
  if (!d.w2s.visible) return <Notice>W-2s are under Tax, which you don't have access to.</Notice>;
  const row = (w: W2, action?: React.ReactNode) => (
    <tr key={w.id}>
      <td>{w.tax_year}<span className="block text-xs text-muted">{w.form}{w.corrected ? ' · corrected' : ''}</span></td>
      <td>{w.payer ?? '—'}<span className="block"><StatusBadge status={w.status} /></span></td>
      <td className="text-right"><Money value={w.wages} /></td>
      <td className="text-right"><Money value={w.federal_withheld} /></td>
      <td className="text-right"><Money value={w.medicare_wages} /></td>
      <td className="text-right"><Money value={w.state_withheld} /></td>
      <td className="text-right">{Object.entries(w.box12).map(([k, v]) => <span key={k} className="block text-xs">{k}: {money(v)}</span>)}</td>
      <td className="text-right"><Money value={w.paycheck_gross} />{w.difference != null && Math.abs(Number(w.difference)) > 1 && <span className="block text-xs text-warning">{Number(w.difference) > 0 ? '+' : ''}{money(w.difference)} vs W-2</span>}</td>
      {action !== undefined && <td className="text-right">{action}</td>}
    </tr>
  );
  const head = (extra?: boolean) => <thead><tr><th>Year</th><th>Payer</th><th className="text-right">Wages (box 1)</th><th className="text-right">Federal withheld</th><th className="text-right">Medicare wages (box 5)</th>
    <th className="text-right">State withheld</th><th className="text-right">Box 12</th><th className="text-right">Paychecks gross</th>{extra && <th><span className="sr-only">Action</span></th>}</tr></thead>;
  return (
    <div className="space-y-6">
      {d.w2s.suggested.length > 0 && (
        <Card title="W-2s that look like this job" subtitle={`Same person, payer resembles ${d.employer_name}. Link them so they show here.`} pad={false}>
          <div className="table-wrap"><table className="data-table">{head(true)}<tbody>{d.w2s.suggested.map((w) => row(w,
            <button className="btn-secondary btn-sm" disabled={save.isPending} onClick={() => save.mutate({ id: w.id, version: w.edit_version, data: { employment_id: d.id } })}>Link</button>))}</tbody></table></div>
          <div className="px-5 pb-3"><FormError error={save.error} /></div>
        </Card>
      )}
      <Card title="W-2s" subtitle="Box 5 (Medicare wages) is compared with the gross on approved paychecks; 401(k) deferrals lower box 1 but not box 5." pad={false}>
        {d.w2s.linked.length ? <div className="table-wrap"><table className="data-table">{head()}<tbody>{d.w2s.linked.map((w) => row(w))}</tbody></table></div>
          : <p className="px-5 py-6 text-sm text-muted">No W-2s linked to this job yet.</p>}
      </Card>
      <ResourceSection type="tax_documents" title="Add or edit W-2s" filter={{ employment_id: d.id }} defaults={{ form: 'W-2', person_id: d.person_id, payer: d.employer_name }}
        description="W-2s are the year-end source of truth for the tax return; corrected forms supersede originals." />
    </div>
  );
}

function BenefitsTab({ d }: { d: Detail }) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const save = useSaveResource('insurance_policies');
  const all = useResourceList('insurance_policies', { limit: 200 });
  const [pick, setPick] = useState('');
  const linked = new Set(d.policies.map((p) => p.id));
  const linkable = (all.data?.data ?? []).filter((p) => !linked.has(p.id) && !p.employment_id && (p.employer_sponsored || p.kind === 'group_life' || p.kind === 'disability' || p.kind === 'health'));
  const annual = (v: string | null, f: string) => Number(v ?? 0) * (f === 'per_paycheck' ? PER_YEAR[d.pay_frequency ?? ''] ?? 26 : f === 'monthly' ? 12 : 1);
  const youPay = d.benefits.reduce((t, b) => t + annual(b.employee_cost, b.cost_frequency), 0);
  const theyPay = d.benefits.reduce((t, b) => t + annual(b.employer_cost, b.cost_frequency), 0);
  const life = d.policies.filter((p) => /life/.test(p.kind)).reduce((t, p) => t + Number(p.face_amount ?? 0), 0);
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label="Life insurance" value={life ? money(life, { compact: true }) : '—'} hint="Through this job; ends with it" />
        <Stat label="Insurance policies" value={String(d.policies.length)} hint="Also on Insurance and Estate" />
        <Stat label="You pay" value={money(youPay, { compact: true })} hint="Benefit premiums per year" />
        <Stat label="Employer pays" value={money(theyPay, { compact: true })} hint="Per year, where known" />
      </div>
      <ResourceSection type="insurance_policies" title="Insurance through this job" filter={{ employment_id: d.id }}
        defaults={{ kind: 'group_life', employer_sponsored: true, owner_type: 'person', owner_id: d.person_id, insured: [{ person_id: d.person_id }], status: 'active', premium_frequency: 'monthly' }}
        onOpen={(p) => nav(path(`insurance/${p.id}`))}
        extraActions={<Link className="btn-secondary btn-sm" to={path('insurance')}>Open Insurance</Link>}
        description="Group life, disability and health plans. They also appear on Insurance and in the Estate outlook, and coverage ends when the job does. For group life, enter the death benefit (e.g. 2× salary) as the face amount." />
      {linkable.length > 0 && (
        <div className="flex flex-wrap items-end gap-3 rounded-xl border border-dashed border-line-strong px-5 py-3">
          <label className="field min-w-64 flex-1"><span>Already added an employer policy on Insurance? Link it to this job</span>
            <Combobox label="Employer policy" value={pick} onChange={setPick} options={linkable.map((p) => recordOption(p))} /></label>
          <button className="btn-secondary" disabled={!pick || save.isPending} onClick={() => { const p = linkable.find((x) => x.id === pick)!; save.mutate({ id: p.id, version: Number(p.edit_version), data: { employment_id: d.id, employer_sponsored: true } }, { onSuccess: () => setPick('') }); }}>Link</button>
          <FormError error={save.error} />
        </div>
      )}
      <ResourceSection type="employment_benefits" title="Other benefits" filter={{ employment_id: d.id }}
        description="Health, dental and vision elections, HSA/FSA, retirement plan, ESPP, tuition and other perks with what you and the employer pay." />
    </div>
  );
}

function EquityTab({ d }: { d: Detail }) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const vested = Number(d.equity.vested_value), unvested = Number(d.equity.unvested_value), contingent = Number(d.equity.contingent_value);
  const live = d.grants.filter((g) => g.status === 'active' || g.status === 'fully_vested');
  const units = (k: 'held_units' | 'unvested_units' | 'contingent_units') => live.reduce((t, g) => t + Number(g[k]), 0);
  const unitLabel = d.grants.every((g) => ['iso', 'nso', 'sar'].includes(g.type)) ? 'options' : 'units';
  return (
    <div className="space-y-6">
      {d.grants.length > 0 && (
        <>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Stat label="Vested, not yet sold" value={money(vested, { compact: true })} hint={`${num(units('held_units'), 0)} ${unitLabel} · unsettled RSUs and unexercised options (spread)`} />
            <Stat label="Unvested" value={money(unvested, { compact: true })} hint={`${num(units('unvested_units'), 0)} ${unitLabel}${contingent > 0 ? ` · + ${num(units('contingent_units'), 0)} performance-based worth ${money(contingent, { compact: true })} at exit` : " at today's price"}`} />
            <Stat label="Next vest" value={d.equity.next_vest ? date(d.equity.next_vest.date) : '—'} hint={d.equity.next_vest ? `${num(d.equity.next_vest.units, 0)} units${d.equity.next_vest.value ? ` · ${money(d.equity.next_vest.value, { compact: true })}` : ''}` : undefined} />
            <Stat label="Grants" value={String(d.grants.length)} hint={`${d.grants.filter((g) => g.status === 'active').length} active`} />
          </div>
          <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">{d.grants.map((g) => <GrantCard key={g.id} g={g} />)}</div>
          {d.exit_models.map((m) => <ExitModelPanel key={m.id} model={m} grants={d.grants.filter((g) => g.company === m.company_name)} />)}
        </>
      )}
      <ResourceSection type="equity_grants" title="Grants" filter={{ employment_id: d.id }} defaults={{ person_id: d.person_id, company_name: d.employer_name, status: 'active' }}
        onOpen={(r) => nav(path(`employment/grants/${r.id}`))} description="Open a grant for its vesting schedule and events (vest, exercise, sale). RSUs flow into Forecasting as stock vesting; options and private shares as an equity exit." />
      {d.grants.length > 0 && <EquityScenarios grantIds={d.grants.map((g) => g.id)} />}
      <ResourceSection type="company_valuations" filter={{ company_name: d.employer_name }} description="409A, preferred, tender and public prices used to value private grants." />
      <ResourceSection type="equity_exit_models" title="Exit value model" filter={{ company_name: d.employer_name }} defaults={{ performance_hurdle_moic: '3' }}
        description="For private-equity-owned companies: invested capital and entry price per share turn a company value (or ARR × multiple) into a value per share. Used when there's no 409A." />
    </div>
  );
}

function GrantCard({ g }: { g: GrantSummary }) {
  const { path } = useWorkspace();
  const total = Number(g.units) || 1;
  const vestedPct = Math.min(1, Number(g.vested_units) / total);
  return (
    <Link to={path(`employment/grants/${g.id}`)} className="card card-pad block transition hover:border-pine/40 hover:shadow-sm">
      <div className="flex items-start justify-between gap-3">
        <div><p className="eyebrow">{humanize(g.type)} · granted {date(g.grant_date)}</p><p className="mt-1 font-serif text-lg">{g.company}{g.symbol ? <span className="ml-1 text-sm text-muted">{g.symbol}</span> : null}</p></div>
        <StatusBadge status={g.status} />
      </div>
      <div className="mt-3 h-2 rounded-full bg-sunken" role="img" aria-label={`${pct(vestedPct, 0)} vested`}><div className="h-2 rounded-full bg-pine" style={{ width: `${vestedPct * 100}%` }} /></div>
      <p className="mt-1 text-xs text-muted">{num(g.vested_units, 0)} of {num(g.units, 0)} vested ({pct(vestedPct, 0)}){Number(g.contingent_units) > 0 ? ` · ${num(g.contingent_units, 0)} performance-based` : ''}{Number(g.exercised_units) > 0 ? ` · ${num(g.exercised_units, 0)} exercised` : ''}{Number(g.settled_units) > 0 ? ` · ${num(g.settled_units, 0)} settled` : ''}</p>
      <dl className="mt-3 grid grid-cols-3 gap-3 text-sm">
        <div><dt className="text-xs text-muted">Vested value</dt><dd className="num font-semibold">{g.vested_value != null ? money(g.vested_value, { compact: true }) : '—'}</dd><dd className="text-xs text-muted">{num(g.held_units, 0)} units</dd></div>
        <div><dt className="text-xs text-muted">{Number(g.contingent_units) > 0 ? 'At exit (performance)' : 'Unvested'}</dt><dd className="num font-semibold">{Number(g.contingent_units) > 0 ? (g.contingent_value != null ? money(g.contingent_value, { compact: true }) : '—') : g.unvested_value != null ? money(g.unvested_value, { compact: true }) : '—'}</dd>
          <dd className="text-xs text-muted">{num(Number(g.contingent_units) > 0 ? g.contingent_units : g.unvested_units, 0)} units</dd></div>
        <div><dt className="text-xs text-muted">Next vest</dt><dd className="num font-semibold">{g.next_vest ? date(g.next_vest.date) : '—'}</dd></div>
      </dl>
      <p className="mt-2 text-xs text-muted">{g.price != null ? `${sharePrice(g.price)}/share · ${g.price_source}` : 'No price yet: add a company valuation'}{g.strike_price ? ` · strike ${sharePrice(g.strike_price)}` : ''}</p>
    </Link>
  );
}

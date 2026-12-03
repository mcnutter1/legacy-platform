import { useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Empty, Money, PageHeader, Query, Stat, StatusBadge } from '../components/ui';
import { ResourceForm, useMetaFor } from '../components/resource';
import { MarkFor } from '../components/media';
import { PendingPaychecks } from '../components/payroll';
import { date, humanize, money, num, pct } from '../lib/format';

/** Bonus target as dollars, then the percent of base: "$225,000 (51.7%)". */
export function bonusTarget(base: string | number | null | undefined, rate: string | number, compact = false) {
  const r = Number(rate);
  const p = pct(r, Math.abs(r * 100 - Math.round(r * 100)) < 0.05 ? 0 : 1);
  return base ? `${money(Number(base) * r, { compact })} (${p})` : p;
}

export interface Tranche { id: string; vest_date: string; units: string; strike_price: string | null; condition: string; status: string; done_units: string; bucket: 'vested' | 'unvested' | 'contingent' }
export interface GrantSummary {
  id: string; employment_id: string | null; person_id: string; company: string; symbol: string | null; type: string; status: string; grant_date: string; expiration_date: string | null;
  units: string; strike_price: string | null; participation_threshold?: string | null; vested_units: string; unvested_units: string; contingent_units: string; exercised_units: string; settled_units: string; held_units: string;
  price: number | null; price_source: string | null; vested_value: string | null; unvested_value: string | null; contingent_value: string | null; vested_exercise_cost: string;
  next_vest: { date: string; units: string; value: string | null } | null; tranches: Tranche[];
}
export interface JobSummary {
  id: string; person_id: string; person: string | null; employer_name: string; kind: string; title: string | null; level: string | null; start_on: string | null; end_on: string | null;
  current: boolean; upcoming?: boolean; tenure_years: number | null; base_salary: string | null; bonus_target_pct: string | null; pay_frequency: string | null; work_state: string | null;
  retirement_deferral_pct: string | null; employer_match_pct: string | null; edit_version: number;
  pay: { last_pay_date: string | null; paychecks_this_year: number; ytd_gross: string; ytd_net: string; last_net: string | null };
  equity: { grants: number; vested_value: string; unvested_value: string; contingent_value: string; next_vest: { date: string; units: string; value: string | null } | null };
  benefit_count: number; policy_count: number | null;
}
interface Overview { employments: JobSummary[]; unlinked_grants: GrantSummary[]; totals: { current: number; base_salary: string; ytd_gross: string; equity_vested: string; equity_unvested: string; equity_contingent: string } }

export const tenure = (j: Pick<JobSummary, 'start_on' | 'end_on' | 'tenure_years' | 'current' | 'upcoming'>) =>
  j.upcoming && j.start_on ? `Starts ${date(j.start_on)}` :
  j.start_on ? `${j.current ? 'Since' : ''} ${date(j.start_on)}${j.current ? '' : ` – ${date(j.end_on)}`}${j.tenure_years != null ? ` · ${j.tenure_years < 1 ? `${Math.round(j.tenure_years * 12)} mo` : `${num(j.tenure_years, 1)} yrs`}` : ''}`.trim() : 'Dates not set';

export default function Employment() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const meta = useMetaFor('employments');
  const [adding, setAdding] = useState(false);
  const q = useWsQuery<Overview>(['employment'], 'employment');
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Earnings" title="Employment" description="Each job with its role history, salary, paychecks, W-2s, benefits, employer insurance and equity. Open a job for the detail."
        actions={<button className="btn-primary" onClick={() => setAdding(true)}>Add a job</button>} />
      <Query q={q}>{(d) => {
        const current = d.employments.filter((e) => e.current || e.upcoming);
        const past = d.employments.filter((e) => !e.current && !e.upcoming);
        const equity = Number(d.totals.equity_vested) + Number(d.totals.equity_unvested) + Number(d.totals.equity_contingent);
        return (
          <>
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
              <Stat label="Current jobs" value={String(d.totals.current)} hint={past.length ? `${past.length} past` : undefined} />
              <Stat label="Base salary" value={money(d.totals.base_salary, { compact: true })} hint="Current jobs combined" />
              <Stat label="Paid this year" value={money(d.totals.ytd_gross, { compact: true })} hint="Gross, from approved paychecks" />
              <Stat label="Equity" value={money(equity, { compact: true })} hint={`${money(d.totals.equity_vested, { compact: true })} vested · ${money(d.totals.equity_unvested, { compact: true })} unvested${Number(d.totals.equity_contingent) > 0 ? ` · ${money(d.totals.equity_contingent, { compact: true })} performance` : ''}`} />
            </div>
            <PendingPaychecks />
            {d.employments.length === 0 && <Empty title="No jobs yet" action={<button className="btn-primary" onClick={() => setAdding(true)}>Add a job</button>}>Add each job to track pay, W-2s, benefits and equity in one place.</Empty>}
            {current.length > 0 && <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">{current.map((j) => <JobCard key={j.id} j={j} />)}</div>}
            {past.length > 0 && (
              <Card title="Past jobs" pad={false}>
                <div className="table-wrap">
                  <table className="data-table">
                    <thead><tr><th>Employer</th><th>Who</th><th>Last role</th><th>Dates</th><th className="text-right">Last base salary</th><th className="text-right">Equity</th></tr></thead>
                    <tbody>{past.map((j) => (
                      <tr key={j.id} className="cursor-pointer hover:bg-sunken/30" onClick={() => nav(path(`employment/${j.id}`))}>
                        <td><span className="flex items-center gap-2"><MarkFor type="employments" id={j.id} name={j.employer_name} size={24} /><Link className="font-medium hover:underline" to={path(`employment/${j.id}`)} onClick={(e) => e.stopPropagation()}>{j.employer_name}</Link></span></td>
                        <td>{j.person ?? '—'}</td><td>{j.title ?? '—'}</td><td className="text-sm text-muted">{tenure(j)}</td>
                        <td className="text-right"><Money value={j.base_salary} /></td>
                        <td className="text-right">{j.equity.grants ? <Money value={Number(j.equity.vested_value) + Number(j.equity.unvested_value) + Number(j.equity.contingent_value)} /> : <span className="text-muted">—</span>}</td>
                      </tr>
                    ))}</tbody>
                  </table>
                </div>
              </Card>
            )}
            {d.unlinked_grants.length > 0 && (
              <Card title="Equity not tied to a job" subtitle="Advisor, board or outside grants. Link one to a job by editing its employment." pad={false}>
                <div className="table-wrap">
                  <table className="data-table">
                    <thead><tr><th>Company</th><th>Type</th><th>Granted</th><th className="text-right">Vested</th><th className="text-right">Unvested</th><th className="text-right">Value</th></tr></thead>
                    <tbody>{d.unlinked_grants.map((g) => (
                      <tr key={g.id}>
                        <td><Link className="link" to={path(`employment/grants/${g.id}`)}>{g.company}</Link></td><td>{humanize(g.type)}</td><td>{date(g.grant_date)}</td>
                        <td className="num text-right">{num(g.vested_units, 0)}</td><td className="num text-right">{num(g.unvested_units, 0)}</td>
                        <td className="text-right"><Money value={g.vested_value != null || g.unvested_value != null ? Number(g.vested_value ?? 0) + Number(g.unvested_value ?? 0) + Number(g.contingent_value ?? 0) : null} /></td>
                      </tr>
                    ))}</tbody>
                  </table>
                </div>
              </Card>
            )}
          </>
        );
      }}</Query>
      <Dialog open={adding} onClose={() => setAdding(false)} title="Add a job" wide>
        <p className="mb-4 text-sm text-muted">A new role, promotion or move to advisor at the same employer isn’t a new job — open that job and add it under Job history.</p>
        {meta && <ResourceForm meta={meta} defaults={{ kind: 'w2', pay_frequency: 'biweekly' }} onSaved={(r) => { setAdding(false); nav(path(`employment/${r.id}`)); }} onCancel={() => setAdding(false)} />}
      </Dialog>
    </div>
  );
}

function JobCard({ j }: { j: JobSummary }) {
  const { path } = useWorkspace();
  const equity = Number(j.equity.vested_value) + Number(j.equity.unvested_value) + Number(j.equity.contingent_value);
  return (
    <Link to={path(`employment/${j.id}`)} className="card card-pad group block transition hover:border-pine/40 hover:shadow-sm">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="eyebrow">{j.person ?? 'Household'} · {humanize(j.kind)}</p>
          <h2 className="mt-1 truncate text-xl group-hover:text-pine">{j.employer_name}</h2>
          <p className="text-sm text-ink-soft">{[j.title, j.level].filter(Boolean).join(' · ') || 'Role not set'}</p>
          <p className="text-xs text-muted">{tenure(j)}</p>
        </div>
        <div className="flex shrink-0 flex-col items-end gap-2">
          <StatusBadge status="active" label="Current" />
          <MarkFor type="employments" id={j.id} name={j.employer_name} size={48} />
        </div>
      </div>
      <dl className="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-4">
        <div><dt className="text-xs text-muted">Base salary</dt><dd className="num font-semibold">{money(j.base_salary, { compact: true })}</dd>
          {j.bonus_target_pct && <dd className="text-xs text-muted">{bonusTarget(j.base_salary, j.bonus_target_pct, true)} bonus</dd>}</div>
        <div><dt className="text-xs text-muted">Paid this year</dt><dd className="num font-semibold">{money(j.pay.ytd_gross, { compact: true })}</dd></div>
        <div><dt className="text-xs text-muted">Last paycheck</dt><dd className="num font-semibold">{j.pay.last_net ? money(j.pay.last_net) : '—'}</dd>{j.pay.last_pay_date && <dd className="text-xs text-muted">{date(j.pay.last_pay_date)}</dd>}</div>
        <div><dt className="text-xs text-muted">Equity</dt><dd className="num font-semibold">{j.equity.grants ? money(equity, { compact: true }) : '—'}</dd>
          {j.equity.next_vest && <dd className="text-xs text-muted">Next vest {date(j.equity.next_vest.date)}</dd>}</div>
      </dl>
      <div className="mt-4 flex flex-wrap gap-2 border-t border-line pt-3 text-xs text-ink-soft">
        <span className="badge bg-sunken">{j.equity.grants} grant{j.equity.grants === 1 ? '' : 's'}</span>
        <span className="badge bg-sunken">{j.benefit_count} benefit{j.benefit_count === 1 ? '' : 's'}</span>
        {j.policy_count != null && <span className="badge bg-sunken">{j.policy_count} insurance polic{j.policy_count === 1 ? 'y' : 'ies'}</span>}
      </div>
    </Link>
  );
}

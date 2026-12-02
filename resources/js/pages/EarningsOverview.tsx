import { Fragment, useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useCommand, useWsQuery } from '../api/hooks';
import { DeductionChoiceCard, type DeductionChoice } from '../components/taxDeduction';
import type { Job } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { BarChart, ChartFrame, color, Donut, LineChart, Waterfall } from '../components/charts';
import { JobStatus } from '../components/security';
import { Card, Empty, FormError, Money, Notice, PageHeader, Query, Stat, StatusBadge } from '../components/ui';
import { TaxNav } from '../components/taxNav';
import { ReductionsBreakdown, TaxChanges, type Reductions } from '../components/taxReductions';
import { date, humanize, money, pct, relative } from '../lib/format';

interface IncomeItem { label: string; amount: string; projected?: boolean; federal_withholding?: string; nj_withholding?: string; rents?: string; property_id?: string; taxable?: string; pretax?: Record<string, string> }
interface IncomeGroup { key: string; label: string; link: string; amount: string; items: IncomeItem[] }
interface Run {
  id: string; status: string; kind: string; created_at: string; stale: boolean; pending_newer: boolean;
  combined: { total_tax: string; balance_due: string; refund: string; fica: string; total_income: string; pretax_deductions?: string; after_tax: string; all_in_rate: string | null };
  federal: Record<string, string>; nj: Record<string, string> | null; income: IncomeGroup[]; itemized: Record<string, string>;
  status_reasons: string[]; missing_inputs: string[]; assumptions: string[]; deduction_choice?: DeductionChoice | null; reductions?: Reductions;
}
interface Month { month: string; wages: string; net_pay: string; withholding: string; fica: string; business: string; rentals: string; projected_wages: string; projected_withholding: string; projected_fica: string }
interface Payment { id: string; jurisdiction: string; kind: string; installment: number | null; due_on: string | null; paid_on: string | null; amount: string; status: string }
interface History { year: number; run_id: string | null; status: string | null; kind: string | null; agi: string | null; total_tax: string | null; federal_tax: string | null; nj_tax: string | null;
  effective_rate: string | null; balance_due: string | null; refund: string | null; payroll_gross: string; filed?: boolean; nj_filed?: boolean }
interface Overview {
  year: number; years: number[]; units: { id: string; name: string; filing_status: string }[]; unit: { id: string; name: string; filing_status: string; state: string } | null;
  run: Run | null; pending: boolean; monthly: Month[];
  paid: { federal_withholding: string; nj_withholding: string; fica: string; federal_estimated: string; nj_estimated: string; payments: Payment[] };
  history: History[];
  filed: Record<string, Record<string, string>>;
}

const n = (v: string | number | null | undefined) => Number(v ?? 0);
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const PRETAX: Record<string, string> = { '401k': '401(k)', health: 'health premiums', hsa: 'HSA', fsa: 'FSA' };

function Legend({ items }: { items: { label: string; color: string; dashed?: boolean }[] }) {
  return (
    <ul className="mt-2 flex flex-wrap gap-4 text-xs text-ink-soft" aria-hidden="true">
      {items.map((i) => (
        <li key={i.label} className="flex items-center gap-1.5">
          <span className="inline-block h-0.5 w-5" style={{ background: i.dashed ? `repeating-linear-gradient(90deg, ${i.color} 0 5px, transparent 5px 9px)` : i.color }} />{i.label}
        </li>
      ))}
    </ul>
  );
}

function IncomeBreakdown({ groups, total }: { groups: IncomeGroup[]; total: string }) {
  const { path } = useWorkspace();
  const [open, setOpen] = useState<string | null>(null);
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
      <div className="lg:col-span-2">
        <ChartFrame title="Mix of income" summary={groups.map((g) => `${g.label} ${money(g.amount)}`).join(', ')}
          chart={<Donut items={groups.filter((g) => n(g.amount) > 0).map((g) => ({ label: g.label, value: n(g.amount) }))} />}
          table={<table className="data-table"><thead><tr><th>Source</th><th className="text-right">Amount</th></tr></thead>
            <tbody>{groups.map((g) => <tr key={g.key}><td>{g.label}</td><td className="text-right"><Money value={g.amount} /></td></tr>)}</tbody></table>} />
      </div>
      <div className="table-wrap lg:col-span-3">
        <table className="data-table">
          <caption className="sr-only">Income by source; expand a row for details</caption>
          <thead><tr><th>Source</th><th className="text-right">Amount</th><th className="text-right">Share</th></tr></thead>
          <tbody>
            {groups.map((g) => (
              <Fragment key={g.key}>
                <tr>
                  <td>
                    <button className="link text-left" aria-expanded={open === g.key} onClick={() => setOpen(open === g.key ? null : g.key)}>
                      <span aria-hidden="true">{open === g.key ? '▾' : '▸'}</span> {g.label}
                    </button>
                    <span className="ml-2 text-xs text-muted">{g.items.length} item{g.items.length === 1 ? '' : 's'}</span>
                  </td>
                  <td className="text-right"><Money value={g.amount} /></td>
                  <td className="num text-right text-muted">{n(total) ? pct(n(g.amount) / n(total)) : '—'}</td>
                </tr>
                {open === g.key && g.items.map((i) => (
                  <tr key={`${g.key}-${i.label}`} className="bg-sunken/40 text-sm">
                    <td className="pl-8">
                      {i.property_id ? <Link className="link" to={path(`real-estate/${i.property_id}`)}>{i.label}</Link> : i.label}
                      {i.projected && <span className="ml-2 text-xs text-warning">projected from payroll</span>}
                      {i.rents && <span className="block text-xs text-muted">Rents <Money value={i.rents} /> less expenses and limits</span>}
                      {i.taxable && n(i.taxable) !== n(i.amount) && <span className="block text-xs text-muted">Gross pay; taxable wages <Money value={i.taxable} /> after pre-tax {Object.entries(i.pretax ?? {}).map(([k, v]) => `${PRETAX[k] ?? k} ${money(v)}`).join(', ') || 'deductions'}</span>}
                      {i.federal_withholding && <span className="block text-xs text-muted">Withholding: federal <Money value={i.federal_withholding} />, NJ <Money value={i.nj_withholding} /></span>}
                    </td>
                    <td className="text-right"><Money value={i.amount} /></td>
                    <td className="text-right"><Link className="link text-xs" to={path(g.link)}>Open</Link></td>
                  </tr>
                ))}
              </Fragment>
            ))}
            <tr><th scope="row">Total income</th><td className="text-right font-semibold"><Money value={total} /></td><td /></tr>
          </tbody>
        </table>
      </div>
    </div>
  );
}

function PaidBar({ label, paid, projected, owed }: { label: string; paid: number; projected: number; owed: number }) {
  const max = Math.max(owed, projected, paid, 1);
  const gap = projected - owed;
  return (
    <div>
      <div className="flex items-baseline justify-between text-sm"><span className="font-medium">{label}</span>
        <span className={gap >= 0 ? 'text-positive' : 'text-negative'}>{gap >= 0 ? `${money(gap)} refund` : `${money(-gap)} owed`}</span></div>
      <div className="relative mt-1 h-3 rounded bg-sunken" role="img" aria-label={`${label}: ${money(paid)} paid so far, ${money(projected)} expected by year end, ${money(owed)} tax`}>
        <div className="absolute inset-y-0 left-0 rounded bg-pine/30" style={{ width: `${(projected / max) * 100}%` }} />
        <div className="absolute inset-y-0 left-0 rounded bg-pine" style={{ width: `${(paid / max) * 100}%` }} />
        <div className="absolute -inset-y-1 w-0.5 bg-ink" style={{ left: `${(owed / max) * 100}%` }} />
      </div>
      <p className="mt-1 text-xs text-muted">Paid so far {money(paid)} · by year end {money(projected)} · tax {money(owed)}</p>
    </div>
  );
}

export default function EarningsOverview() {
  const { path } = useWorkspace();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [unit, setUnit] = useState<string | undefined>();
  const [job, setJob] = useState<string | null>(null);
  const q = useWsQuery<Overview>(['earnings-overview', year, unit], 'earnings/overview', { query: { year, unit } });
  const unitId = q.data?.unit?.id;
  const run = useCommand<{ kind: string; scenario: string }, { run_id: string; job: Job }>(`tax/units/${unitId ?? ''}/runs`);
  const recompute = () => run.mutate({ kind: year >= thisYear ? 'forecast' : 'return', scenario: year >= thisYear ? 'forecast' : 'baseline' }, { onSuccess: (r) => setJob(r.job.id) });

  const series = useMemo(() => {
    const m = q.data?.monthly ?? [];
    let a = 0, p = 0, wa = 0, wp = 0, inc = 0;
    const lastActual = m.reduce((last, x, i) => (n(x.wages) || n(x.business) || n(x.rentals) ? i : last), -1);
    return m.map((x, i) => {
      a += n(x.wages); wa += n(x.withholding); inc += n(x.wages) + n(x.business) + n(x.rentals);
      p = a + m.slice(0, i + 1).reduce((s, y) => s + n(y.projected_wages), 0);
      wp = wa + m.slice(0, i + 1).reduce((s, y) => s + n(y.projected_withholding), 0);
      return { label: MONTHS[i] as string, wages: i <= lastActual ? a : null, withholding: i <= lastActual ? wa : null, income: i <= lastActual ? inc : null,
        projWages: i >= lastActual ? p : null, projWithholding: i >= lastActual ? wp : null, month: x };
    });
  }, [q.data]);

  return (
    <div className="space-y-6">
      <PageHeader title="Taxes & Returns"
        description="Your tax year at a glance: income by source as the tax engine sees it, deductions, taxes paid so far and the projected refund or balance due."
        actions={<>
          <label className="field"><span className="sr-only">Year</span>
            <select value={year} onChange={(e) => { setYear(Number(e.target.value)); setUnit(undefined); }}>
              {(q.data?.years ?? [thisYear]).map((y) => <option key={y} value={y}>{y}</option>)}
            </select></label>
          {(q.data?.units.length ?? 0) > 1 && (
            <label className="field"><span className="sr-only">Tax return</span>
              <select value={unitId} onChange={(e) => setUnit(e.target.value)}>{q.data?.units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</select></label>
          )}
          {unitId && <button className="btn-primary" disabled={run.isPending || q.data?.pending} onClick={recompute}>{q.data?.pending ? 'Calculating…' : 'Recompute'}</button>}
        </>} />
      <TaxNav />
      <FormError error={run.error} />
      <JobStatus jobId={job} label="Tax forecast" onDone={() => { setJob(null); void q.refetch(); }} />
      <Query q={q}>
        {(d) => {
          const r = d.run;
          const filedUs = d.filed.US;
          const filedCard = filedUs ? (
            <Card title={`${d.year} return as filed`} subtitle={[filedUs.preparer, filedUs.filed_on ? `filed ${date(filedUs.filed_on)}` : null].filter(Boolean).join(' · ')}>
              <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
                <Stat label="AGI" value={money(filedUs.agi)} />
                <Stat label="Taxable income" value={money(filedUs.taxable_income)} />
                <Stat label="Federal total tax" value={money(filedUs.total_tax)} hint={d.filed.NJ ? `NJ ${money(d.filed.NJ.total_tax)}` : 'NJ return not recorded'} />
                <Stat label="Withholding & payments" value={money(filedUs.total_payments)} />
                {n(filedUs.balance_due) > 0
                  ? <Stat label="Owed with return" value={money(filedUs.balance_due)} tone="negative" />
                  : <Stat label="Refund" value={money(filedUs.refund)} tone="positive" />}
              </div>
            </Card>
          ) : null;
          if (!d.unit) {
            return <Card><Empty title={`No tax return set up for ${d.year}`} action={<Link className="btn-primary" to={path('tax/returns')}>Set up a tax return</Link>}>
              Create a tax unit for the year so Legacy can combine payroll, business, rental and investment income into a forecast.</Empty></Card>;
          }
          if (!r) {
            return <>{filedCard}<Card><Empty title="No forecast yet" action={<button className="btn-primary" onClick={recompute} disabled={run.isPending}>Run forecast</button>}>
              Run a forecast to see consolidated income and tax for {d.year}.</Empty></Card></>;
          }
          const fed = r.federal;
          const nj = r.nj;
          const net = n(r.combined.refund) - n(r.combined.balance_due);
          const side = (b: Record<string, string>) => (n(b.refund) - n(b.balance_due) >= 0 ? `${money(n(b.refund) - n(b.balance_due))} refund` : `${money(n(b.balance_due) - n(b.refund))} due`);
          const split = `At filing, after withholding and estimates through year end${nj ? ` · federal ${side(fed)}, NJ ${side(nj)}` : ''}`;
          const paidNow = n(d.paid.federal_withholding) + n(d.paid.nj_withholding) + n(d.paid.federal_estimated) + n(d.paid.nj_estimated);
          // Everything between total (gross) income and federal taxable income: pre-tax payroll deductions, above-the-line adjustments, the standard/itemized deduction and QBI.
          const pretax = n(r.combined.pretax_deductions);
          const reductions = Math.max(0, n(r.combined.total_income) - n(fed.taxable_income));
          const adjustments = Math.max(0, n(r.combined.total_income) - pretax - n(fed.agi));
          const credits = n(fed.credits) + n(fed.refundable_credits);
          const items = r.income.flatMap((g) => g.items);
          const losses = items.reduce((s, i) => s + Math.min(0, n(i.amount)), 0);
          const gross = n(r.combined.total_income) - losses;
          const steps = [{ label: 'Total income', value: n(r.combined.total_income), total: true },
            ...(pretax > 0 ? [{ label: 'Pre-tax 401(k) & benefits', value: -pretax }] : []), { label: 'Federal income tax', value: -n(fed.total_tax) },
            ...(nj ? [{ label: 'NJ income tax', value: -n(nj.total_tax) }] : []), { label: 'Social Security & Medicare', value: -n(r.combined.fica) },
            { label: 'After tax', value: n(r.combined.after_tax), total: true }];
          const hist = d.history.filter((h) => h.total_tax !== null || n(h.payroll_gross) > 0);
          return (
            <>
              {filedCard}
              {r.stale && <Notice tone="warning">New paychecks, books or tax forms arrived after this forecast was calculated ({relative(r.created_at)}). Recompute to include them.</Notice>}
              <div className="flex flex-wrap items-center gap-2 text-sm text-muted">
                <StatusBadge status={r.status} /> {humanize(r.kind)} calculated {date(r.created_at)} ·
                <Link className="link" to={path(`tax/runs/${r.id}`)}>Open the full calculation</Link> ·
                <Link className="link" to={path(`tax/units/${d.unit.id}`)}>{d.unit.name}</Link>
              </div>

              <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
                <Stat label="Total income" value={money(gross)}
                  hint={<>Less business &amp; rental losses: <strong>{money(r.combined.total_income)}</strong>{losses < 0 && <> ({money(losses)} in losses)</>}{d.year >= thisYear ? ' · projected for the full year' : ''}</>} />
                <Stat label="Deductions & exclusions" value={money(r.reductions?.total ?? reductions)}
                  hint={<>{pretax > 0 && <>Pre-tax payroll {money(pretax)} · </>}{adjustments > 0 && <>Adjustments {money(adjustments)} · </>}{humanize(fed.deduction_type)} deduction {money(fed.deduction)}{n(fed.qbi_deduction) > 0 && <> · QBI {money(fed.qbi_deduction)}</>}
                    {credits > 0 && <> · credits of {money(credits)} come off the tax separately</>}
                    {r.reductions && <> · <button type="button" className="link" onClick={() => document.getElementById('deductions-breakdown')?.scrollIntoView({ behavior: 'smooth', block: 'start' })}>See breakdown</button></>}</>} />
                <Stat label="Adjusted gross income" value={money(fed.agi)} hint={`Taxable income ${money(fed.taxable_income)}${nj ? ` · NJ ${money(nj.taxable_income)}` : ''}`} />
                <Stat label="Tax paid vs owed" value={<>{money(paidNow)}<span className="block whitespace-normal text-sm font-normal text-muted">of {money(r.combined.total_tax)} owed</span></>}
                  hint={<>{n(r.combined.total_tax) ? `${pct(paidNow / n(r.combined.total_tax), 0)} paid so far` : 'No income tax'} · effective rate <strong>{n(fed.agi) ? pct(n(r.combined.total_tax) / n(fed.agi), 1) : '—'}</strong> (fed + NJ ÷ AGI) · federal marginal {pct(fed.marginal_rate, 0)}</>} />
                {net < 0
                  ? <Stat label="Projected balance due" value={money(-net)} tone="negative" hint={split} />
                  : <Stat label="Projected refund" value={money(net)} tone={net > 0 ? 'positive' : 'neutral'} hint={split} />}
              </div>

              <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                {([
                  ['tax/income', 'Investment & other income', money(r.income.filter((g) => g.key === 'investment' || g.key === 'other').reduce((s, g) => s + n(g.amount), 0)),
                    'Dividends, interest and other taxable income, with the qualified-dividend share.'],
                  ['tax/deductions', 'Deductions', `${humanize(fed.deduction_type)} ${money(fed.deduction)}`,
                    'Medical, charitable gifts and donated goods, and other deductible spending.'],
                  ['tax/returns', 'Returns & filings', `${d.units.length} return${d.units.length === 1 ? '' : 's'} for ${d.year}`,
                    'Tax units, every calculation with its line-by-line trace, residency and rule packs.'],
                ] as const).map(([to, title, value, text]) => (
                  <Link key={to} to={path(to)} className="card card-pad block transition hover:border-pine/40 hover:shadow-sm">
                    <p className="flex items-center justify-between text-sm font-medium">{title}<span aria-hidden className="text-muted">→</span></p>
                    <p className="num mt-1 text-xl font-semibold">{value}</p>
                    <p className="mt-1 text-xs text-muted">{text}</p>
                  </Link>
                ))}
              </div>

              {r.deduction_choice && d.unit && (
                <DeductionChoiceCard choice={r.deduction_choice} unitId={d.unit.id} rerun={{ kind: year >= thisYear ? 'forecast' : 'return', scenario: year >= thisYear ? 'forecast' : 'baseline' }}
                  onChanged={(x) => setJob(x.job.id)} />
              )}

              {r.reductions && (
                <div id="deductions-breakdown" className="scroll-mt-4">
                  <Card title="Deductions & exclusions" subtitle={`Why ${money(r.reductions.total)} of income isn’t taxed: everything between total income and federal taxable income. The Deductions page covers only the itemized-spending part.`}
                    actions={<Link className="btn-secondary btn-sm" to={path('tax/deductions')}>Deductions</Link>}>
                    <ReductionsBreakdown r={r.reductions} />
                  </Card>
                </div>
              )}

              <TaxChanges year={d.year} unit={d.unit.id} refreshKey={r.id} />

              <Card title="Where the money goes" subtitle="Income less income taxes and payroll taxes for the year.">
                <ChartFrame title="Income to after-tax" summary={steps.map((s) => `${s.label} ${money(s.value)}`).join(', ')} chart={<Waterfall steps={steps} />}
                  table={<table className="data-table"><tbody>{steps.map((s) => <tr key={s.label}><th scope="row">{s.label}</th><td className="text-right"><Money value={s.value} /></td></tr>)}</tbody></table>} />
              </Card>

              <Card title="Income by source" subtitle="What the forecast used. Expand a source to see each employer, business or property.">
                {r.income.length ? <IncomeBreakdown groups={r.income} total={r.combined.total_income} /> : <p className="text-sm text-muted">No income in this forecast.</p>}
              </Card>

              <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <Card title="Taxes: paid vs owed" subtitle="Dark bar is paid so far; light bar is expected by year end; the line is the tax.">
                  <div className="space-y-5">
                    <PaidBar label="Federal" paid={n(d.paid.federal_withholding) + n(d.paid.federal_estimated)} projected={n(fed.total_payments ?? n(fed.withholding) + n(fed.estimated_payments))} owed={n(fed.total_tax)} />
                    {nj && <PaidBar label="New Jersey" paid={n(d.paid.nj_withholding) + n(d.paid.nj_estimated)} projected={n(nj.total_payments ?? n(nj.withholding) + n(nj.estimated_payments))} owed={n(nj.total_tax)} />}
                  </div>
                  <table className="data-table mt-5">
                    <caption className="sr-only">Federal and New Jersey tax detail</caption>
                    <thead><tr><th /><th className="text-right">Federal</th>{nj && <th className="text-right">NJ</th>}</tr></thead>
                    <tbody>
                      <tr><th scope="row">Taxable income</th><td className="text-right"><Money value={fed.taxable_income} /></td>{nj && <td className="text-right"><Money value={nj.taxable_income} /></td>}</tr>
                      <tr><th scope="row">Total tax</th><td className="text-right"><Money value={fed.total_tax} /></td>{nj && <td className="text-right"><Money value={nj.total_tax} /></td>}</tr>
                      <tr><th scope="row">Withheld so far</th><td className="text-right"><Money value={d.paid.federal_withholding} /></td>{nj && <td className="text-right"><Money value={d.paid.nj_withholding} /></td>}</tr>
                      <tr><th scope="row">Withholding by year end</th><td className="text-right"><Money value={fed.withholding} /></td>{nj && <td className="text-right"><Money value={nj.withholding} /></td>}</tr>
                      <tr><th scope="row">Estimated payments made</th><td className="text-right"><Money value={d.paid.federal_estimated} /></td>{nj && <td className="text-right"><Money value={d.paid.nj_estimated} /></td>}</tr>
                      <tr><th scope="row">Balance due</th><td className="text-right"><Money value={fed.balance_due} /></td>{nj && <td className="text-right"><Money value={nj.balance_due} /></td>}</tr>
                      <tr><th scope="row">Refund</th><td className="text-right"><Money value={fed.refund} /></td>{nj && <td className="text-right"><Money value={nj.refund} /></td>}</tr>
                      {n(fed.penalty_estimate) > 0 && <tr><th scope="row">Underpayment penalty (est.)</th><td className="text-right text-negative"><Money value={fed.penalty_estimate} /></td>{nj && <td />}</tr>}
                    </tbody>
                  </table>
                  <p className="mt-2 text-xs text-muted">
                    {humanize(fed.deduction_type)} deduction <Money value={fed.deduction} />
                    {n(r.itemized.real_estate_tax) > 0 && <> · property tax <Money value={r.itemized.real_estate_tax} /></>}
                    {n(r.itemized.mortgage_interest) > 0 && <> · mortgage interest <Money value={r.itemized.mortgage_interest} /></>}
                    {n(r.itemized.state_local_income_tax) > 0 && <> · state income tax <Money value={r.itemized.state_local_income_tax} /></>}
                  </p>
                </Card>
                <Card title="Estimated payments" actions={<Link className="btn-secondary btn-sm" to={path(`tax/units/${d.unit.id}`)}>Plan payments</Link>}>
                  {d.paid.payments.length === 0 ? <p className="text-sm text-muted">No estimated payments recorded or planned. Use “Plan payments” to compute safe-harbor installments.</p> : (
                    <table className="data-table">
                      <thead><tr><th>Due</th><th>Payee</th><th className="text-right">Amount</th><th>Status</th></tr></thead>
                      <tbody>{d.paid.payments.map((p) => (
                        <tr key={p.id}><td>{date(p.due_on)}</td><td>{p.jurisdiction === 'US' ? 'IRS' : p.jurisdiction} {humanize(p.kind)}{p.installment ? ` Q${p.installment}` : ''}</td>
                          <td className="text-right"><Money value={p.amount} /></td><td><StatusBadge status={p.status === 'paid' ? 'completed' : 'pending'} label={p.status === 'paid' ? `Paid ${date(p.paid_on)}` : 'Planned'} /></td></tr>
                      ))}</tbody>
                    </table>
                  )}
                </Card>
              </div>

              <Card title="Through the year" subtitle="Actual paychecks, books and rentals by month; dashed lines continue regular paychecks to year end (bonuses and vests are not assumed).">
                <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                  <div>
                    <ChartFrame title="Cumulative wages and withholding" summary={`Wages ${money(series.at(-1)?.projWages ?? 0)} projected by December`}
                      chart={<LineChart labels={series.map((s) => s.label)} series={[
                        { label: 'Wages', values: series.map((s) => s.wages), color: color(0) },
                        { label: 'Wages projected', values: series.map((s) => s.projWages), color: color(0), dashed: true },
                        { label: 'All income', values: series.map((s) => s.income), color: color(2) },
                        { label: 'Withholding', values: series.map((s) => s.withholding), color: color(1) },
                        { label: 'Withholding projected', values: series.map((s) => s.projWithholding), color: color(1), dashed: true },
                      ]} />}
                      table={<table className="data-table"><thead><tr><th>Month</th><th className="text-right">Wages</th><th className="text-right">Projected</th><th className="text-right">All income</th><th className="text-right">Withholding</th></tr></thead>
                        <tbody>{series.map((s) => <tr key={s.label}><td>{s.label}</td><td className="text-right"><Money value={s.wages} /></td><td className="text-right"><Money value={s.projWages} /></td>
                          <td className="text-right"><Money value={s.income} /></td><td className="text-right"><Money value={s.withholding} /></td></tr>)}</tbody></table>} />
                    <Legend items={[{ label: 'Wages', color: color(0) }, { label: 'All income', color: color(2) }, { label: 'Withholding', color: color(1) }, { label: 'Projected', color: '#6b716c', dashed: true }]} />
                  </div>
                  <ChartFrame title="Monthly income by source" summary="Monthly gross wages, business profit and rental profit"
                    chart={<BarChart items={d.monthly.map((m, i) => ({ label: MONTHS[i] as string, value: n(m.wages) + n(m.business) + n(m.rentals) + n(m.projected_wages),
                      color: n(m.projected_wages) > 0 && !n(m.wages) ? '#a8c1b8' : undefined }))} />}
                    table={<table className="data-table"><thead><tr><th>Month</th><th className="text-right">Wages</th><th className="text-right">Net pay</th><th className="text-right">Business</th>
                      <th className="text-right">Rentals</th><th className="text-right">Projected wages</th></tr></thead>
                      <tbody>{d.monthly.map((m, i) => <tr key={m.month}><td>{MONTHS[i]}</td><td className="text-right"><Money value={m.wages} /></td><td className="text-right"><Money value={m.net_pay} /></td>
                        <td className="text-right"><Money value={m.business} /></td><td className="text-right"><Money value={m.rentals} /></td><td className="text-right"><Money value={m.projected_wages} /></td></tr>)}</tbody></table>} />
                </div>
              </Card>

              {hist.length > 0 && (
                <Card title="Year over year" subtitle="Latest calculation for each year.">
                  {hist.length > 1 && (
                    <>
                      <ChartFrame title="AGI and total tax by year" summary={hist.map((h) => `${h.year}: AGI ${money(h.agi)}, tax ${money(h.total_tax)}`).join('; ')}
                        chart={<LineChart labels={hist.map((h) => h.year)} series={[
                          { label: 'AGI', values: hist.map((h) => (h.agi === null ? null : n(h.agi))), color: color(0) },
                          { label: 'Total tax', values: hist.map((h) => (h.total_tax === null ? null : n(h.total_tax))), color: color(1) },
                          { label: 'Payroll gross', values: hist.map((h) => n(h.payroll_gross)), color: color(2), dashed: true },
                        ]} />}
                        table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">AGI</th><th className="text-right">Total tax</th><th className="text-right">Payroll gross</th></tr></thead>
                          <tbody>{hist.map((h) => <tr key={h.year}><td>{h.year}</td><td className="text-right"><Money value={h.agi} /></td><td className="text-right"><Money value={h.total_tax} /></td>
                            <td className="text-right"><Money value={h.payroll_gross} /></td></tr>)}</tbody></table>} />
                      <Legend items={[{ label: 'AGI', color: color(0) }, { label: 'Total tax', color: color(1) }, { label: 'Payroll gross (approved paychecks)', color: color(2), dashed: true }]} />
                    </>
                  )}
                  <div className="table-wrap mt-4">
                    <table className="data-table">
                      <thead><tr><th>Year</th><th className="text-right">AGI</th><th className="text-right">Federal</th><th className="text-right">NJ</th><th className="text-right">Effective</th>
                        <th className="text-right">Refund / (due)</th><th>Status</th></tr></thead>
                      <tbody>{[...hist].reverse().map((h) => (
                        <tr key={h.year}>
                          <td>{h.run_id ? <Link className="link" to={path(`tax/runs/${h.run_id}`)}>{h.year}</Link> : h.year}</td>
                          <td className="text-right"><Money value={h.agi} /></td><td className="text-right"><Money value={h.federal_tax} /></td><td className="text-right"><Money value={h.nj_tax} /></td>
                          <td className="num text-right">{h.effective_rate ? pct(h.effective_rate) : '—'}</td>
                          <td className="text-right">{h.run_id || h.filed ? <Money value={n(h.refund) - n(h.balance_due)} /> : '—'}</td>
                          <td>{h.status ? <StatusBadge status={h.status === 'filed' ? 'completed' : h.status} label={h.status === 'filed' ? (h.nj_filed ? 'Filed' : 'Filed (federal)') : undefined} /> : <span className="text-xs text-muted">No calculation</span>}</td>
                        </tr>
                      ))}</tbody>
                    </table>
                  </div>
                </Card>
              )}

              {(r.missing_inputs.length > 0 || r.assumptions.length > 0) && (
                <Card title="What's behind this estimate">
                  <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div>
                      <h3 className="mb-2 text-sm font-semibold">Needs your input ({r.missing_inputs.length})</h3>
                      {r.missing_inputs.length ? <ul className="list-disc space-y-1 pl-5 text-sm">{r.missing_inputs.map((m) => <li key={m}>{m}</li>)}</ul> : <p className="text-sm text-muted">Nothing missing.</p>}
                    </div>
                    <div>
                      <h3 className="mb-2 text-sm font-semibold">Assumptions ({r.assumptions.length})</h3>
                      <ul className="list-disc space-y-1 pl-5 text-sm text-ink-soft">{r.assumptions.map((a) => <li key={a}>{a}</li>)}</ul>
                    </div>
                  </div>
                </Card>
              )}
            </>
          );
        }}
      </Query>
    </div>
  );
}

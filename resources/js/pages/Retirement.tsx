import { useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, Money, Notice, PageHeader, Query, Stat } from '../components/ui';
import { CashFlowChart, ClaimTable, DollarToggle, IncomeBreakdown, SavingsChart, Section, SsSummary, Timeline, realize, type Dashboard, type PlanPerson, type Row } from '../components/retirement';
import { BUCKET_LABEL, RetirementWizard } from '../components/retirementWizard';
import { ForecastSummary } from '../components/forecastSummary';
import { money, pct, relative } from '../lib/format';

export default function Retirement() {
  const [params, setParams] = useSearchParams();
  const scenario = params.get('scenario') ?? undefined;
  const q = useWsQuery<Dashboard>(['retirement', scenario], 'planning/retirement', {
    query: { scenario },
    refetchInterval: (query) => { const r = (query.state.data as Dashboard | undefined)?.runs; return r && (r.deterministic_pending || r.montecarlo_pending || r.stress_pending) ? 4000 : false; },
  });
  const [wizard, setWizard] = useState<number | null>(null);
  return (
    <Query q={q}>
      {(d) => (
        <div className="space-y-6">
          <PageHeader eyebrow="Planning" title="Retirement"
            description="When you can retire, what you can spend, and how long your money lasts, year by year through the end of life, with taxes, Social Security and market risk."
            actions={<>
              {d.scenarios.length > 1 && (
                <label className="field"><span className="sr-only">Scenario</span>
                  <select value={d.scenario?.id ?? ''} onChange={(e) => setParams(e.target.value ? { scenario: e.target.value } : {})}>{d.scenarios.map((s) => <option key={s.id} value={s.id}>{s.name}{s.is_baseline ? ' (baseline)' : ''}</option>)}</select></label>
              )}
              {!d.setup_needed && <button className="btn-primary" onClick={() => setWizard(0)}>Update plan</button>}
            </>} />
          {d.setup_needed ? <GetStarted onStart={() => setWizard(0)} d={d} /> : <PlanView d={d} openWizard={setWizard} />}
          <PayNow d={d} />
          <RetirementWizard data={d} open={wizard !== null} startStep={wizard ?? 0} onClose={() => setWizard(null)} onSaved={() => void q.refetch()} />
        </div>
      )}
    </Query>
  );
}

function PayNow({ d }: { d: Dashboard }) {
  const earners = d.household.filter((h) => h.pay && h.pay.gross > 0);
  if (!earners.length) return null;
  return (
    <Card title="Pay today" subtitle="From approved paychecks; the plan and every forecast that follows it use these unless you enter different pay in the plan">
      <div className="table-wrap">
        <table className="data-table text-sm">
          <thead><tr><th>Person</th><th className="text-right">Base</th><th className="text-right">Bonus</th><th className="text-right">Stock vesting</th><th className="text-right">Total</th>
            <th className="text-right">Take-home</th><th className="text-right">401(k)</th><th className="text-right">Employer match</th></tr></thead>
          <tbody>{earners.map((h) => {
            const p = h.pay!;
            const override = d.people.find((x) => x.id === h.id && Math.round(x.salary) !== Math.round(p.base));
            return (
              <tr key={h.id}>
                <td>{h.name}<span className="block text-xs text-muted">{p.employers.join(', ')}{p.as_of ? ` · through ${p.as_of}` : ''}</span></td>
                <td className="text-right"><Money value={p.base} />{override && <span className="block text-xs text-muted">Plan uses {money(override.salary)}</span>}</td>
                <td className="text-right"><Money value={p.bonus} /></td><td className="text-right"><Money value={p.equity} /></td><td className="text-right font-semibold"><Money value={p.gross} /></td>
                <td className="text-right"><Money value={p.take_home} /></td><td className="text-right"><Money value={p.pretax_401k + p.roth_401k} /></td><td className="text-right"><Money value={p.employer_match} /></td>
              </tr>
            );
          })}</tbody>
        </table>
      </div>
      <ul className="mt-2 space-y-0.5 text-xs text-muted">{earners.map((h) => <li key={h.id}>{h.name.split(' ')[0]}: {h.pay!.basis.join('; ')}.</li>)}</ul>
      {d.household.some((h) => (h.age ?? 0) >= 18 && !(h.pay && h.pay.gross > 0)) && <p className="mt-1 text-xs text-muted">No paychecks on file for {d.household.filter((h) => (h.age ?? 0) >= 18 && !(h.pay && h.pay.gross > 0)).map((h) => h.name.split(' ')[0]).join(', ')}; enter pay in the plan if they work.</p>}
    </Card>
  );
}

function GetStarted({ onStart, d }: { onStart: () => void; d: Dashboard }) {
  const steps = [
    ['People', 'Birth dates, when each of you wants to retire, and how long to plan for.'],
    ['Social Security', 'Paste your earnings record from ssa.gov; we calculate your benefit and compare claiming ages 62-70.'],
    ['Spending', `Start from your actual burn rate${d.spending?.monthly_average ? ` (about ${money(d.spending.monthly_average)}/month)` : ''}, then set retirement spending and healthcare.`],
    ['Income & windfalls', 'Pensions, part-time work, inheritances, business sales, college and other big expenses.'],
    ['Savings & investing', `Your ${d.accounts.length} accounts, contributions, inflation and market outlook.`],
    ['Review & run', 'A year-by-year projection to the end of life plus 1,000 market simulations.'],
  ];
  return (
    <Card title="Build your retirement plan" subtitle="About ten minutes. You can change anything later.">
      <ol className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {steps.map(([t, s], i) => (
          <li key={t} className="rounded-xl border border-line p-4"><p className="text-xs text-muted">Step {i + 1}</p><p className="font-semibold">{t}</p><p className="mt-1 text-sm text-ink-soft">{s}</p></li>
        ))}
      </ol>
      <div className="mt-5 flex justify-end"><button className="btn-primary" onClick={onStart}>Start</button></div>
    </Card>
  );
}

function PlanView({ d, openWizard }: { d: Dashboard; openWizard: (step: number) => void }) {
  const { path } = useWorkspace();
  const [real, setReal] = useState(true);
  const [showYears, setShowYears] = useState(false);
  const run = useCommand<{ id: string; kind: string }, unknown>((b) => `planning/scenarios/${b.id}/runs`);
  const det = d.runs.deterministic?.summary?.milestones ? d.runs.deterministic : null;
  const legacyRun = !!d.runs.deterministic && !det;
  const mc = d.runs.montecarlo;
  const stress = d.runs.stress;
  const years = det?.years ?? [];
  const s = det?.summary;
  const pending = !!(d.runs.deterministic_pending || d.runs.montecarlo_pending);
  const rerun = () => { for (const kind of ['deterministic', 'montecarlo']) run.mutate({ id: d.scenario!.id, kind }); };
  const divs = useWsQuery<{ tax_buckets: { key: string; value: number; forecast_1y: number }[] }>(['retirement-dividend-yield'], 'portfolio/dividends', { retry: false, staleTime: 3600_000 });
  const taxable = divs.data?.tax_buckets.find((b) => b.key === 'taxable');
  const taxableYield = taxable && taxable.value > 0 ? taxable.forecast_1y / taxable.value : null;
  const first = (p: PlanPerson) => p.name.split(' ')[0];
  const success = mc?.summary.probability_success;
  const lasts = s ? (s.funded_through_end_of_life ? 'Whole plan' : `Until ${s.money_lasts_through}`) : '—';
  return (
    <div className="space-y-6">
      {pending && <Notice>Running the projection{d.runs.montecarlo_pending ? ' and market simulations' : ''}… results refresh automatically.</Notice>}
      {!pending && (det?.stale || mc?.stale) && <Notice tone="warning">Your plan changed since these results were calculated. <button className="link" onClick={rerun}>Re-run now</button></Notice>}
      {!det && !pending && <Notice>{legacyRun ? 'The last projection predates the retirement overview.' : 'No projection yet.'} <button className="link" onClick={rerun}>Run it now</button></Notice>}
      <FormError error={run.error} />
      {s && (
        <>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
            <Stat label="Retirement" value={String(s.retirement_year)} hint={d.people.map((p) => `${first(p)} at ${p.retire_age}`).join(' · ')} />
            <Stat label="Chance of success" value={success != null ? pct(success, 0) : '—'} tone={success == null ? 'neutral' : success >= 0.85 ? 'positive' : success >= 0.7 ? 'neutral' : 'negative'}
              hint={mc ? `${mc.paths ?? 1000} market simulations; 75-90% is a common target` : 'Monte Carlo not run'} />
            <Stat label="Money lasts" value={lasts} tone={s.funded_through_end_of_life ? 'positive' : 'negative'}
              hint={`${s.funded_through_end_of_life ? 'To end of plan: ' : 'Ages '}${d.people.map((p) => `${first(p)} ${s.money_lasts_ages[p.id]}`).join(' · ')}`} />
            <Stat label="Retirement spending" value={s.at_retirement ? `${money(s.at_retirement.spending_real, { compact: true })}/yr` : '—'}
              hint={s.sustainable_spending_real != null ? `Living costs the plan can sustain: ${money(s.sustainable_spending_real, { compact: true })}${s.sustainable_spending_capped ? '+' : ''} vs ${money(s.planned_spending_real, { compact: true })} planned` : "Today's dollars"} />
            <Stat label="Left at end of plan" value={money(s.legacy_after_tax_real, { compact: true })} hint="After heirs' income tax on pre-tax accounts; today's dollars" />
          </div>

          <Card title="Savings through the end of life" actions={<DollarToggle real={real} onChange={setReal} />}>
            <SavingsChart years={years} mc={mc?.years ?? null} people={d.people} real={real} />
            {s.first_shortfall_year && <Notice tone="danger">In {s.first_shortfall_year} savings can no longer cover spending and taxes. Try retiring later, spending less, or see what the plan supports below.</Notice>}
          </Card>

          <div className="grid grid-cols-1 gap-6 xl:grid-cols-5">
            <Card title="Life events" className="xl:col-span-2" actions={<button className="btn-ghost btn-sm" onClick={() => openWizard(3)}>Add windfalls & expenses</button>}>
              <Timeline milestones={s.milestones} people={d.people} years={years} />
            </Card>
            <Card title="Cash flow" className="xl:col-span-3" actions={<DollarToggle real={real} onChange={setReal} />}>
              <CashFlowChart years={years} real={real} people={d.people} taxableYield={taxableYield} />
              <IncomeBreakdown years={years} real={real} people={d.people} taxableYield={taxableYield} retireYear={s.retirement_year} />
            </Card>
          </div>

          <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <BurnRate d={d} openWizard={openWizard} />
            <WhenCanIRetire d={d} />
          </div>
        </>
      )}

      <ForecastSummary scenarioId={d.scenario?.id} />

      <Section title="Social Security" aside={<button className="btn-ghost btn-sm" onClick={() => openWizard(1)}>Update earnings or claiming age</button>}>
        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
          {d.people.map((p) => (
            <Card key={p.id} title={p.name} subtitle={p.no_social_security ? 'Not covered by Social Security' : `Starts at ${p.ss_claim_age}${p.birth_date ? ` (${Number(p.birth_date.slice(0, 4)) + Math.ceil(p.ss_claim_age)})` : ''}`}>
              {p.ss_pia_override != null && <p className="mb-2 text-xs text-muted">Scenario override: PIA {money(p.ss_pia_override)}/month.</p>}
              {p.social_security && p.social_security.pia > 0 ? (
                <div className="space-y-4">
                  <SsSummary ss={p.social_security} />
                  <ClaimTable ss={p.social_security} birthYear={p.social_security.birth_year} deathAge={p.death_age} chosen={p.ss_claim_age} />
                </div>
              ) : !p.no_social_security && (p.ss_pia_override != null
                ? <p className="text-sm text-ink-soft">The scenario uses the PIA above. <button className="link" onClick={() => openWizard(1)}>Add the earnings record</button> to calculate it and compare claiming ages.</p>
                : <Notice tone="warning">No Social Security estimate yet. <button className="link" onClick={() => openWizard(1)}>Add the earnings record</button> — without it the plan assumes no benefit.</Notice>)}
            </Card>
          ))}
        </div>
      </Section>

      {det && det.issues.length > 0 && (
        <details className="card card-pad">
          <summary className="cursor-pointer text-sm font-medium">Assumptions and notes ({det.issues.length})</summary>
          <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-ink-soft">{det.issues.map((i, k) => <li key={k}>{i.year ? `${i.year}: ` : ''}{i.message}</li>)}</ul>
        </details>
      )}

      {years.length > 0 && (
        <Card title="Year by year" actions={<div className="flex items-center gap-3"><DollarToggle real={real} onChange={setReal} /><button className="btn-secondary btn-sm" aria-expanded={showYears} onClick={() => setShowYears((v) => !v)}>{showYears ? 'Hide' : 'Show'}</button></div>}>
          {showYears ? <YearTable years={years} people={d.people} real={real} /> : <p className="text-sm text-muted">{years.length} years from {years[0]!.year} to {years[years.length - 1]!.year}: income, spending, taxes, withdrawals and balances.</p>}
        </Card>
      )}

      <Card title="Stress tests" subtitle="How the plan holds up to bad markets, high inflation, lost income or an early death."
        actions={<button className="btn-secondary btn-sm" disabled={!!d.runs.stress_pending} onClick={() => run.mutate({ id: d.scenario!.id, kind: 'stress' })}>{d.runs.stress_pending ? 'Running…' : stress ? 'Re-run' : 'Run stress tests'}</button>}>
        {stress ? (
          <div className="table-wrap">
            <table className="data-table">
              <thead><tr><th>What if</th><th className="text-right">Change in ending net worth</th><th>Money runs out</th><th className="text-right">Lowest savings</th></tr></thead>
              <tbody>{stress.summary.scenarios.map((x) => (
                <tr key={x.scenario}><td>{x.label}</td><td className="text-right"><Money value={x.delta_vs_base} sign /></td><td className="num">{x.first_shortfall_year ?? 'Never'}</td><td className="text-right"><Money value={x.min_liquid} /></td></tr>
              ))}</tbody>
            </table>
            <p className="mt-2 text-xs text-muted">Future dollars, {relative(stress.created_at)}.</p>
          </div>
        ) : <p className="text-sm text-muted">Not run yet.</p>}
      </Card>

      <p className="text-sm text-muted">
        Compare alternatives (retire earlier, sell a house, different claiming ages) on <Link className="link" to={path('planning/scenarios')}>Scenarios & goals</Link>.
        Projections use the stated assumptions; they are estimates, not guarantees. {det && <>Last run {relative(det.created_at)}.</>}
      </p>
    </div>
  );
}

function BurnRate({ d, openWizard }: { d: Dashboard; openWizard: (step: number) => void }) {
  const b = d.spending;
  const s = d.runs.deterministic?.summary;
  const a = (d.scenario?.assumptions ?? {}) as Record<string, number>;
  const planned = (a.essential_spending ?? 0) + (a.discretionary_spending ?? 0);
  const at = s?.at_retirement;
  return (
    <Card title="Burn rate" actions={<button className="btn-ghost btn-sm" onClick={() => openWizard(2)}>Adjust spending</button>}>
      <div className="grid grid-cols-2 gap-4">
        <div><p className="text-xs text-muted">{b && b.complete_months ? `Actual spending (last ${b.complete_months} full months)` : 'Actual spending'}</p><p className="text-lg font-semibold">{b && b.complete_months ? <><Money value={b.monthly_average} />/mo</> : 'No transactions yet'}</p>
          {b && b.complete_months > 0 && <p className="text-xs text-muted"><Money value={b.annualized} /> a year, excluding mortgage and loans</p>}</div>
        <div><p className="text-xs text-muted">Plan assumes today</p><p className="text-lg font-semibold"><Money value={planned / 12} />/mo</p>
          <p className="text-xs text-muted"><Money value={a.essential_spending} /> essential + <Money value={a.discretionary_spending} /> discretionary / yr</p></div>
      </div>
      {at && (
        <div className="mt-4">
          <p className="text-sm font-medium">First full year of retirement ({at.year}), today's dollars</p>
          <dl className="mt-2 grid grid-cols-2 gap-x-6 gap-y-1 text-sm">
            <dt className="text-muted">Spending incl. healthcare & debts</dt><dd className="text-right"><Money value={at.spending_real} /></dd>
            <dt className="text-muted">Income taxes</dt><dd className="text-right"><Money value={at.tax_real} /></dd>
            <dt className="text-muted">Social Security, pensions & other income</dt><dd className="text-right"><Money value={at.guaranteed_income_real} /></dd>
            <dt className="font-medium">Drawn from savings</dt><dd className="text-right font-medium"><Money value={at.portfolio_draw_real} /></dd>
            <dt className="text-muted">Withdrawal rate</dt><dd className="text-right">{pct(at.withdrawal_rate, 1)}</dd>
          </dl>
          <p className="mt-2 text-xs text-muted">A withdrawal rate near 4% has historically lasted 30 years; above 5-6% needs a closer look.</p>
        </div>
      )}
      {b && b.by_category.length > 0 && (
        <details className="mt-3"><summary className="cursor-pointer text-xs text-ink-soft">Spending by category</summary>
          <ul className="mt-2 space-y-1 text-xs">{b.by_category.slice(0, 15).map((c) => <li key={c.category} className="flex justify-between"><span>{c.category}</span><Money value={c.monthly} /></li>)}</ul>
          <p className="mt-2 text-xs text-muted">{b.exclusions}</p></details>
      )}
    </Card>
  );
}

function WhenCanIRetire({ d }: { d: Dashboard }) {
  const s = d.runs.deterministic?.summary;
  const opts = s?.retirement_options ?? [];
  if (!s) return null;
  return (
    <Card title="When can I retire?" subtitle="The same plan with everyone retiring earlier or later.">
      {opts.length === 0 ? <p className="text-sm text-muted">Everyone in the plan has already retired.</p> : (
        <>
          {s.earliest_retirement
            ? <p className="mb-3 text-sm">Earliest retirement that lasts through the end of the plan: <strong>{d.people.filter((p) => s.earliest_retirement!.retire_ages[p.id] != null).map((p) => `${p.name.split(' ')[0]} at ${s.earliest_retirement!.retire_ages[p.id]}`).join(', ')}</strong>.</p>
            : <p className="mb-3 text-sm text-warning">None of these dates lasts through the end of the plan at the current spending.</p>}
          <div className="table-wrap">
            <table className="data-table">
              <thead><tr><th>Retire</th><th>Money lasts</th><th className="text-right">Savings at end (today's $)</th></tr></thead>
              <tbody>{opts.map((o) => (
                <tr key={o.shift} className={o.shift === 0 ? 'bg-pine-tint/40' : undefined}>
                  <td>{d.people.filter((p) => o.retire_ages[p.id] != null).map((p) => `${p.name.split(' ')[0]} ${o.retire_ages[p.id]}`).join(' · ')} <span className="text-xs text-muted">({Math.max(...Object.values(o.retire_years))})</span>{o.shift === 0 && <span className="badge ml-2 bg-pine-tint text-pine">Plan</span>}</td>
                  <td className={o.first_shortfall_year ? 'text-negative' : 'text-positive'}>{o.first_shortfall_year ? `Runs out ${o.first_shortfall_year}` : 'Through end of plan'}</td>
                  <td className="text-right"><Money value={o.ending_liquid_real} /></td>
                </tr>
              ))}</tbody>
            </table>
          </div>
        </>
      )}
    </Card>
  );
}

function YearTable({ years, people, real }: { years: Row[]; people: PlanPerson[]; real: boolean }) {
  const v = (r: Row, x: number) => realize(x, r, real);
  return (
    <div className="table-wrap max-h-[32rem] overflow-y-auto">
      <table className="data-table text-sm">
        <caption className="sr-only">Projection by year</caption>
        <thead className="sticky top-0 bg-surface"><tr><th>Year</th>{people.map((p) => <th key={p.id}>{p.name.split(' ')[0]}</th>)}<th className="text-right">Paychecks</th><th className="text-right">Social Security</th>
          <th className="text-right">Other income</th><th className="text-right">Spending</th><th className="text-right">Taxes</th><th className="text-right">From savings</th><th className="text-right">Savings</th><th className="text-right">Net worth</th><th>Events</th></tr></thead>
        <tbody>{years.map((r) => (
          <tr key={r.year} className={r.shortfall > 0.5 ? 'bg-negative/10' : undefined}>
            <td className="num">{r.year}</td>
            {people.map((p) => <td key={p.id} className="num text-xs">{r.ages[p.id] ?? '—'}{r.retired?.[p.id] === false ? ' ·w' : ''}</td>)}
            <td className="text-right"><Money value={v(r, r.wages)} /></td><td className="text-right"><Money value={v(r, r.social_security)} /></td>
            <td className="text-right"><Money value={v(r, r.pensions + r.other_income + r.windfalls)} /></td><td className="text-right"><Money value={v(r, r.spending_total)} /></td>
            <td className="text-right"><Money value={v(r, r.total_tax + r.payroll_tax)} /></td><td className="text-right"><Money value={v(r, Object.values(r.withdrawals ?? {}).reduce((a, b) => a + b, 0) + r.rmd)} /></td>
            <td className="text-right"><Money value={v(r, r.ending_liquid)} /></td><td className="text-right"><Money value={v(r, r.net_worth)} /></td>
            <td className="text-xs">{(r.events ?? []).join('; ')}</td>
          </tr>
        ))}</tbody>
      </table>
      <p className="mt-2 text-xs text-muted">·w = still working. Savings by type in the last year: {Object.entries(years[years.length - 1]?.buckets ?? {}).filter(([, x]) => x > 0).map(([k, x]) => `${BUCKET_LABEL[k] ?? k} ${money(v(years[years.length - 1]!, x))}`).join(', ') || '—'}.</p>
    </div>
  );
}

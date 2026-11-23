import { useState, type ReactNode } from 'react';
import { ChartFrame, LineChart, StackedBarChart, color } from './charts';
import { Money } from './ui';
import { money, pct } from '../lib/format';

export interface ClaimOption { age: number; factor: number; monthly: number; annual: number }
export interface SsEstimate {
  method: 'earnings' | 'statement' | 'projection_only' | 'none'; birth_year: number; eligibility_year: number; indexing_year: number;
  fra: { months: number; label: string; year: number }; aime: number; bend_points: [number, number]; formula: number[]; computed_pia: number; pia: number;
  statement_pia: number | null; statement_difference: number | null; credits: number; insured: boolean; years_counted: number; zero_years: number; missing_years: number[];
  claim_options: ClaimOption[]; years: { year: number; earnings: number; source: string; capped: boolean; index_factor: number; indexed: number; counted: boolean }[];
  assumptions: string[]; sources: string[]; colas: { year: number; cola: number | null }[];
}
export interface PayInfo { base: number; bonus: number; equity: number; gross: number; take_home: number; pretax_401k: number; roth_401k: number; employer_match: number; frequency: string | null; as_of: string | null; employers: string[]; basis: string[] }
export interface HouseholdPerson { id: string; name: string; birth_date: string | null; age: number | null; edit_version: number; life_expectancy_age: number | null; scope_id: string; w2_earnings: Record<string, number>; pay?: PayInfo }
export interface Pension { annual: number; start_age: number; cola: number; survivor_pct: number }
export interface PlanPerson extends HouseholdPerson {
  retire_age: number; retire_year: number | null; death_age: number; ss_claim_age: number; ss_pia_override: number | null; no_social_security: boolean;
  pension: Pension | null; salary: number; bonus: number; social_security: SsEstimate | null;
  ss_profile: { id: string; edit_version: number; earnings: Record<string, number>; statement_pia: string | null; statement_date: string | null; future_earnings: string | null; source: string } | null;
}
export interface Row {
  year: number; ages: Record<string, number | null>; retired: Record<string, boolean>; wages: number; social_security: number; pensions: number; other_income: number; windfalls: number;
  withdrawals: Record<string, number>; spending_total: number; essential_spending: number; discretionary_spending: number; healthcare: number; debt_service: number; event_expenses: number;
  property_costs: number; total_tax: number; payroll_tax: number; contributions: number; rmd: number; ending_liquid: number; net_worth: number; deflator: number; events: string[];
  shortfall: number; withdrawal_rate: number; buckets: Record<string, number>; legacy_after_tax: number; investment_return: number;
}
export interface McRow { year: number; liquid: Record<string, number>; net_worth: Record<string, number>; prob_shortfall_by_year: number }
export interface Milestone { year: number; kind: string; label: string; person: string | null }
export interface RetireOption { shift: number; retire_ages: Record<string, number>; retire_years: Record<string, number>; first_shortfall_year: number | null; ending_net_worth_real: number; ending_liquid_real: number }
export interface DetSummary {
  ending_net_worth: number; ending_net_worth_real: number; first_shortfall_year: number | null; legacy_after_tax: number; legacy_after_tax_real: number; total_taxes: number;
  retirement_options: RetireOption[]; earliest_retirement: RetireOption | null; sustainable_spending_real: number | null; sustainable_spending_capped: boolean; planned_spending_real: number;
  milestones: Milestone[]; retirement_year: number; money_lasts_through: number; money_lasts_ages: Record<string, number>; funded_through_end_of_life: boolean;
  at_retirement: { year: number; spending_real: number; tax_real: number; guaranteed_income_real: number; portfolio_draw_real: number; withdrawal_rate: number } | null;
  sensitivity: { driver: string; ending_net_worth_delta: number }[];
}
export interface Run<S, Y> { id: string; created_at: string; summary: S; years: Y[] | null; issues: { code: string; message: string; year?: number }[]; paths: number | null; stale: boolean }
export interface McSummary { probability_success: number; probability_essential_covered: number; median_first_shortfall_year: number | null; ending_net_worth: Record<string, number> }
export interface StressSummary { base_ending_net_worth: number; scenarios: { scenario: string; label: string; ending_net_worth: number; delta_vs_base: number; first_shortfall_year: number | null; min_liquid: number }[] }
export interface Spending {
  from: string; to: string; complete_months: number; monthly_average: number; annualized: number; by_category: { category: string; monthly: number }[];
  by_month: Record<string, number>; excluded_one_offs: { amount: number }[]; excluded_categories: Record<string, number>; source: string; exclusions: string;
}
export interface Account { id: string; name: string; kind: string; bucket: string; owner_person_id: string | null; balance: number | null; payroll_contribution: number; payroll_match?: number }
export interface PlanEvent { kind: string; label?: string; amount: number; year?: number; age?: number; person?: string; repeat_years?: number; tax?: string; today_dollars?: boolean }
export interface Dashboard {
  today: string; setup_needed: boolean; household: HouseholdPerson[]; spending: Spending | null; accounts: Account[]; scenarios: { id: string; name: string; is_baseline: boolean }[];
  plan: { id: string; name: string; start_year: number; horizon_year: number; participant_person_ids: string[]; edit_version: number; scope_id: string } | null;
  scenario: { id: string; name: string; edit_version: number; assumptions: Record<string, unknown>; events: PlanEvent[]; strategy: Record<string, unknown>; people: Record<string, unknown>[]; updated_at: string } | null;
  people: PlanPerson[];
  runs: {
    deterministic?: Run<DetSummary, Row> | null; montecarlo?: Run<McSummary, McRow> | null; stress?: Run<StressSummary, never> | null;
    deterministic_pending?: { id: string } | null; montecarlo_pending?: { id: string } | null; stress_pending?: { id: string } | null;
  };
}

export const EVENT_KINDS: { id: string; label: string; inflow: boolean; tax: string }[] = [
  { id: 'inheritance', label: 'Inheritance', inflow: true, tax: 'none' },
  { id: 'windfall', label: 'Windfall (bonus, settlement, gift received)', inflow: true, tax: 'ordinary' },
  { id: 'equity_exit', label: 'Sale of a business or private stock', inflow: true, tax: 'qualified' },
  { id: 'property_sale', label: 'Property sale proceeds', inflow: true, tax: 'qualified' },
  { id: 'expense', label: 'Large purchase (car, renovation, wedding)', inflow: false, tax: 'none' },
  { id: 'education', label: 'College / education (529 first)', inflow: false, tax: 'none' },
  { id: 'gift', label: 'Gift to family or charity', inflow: false, tax: 'none' },
];

/** Converts nominal (future) dollars to today's dollars using the projection's own inflation path. */
export const realize = (v: number | null | undefined, r: { deflator: number }, real: boolean) => (v == null ? null : real ? v / (r.deflator || 1) : v);

export function DollarToggle({ real, onChange }: { real: boolean; onChange: (v: boolean) => void }) {
  return (
    <div role="radiogroup" aria-label="Dollar basis" className="inline-flex rounded-lg border border-line p-0.5 text-sm">
      {[{ v: true, l: "Today's dollars" }, { v: false, l: 'Future dollars' }].map((o) => (
        <button key={o.l} role="radio" aria-checked={real === o.v} className={`rounded-md px-3 py-1 ${real === o.v ? 'bg-pine text-white' : 'text-ink-soft hover:bg-sunken'}`} onClick={() => onChange(o.v)}>{o.l}</button>
      ))}
    </div>
  );
}

const agesLabel = (r: Row, people: PlanPerson[]) => people.map((p) => (r.ages[p.id] != null ? `${p.name.split(' ')[0]} ${r.ages[p.id]}` : null)).filter(Boolean).join(' · ');

/** Liquid savings through the end of the plan: projection, Monte Carlo median and the 10th-90th percentile range. */
export function SavingsChart({ years, mc, people, real }: { years: Row[]; mc: McRow[] | null; people: PlanPerson[]; real: boolean }) {
  const byYear = new Map((mc ?? []).map((m) => [m.year, m]));
  const defl = new Map(years.map((r) => [r.year, r]));
  const mcVal = (y: number, k: string) => { const m = byYear.get(y); const r = defl.get(y); return m && r ? realize(m.liquid[k], r, real) : null; };
  const retire = Math.max(...people.map((p) => p.retire_year ?? 0));
  return (
    <ChartFrame
      title={`Savings (cash and investments) through ${years[years.length - 1]?.year ?? ''}${real ? " · today's dollars" : ''}`}
      summary={`Projected liquid savings by year. Retirement in ${retire}.`}
      chart={<>
        <LineChart labels={years.map((r) => r.year)} height={280}
          series={[
            { label: 'Projection (expected returns)', values: years.map((r) => realize(r.ending_liquid, r, real)), color: color(0) },
            ...(mc ? [{ label: 'Monte Carlo median', values: years.map((r) => mcVal(r.year, 'p50')), color: color(1), dashed: true }] : []),
            { label: 'Net worth incl. homes', values: years.map((r) => realize(r.net_worth, r, real)), color: color(2), dashed: true },
          ]}
          band={mc ? { low: years.map((r) => mcVal(r.year, 'p10')), high: years.map((r) => mcVal(r.year, 'p90')), label: '10th-90th percentile' } : undefined} />
        <Legend items={[['Projection', color(0)], ...(mc ? [['Monte Carlo median', color(1)], ['Range: 9 in 10 simulations', '#a8823a55']] as [string, string][] : []), ['Net worth incl. homes', color(2)]]} />
      </>}
      table={
        <table className="data-table">
          <thead><tr><th>Year</th><th>Ages</th><th className="text-right">Savings</th>{mc && <><th className="text-right">Low (10th)</th><th className="text-right">Median</th><th className="text-right">High (90th)</th></>}<th className="text-right">Net worth</th></tr></thead>
          <tbody>{years.map((r) => (
            <tr key={r.year}><td className="num">{r.year}</td><td className="text-xs">{agesLabel(r, people)}</td><td className="text-right"><Money value={realize(r.ending_liquid, r, real)} /></td>
              {mc && <><td className="text-right"><Money value={mcVal(r.year, 'p10')} /></td><td className="text-right"><Money value={mcVal(r.year, 'p50')} /></td><td className="text-right"><Money value={mcVal(r.year, 'p90')} /></td></>}
              <td className="text-right"><Money value={realize(r.net_worth, r, real)} /></td></tr>
          ))}</tbody>
        </table>
      } />
  );
}

export function Legend({ items }: { items: [string, string][] }) {
  return <ul className="mt-2 flex flex-wrap gap-4 text-xs text-ink-soft">{items.map(([l, c]) => <li key={l} className="flex items-center gap-1.5"><span className="inline-block h-2.5 w-2.5 rounded-sm" style={{ background: c }} />{l}</li>)}</ul>;
}

/** Where each year's spending comes from: paychecks, Social Security, pensions, other income, windfalls and savings. */
export function CashFlowChart({ years, real, people }: { years: Row[]; real: boolean; people: PlanPerson[] }) {
  const v = (r: Row, x: number) => realize(x, r, real) ?? 0;
  const draw = (r: Row) => Object.values(r.withdrawals ?? {}).reduce((a, b) => a + b, 0) + r.rmd;
  const series = [
    { label: 'Paychecks', values: years.map((r) => v(r, r.wages)), color: color(0) },
    { label: 'Social Security', values: years.map((r) => v(r, r.social_security)), color: color(2) },
    { label: 'Pensions & other income', values: years.map((r) => v(r, r.pensions + r.other_income)), color: color(4) },
    { label: 'Windfalls & sales', values: years.map((r) => v(r, r.windfalls)), color: color(5) },
    { label: 'From savings', values: years.map((r) => v(r, draw(r))), color: color(1) },
  ];
  return (
    <ChartFrame title={`Income sources by year${real ? " · today's dollars" : ''}`} summary="Stacked annual income by source."
      chart={<><StackedBarChart labels={years.map((r) => r.year)} series={series} height={260} /><Legend items={series.map((s) => [s.label, s.color])} /></>}
      table={
        <table className="data-table">
          <thead><tr><th>Year</th><th>Ages</th>{series.map((s) => <th key={s.label} className="text-right">{s.label}</th>)}<th className="text-right">Spending</th><th className="text-right">Taxes</th></tr></thead>
          <tbody>{years.map((r, i) => (
            <tr key={r.year}><td className="num">{r.year}</td><td className="text-xs">{agesLabel(r, people)}</td>{series.map((s) => <td key={s.label} className="text-right"><Money value={s.values[i]} /></td>)}
              <td className="text-right"><Money value={v(r, r.spending_total)} /></td><td className="text-right"><Money value={v(r, r.total_tax + r.payroll_tax)} /></td></tr>
          ))}</tbody>
        </table>
      } />
  );
}

const KIND_ICON: Record<string, string> = { retire: '☀', social_security: '$', medicare: '+', rmd: '⇣', end_of_plan: '◦', event: '★', shortfall: '!' };

/** Life events in order, with each participant's age. */
export function Timeline({ milestones, people, years }: { milestones: { year: number; kind: string; label: string }[]; people: PlanPerson[]; years: Row[] }) {
  const [all, setAll] = useState(false);
  const byYear = new Map(years.map((r) => [r.year, r]));
  const list = all ? milestones : milestones.slice(0, 14);
  return (
    <div>
      <ol className="relative space-y-3 border-l border-line pl-5">
        {list.map((m, i) => {
          const r = byYear.get(m.year);
          return (
            <li key={`${m.year}-${i}`} className="relative">
              <span aria-hidden className={`absolute -left-[1.85rem] flex h-5 w-5 items-center justify-center rounded-full text-[10px] ${m.kind === 'shortfall' ? 'bg-negative text-white' : m.kind === 'retire' ? 'bg-gold text-white' : 'bg-pine-tint text-pine'}`}>{KIND_ICON[m.kind] ?? '•'}</span>
              <p className="text-sm"><span className="num font-semibold">{m.year}</span> · {m.label}</p>
              {r && <p className="text-xs text-muted">{agesLabel(r, people)}</p>}
            </li>
          );
        })}
      </ol>
      {milestones.length > 14 && <button className="btn-ghost btn-sm mt-2" onClick={() => setAll((v) => !v)}>{all ? 'Show fewer' : `Show all ${milestones.length}`}</button>}
    </div>
  );
}

/** Claiming-age comparison: monthly benefit and lifetime total to the planning age, in today's dollars. */
export function ClaimTable({ ss, birthYear, deathAge, chosen, onPick }: { ss: SsEstimate; birthYear: number; deathAge: number; chosen: number; onPick?: (age: number) => void }) {
  const lifetime = (o: ClaimOption) => o.monthly * 12 * Math.max(0, deathAge - o.age + 1);
  const best = ss.claim_options.reduce((a, b) => (lifetime(b) > lifetime(a) ? b : a), ss.claim_options[0]!);
  return (
    <div className="table-wrap">
      <table className="data-table">
        <caption className="sr-only">Social Security by claiming age</caption>
        <thead><tr><th>Start at</th><th>Year</th><th className="text-right">Monthly</th><th className="text-right">% of PIA</th><th className="text-right">Total to age {deathAge}</th>{onPick && <th />}</tr></thead>
        <tbody>{ss.claim_options.map((o) => (
          <tr key={o.age} className={o.age === Math.round(chosen) ? 'bg-pine-tint/40' : undefined}>
            <td>{o.age}{o.age * 12 === ss.fra.months ? ' (full retirement age)' : ''}{o.age === best.age ? <span className="badge ml-2 bg-gold-tint text-gold">Most lifetime</span> : null}</td>
            <td className="num">{birthYear + o.age}</td>
            <td className="text-right"><Money value={o.monthly} /></td>
            <td className="num text-right">{pct(o.factor, 0)}</td>
            <td className="text-right"><Money value={lifetime(o)} /></td>
            {onPick && <td className="text-right">{o.age === Math.round(chosen) ? <span className="text-xs text-muted">Chosen</span> : <button className="btn-ghost btn-sm" onClick={() => onPick(o.age)}>Choose</button>}</td>}
          </tr>
        ))}</tbody>
      </table>
      <p className="mt-2 text-xs text-muted">Today's dollars; benefits rise with inflation (COLA) every year. Lifetime totals ignore investment growth and spousal/survivor effects, which the projection includes.</p>
    </div>
  );
}

export function SsSummary({ ss }: { ss: SsEstimate }) {
  const methodText: Record<string, string> = { earnings: 'From your earnings record', statement: 'From your SSA statement', projection_only: 'Projected from current pay only (no earnings history entered)', none: 'Not entered' };
  return (
    <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
      <div><dt className="text-xs text-muted">Benefit at full retirement age (PIA)</dt><dd className="text-lg font-semibold"><Money value={ss.pia} />/mo</dd></div>
      <div><dt className="text-xs text-muted">Full retirement age</dt><dd>{ss.fra.label} ({ss.fra.year})</dd></div>
      <div><dt className="text-xs text-muted">Credits</dt><dd>{ss.credits} of 40 {ss.insured ? '✓' : '(not yet eligible)'}</dd></div>
      <div><dt className="text-xs text-muted">Basis</dt><dd className="text-xs">{methodText[ss.method]}</dd></div>
      {ss.method !== 'statement' && <>
        <div><dt className="text-xs text-muted">Average indexed monthly earnings</dt><dd><Money value={ss.aime} /></dd></div>
        <div><dt className="text-xs text-muted">Years counted / zero years</dt><dd>{ss.years_counted} / {ss.zero_years}</dd></div>
        <div className="col-span-2"><dt className="text-xs text-muted">Formula ({ss.eligibility_year} bend points {money(ss.bend_points[0])} / {money(ss.bend_points[1])})</dt>
          <dd className="text-xs">90% × first {money(ss.bend_points[0])} + 32% to {money(ss.bend_points[1])} + 15% above = {money(ss.formula.reduce((a, b) => a + b, 0), { cents: true })} → {money(ss.computed_pia, { cents: true })}</dd></div>
      </>}
      {ss.method === 'projection_only' && <p className="col-span-full text-xs text-warning">No past earnings are entered, so every year before now counts as zero and this understates the benefit. Add the earnings record from ssa.gov.</p>}
      {ss.statement_difference != null && Math.abs(ss.statement_difference) >= 1 && <p className="col-span-full text-xs text-warning">Differs from the statement PIA by {money(ss.statement_difference, { cents: true, sign: true })}; statements assume you keep earning until full retirement age.</p>}
    </dl>
  );
}

export function Section({ title, children, aside }: { title: string; children: ReactNode; aside?: ReactNode }) {
  return <section><div className="mb-2 flex items-baseline justify-between gap-3"><h2 className="text-lg">{title}</h2>{aside}</div>{children}</section>;
}

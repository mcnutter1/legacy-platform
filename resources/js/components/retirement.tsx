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
  shortfall: number; withdrawal_rate: number; buckets: Record<string, number>; legacy_after_tax: number; investment_return: number; cash_draw?: number; invested_surplus?: number;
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
const agesShort = (r: Row, people: PlanPerson[]) => people.map((p) => r.ages[p.id] ?? '—').join('/');
const agesHead = (people: PlanPerson[]) => (people.length > 1 ? <abbr title={`Ages: ${people.map((p) => p.name.split(' ')[0]).join(' / ')}`}>Ages</abbr> : 'Age');
const SHORT: Record<string, string> = { wages: 'Pay', ss: 'Soc. Sec.', pension: 'Pension', other: 'Other', windfall: 'Windfalls', dividends: 'Dividends', taxable: 'Taxable sales', pretax: '401(k)/IRA', roth: 'Roth', hsa: 'HSA', cash: 'Cash' };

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
          <thead><tr><th>Year</th><th>{agesHead(people)}</th><th className="text-right">Savings</th>{mc && <><th className="text-right">Low (10th)</th><th className="text-right">Median</th><th className="text-right">High (90th)</th></>}<th className="text-right">Net worth</th></tr></thead>
          <tbody>{years.map((r) => (
            <tr key={r.year}><td className="num">{r.year}</td><td className="num">{agesShort(r, people)}</td><td className="text-right"><Money value={realize(r.ending_liquid, r, real)} /></td>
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

/**
 * Where a year's money comes from. Dividends aren't a separate cash flow in the projection (returns are reinvested), so the
 * part of taxable-account withdrawals they cover is estimated from the portfolio's current dividend yield on taxable holdings.
 */
export interface Sources { key: string; label: string; amount: number; color: string; hint?: string }
export function incomeSources(r: Row, prev: Row | undefined, taxableYield: number | null): { sources: Sources[]; dividends_earned: number | null; uses: number } {
  const w = r.withdrawals ?? {};
  const taxableStart = prev?.buckets?.taxable ?? r.buckets?.taxable ?? 0;
  const earned = taxableYield != null ? taxableStart * taxableYield : null;
  const taxableW = w.taxable ?? 0;
  const divUsed = earned != null ? Math.min(taxableW, earned) : 0;
  const sources: Sources[] = [
    { key: 'wages', label: 'Paychecks', amount: r.wages, color: color(0) },
    { key: 'ss', label: 'Social Security', amount: r.social_security, color: color(2) },
    { key: 'pension', label: 'Pensions', amount: r.pensions, color: color(4) },
    { key: 'other', label: 'Other income (rent, part-time, annuities)', amount: r.other_income, color: '#6b8f7a' },
    { key: 'windfall', label: 'Windfalls & sales', amount: r.windfalls, color: color(5) },
    { key: 'dividends', label: 'Dividends & interest (taxable accounts)', amount: divUsed, color: '#4f8a6f', hint: earned != null && earned > divUsed + 0.5 ? 'the rest is reinvested' : undefined },
    { key: 'taxable', label: earned != null ? 'Selling taxable investments' : 'Taxable investments (dividends and sales)', amount: taxableW - divUsed, color: '#7aa58f' },
    { key: 'pretax', label: '401(k) & IRA withdrawals', amount: (w.pretax ?? 0) + r.rmd, color: color(1), hint: r.rmd ? 'includes required distributions' : undefined },
    { key: 'roth', label: 'Roth withdrawals', amount: w.roth ?? 0, color: '#1f4f40' },
    { key: 'hsa', label: 'HSA', amount: w.hsa ?? 0, color: '#5f8a9f' },
    { key: 'cash', label: 'Cash savings', amount: r.cash_draw ?? 0, color: '#9fbcae' },
    { key: 'short', label: 'Not covered (shortfall)', amount: r.shortfall, color: '#b8705f' },
  ];
  return { sources, dividends_earned: earned, uses: r.spending_total + r.total_tax + r.payroll_tax };
}

/** Where each year's spending comes from: paychecks, Social Security, pensions, other income, windfalls and each kind of savings. */
export function CashFlowChart({ years, real, people, taxableYield = null }: { years: Row[]; real: boolean; people: PlanPerson[]; taxableYield?: number | null }) {
  const v = (r: Row, x: number) => realize(x, r, real) ?? 0;
  const split = years.map((r, i) => incomeSources(r, years[i - 1], taxableYield).sources);
  const keys = (split[0] ?? []).map((s) => s.key).filter((k) => k !== 'short' && split.some((row) => (row.find((s) => s.key === k)?.amount ?? 0) > 0.5));
  const series = keys.map((k) => { const s0 = split[0]!.find((s) => s.key === k)!; return { key: k, label: s0.key === 'taxable' && taxableYield != null ? 'Selling taxable investments' : s0.label, color: s0.color, values: years.map((r, i) => v(r, split[i]!.find((s) => s.key === k)!.amount)) }; });
  const lines = [
    { label: 'Spending (incl. debt payments)', color: '#9b3b2e', values: years.map((r) => v(r, r.spending_total)) },
    { label: 'Spending + taxes', color: '#9b3b2e', dashed: true, values: years.map((r) => v(r, r.spending_total + r.total_tax + r.payroll_tax)) },
  ];
  const lineKey = (l: { color: string; dashed?: boolean }) => <span className="inline-block w-4 border-t-2 align-middle" style={{ borderColor: l.color, borderStyle: l.dashed ? 'dashed' : 'solid' }} />;
  const c = (n: number | null | undefined) => (n == null || Math.abs(n) < 0.5 ? '—' : money(n, { compact: true }));
  return (
    <ChartFrame title={`Income sources vs. spending by year${real ? " · today's dollars" : ''}`} summary="Stacked annual income by source with spending, and spending plus taxes, as lines."
      chart={<><StackedBarChart labels={years.map((r) => r.year)} series={series} lines={lines} height={260} /><Legend items={series.map((s) => [s.label, s.color])} />
        <ul className="mt-1 flex flex-wrap gap-4 text-xs text-ink-soft">{lines.map((l) => <li key={l.label} className="flex items-center gap-1.5">{lineKey(l)}{l.label}</li>)}
          <li className="text-muted">Bars above the lines are saved and invested; below them, savings make up the difference.</li></ul></>}
      table={
        <table className="data-table">
          <thead><tr><th>Year</th><th>{agesHead(people)}</th>{series.map((s) => <th key={s.label} className="text-right" title={s.label}>{SHORT[s.key] ?? s.label}</th>)}<th className="text-right">Spending</th><th className="text-right">Taxes</th><th className="text-right" title="Saved & invested">Saved</th></tr></thead>
          <tbody>{years.map((r, i) => (
            <tr key={r.year}><td className="num">{r.year}</td><td className="num">{agesShort(r, people)}</td>{series.map((s) => <td key={s.label} className="num text-right">{c(s.values[i])}</td>)}
              <td className="num text-right">{c(v(r, r.spending_total))}</td><td className="num text-right">{c(v(r, r.total_tax + r.payroll_tax))}</td>
              <td className="num text-right">{c(v(r, r.contributions + (r.invested_surplus ?? 0)))}</td></tr>
          ))}</tbody>
        </table>
      } />
  );
}

/** One year's income by source, with each source's share, against what it pays for (spending and taxes). */
export function IncomeBreakdown({ years, real, people, taxableYield, retireYear }: { years: Row[]; real: boolean; people: PlanPerson[]; taxableYield: number | null; retireYear: number | null }) {
  const first = years.find((r) => retireYear != null && r.year >= retireYear) ?? years[0];
  const [year, setYear] = useState<number | null>(null);
  const y = year ?? first?.year ?? 0;
  const i = Math.max(0, years.findIndex((r) => r.year === y));
  const r = years[i];
  if (!r) return null;
  const { sources, dividends_earned, uses } = incomeSources(r, years[i - 1], taxableYield);
  const v = (x: number) => realize(x, r, real) ?? 0;
  const shown = sources.filter((s) => s.amount > 0.5);
  const total = shown.filter((s) => s.key !== 'short').reduce((t, s) => t + s.amount, 0);
  const pick = (n: number) => setYear(Math.min(years[years.length - 1]!.year, Math.max(years[0]!.year, n)));
  const marks = [...new Set([years[0]!.year, ...(retireYear ? [retireYear] : []), ...people.flatMap((p) => (p.birth_date ? [Number(p.birth_date.slice(0, 4)) + Math.ceil(p.ss_claim_age)] : [])),
    ...people.flatMap((p) => (p.birth_date ? [Number(p.birth_date.slice(0, 4)) + 75] : []))])].filter((x) => years.some((row) => row.year === x)).sort((a, b) => a - b);
  return (
    <div className="mt-6 border-t border-line pt-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 className="text-sm font-semibold">Where the money comes from in {r.year}<span className="ml-2 font-normal text-muted">{agesLabel(r, people)}</span></h3>
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <button className="btn-ghost btn-sm" aria-label="Previous year" onClick={() => pick(r.year - 1)}>‹</button>
          <select aria-label="Year" value={r.year} onChange={(e) => setYear(Number(e.target.value))}>{years.map((row) => <option key={row.year} value={row.year}>{row.year}</option>)}</select>
          <button className="btn-ghost btn-sm" aria-label="Next year" onClick={() => pick(r.year + 1)}>›</button>
          {marks.map((m) => <button key={m} className={`rounded-full border px-2 py-0.5 text-xs ${m === r.year ? 'border-pine bg-pine text-white' : 'border-line'}`} onClick={() => setYear(m)}>{m === retireYear ? `Retire ${m}` : m}</button>)}
        </div>
      </div>
      <div className="table-wrap mt-3">
        <table className="data-table text-sm">
          <caption className="sr-only">Income by source in {r.year}, {real ? "today's" : 'future'} dollars</caption>
          <thead><tr><th>Source</th><th className="text-right">Amount</th><th className="text-right">Per month</th><th className="w-1/3">Share</th></tr></thead>
          <tbody>
            {shown.map((s) => (
              <tr key={s.key} className={s.key === 'short' ? 'text-negative' : ''}>
                <td><span className="mr-2 inline-block h-2.5 w-2.5 rounded-sm align-middle" style={{ background: s.color }} />{s.label}{s.hint && <span className="ml-1 text-xs text-muted">({s.hint})</span>}</td>
                <td className="text-right"><Money value={v(s.amount)} /></td><td className="text-right text-muted"><Money value={v(s.amount) / 12} /></td>
                <td>{s.key !== 'short' && <div className="flex items-center gap-2"><div className="h-2 flex-1 overflow-hidden rounded-full bg-sunken"><div className="h-full" style={{ width: `${(s.amount / Math.max(1, total)) * 100}%`, background: s.color }} /></div>
                  <span className="num w-10 text-right text-xs text-muted">{Math.round((s.amount / Math.max(1, total)) * 100)}%</span></div>}</td>
              </tr>
            ))}
            <tr className="font-semibold"><td>Total</td><td className="text-right"><Money value={v(total)} /></td><td className="text-right"><Money value={v(total) / 12} /></td><td /></tr>
            <tr className="text-muted"><td>Pays for spending {r.total_tax + r.payroll_tax > 0.5 ? 'and taxes' : ''}</td><td className="text-right"><Money value={v(uses)} /></td><td className="text-right"><Money value={v(uses) / 12} /></td>
              <td className="text-xs">{total - uses > 0.5 ? `${Math.round(v(total - uses)).toLocaleString('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 })} more goes to savings, contributions and the cash cushion` : ''}</td></tr>
          </tbody>
        </table>
      </div>
      <p className="mt-2 text-xs text-muted">
        {dividends_earned != null
          ? <>Taxable accounts earn about {Math.round(v(dividends_earned)).toLocaleString('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 })} in dividends and interest this year at today&rsquo;s {((taxableYield ?? 0) * 100).toFixed(1)}% yield; what isn&rsquo;t needed for spending is reinvested. Dividends inside 401(k), IRA and Roth accounts stay in those accounts. </>
          : 'Dividends aren’t split out because the portfolio’s dividend yield isn’t available; they’re part of the taxable investment withdrawals. '}
        {r.cash_draw == null && 'Re-run the projection to split out cash savings. '}
        {real ? "Today's dollars." : 'Future dollars.'}
      </p>
    </div>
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

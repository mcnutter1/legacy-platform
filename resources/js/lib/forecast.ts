/**
 * Forecasting engine: a deterministic yearly household projection (floats; planning estimates, not ledger values).
 * Pure functions of (seed, config, market path) so the chart can update live while events are dragged, and Monte Carlo
 * reuses the same simulation with random returns and inflation.
 */

import { humanize, money } from './format';
import { projectPolicy, surrenderIn, type PolicyTerms, type Projection } from './cashValue';

export type Cls = 'checking' | 'cash' | 'taxable' | 'tax_deferred' | 'roth' | 'hsa' | 'education' | 'real_estate' | 'vehicle' | 'personal';
export type PropCls = 'real_estate' | 'vehicle' | 'personal';
export type WithdrawCls = 'extra' | 'checking' | 'cash' | 'taxable' | 'tax_deferred' | 'roth' | 'hsa' | 'education';

export interface SeedPerson { id: string; name: string; birth_date: string | null; age: number | null; adult: boolean; life_expectancy_age: number | null }
export interface SeedAccount { id: string; name: string; kind: string; class: Cls; owner: string | null; balance: number; payroll_contribution: number; default_include: boolean; note: string | null }
export interface SeedDebt { id: string; name: string; kind: string; balance: number; rate: number; monthly_payment: number; escrow_monthly: number; collateral_id: string | null; default_include: boolean; note: string | null }
export interface SeedProperty {
  id: string; name: string; kind: string; class: PropCls; balance: number;
  /** The asset's own expected yearly change (valuation engine); scenario and class settings override it. */
  growth?: number | null;
  basis?: number | null; acquired_on?: string | null; depreciation_taken?: number; depreciation_yearly?: number;
}
export interface SeedGrant {
  id: string; person_id: string; company: string; symbol: string | null; type: string; strike: number | null; price: number | null; price_source: string | null;
  expiration_date: string | null; vested_unexercised: number; tranches: { date: string; units: number; condition: string }[]; exit_on?: string | null;
}
export interface RetirementPlanEvent { kind: string; amount: number; year?: number | null; age?: number | null; person?: string | null; label?: string | null; tax?: 'ordinary' | 'qualified' | 'none' | null; repeat_years?: number | null; today_dollars?: boolean | null }
export interface SeedRetirement {
  scenario_id: string; name: string; updated_at: string;
  people: { id: string; retire_age?: number; death_age?: number; ss_claim_age?: number; ss_pia?: number; no_social_security?: boolean; salary?: number; pension?: { annual: number; start_age?: number; cola?: number; survivor_pct?: number } | null }[];
  events: RetirementPlanEvent[];
  assumptions: {
    inflation?: number; essential_spending?: number; discretionary_spending?: number; healthcare_pre65?: number; healthcare_65?: number; survivor_multiplier?: number; salary_growth?: number;
    accounts?: Record<string, { annual_contribution?: number; employer_match?: number }>;
    streams?: { label: string; amount: number; start_year: number; end_year: number; tax?: string; growth?: number }[];
    spending_phases?: { from_year: number; multiplier: number }[]; wizard?: { outlook?: string };
  };
  probability_success: number | null;
}
/** A life policy: pays its death benefit to the household when the insured dies in the plan; permanent ones carry a cash value. */
export interface SeedPolicy {
  id: string; name: string; kind: string; face: number; term_end: string | null; insured_id: string | null; group: boolean;
  /** False when a trust owns it or the beneficiaries aren't the surviving spouse. */
  pays_household: boolean; terms: PolicyTerms | null;
}
export interface Seed {
  today: string; year: number; scope_id?: string | null; people: SeedPerson[];
  income: { key: string; name: string; owner: string; amount: number; basis: string | null }[];
  expenses: { annual: number; monthly: number; months: number; by_category: { category: string; monthly: number }[] } | null;
  accounts: SeedAccount[]; debts: SeedDebt[]; property: SeedProperty[];
  social_security: Record<string, { pia: number; fra_months: number; claim_options: { age: number; monthly: number }[]; method: string }>;
  goals: { id: string; title: string; kind: string; target_amount: string | null; target_date: string }[];
  equity?: SeedGrant[]; retirement?: SeedRetirement | null; policies?: SeedPolicy[];
  pay?: Record<string, { base: number; bonus: number; equity: number; gross: number; take_home: number; pretax_401k: number; roth_401k: number; employer_match: number; as_of: string | null; basis: string[] }>;
}

export interface Growth { mode: 'inflation' | 'increase' | 'decrease' | 'fixed'; rate?: number }
export interface When { year?: number; age?: number; owner?: string }
export interface IncomeSource { id: string; name: string; owner: string | null; amount: number; growth: Growth }
export interface AccountSettings {
  include?: boolean; growth?: number; schedule?: { year: number; rate: number }[]; contribution?: number;
  withdrawal?: 'anytime' | 'start' | 'never'; withdrawal_start?: number; penalty_rate?: number; penalty_age?: number; gain_pct?: number; tax_rate?: number;
}
export interface DebtSettings { include?: boolean; rate?: number; monthly_payment?: number; in_living_expenses?: boolean }
export interface PropertySettings { include?: boolean; growth?: number }

/** `source` marks events created from other records (retirement plan, equity grants) so a re-sync can replace them. */
interface EventBase { id: string; name?: string; color?: string; source?: string }
type HomeFields = { when: When; price: number; finance: boolean; down_pct: number; term: number; rate: number; pmi_pct: number; tax_pct: number; insurance_pct: number; maintenance_pct: number; appreciation: number; growth?: Growth };
export type ForecastEvent = EventBase & (
  | { type: 'retire'; owner: string; age: number; expense_pct: number; extra_expenses: number; income_reduction: number; growth?: Growth }
  | { type: 'social_security'; owner: string; start_age: number; monthly: number; growth?: Growth }
  | { type: 'end_of_plan'; owner: string; age: number }
  | { type: 'income' | 'expense'; when: When; amount: number; recurring: boolean; every?: number; end_year?: number | null; growth?: Growth; owner?: string | null; ends_at_retirement?: boolean }
  | { type: 'windfall'; when: When; amount: number; tax_rate?: number; account_id?: string | null }
  | ({ type: 'buy_home' } & HomeFields)
  | ({ type: 'buy_rental'; rent_monthly: number; vacancy_pct: number; rent_costs_pct: number; rent_growth?: Growth } & HomeFields)
  | { type: 'have_kid'; when: When; yearly: number; years: number; upfront: number; growth?: Growth }
  | { type: 'new_job'; owner: string; when: When; take_home: number; signing_bonus: number; reduction: number; growth?: Growth }
  | { type: 'career_break'; owner: string; start: When; end: When; expense_pct: number; income_reduction: number }
  | { type: 'sell_property'; property_id: string; when: When; selling_cost_pct: number; expense_change: number; income_change?: number; tax?: boolean; gains_rate?: number; recapture_rate?: number; replace_price?: number }
  | { type: 'college'; when: When; yearly: number; years: number; account_id?: string | null; growth?: Growth; child_id?: string | null; aid_pct?: number }
  | { type: 'pension'; owner: string; start_age: number; annual: number; cola: number; survivor_pct: number; tax_rate: number }
  | { type: 'healthcare'; owner: string; from_retirement: boolean; when?: When; until_age: number; yearly: number; growth?: Growth }
  | { type: 'long_term_care'; owner: string; age: number; years: number; yearly: number; growth?: Growth }
  | { type: 'buy_car'; when: When; price: number; finance: boolean; down_pct: number; rate: number; term: number; replace_every: number; depreciation: number }
  | { type: 'renovation'; when: When; cost: number; property_id: string | null; value_add_pct: number }
  | { type: 'pay_off_debt'; debt_id: string; when: When }
  | { type: 'surrender_policy'; policy_id: string; when: When; tax_rate: number; premiums_in_spending?: boolean }
  | { type: 'spending_change'; when: When; pct: number; one_time: number; end_year?: number | null }
  | { type: 'equity_vesting'; grant_id: string; owner: string | null; price: number; price_growth: number; tax_rate: number; stops_at_retirement: boolean }
  | { type: 'equity_exit'; grant_id: string | null; owner: string | null; company: string; when: When; shares: number; price: number; strike: number; price_growth: number; tax_rate: number }
);
export type EventType = ForecastEvent['type'];

export interface ForecastConfig {
  version: 1;
  participants: string[];
  income: IncomeSource[];
  expenses: { use_actual: boolean; amount: number; growth?: Growth };
  inflation: number;
  display: 'today' | 'future';
  extra_savings_rate: number;
  survivor_expense_pct: number;
  ss_tax_rate: number;
  withdrawal_order: WithdrawCls[];
  splits: { account_id: string; mode: 'pct' | 'amount'; value: number }[];
  accounts: Record<string, AccountSettings>;
  debts: Record<string, DebtSettings>;
  property: Record<string, PropertySettings>;
  /** Cash-value policies: left out of net worth, or projected at another credited rate. */
  policies?: Record<string, { include?: boolean; rate?: number }>;
  events: ForecastEvent[];
  success_target: number;
  /** Retirement plan this scenario last took ages, benefits and events from. */
  retirement_sync?: { scenario_id: string; updated_at: string } | null;
  /** Re-apply the retirement plan whenever it changes (default on). */
  follow_retirement?: boolean;
  /** `retirement_plan`: the scenario that mirrors the retirement plan (created automatically, can't be deleted). */
  base?: 'retirement_plan';
  /**
   * Tweaks to what the retirement plan sets (spending, ages, benefits, plan events…), keyed by `tweakKey`; re-applied
   * after every re-sync so a scenario keeps its changes while everything else follows the plan. `null` = removed.
   */
  overrides?: Record<string, unknown>;
  /** Growth by account type from the plan's market outlook; an account's own rate wins. */
  class_growth?: Partial<Record<Cls, number>>;
  dismissed?: string[];
}

export const DEFAULT_GROWTH: Record<Cls, number> = { checking: 0, cash: 0.03, taxable: 0.07, tax_deferred: 0.07, roth: 0.07, hsa: 0.07, education: 0.07, real_estate: 0.03, vehicle: -0.15, personal: 0 };
export const CLASS_LABEL: Record<Cls | 'extra' | 'insurance', string> = {
  extra: 'Extra Savings', checking: 'Checking', cash: 'Cash & savings', taxable: 'Taxable investments', tax_deferred: 'Tax-deferred (401k/IRA)', roth: 'Tax-free (Roth)',
  hsa: 'HSA', education: 'Education (529)', real_estate: 'Real estate', vehicle: 'Vehicles', personal: 'Personal property', insurance: 'Life insurance cash value',
};
export const DEFAULT_ORDER: WithdrawCls[] = ['extra', 'checking', 'cash', 'taxable', 'tax_deferred', 'roth', 'hsa'];
const PENALTY: Partial<Record<Cls, [number, number]>> = { tax_deferred: [0.10, 59.5], roth: [0.10, 59.5], hsa: [0.20, 65] };
const TAX: Partial<Record<Cls, number>> = { taxable: 0.15, tax_deferred: 0.20, roth: 0, hsa: 0 };
// IRS Uniform Lifetime Table divisors (ages 72-100).
const ULT: Record<number, number> = { 72: 27.4, 73: 26.5, 74: 25.5, 75: 24.6, 76: 23.7, 77: 22.9, 78: 22.0, 79: 21.1, 80: 20.2, 81: 19.4, 82: 18.5, 83: 17.7, 84: 16.8, 85: 16.0,
  86: 15.2, 87: 14.4, 88: 13.7, 89: 12.9, 90: 12.2, 91: 11.5, 92: 10.8, 93: 10.1, 94: 9.5, 95: 8.9, 96: 8.4, 97: 7.8, 98: 7.3, 99: 6.8, 100: 6.4 };

export const EVENT_META: Record<EventType, { label: string; icon: string; color: string; hint: string; group: EventGroup }> = {
  retire: { label: 'Retire', icon: '☀', color: '#a8823a', hint: 'Stop working: income stops, spending changes', group: 'Retirement' },
  social_security: { label: 'Social Security', icon: '$', color: '#2f5a7a', hint: 'Benefits start', group: 'Retirement' },
  pension: { label: 'Pension', icon: '◎', color: '#3d5f7f', hint: 'Lifetime income with cost-of-living raises and a survivor share', group: 'Retirement' },
  end_of_plan: { label: 'End of plan', icon: '◦', color: '#6b6f6a', hint: 'Planning age', group: 'Retirement' },
  income: { label: 'Income', icon: '+', color: '#1f3a33', hint: 'Side income, consulting, alimony, a one-time payment', group: 'Work & income' },
  new_job: { label: 'New job', icon: '⇄', color: '#3a6b6b', hint: 'New take-home pay and bonus', group: 'Work & income' },
  career_break: { label: 'Career break', icon: '‖', color: '#6b5a8a', hint: 'Sabbatical or part-time', group: 'Work & income' },
  windfall: { label: 'Windfall', icon: '★', color: '#5b6b3a', hint: 'Inheritance, business sale, bonus, legal settlement', group: 'Windfalls & equity' },
  equity_vesting: { label: 'Stock vesting', icon: '▲', color: '#4a6b2f', hint: 'RSUs turn into cash as they vest (after tax)', group: 'Windfalls & equity' },
  equity_exit: { label: 'Equity exit', icon: '◆', color: '#6b7a2f', hint: 'IPO, acquisition or tender: options and shares become cash', group: 'Windfalls & equity' },
  surrender_policy: { label: 'Surrender a policy', icon: '⊘', color: '#4f6b5a', hint: 'Cash in a permanent life policy: its surrender value after tax; premiums and the death benefit stop', group: 'Windfalls & equity' },
  buy_home: { label: 'Buy a home', icon: '⌂', color: '#7a4f2f', hint: 'Down payment, mortgage, taxes, upkeep', group: 'Home & property' },
  buy_rental: { label: 'Buy a rental', icon: '⌂', color: '#8a5f2f', hint: 'Mortgage and upkeep, offset by rent', group: 'Home & property' },
  sell_property: { label: 'Sell a property', icon: '⇲', color: '#7a6a2f', hint: 'Downsize or sell a rental: proceeds after costs, loan and capital-gains tax', group: 'Home & property' },
  renovation: { label: 'Renovation', icon: '⚒', color: '#7a5a3f', hint: 'Cost now, part of it added to the home’s value', group: 'Home & property' },
  buy_car: { label: 'Buy a car', icon: '⛟', color: '#5a5f6b', hint: 'Price, loan, depreciation and replacing it every few years', group: 'Home & property' },
  have_kid: { label: 'Have a kid', icon: '♥', color: '#8a3b5a', hint: 'Upfront and yearly child costs', group: 'Family' },
  college: { label: 'College', icon: '✎', color: '#2f4a7a', hint: 'Tuition from the 529 first, rising faster than inflation', group: 'Family' },
  healthcare: { label: 'Health insurance', icon: '✚', color: '#2f7a6b', hint: 'Coverage between retiring and Medicare at 65', group: 'Health' },
  long_term_care: { label: 'Long-term care', icon: '⚕', color: '#5f2f7a', hint: 'Assisted living or home care late in life', group: 'Health' },
  expense: { label: 'Expense', icon: '−', color: '#9b3b2e', hint: 'Wedding, vacation, gifts, anything one-time or recurring', group: 'Spending' },
  spending_change: { label: 'Spending change', icon: '↕', color: '#9b6b2e', hint: 'Move, kids leave home, lifestyle change', group: 'Spending' },
  pay_off_debt: { label: 'Pay off a debt', icon: '✓', color: '#2f6b4a', hint: 'Lump-sum payoff from savings', group: 'Spending' },
};
export type EventGroup = 'Retirement' | 'Work & income' | 'Windfalls & equity' | 'Home & property' | 'Family' | 'Health' | 'Spending';
export const EVENT_GROUPS: EventGroup[] = ['Retirement', 'Work & income', 'Windfalls & equity', 'Home & property', 'Family', 'Health', 'Spending'];

/** Named starting points for common events; they are ordinary events afterwards. */
export const PRESETS: { key: string; label: string; group: EventGroup; type: EventType; patch: Record<string, unknown> }[] = [
  { key: 'inheritance', label: 'Inheritance', group: 'Windfalls & equity', type: 'windfall', patch: { name: 'Inheritance', amount: 250000, tax_rate: 0 } },
  { key: 'business_sale', label: 'Sell a business', group: 'Windfalls & equity', type: 'windfall', patch: { name: 'Business sale', amount: 1000000, tax_rate: 0.2 } },
  { key: 'bonus', label: 'Bonus', group: 'Windfalls & equity', type: 'windfall', patch: { name: 'Bonus', amount: 50000, tax_rate: 0.4 } },
  { key: 'wedding', label: 'Wedding', group: 'Family', type: 'expense', patch: { name: 'Wedding', amount: 35000 } },
  { key: 'elder_care', label: 'Care for a parent', group: 'Family', type: 'expense', patch: { name: 'Care for a parent', amount: 24000, recurring: true, every: 1 } },
  { key: 'gift_kids', label: 'Yearly gifts to family', group: 'Family', type: 'expense', patch: { name: 'Gifts to family', amount: 19000, recurring: true, every: 1 } },
  { key: 'vacation', label: 'Big trip every few years', group: 'Spending', type: 'expense', patch: { name: 'Big trip', amount: 15000, recurring: true, every: 3 } },
  { key: 'charity', label: 'Charitable giving', group: 'Spending', type: 'expense', patch: { name: 'Charitable giving', amount: 10000, recurring: true, every: 1 } },
  { key: 'empty_nest', label: 'Kids leave home', group: 'Family', type: 'spending_change', patch: { name: 'Kids leave home', pct: 85, one_time: 0 } },
  { key: 'relocate', label: 'Move to a new city', group: 'Home & property', type: 'spending_change', patch: { name: 'Move', pct: 90, one_time: 15000 } },
  { key: 'downsize', label: 'Downsize', group: 'Home & property', type: 'sell_property', patch: { name: 'Downsize', replace_price: 450000, expense_change: -6000 } },
  { key: 'part_time', label: 'Part-time work', group: 'Work & income', type: 'career_break', patch: { name: 'Part-time', income_reduction: 50, expense_pct: 100 } },
  { key: 'rental_income', label: 'Rental or side income', group: 'Work & income', type: 'income', patch: { name: 'Side income', amount: 12000, recurring: true, every: 1 } },
];

const uid = () => Math.random().toString(36).slice(2, 10);
const birthYear = (s: Seed, pid: string | null | undefined) => { const p = s.people.find((x) => x.id === pid); return p?.birth_date ? Number(p.birth_date.slice(0, 4)) : null; };

/** Default scenario from the seed: Monarch's setup defaults, improved with the records Legacy already has. */
export function defaultConfig(s: Seed): ForecastConfig {
  const adults = s.people.filter((p) => p.adult && p.birth_date);
  const events: ForecastEvent[] = [];
  for (const p of adults) {
    events.push({ id: uid(), type: 'retire', owner: p.id, age: 65, expense_pct: 100, extra_expenses: 6500, income_reduction: 100 });
    const ss = s.social_security[p.id];
    const fraAge = ss ? Math.round(ss.fra_months / 12) : 67;
    const monthly = ss ? ss.claim_options.find((o) => o.age === fraAge)?.monthly ?? ss.pia : 2000;
    if ((p.age ?? 0) < 65) events.push({ id: uid(), type: 'social_security', owner: p.id, start_age: ss ? fraAge : 65, monthly: Math.round(monthly) });
    events.push({ id: uid(), type: 'end_of_plan', owner: p.id, age: Math.max(90, p.life_expectancy_age ?? 0) || 90 });
  }
  return {
    version: 1, participants: adults.map((p) => p.id),
    income: s.income.map((i) => ({ id: i.key, name: i.name, owner: i.owner, amount: i.amount, growth: { mode: 'inflation' } })),
    expenses: { use_actual: !!s.expenses?.annual, amount: s.expenses?.annual ?? 0 }, inflation: 0.03, display: 'today', extra_savings_rate: 0.03, survivor_expense_pct: 75, ss_tax_rate: 0.1,
    withdrawal_order: [...DEFAULT_ORDER], splits: [],
    accounts: Object.fromEntries(s.accounts.map((a) => [a.id, { include: a.default_include, contribution: a.payroll_contribution || undefined }])),
    debts: Object.fromEntries(s.debts.map((d) => [d.id, { include: d.default_include }])),
    property: Object.fromEntries(s.property.map((p) => [p.id, { include: p.class === 'real_estate' && (p.kind !== 'primary' || s.debts.some((d) => d.collateral_id === p.id && d.default_include)) }])),
    events: [...events, ...equityEvents(s, [])], success_target: 0,
  };
}

/** Default scenario, starting from the retirement plan's ages, benefits and events when there is one. */
export function initialConfig(s: Seed): ForecastConfig {
  const c = defaultConfig(s);
  return s.retirement ? applyRetirementPlan(s, c) : c;
}

/** The scenario as it should run now: re-synced to the retirement plan when it follows the plan and the plan changed. */
export function effectiveConfig(s: Seed, c: ForecastConfig): ForecastConfig {
  return c.follow_retirement !== false && s.retirement && c.retirement_sync?.updated_at !== s.retirement.updated_at ? applyRetirementPlan(s, c) : c;
}

/** Social Security claiming adjustment (SSA): -5/9% per month for 36 months early, -5/12% beyond; +2/3% per month delayed to 70. */
export function claimFactor(fraMonths: number, claimAge: number): number {
  const m = Math.round(claimAge * 12) - fraMonths;
  if (m >= 0) return 1 + Math.min(m, 70 * 12 - fraMonths) * (2 / 3) / 100;
  const early = -m;
  return 1 - Math.min(36, early) * (5 / 9) / 100 - Math.max(0, early - 36) * (5 / 12) / 100;
}

const TAX_BY_KIND = { ordinary: 0.3, qualified: 0.15, none: 0 } as const;

/**
 * Take ages, Social Security, pensions, spending, healthcare and life events from the retirement plan. Events it created
 * before are replaced; everything else in the scenario is kept.
 */
export function applyRetirementPlan(s: Seed, c0: ForecastConfig): ForecastConfig {
  const plan = s.retirement;
  if (!plan) return c0;
  const c: ForecastConfig = { ...c0, events: c0.events.filter((e) => e.source !== 'retirement'), participants: [...c0.participants] };
  const a = plan.assumptions ?? {};
  if (a.inflation != null) c.inflation = Number(a.inflation);
  const spend = Number(a.essential_spending ?? 0) + Number(a.discretionary_spending ?? 0);
  if (spend > 0) c.expenses = { ...c.expenses, use_actual: false, amount: Math.round(spend) };
  if (a.survivor_multiplier != null) c.survivor_expense_pct = Math.round(Number(a.survivor_multiplier) * 100);
  const upsert = <T extends ForecastEvent>(match: (e: ForecastEvent) => boolean, make: (prev: T | undefined) => T | null) => {
    const prev = c.events.find(match) as T | undefined;
    const next = make(prev);
    c.events = next ? (prev ? c.events.map((e) => (e === prev ? next : e)) : [...c.events, next]) : c.events.filter((e) => e !== prev);
  };
  for (const p of plan.people) {
    const person = s.people.find((x) => x.id === p.id);
    if (!person?.birth_date) continue;
    if (!c.participants.includes(p.id)) c.participants.push(p.id);
    if (p.retire_age != null) upsert<Extract<ForecastEvent, { type: 'retire' }>>((e) => e.type === 'retire' && e.owner === p.id,
      (prev) => ({ ...(prev ?? { id: uid(), type: 'retire', owner: p.id, expense_pct: 100, extra_expenses: 6500, income_reduction: 100 }), age: p.retire_age! }));
    if (p.death_age != null) upsert<Extract<ForecastEvent, { type: 'end_of_plan' }>>((e) => e.type === 'end_of_plan' && e.owner === p.id,
      (prev) => ({ ...(prev ?? { id: uid(), type: 'end_of_plan', owner: p.id }), age: p.death_age! }));
    upsert<Extract<ForecastEvent, { type: 'social_security' }>>((e) => e.type === 'social_security' && e.owner === p.id, (prev) => {
      if (p.no_social_security) return null;
      const est = s.social_security[p.id];
      const age = p.ss_claim_age ?? prev?.start_age ?? 67;
      const fra = est?.fra_months ?? 67 * 12;
      const monthly = p.ss_pia != null ? p.ss_pia * claimFactor(fra, age) : est?.claim_options.find((o) => o.age === Math.round(age))?.monthly ?? prev?.monthly ?? 2000;
      return { ...(prev ?? { id: uid(), type: 'social_security', owner: p.id }), start_age: age, monthly: Math.round(monthly) };
    });
    if (p.pension?.annual) {
      c.events.push({ id: `ret-pension-${p.id}`, source: 'retirement', type: 'pension', owner: p.id, name: `Pension (${person.name.split(' ')[0]})`, start_age: p.pension.start_age ?? p.retire_age ?? 65,
        annual: p.pension.annual, cola: p.pension.cola ?? 0, survivor_pct: (p.pension.survivor_pct ?? 0.5) * 100, tax_rate: 0.2 });
    }
    const pre65 = Number(a.healthcare_pre65 ?? 0);
    if (pre65 > 0 && (p.retire_age ?? 65) < 65) {
      c.events.push({ id: `ret-hc-pre65-${p.id}`, source: 'retirement', type: 'healthcare', owner: p.id, name: `Health insurance before Medicare (${person.name.split(' ')[0]})`,
        from_retirement: true, until_age: 65, yearly: pre65, growth: { mode: 'increase', rate: 0.05 } });
    }
    const on65 = Number(a.healthcare_65 ?? 0);
    if (on65 > 0) {
      c.events.push({ id: `ret-hc65-${p.id}`, source: 'retirement', type: 'healthcare', owner: p.id, name: `Medicare premiums and out-of-pocket (${person.name.split(' ')[0]})`,
        from_retirement: false, when: { owner: p.id, age: 65 }, until_age: 130, yearly: on65, growth: { mode: 'increase', rate: 0.05 } });
    }
  }
  plan.events.forEach((pe, i) => {
    const owner = pe.person && s.people.some((x) => x.id === pe.person) ? pe.person : null;
    const when: When = pe.year != null ? { year: pe.year } : owner && pe.age != null ? { owner, age: pe.age } : { year: s.year };
    const y = eventYear(s, when);
    const amount = pe.today_dollars === false ? pe.amount / Math.pow(1 + c.inflation, Math.max(0, y - s.year)) : pe.amount;
    const tax = TAX_BY_KIND[pe.tax ?? 'none'] ?? 0;
    const base = { id: `ret-${i}-${pe.kind}`, source: 'retirement', name: pe.label || undefined };
    switch (pe.kind) {
      case 'windfall': case 'inheritance': case 'property_sale':
        c.events.push({ ...base, type: 'windfall', when, amount: Math.round(amount), tax_rate: tax, name: pe.label || (pe.kind === 'inheritance' ? 'Inheritance' : pe.kind === 'property_sale' ? 'Property sale' : 'Windfall') });
        break;
      case 'equity_exit':
        c.events.push({ ...base, type: 'equity_exit', grant_id: null, owner, company: pe.label || 'Equity', when, shares: 1, price: Math.round(amount), strike: 0, price_growth: 0, tax_rate: tax || 0.2 });
        break;
      default: {
        const years = Math.max(1, pe.repeat_years ?? 1);
        c.events.push({ ...base, type: 'expense', when, amount: Math.round(amount), recurring: years > 1, every: 1, end_year: years > 1 ? y + years - 1 : null, growth: { mode: 'inflation' },
          name: pe.label || ({ education: 'Education', gift: 'Gift', income_loss: 'Income loss', expense: 'Expense' } as Record<string, string>)[pe.kind] || 'Expense' });
      }
    }
  });
  c.retirement_sync = { scenario_id: plan.scenario_id, updated_at: plan.updated_at };
  applyPlanEconomics(s, c);
  return c0.overrides && Object.keys(c0.overrides).length ? applyTweaks(c, c0.overrides) : c;
}

// ---------------------------------------------------------------- tweaks to the retirement plan

const PLAN_SCALARS = ['inflation', 'expenses', 'survivor_expense_pct', 'class_growth'] as const;
const UPSERTED = ['retire', 'end_of_plan', 'social_security'];

/** The key a plan-set item is tracked under, or null for items the plan does not set. */
export function eventTweakKey(e: ForecastEvent): string | null {
  if (e.source === 'retirement') return `event:${e.id}`;
  return UPSERTED.includes(e.type) && 'owner' in e && e.owner ? `${e.type}:${e.owner}` : null;
}

/** Everything the retirement plan can set, keyed for comparison. */
function planSnapshot(c: ForecastConfig): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const k of PLAN_SCALARS) out[k] = c[k] ?? null;
  for (const i of c.income) out[`income:${i.id}`] = i;
  for (const [id, a] of Object.entries(c.accounts)) out[`contribution:${id}`] = a?.contribution ?? null;
  for (const e of c.events) { const k = eventTweakKey(e); if (k) out[k] = e; }
  return out;
}

const noId = (x: unknown) => (x && typeof x === 'object' && 'id' in (x as object) && 'type' in (x as object) ? { ...(x as object), id: undefined } : x);
const same = (a: unknown, b: unknown) => JSON.stringify(noId(a)) === JSON.stringify(noId(b));

/** The scenario as the retirement plan alone would set it (its own events and settings kept, tweaks dropped). */
export function planOnly(s: Seed, c: ForecastConfig): ForecastConfig {
  const stripped: ForecastConfig = { ...c, overrides: undefined };
  // Upserted events keep their other fields from the scenario, so drop tweaked ones to rebuild them from the plan.
  const tweaked = new Set(Object.keys(c.overrides ?? {}));
  stripped.events = c.events.filter((e) => { const k = eventTweakKey(e); return !(k && tweaked.has(k) && UPSERTED.includes(e.type)); });
  return applyRetirementPlan(s, stripped);
}

/** Differences from the plan that the scenario keeps across re-syncs. */
export function planTweaks(s: Seed, c: ForecastConfig): Record<string, unknown> {
  if (!s.retirement || c.follow_retirement === false) return {};
  const mine = planSnapshot(c);
  const plan = planSnapshot(planOnly(s, c));
  const out: Record<string, unknown> = {};
  for (const k of new Set([...Object.keys(mine), ...Object.keys(plan)])) {
    if (!(k in mine)) { if (k.startsWith('event:') || UPSERTED.some((t) => k.startsWith(`${t}:`))) out[k] = null; continue; }
    if (!(k in plan) || !same(mine[k], plan[k])) out[k] = mine[k];
  }
  return out;
}

/** Record the scenario's differences from the plan as tweaks (call before saving a scenario that follows the plan). */
export function withTweaks(s: Seed, c: ForecastConfig): ForecastConfig {
  if (!s.retirement || c.follow_retirement === false) return c;
  const overrides = planTweaks(s, c);
  return { ...c, overrides: Object.keys(overrides).length ? overrides : undefined };
}

function applyTweaks(c: ForecastConfig, ov: Record<string, unknown>): ForecastConfig {
  const out: ForecastConfig = { ...c, overrides: ov, accounts: { ...c.accounts }, events: [...c.events], income: [...c.income] };
  for (const [k, v] of Object.entries(ov)) {
    if ((PLAN_SCALARS as readonly string[]).includes(k)) {
      if (v != null) (out as unknown as Record<string, unknown>)[k] = v;
    } else if (k.startsWith('income:')) {
      const id = k.slice(7);
      out.income = v ? (out.income.some((i) => i.id === id) ? out.income.map((i) => (i.id === id ? (v as IncomeSource) : i)) : [...out.income, v as IncomeSource]) : out.income.filter((i) => i.id !== id);
    } else if (k.startsWith('contribution:')) {
      const id = k.slice(13);
      out.accounts[id] = { ...out.accounts[id], contribution: v == null ? undefined : Number(v) };
    } else {
      const idx = out.events.findIndex((e) => eventTweakKey(e) === k);
      if (v == null) { if (idx >= 0) out.events.splice(idx, 1); } else if (idx >= 0) out.events[idx] = v as ForecastEvent; else out.events.push(v as ForecastEvent);
    }
  }
  return out;
}

/** Undo one tweak (or all): that item follows the retirement plan again. */
export function resetTweak(s: Seed, c: ForecastConfig, key?: string): ForecastConfig {
  const ov = { ...(c.overrides ?? {}) };
  if (key) delete ov[key]; else for (const k of Object.keys(ov)) delete ov[k];
  const base = planOnly(s, { ...c, overrides: c.overrides });
  return withTweaks(s, Object.keys(ov).length ? applyTweaks(base, ov) : { ...base, overrides: undefined });
}

export interface Tweak { key: string; label: string; plan: string; mine: string }

/** Readable list of a scenario's tweaks: what the plan says and what this scenario uses instead. */
export function describeTweaks(s: Seed, c: ForecastConfig): Tweak[] {
  const ov = c.overrides ?? {};
  if (!Object.keys(ov).length) return [];
  const plan = planSnapshot(planOnly(s, c));
  const who = (pid: string) => s.people.find((p) => p.id === pid)?.name.split(' ')[0] ?? 'Someone';
  const ev = (x: unknown) => (x ? describeEvent(x as ForecastEvent, s) : 'Removed');
  const exp = (x: unknown) => { const e = x as ForecastConfig['expenses'] | null; return !e ? '—' : e.use_actual ? `Burn rate (${money(s.expenses?.annual ?? 0)}/yr)` : `${money(e.amount)}/yr`; };
  return Object.keys(ov).map((k) => {
    const [kind, id = ''] = [k.slice(0, k.indexOf(':') < 0 ? k.length : k.indexOf(':')), k.slice(k.indexOf(':') + 1)];
    const p = plan[k], m = ov[k];
    switch (kind) {
      case 'inflation': return { key: k, label: 'Inflation', plan: `${((Number(p) || 0) * 100).toFixed(1)}%`, mine: `${((Number(m) || 0) * 100).toFixed(1)}%` };
      case 'expenses': return { key: k, label: 'Living expenses today', plan: exp(p), mine: exp(m) };
      case 'survivor_expense_pct': return { key: k, label: 'Survivor spending', plan: `${p ?? '—'}%`, mine: `${m ?? '—'}%` };
      case 'class_growth': return { key: k, label: 'Market outlook', plan: p ? 'Plan outlook' : 'Default growth', mine: m ? 'Custom' : 'Default growth' };
      case 'income': return { key: k, label: (m as IncomeSource | null)?.name ?? (p as IncomeSource | null)?.name ?? 'Income', plan: p ? `${money((p as IncomeSource).amount)}/yr` : '—', mine: m ? `${money((m as IncomeSource).amount)}/yr` : 'Removed' };
      case 'contribution': return { key: k, label: `Savings into ${s.accounts.find((a) => a.id === id)?.name ?? 'account'}`, plan: p != null ? `${money(Number(p))}/yr` : '—', mine: m != null ? `${money(Number(m))}/yr` : '—' };
      case 'retire': return { key: k, label: `Retirement (${who(id)})`, plan: p ? `age ${(p as { age: number }).age}` : '—', mine: m ? `age ${(m as { age: number }).age}` : 'Removed' };
      case 'end_of_plan': return { key: k, label: `Planning age (${who(id)})`, plan: p ? `${(p as { age: number }).age}` : '—', mine: m ? `${(m as { age: number }).age}` : 'Removed' };
      case 'social_security': return { key: k, label: `Social Security (${who(id)})`, plan: ev(p), mine: ev(m) };
      default: return { key: k, label: ((m ?? p) as ForecastEvent | null)?.name || EVENT_META[((m ?? p) as ForecastEvent).type]?.label || 'Plan event', plan: ev(p), mine: ev(m) };
    }
  });
}

/** Monthly Social Security when claiming at `age`, from the plan's PIA or the earnings-record estimate. */
export function socialSecurityAt(s: Seed, pid: string, age: number): number | null {
  const pia = s.retirement?.people.find((p) => p.id === pid)?.ss_pia;
  const est = s.social_security[pid];
  const fra = est?.fra_months ?? 67 * 12;
  if (pia != null) return Math.round(pia * claimFactor(fra, age));
  const opt = est?.claim_options.find((o) => o.age === Math.round(age));
  return opt ? Math.round(opt.monthly) : est ? Math.round(est.pia * claimFactor(fra, age)) : null;
}

const OUTLOOK_GROWTH: Record<string, Partial<Record<Cls, number>>> = {
  conservative: { cash: 0.025, taxable: 0.05, tax_deferred: 0.05, roth: 0.05, hsa: 0.05, education: 0.05, real_estate: 0.045 },
  optimistic: { cash: 0.03, taxable: 0.075, tax_deferred: 0.075, roth: 0.075, hsa: 0.075, education: 0.075, real_estate: 0.065 },
};

/** Pay, raises, payroll savings, other income, market outlook and retirement spending phases from the plan (mutates `c`). */
function applyPlanEconomics(s: Seed, c: ForecastConfig): void {
  const plan = s.retirement!;
  const a = (plan.assumptions ?? {}) as SeedRetirement['assumptions'];
  const growth: Growth | undefined = a.salary_growth != null ? { mode: 'increase', rate: Number(a.salary_growth) } : undefined;
  c.income = c.income.map((src) => {
    const p = plan.people.find((x) => src.id === `pay:${x.id}`);
    const seedSrc = s.income.find((x) => x.key === src.id);
    const pay = p ? s.pay?.[p.id] : undefined;
    // A pay figure entered in the plan scales take-home by the same proportion as gross pay.
    const amount = p?.salary != null && seedSrc && pay && pay.base + pay.bonus > 0 ? Math.round(seedSrc.amount * (p.salary + pay.bonus) / (pay.base + pay.bonus)) : src.amount;
    return p ? { ...src, amount, growth: growth ?? src.growth } : src;
  });
  for (const [id, o] of Object.entries(a.accounts ?? {})) {
    if (!s.accounts.some((x) => x.id === id) || (o.annual_contribution == null && o.employer_match == null)) continue;
    const seedAcct = s.accounts.find((x) => x.id === id)!;
    c.accounts = { ...c.accounts, [id]: { ...c.accounts[id], contribution: (o.annual_contribution ?? seedAcct.payroll_contribution) + (o.employer_match ?? 0) } };
  }
  (a.streams ?? []).forEach((x, i) => {
    if (!x.amount) return;
    c.events.push({ id: `ret-stream-${i}`, source: 'retirement', type: 'income', name: x.label, when: { year: x.start_year }, recurring: true, every: 1, end_year: x.end_year,
      amount: Math.round(x.amount * (1 - (TAX_BY_KIND[(x.tax ?? 'ordinary') as keyof typeof TAX_BY_KIND] ?? 0.3))), growth: x.growth ? { mode: 'inflation' } : { mode: 'fixed' }, owner: null, ends_at_retirement: false });
  });
  const outlook = a.wizard?.outlook;
  c.class_growth = outlook && OUTLOOK_GROWTH[outlook] ? { ...OUTLOOK_GROWTH[outlook] } : undefined;
  const phases = [...(a.spending_phases ?? [])].sort((x, y) => x.from_year - y.from_year);
  if (phases.length) {
    const first = phases[0]!.multiplier;
    c.events = c.events.map((e) => (e.type === 'retire' && plan.people.some((p) => p.id === e.owner) ? { ...e, expense_pct: Math.round(first * 100), extra_expenses: 0 } : e));
    let prev = first;
    for (const ph of phases.slice(1)) {
      if (!prev) break;
      c.events.push({ id: `ret-phase-${ph.from_year}`, source: 'retirement', type: 'spending_change', name: 'Spending slows down', when: { year: ph.from_year }, pct: Math.round((ph.multiplier / prev) * 1000) / 10, one_time: 0, end_year: null });
      prev = ph.multiplier;
    }
  }
}

/** Vesting income for RSU-type grants and an exit for options or private shares, from the equity records. */
export function equityEvents(s: Seed, existing: ForecastEvent[]): ForecastEvent[] {
  const out: ForecastEvent[] = [];
  for (const g of s.equity ?? []) {
    if (!g.price) continue;
    const has = (t: EventType) => existing.some((e) => e.type === t && (e as { grant_id?: string | null }).grant_id === g.id);
    const option = ['iso', 'nso', 'sar'].includes(g.type);
    // Private profits interests (MIUs) pay out only at an exit, net of their participation threshold.
    const exitOnly = option || (!g.symbol && ['miu', 'profits_interest'].includes(g.type));
    const timeVesting = g.tranches.filter((t) => t.condition === 'time' || !t.condition);
    if (!exitOnly && timeVesting.length && !has('equity_vesting')) {
      out.push({ id: uid(), source: `equity:${g.id}`, type: 'equity_vesting', name: `${g.company} ${humanize(g.type)} vesting`, grant_id: g.id, owner: g.person_id,
        price: g.price, price_growth: 0, tax_rate: 0.4, stops_at_retirement: true });
    }
    const liquidity = g.tranches.filter((t) => t.condition && t.condition !== 'time').reduce((t, x) => t + x.units, 0);
    if ((exitOnly || !g.symbol || liquidity > 0) && !has('equity_exit')) {
      const shares = g.vested_unexercised + (exitOnly ? g.tranches.reduce((t, x) => t + x.units, 0) : liquidity);
      const y = g.exit_on ? Math.max(s.year + 1, Number(g.exit_on.slice(0, 4))) : Math.max(s.year + 1, ...g.tranches.map((t) => Number(t.date.slice(0, 4))));
      if (shares > 0) {
        out.push({ id: uid(), source: `equity:${g.id}`, type: 'equity_exit', name: `${g.company} exit`, grant_id: g.id, owner: g.person_id, company: g.company, when: { year: y },
          shares: Math.round(shares * 10000) / 10000, price: g.price, strike: exitOnly ? g.strike ?? 0 : 0, price_growth: 0, tax_rate: g.type === 'iso' || (exitOnly && !option) ? 0.2 : 0.37 });
      }
    }
  }
  return out;
}

export interface Suggestion { key: string; title: string; detail: string; apply: (c: ForecastConfig) => ForecastConfig }
/** Things in the records the scenario does not reflect yet. */
export function suggestions(s: Seed, c: ForecastConfig): Suggestion[] {
  const out: Suggestion[] = [];
  const add = (e: ForecastEvent) => (x: ForecastConfig) => ({ ...x, events: [...x.events, e] });
  if (s.retirement && c.follow_retirement === false && c.retirement_sync?.updated_at !== s.retirement.updated_at) {
    out.push({ key: `retirement:${s.retirement.updated_at}`, title: c.retirement_sync ? 'Your retirement plan changed' : `Use your retirement plan (${s.retirement.name})`,
      detail: 'Retirement ages, planning ages, Social Security, pensions, spending, healthcare and life events from Planning \u203a Retirement.',
      apply: (x) => applyRetirementPlan(s, x) });
  }
  for (const e of equityEvents(s, c.events)) {
    out.push({ key: `${e.type}:${(e as { grant_id: string }).grant_id}`, title: e.name ?? EVENT_META[e.type].label,
      detail: e.type === 'equity_vesting' ? 'Future vesting from your equity grants, after tax, until the owner retires.' : 'Options or private shares that only pay out at an exit; set the year and price.',
      apply: add(e) });
  }
  for (const kid of s.people.filter((p) => !p.adult && p.birth_date && (p.age ?? 0) < 18)) {
    if (c.events.some((e) => e.type === 'college' && e.child_id === kid.id)) continue;
    const by = Number(kid.birth_date!.slice(0, 4));
    out.push({ key: `college:${kid.id}`, title: `College for ${kid.name.split(' ')[0]}`, detail: `Four years starting ${by + 18}, paid from a 529 first.`,
      apply: add({ ...newEvent(s, 'college', by + 18), child_id: kid.id, when: { owner: kid.id, age: 18 }, name: `College (${kid.name.split(' ')[0]})` } as ForecastEvent) });
  }
  for (const pid of c.participants) {
    const r = c.events.find((e) => e.type === 'retire' && e.owner === pid) as Extract<ForecastEvent, { type: 'retire' }> | undefined;
    if (r && r.age < 65 && !c.events.some((e) => e.type === 'healthcare' && e.owner === pid)) {
      const name = s.people.find((p) => p.id === pid)?.name.split(' ')[0] ?? '';
      out.push({ key: `healthcare:${pid}`, title: `Health insurance for ${name} until Medicare`, detail: `Retiring at ${r.age} leaves ${65 - r.age} years before Medicare; marketplace coverage is often $12k+ a year per person.`,
        apply: add({ ...newEvent(s, 'healthcare', s.year, pid), name: `Health insurance (${name})` }) });
    }
  }
  return out.filter((x) => !(c.dismissed ?? []).includes(x.key));
}

export function eventYear(s: Seed, w: When | undefined, owner?: string | null): number {
  if (!w) return s.year;
  if (w.year != null) return w.year;
  const by = birthYear(s, w.owner ?? owner);
  return by != null && w.age != null ? by + w.age : s.year;
}

/** Year an event is drawn at on the chart; `events` places health insurance that starts at retirement. */
/** One-line summary of what an event does. */
export function describeEvent(e: ForecastEvent, seed: Seed): string {
  switch (e.type) {
    case 'retire': return `Age ${e.age}; spending ${e.expense_pct}% + ${money(e.extra_expenses)}/yr; ${e.income_reduction}% of pay stops`;
    case 'social_security': return `${money(e.monthly)}/month from ${e.start_age}`;
    case 'end_of_plan': return `Age ${e.age}`;
    case 'income': case 'expense': return `${money(e.amount)}${e.recurring ? `${(e.every ?? 1) > 1 ? ` every ${e.every} yrs` : '/yr'}${e.end_year ? ` through ${e.end_year}` : ''}` : ' once'}`;
    case 'windfall': return `${money(e.amount)}${e.tax_rate ? ` less ${Math.round(e.tax_rate * 100)}% tax` : ''}`;
    case 'buy_home': case 'buy_rental': return `${money(e.price)} ${e.finance ? `with ${e.down_pct}% down, ${(e.rate * 100).toFixed(2)}% for ${e.term} yrs` : 'cash'}${e.type === 'buy_rental' ? `; rent ${money(e.rent_monthly)}/mo` : ''}`;
    case 'have_kid': return `${money(e.yearly)}/yr for ${e.years} yrs + ${money(e.upfront)} upfront`;
    case 'new_job': return `${money(e.take_home)}/yr take-home`;
    case 'career_break': return `${e.income_reduction}% of pay stops`;
    case 'sell_property': return `${seed.property.find((p) => p.id === e.property_id)?.name ?? 'Property'}; ${e.selling_cost_pct}% selling costs${e.tax !== false ? ', after capital-gains tax' : ''}${e.replace_price ? `; buys a ${money(e.replace_price, { compact: true })} replacement` : ''}`;
    case 'college': return `${money(e.yearly)}/yr for ${e.years} yrs${e.aid_pct ? ` less ${e.aid_pct}% aid` : ''}`;
    case 'pension': return `${money(e.annual)}/yr from ${e.start_age}${e.cola ? ` +${(e.cola * 100).toFixed(1)}%/yr` : ''}; survivor ${e.survivor_pct}%`;
    case 'healthcare': return `${money(e.yearly)}/yr ${e.from_retirement ? 'from retirement' : ''} until ${e.until_age}`;
    case 'long_term_care': return `${money(e.yearly)}/yr for ${e.years} yrs from age ${e.age}`;
    case 'buy_car': return `${money(e.price)}${e.replace_every ? `, replaced every ${e.replace_every} yrs` : ''}`;
    case 'renovation': return `${money(e.cost)}; ${e.value_add_pct}% added to value`;
    case 'pay_off_debt': return `Pays off ${seed.debts.find((d) => d.id === e.debt_id)?.name ?? 'a debt'}`;
    case 'surrender_policy': return `Cashes in ${seed.policies?.find((p) => p.id === e.policy_id)?.name ?? 'a policy'}; ${Math.round(e.tax_rate * 100)}% tax on the gain`;
    case 'spending_change': return `Living expenses ${e.pct}%${e.one_time ? ` + ${money(e.one_time)} once` : ''}`;
    case 'equity_vesting': return `At ${money(e.price)}/share less ${Math.round(e.tax_rate * 100)}% tax`;
    case 'equity_exit': return `${Math.round(e.shares).toLocaleString()} at ${money(e.price)}${e.strike ? ` (strike ${money(e.strike)})` : ''} less ${Math.round(e.tax_rate * 100)}% tax`;
  }
}

export function eventAnchor(s: Seed, e: ForecastEvent, events: ForecastEvent[] = []): number {
  const by = (o: string | null | undefined) => birthYear(s, o) ?? s.year;
  switch (e.type) {
    case 'retire': case 'end_of_plan': case 'long_term_care': return by(e.owner) + e.age;
    case 'social_security': case 'pension': return by(e.owner) + Math.ceil(e.start_age);
    case 'career_break': return eventYear(s, e.start, e.owner);
    case 'new_job': return eventYear(s, e.when, e.owner);
    case 'healthcare': {
      if (!e.from_retirement) return eventYear(s, e.when, e.owner);
      const r = events.find((x) => x.type === 'retire' && x.owner === e.owner) as Extract<ForecastEvent, { type: 'retire' }> | undefined;
      return by(e.owner) + (r?.age ?? 65);
    }
    case 'equity_vesting': {
      const g = s.equity?.find((x) => x.id === e.grant_id);
      return g?.tranches.length ? Number(g.tranches[0]!.date.slice(0, 4)) : s.year;
    }
    default: return eventYear(s, e.when);
  }
}

/** Whether an event can be dragged on the chart (some are placed by other records). */
export const movable = (e: ForecastEvent) => e.type !== 'equity_vesting' && !(e.type === 'healthcare' && e.from_retirement);

/** Move an event to a year (dragging): keeps age-based events age-based. */
export function moveEvent(s: Seed, e: ForecastEvent, year: number): ForecastEvent {
  const by = (o?: string | null) => birthYear(s, o) ?? s.year;
  switch (e.type) {
    case 'retire': case 'end_of_plan': case 'long_term_care': return { ...e, age: year - by(e.owner) };
    case 'social_security': return { ...e, start_age: Math.min(70, Math.max(62, year - by(e.owner))) };
    case 'pension': return { ...e, start_age: Math.max(40, year - by(e.owner)) };
    case 'career_break': { const len = eventYear(s, e.end, e.owner) - eventYear(s, e.start, e.owner); return { ...e, start: { year }, end: { year: year + len } }; }
    case 'equity_vesting': return e;
    case 'healthcare': return e.from_retirement ? e : { ...e, when: { year } };
    default: { const w = (e as { when: When }).when; return { ...e, when: w?.age != null && w.owner ? { owner: w.owner, age: year - by(w.owner) } : { year } } as ForecastEvent; }
  }
}

export function newEvent(s: Seed, type: EventType, year: number, owner?: string): ForecastEvent {
  const o = owner ?? s.people.find((p) => p.adult)?.id ?? '';
  const base = { id: uid() };
  const by = birthYear(s, o) ?? year - 40;
  const home = { when: { year }, price: 400000, finance: true, down_pct: 20, term: 30, rate: 0.065, pmi_pct: 1, tax_pct: 1, insurance_pct: 0.5, maintenance_pct: 1, appreciation: 0.03 };
  const grant = s.equity?.find((g) => g.price);
  switch (type) {
    case 'retire': return { ...base, type, owner: o, age: year - by, expense_pct: 100, extra_expenses: 6500, income_reduction: 100 };
    case 'social_security': return { ...base, type, owner: o, start_age: Math.min(70, Math.max(62, year - by)), monthly: 2000 };
    case 'end_of_plan': return { ...base, type, owner: o, age: year - by };
    case 'income': case 'expense': return { ...base, type, when: { year }, amount: 10000, recurring: false, every: 1, end_year: null, growth: { mode: 'inflation' }, owner: null, ends_at_retirement: true };
    case 'windfall': return { ...base, type, when: { year }, amount: 100000, tax_rate: 0, account_id: null };
    case 'buy_home': return { ...base, type, ...home };
    case 'buy_rental': return { ...base, type, ...home, price: 350000, down_pct: 25, rate: 0.07, rent_monthly: 2600, vacancy_pct: 5, rent_costs_pct: 10 };
    case 'have_kid': return { ...base, type, when: { year }, yearly: 18000, years: 13, upfront: 4500 };
    case 'new_job': return { ...base, type, owner: o, when: { year }, take_home: 100000, signing_bonus: 0, reduction: 100 };
    case 'career_break': return { ...base, type, owner: o, start: { year }, end: { year: year + 1 }, expense_pct: 100, income_reduction: 100 };
    case 'sell_property': return { ...base, type, property_id: s.property.find((p) => p.class === 'real_estate')?.id ?? '', when: { year }, selling_cost_pct: 6, expense_change: 0, income_change: 0, tax: true, gains_rate: 0.15, recapture_rate: 0.25, replace_price: 0 };
    case 'college': return { ...base, type, when: { year }, yearly: 35000, years: 4, account_id: s.accounts.find((a) => a.class === 'education')?.id ?? null, growth: { mode: 'increase', rate: 0.05 }, aid_pct: 0, child_id: null };
    case 'pension': return { ...base, type, owner: o, start_age: Math.max(55, Math.min(75, year - by)), annual: 24000, cola: 0, survivor_pct: 50, tax_rate: 0.2 };
    case 'healthcare': return { ...base, type, owner: o, from_retirement: true, until_age: 65, yearly: 14000, growth: { mode: 'increase', rate: 0.05 } };
    case 'long_term_care': return { ...base, type, owner: o, age: Math.max(80, year - by), years: 3, yearly: 90000, growth: { mode: 'increase', rate: 0.04 } };
    case 'buy_car': return { ...base, type, when: { year }, price: 45000, finance: true, down_pct: 20, rate: 0.065, term: 5, replace_every: 8, depreciation: 0.15 };
    case 'renovation': return { ...base, type, when: { year }, cost: 60000, property_id: s.property.find((p) => p.kind === 'primary')?.id ?? s.property.find((p) => p.class === 'real_estate')?.id ?? null, value_add_pct: 60 };
    case 'pay_off_debt': return { ...base, type, debt_id: s.debts[0]?.id ?? '', when: { year } };
    case 'surrender_policy': return { ...base, type, policy_id: s.policies?.find((p) => p.terms)?.id ?? '', when: { year }, tax_rate: 0.35, premiums_in_spending: true };
    case 'spending_change': return { ...base, type, when: { year }, pct: 90, one_time: 0, end_year: null };
    case 'equity_vesting': return { ...base, type, grant_id: grant?.id ?? '', owner: grant?.person_id ?? o, price: grant?.price ?? 0, price_growth: 0, tax_rate: 0.4, stops_at_retirement: true };
    case 'equity_exit': return { ...base, type, grant_id: null, owner: o, company: 'Company', when: { year }, shares: 10000, price: 10, strike: 0, price_growth: 0, tax_rate: 0.2 };
  }
}

/** A new event from a preset. */
export function presetEvent(s: Seed, key: string, year: number, owner?: string): ForecastEvent {
  const p = PRESETS.find((x) => x.key === key)!;
  return { ...newEvent(s, p.type, year, owner), ...p.patch } as ForecastEvent;
}

export interface AccountYear { id: string; name: string; cls: Cls | 'extra'; start: number; contributions: number; deposits: number; growth: number; withdrawals: number; taxes: number; penalties: number; rmd: number; end: number }
export type LineKind = 'work' | 'retirement' | 'living' | 'housing' | 'family' | 'health' | 'tax' | 'other';
export interface Row {
  year: number; ages: Record<string, number | null>; deflator: number; partial: number;
  income: { label: string; amount: number; kind?: LineKind }[]; expenses: { label: string; amount: number; kind?: LineKind }[];
  income_total: number; expense_total: number; debt_payments: number; net: number;
  withdrawals: number; withdrawal_taxes: number; withdrawal_penalties: number; rmd: number; to_savings: number; shortfall: number;
  accounts: AccountYear[]; debts: { id: string; name: string; balance: number; paid: number; interest: number }[];
  property: { id: string; name: string; value: number; cls: PropCls }[];
  assets: number; liabilities: number; net_worth: number; investable: number; events: string[];
  by_class: Partial<Record<Cls | 'extra' | 'insurance' | 'debt', number>>;
  /** Life policies this year: cash (surrender) value while in force, and whether surrendered or paid out. */
  policies: { id: string; name: string; value: number; death_benefit: number; state: PolicyState; year: number | null }[];
  /** Every property still held, including ones left out of net worth (estate use). */
  all_property: { id: string; name: string; cls: PropCls; kind: string; value: number; basis: number | null }[];
  shortfall_debt: number;
}
export interface Result { rows: Row[]; start: number; end: number; retireYear: number | null; issues: string[] }
export type PolicyState = 'in_force' | 'surrendered' | 'paid' | 'ended';
export interface Market { returns?: (year: number, cls: Cls | 'extra', mean: number) => number; inflation?: (year: number) => number }

const grow = (g: Growth | undefined, infl: number) => (!g || g.mode === 'inflation' ? infl : g.mode === 'fixed' ? 0 : g.mode === 'increase' ? (g.rate ?? 0) : -(g.rate ?? 0));

export function rateAt(base: number, schedule: { year: number; rate: number }[] | undefined, year: number): number {
  if (!schedule?.length) return base;
  const pts = [...schedule].sort((a, b) => a.year - b.year);
  if (year <= pts[0]!.year) return pts[0]!.year === year || pts.length === 1 ? pts[0]!.rate : base;
  for (let i = 1; i < pts.length; i++) {
    const a = pts[i - 1]!, b = pts[i]!;
    if (year <= b.year) return a.rate + ((b.rate - a.rate) * (year - a.year)) / (b.year - a.year);
  }
  return pts[pts.length - 1]!.rate;
}

/** Runs the projection. Amounts in config are today's dollars; rows are future (nominal) dollars with a deflator. */
export function simulate(s: Seed, c: ForecastConfig, market: Market = {}): Result {
  const issues: string[] = [];
  const Y0 = s.year;
  const partial = Math.min(1, Math.max(0.05, (Date.UTC(Y0 + 1, 0, 1) - Date.parse(s.today)) / (365 * 86400000)));
  const people = s.people.filter((p) => c.participants.includes(p.id) && p.birth_date);
  const by = (pid: string | null | undefined) => birthYear(s, pid);
  const evs = c.events;
  const anchor = (e: ForecastEvent) => eventAnchor(s, e, evs);
  const endOf = (pid: string) => { const e = evs.find((x) => x.type === 'end_of_plan' && x.owner === pid) as Extract<ForecastEvent, { type: 'end_of_plan' }> | undefined; return (by(pid) ?? Y0) + (e?.age ?? 90); };
  const retireOf = (pid: string) => evs.find((x) => x.type === 'retire' && x.owner === pid) as Extract<ForecastEvent, { type: 'retire' }> | undefined;
  const retireYearOf = (pid: string) => { const r = retireOf(pid); return r ? (by(pid) ?? Y0) + r.age : Infinity; };
  const end = Math.min(Y0 + 99, Math.max(Y0 + 1, ...people.map((p) => endOf(p.id))));

  // State
  type Acc = { id: string; name: string; cls: Cls | 'extra'; owner: string | null; bal: number; set: AccountSettings };
  // A 529 named by a college event is used for it even when left out of the forecast's net worth.
  const forCollege = new Set(evs.flatMap((e) => (e.type === 'college' && e.account_id ? [e.account_id] : [])));
  const accs: Acc[] = s.accounts.filter((a) => (c.accounts[a.id]?.include ?? a.default_include) || forCollege.has(a.id)).map((a) => ({ id: a.id, name: a.name, cls: a.class, owner: a.owner, bal: a.balance, set: c.accounts[a.id] ?? {} }));
  const extra: Acc = { id: 'extra', name: 'Extra Savings', cls: 'extra', owner: null, bal: 0, set: { growth: c.extra_savings_rate } };
  accs.push(extra);
  for (const a of accs) {
    if (['tax_deferred', 'roth', 'hsa'].includes(a.cls) && !a.owner && people.length > 1 && a.set.withdrawal !== 'never') issues.push(`${a.name}: no owner, so early-withdrawal penalties and required distributions use the oldest participant's age.`);
  }
  type Debt = { id: string; name: string; bal: number; rate: number; pmt: number; escrow: number; collateral: string | null; inExp: boolean; paidOffYear: number | null };
  const debts: Debt[] = s.debts.filter((d) => c.debts[d.id]?.include ?? d.default_include).map((d) => {
    const st = c.debts[d.id] ?? {};
    return { id: d.id, name: d.name, bal: d.balance, rate: st.rate ?? d.rate, pmt: st.monthly_payment ?? d.monthly_payment, escrow: d.escrow_monthly, collateral: d.collateral_id, inExp: st.in_living_expenses ?? false, paidOffYear: null };
  });
  for (const d of debts) if (d.pmt <= d.bal * d.rate / 12 && d.bal > 0) issues.push(`${d.name}: the payment does not cover interest, so the balance grows.`);
  type Prop = {
    id: string; name: string; cls: PropCls; kind: string; value: number; rate: number; sold: boolean; included: boolean;
    basis: number | null; depTaken: number; depYearly: number; since: number;
    costPct?: { tax: number; ins: number; maint: number; pmi: number }; loan?: Debt; rent?: { monthly: number; vacancy: number; costs: number; growth?: Growth; start: number };
  };
  const props: Prop[] = s.property.map((p) => ({ id: p.id, name: p.name, cls: p.class, kind: p.kind, value: p.balance, rate: c.property[p.id]?.growth ?? p.growth ?? c.class_growth?.[p.class] ?? DEFAULT_GROWTH[p.class], sold: false,
    included: c.property[p.id]?.include ?? false, basis: p.basis ?? null, depTaken: p.depreciation_taken ?? 0, depYearly: p.depreciation_yearly ?? 0, since: Y0 }));
  const amortized = (loan: number, rate: number, years: number) => { const r = rate / 12, n = years * 12; return r ? (loan * r) / (1 - Math.pow(1 + r, -n)) : loan / n; };
  type Pol = { s: SeedPolicy; proj: Projection | null; include: boolean; state: PolicyState; year: number | null };
  const pols: Pol[] = (s.policies ?? []).map((p) => ({ s: p, proj: p.terms ? projectPolicy(p.terms, { rate: c.policies?.[p.id]?.rate, until: Y0 + 100 }) : null,
    include: c.policies?.[p.id]?.include ?? true, state: 'in_force', year: null }));
  const polRow = (p: Pol, y: number) => p.proj?.rows.find((r) => r.year === y);
  let shortfallDebt = 0;
  let expenseRelief = 0;
  const rows: Row[] = [];
  let infl = 1;
  const idx: Record<number, number> = {};
  let retireYearAll: number | null = people.length ? Math.max(...people.map((p) => retireYearOf(p.id))) : null;
  if (retireYearAll === Infinity) retireYearAll = null;

  for (let y = Y0; y <= end; y++) {
    const frac = y === Y0 ? partial : 1;
    const iRate = market.inflation ? market.inflation(y) : c.inflation;
    if (y > Y0) infl *= 1 + iRate;
    idx[y] = infl;
    // Today's amount inflated to the year it starts, then its own change over time.
    const f = (g: Growth | undefined, from = Y0) => {
      const s0 = Math.max(from, Y0);
      const atStart = idx[Math.min(s0, y)] ?? infl;
      if (s0 >= y) return atStart;
      return !g || g.mode === 'inflation' ? infl : atStart * Math.pow(1 + grow(g, c.inflation), y - s0);
    };
    const ages: Record<string, number | null> = {};
    const alive: Record<string, boolean> = {};
    for (const p of people) { ages[p.id] = y - (by(p.id) ?? y); alive[p.id] = y <= endOf(p.id); }
    if (people.length && !people.some((p) => alive[p.id])) break;
    const working = (pid: string | null) => !pid || (alive[pid] && y < retireYearOf(pid));
    const onBreak = (pid: string | null) => evs.find((e) => e.type === 'career_break' && e.owner === pid && y >= eventYear(s, e.start, e.owner) && y < eventYear(s, e.end, e.owner)) as Extract<ForecastEvent, { type: 'career_break' }> | undefined;
    const income: Row['income'] = [];
    const expenses: Row['expenses'] = [];
    const labels: string[] = [];
    const add = (arr: Row['income'], label: string, amt: number, once = false, kind: LineKind = 'other') => { if (Math.abs(amt) > 0.005) arr.push({ label, amount: once ? amt : amt * frac, kind }); };
    const deposits: { id: string; amt: number }[] = [];
    const first = (pid: string | null | undefined) => s.people.find((p) => p.id === pid)?.name.split(' ')[0] ?? '';

    // ---- income sources
    for (const src of c.income) {
      if (src.owner && !alive[src.owner]) continue;
      let amt = src.amount * f(src.growth);
      if (src.owner) {
        const r = retireOf(src.owner);
        if (r && y >= retireYearOf(src.owner)) amt *= 1 - r.income_reduction / 100;
        const br = onBreak(src.owner);
        if (br) amt *= 1 - br.income_reduction / 100;
        for (const j of evs) if (j.type === 'new_job' && j.owner === src.owner && y >= eventYear(s, j.when, j.owner)) amt *= 1 - j.reduction / 100;
      }
      add(income, src.name, amt, false, 'work');
    }
    // ---- events: income side
    for (const e of evs) {
      const ey = anchor(e);
      if (e.type === 'income' || e.type === 'expense') {
        const every = Math.max(1, e.every ?? 1);
        const on = e.recurring ? y >= ey && (y - ey) % every === 0 && (e.end_year == null || y <= e.end_year) : y === ey;
        if (!on) continue;
        if (e.type === 'income' && e.owner && e.ends_at_retirement !== false && (!alive[e.owner] || y >= retireYearOf(e.owner))) continue;
        const amt = e.amount * f(e.recurring ? e.growth : { mode: 'fixed' }, ey);
        if (e.type === 'income') add(income, e.name || 'Income', amt, !e.recurring); else add(expenses, e.name || 'Expense', amt, !e.recurring);
        if (y === ey) labels.push(e.name || EVENT_META[e.type].label);
      } else if (e.type === 'windfall' && y === ey) {
        const amt = e.amount * f({ mode: 'fixed' }, ey) * (1 - (e.tax_rate ?? 0));
        if (e.account_id && accs.some((a) => a.id === e.account_id)) deposits.push({ id: e.account_id, amt }); else add(income, e.name || 'Windfall', amt, true);
        labels.push(e.name || 'Windfall');
      } else if (e.type === 'new_job' && y >= ey && alive[e.owner] && y < retireYearOf(e.owner)) {
        let amt = e.take_home * f(e.growth, ey);
        const br = onBreak(e.owner);
        if (br) amt *= 1 - br.income_reduction / 100;
        add(income, e.name || 'New job', amt, false, 'work');
        if (y === ey) { add(income, 'Signing bonus', e.signing_bonus * f({ mode: 'fixed' }, ey), true, 'work'); labels.push(e.name || 'New job'); }
      } else if (e.type === 'social_security') {
        const pid = e.owner;
        const age = ages[pid] ?? 0;
        let monthly = alive[pid] && age >= e.start_age ? e.monthly : 0;
        // Survivor keeps the larger of the two benefits.
        for (const o of evs) {
          if (o.type === 'social_security' && o.owner !== pid && alive[pid] && people.some((p) => p.id === o.owner) && !alive[o.owner] && age >= Math.min(e.start_age, 67)) monthly = Math.max(monthly, o.monthly);
        }
        if (monthly > 0) add(income, `Social Security (${first(pid)})`, monthly * 12 * f(e.growth) * (1 - c.ss_tax_rate), false, 'retirement');
        if (y === ey) labels.push(e.name || 'Social Security');
      } else if (e.type === 'pension' && people.some((p) => p.id === e.owner) && y >= ey) {
        const survivor = !alive[e.owner] && people.some((p) => p.id !== e.owner && alive[p.id]);
        if (alive[e.owner] || survivor) {
          const amt = e.annual * f(e.cola ? { mode: 'increase', rate: e.cola } : { mode: 'fixed' }, ey) * (survivor ? e.survivor_pct / 100 : 1) * (1 - e.tax_rate);
          add(income, `${e.name || 'Pension'}${survivor ? ' (survivor)' : ''}`, amt, false, 'retirement');
        }
        if (y === ey) labels.push(e.name || 'Pension');
      } else if (e.type === 'equity_vesting') {
        const g = s.equity?.find((x) => x.id === e.grant_id);
        if (!g || (e.owner && (!alive[e.owner] && people.some((p) => p.id === e.owner)))) continue;
        if (e.stops_at_retirement && e.owner && y >= retireYearOf(e.owner)) continue;
        const units = g.tranches.filter((t) => Number(t.date.slice(0, 4)) === y && (!t.condition || t.condition === 'time')).reduce((t, x) => t + x.units, 0);
        if (units > 0) {
          add(income, `${e.name || `${g.company} vesting`} (after tax)`, units * e.price * Math.pow(1 + e.price_growth, y - Y0) * (1 - e.tax_rate), true);
          if (y === ey) labels.push(e.name || `${g.company} vesting`);
        }
      } else if (e.type === 'equity_exit' && y === ey) {
        const price = e.price * Math.pow(1 + e.price_growth, ey - Y0);
        add(income, `${e.name || `${e.company} exit`} (after tax)`, e.shares * Math.max(0, price - e.strike) * (1 - e.tax_rate), true);
        labels.push(e.name || `${e.company} exit`);
      } else if (e.type === 'surrender_policy' && y === ey) {
        const p = pols.find((x) => x.s.id === e.policy_id && x.state === 'in_force');
        const sv = p?.proj && p.s.terms ? surrenderIn(p.s.terms, p.proj, y, e.tax_rate ?? 0.35) : null;
        if (p && sv) {
          add(income, `Surrender of ${p.s.name} (after tax)`, sv.after_tax, true);
          p.state = 'surrendered'; p.year = y;
          // Premiums stop: they're part of living expenses when spending comes from actual history.
          if (e.premiums_in_spending !== false) expenseRelief += sv.annual_premium / infl;
          labels.push(e.name || `Surrender ${p.s.name}`);
        } else if (p) issues.push(`${p.s.name}: no projected value in ${y}, so its surrender is skipped; fill in the policy's terms under Insurance.`);
      } else if (e.type === 'sell_property' && y === ey) {
        const p = props.find((x) => x.id === e.property_id && !x.sold);
        if (p) {
          const loans = debts.filter((d) => d.collateral === p.id && d.bal > 0);
          const owed = loans.reduce((t, d) => t + d.bal, 0);
          loans.forEach((d) => { d.bal = 0; d.paidOffYear = y; d.escrow = 0; });
          const gross = p.value * (1 - e.selling_cost_pct / 100);
          add(income, `Sale of ${p.name} (after selling costs${owed > 0 ? ' and loan' : ''})`, gross - owed, true);
          if (e.tax !== false) {
            if (p.basis == null) issues.push(`${p.name}: no purchase price on file, so its sale is shown before capital-gains tax.`);
            else {
              // Depreciation taken on a rental is recaptured first (25%); a home you live in excludes $250k of gain per owner.
              const dep = Math.min(p.basis, p.depTaken + p.depYearly * Math.max(0, y - p.since));
              const gain = gross - (p.basis - dep);
              if (gain > 0) {
                const recapture = Math.min(gain, dep);
                const exclusion = p.kind === 'primary' ? 250000 * Math.max(1, Math.min(2, people.filter((x) => alive[x.id]).length)) : 0;
                add(expenses, `Capital-gains tax on ${p.name}`, recapture * (e.recapture_rate ?? 0.25) + Math.max(0, gain - recapture - exclusion) * (e.gains_rate ?? 0.15), true, 'tax');
              }
            }
          }
          p.sold = true;
          labels.push(e.name || `Sell ${p.name}`);
          if (e.replace_price) {
            const price = e.replace_price * f({ mode: 'fixed' }, ey);
            add(expenses, `${e.name || 'Replacement home'}: purchase`, price, true);
            props.push({ id: `${e.id}:home`, name: `${e.name || 'Replacement'} home`, cls: 'real_estate', kind: 'primary', value: price, rate: 0.03, sold: false, included: p.included,
              basis: price, depTaken: 0, depYearly: 0, since: y, costPct: { tax: 1, ins: 0.5, maint: 1, pmi: 0 } });
          }
        }
      }
    }
    // ---- life insurance: the death benefit is paid (income-tax-free) the year after the insured's plan ends.
    for (const p of pols) {
      const who = p.s.insured_id;
      if (p.state !== 'in_force' || !who || !people.some((x) => x.id === who) || y !== endOf(who) + 1) continue;
      const died = endOf(who);
      const pr = polRow(p, died);
      const inForce = (p.s.term_end == null || Number(p.s.term_end.slice(0, 4)) >= died) && !(p.s.group && died >= retireYearOf(who)) && (!p.proj || (pr ? pr.in_force : p.proj.lapse_year == null));
      p.year = died;
      if (!inForce) { p.state = 'ended'; continue; }
      p.state = 'paid';
      if (p.s.pays_household) {
        const paid = pr?.death_benefit ?? p.s.face;
        add(income, `Life insurance on ${first(who)}: ${p.s.name} (${money(paid, { compact: true })} death benefit)`, paid, true);
        labels.push(`${p.s.name} pays`);
      }
    }
    // ---- living expenses
    let base = (c.expenses.use_actual ? (s.expenses?.annual ?? 0) : c.expenses.amount) * f(c.expenses.growth);
    const fired = evs.filter((e) => e.type === 'retire' && people.some((p) => p.id === e.owner) && y >= anchor(e)) as Extract<ForecastEvent, { type: 'retire' }>[];
    if (fired.length) {
      const last = fired.reduce((a, b) => (anchor(b) >= anchor(a) ? b : a));
      base *= last.expense_pct / 100;
    }
    for (const p of people) { const br = onBreak(p.id); if (br) base *= br.expense_pct / 100; }
    if (people.length > 1 && people.some((p) => !alive[p.id])) base *= c.survivor_expense_pct / 100;
    for (const e of evs) {
      if (e.type !== 'spending_change') continue;
      const ey = anchor(e);
      if (y >= ey && (e.end_year == null || y <= e.end_year)) base *= e.pct / 100;
      if (y === ey) { if (e.one_time) add(expenses, `${e.name || 'Spending change'}: one-time cost`, e.one_time * f({ mode: 'fixed' }, ey), true); labels.push(e.name || 'Spending change'); }
    }
    base = Math.max(0, base - expenseRelief * infl);
    add(expenses, 'Living expenses', base, false, 'living');
    for (const r of fired) if (r.extra_expenses) add(expenses, `Retirement extras (${first(r.owner)})`, r.extra_expenses * f(r.growth, anchor(r)), false, 'living');
    for (const e of evs) {
      const ey = anchor(e);
      if (e.type === 'have_kid') {
        if (y === ey) { add(expenses, `${e.name || 'Child'}: upfront`, e.upfront * f({ mode: 'fixed' }, ey), true, 'family'); labels.push(e.name || 'Have a kid'); }
        if (y >= ey && y < ey + e.years) add(expenses, e.name || 'Child costs', e.yearly * f(e.growth, ey), false, 'family');
      } else if (e.type === 'college' && y >= ey && y < ey + e.years) {
        let cost = e.yearly * f(e.growth, ey) * (1 - (e.aid_pct ?? 0) / 100);
        const acct = accs.find((a) => a.id === e.account_id);
        if (acct && acct.bal > 0) { const take = Math.min(acct.bal, cost * frac); acct.bal -= take; cost -= take / frac; }
        add(expenses, e.name || 'College', cost, false, 'family');
        if (y === ey) labels.push(e.name || 'College');
      } else if ((e.type === 'buy_home' || e.type === 'buy_rental') && y >= ey) {
        let p = props.find((x) => x.id === e.id);
        if (y === ey) {
          const price = e.price * f({ mode: 'fixed' }, ey);
          const loan = e.finance ? price * (1 - e.down_pct / 100) : 0;
          const rental = e.type === 'buy_rental';
          add(expenses, `${e.name || (rental ? 'Rental' : 'Home')}: ${e.finance ? 'down payment' : 'purchase'}`, price - loan, true);
          p = { id: e.id, name: e.name || (rental ? 'Rental property' : 'New home'), cls: 'real_estate', kind: rental ? 'rental_ltr' : 'primary', value: price, rate: e.appreciation, sold: false, included: true,
            basis: price, depTaken: 0, depYearly: rental ? (price * 0.8) / 27.5 : 0, since: y,
            costPct: { tax: e.tax_pct, ins: e.insurance_pct, maint: e.maintenance_pct, pmi: e.down_pct < 20 ? e.pmi_pct : 0 },
            rent: rental ? { monthly: e.rent_monthly, vacancy: e.vacancy_pct, costs: e.rent_costs_pct, growth: e.rent_growth, start: ey } : undefined };
          if (loan > 0) {
            const d: Debt = { id: `${e.id}:loan`, name: `${p.name} mortgage`, bal: loan, rate: e.rate, pmt: amortized(loan, e.rate, e.term), escrow: 0, collateral: p.id, inExp: false, paidOffYear: null };
            debts.push(d);
            p.loan = d;
          }
          props.push(p);
          labels.push(e.name || EVENT_META[e.type].label);
        }
        if (p && !p.sold && p.costPct) {
          add(expenses, `${p.name}: tax, insurance, upkeep`, p.value * (p.costPct.tax + p.costPct.ins + p.costPct.maint) / 100, false, 'housing');
          if (p.costPct.pmi && p.loan && p.loan.bal > p.value * 0.8) add(expenses, `${p.name}: PMI`, p.loan.bal * p.costPct.pmi / 100, false, 'housing');
          if (p.rent) add(income, `${p.name}: rent after vacancy and management`, p.rent.monthly * 12 * f(p.rent.growth, p.rent.start) * (1 - p.rent.vacancy / 100) * (1 - p.rent.costs / 100));
        }
      } else if (e.type === 'healthcare' && people.some((p) => p.id === e.owner) && alive[e.owner] && y >= ey && (ages[e.owner] ?? 0) < e.until_age) {
        add(expenses, e.name || `Health insurance (${first(e.owner)})`, e.yearly * f(e.growth), false, 'health');
        if (y === ey) labels.push(e.name || 'Health insurance');
      } else if (e.type === 'long_term_care' && people.some((p) => p.id === e.owner) && alive[e.owner] && y >= ey && y < ey + e.years) {
        add(expenses, e.name || `Long-term care (${first(e.owner)})`, e.yearly * f(e.growth), false, 'health');
        if (y === ey) labels.push(e.name || 'Long-term care');
      } else if (e.type === 'buy_car' && y >= ey && (e.replace_every > 0 ? (y - ey) % e.replace_every === 0 : y === ey)) {
        const k = e.replace_every > 0 ? (y - ey) / e.replace_every : 0;
        const prev = props.find((x) => x.id === `${e.id}:car:${k - 1}` && !x.sold);
        let tradeIn = 0;
        if (prev) {
          const owed = debts.filter((d) => d.collateral === prev.id && d.bal > 0).reduce((t, d) => { const b = d.bal; d.bal = 0; d.paidOffYear = y; return t + b; }, 0);
          tradeIn = prev.value - owed;
          prev.sold = true;
        }
        const price = e.price * f({ mode: 'fixed' }, y);
        const loan = e.finance ? price * (1 - e.down_pct / 100) : 0;
        const cash = price - loan - tradeIn;
        const name = e.name || 'Car';
        if (cash >= 0) add(expenses, `${name}: ${k ? 'replacement' : 'purchase'}${tradeIn ? ' after trade-in' : ''}`, cash, true); else add(income, `${name}: trade-in above down payment`, -cash, true);
        const car: Prop = { id: `${e.id}:car:${k}`, name, cls: 'vehicle', kind: 'vehicle', value: price, rate: -e.depreciation, sold: false, included: true, basis: price, depTaken: 0, depYearly: 0, since: y };
        if (loan > 0) {
          const d: Debt = { id: `${e.id}:car:${k}:loan`, name: `${name} loan`, bal: loan, rate: e.rate, pmt: amortized(loan, e.rate, e.term), escrow: 0, collateral: car.id, inExp: false, paidOffYear: null };
          debts.push(d);
          car.loan = d;
        }
        props.push(car);
        labels.push(k ? `${name} replaced` : name);
      } else if (e.type === 'renovation' && y === ey) {
        const cost = e.cost * f({ mode: 'fixed' }, ey);
        add(expenses, e.name || 'Renovation', cost, true);
        const p = props.find((x) => x.id === e.property_id && !x.sold);
        if (p) { p.value += cost * e.value_add_pct / 100; if (p.basis != null) p.basis += cost; }
        labels.push(e.name || 'Renovation');
      } else if (e.type === 'pay_off_debt' && y === ey) {
        const d = debts.find((x) => x.id === e.debt_id && x.bal > 0);
        if (d) {
          add(expenses, `Pay off ${d.name}`, d.bal, true);
          d.bal = 0; d.paidOffYear = y;
          if (d.inExp) expenseRelief += d.pmt * 12 / infl;
          labels.push(e.name || `Pay off ${d.name}`);
        }
      } else if (e.type === 'sell_property' && y > ey) {
        if (e.expense_change) add(expenses, `After ${e.name || 'selling'}: spending change`, e.expense_change * f({ mode: 'inflation' }, ey));
        if (e.income_change) add(income, `After ${e.name || 'selling'}: income change`, e.income_change * f({ mode: 'inflation' }, ey));
      } else if ((e.type === 'retire' || e.type === 'end_of_plan' || e.type === 'career_break') && y === ey && people.some((p) => p.id === e.owner)) {
        labels.push(e.name || `${first(e.owner)}: ${EVENT_META[e.type].label.toLowerCase()}`);
      }
    }
    // Escrow (property tax and insurance) continues while the property is held, even after the loan is paid off.
    for (const d of debts) {
      if (!d.escrow) continue;
      const p = props.find((x) => x.id === d.collateral);
      if (!p?.sold) add(expenses, `${d.name}: taxes & insurance`, d.escrow * 12 * infl, false, 'housing');
    }
    // ---- debts (monthly amortization)
    let debtPaid = 0;
    const debtRows: Row['debts'] = [];
    for (const d of debts) {
      let paid = 0, interest = 0;
      const months = Math.round(12 * frac);
      for (let m = 0; m < months && d.bal > 0.005; m++) {
        const i = d.bal * d.rate / 12;
        const pay = Math.min(d.pmt, d.bal + i);
        d.bal = d.bal + i - pay;
        paid += pay; interest += i;
      }
      if (d.bal <= 0.005 && d.paidOffYear == null && paid > 0) { d.bal = 0; d.paidOffYear = y; labels.push(`${d.name} paid off`); if (d.inExp) expenseRelief += d.pmt * 12 / infl; }
      debtPaid += paid;
      debtRows.push({ id: d.id, name: d.name, balance: d.bal, paid, interest });
    }
    // ---- accounts: contributions, RMDs, growth
    const ayear: Record<string, AccountYear> = {};
    const ageOf = (a: Acc) => { const pid = a.owner ?? people.reduce<string | null>((o, p) => (o == null || (by(p.id) ?? 0) < (by(o) ?? 0) ? p.id : o), null); return pid ? y - (by(pid) ?? y) : 0; };
    let rmdNet = 0, rmdGross = 0;
    for (const a of accs) {
      const r: AccountYear = { id: a.id, name: a.name, cls: a.cls, start: a.bal, contributions: 0, deposits: 0, growth: 0, withdrawals: 0, taxes: 0, penalties: 0, rmd: 0, end: 0 };
      ayear[a.id] = r;
      if (a.set.contribution && working(a.owner) && !onBreak(a.owner)) r.contributions = a.set.contribution * infl * frac;
      a.bal += r.contributions;
      for (const d of deposits) if (d.id === a.id) { a.bal += d.amt; r.deposits += d.amt; }
      const mean = rateAt(a.set.growth ?? (a.cls === 'extra' ? undefined : c.class_growth?.[a.cls]) ?? DEFAULT_GROWTH[a.cls === 'extra' ? 'cash' : a.cls], a.set.schedule, y);
      const rate = market.returns ? market.returns(y, a.cls, mean) : mean;
      r.growth = (a.bal - (r.contributions + r.deposits) / 2) * (Math.pow(1 + rate, frac) - 1);
      a.bal = Math.max(0, a.bal + r.growth);
      if (a.cls === 'tax_deferred' && a.bal > 0) {
        const age = ageOf(a);
        const ownerBy = a.owner ? by(a.owner) : null;
        const rmdAge = ownerBy != null && ownerBy >= 1960 ? 75 : 73;
        if (age >= rmdAge && (a.owner == null || alive[a.owner])) {
          const take = (a.bal / (ULT[Math.min(age, 100)] ?? 6.4)) * frac;
          a.bal -= take; r.rmd = take;
          const tax = take * (a.set.tax_rate ?? TAX.tax_deferred!);
          r.taxes += tax; rmdGross += take; rmdNet += take - tax;
        }
      }
    }
    if (rmdNet > 0) add(income, 'Required minimum distributions (after tax)', rmdNet, true, 'retirement');
    // ---- property values
    for (const p of props) if (!p.sold && (y > Y0 || frac < 1)) p.value *= Math.pow(1 + (market.returns && p.cls === 'real_estate' ? market.returns(y, 'real_estate', p.rate) : p.rate), frac);

    const incomeTotal = income.reduce((t, x) => t + x.amount, 0);
    const expenseTotal = expenses.reduce((t, x) => t + x.amount, 0);
    let net = incomeTotal - expenseTotal - debtPaid;
    let toSavings = 0, withdrawn = 0, wTax = 0, wPen = 0, short = 0;
    if (net > 0) {
      // Repay any earlier unfunded shortfall first, then savings splits (cascading), remainder to Extra Savings.
      const repay = Math.min(shortfallDebt, net); shortfallDebt -= repay; net -= repay;
      let left = net;
      for (const sp of c.splits) {
        const a = accs.find((x) => x.id === sp.account_id);
        if (!a || left <= 0) continue;
        const amt = sp.mode === 'pct' ? left * sp.value / 100 : Math.min(left, sp.value * infl * frac);
        a.bal += amt; ayear[a.id]!.deposits += amt; left -= amt;
      }
      extra.bal += left; ayear.extra!.deposits += left; toSavings = net;
    } else if (net < 0) {
      let need = -net;
      const order = c.withdrawal_order.length ? c.withdrawal_order : DEFAULT_ORDER;
      for (const cls of order) {
        for (const a of accs.filter((x) => x.cls === cls)) {
          if (need <= 0.005 || a.bal <= 0) continue;
          const w = a.set.withdrawal ?? (cls === 'education' ? 'never' : 'anytime');
          if (w === 'never' || (w === 'start' && y < (a.set.withdrawal_start ?? Y0))) continue;
          const [penRate, penAge] = PENALTY[a.cls as Cls] ?? [0, 0];
          const pen = ageOf(a) < (a.set.penalty_age ?? penAge) ? (a.set.penalty_rate ?? penRate) : 0;
          const taxRate = a.cls === 'taxable' ? (a.set.gain_pct ?? 80) / 100 * (a.set.tax_rate ?? TAX.taxable!) : (a.set.tax_rate ?? TAX[a.cls as Cls] ?? 0);
          const keep = Math.max(0.05, 1 - taxRate - pen);
          const gross = Math.min(a.bal, need / keep);
          a.bal -= gross;
          const r = ayear[a.id]!;
          r.withdrawals += gross; r.taxes += gross * taxRate; r.penalties += gross * pen;
          withdrawn += gross; wTax += gross * taxRate; wPen += gross * pen;
          need -= gross * keep;
        }
      }
      if (need > 0.005) { short = need; shortfallDebt += need; }
    }
    for (const a of accs) ayear[a.id]!.end = a.bal;
    const accountRows = accs.map((a) => ayear[a.id]!).filter((r) => r.id !== 'extra' || Math.abs(r.start) + Math.abs(r.end) > 0.5);
    const investable = accs.reduce((t, a) => t + a.bal, 0);
    const propRows = props.filter((p) => !p.sold && p.included).map((p) => ({ id: p.id, name: p.name, value: p.value, cls: p.cls }));
    const polRows: Row['policies'] = pols.map((p) => {
      const pr = polRow(p, y);
      const live = p.state === 'in_force' && !!pr?.in_force && (!p.s.insured_id || !people.some((x) => x.id === p.s.insured_id) || alive[p.s.insured_id]);
      return { id: p.s.id, name: p.s.name, value: live ? pr!.surrender_value : 0, death_benefit: live ? pr!.death_benefit : p.state === 'in_force' && !p.proj ? p.s.face : 0, state: p.state, year: p.year };
    });
    const cashValue = polRows.reduce((t, p) => t + (pols.find((x) => x.s.id === p.id)!.include ? p.value : 0), 0);
    const assets = investable + propRows.reduce((t, p) => t + p.value, 0) + cashValue;
    const liabilities = debts.reduce((t, d) => t + Math.max(0, d.bal), 0) + shortfallDebt;
    const byClass: Partial<Record<Cls | 'extra' | 'insurance' | 'debt', number>> = { debt: -liabilities };
    if (cashValue) byClass.insurance = cashValue;
    for (const a of accs) byClass[a.cls] = (byClass[a.cls] ?? 0) + a.bal;
    for (const p of propRows) byClass[p.cls] = (byClass[p.cls] ?? 0) + p.value;
    rows.push({
      year: y, ages, deflator: infl, partial: frac, income, expenses, income_total: incomeTotal, expense_total: expenseTotal, debt_payments: debtPaid,
      net: incomeTotal - expenseTotal - debtPaid, withdrawals: withdrawn, withdrawal_taxes: wTax, withdrawal_penalties: wPen, rmd: rmdGross, to_savings: toSavings, shortfall: short,
      accounts: accountRows, debts: debtRows, property: propRows, assets, liabilities, net_worth: assets - liabilities, investable: investable - shortfallDebt, events: labels, by_class: byClass,
      all_property: props.filter((p) => !p.sold).map((p) => ({ id: p.id, name: p.name, cls: p.cls, kind: p.kind, value: p.value, basis: p.basis })),
      shortfall_debt: shortfallDebt, policies: polRows,
    });
  }
  return { rows, start: Y0, end, retireYear: retireYearAll, issues };
}

export interface Stats { nwEoy: number; nwAtRetirement: number | null; retireAges: { name: string; age: number }[]; nwEnd: number; firstShortfall: number | null; endYear: number }
export function stats(s: Seed, c: ForecastConfig, r: Result): Stats {
  const v = (row: Row | undefined, k: 'net_worth' | 'investable') => (row ? (c.display === 'today' ? row[k] / row.deflator : row[k]) : 0);
  const atRet = r.retireYear != null ? r.rows.find((x) => x.year === r.retireYear! - 1) ?? r.rows[0] : undefined;
  return {
    nwEoy: v(r.rows[0], 'net_worth'), nwAtRetirement: atRet ? v(atRet, 'investable') : null,
    retireAges: c.events.filter((e) => e.type === 'retire' && c.participants.includes(e.owner)).map((e) => ({ name: s.people.find((p) => p.id === (e as { owner: string }).owner)?.name.split(' ')[0] ?? '', age: (e as { age: number }).age })),
    nwEnd: v(r.rows[r.rows.length - 1], 'net_worth'), firstShortfall: r.rows.find((x) => x.shortfall > 1)?.year ?? null, endYear: r.end,
  };
}

/** Seeded PRNG (mulberry32) and normal draws (Box-Muller) for reproducible Monte Carlo. */
function rng(seed: number) {
  let a = seed >>> 0;
  const u = () => { a = (a + 0x6d2b79f5) >>> 0; let t = a; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };
  return () => { let x = 0; while (x === 0) x = u(); return Math.sqrt(-2 * Math.log(x)) * Math.cos(2 * Math.PI * u()); };
}
const VOL: Record<string, number> = { checking: 0, cash: 0.01, extra: 0.01, taxable: 0.16, tax_deferred: 0.16, roth: 0.16, hsa: 0.16, education: 0.16, real_estate: 0.08, vehicle: 0.02 };

export interface Chance { probability: number; paths: number; target: number; bands: { year: number; p10: number; p50: number; p90: number }[]; failedByShortfall: number; failedByTarget: number }
/** Chance of success: share of simulated futures (random returns with one market factor, random inflation) with no shortfall that end at or above the target (today's dollars). */
export function chanceOfSuccess(s: Seed, c: ForecastConfig, paths = 1000, seed = 20261122): Chance {
  const nrm = rng(seed);
  const nw: number[][] = [];
  let ok = 0, badShort = 0, badTarget = 0;
  for (let i = 0; i < paths; i++) {
    const z: Record<number, number> = {}, e: Record<string, number> = {}, inf: Record<number, number> = {};
    const shock = (y: number) => (z[y] ??= nrm());
    const res = simulate(s, c, {
      returns: (y, cls, mean) => { const sd = VOL[cls] ?? 0.1; if (!sd) return mean; const k = `${y}:${cls}`; e[k] ??= nrm(); return mean + sd * (0.85 * shock(y) + 0.53 * e[k]!); },
      inflation: (y) => (inf[y] ??= Math.max(-0.02, c.inflation + 0.012 * nrm())),
    });
    const last = res.rows[res.rows.length - 1];
    const real = last ? last.net_worth / last.deflator : 0;
    const shortfall = res.rows.some((r) => r.shortfall > 1);
    if (shortfall) badShort++; else if (real < c.success_target) badTarget++; else ok++;
    nw.push(res.rows.map((r) => (c.display === 'today' ? r.net_worth / r.deflator : r.net_worth)));
  }
  const base = simulate(s, c);
  const bands = base.rows.map((r, idx) => {
    const col = nw.map((p) => p[idx] ?? p[p.length - 1] ?? 0).sort((a, b) => a - b);
    const q = (p: number) => col[Math.min(col.length - 1, Math.floor(p * col.length))]!;
    return { year: r.year, p10: q(0.1), p50: q(0.5), p90: q(0.9) };
  });
  return { probability: ok / paths, paths, target: c.success_target, bands, failedByShortfall: badShort, failedByTarget: badTarget };
}

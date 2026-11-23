/**
 * Forecasting engine: a deterministic yearly household projection (floats; planning estimates, not ledger values).
 * Pure functions of (seed, config, market path) so the chart can update live while events are dragged, and Monte Carlo
 * reuses the same simulation with random returns and inflation.
 */

export type Cls = 'checking' | 'cash' | 'taxable' | 'tax_deferred' | 'roth' | 'hsa' | 'education' | 'real_estate' | 'vehicle';
export type WithdrawCls = 'extra' | 'checking' | 'cash' | 'taxable' | 'tax_deferred' | 'roth' | 'hsa' | 'education';

export interface SeedPerson { id: string; name: string; birth_date: string | null; age: number | null; adult: boolean; life_expectancy_age: number | null }
export interface SeedAccount { id: string; name: string; kind: string; class: Cls; owner: string | null; balance: number; payroll_contribution: number; default_include: boolean; note: string | null }
export interface SeedDebt { id: string; name: string; kind: string; balance: number; rate: number; monthly_payment: number; escrow_monthly: number; collateral_id: string | null; default_include: boolean; note: string | null }
export interface SeedProperty { id: string; name: string; kind: string; class: 'real_estate' | 'vehicle'; balance: number }
export interface Seed {
  today: string; year: number; scope_id?: string | null; people: SeedPerson[];
  income: { key: string; name: string; owner: string; amount: number; basis: string | null }[];
  expenses: { annual: number; monthly: number; months: number; by_category: { category: string; monthly: number }[] } | null;
  accounts: SeedAccount[]; debts: SeedDebt[]; property: SeedProperty[];
  social_security: Record<string, { pia: number; fra_months: number; claim_options: { age: number; monthly: number }[]; method: string }>;
  goals: { id: string; title: string; kind: string; target_amount: string | null; target_date: string }[];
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

interface EventBase { id: string; name?: string; color?: string }
export type ForecastEvent = EventBase & (
  | { type: 'retire'; owner: string; age: number; expense_pct: number; extra_expenses: number; income_reduction: number; growth?: Growth }
  | { type: 'social_security'; owner: string; start_age: number; monthly: number; growth?: Growth }
  | { type: 'end_of_plan'; owner: string; age: number }
  | { type: 'income' | 'expense'; when: When; amount: number; recurring: boolean; every?: number; end_year?: number | null; growth?: Growth; owner?: string | null; ends_at_retirement?: boolean }
  | { type: 'windfall'; when: When; amount: number; tax_rate?: number }
  | { type: 'buy_home'; when: When; price: number; finance: boolean; down_pct: number; term: number; rate: number; pmi_pct: number; tax_pct: number; insurance_pct: number; maintenance_pct: number; appreciation: number; growth?: Growth }
  | { type: 'have_kid'; when: When; yearly: number; years: number; upfront: number; growth?: Growth }
  | { type: 'new_job'; owner: string; when: When; take_home: number; signing_bonus: number; reduction: number; growth?: Growth }
  | { type: 'career_break'; owner: string; start: When; end: When; expense_pct: number; income_reduction: number }
  | { type: 'sell_property'; property_id: string; when: When; selling_cost_pct: number; expense_change: number }
  | { type: 'college'; when: When; yearly: number; years: number; account_id?: string | null; growth?: Growth }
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
  events: ForecastEvent[];
  success_target: number;
}

export const DEFAULT_GROWTH: Record<Cls, number> = { checking: 0, cash: 0.03, taxable: 0.07, tax_deferred: 0.07, roth: 0.07, hsa: 0.07, education: 0.07, real_estate: 0.03, vehicle: -0.15 };
export const CLASS_LABEL: Record<Cls | 'extra', string> = {
  extra: 'Extra Savings', checking: 'Checking', cash: 'Cash & savings', taxable: 'Taxable investments', tax_deferred: 'Tax-deferred (401k/IRA)', roth: 'Tax-free (Roth)',
  hsa: 'HSA', education: 'Education (529)', real_estate: 'Real estate', vehicle: 'Vehicles',
};
export const DEFAULT_ORDER: WithdrawCls[] = ['extra', 'checking', 'cash', 'taxable', 'tax_deferred', 'roth', 'hsa'];
const PENALTY: Partial<Record<Cls, [number, number]>> = { tax_deferred: [0.10, 59.5], roth: [0.10, 59.5], hsa: [0.20, 65] };
const TAX: Partial<Record<Cls, number>> = { taxable: 0.15, tax_deferred: 0.20, roth: 0, hsa: 0 };
// IRS Uniform Lifetime Table divisors (ages 72-100).
const ULT: Record<number, number> = { 72: 27.4, 73: 26.5, 74: 25.5, 75: 24.6, 76: 23.7, 77: 22.9, 78: 22.0, 79: 21.1, 80: 20.2, 81: 19.4, 82: 18.5, 83: 17.7, 84: 16.8, 85: 16.0,
  86: 15.2, 87: 14.4, 88: 13.7, 89: 12.9, 90: 12.2, 91: 11.5, 92: 10.8, 93: 10.1, 94: 9.5, 95: 8.9, 96: 8.4, 97: 7.8, 98: 7.3, 99: 6.8, 100: 6.4 };

export const EVENT_META: Record<EventType, { label: string; icon: string; color: string; hint: string }> = {
  retire: { label: 'Retire', icon: '☀', color: '#a8823a', hint: 'Stop working: income stops, spending changes' },
  social_security: { label: 'Social Security', icon: '$', color: '#2f5a7a', hint: 'Benefits start' },
  end_of_plan: { label: 'End of plan', icon: '◦', color: '#6b6f6a', hint: 'Planning age' },
  income: { label: 'Income', icon: '+', color: '#1f3a33', hint: 'Side income, pension, rental, RSU vesting' },
  expense: { label: 'Expense', icon: '−', color: '#9b3b2e', hint: 'Car, vacation, renovation, wedding' },
  windfall: { label: 'Windfall', icon: '★', color: '#5b6b3a', hint: 'Inheritance, buyout, bonus' },
  buy_home: { label: 'Buy a home', icon: '⌂', color: '#7a4f2f', hint: 'Down payment, mortgage, taxes, upkeep' },
  have_kid: { label: 'Have a kid', icon: '♥', color: '#8a3b5a', hint: 'Upfront and yearly child costs' },
  new_job: { label: 'New job', icon: '⇄', color: '#3a6b6b', hint: 'New take-home pay and bonus' },
  career_break: { label: 'Career break', icon: '‖', color: '#6b5a8a', hint: 'Sabbatical or part-time' },
  sell_property: { label: 'Sell a property', icon: '⇲', color: '#7a6a2f', hint: 'Downsize or sell a rental' },
  college: { label: 'College', icon: '🎓', color: '#2f4a7a', hint: 'Tuition, from the 529 first' },
};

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
    events, success_target: 0,
  };
}

export function eventYear(s: Seed, w: When | undefined, owner?: string | null): number {
  if (!w) return s.year;
  if (w.year != null) return w.year;
  const by = birthYear(s, w.owner ?? owner);
  return by != null && w.age != null ? by + w.age : s.year;
}

/** Year an event is drawn at on the chart. */
export function eventAnchor(s: Seed, e: ForecastEvent): number {
  switch (e.type) {
    case 'retire': case 'end_of_plan': return (birthYear(s, e.owner) ?? s.year) + e.age;
    case 'social_security': return (birthYear(s, e.owner) ?? s.year) + Math.ceil(e.start_age);
    case 'career_break': return eventYear(s, e.start, e.owner);
    case 'new_job': return eventYear(s, e.when, e.owner);
    default: return eventYear(s, e.when);
  }
}

/** Move an event to a year (dragging): keeps age-based events age-based. */
export function moveEvent(s: Seed, e: ForecastEvent, year: number): ForecastEvent {
  const by = (o?: string | null) => birthYear(s, o) ?? s.year;
  switch (e.type) {
    case 'retire': case 'end_of_plan': return { ...e, age: year - by(e.owner) };
    case 'social_security': return { ...e, start_age: Math.min(70, Math.max(62, year - by(e.owner))) };
    case 'career_break': { const len = eventYear(s, e.end, e.owner) - eventYear(s, e.start, e.owner); return { ...e, start: { year }, end: { year: year + len } }; }
    default: { const w = (e as { when: When }).when; return { ...e, when: w?.age != null && w.owner ? { owner: w.owner, age: year - by(w.owner) } : { year } } as ForecastEvent; }
  }
}

export function newEvent(s: Seed, type: EventType, year: number, owner?: string): ForecastEvent {
  const o = owner ?? s.people.find((p) => p.adult)?.id ?? '';
  const base = { id: uid() };
  const by = birthYear(s, o) ?? year - 40;
  switch (type) {
    case 'retire': return { ...base, type, owner: o, age: year - by, expense_pct: 100, extra_expenses: 6500, income_reduction: 100 };
    case 'social_security': return { ...base, type, owner: o, start_age: Math.min(70, Math.max(62, year - by)), monthly: 2000 };
    case 'end_of_plan': return { ...base, type, owner: o, age: year - by };
    case 'income': case 'expense': return { ...base, type, when: { year }, amount: 10000, recurring: false, every: 1, end_year: null, growth: { mode: 'inflation' }, owner: null, ends_at_retirement: true };
    case 'windfall': return { ...base, type, when: { year }, amount: 100000, tax_rate: 0 };
    case 'buy_home': return { ...base, type, when: { year }, price: 400000, finance: true, down_pct: 20, term: 30, rate: 0.065, pmi_pct: 1, tax_pct: 1, insurance_pct: 0.5, maintenance_pct: 1, appreciation: 0.03 };
    case 'have_kid': return { ...base, type, when: { year }, yearly: 18000, years: 13, upfront: 4500 };
    case 'new_job': return { ...base, type, owner: o, when: { year }, take_home: 100000, signing_bonus: 0, reduction: 100 };
    case 'career_break': return { ...base, type, owner: o, start: { year }, end: { year: year + 1 }, expense_pct: 100, income_reduction: 100 };
    case 'sell_property': return { ...base, type, property_id: s.property[0]?.id ?? '', when: { year }, selling_cost_pct: 6, expense_change: 0 };
    case 'college': return { ...base, type, when: { year }, yearly: 35000, years: 4, account_id: s.accounts.find((a) => a.class === 'education')?.id ?? null };
  }
}

export interface AccountYear { id: string; name: string; cls: Cls | 'extra'; start: number; contributions: number; deposits: number; growth: number; withdrawals: number; taxes: number; penalties: number; rmd: number; end: number }
export interface Row {
  year: number; ages: Record<string, number | null>; deflator: number; partial: number;
  income: { label: string; amount: number }[]; expenses: { label: string; amount: number }[];
  income_total: number; expense_total: number; debt_payments: number; net: number;
  withdrawals: number; withdrawal_taxes: number; withdrawal_penalties: number; rmd: number; to_savings: number; shortfall: number;
  accounts: AccountYear[]; debts: { id: string; name: string; balance: number; paid: number; interest: number }[];
  property: { id: string; name: string; value: number }[];
  assets: number; liabilities: number; net_worth: number; investable: number; events: string[];
}
export interface Result { rows: Row[]; start: number; end: number; retireYear: number | null; issues: string[] }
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
  const endOf = (pid: string) => { const e = evs.find((x) => x.type === 'end_of_plan' && x.owner === pid) as Extract<ForecastEvent, { type: 'end_of_plan' }> | undefined; return (by(pid) ?? Y0) + (e?.age ?? 90); };
  const retireOf = (pid: string) => evs.find((x) => x.type === 'retire' && x.owner === pid) as Extract<ForecastEvent, { type: 'retire' }> | undefined;
  const retireYearOf = (pid: string) => { const r = retireOf(pid); return r ? (by(pid) ?? Y0) + r.age : Infinity; };
  const end = Math.min(Y0 + 99, Math.max(Y0 + 1, ...people.map((p) => endOf(p.id))));

  // State
  type Acc = { id: string; name: string; cls: Cls | 'extra'; owner: string | null; bal: number; set: AccountSettings };
  const accs: Acc[] = s.accounts.filter((a) => c.accounts[a.id]?.include ?? a.default_include).map((a) => ({ id: a.id, name: a.name, cls: a.class, owner: a.owner, bal: a.balance, set: c.accounts[a.id] ?? {} }));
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
  type Prop = { id: string; name: string; cls: 'real_estate' | 'vehicle'; value: number; rate: number; sold: boolean; included: boolean; costPct?: { tax: number; ins: number; maint: number; pmi: number }; loan?: Debt };
  const props: Prop[] = s.property.map((p) => ({ id: p.id, name: p.name, cls: p.class, value: p.balance, rate: c.property[p.id]?.growth ?? DEFAULT_GROWTH[p.class], sold: false, included: c.property[p.id]?.include ?? false }));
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
    const add = (arr: Row['income'], label: string, amt: number, once = false) => { if (Math.abs(amt) > 0.005) arr.push({ label, amount: once ? amt : amt * frac }); };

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
      add(income, src.name, amt);
    }
    // ---- events: income side
    for (const e of evs) {
      const ey = eventAnchor(s, e);
      if (e.type === 'income' || e.type === 'expense') {
        const every = Math.max(1, e.every ?? 1);
        const on = e.recurring ? y >= ey && (y - ey) % every === 0 && (e.end_year == null || y <= e.end_year) : y === ey;
        if (!on) continue;
        if (e.type === 'income' && e.owner && e.ends_at_retirement !== false && (!alive[e.owner] || y >= retireYearOf(e.owner))) continue;
        const amt = e.amount * f(e.recurring ? e.growth : { mode: 'fixed' }, ey);
        if (e.type === 'income') add(income, e.name || 'Income', amt, !e.recurring); else add(expenses, e.name || 'Expense', amt, !e.recurring);
        if (y === ey) labels.push(e.name || EVENT_META[e.type].label);
      } else if (e.type === 'windfall' && y === ey) {
        add(income, e.name || 'Windfall', e.amount * f({ mode: 'fixed' }, ey) * (1 - (e.tax_rate ?? 0)), true);
        labels.push(e.name || 'Windfall');
      } else if (e.type === 'new_job' && y >= ey && alive[e.owner] && y < retireYearOf(e.owner)) {
        let amt = e.take_home * f(e.growth, ey);
        const br = onBreak(e.owner);
        if (br) amt *= 1 - br.income_reduction / 100;
        add(income, e.name || 'New job', amt);
        if (y === ey) { add(income, 'Signing bonus', e.signing_bonus * f({ mode: 'fixed' }, ey), true); labels.push(e.name || 'New job'); }
      } else if (e.type === 'social_security') {
        const pid = e.owner;
        const age = ages[pid] ?? 0;
        let monthly = alive[pid] && age >= e.start_age ? e.monthly : 0;
        // Survivor keeps the larger of the two benefits.
        for (const o of evs) {
          if (o.type === 'social_security' && o.owner !== pid && alive[pid] && people.some((p) => p.id === o.owner) && !alive[o.owner] && age >= Math.min(e.start_age, 67)) monthly = Math.max(monthly, o.monthly);
        }
        if (monthly > 0) add(income, `Social Security (${people.find((p) => p.id === pid)?.name.split(' ')[0] ?? ''})`, monthly * 12 * f(e.growth) * (1 - c.ss_tax_rate));
        if (y === ey) labels.push(e.name || 'Social Security');
      } else if (e.type === 'sell_property' && y === ey) {
        const p = props.find((x) => x.id === e.property_id && !x.sold);
        if (p) {
          const loans = debts.filter((d) => d.collateral === p.id && d.bal > 0);
          const owed = loans.reduce((t, d) => t + d.bal, 0);
          loans.forEach((d) => { d.bal = 0; d.paidOffYear = y; d.escrow = 0; });
          add(income, `Sale of ${p.name} (net of costs and loan)`, p.value * (1 - e.selling_cost_pct / 100) - owed, true);
          p.sold = true;
          labels.push(e.name || `Sell ${p.name}`);
        }
      }
    }
    // ---- living expenses
    let base = (c.expenses.use_actual ? (s.expenses?.annual ?? 0) : c.expenses.amount) * f(c.expenses.growth);
    const fired = evs.filter((e) => e.type === 'retire' && people.some((p) => p.id === e.owner) && y >= eventAnchor(s, e)) as Extract<ForecastEvent, { type: 'retire' }>[];
    if (fired.length) {
      const last = fired.reduce((a, b) => (eventAnchor(s, b) >= eventAnchor(s, a) ? b : a));
      base *= last.expense_pct / 100;
    }
    for (const p of people) { const br = onBreak(p.id); if (br) base *= br.expense_pct / 100; }
    if (people.length > 1 && people.some((p) => !alive[p.id])) base *= c.survivor_expense_pct / 100;
    base = Math.max(0, base - expenseRelief * infl);
    add(expenses, 'Living expenses', base);
    for (const r of fired) if (r.extra_expenses) add(expenses, `Retirement extras (${people.find((p) => p.id === r.owner)?.name.split(' ')[0] ?? ''})`, r.extra_expenses * f(r.growth, eventAnchor(s, r)));
    for (const e of evs) {
      const ey = eventAnchor(s, e);
      if (e.type === 'have_kid') {
        if (y === ey) { add(expenses, `${e.name || 'Child'}: upfront`, e.upfront * f({ mode: 'fixed' }, ey), true); labels.push(e.name || 'Have a kid'); }
        if (y >= ey && y < ey + e.years) add(expenses, e.name || 'Child costs', e.yearly * f(e.growth, ey));
      } else if (e.type === 'college' && y >= ey && y < ey + e.years) {
        let cost = e.yearly * f(e.growth, ey);
        const acct = accs.find((a) => a.id === e.account_id);
        if (acct && acct.bal > 0) { const take = Math.min(acct.bal, cost * frac); acct.bal -= take; cost -= take / frac; }
        add(expenses, e.name || 'College', cost);
        if (y === ey) labels.push(e.name || 'College');
      } else if (e.type === 'buy_home' && y >= ey) {
        let p = props.find((x) => x.id === e.id);
        if (y === ey) {
          const price = e.price * f({ mode: 'fixed' }, ey);
          const loan = e.finance ? price * (1 - e.down_pct / 100) : 0;
          add(expenses, `${e.name || 'Home'}: ${e.finance ? 'down payment' : 'purchase'}`, price - loan, true);
          p = { id: e.id, name: e.name || 'New home', cls: 'real_estate', value: price, rate: e.appreciation, sold: false, included: true, costPct: { tax: e.tax_pct, ins: e.insurance_pct, maint: e.maintenance_pct, pmi: e.down_pct < 20 ? e.pmi_pct : 0 } };
          if (loan > 0) {
            const r = e.rate / 12, n = e.term * 12;
            const d: Debt = { id: `${e.id}:loan`, name: `${p.name} mortgage`, bal: loan, rate: e.rate, pmt: r ? (loan * r) / (1 - Math.pow(1 + r, -n)) : loan / n, escrow: 0, collateral: p.id, inExp: false, paidOffYear: null };
            debts.push(d);
            p.loan = d;
          }
          props.push(p);
          labels.push(e.name || 'Buy a home');
        }
        if (p && !p.sold && p.costPct) {
          add(expenses, `${p.name}: tax, insurance, upkeep`, p.value * (p.costPct.tax + p.costPct.ins + p.costPct.maint) / 100);
          if (p.costPct.pmi && p.loan && p.loan.bal > p.value * 0.8) add(expenses, `${p.name}: PMI`, p.loan.bal * p.costPct.pmi / 100);
        }
      } else if (e.type === 'sell_property' && y > ey && e.expense_change) {
        add(expenses, `After selling: spending change`, e.expense_change * f({ mode: 'inflation' }, ey));
      } else if ((e.type === 'retire' || e.type === 'end_of_plan' || e.type === 'career_break') && y === ey && people.some((p) => p.id === e.owner)) {
        labels.push(e.name || `${people.find((p) => p.id === e.owner)?.name.split(' ')[0]}: ${EVENT_META[e.type].label.toLowerCase()}`);
      }
    }
    // Escrow (property tax and insurance) continues while the property is held, even after the loan is paid off.
    for (const d of debts) {
      if (!d.escrow) continue;
      const p = props.find((x) => x.id === d.collateral);
      if (!p?.sold) add(expenses, `${d.name}: taxes & insurance`, d.escrow * 12 * infl);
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
      const mean = rateAt(a.set.growth ?? DEFAULT_GROWTH[a.cls === 'extra' ? 'cash' : a.cls], a.set.schedule, y);
      const rate = market.returns ? market.returns(y, a.cls, mean) : mean;
      r.growth = (a.bal - r.contributions / 2) * (Math.pow(1 + rate, frac) - 1);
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
    if (rmdNet > 0) add(income, 'Required minimum distributions (after tax)', rmdNet, true);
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
    const propRows = props.filter((p) => !p.sold && p.included).map((p) => ({ id: p.id, name: p.name, value: p.value }));
    const assets = investable + propRows.reduce((t, p) => t + p.value, 0);
    const liabilities = debts.reduce((t, d) => t + Math.max(0, d.bal), 0) + shortfallDebt;
    rows.push({
      year: y, ages, deflator: infl, partial: frac, income, expenses, income_total: incomeTotal, expense_total: expenseTotal, debt_payments: debtPaid,
      net: incomeTotal - expenseTotal - debtPaid, withdrawals: withdrawn, withdrawal_taxes: wTax, withdrawal_penalties: wPen, rmd: rmdGross, to_savings: toSavings, shortfall: short,
      accounts: accountRows, debts: debtRows, property: propRows, assets, liabilities, net_worth: assets - liabilities, investable: investable - shortfallDebt, events: labels,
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

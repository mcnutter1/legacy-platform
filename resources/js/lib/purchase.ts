/**
 * Purchase-scenario model for a home or rental the family is considering. Planning projection in floats (not ledger
 * money): financing, carrying costs, long- and short-term rental economics, a year-by-year hold with sale, and buy vs.
 * rent for personal use. Pure functions of the inputs so the same numbers show on cards, the detail page and in tests.
 */

export type Use = 'personal' | 'second_home' | 'long_term_rental' | 'short_term_rental' | 'mixed';

export interface Assumptions {
  price: number; closing_pct: number; points_pct: number; inspection: number; renovation: number; furnishing: number;
  financing: 'mortgage' | 'cash'; down_pct: number; rate: number; term_years: number; interest_only_years: number; pmi_rate: number;
  property_tax: number; insurance: number; hoa_monthly: number; maintenance_pct: number; utilities_monthly: number; capex_pct: number;
  appreciation: number; inflation: number; rent_growth: number; hold_years: number; selling_pct: number;
  rent_alternative_monthly: number; invest_return: number; sec121: boolean;
  ltr_rent_monthly: number; ltr_vacancy: number; ltr_management: number; ltr_leasing_months: number; ltr_owner_utilities: boolean;
  str_nightly: number; str_occupancy: number; str_avg_stay: number; str_cleaning_fee: number; str_cleaning_cost: number; str_platform_fee: number;
  str_management: number; str_supplies_monthly: number; str_personal_nights: number;
  marginal_rate: number; cap_gains_rate: number; land_share: number;
}

export interface ScenarioFacts {
  price?: string | number | null; estimated_value?: string | number | null; last_sale_price?: string | number | null; annual_property_tax?: string | number | null;
  assessed_land?: string | number | null; assessed_total?: string | number | null; living_area_sqft?: number | null; use?: Use | string | null;
}

const n = (v: unknown) => (v == null || v === '' || !Number.isFinite(Number(v)) ? null : Number(v));

/** Reasonable starting assumptions from what the records say; every one is editable. */
export function defaultAssumptions(f: ScenarioFacts): Assumptions {
  const price = n(f.price) ?? n(f.estimated_value) ?? n(f.last_sale_price) ?? 0;
  const assessed = n(f.assessed_total), land = n(f.assessed_land);
  const ltr = Math.round((price * 0.0065) / 25) * 25;
  return {
    price, closing_pct: 0.025, points_pct: 0, inspection: 1500, renovation: 0, furnishing: f.use === 'short_term_rental' ? Math.round(price * 0.04 / 1000) * 1000 : 0,
    financing: 'mortgage', down_pct: 0.2, rate: 0.0675, term_years: 30, interest_only_years: 0, pmi_rate: 0.005,
    property_tax: n(f.annual_property_tax) ?? Math.round(price * 0.02), insurance: Math.round(price * 0.0045), hoa_monthly: 0, maintenance_pct: 0.01, utilities_monthly: 350, capex_pct: 0.05,
    appreciation: 0.035, inflation: 0.03, rent_growth: 0.03, hold_years: 10, selling_pct: 0.06,
    rent_alternative_monthly: ltr, invest_return: 0.06, sec121: true,
    ltr_rent_monthly: ltr, ltr_vacancy: 0.05, ltr_management: 0.08, ltr_leasing_months: 0.5, ltr_owner_utilities: false,
    str_nightly: Math.round((ltr * 12 / 365) * 2.6 / 5) * 5, str_occupancy: 0.6, str_avg_stay: 4, str_cleaning_fee: 175, str_cleaning_cost: 150, str_platform_fee: 0.03,
    str_management: 0.2, str_supplies_monthly: 150, str_personal_nights: 0,
    marginal_rate: 0.35, cap_gains_rate: 0.238, land_share: assessed && land != null && assessed > 0 ? Math.min(0.9, Math.max(0.05, land / assessed)) : 0.25,
  };
}

/** Stored assumptions over the defaults (fields added later fall back to defaults). */
export function withDefaults(stored: Partial<Assumptions> | null | undefined, f: ScenarioFacts): Assumptions {
  return { ...defaultAssumptions(f), ...(stored ?? {}) };
}

export function payment(principal: number, rate: number, years: number): number {
  if (principal <= 0 || years <= 0) return 0;
  const r = rate / 12, k = years * 12;
  return r === 0 ? principal / k : (principal * r) / (1 - (1 + r) ** -k);
}

export interface Upfront { down: number; closing: number; points: number; inspection: number; renovation: number; furnishing: number; total: number }
export interface Loan { amount: number; ltv: number; monthly_pi: number; io_monthly: number; pmi_monthly: number; pmi_until_month: number | null }

export function loanOf(a: Assumptions): Loan {
  const amount = a.financing === 'cash' ? 0 : Math.max(0, a.price * (1 - a.down_pct));
  const io = Math.min(a.interest_only_years, a.term_years);
  const monthly_pi = payment(amount, a.rate, a.term_years - io);
  const pmi = amount > 0 && amount / (a.price || 1) > 0.8 ? (amount * a.pmi_rate) / 12 : 0;
  let until: number | null = null;
  if (pmi) {
    let bal = amount;
    for (let m = 1; m <= a.term_years * 12; m++) {
      bal -= m <= io * 12 ? 0 : monthly_pi - bal * (a.rate / 12);
      if (bal <= a.price * 0.78) { until = m; break; }
    }
  }
  return { amount, ltv: amount / (a.price || 1), monthly_pi, io_monthly: (amount * a.rate) / 12, pmi_monthly: pmi, pmi_until_month: until };
}

export function upfrontOf(a: Assumptions, loan: Loan): Upfront {
  const down = a.price - loan.amount, closing = a.price * a.closing_pct, points = loan.amount * a.points_pct;
  return { down, closing, points, inspection: a.inspection, renovation: a.renovation, furnishing: a.furnishing, total: down + closing + points + a.inspection + a.renovation + a.furnishing };
}

/** Interest, principal and PMI paid in each year of the hold, and the balance at each year end. */
export function amortize(a: Assumptions, loan: Loan, years: number) {
  const out: { year: number; interest: number; principal: number; pmi: number; balance: number; payments: number }[] = [];
  let bal = loan.amount;
  for (let y = 1; y <= years; y++) {
    let interest = 0, principal = 0, pmi = 0;
    for (let m = (y - 1) * 12 + 1; m <= y * 12; m++) {
      if (bal <= 0.005) break;
      const i = bal * (a.rate / 12);
      const p = m <= a.interest_only_years * 12 ? 0 : Math.min(bal, loan.monthly_pi - i);
      interest += i; principal += p; bal -= p;
      if (loan.pmi_monthly && (loan.pmi_until_month == null || m < loan.pmi_until_month)) pmi += loan.pmi_monthly;
    }
    out.push({ year: y, interest, principal, pmi, balance: Math.max(0, bal), payments: interest + principal });
  }
  return out;
}

export interface Operating {
  gross: number; vacancy: number; effective: number; lines: { label: string; amount: number }[]; opex: number; noi: number;
  nights?: number; stays?: number; adr?: number; occupancy?: number;
}

/** Owner costs that don't depend on how the property is used, in year y (1-based), growing with inflation and value. */
function ownerCosts(a: Assumptions, y: number, value: number) {
  const g = (1 + a.inflation) ** (y - 1);
  return { tax: a.property_tax * g, insurance: a.insurance * g, hoa: a.hoa_monthly * 12 * g, maintenance: value * a.maintenance_pct, utilities: a.utilities_monthly * 12 * g };
}

export function longTerm(a: Assumptions, y: number, value: number): Operating {
  const g = (1 + a.rent_growth) ** (y - 1);
  const gross = a.ltr_rent_monthly * 12 * g;
  const vacancy = gross * a.ltr_vacancy, effective = gross - vacancy;
  const c = ownerCosts(a, y, value);
  const lines = [
    { label: 'Property tax', amount: c.tax }, { label: 'Insurance', amount: c.insurance }, { label: 'HOA', amount: c.hoa }, { label: 'Maintenance', amount: c.maintenance },
    { label: 'Capital reserve', amount: gross * a.capex_pct }, { label: 'Management', amount: effective * a.ltr_management },
    { label: 'Leasing fees', amount: (a.ltr_rent_monthly * g * a.ltr_leasing_months) }, ...(a.ltr_owner_utilities ? [{ label: 'Utilities', amount: c.utilities }] : []),
  ].filter((l) => l.amount > 0.5);
  const opex = lines.reduce((s, l) => s + l.amount, 0);
  return { gross, vacancy, effective, lines, opex, noi: effective - opex };
}

export function shortTerm(a: Assumptions, y: number, value: number): Operating {
  const g = (1 + a.rent_growth) ** (y - 1), gi = (1 + a.inflation) ** (y - 1);
  const available = Math.max(0, 365 - a.str_personal_nights);
  const nights = available * a.str_occupancy, stays = a.str_avg_stay > 0 ? nights / a.str_avg_stay : 0;
  const rent = nights * a.str_nightly * g, cleaningFees = stays * a.str_cleaning_fee * gi;
  const gross = rent + cleaningFees;
  const c = ownerCosts(a, y, value);
  const lines = [
    { label: 'Platform fees', amount: gross * a.str_platform_fee }, { label: 'Management', amount: rent * a.str_management },
    { label: 'Cleaning', amount: stays * a.str_cleaning_cost * gi }, { label: 'Supplies', amount: a.str_supplies_monthly * 12 * gi },
    { label: 'Utilities & internet', amount: c.utilities }, { label: 'Property tax', amount: c.tax }, { label: 'Insurance', amount: c.insurance }, { label: 'HOA', amount: c.hoa },
    { label: 'Maintenance', amount: c.maintenance }, { label: 'Capital reserve', amount: rent * a.capex_pct },
  ].filter((l) => l.amount > 0.5);
  const opex = lines.reduce((s, l) => s + l.amount, 0);
  return { gross, vacancy: 0, effective: gross, lines, opex, noi: gross - opex, nights, stays, adr: a.str_nightly * g, occupancy: a.str_occupancy };
}

export interface YearRow {
  year: number; value: number; balance: number; equity: number; interest: number; principal: number; pmi: number;
  owner_cost: number; rent_alternative: number;
  ltr: { noi: number; cash_flow: number; depreciation: number; taxable: number; tax: number; after_tax: number };
  str: { noi: number; cash_flow: number; depreciation: number; taxable: number; tax: number; after_tax: number };
}

const isRental = (u: string) => u === 'long_term_rental' || u === 'short_term_rental' || u === 'mixed';

/** Depreciable life: residential rental is 27.5 years; short stays averaging 7 nights or less are treated like lodging (39 years). */
export const strRecoveryYears = (a: Assumptions) => (a.str_avg_stay <= 7 ? 39 : 27.5);

export function irr(flows: number[]): number | null {
  const npv = (r: number) => flows.reduce((s, f, i) => s + f / (1 + r) ** i, 0);
  let lo = -0.99, hi = 1.5;
  if (npv(lo) * npv(hi) > 0) return null;
  for (let i = 0; i < 200; i++) {
    const mid = (lo + hi) / 2;
    if (npv(lo) * npv(mid) <= 0) hi = mid; else lo = mid;
  }
  return (lo + hi) / 2;
}

export interface Exit { value: number; selling: number; balance: number; proceeds: number; gain: number; recapture: number; tax: number; after_tax: number }

export function analyze(a: Assumptions, use: Use | string) {
  const loan = loanOf(a);
  const up = upfrontOf(a, loan);
  const years = Math.max(1, Math.min(40, Math.round(a.hold_years)));
  const am = amortize(a, loan, years);
  const basis = a.price + a.price * a.closing_pct + a.renovation;
  const building = basis * (1 - a.land_share);
  const depLtr = building / 27.5, depStr = building / strRecoveryYears(a);
  const depFor = (k: 'ltr' | 'str', y: number) => (k === 'ltr' ? (y <= 27 ? depLtr : 0) : (y <= 39 ? depStr : 0) + (y <= 5 ? a.furnishing / 5 : 0));
  const rows: YearRow[] = [];
  let value = a.price + a.renovation;
  for (let y = 1; y <= years; y++) {
    const startValue = value;
    value = value * (1 + a.appreciation);
    const yr = am[y - 1]!;
    const debt = yr.payments + yr.pmi;
    const c = ownerCosts(a, y, startValue);
    const owner_cost = debt + c.tax + c.insurance + c.hoa + c.maintenance;
    const rent_alternative = a.rent_alternative_monthly * 12 * (1 + a.rent_growth) ** (y - 1);
    const rental = (op: Operating, k: 'ltr' | 'str') => {
      const d = depFor(k, y);
      const taxable = op.noi - yr.interest - yr.pmi - d;
      const tax = Math.max(0, taxable) * a.marginal_rate;
      const cash_flow = op.noi - debt;
      return { noi: op.noi, cash_flow, depreciation: d, taxable, tax, after_tax: cash_flow - tax };
    };
    rows.push({ year: y, value, balance: yr.balance, equity: value - yr.balance, interest: yr.interest, principal: yr.principal, pmi: yr.pmi, owner_cost, rent_alternative,
      ltr: rental(longTerm(a, y, startValue), 'ltr'), str: rental(shortTerm(a, y, startValue), 'str') });
  }
  const last = rows[rows.length - 1]!;
  const exitFor = (kind: 'ltr' | 'str' | 'personal'): Exit => {
    const selling = last.value * a.selling_pct;
    const proceeds = last.value - selling - last.balance;
    const depTaken = kind === 'personal' ? 0 : rows.reduce((s, r) => s + r[kind].depreciation, 0);
    const adjBasis = basis + (kind === 'str' ? a.furnishing : 0) - depTaken;
    const gain = last.value - selling - adjBasis;
    const excl = kind === 'personal' && a.sec121 ? 500000 : 0;
    const recapture = Math.min(Math.max(0, gain), depTaken);
    const tax = recapture * 0.25 + Math.max(0, gain - recapture - excl) * a.cap_gains_rate;
    return { value: last.value, selling, balance: last.balance, proceeds, gain, recapture, tax, after_tax: proceeds - tax };
  };
  const exits = { ltr: exitFor('ltr'), str: exitFor('str'), personal: exitFor('personal') };
  const flows = (k: 'ltr' | 'str') => [-up.total, ...rows.map((r, i) => r[k].after_tax + (i === rows.length - 1 ? exits[k].after_tax : 0))];
  const year1 = { ltr: longTerm(a, 1, a.price), str: shortTerm(a, 1, a.price) };
  const debtService = (am[0]?.payments ?? 0) + (am[0]?.pmi ?? 0);
  const metrics = (op: Operating, k: 'ltr' | 'str') => ({
    cap_rate: a.price ? op.noi / a.price : null, cash_flow: op.noi - debtService, cash_on_cash: up.total ? (op.noi - debtService) / up.total : null,
    dscr: debtService ? op.noi / debtService : null, irr: irr(flows(k)), total_profit: flows(k).reduce((s, f) => s + f, 0),
    break_even_occupancy: k === 'str' && op.nights != null && op.gross > 0 ? Math.min(1, ((op.opex + debtService) / op.gross) * a.str_occupancy) : null,
  });
  // Buy vs. rent: the renter invests what the buyer put down, plus any month the renter's costs are lower.
  let portfolio = up.total, rentPaid = 0, ownPaid = 0, breakEven: number | null = null;
  const compare = rows.map((r) => {
    portfolio = portfolio * (1 + a.invest_return) + Math.max(0, r.owner_cost - r.rent_alternative);
    rentPaid += r.rent_alternative; ownPaid += r.owner_cost;
    const ownerNet = r.value * (1 - a.selling_pct) - r.balance;
    if (breakEven == null && ownerNet >= portfolio) breakEven = r.year;
    return { year: r.year, owner_net_worth: ownerNet, renter_net_worth: portfolio, own_paid: ownPaid, rent_paid: rentPaid };
  });
  const c1 = ownerCosts(a, 1, a.price);
  const monthly = { pi: a.interest_only_years > 0 ? loan.io_monthly : loan.monthly_pi, pmi: loan.pmi_monthly, tax: c1.tax / 12, insurance: c1.insurance / 12, hoa: c1.hoa / 12,
    maintenance: c1.maintenance / 12, utilities: c1.utilities / 12 };
  return {
    loan, upfront: up, rows, exits, year1, monthly, monthly_total: Object.values(monthly).reduce((s, v) => s + v, 0),
    ltr: metrics(year1.ltr, 'ltr'), str: metrics(year1.str, 'str'), compare, break_even_year: breakEven as number | null,
    depreciation: { building, ltr: depLtr, str: depStr, furnishing: a.furnishing / 5, str_years: strRecoveryYears(a) }, rental: isRental(use),
  };
}

export type Analysis = ReturnType<typeof analyze>;

/** Monthly principal & interest across down payments and rates around the chosen ones. */
export function paymentGrid(a: Assumptions) {
  const downs = [...new Set([0.05, 0.1, 0.2, 0.25, 0.3, a.down_pct].map((d) => Math.round(d * 1000) / 1000))].sort((x, y) => x - y);
  const rates = [-0.01, -0.005, 0, 0.005, 0.01].map((d) => Math.round((a.rate + d) * 10000) / 10000).filter((r) => r > 0);
  return { downs, rates, cells: downs.map((d) => rates.map((r) => payment(a.price * (1 - d), r, a.term_years))) };
}

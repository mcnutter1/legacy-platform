import { describe, expect, it } from 'vitest';
import { fitCoiGrowth, missingTerms, projectPolicy, surrenderIn, type PolicyTerms } from '../lib/cashValue';
import { defaultConfig, simulate, type ForecastConfig, type Seed, type SeedPolicy } from '../lib/forecast';
import { DEFAULT_ASSUMPTIONS, estateAt, survivorAt, type EstateFacts } from '../lib/estate';

// A fictional universal life policy; every charge off unless a test turns it on.
const terms = (over: Partial<PolicyTerms> = {}): PolicyTerms => ({
  account_value: 10000, as_of: '2030-12-31', issue_date: '2025-01-01', face: 500000, premium: 100, premium_frequency: 'monthly', loan_balance: 0, cost_basis: 60000,
  surrender_charge: null, surrender_charge_ends: null, credited_rate: 0, guaranteed_rate: 0, premium_load_pct: 0, monthly_policy_fee: 0, monthly_coi: 0, coi_growth: 0,
  rop_anniversaries: [], lapse_protection_to_age: null, insured_id: 'a', insured_birth_date: '1980-06-01', ...over,
});

describe('cash value projection', () => {
  it('rolls premiums, the premium charge and fees forward month by month', () => {
    const p = projectPolicy(terms({ premium_load_pct: 0.05, monthly_policy_fee: 20 }));
    const y = p.rows[0]!;
    expect(y.year).toBe(2031);
    // 10,000 + 12 x 100 x 95% - 12 x 20 = 10,900; premiums paid rise from 60,000 to 61,200.
    expect(y.account_value).toBeCloseTo(10900, 6);
    expect(y.basis).toBe(61200);
    expect(y.charges).toBeCloseTo(240, 6);
    expect(y.age).toBe(51);
    expect(y.policy_year).toBe(7);
  });

  it('credits interest at the annual rate, compounded monthly', () => {
    const p = projectPolicy(terms({ premium: 0, credited_rate: 0.05 }));
    expect(p.rows[0]!.account_value).toBeCloseTo(10500, 4);
    expect(projectPolicy(terms({ premium: 0, credited_rate: 0.05 }), { rate: 0.02 }).rows[0]!.account_value).toBeCloseTo(10200, 4);
  });

  it('charges cost of insurance on the amount at risk, rising each year', () => {
    // 49 a month on (500,000 - 10,000) at risk = 0.1 per 1,000; no premium, so the amount at risk grows as value falls.
    const p = projectPolicy(terms({ premium: 0, monthly_coi: 49, coi_growth: 0 }));
    expect(p.rows[0]!.charges).toBeGreaterThan(49 * 12);
    expect(p.rows[0]!.charges).toBeLessThan(49.2 * 12);
    const rising = projectPolicy(terms({ premium: 0, monthly_coi: 49, coi_growth: 0.1 }));
    expect(rising.rows[1]!.charges).toBeGreaterThan(p.rows[1]!.charges * 1.09);
  });

  it('grades the surrender charge off over its last year and nets out loans', () => {
    const p = projectPolicy(terms({ premium: 0, surrender_charge: 1200, surrender_charge_ends: '2032-07-01', loan_balance: 2000 }));
    // End of 2031: six months left, so half the charge.
    expect(p.rows[0]!.surrender_charge).toBeCloseTo(600, 6);
    expect(p.rows[0]!.surrender_value).toBeCloseTo(10000 - 600 - 2000, 6);
    expect(p.rows[1]!.surrender_charge).toBe(0);
    expect(p.rows[0]!.death_benefit).toBe(498000);
  });

  it('pays back premiums in a return-of-premium window', () => {
    const p = projectPolicy(terms({ rop_anniversaries: [10] }));
    // Opens on the 10th anniversary (2035-01-01): 60,000 plus 49 monthly premiums (Jan 2031 - Jan 2035).
    expect(p.rop_windows[0]).toMatchObject({ anniversary: 10, opens: '2035-01-01', value: 64900 });
    expect(p.rows.find((r) => r.year === 2035)!.rop_value).toBe(64900);
    const s = surrenderIn(terms({ rop_anniversaries: [10] }), p, 2035, 0.3)!;
    expect(s).toMatchObject({ rop: true, value: 64900, gain: 0, tax: 0 });
  });

  it('keeps the death benefit under lapse protection, and lapses without it', () => {
    const drain = { premium: 0, monthly_policy_fee: 1000 };
    const protectedP = projectPolicy(terms({ ...drain, lapse_protection_to_age: 90 }));
    expect(protectedP.protected_from).toBe(2031);
    expect(protectedP.rows.find((r) => r.year === 2060)!.death_benefit).toBe(500000);
    expect(protectedP.lapse_year).toBe(2071);
    const lapsing = projectPolicy(terms(drain));
    expect(lapsing.lapse_year).toBe(2031);
    expect(lapsing.rows).toHaveLength(1);
    expect(lapsing.rows[0]!.in_force).toBe(false);
  });

  it('taxes only the gain over premiums paid on surrender', () => {
    const t = terms({ premium: 0, cost_basis: 4000 });
    const s = surrenderIn(t, projectPolicy(t), 2031, 0.3)!;
    // 10,000 surrender value - 4,000 basis = 6,000 gain x 30% = 1,800.
    expect(s).toMatchObject({ value: 10000, basis: 4000, gain: 6000, after_tax: 8200 });
    expect(s.tax).toBeCloseTo(1800, 6);
  });

  it('fits the cost-of-insurance increase to an illustrated value', () => {
    const t = terms({ monthly_coi: 40, coi_growth: 0.09, credited_rate: 0.04 });
    const target = projectPolicy(t, { until: 2050 }).rows.find((r) => r.year === 2050)!.account_value;
    expect(fitCoiGrowth({ ...t, coi_growth: null }, [{ year: 2050, account_value: target }], 0.04)).toBeCloseTo(0.09, 3);
  });

  it('lists what is missing', () => {
    expect(missingTerms(terms({ account_value: null, credited_rate: null, guaranteed_rate: null, monthly_coi: null, monthly_policy_fee: null }))).toHaveLength(3);
  });
});

const policy = (over: Partial<SeedPolicy> = {}): SeedPolicy => ({ id: 'ul', name: 'Example UL', kind: 'universal_life', face: 500000, term_end: null, insured_id: 'a', group: false, pays_household: true,
  terms: terms({ as_of: '2029-12-31', premium: 0 }), ...over });
const seed = (over: Partial<Seed> = {}): Seed => ({
  today: '2030-01-01', year: 2030,
  people: [{ id: 'a', name: 'Example One', birth_date: '1980-06-01', age: 49, adult: true, life_expectancy_age: null },
    { id: 'b', name: 'Example Two', birth_date: '1982-06-01', age: 47, adult: true, life_expectancy_age: null },
    { id: 'k', name: 'Example Kid', birth_date: '2020-01-01', age: 10, adult: false, life_expectancy_age: null }],
  income: [{ key: 'pay:a', name: 'Pay A', owner: 'a', amount: 100000, basis: null }], expenses: { annual: 0, monthly: 0, months: 12, by_category: [] },
  accounts: [{ id: 'brk', name: 'Brokerage', kind: 'brokerage', class: 'taxable', owner: null, balance: 100000, payroll_contribution: 0, default_include: true, note: null }],
  debts: [], property: [], social_security: {}, goals: [], policies: [policy()], ...over,
});
const flat = (s: Seed): ForecastConfig => {
  const c = defaultConfig(s);
  return { ...c, inflation: 0, extra_savings_rate: 0, accounts: { brk: { growth: 0 } }, events: c.events.filter((e) => e.type === 'end_of_plan') };
};

describe('policies in the forecast', () => {
  it('counts the cash value in net worth and cashes it in on surrender', () => {
    const s = seed();
    const c = flat(s);
    const before = simulate(s, c).rows[0]!;
    expect(before.by_class.insurance).toBeCloseTo(10000, 6);
    expect(before.net_worth).toBeCloseTo(100000 + 100000 + 10000, 6);
    c.events.push({ id: 's', type: 'surrender_policy', policy_id: 'ul', when: { year: 2031 }, tax_rate: 0.3, premiums_in_spending: false });
    const r = simulate(s, c);
    const y = r.rows.find((x) => x.year === 2031)!;
    // Surrender value 10,000 over 60,000 of premiums: no gain, no tax.
    expect(y.income.find((i) => i.label === 'Surrender of Example UL (after tax)')!.amount).toBeCloseTo(10000, 6);
    expect(y.by_class.insurance).toBeUndefined();
    expect(y.policies[0]).toMatchObject({ state: 'surrendered', year: 2031 });
  });

  it('pays the death benefit to the survivor the year after the insured\u2019s plan ends', () => {
    const s = seed({ policies: [policy({ id: 'term', name: 'Example term', kind: 'term_life', terms: null, term_end: '2050-01-01', face: 1000000 })] });
    const c = flat(s);
    c.events = c.events.map((e) => (e.type === 'end_of_plan' && e.owner === 'a' ? { ...e, age: 55 } : e));
    const r = simulate(s, c);
    expect(r.rows.find((x) => x.year === 2036)!.income.find((i) => i.label.startsWith('Life insurance'))!.amount).toBe(1000000);
    expect(r.rows.find((x) => x.year === 2036)!.policies[0]).toMatchObject({ state: 'paid', year: 2035 });
    // After the term ends, nothing is paid.
    const late = flat(s);
    late.events = late.events.map((e) => (e.type === 'end_of_plan' && e.owner === 'a' ? { ...e, age: 75 } : e));
    expect(simulate(s, late).rows.some((x) => x.income.some((i) => i.label.startsWith('Life insurance')))).toBe(false);
  });
});

const facts: EstateFacts = {
  year: 2030, exemption: { amount: 15000000, year: 2030, source: 'test' },
  people: [{ id: 'a', name: 'Example One', birth_date: '1980-06-01', role: 'adult', married: true }, { id: 'b', name: 'Example Two', birth_date: '1982-06-01', role: 'adult', married: true },
    { id: 'k', name: 'Example Kid', birth_date: '2020-01-01', role: 'child', married: false }],
  trusts: [], policies: [{ id: 'term', name: 'Example term', kind: 'term_life', face_amount: 1000000, insured: ['a'], owner_type: 'person', owner_id: 'a', owner_is_trust: false, term_end: '2050-01-01', employer_sponsored: false, has_beneficiary: true }],
  accounts: [], in_trust: [], documents: [], roles: [], scenarios: [], latest_run: null,
};

describe('survivor outlook', () => {
  it('models one spouse dying: insurance to the survivor, then the children inherit at the survivor\u2019s death', () => {
    const s = seed({ policies: [policy({ id: 'term', name: 'Example term', kind: 'term_life', terms: null, term_end: '2050-01-01', face: 1000000 })] });
    const c = flat(s);
    const o = survivorAt(s, c, facts, 'a', 2032);
    expect(o.survivor).toBe('b');
    expect(o.insurance_total).toBe(1000000);
    expect(o.inherited.find((x) => x.label === 'Taxable investments')!.amount).toBeCloseTo(100000, 6);
    // The decedent's pay stops after the death year.
    expect(o.next!.income.find((i) => i.label === 'Pay A')).toBeUndefined();
    expect(o.survivor_end).toBe(1982 + 90);
    // The policy was paid in 2033, so the second death doesn't count it again.
    expect(o.heirs_at_end.policies[0]).toMatchObject({ status: 'paid' });
    expect(o.heirs_at_end.insurance_in).toHaveLength(0);
    expect(o.notes.some((n) => n.includes('Form 706'))).toBe(true);
    // Without the death, the same year counts the policy in the estate.
    const both = estateAt(s, c, simulate(s, c), facts, 2032, 2032);
    expect(both.insurance_in).toHaveLength(1);
  });

  it('pays off debts after the death when asked, and itemizes debts left out of the forecast', () => {
    const mortgage = { id: 'm', name: 'Example mortgage', kind: 'mortgage', balance: 200000, rate: 0, monthly_payment: 2000, escrow_monthly: 0, collateral_id: null, default_include: true, note: null };
    const card = { ...mortgage, id: 'cc', name: 'Example card', kind: 'credit_card', balance: 5000, monthly_payment: 0, default_include: false };
    const s = seed({ debts: [mortgage, card], policies: [policy({ id: 'term', name: 'Example term', kind: 'term_life', terms: null, term_end: '2050-01-01', face: 1000000 })] });
    const c = flat(s);
    c.debts = { m: { include: true }, cc: { include: false } };
    const paid = survivorAt(s, c, facts, 'a', 2032);
    // 200,000 less 24,000 a year for 2030-2032 = 128,000 owed at the end of 2032, paid in 2033.
    expect(paid.debts.map((d) => [d.name, d.amount, d.in_forecast])).toEqual([['Example mortgage', 128000, true], ['Example card', 5000, false]]);
    expect(paid.debts_paid).toBeCloseTo(128000, 6);
    expect(paid.payments_stopped).toBe(24000);
    expect(paid.next!.debts.find((d) => d.id === 'm')!.balance).toBe(0);
    const kept = survivorAt(s, c, facts, 'a', 2032, { ...DEFAULT_ASSUMPTIONS, pay_debts: false });
    expect(kept.debts_paid).toBe(0);
    expect(kept.next!.debts.find((d) => d.id === 'm')!.balance).toBeCloseTo(104000, 6);
    // The both-die estate deducts each debt, including the card left out of the forecast.
    const o = estateAt(s, c, simulate(s, c), facts, 2032, 2032);
    expect(o.debts).toBeCloseTo(133000, 6);
  });
});

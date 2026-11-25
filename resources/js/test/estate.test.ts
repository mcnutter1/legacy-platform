import { describe, expect, it } from 'vitest';
import { applyRetirementPlan, defaultConfig, effectiveConfig, simulate, type ForecastConfig, type Seed } from '../lib/forecast';
import { estateAt, readiness, tentativeTax, type EstateFacts } from '../lib/estate';

const seed: Seed = {
  today: '2030-01-01', year: 2030,
  people: [
    { id: 'a', name: 'Example One', birth_date: '1980-06-01', age: 49, adult: true, life_expectancy_age: null },
    { id: 'b', name: 'Example Two', birth_date: '1982-06-01', age: 47, adult: true, life_expectancy_age: null },
    { id: 'k1', name: 'Example Kid', birth_date: '2018-01-01', age: 12, adult: false, life_expectancy_age: null },
    { id: 'k2', name: 'Example Kid Two', birth_date: '2021-01-01', age: 9, adult: false, life_expectancy_age: null },
  ],
  income: [], expenses: { annual: 0, monthly: 0, months: 12, by_category: [] },
  accounts: [
    { id: 'brk', name: 'Brokerage', kind: 'brokerage', class: 'taxable', owner: null, balance: 2000000, payroll_contribution: 0, default_include: true, note: null },
    { id: 'ira', name: 'IRA', kind: 'ira', class: 'tax_deferred', owner: 'a', balance: 1000000, payroll_contribution: 0, default_include: true, note: null },
  ],
  debts: [], property: [{ id: 'home', name: 'Example Home', kind: 'primary', class: 'real_estate', balance: 1000000, basis: 400000 }],
  social_security: {}, goals: [],
};
const facts = (over: Partial<EstateFacts> = {}): EstateFacts => ({
  year: 2030, exemption: { amount: 15000000, year: 2030, source: 'test' },
  people: [{ id: 'a', name: 'Example One', birth_date: '1980-06-01', role: 'adult', married: true }, { id: 'b', name: 'Example Two', birth_date: '1982-06-01', role: 'adult', married: true },
    { id: 'k1', name: 'Example Kid', birth_date: '2018-01-01', role: 'child', married: false }, { id: 'k2', name: 'Example Kid Two', birth_date: '2021-01-01', role: 'child', married: false }],
  trusts: [], policies: [{ id: 'p', name: 'Term life', kind: 'term_life', face_amount: 2000000, insured: ['a'], owner_type: 'person', owner_id: 'a', owner_is_trust: false, term_end: '2045-01-01', employer_sponsored: false, has_beneficiary: true }],
  accounts: [{ id: 'ira', name: 'IRA', retirement: true, owner: 'a', has_beneficiary: false }], in_trust: [], documents: [], roles: [], scenarios: [], latest_run: null, ...over,
});
const flat = (): ForecastConfig => {
  const c = defaultConfig(seed);
  return { ...c, inflation: 0, accounts: { brk: { growth: 0 }, ira: { growth: 0 } }, property: { home: { include: false, growth: 0 } }, events: c.events.filter((e) => e.type === 'end_of_plan') };
};

describe('estate outlook', () => {
  it('uses the IRC 2001(c) table', () => {
    expect(tentativeTax(1000000)).toBeCloseTo(345800, 2);
    expect(tentativeTax(2000000)).toBeCloseTo(345800 + 400000, 2);
  });

  it('projects the estate from the forecast with insurance, costs, exemption and heirs\u2019 income tax', () => {
    const c = flat();
    const r = simulate(seed, c);
    const o = estateAt(seed, c, r, facts(), 2031, 2031);
    // 2M brokerage + 1M IRA + 1M home (left out of net worth but still in the estate) + 2M term life in force.
    expect(o.gross).toBeCloseTo(6000000, 0);
    expect(o.exemption).toBe(30000000);
    expect(o.federal_tax).toBe(0);
    expect(o.heir_income_tax).toBeCloseTo(300000, 0);
    // Probate: brokerage, home and the IRA without a beneficiary; the policy names one.
    expect(o.costs).toBeCloseTo(15000 + 0.03 * 4000000, 0);
    expect(o.heirs).toHaveLength(2);
    expect(o.heirs[0]!.amount).toBeCloseTo(o.net_to_heirs / 2, 6);
    expect(o.step_up).toBeCloseTo(600000, 0);
    // After the level term ends the policy is gone, even if it could be renewed.
    const renewable = facts({ policies: [{ ...facts().policies[0]!, renewable_to: '2075-01-01' }] });
    const later = estateAt(seed, c, r, renewable, 2046, 2046);
    expect(later.insurance_in).toHaveLength(0);
    expect(later.policies[0]).toMatchObject({ status: 'expired', face: 2000000 });
    expect(o.policies[0]).toMatchObject({ status: 'in_estate', face: 2000000, death_year: 2031 });
    // A policy on a child, or group cover after the insured retires, doesn't pay at the parents' deaths.
    const extra = facts({ policies: [...facts().policies, { ...facts().policies[0]!, id: 'kid', insured: ['k1'], term_end: null },
      { ...facts().policies[0]!, id: 'grp', kind: 'group_life', term_end: null, employer_sponsored: true }] });
    const retired = { ...c, events: [...c.events, { id: 'r', type: 'retire' as const, owner: 'a', age: 60, expense_pct: 100, extra_expenses: 0, income_reduction: 100 }] };
    expect(estateAt(seed, retired, simulate(seed, retired), extra, 2031, 2031).insurance_in.map((x) => x.amount)).toEqual([2000000, 2000000]);
    expect(estateAt(seed, retired, simulate(seed, retired), extra, 2041, 2041).insurance_in).toHaveLength(1);
  });

  it('taxes the excess over the exemption and keeps trust-owned insurance outside', () => {
    const c = flat();
    const r = simulate(seed, c);
    const big = facts({ exemption: { amount: 1000000, year: 2030, source: 'test' }, policies: [{ ...facts().policies[0]!, owner_type: 'entity', owner_id: 'ilit', owner_is_trust: true }] });
    const o = estateAt(seed, c, r, big, 2031, 2031, { heir_tax_rate: 0.3, admin_pct: 0, funeral: 0, portability: false, pay_debts: false });
    expect(o.insurance_outside).toHaveLength(1);
    expect(o.gross).toBeCloseTo(4000000, 0);
    expect(o.federal_tax).toBeCloseTo(tentativeTax(4000000) - tentativeTax(1000000), 0);
    expect(o.net_to_heirs).toBeCloseTo(4000000 + 2000000 - o.federal_tax - 300000, 0);
  });

  it('lists what is missing', () => {
    const items = readiness(facts(), null);
    expect(items.find((i) => i.key === 'guardian')!.ok).toBe(false);
    expect(items.find((i) => i.key === 'ben:accounts')!.ok).toBe(false);
    // Term to 2045 outlasts the youngest turning 22 (2043).
    expect(items.find((i) => i.key === 'term')!.ok).toBe(true);
  });

  it('forecasts follow the retirement plan unless turned off', () => {
    const s: Seed = { ...seed, retirement: { scenario_id: 'sc', name: 'Baseline', updated_at: '2030-01-02', probability_success: null, people: [{ id: 'a', retire_age: 58, death_age: 94 }], events: [], assumptions: { survivor_multiplier: 0.8, healthcare_65: 6000 } } };
    const c = defaultConfig(s);
    const eff = effectiveConfig(s, c);
    expect((eff.events.find((e) => e.type === 'retire' && e.owner === 'a') as { age: number }).age).toBe(58);
    expect(eff.survivor_expense_pct).toBe(80);
    expect(eff.events.filter((e) => e.type === 'healthcare')).toHaveLength(1);
    expect(effectiveConfig(s, eff)).toBe(eff);
    expect(effectiveConfig(s, { ...c, follow_retirement: false })).toEqual({ ...c, follow_retirement: false });
  });

  it('carries the plan\u2019s pay, raises, savings, other income, outlook and spending phases into the forecast', () => {
    const s: Seed = { ...seed, income: [{ key: 'pay:a', name: 'Pay', owner: 'a', amount: 70000, basis: null }],
      pay: { a: { base: 80000, bonus: 20000, equity: 0, gross: 100000, take_home: 70000, pretax_401k: 10000, roth_401k: 0, employer_match: 0, as_of: null, basis: [] } },
      retirement: { scenario_id: 'sc', name: 'Baseline', updated_at: '2030-01-02', probability_success: null,
        people: [{ id: 'a', retire_age: 60, salary: 130000 }], events: [],
        assumptions: { salary_growth: 0.04, accounts: { ira: { annual_contribution: 7000, employer_match: 3000 } },
          streams: [{ label: 'Consulting', amount: 20000, start_year: 2041, end_year: 2045, tax: 'ordinary', growth: 0.03 }],
          wizard: { outlook: 'conservative' }, spending_phases: [{ from_year: 2040, multiplier: 0.8 }, { from_year: 2055, multiplier: 0.72 }] } } };
    const c = effectiveConfig(s, defaultConfig(s));
    // 130k + 20k bonus is 1.5x the 100k gross on file, so take-home scales 70k -> 105k.
    expect(c.income[0]).toMatchObject({ amount: 105000, growth: { mode: 'increase', rate: 0.04 } });
    expect(c.accounts.ira!.contribution).toBe(10000);
    expect(c.events.find((e) => e.type === 'income')).toMatchObject({ name: 'Consulting', amount: 14000, end_year: 2045 });
    expect(c.class_growth?.taxable).toBe(0.05);
    expect(c.events.find((e) => e.type === 'retire' && e.owner === 'a')).toMatchObject({ expense_pct: 80, extra_expenses: 0 });
    expect(c.events.find((e) => e.type === 'spending_change')).toMatchObject({ pct: 90, when: { year: 2055 } });
    // Re-sync doesn't compound the scaling or duplicate events.
    const again = applyRetirementPlan(s, c);
    expect(again.income[0]!.amount).toBe(105000);
    expect(again.events.filter((e) => e.type === 'spending_change')).toHaveLength(1);
  });
});

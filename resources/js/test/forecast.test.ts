import { describe, expect, it } from 'vitest';
import { chanceOfSuccess, defaultConfig, moveEvent, rateAt, simulate, type ForecastConfig, type Seed } from '../lib/forecast';

const seed = (over: Partial<Seed> = {}): Seed => ({
  today: '2030-01-01', year: 2030,
  people: [{ id: 'a', name: 'Example One', birth_date: '1980-06-01', age: 49, adult: true, life_expectancy_age: null }],
  income: [{ key: 'pay:a', name: 'Pay', owner: 'a', amount: 100000, basis: null }],
  expenses: { annual: 60000, monthly: 5000, months: 12, by_category: [] },
  accounts: [
    { id: 'chk', name: 'Checking', kind: 'checking', class: 'checking', owner: null, balance: 10000, payroll_contribution: 0, default_include: true, note: null },
    { id: 'brk', name: 'Brokerage', kind: 'brokerage', class: 'taxable', owner: null, balance: 100000, payroll_contribution: 0, default_include: true, note: null },
    { id: 'ira', name: 'IRA', kind: 'ira', class: 'tax_deferred', owner: 'a', balance: 200000, payroll_contribution: 0, default_include: true, note: null },
  ],
  debts: [], property: [], social_security: {}, goals: [], ...over,
});
const zeroGrowth = (c: ForecastConfig): ForecastConfig => ({ ...c, inflation: 0, accounts: Object.fromEntries(Object.keys(c.accounts).map((k) => [k, { ...c.accounts[k], growth: 0 }])), extra_savings_rate: 0 });

describe('forecast engine', () => {
  it('sends surplus to Extra Savings and stops income at retirement', () => {
    const s = seed();
    const c = zeroGrowth(defaultConfig(s));
    c.events = c.events.filter((e) => e.type !== 'social_security');
    const r = simulate(s, c);
    const y0 = r.rows[0]!;
    expect(Math.round(y0.income_total)).toBe(100000);
    // 100k pay - 60k living = 40k saved
    expect(Math.round(y0.accounts.find((a) => a.id === 'extra')!.end)).toBe(40000);
    const retired = r.rows.find((x) => x.year === 1980 + 65)!;
    expect(retired.income.find((i) => i.label === 'Pay')).toBeUndefined();
    expect(retired.expenses.find((e) => e.label.startsWith('Retirement extras'))!.amount).toBe(6500);
    expect(r.end).toBe(1980 + 90);
  });

  it('withdraws in order with taxes and early-withdrawal penalties', () => {
    const s = seed({ income: [] });
    const c = zeroGrowth(defaultConfig(s));
    c.events = c.events.filter((e) => e.type === 'end_of_plan');
    const r = simulate(s, c);
    const y0 = r.rows[0]!;
    // 60k needed: 10k checking, then brokerage grossed up for 80% gain x 15% tax (12%): 50k / 0.88.
    expect(Math.round(y0.accounts.find((a) => a.id === 'chk')!.withdrawals)).toBe(10000);
    expect(Math.round(y0.accounts.find((a) => a.id === 'brk')!.withdrawals)).toBe(Math.round(50000 / 0.88));
    // Brokerage runs out in year 2; the IRA covers the rest with 20% tax + 10% penalty before 59.5.
    const y1 = r.rows[1]!;
    const ira = y1.accounts.find((a) => a.id === 'ira')!;
    expect(ira.penalties).toBeGreaterThan(0);
    expect(Math.abs(ira.withdrawals * 0.7 + (100000 - 50000 / 0.88) * 0.88 - 60000)).toBeLessThan(1);
  });

  it('amortizes debts, inflates expenses and keeps age-based events age-based when dragged', () => {
    const s = seed({ debts: [{ id: 'car', name: 'Car loan', kind: 'auto', balance: 10000, rate: 0.06, monthly_payment: 1000, escrow_monthly: 0, collateral_id: null, default_include: true, note: null }] });
    const c = { ...defaultConfig(s), inflation: 0.03 };
    const r = simulate(s, c);
    expect(r.rows[0]!.events).toContain('Car loan paid off');
    expect(Math.round(r.rows[0]!.debt_payments)).toBeGreaterThan(10000);
    expect(r.rows[2]!.expenses.find((e) => e.label === 'Living expenses')!.amount).toBeCloseTo(60000 * 1.03 ** 2, 2);
    const retire = c.events.find((e) => e.type === 'retire')!;
    const moved = moveEvent(s, retire, 2040);
    expect((moved as { age: number }).age).toBe(60);
  });

  it('takes required minimum distributions at 75 for those born 1960 or later', () => {
    const s = seed({ income: [], expenses: { annual: 0, monthly: 0, months: 12, by_category: [] } });
    const c = zeroGrowth(defaultConfig(s));
    const r = simulate(s, c);
    expect(r.rows.find((x) => x.year === 1980 + 74)!.rmd).toBe(0);
    const at75 = r.rows.find((x) => x.year === 1980 + 75)!;
    expect(at75.rmd).toBeCloseTo(200000 / 24.6, 0);
  });

  it('interpolates glide paths and runs reproducible Monte Carlo', () => {
    expect(rateAt(0.07, [{ year: 2030, rate: 0.08 }, { year: 2040, rate: 0.04 }], 2035)).toBeCloseTo(0.06, 6);
    const s = seed();
    const c = defaultConfig(s);
    const a = chanceOfSuccess(s, c, 50, 7);
    const b = chanceOfSuccess(s, c, 50, 7);
    expect(a.probability).toBe(b.probability);
    expect(a.probability).toBeGreaterThanOrEqual(0);
    expect(a.bands.length).toBe(simulate(s, c).rows.length);
  });
});

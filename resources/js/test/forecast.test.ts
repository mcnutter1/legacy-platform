import { describe, expect, it } from 'vitest';
import { applyRetirementPlan, chanceOfSuccess, claimFactor, defaultConfig, describeTweaks, effectiveConfig, eventAnchor, moveEvent, newEvent, rateAt, resetTweak, simulate, suggestions, withTweaks, type ForecastConfig, type ForecastEvent, type Seed } from '../lib/forecast';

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

  const flat = (s: Seed, events: ForecastEvent[]) => {
    const c = zeroGrowth(defaultConfig(s));
    c.events = [...c.events.filter((e) => e.type === 'end_of_plan' || e.type === 'retire'), ...events];
    c.property = Object.fromEntries(s.property.map((p) => [p.id, { include: true, growth: 0 }]));
    return c;
  };
  const line = (items: { label: string; amount: number }[], start: string) => items.find((i) => i.label.startsWith(start))?.amount;

  it('taxes a rental sale with depreciation recapture and excludes gain on a home', () => {
    const s = seed({ property: [
      { id: 'rent', name: 'Example Rental', kind: 'rental_ltr', class: 'real_estate', balance: 500000, basis: 300000, depreciation_taken: 50000, depreciation_yearly: 10000 },
      { id: 'home', name: 'Example Home', kind: 'primary', class: 'real_estate', balance: 600000, basis: 300000 },
    ] });
    const sell = (id: string): ForecastEvent => ({ ...newEvent(s, 'sell_property', 2032), property_id: id } as ForecastEvent);
    const r = simulate(s, flat(s, [sell('rent'), sell('home')]));
    const y = r.rows.find((x) => x.year === 2032)!;
    expect(line(y.income, 'Sale of Example Rental')).toBeCloseTo(470000, 2);
    // 470k - (300k - 70k depreciation) = 240k gain: 70k recaptured at 25%, 170k at 15%.
    expect(line(y.expenses, 'Capital-gains tax on Example Rental')).toBeCloseTo(70000 * 0.25 + 170000 * 0.15, 2);
    // 564k - 300k = 264k gain, $250k excluded for one owner.
    expect(line(y.expenses, 'Capital-gains tax on Example Home')).toBeCloseTo(14000 * 0.15, 2);
    expect(y.property).toHaveLength(0);
  });

  it('turns equity into cash: RSU vesting until retirement and an option exit', () => {
    const s = seed({ equity: [{ id: 'g1', person_id: 'a', company: 'Example Co', symbol: 'EXCO', type: 'rsu', strike: null, price: 50, price_source: 'test', expiration_date: null, vested_unexercised: 0,
      tranches: [{ date: '2031-03-01', units: 100, condition: 'time' }, { date: '2046-03-01', units: 100, condition: 'time' }] }] });
    const c = flat(s, []);
    c.events.push({ id: 'v', type: 'equity_vesting', grant_id: 'g1', owner: 'a', price: 50, price_growth: 0, tax_rate: 0.4, stops_at_retirement: true },
      { id: 'x', type: 'equity_exit', grant_id: null, owner: 'a', company: 'Example Startup', when: { year: 2033 }, shares: 1000, price: 20, strike: 5, price_growth: 0, tax_rate: 0.2 });
    const r = simulate(s, c);
    expect(r.rows.find((x) => x.year === 2031)!.income.find((i) => i.label.includes('vesting'))!.amount).toBeCloseTo(3000, 2);
    expect(r.rows.find((x) => x.year === 2046)!.income.some((i) => i.label.includes('vesting'))).toBe(false);
    expect(r.rows.find((x) => x.year === 2033)!.income.find((i) => i.label.includes('exit'))!.amount).toBeCloseTo(12000, 2);
  });

  it('takes ages, benefits and events from the retirement plan and replaces them on re-sync', () => {
    const s = seed({ retirement: { scenario_id: 'sc', name: 'Baseline', updated_at: '2030-01-01 00:00:00', probability_success: 0.8,
      people: [{ id: 'a', retire_age: 60, death_age: 95, ss_claim_age: 70, ss_pia: 2000, pension: { annual: 20000, start_age: 65, cola: 0, survivor_pct: 0.5 } }],
      events: [{ kind: 'inheritance', amount: 100000, year: 2035, tax: 'qualified' }, { kind: 'education', amount: 30000, year: 2036, repeat_years: 4 }],
      assumptions: { inflation: 0, healthcare_pre65: 12000 } } });
    expect(claimFactor(67 * 12, 70)).toBeCloseTo(1.24, 6);
    expect(claimFactor(67 * 12, 62)).toBeCloseTo(0.7, 6);
    const c = applyRetirementPlan(s, defaultConfig(s));
    const ev = (t: string) => c.events.filter((e) => e.type === t);
    expect((ev('retire')[0] as { age: number }).age).toBe(60);
    expect((ev('end_of_plan')[0] as { age: number }).age).toBe(95);
    expect((ev('social_security')[0] as { monthly: number }).monthly).toBe(2480);
    expect(ev('pension')).toHaveLength(1);
    expect(ev('healthcare')).toHaveLength(1);
    expect((ev('windfall')[0] as { tax_rate: number }).tax_rate).toBe(0.15);
    expect((ev('expense')[0] as { end_year: number }).end_year).toBe(2039);
    expect(suggestions(s, c).some((x) => x.key.startsWith('retirement:'))).toBe(false);
    const again = applyRetirementPlan(s, c);
    expect(again.events.filter((e) => e.source === 'retirement')).toHaveLength(4);
    // Health insurance from retirement at 60 to Medicare at 65; the pension starts at 65.
    const r = simulate(s, { ...c, inflation: 0 });
    expect(eventAnchor(s, ev('healthcare')[0]!, c.events)).toBe(2040);
    expect(r.rows.find((x) => x.year === 2044)!.expenses.some((i) => i.label.startsWith('Health insurance'))).toBe(true);
    expect(r.rows.find((x) => x.year === 2045)!.expenses.some((i) => i.label.startsWith('Health insurance'))).toBe(false);
    expect(line(r.rows.find((x) => x.year === 2045)!.income, 'Pension')).toBeCloseTo(16000, 2);
  });

  it('keeps a scenario\'s tweaks to the plan across plan changes and resets them on request', () => {
    const plan = (updated: string, retireAge: number, spending: number): Seed['retirement'] => ({ scenario_id: 'sc', name: 'Baseline', updated_at: updated, probability_success: null,
      people: [{ id: 'a', retire_age: retireAge, death_age: 92, ss_claim_age: 67, ss_pia: 2000 }],
      events: [{ kind: 'education', amount: 30000, year: 2036, label: 'College' }], assumptions: { inflation: 0.025, essential_spending: spending } });
    const s1 = seed({ retirement: plan('2030-01-01 00:00:00', 62, 80000) });
    const base = { ...applyRetirementPlan(s1, defaultConfig(s1)), base: 'retirement_plan' as const };
    expect(withTweaks(s1, base).overrides).toBeUndefined();
    expect(base.events.find((e) => e.source === 'retirement')!.id).toBe('ret-0-education');

    // A copy that retires at 58, spends 10% more and drops the plan's college cost.
    const retire = base.events.find((e) => e.type === 'retire')!;
    let copy: ForecastConfig = { ...base, base: undefined, expenses: { use_actual: false, amount: 88000 },
      events: base.events.filter((e) => e.source !== 'retirement').map((e) => (e === retire ? { ...e, age: 58 } as ForecastEvent : e)) };
    copy = withTweaks(s1, copy);
    expect(Object.keys(copy.overrides ?? {}).sort()).toEqual(['event:ret-0-education', 'expenses', 'retire:a']);
    expect(describeTweaks(s1, copy).find((t) => t.key === 'retire:a')).toMatchObject({ plan: 'age 62', mine: 'age 58' });

    // The plan changes: planning age and inflation follow it, the tweaks stay.
    const s2 = seed({ retirement: { ...plan('2030-02-01 00:00:00', 63, 90000)!, people: [{ id: 'a', retire_age: 63, death_age: 95, ss_claim_age: 67, ss_pia: 2000 }] } });
    const next = effectiveConfig(s2, copy);
    expect((next.events.find((e) => e.type === 'retire') as { age: number }).age).toBe(58);
    expect((next.events.find((e) => e.type === 'end_of_plan') as { age: number }).age).toBe(95);
    expect(next.expenses.amount).toBe(88000);
    expect(next.events.some((e) => e.source === 'retirement' && e.type === 'expense')).toBe(false);
    const rebased = effectiveConfig(s2, base);
    expect((rebased.events.find((e) => e.type === 'retire') as { age: number }).age).toBe(63);
    expect(rebased.expenses.amount).toBe(90000);

    // Reset one tweak, then the rest.
    const one = resetTweak(s2, next, 'retire:a');
    expect((one.events.find((e) => e.type === 'retire') as { age: number }).age).toBe(63);
    expect(Object.keys(one.overrides ?? {}).sort()).toEqual(['event:ret-0-education', 'expenses']);
    const all = resetTweak(s2, one);
    expect(all.overrides).toBeUndefined();
    expect(all.expenses.amount).toBe(90000);
    expect(all.events.filter((e) => e.source === 'retirement')).toHaveLength(1);
  });

  it('suggests college for each child and pays it from their 529 even when the 529 is left out', () => {
    const s = seed({
      people: [{ id: 'a', name: 'Example One', birth_date: '1980-06-01', age: 49, adult: true, life_expectancy_age: null }, { id: 'k', name: 'Example Kid', birth_date: '2020-02-01', age: 9, adult: false, life_expectancy_age: null }],
      accounts: [{ id: '529', name: 'Example 529', kind: '529', class: 'education', owner: 'k', balance: 50000, payroll_contribution: 0, default_include: false, note: null }],
    });
    const c = zeroGrowth(defaultConfig(s));
    const idea = suggestions(s, c).find((x) => x.key === 'college:k')!;
    const next = idea.apply(c);
    const college = next.events.find((e) => e.type === 'college')!;
    expect(eventAnchor(s, college, next.events)).toBe(2038);
    const r = simulate(s, { ...next, events: next.events.map((e) => (e.type === 'college' ? { ...e, growth: { mode: 'fixed' as const } } : e)) });
    // 2038 is fully covered by the 529 ($35k of $50k); 2039 uses the last $15k.
    expect(r.rows.find((x) => x.year === 2038)!.expenses.some((i) => i.label.startsWith('College'))).toBe(false);
    expect(r.rows.find((x) => x.year === 2039)!.expenses.find((i) => i.label.startsWith('College'))!.amount).toBeCloseTo(20000, 2);
  });

  it('replaces a car with a trade-in and breaks net worth down by type', () => {
    const s = seed();
    const car = { ...newEvent(s, 'buy_car', 2031), finance: false, replace_every: 5, depreciation: 0.2 } as ForecastEvent;
    const r = simulate(s, flat(s, [car]));
    expect(r.rows.find((x) => x.year === 2036)!.events).toContain('Car replaced');
    expect(r.rows.find((x) => x.year === 2036)!.expenses.find((i) => i.label.startsWith('Car: replacement after trade-in'))!.amount).toBeCloseTo(45000 - 45000 * 0.8 ** 5, 0);
    for (const row of r.rows.slice(0, 10)) expect(Object.values(row.by_class).reduce((t, v) => t + (v ?? 0), 0)).toBeCloseTo(row.net_worth, 4);
  });
  it('grows personal assets at their own rate, lets the scenario override it, and lists them for the estate', () => {
    const s = seed({ property: [
      { id: 'ring', name: 'Example ring', kind: 'jewelry', class: 'personal', balance: 10000, growth: 0.04 },
      { id: 'bag', name: 'Example bag', kind: 'handbag', class: 'personal', balance: 5000 },
      { id: 'car', name: 'Example car', kind: 'vehicle', class: 'vehicle', balance: 40000, growth: -0.12 },
    ] });
    const c = defaultConfig(s);
    expect(c.property.ring!.include).toBe(false);
    const row = (r: ReturnType<typeof simulate>, y: number) => r.rows.find((x) => x.year === y)!;
    const r = simulate(s, c);
    const later = row(r, 2032);
    const val = (id: string) => later.all_property.find((p) => p.id === id)!.value;
    expect(val('ring')).toBeCloseTo(10000 * 1.04 ** 2, 0);
    expect(val('bag')).toBeCloseTo(5000, 0);
    expect(val('car')).toBeCloseTo(40000 * 0.88 ** 2, 0);
    expect(later.all_property.find((p) => p.id === 'ring')!.cls).toBe('personal');
    const tuned = simulate(s, { ...c, property: { ...c.property, ring: { include: true, growth: 0 } } });
    expect(row(tuned, 2032).all_property.find((p) => p.id === 'ring')!.value).toBeCloseTo(10000, 0);
    expect(row(tuned, 2032).by_class.personal).toBeCloseTo(10000, 0);
  });
});

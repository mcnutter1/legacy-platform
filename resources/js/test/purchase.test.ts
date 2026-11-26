import { describe, expect, it } from 'vitest';
import { amortize, analyze, defaultAssumptions, irr, loanOf, payment, paymentGrid } from '../lib/purchase';

const base = { ...defaultAssumptions({ price: 500000, annual_property_tax: 10000, assessed_land: 100000, assessed_total: 400000 }), hold_years: 10 };

describe('purchase model', () => {
  it('computes a standard 30-year payment', () => {
    expect(payment(400000, 0.06, 30)).toBeCloseTo(2398.2, 1);
    expect(payment(120000, 0, 10)).toBeCloseTo(1000, 6);
  });

  it('takes land share from the assessment and tax from the records', () => {
    expect(base.land_share).toBeCloseTo(0.25, 6);
    expect(base.property_tax).toBe(10000);
  });

  it('amortizes the loan to zero over the term', () => {
    const a = { ...base, rate: 0.06, term_years: 30 };
    const rows = amortize(a, loanOf(a), 30);
    expect(rows[29]!.balance).toBeLessThan(1);
    expect(rows.reduce((s, r) => s + r.principal, 0)).toBeCloseTo(400000, 0);
  });

  it('charges PMI below 20% down and drops it at 78% loan-to-value', () => {
    const a = { ...base, down_pct: 0.1 };
    const l = loanOf(a);
    expect(l.pmi_monthly).toBeCloseTo((450000 * 0.005) / 12, 6);
    expect(l.pmi_until_month).toBeGreaterThan(12);
    expect(loanOf(base).pmi_monthly).toBe(0);
  });

  it('cash purchases have no loan and need the full price up front', () => {
    const r = analyze({ ...base, financing: 'cash' }, 'long_term_rental');
    expect(r.loan.amount).toBe(0);
    expect(r.upfront.down).toBe(500000);
    expect(r.ltr.dscr).toBeNull();
  });

  it('rental cash flow is NOI less debt service, and cap rate is NOI over price', () => {
    const r = analyze(base, 'long_term_rental');
    const debt = 12 * r.loan.monthly_pi;
    expect(r.ltr.cash_flow).toBeCloseTo(r.year1.ltr.noi - debt, 4);
    expect(r.ltr.cap_rate).toBeCloseTo(r.year1.ltr.noi / 500000, 8);
  });

  it('short stays use 39-year depreciation, longer stays 27.5', () => {
    expect(analyze({ ...base, str_avg_stay: 4 }, 'short_term_rental').depreciation.str_years).toBe(39);
    expect(analyze({ ...base, str_avg_stay: 10 }, 'short_term_rental').depreciation.str_years).toBe(27.5);
  });

  it('IRR solves a simple flow', () => {
    expect(irr([-100, 110])).toBeCloseTo(0.1, 6);
    expect(irr([-100, 0, 121])).toBeCloseTo(0.1, 6);
  });

  it('the payment grid includes the chosen down payment and rate', () => {
    const g = paymentGrid(base);
    expect(g.downs).toContain(0.2);
    expect(g.rates).toContain(base.rate);
  });
});

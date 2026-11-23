import { describe, expect, it } from 'vitest';
import { projectCollege } from '../lib/college';

describe('college projection', () => {
  const base = { startYear: 2036, years: 4, annualCost: 30000, inflation: 0.04, aid: 0, balance: 0, monthly: 0, returnRate: 0, goal: 1, currentYear: 2026 };

  it('inflates each year of cost from today to the year it is paid', () => {
    const p = projectCollege(base);
    expect(p.yearsToStart).toBe(10);
    expect(p.rows[0]!.cost).toBeCloseTo(30000 * 1.04 ** 10, 2);
    expect(p.rows[3]!.cost).toBeCloseTo(30000 * 1.04 ** 13, 2);
    expect(p.needAtStart).toBeCloseTo(p.totalNet, 2);
  });

  it('closes the gap with a level monthly contribution', () => {
    const p = projectCollege({ ...base, returnRate: 0.05, balance: 20000 });
    const q = projectCollege({ ...base, returnRate: 0.05, balance: 20000, monthly: p.monthlyNeeded });
    expect(q.gap).toBeLessThan(1);
    expect(q.funded).toBeCloseTo(1, 4);
  });

  it('nets out aid and scales by the coverage goal', () => {
    const p = projectCollege({ ...base, aid: 10000, goal: 0.5, inflation: 0 });
    expect(p.totalNet).toBe(80000);
    expect(p.needAtStart).toBe(40000);
  });
});

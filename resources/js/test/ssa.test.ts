import { describe, expect, it } from 'vitest';
import { parseEarnings } from '../lib/ssa';

describe('parseEarnings', () => {
  it('reads the ssa.gov earnings table and skips summary ranges and unrecorded years', () => {
    const text = 'Work Year\tTaxed Social Security Earnings\tTaxed Medicare Earnings\n2024\t$168,600\t$201,250\n2023 $160,200 $180,000\n1991-2000\t$412,000\t$412,000\n2025\tNot yet recorded\n2008\t$0\t$0';
    expect(parseEarnings(text)).toEqual({ '2024': 168600, '2023': 160200, '2008': 0 });
  });
});

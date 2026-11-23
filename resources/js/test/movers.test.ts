import { describe, expect, it } from 'vitest';
import { liveDay, type LiveQuote } from '../components/movers';

const q = (price: number, prev: number): LiveQuote => ({ price, previous_close: prev, change: price - prev, change_pct: (price - prev) / prev, time: 0, spark: [] });

describe('live day change', () => {
  it('combines accounts per security and leaves out unquoted funds and cash', () => {
    const r = liveDay([
      { symbol: 'EXA', name: 'Example A', quantity: '10', value: '1000', asset_class: 'us_equity' },
      { symbol: 'EXA', name: 'Example A', quantity: '5', value: '500', asset_class: 'us_equity' },
      { symbol: 'EXB', name: 'Example B', quantity: '20', value: '400', asset_class: 'bonds' },
      { symbol: 'EXFUND', name: 'Example Fund', quantity: '3', value: '300', asset_class: 'us_equity' },
      { symbol: 'CASH', name: 'Cash', quantity: '50', value: '50', asset_class: 'cash' },
    ], { EXA: q(102, 100), EXB: q(19.5, 20) });
    expect(r.gain).toBeCloseTo(15 * 2 - 20 * 0.5, 6);
    expect(r.unquoted).toBe(300);
    expect(r.movers.map((m) => [m.symbol, Math.round(m.gain)])).toEqual([['EXA', 30], ['EXB', -10]]);
  });
});

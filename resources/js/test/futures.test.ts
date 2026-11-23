import { describe, expect, it } from 'vitest';
import { driverOf, futuresImpact, type FuturesQuote } from '../components/futures';

const q = (code: FuturesQuote['code'], change_pct: number): FuturesQuote => ({ code, index: code, contract: code, price: 100, previous_close: 100, change: 0, change_pct, time: 0, spark: [] });

describe('pre-open futures impact', () => {
  it('maps holdings to the index future that tracks them', () => {
    expect(driverOf({ symbol: 'AAPL', sector: 'Information Technology', asset_class: 'unclassified', value: '1', account: 'x' })).toBe('NQ');
    expect(driverOf({ symbol: 'JPM', sector: 'Financials', asset_class: 'unclassified', value: '1', account: 'x' })).toBe('ES');
    expect(driverOf({ symbol: 'IWM', sector: 'Funds', asset_class: 'unclassified', value: '1', account: 'x' })).toBe('RTY');
    expect(driverOf({ symbol: 'SGOV', sector: 'Funds', asset_class: 'unclassified', value: '1', account: 'x' })).toBeNull();
    expect(driverOf({ symbol: 'CASH', sector: null, asset_class: 'cash', value: '-5', account: 'x' })).toBeNull();
  });

  it('adds up the estimated move', () => {
    const r = futuresImpact([
      { symbol: 'AAPL', sector: 'Information Technology', asset_class: 'unclassified', value: '10000', account: 'x' },
      { symbol: 'VTI', sector: 'Funds', asset_class: 'unclassified', value: '20000', account: 'x' },
      { symbol: 'BND', sector: 'Funds', asset_class: 'unclassified', value: '5000', account: 'x' },
    ], [q('ES', 0.01), q('NQ', -0.02), q('YM', 0), q('RTY', 0)]);
    expect(r.impact).toBeCloseTo(20000 * 0.01 - 10000 * 0.02, 6);
    expect(r.untouched).toBe(5000);
    expect(r.pct).toBeCloseTo(0 / 35000, 6);
  });
});

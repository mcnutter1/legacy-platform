import { useEffect, useState } from 'react';
import { useWsQuery } from '../api/hooks';
import { Money } from './ui';
import { Sparkline } from './charts';
import { money, pct } from '../lib/format';

export interface FuturesQuote { code: 'ES' | 'NQ' | 'YM'; index: string; contract: string; price: number | null; previous_close: number | null; change: number | null; change_pct: number | null; time: number | null; spark: number[] }
interface Futures { enabled: boolean; active: boolean; session: { futures_open: boolean; cash_open: boolean; window: boolean; next_cash_open: string }; quotes: FuturesQuote[]; as_of: string | null; source?: string }
export interface ImpactPosition { symbol: string | null; sector: string | null; asset_class: string; value: string; account: string }

// Funds whose overnight move follows a specific index future, or none at all (bonds, cash-like).
const NASDAQ = new Set(['QQQ', 'QQQM', 'TQQQ', 'ONEQ', 'VGT', 'XLK', 'FTEC', 'IYW', 'SMH', 'SOXX', 'XLC', 'VOX']);
const DOW = new Set(['DIA']);
const NONE = new Set(['BND', 'AGG', 'TLT', 'IEF', 'SHY', 'SGOV', 'BIL', 'VGIT', 'VGSH', 'BSV', 'SCHZ', 'VTIP', 'TIP', 'MUB', 'LQD', 'HYG', 'JNK', 'BNDX', 'IGSB', 'USFR',
  'TFLO', 'SHV', 'GOVT', 'VCSH', 'VCIT', 'SCHO', 'SCHR', 'SPAXX', 'FDRXX', 'SWVXX', 'VMFXX', 'CASH', 'GLD', 'IAU']);
const GROWTH_SECTORS = new Set(['Information Technology', 'Communication Services', 'Consumer Discretionary']);

const OFF_MARKET = new Set(['cash', 'crypto', 'bonds', 'munis', 'tips', 'commodities', 'private_equity', 'private_credit']);

/** Which index future best tracks a holding overnight; null when it doesn't trade with stocks. */
export function driverOf(p: ImpactPosition): FuturesQuote['code'] | null {
  const s = (p.symbol ?? '').toUpperCase();
  if (OFF_MARKET.has(p.asset_class) || p.sector === 'Crypto' || NONE.has(s)) return null;
  if (NASDAQ.has(s) || (p.sector && GROWTH_SECTORS.has(p.sector))) return 'NQ';
  if (DOW.has(s)) return 'YM';
  return 'ES';
}

export function futuresImpact(positions: ImpactPosition[], quotes: FuturesQuote[]) {
  const pctOf = Object.fromEntries(quotes.map((q) => [q.code, q.change_pct ?? 0]));
  const by: Record<string, { exposure: number; impact: number }> = {};
  let untouched = 0;
  for (const p of positions) {
    const v = Number(p.value);
    const d = driverOf(p);
    if (!d || pctOf[d] == null) { untouched += v; continue; }
    by[d] ??= { exposure: 0, impact: 0 };
    by[d]!.exposure += v;
    by[d]!.impact += v * pctOf[d]!;
  }
  const impact = Object.values(by).reduce((t, x) => t + x.impact, 0);
  const total = positions.reduce((t, p) => t + Number(p.value), 0);
  return { impact, pct: total ? impact / total : 0, by, untouched, total };
}

function useCountdown(to: string | undefined) {
  const [now, setNow] = useState(Date.now());
  useEffect(() => { const t = setInterval(() => setNow(Date.now()), 30000); return () => clearInterval(t); }, []);
  if (!to) return null;
  const mins = Math.max(0, Math.round((new Date(to).getTime() - now) / 60000));
  const d = Math.floor(mins / 1440), h = Math.floor((mins % 1440) / 60), m = mins % 60;
  return d ? `${d}d ${h}h` : h ? `${h}h ${m}m` : `${m}m`;
}

const tone = (v: number | null) => (v == null ? '' : v >= 0 ? 'text-positive' : 'text-negative');
const signed = (v: number | null, d = 2) => (v == null ? '—' : `${v >= 0 ? '+' : '−'}${pct(Math.abs(v), d)}`);

/** Index futures and the estimated move in this portfolio at the open; renders nothing outside the pre-open window. */
export function PreOpen({ positions, scopeLabel }: { positions: ImpactPosition[]; scopeLabel: string }) {
  const q = useWsQuery<Futures>(['market-futures'], 'market/futures', { refetchInterval: 60000, retry: false });
  const f = q.data;
  const countdown = useCountdown(f?.session.next_cash_open);
  if (!f?.active || !f.quotes.length) return null;
  const im = futuresImpact(positions, f.quotes);
  const opens = new Date(f.session.next_cash_open);
  const when = opens.toLocaleString('en-US', { weekday: 'short', hour: 'numeric', minute: '2-digit', timeZone: 'America/New_York' });
  const labels: Record<string, string> = { ES: 'S&P 500', NQ: 'Nasdaq-100', YM: 'Dow' };
  return (
    <section className="card overflow-hidden" aria-label="Futures before the open">
      <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-sunken/50 px-5 py-3">
        <div className="flex items-center gap-2">
          <span className="relative flex h-2.5 w-2.5"><span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-positive opacity-60" /><span className="relative inline-flex h-2.5 w-2.5 rounded-full bg-positive" /></span>
          <h2 className="text-sm font-semibold">Futures before the open</h2>
          <span className="text-xs text-muted">U.S. stocks open {when} ET{countdown ? ` · in ${countdown}` : ''}</span>
        </div>
        <span className="text-xs text-muted">Delayed quotes{f.as_of ? ` · ${new Date(f.as_of).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' })}` : ''}</span>
      </div>
      <div className="grid grid-cols-1 gap-0 lg:grid-cols-[1fr_20rem]">
        <ul className="grid grid-cols-3 divide-x divide-line">
          {f.quotes.map((x) => (
            <li key={x.code} className="flex min-w-0 flex-col px-3 py-3 sm:px-5 sm:py-4">
              <p className="text-xs text-ink-soft"><span className="sm:hidden">{labels[x.code] ?? x.index}</span><span className="hidden sm:inline">{x.index}</span> <span className="text-muted">({x.code})</span></p>
              <p className="num mt-0.5 text-base font-semibold sm:text-lg">{x.price != null ? x.price.toLocaleString('en-US', { maximumFractionDigits: 2 }) : '—'}</p>
              <p className={`num flex flex-wrap gap-x-1 text-xs sm:text-sm ${tone(x.change_pct)}`}><span>{x.change != null ? `${x.change >= 0 ? '+' : ''}${x.change.toLocaleString('en-US', { maximumFractionDigits: 2 })}` : ''}</span><span>{signed(x.change_pct)}</span></p>
              {x.spark.length > 1 && <div className="mt-auto pt-1"><Sparkline values={x.spark} width={110} height={26} positive={(x.change_pct ?? 0) >= 0} /></div>}
            </li>
          ))}
        </ul>
        <div className="border-t border-line px-5 py-4 lg:border-l lg:border-t-0">
          <p className="text-xs text-ink-soft">If {scopeLabel} opened at these levels</p>
          <p className={`num mt-0.5 text-2xl font-semibold ${tone(im.impact)}`}>{im.impact >= 0 ? '+' : '−'}{money(Math.abs(im.impact))}</p>
          <p className={`text-sm ${tone(im.impact)}`}>{signed(im.pct)} of {money(im.total, { compact: true })}</p>
          <ul className="mt-2 space-y-0.5 text-xs text-ink-soft">
            {Object.entries(im.by).sort((a, b) => b[1].exposure - a[1].exposure).map(([k, v]) => (
              <li key={k} className="flex justify-between gap-2"><span>{money(v.exposure, { compact: true })} tracks {labels[k]}</span><span className={tone(v.impact)}><Money value={v.impact} sign /></span></li>
            ))}
            {im.untouched > 1 && <li className="flex justify-between gap-2 text-muted"><span>{money(im.untouched, { compact: true })} bonds, cash, crypto</span><span>—</span></li>}
          </ul>
        </div>
      </div>
      <p className="border-t border-line px-5 py-2 text-xs text-muted">Estimate: each stock or fund moves with the index future that best tracks it (tech and growth with the Nasdaq-100, the rest with the S&P 500); bonds, cash and crypto are left out. {f.source}.</p>
    </section>
  );
}

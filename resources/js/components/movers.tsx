import { useWsQuery } from '../api/hooks';
import { Sparkline } from './charts';
import { Card } from './ui';
import { money, pct } from '../lib/format';
import { SecurityLink } from './investments';

export interface LiveQuote { price: number; previous_close: number; change: number; change_pct: number; time: number; spark: number[] }
export interface LiveQuotes { enabled: boolean; session: { cash_open: boolean; futures_open: boolean; window: boolean; next_cash_open: string }; as_of: string | null; quotes: Record<string, LiveQuote>; source?: string }
export interface QuotedPosition { symbol: string | null; name: string | null; quantity: string; value: string; asset_class: string }

/** Delayed quotes for held tickers: every minute while the market is open, every 10 minutes otherwise. */
export function useLiveQuotes() {
  return useWsQuery<LiveQuotes>(['market-quotes'], 'market/quotes', { retry: false, refetchInterval: (q) => (q.state.data?.session.cash_open ? 60_000 : 600_000) });
}

/** "Live · 10:42 AM ET" while the market is open, otherwise the close it reflects. */
export function quoteTime(q: LiveQuotes | undefined): string | null {
  if (!q?.as_of) return null;
  const t = new Date(q.as_of);
  const time = t.toLocaleString('en-US', { timeZone: 'America/New_York', hour: 'numeric', minute: '2-digit' });
  if (q.session.cash_open) return `Live · ${time} ET`;
  const day = t.toLocaleString('en-US', { timeZone: 'America/New_York', weekday: 'short', month: 'short', day: 'numeric' });
  return `At close · ${day}, ${time} ET`;
}

export interface Mover { symbol: string; name: string; change_pct: number; gain: number; value: number; spark: number[] }
export interface MarketHistory { enabled: boolean; series: Record<string, { times: number[]; closes: number[]; previous_close: number | null }> }
export interface AccountsOverview { series: { dates: string[] }; groups: { key: string; accounts: { id: string; name: string; spark: (number | null)[] }[] }[] }

/** Account balances on the overview's date grid, combined for the accounts that hold these positions. */
export function accountHistory(positions: { account_id: string; share?: string; value: string }[], ov: AccountsOverview) {
  const ids = new Set(positions.map((p) => p.account_id));
  const shareOf = Object.fromEntries(positions.map((p) => [p.account_id, Number(p.share ?? 1)]));
  const accts = ov.groups.flatMap((g) => g.accounts).filter((a) => ids.has(a.id)).map((a) => ({ ...a, spark: a.spark.map((v) => (v == null ? null : v * (shareOf[a.id] ?? 1))) }));
  let carried = 0, start = ov.series.dates.length - 1;
  const filled = accts.map((a) => {
    const first = a.spark.findIndex((v) => v != null);
    if (first >= 0) start = Math.min(start, first);
    if (first > 0) carried++;
    return a.spark.map((v, i) => (v ?? (first >= 0 && i < first ? a.spark[first]! : v)));
  });
  const values = ov.series.dates.map((_, i) => filled.reduce<number | null>((s, sp) => (sp[i] == null ? s : (s ?? 0) + sp[i]!), null));
  const held: Record<string, number> = {};
  for (const p of positions) held[p.account_id] = (held[p.account_id] ?? 0) + Number(p.value);
  const differ = accts.map((a) => ({ name: a.name, balance: a.spark[a.spark.length - 1] ?? null, held: held[a.id] ?? 0 }))
    .filter((x) => x.balance != null && Math.abs(x.balance - x.held) > 1);
  // Before the earliest recorded balance there's nothing to show.
  const from = Math.max(0, start);
  return { times: ov.series.dates.slice(from).map((x) => new Date(`${x}T12:00:00`).getTime()), values: values.slice(from), carried, accounts: accts.length, differ };
}

/** Current share counts priced along today's (or the last 5 days') delayed bars; everything without intraday prices is held flat. */
export function intradayHistory(positions: QuotedPosition[], h: MarketHistory) {
  const qty: Record<string, number> = {};
  let flat = 0;
  for (const p of positions) {
    const sym = (p.symbol ?? '').toUpperCase();
    if (h.series[sym]) qty[sym] = (qty[sym] ?? 0) + Number(p.quantity);
    else flat += Number(p.value);
  }
  const syms = Object.keys(qty);
  if (!syms.length) return null;
  // Use the exchange-traded bars so round-the-clock crypto doesn't stretch the chart overnight.
  const crypto = new Set(positions.filter((p) => p.asset_class === 'crypto').map((p) => (p.symbol ?? '').toUpperCase()));
  const clock = syms.some((s) => !crypto.has(s)) ? syms.filter((s) => !crypto.has(s)) : syms;
  const times = [...new Set(clock.flatMap((s) => h.series[s]!.times))].sort((a, b) => a - b);
  const at = syms.map(() => -1);
  const values = times.map((t) => syms.reduce((sum, s, k) => {
    const sr = h.series[s]!;
    while (at[k]! + 1 < sr.times.length && sr.times[at[k]! + 1]! <= t) at[k]!++;
    const price = at[k]! >= 0 ? sr.closes[at[k]!]! : sr.previous_close ?? sr.closes[0]!;
    return sum + qty[s]! * price;
  }, flat));
  const out = { times: times.map((t) => t * 1000), values: values as (number | null)[], flat, symbols: syms.length };
  // Start from the prior close so the change matches the day's change.
  if (times.length > 1 && syms.every((s) => h.series[s]!.previous_close != null)) {
    out.times.unshift((times[0]! - (times[1]! - times[0]!)) * 1000);
    out.values.unshift(syms.reduce((sum, s) => sum + qty[s]! * h.series[s]!.previous_close!, flat));
  }
  return out;
}

/** Today's move per security (all accounts combined) and in total, from live quotes and current share counts. */
export function liveDay(positions: QuotedPosition[], quotes: Record<string, LiveQuote>) {
  const by: Record<string, Mover> = {};
  let gain = 0, quotedValue = 0, unquoted = 0;
  for (const p of positions) {
    const sym = (p.symbol ?? '').toUpperCase();
    const q = quotes[sym];
    if (!q) { if (p.asset_class !== 'cash' && sym !== 'CASH') unquoted += Number(p.value); continue; }
    const qty = Number(p.quantity);
    const g = qty * q.change;
    gain += g;
    quotedValue += qty * q.price;
    const m = (by[sym] ??= { symbol: sym, name: p.name ?? sym, change_pct: q.change_pct, gain: 0, value: 0, spark: q.spark });
    m.gain += g;
    m.value += qty * q.price;
  }
  return { gain, quotedValue, unquoted, movers: Object.values(by) };
}

const signedPct = (v: number) => `${v > 0 ? '+' : v < 0 ? '−' : ''}${pct(Math.abs(v), 2)}`;
const signedMoney = (v: number) => `${v >= 0 ? '+' : '−'}${money(Math.abs(v), { compact: Math.abs(v) >= 10000 })}`;

function Row({ m, emphasis }: { m: Mover; emphasis: 'pct' | 'gain' }) {
  const up = m.change_pct >= 0;
  return (
    <li className="grid grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-3 py-2">
      <span className="min-w-0"><SecurityLink symbol={m.symbol} logo={22} /><span className="block truncate text-xs text-muted" title={m.name}>{m.name}</span></span>
      {m.spark.length > 1 ? <Sparkline values={m.spark} width={64} height={22} positive={up} /> : <span />}
      <span className="text-right">
        {emphasis === 'pct'
          ? <><span className={`badge ${up ? 'bg-positive/10 text-positive' : 'bg-negative/10 text-negative'}`}>{signedPct(m.change_pct)}</span><span className={`block text-xs ${up ? 'text-positive' : 'text-negative'}`}>{signedMoney(m.gain)}</span></>
          : <><span className={`num font-medium ${m.gain >= 0 ? 'text-positive' : 'text-negative'}`}>{signedMoney(m.gain)}</span><span className="block text-xs text-muted">{signedPct(m.change_pct)} · {money(m.value, { compact: true })}</span></>}
      </span>
    </li>
  );
}

/** Biggest gainers, decliners and dollar movers among the holdings shown. */
export function Movers({ positions, live }: { positions: QuotedPosition[]; live: LiveQuotes | undefined }) {
  if (!live?.enabled || !Object.keys(live.quotes).length) return null;
  const { movers, unquoted } = liveDay(positions, live.quotes);
  if (!movers.length) return null;
  const up = movers.filter((m) => m.change_pct > 0).sort((a, b) => b.change_pct - a.change_pct);
  const down = movers.filter((m) => m.change_pct < 0).sort((a, b) => a.change_pct - b.change_pct);
  const impact = [...movers].sort((a, b) => Math.abs(b.gain) - Math.abs(a.gain));
  const col = (title: string, list: Mover[], emphasis: 'pct' | 'gain', empty: string) => (
    <div className="min-w-0">
      <p className="eyebrow">{title}</p>
      {list.length ? <ul className="divide-y divide-line text-sm">{list.slice(0, 5).map((m) => <Row key={m.symbol} m={m} emphasis={emphasis} />)}</ul> : <p className="py-3 text-sm text-muted">{empty}</p>}
    </div>
  );
  return (
    <Card title={live.session.cash_open ? 'Movers today' : 'Movers, last session'}
      subtitle={`${up.length} up · ${down.length} down · ${movers.length - up.length - down.length} flat${unquoted > 1 ? ` · ${money(unquoted, { compact: true })} without a live quote (mutual funds, private holdings)` : ''}`}
      actions={<span className="text-xs text-muted">{quoteTime(live)}</span>}>
      <div className="grid grid-cols-1 gap-6 md:grid-cols-3">
        {col('Up most', up, 'pct', 'Nothing up.')}
        {col('Down most', down, 'pct', 'Nothing down.')}
        {col('Moving the portfolio most', impact, 'gain', '—')}
      </div>
      <p className="mt-3 text-xs text-muted">{live.source}. Dollar moves use current share counts; buys and sells today aren't reflected until the next sync.</p>
    </Card>
  );
}

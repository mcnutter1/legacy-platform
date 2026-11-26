import { useState } from 'react';
import { useWsQuery } from '../api/hooks';
import { Card } from './ui';
import { ChartFrame, LineChart } from './charts';
import { SecurityLink, signedPct, tone } from './investments';
import { date, money, pct } from '../lib/format';

export interface DipCheck { code: string; label: string; met: boolean; points: number; detail: string; kind: 'signal' | 'quality' }
export interface Dip {
  symbol: string; name: string | null; price: number; change_pct: number; drawdown: number; high_52w: number; rsi: number | null; ma50: number | null; ma200: number | null;
  average_cost: number | null; below_cost: boolean | null; value: number; weight: number; analyst_upside: number | null; analysts: number | null;
  score: number; verdict: 'ripe' | 'watch' | null; checks: DipCheck[]; cautions: { code: string; detail: string }[]; live: boolean;
}
export interface Analysts {
  current: number | null; analysts: number; target: { mean: number | null; median: number | null; high: number | null; low: number | null };
  rating: { key: string | null; mean: number | null }; trend: { period: string; strong_buy: number; buy: number; hold: number; sell: number; strong_sell: number }[];
  changes: { date: string; firm: string | null; action: string | null; from: string | null; to: string | null; target: number | null }[]; as_of: string; source: string;
}
export interface Outlook { symbol: string; covered: boolean; analysts: Analysts | null; dip: (Dip & { method: string }) | null }

const VERDICT: Record<string, [string, string]> = { ripe: ['Ripe to buy', 'bg-positive/15 text-positive'], watch: ['Watch', 'bg-gold-tint text-gold'] };

function Badge({ v }: { v: Dip['verdict'] }) {
  if (!v) return <span className="badge bg-sunken text-muted">No dip</span>;
  const [l, c] = VERDICT[v]!;
  return <span className={`badge ${c}`}>{l}</span>;
}

function Chips({ d }: { d: Dip }) {
  return (
    <span className="flex flex-wrap gap-1">
      {d.checks.filter((c) => c.met).map((c) => <span key={c.code} title={c.detail} className={`rounded-full px-2 py-0.5 text-[11px] ${c.kind === 'signal' ? 'bg-negative/10 text-negative' : 'bg-pine-tint text-pine'}`}>{c.label}</span>)}
      {d.cautions.map((c) => <span key={c.code} title={c.detail} className="rounded-full bg-warning/15 px-2 py-0.5 text-[11px] text-warning">⚠ {c.code === 'falling_knife' ? 'Falling knife' : c.code === 'concentrated' ? 'Large position' : 'Targets below price'}</span>)}
    </span>
  );
}

/** Investments: holdings that dipped and look worth a closer look, with the reasons. */
export function DipCard() {
  const q = useWsQuery<{ enabled: boolean; candidates: Dip[]; checked: number; method: string }>(['portfolio-dips'], 'portfolio/dips', { retry: false, staleTime: 300_000 });
  const [all, setAll] = useState(false);
  if (q.isLoading) return <Card title="Buy the dip"><p className="text-sm text-muted">Checking your holdings against recent prices…</p></Card>;
  const d = q.data;
  if (!d?.enabled) return null;
  const list = all ? d.candidates : d.candidates.slice(0, 5);
  return (
    <Card title="Buy the dip" subtitle={`${d.candidates.filter((c) => c.verdict === 'ripe').length} ripe · ${d.candidates.filter((c) => c.verdict === 'watch').length} to watch, of ${d.checked} holdings checked`} pad={false}>
      {d.candidates.length === 0 ? <p className="px-5 pb-4 text-sm text-muted">Nothing you hold has dipped enough to flag right now.</p> : (
        <ul className="divide-y divide-line">
          {list.map((c) => (
            <li key={c.symbol} className="flex flex-col gap-2 px-5 py-3 sm:flex-row sm:items-start sm:justify-between">
              <div className="min-w-0">
                <p className="flex flex-wrap items-center gap-2"><SecurityLink symbol={c.symbol} /><span className="truncate text-sm text-ink-soft">{c.name}</span><Badge v={c.verdict} /></p>
                <p className="mt-1 text-xs text-muted">{money(c.price, { cents: true })} · <span className={tone(c.change_pct)}>{signedPct(c.change_pct, 1)} today</span> · {pct(-c.drawdown, 0)} off the high
                  {c.rsi != null && ` · RSI ${Math.round(c.rsi)}`}{c.analyst_upside != null && <> · analysts <span className={tone(c.analyst_upside)}>{signedPct(c.analyst_upside, 0)}</span></>}
                  {c.below_cost && c.average_cost != null && ` · below your ${money(c.average_cost, { cents: true })} average cost`}</p>
                <div className="mt-1.5"><Chips d={c} /></div>
              </div>
              <span className="num shrink-0 text-xs text-muted">{c.score} pts</span>
            </li>
          ))}
        </ul>
      )}
      <div className="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
        <details className="text-xs text-muted"><summary className="cursor-pointer">How this works</summary><p className="mt-1 max-w-3xl">{d.method}</p></details>
        {d.candidates.length > 5 && <button className="btn-ghost btn-sm" onClick={() => setAll((v) => !v)}>{all ? 'Show fewer' : `Show all ${d.candidates.length}`}</button>}
      </div>
    </Card>
  );
}

/** Security page: every buy-the-dip check, met or not, and the verdict. */
export function DipChecklist({ d }: { d: Dip & { method: string } }) {
  return (
    <Card title="Buy the dip?" actions={<Badge v={d.verdict} />} subtitle={`${d.score} point${d.score === 1 ? '' : 's'}; 3 or more with a price signal is "ripe", 2 is "watch"`}>
      <ul className="space-y-2 text-sm">
        {d.checks.map((c) => (
          <li key={c.code} className="flex items-start gap-2">
            <span aria-hidden className={`mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] ${c.met ? (c.kind === 'signal' ? 'bg-negative/15 text-negative' : 'bg-positive/15 text-positive') : 'bg-sunken text-muted'}`}>{c.met ? '✓' : '·'}</span>
            <span className="min-w-0"><span className={c.met ? 'font-medium' : 'text-ink-soft'}>{c.label}</span>{c.met && <span className="ml-1 text-xs text-muted">+{c.points}</span>}
              <span className="block text-xs text-muted">{c.detail}</span></span>
          </li>
        ))}
        {d.cautions.map((c) => <li key={c.code} className="flex items-start gap-2 text-warning"><span aria-hidden className="mt-0.5 w-5 text-center">⚠</span><span className="text-xs">{c.detail}</span></li>)}
        {d.below_cost && d.average_cost != null && <li className="text-xs text-muted">The price is below your average cost of {money(d.average_cost, { cents: true })}; buying more would lower it.</li>}
      </ul>
      <details className="mt-3 text-xs text-muted"><summary className="cursor-pointer">How this works</summary><p className="mt-1">{d.method}</p></details>
    </Card>
  );
}

const RATING: Record<string, string> = { strong_buy: 'Strong buy', buy: 'Buy', hold: 'Hold', underperform: 'Underperform', sell: 'Sell', none: 'No rating' };
const MIX: [keyof Analysts['trend'][number], string, string][] = [['strong_buy', 'Strong buy', '#1f6b4a'], ['buy', 'Buy', '#5b9a72'], ['hold', 'Hold', '#c7a46a'], ['sell', 'Sell', '#c97a5f'], ['strong_sell', 'Strong sell', '#9b3b2e']];

/** Security page: 12-month analyst price targets against the last year of prices, the rating mix and recent changes. */
export function AnalystCard({ a, closes, times, price }: { a: Analysts; closes: number[]; times: number[]; price: number | null }) {
  const px = price ?? a.current ?? closes[closes.length - 1] ?? null;
  const t = a.target;
  const up = px && t.mean ? t.mean / px - 1 : null;
  const now = a.trend.find((x) => x.period === '0m') ?? a.trend[0];
  const votes = now ? MIX.reduce((s, [k]) => s + Number(now[k]), 0) : 0;
  // Last year of monthly closes, then a straight path to the low, average and high targets 12 months out.
  const monthly: { label: string; v: number }[] = [];
  times.forEach((tm, i) => { const l = new Date(tm).toLocaleString('en-US', { month: 'short', year: '2-digit' }); if (monthly[monthly.length - 1]?.label !== l) monthly.push({ label: l, v: closes[i]! }); else monthly[monthly.length - 1]!.v = closes[i]!; });
  const hist = monthly.slice(-13);
  const ahead = Array.from({ length: 12 }, (_, i) => { const d = new Date(); d.setMonth(d.getMonth() + i + 1); return d.toLocaleString('en-US', { month: 'short', year: '2-digit' }); });
  const n = hist.length;
  const proj = (target: number | null) => [...hist.map((_, i) => (i === n - 1 ? px : null)), ...ahead.map((_, i) => (target != null && px != null ? px + ((target - px) * (i + 1)) / 12 : null))];
  return (
    <Card title="Analyst forecasts" subtitle={`${a.analysts} analyst${a.analysts === 1 ? '' : 's'} · 12-month price targets`}>
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
        <div className="space-y-4 lg:col-span-2">
          <dl className="grid grid-cols-2 gap-3 text-sm">
            <div><dt className="text-xs text-muted">Average target</dt><dd className="num text-xl font-semibold">{t.mean != null ? money(t.mean, { cents: true }) : '—'}</dd>
              {up != null && <dd className={`text-xs ${tone(up)}`}>{signedPct(up, 1)} from {money(px!, { cents: true })}</dd>}</div>
            <div><dt className="text-xs text-muted">Consensus</dt><dd className="text-xl font-semibold">{RATING[a.rating.key ?? 'none'] ?? a.rating.key}</dd>
              {a.rating.mean != null && <dd className="text-xs text-muted">{a.rating.mean.toFixed(1)} on a 1 (strong buy) to 5 (sell) scale</dd>}</div>
            <div><dt className="text-xs text-muted">Range of targets</dt><dd className="num">{t.low != null ? money(t.low, { cents: true }) : '—'} – {t.high != null ? money(t.high, { cents: true }) : '—'}</dd></div>
            <div><dt className="text-xs text-muted">Median target</dt><dd className="num">{t.median != null ? money(t.median, { cents: true }) : '—'}</dd></div>
          </dl>
          {t.low != null && t.high != null && px != null && <TargetBar low={t.low} high={t.high} mean={t.mean} price={px} />}
          {now && votes > 0 && (
            <div>
              <p className="mb-1 text-xs text-muted">Ratings this month</p>
              <div className="flex h-3 overflow-hidden rounded-full" role="img" aria-label={MIX.map(([k, l]) => `${l} ${now[k]}`).join(', ')}>
                {MIX.map(([k, l, c]) => Number(now[k]) > 0 && <div key={k} title={`${l}: ${now[k]}`} style={{ width: `${(Number(now[k]) / votes) * 100}%`, background: c }} />)}
              </div>
              <ul className="mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-xs text-ink-soft">{MIX.map(([k, l, c]) => <li key={k} className="flex items-center gap-1"><span className="inline-block h-2 w-2 rounded-sm" style={{ background: c }} />{l} {now[k]}</li>)}</ul>
            </div>
          )}
        </div>
        <div className="min-w-0 lg:col-span-3">
          {n > 1 && px != null && t.mean != null ? (
            <ChartFrame title="Where analysts see it in 12 months" summary={`Average target ${money(t.mean, { cents: true })}`}
              chart={<LineChart labels={[...hist.map((h) => h.label), ...ahead]} height={240} zero={false} format={(v) => money(v, { compact: true })}
                series={[{ label: 'Price', values: [...hist.map((h, i) => (i === n - 1 ? px : h.v)), ...ahead.map(() => null)], color: '#1f3a33' },
                  { label: 'Average target', values: proj(t.mean), color: '#2f6b4f', dashed: true },
                  ...(t.high != null ? [{ label: 'High target', values: proj(t.high), color: '#8fb7a0', dashed: true }] : []),
                  ...(t.low != null ? [{ label: 'Low target', values: proj(t.low), color: '#c97a5f', dashed: true }] : [])]}
                band={t.low != null && t.high != null ? { low: proj(t.low), high: proj(t.high), color: '#2f6b4f', label: 'Target range' } : undefined} />}
              table={<table className="data-table"><thead><tr><th>Target</th><th className="text-right">Price</th><th className="text-right">vs. today</th></tr></thead>
                <tbody>{([['Low', t.low], ['Median', t.median], ['Average', t.mean], ['High', t.high]] as const).map(([l, v]) => <tr key={l}><td>{l}</td><td className="num text-right">{v != null ? money(v, { cents: true }) : '—'}</td><td className={`num text-right ${tone(v != null ? v / px - 1 : null)}`}>{v != null ? signedPct(v / px - 1, 1) : '—'}</td></tr>)}</tbody></table>} />
          ) : <p className="text-sm text-muted">No price targets published.</p>}
        </div>
      </div>
      {a.changes.length > 0 && (
        <div className="table-wrap mt-5">
          <table className="data-table">
            <caption className="sr-only">Recent rating changes</caption>
            <thead><tr><th>Date</th><th>Firm</th><th>Action</th><th>Rating</th><th className="text-right">Target</th></tr></thead>
            <tbody>{a.changes.map((c, i) => (
              <tr key={i}><td className="num">{date(c.date)}</td><td>{c.firm}</td><td className={c.action === 'up' ? 'text-positive' : c.action === 'down' ? 'text-negative' : ''}>{ACTION[c.action ?? ''] ?? c.action}</td>
                <td>{c.from && c.from !== c.to ? `${c.from} → ` : ''}{c.to}</td><td className="num text-right">{c.target != null ? money(c.target, { cents: true }) : '—'}</td></tr>
            ))}</tbody>
          </table>
        </div>
      )}
      <p className="mt-3 text-xs text-muted">{a.source}. Targets are what analysts expect the price to be in about 12 months; the dashed paths simply connect today's price to them.</p>
    </Card>
  );
}

const ACTION: Record<string, string> = { up: 'Upgrade', down: 'Downgrade', init: 'Initiated', main: 'Maintained', reit: 'Reiterated' };

function TargetBar({ low, high, mean, price }: { low: number; high: number; mean: number | null; price: number }) {
  const lo = Math.min(low, price), hi = Math.max(high, price);
  const at = (v: number) => `${((v - lo) / (hi - lo || 1)) * 100}%`;
  return (
    <div aria-label={`Targets from ${money(low)} to ${money(high)}; price ${money(price)}`} role="img">
      <div className="relative mt-5 h-2 rounded-full bg-sunken">
        <div className="absolute h-2 rounded-full bg-pine/25" style={{ left: at(low), width: `calc(${at(high)} - ${at(low)})` }} />
        {mean != null && <div className="absolute -top-1 h-4 w-1 rounded bg-pine" style={{ left: `calc(${at(mean)} - 2px)` }} title={`Average ${money(mean, { cents: true })}`} />}
        <div className="absolute -top-5 -translate-x-1/2 whitespace-nowrap text-[11px] text-ink" style={{ left: at(price) }}>Now ▾</div>
        <div className="absolute -top-1.5 h-5 w-0.5 bg-ink" style={{ left: at(price) }} />
      </div>
      <div className="mt-1 flex justify-between text-[11px] text-muted"><span>Low {money(low, { compact: true })}</span><span>High {money(high, { compact: true })}</span></div>
    </div>
  );
}

export function useOutlook(symbol: string, enabled: boolean) {
  return useWsQuery<Outlook>(['security-outlook', symbol], `portfolio/securities/${encodeURIComponent(symbol)}/outlook`, { retry: false, staleTime: 600_000, enabled });
}

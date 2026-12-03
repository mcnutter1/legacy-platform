import { useState } from 'react';
import { useWsQuery } from '../api/hooks';
import { Card } from './ui';
import { ChartFrame, ChartTip, LineChart } from './charts';
import { SecurityLink, signedPct, tone } from './investments';
import { date, money, pct } from '../lib/format';

export interface DipCheck { code: string; label: string; met: boolean; points: number; detail: string; kind: 'signal' | 'quality' }
export interface Dip {
  symbol: string; name: string | null; price: number; change_pct: number; drawdown: number; high_52w: number; rsi: number | null; ma50: number | null; ma200: number | null;
  dip: { depth: number; peak: number; peak_on: string; days: number; low: number; low_on: string; bounce: number; sigma: number; daily_vol: number; to_peak: number | null };
  average_cost: number | null; below_cost: boolean | null; quantity: number; value: number; weight: number; analyst_upside: number | null; analysts: number | null; analyst_target: number | null;
  score: number; verdict: 'ripe' | 'watch' | null; checks: DipCheck[]; cautions: { code: string; detail: string }[]; live: boolean;
  chart: { dates: string[]; closes: number[]; ma50: (number | null)[]; ma200: (number | null)[] };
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

export function useDips() {
  return useWsQuery<{ enabled: boolean; candidates: Dip[]; checked: number; method: string }>(['portfolio-dips'], 'portfolio/dips', { retry: false, staleTime: 300_000 });
}

/** Investments: holdings that dipped and look worth a closer look, each with its chart and the reasons. */
export function DipCard() {
  const q = useDips();
  const [all, setAll] = useState(false);
  if (q.isLoading) return <Card title="Buy the dip"><p className="text-sm text-muted">Checking your holdings against recent prices…</p></Card>;
  const d = q.data;
  if (!d?.enabled) return null;
  const ripe = d.candidates.filter((c) => c.verdict === 'ripe').length;
  const list = all ? d.candidates : d.candidates.slice(0, 4);
  return (
    <Card title="Buy the dip" subtitle={`${ripe} ripe · ${d.candidates.length - ripe} to watch, of ${d.checked} holdings checked against their own recent highs`}>
      {d.candidates.length === 0 ? <p className="text-sm text-muted">Nothing you hold has fallen enough from its recent high to flag right now.</p> : (
        <ul className="grid grid-cols-1 gap-4 lg:grid-cols-2">{list.map((c) => <DipTile key={c.symbol} c={c} />)}</ul>
      )}
      <div className="mt-4 flex flex-wrap items-center justify-between gap-2">
        <details className="text-xs text-muted"><summary className="cursor-pointer">How the dip is measured</summary><p className="mt-1 max-w-3xl">{d.method}</p></details>
        {d.candidates.length > 4 && <button className="btn-secondary btn-sm" onClick={() => setAll((v) => !v)}>{all ? 'Show fewer' : `Show all ${d.candidates.length}`}</button>}
      </div>
    </Card>
  );
}

/** One opportunity: how big the dip is, the chart that shows it, why it counts, and what recovery would mean. */
export function DipTile({ c, as: Tag = 'li' }: { c: Dip; as?: 'li' | 'div' }) {
  const x = c.dip;
  const reasons = c.checks.filter((k) => k.met);
  const recovery = x.to_peak != null ? x.to_peak * c.value : null;
  return (
    <Tag className="rounded-xl border border-line p-4">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="flex flex-wrap items-center gap-2"><SecurityLink symbol={c.symbol} logo={28} className="text-lg font-semibold hover:text-pine hover:underline" /><Badge v={c.verdict} /></p>
          <p className="truncate text-xs text-muted">{c.name}</p>
        </div>
        <div className="text-right">
          <p className="num text-2xl font-semibold text-negative">{signedPct(x.depth, 1)}</p>
          <p className="text-xs text-muted">from its {date(x.peak_on)} high</p>
        </div>
      </div>
      <p className="mt-2 text-sm">
        {money(x.peak, { cents: true })} → <strong>{money(c.price, { cents: true })}</strong> over {x.days} trading day{x.days === 1 ? '' : 's'}
        {Math.abs(c.change_pct) >= 0.001 && <> · <span className={tone(c.change_pct)}>{signedPct(c.change_pct, 1)} today</span></>}
        {x.bounce >= 0.01 && <> · <span className="text-positive">up {pct(x.bounce, 1)} from the {date(x.low_on)} low</span></>}
      </p>
      <DipChart c={c} />
      <ul className="mt-3 space-y-1 text-xs">
        {reasons.map((k) => (
          <li key={k.code} className="flex gap-2"><span aria-hidden className={k.kind === 'signal' ? 'text-negative' : 'text-positive'}>{k.kind === 'signal' ? '▼' : '✓'}</span>
            <span><span className="font-medium">{k.label}</span> <span className="text-muted">— {k.detail}</span></span></li>
        ))}
        {c.cautions.map((k) => <li key={k.code} className="flex gap-2 text-warning"><span aria-hidden>⚠</span><span>{k.detail}</span></li>)}
      </ul>
      <dl className="mt-3 grid grid-cols-3 gap-2 border-t border-line pt-3 text-xs">
        <div><dt className="text-muted">Back to the high</dt><dd className="num font-semibold text-positive">{x.to_peak != null ? signedPct(x.to_peak, 1) : '—'}</dd>
          {recovery != null && recovery > 0 && <dd className="text-muted">+{money(recovery, { compact: true })} on yours</dd>}</div>
        <div><dt className="text-muted">Analysts' target</dt><dd className={`num font-semibold ${tone(c.analyst_upside)}`}>{c.analyst_upside != null ? signedPct(c.analyst_upside, 0) : '—'}</dd>
          {c.analyst_target != null && <dd className="text-muted">{money(c.analyst_target, { cents: true })}</dd>}</div>
        <div><dt className="text-muted">You hold</dt><dd className="num font-semibold">{money(c.value, { compact: true })}</dd>
          <dd className="text-muted">{pct(c.weight, 1)}{c.average_cost != null ? ` · cost ${money(c.average_cost, { cents: true })}` : ''}</dd></div>
      </dl>
    </Tag>
  );
}

/** Six months of closes with the 50- and 200-day averages; the fall from the recent peak is shaded and labelled. */
export function DipChart({ c, height = 150 }: { c: Dip; height?: number }) {
  const [hover, setHover] = useState<number | null>(null);
  const { dates, closes, ma50, ma200 } = c.chart;
  const W = typeof window !== 'undefined' && window.innerWidth < 640 ? 340 : 520, H = height, P = { l: 6, r: 6, t: 16, b: 16 };
  const n = closes.length;
  if (n < 2) return null;
  const vals = [...closes, ...ma50, ...ma200].filter((v): v is number => v != null);
  const lo = Math.min(...vals), hi = Math.max(...vals);
  const x = (i: number) => P.l + (i / (n - 1)) * (W - P.l - P.r);
  const y = (v: number) => P.t + (1 - (v - lo) / (hi - lo || 1)) * (H - P.t - P.b);
  const line = (vs: (number | null)[]) => vs.map((v, i) => (v == null ? '' : `${i === 0 || vs[i - 1] == null ? 'M' : 'L'}${x(i).toFixed(1)},${y(v).toFixed(1)}`)).join('');
  const pk = Math.max(0, dates.lastIndexOf(c.dip.peak_on));
  const lw = Math.max(pk, dates.lastIndexOf(c.dip.low_on));
  const area = `M${x(pk)},${y(c.dip.peak)}${closes.slice(pk).map((v, k) => `L${x(pk + k).toFixed(1)},${y(v).toFixed(1)}`).join('')}L${x(n - 1)},${y(c.dip.peak)}Z`;
  return (
    <figure className="relative mt-3">
      <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full" role="img" aria-label={`${c.symbol}: fell ${pct(-c.dip.depth, 1)} from ${money(c.dip.peak)} on ${date(c.dip.peak_on)} to ${money(c.price)}`}
        onPointerMove={(ev) => { const r = ev.currentTarget.getBoundingClientRect(); setHover(Math.min(n - 1, Math.max(0, Math.round((((ev.clientX - r.left) / r.width) * W - P.l) / ((W - P.l - P.r) / (n - 1)))))); }}
        onPointerLeave={() => setHover(null)}>
        <path d={area} fill="#9b3b2e" opacity={0.12} />
        <line x1={x(pk)} x2={x(n - 1)} y1={y(c.dip.peak)} y2={y(c.dip.peak)} stroke="#9b3b2e" strokeDasharray="3 3" opacity={0.6} />
        <path d={line(ma200)} fill="none" stroke="#a8823a" strokeWidth={1.25} strokeDasharray="5 3" />
        <path d={line(ma50)} fill="none" stroke="#2f5a7a" strokeWidth={1.25} strokeDasharray="2 2" />
        <path d={line(closes)} fill="none" stroke="#1f3a33" strokeWidth={1.75} strokeLinejoin="round" />
        <circle cx={x(pk)} cy={y(c.dip.peak)} r={3.5} fill="#fff" stroke="#1f3a33" strokeWidth={1.5} />
        <text x={Math.min(Math.max(x(pk) - 20, 2), W - 80)} y={Math.max(10, y(c.dip.peak) - 6)} fontSize="10" fill="#3d4440">High {money(c.dip.peak, { cents: true })}</text>
        {lw !== n - 1 && <circle cx={x(lw)} cy={y(c.dip.low)} r={3} fill="#9b3b2e" />}
        <circle cx={x(n - 1)} cy={y(c.price)} r={4} fill="#9b3b2e" stroke="#fff" strokeWidth={1.5} />
        <text x={x(n - 1) - 6} y={Math.min(H - 18, y(c.price) + 14)} textAnchor="end" fontSize="11" fontWeight="600" fill="#9b3b2e">{signedPct(c.dip.depth, 1)}</text>
        {hover != null && <line x1={x(hover)} x2={x(hover)} y1={P.t} y2={H - P.b} stroke="#1f3a33" strokeOpacity={0.3} />}
        <text x={P.l} y={H - 3} fontSize="9" fill="#6b716c">{date(dates[0]!)}</text>
        <text x={W - P.r} y={H - 3} textAnchor="end" fontSize="9" fill="#6b716c">Today</text>
      </svg>
      {hover != null && <ChartTip pos={x(hover) / W} title={date(dates[hover]!)} rows={[
        { label: 'Close', value: money(closes[hover]!, { cents: true }), color: '#1f3a33' },
        ...(ma50[hover] != null ? [{ label: '50-day avg', value: money(ma50[hover]!, { cents: true }), color: '#2f5a7a', dashed: true }] : []),
        ...(ma200[hover] != null ? [{ label: '200-day avg', value: money(ma200[hover]!, { cents: true }), color: '#a8823a', dashed: true }] : []),
        ...(hover >= pk ? [{ label: 'From the high', value: signedPct(closes[hover]! / c.dip.peak - 1, 1) }] : []),
      ]} />}
      <figcaption className="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-ink-soft">
        <span className="flex items-center gap-1"><span className="inline-block w-3 border-t-2 border-pine" />Price</span>
        <span className="flex items-center gap-1"><span className="inline-block w-3 border-t-2 border-dotted border-[#2f5a7a]" />50-day avg</span>
        <span className="flex items-center gap-1"><span className="inline-block w-3 border-t-2 border-dashed border-[#a8823a]" />200-day avg</span>
        <span className="flex items-center gap-1"><span className="inline-block h-2.5 w-3 rounded-sm bg-negative/15" />The dip</span>
      </figcaption>
    </figure>
  );
}

/** Security page: every buy-the-dip check, met or not, and the verdict. */
export function DipChecklist({ d }: { d: Dip & { method: string } }) {
  return (
    <Card title="Buy the dip?" actions={<Badge v={d.verdict} />} subtitle={`${d.score} point${d.score === 1 ? '' : 's'}; 4 or more with a pullback or down day is "ripe", 3 is "watch"`}>
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <div>
        <p className="text-sm">{d.dip.days ? <><strong className="text-negative">{signedPct(d.dip.depth, 1)}</strong> from its {money(d.dip.peak, { cents: true })} high on {date(d.dip.peak_on)}, {d.dip.days} trading day{d.dip.days === 1 ? '' : 's'} ago
          {d.dip.to_peak != null && d.dip.to_peak > 0.005 && <> · <span className="text-positive">{signedPct(d.dip.to_peak, 1)}</span> to get back there</>}</> : 'At its three-month high.'}</p>
        <DipChart c={d} height={170} />
      </div>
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
      </div>
      <details className="mt-3 text-xs text-muted"><summary className="cursor-pointer">How the dip is measured</summary><p className="mt-1">{d.method}</p></details>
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

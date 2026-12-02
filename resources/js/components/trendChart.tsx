import { useRef, useState, type ReactNode } from 'react';
import { ChartFrame } from './charts';
import { Money } from './ui';
import { date, money } from '../lib/format';

export interface TrendLine { label: string; values: (number | null)[]; color?: string; dashed?: boolean }
export interface TrendProjection { label: string; points: { t: number; v: number; label: string }[] }
/** money: $ values; signed: +/− $ change; pct: fraction shown as +/− percent. */
export type TrendFormat = 'money' | 'signed' | 'pct';

const W = 760, P = { l: 64, r: 16, t: 16, b: 28 };
const PRIMARY = '#1f3a33', GOLD = '#a8823a', GAIN = '#2f7d5b', LOSS = '#b4532a';
const SECONDARY = ['#3f7d6e', '#b4532a', '#6b716c'];
const ET = 'America/New_York';

/**
 * The standard value-over-time chart (Net worth, Accounts, Investments): the first line is filled,
 * other lines are thin, and an optional dashed projection continues from the last actual point. A `baseline`
 * (the period's starting value) is drawn as a dotted line and splits the first line and its fill: green above, red below.
 */
export function TrendChart({ title, summary, times, lines, projection, height = 280, legend = true, footer, intraday = false, format = 'money', reference, baseline }: {
  title: string; summary: string; times: number[]; lines: TrendLine[]; projection?: TrendProjection | null; height?: number; legend?: boolean; footer?: ReactNode; intraday?: boolean;
  format?: TrendFormat; reference?: { value: number; label: string } | null;
  /** Gain/loss line: the first series is green above it and red below it. */
  baseline?: { value: number; label: string; short?: string } | null;
}) {
  const [hover, setHover] = useState<number | null>(null);
  const svg = useRef<SVGSVGElement>(null);
  const H = height;
  const nowT = Date.now();
  const primary = lines[0]!;
  const labelOf = (t: number) => (intraday ? `${new Date(t).toLocaleString('en-US', { timeZone: ET, weekday: 'short', hour: 'numeric', minute: '2-digit' })} ET` : date(new Date(t).toISOString().slice(0, 10)));
  const actual = times.map((t, i) => ({ t, label: labelOf(t), values: lines.map((l) => l.values[i] ?? null), kind: 'actual' as const }))
    .filter((p) => p.values.some((v) => v != null));
  const lastActual = [...actual].reverse().find((p) => p.values[0] != null);
  const proj = projection && projection.points.length && lastActual
    ? [{ t: lastActual.t, v: lastActual.values[0]!, label: lastActual.label }, ...projection.points.filter((p) => p.t > lastActual.t)] : [];
  const all = [...actual, ...proj.slice(1).map((p) => ({ t: p.t, label: p.label, values: [p.v] as (number | null)[], kind: 'projection' as const }))];
  if (!all.length) return <p className="py-10 text-center text-sm text-muted">No history yet.</p>;
  const t0 = all[0]!.t, t1 = Math.max(all[all.length - 1]!.t, t0 + (intraday ? 3600000 : 86400000));
  const vals = [...all.flatMap((p) => p.values).filter((v): v is number => v != null), ...(reference ? [reference.value] : []), ...(baseline ? [baseline.value] : [])];
  const unit = format === 'pct' ? 0.0001 : 1;
  const vmin = Math.min(...vals), vmax = Math.max(...vals, vmin + unit);
  // Long-range value charts keep some context below the line; intraday charts fit the day's range so small moves show.
  const pad = Math.max((vmax - vmin) * 0.12, intraday || format !== 'money' ? 0 : Math.abs(vmax) * 0.02, unit);
  const lo = vmin >= 0 && format === 'money' ? Math.max(0, vmin - pad) : vmin - pad, hi = vmax + pad;
  const x = (t: number) => P.l + ((t - t0) / (t1 - t0)) * (W - P.l - P.r);
  const y = (v: number) => P.t + (1 - (v - lo) / (hi - lo || 1)) * (H - P.t - P.b);
  const raw = Math.pow(10, Math.floor(Math.log10((hi - lo) / 4 || 1)));
  const step = raw * ((hi - lo) / raw / 4 >= 5 ? 5 : (hi - lo) / raw / 4 >= 2 ? 2 : 1);
  const ticks: number[] = [];
  for (let k = Math.ceil(lo / step); k * step <= hi; k++) ticks.push(k * step);
  const tick = (v: number) => {
    const a = Math.abs(v), sign = v < -1e-12 ? '−' : format !== 'money' && v > 1e-12 ? '+' : '';
    if (format === 'pct') return `${sign}${(a * 100).toFixed(step * 100 >= 1 ? 0 : step * 100 >= 0.1 ? 1 : 2)}%`;
    const s = `${sign}$`;
    if (a >= 1e6) return `${s}${(a / 1e6).toFixed(step >= 1e6 ? 0 : step >= 1e5 ? 1 : 2)}M`;
    if (a >= 1e3) return `${s}${(a / 1e3).toFixed(step >= 1e3 ? 0 : 1)}K`;
    return `${sign}${money(a)}`;
  };
  const fmt = (v: number) => format === 'pct' ? `${v > 0 ? '+' : v < 0 ? '−' : ''}${(Math.abs(v) * 100).toFixed(2)}%`
    : format === 'signed' ? `${v > 0 ? '+' : v < 0 ? '−' : ''}${money(Math.abs(v))}` : money(v);
  const xTicks = intraday ? intradayTicks(t0, t1, all.map((p) => p.t)) : axisTicks(t0, t1);
  const linePath = (pts: { t: number; v: number | null }[]) => {
    let d = '', pen = false;
    for (const p of pts) {
      if (p.v == null) { pen = false; continue; }
      d += `${pen ? 'L' : 'M'}${x(p.t).toFixed(1)},${y(p.v).toFixed(1)}`;
      pen = true;
    }
    return d;
  };
  const series = (i: number) => actual.map((p) => ({ t: p.t, v: p.values[i] ?? null }));
  const prim = series(0).filter((p) => p.v != null) as { t: number; v: number }[];
  const base = y(format === 'money' ? Math.max(lo, 0) : Math.min(Math.max(0, lo), hi));
  const hp = hover != null ? all[hover] : null;
  const gid = title.replace(/\W/g, '');
  // Where the baseline crosses the plot, as a fraction of its height: the gradients switch colour there.
  const split = baseline ? Math.min(1, Math.max(0, (y(baseline.value) - P.t) / (H - P.t - P.b))) : null;
  const colorOf = (i: number) => (i === 0 ? (split != null ? `url(#trend-line-${gid})` : primary.color ?? PRIMARY) : lines[i]!.color ?? SECONDARY[(i - 1) % SECONDARY.length]!);
  const dotOf = (i: number, v: number) => (i === 0 && baseline ? (v < baseline.value ? LOSS : GAIN) : colorOf(i));
  return (
    <div>
      <ChartFrame title={title} summary={summary}
        chart={
          <div className="relative">
            <svg ref={svg} viewBox={`0 0 ${W} ${H}`} className="h-auto w-full touch-pan-y" onPointerLeave={() => setHover(null)}
              onPointerMove={(e) => {
                const r = svg.current!.getBoundingClientRect();
                const px = ((e.clientX - r.left) / r.width) * W;
                let best = 0;
                all.forEach((p, i) => { if (Math.abs(x(p.t) - px) < Math.abs(x(all[best]!.t) - px)) best = i; });
                setHover(best);
              }}>
              <defs>
                {split == null
                  ? <linearGradient id={`trend-${gid}`} x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stopColor={colorOf(0)} stopOpacity={0.25} /><stop offset="100%" stopColor={colorOf(0)} stopOpacity={0.02} /></linearGradient>
                  : <>
                    <linearGradient id={`trend-line-${gid}`} gradientUnits="userSpaceOnUse" x1="0" x2="0" y1={P.t} y2={H - P.b}>
                      <stop offset={split} stopColor={GAIN} /><stop offset={split} stopColor={LOSS} />
                    </linearGradient>
                    <linearGradient id={`trend-${gid}`} gradientUnits="userSpaceOnUse" x1="0" x2="0" y1={P.t} y2={H - P.b}>
                      <stop offset={0} stopColor={GAIN} stopOpacity={0.22} /><stop offset={split} stopColor={GAIN} stopOpacity={0.04} />
                      <stop offset={split} stopColor={LOSS} stopOpacity={0.04} /><stop offset={1} stopColor={LOSS} stopOpacity={0.22} />
                    </linearGradient>
                  </>}
              </defs>
              {ticks.map((v) => <g key={v}><line x1={P.l} x2={W - P.r} y1={y(v)} y2={y(v)} stroke={v === 0 ? '#b8b4aa' : '#ebe8e1'} strokeDasharray={v === 0 ? undefined : '2 4'} />
                <text x={P.l - 8} y={y(v) + 4} textAnchor="end" fontSize="11" fill="#6b716c">{tick(v)}</text></g>)}
              {xTicks.map((t) => <text key={t.t} x={x(t.t)} y={H - 8} textAnchor="middle" fontSize="11" fill="#6b716c">{t.label}</text>)}
              {reference && <g><line x1={P.l} x2={W - P.r} y1={y(reference.value)} y2={y(reference.value)} stroke="#6b716c" strokeDasharray="1 4" strokeWidth={1.5} />
                <text x={W - P.r - 2} y={y(reference.value) - 4} textAnchor="end" fontSize="10" fill="#6b716c">{reference.label}</text></g>}
              {baseline && <g><line x1={P.l} x2={W - P.r} y1={y(baseline.value)} y2={y(baseline.value)} stroke="#6b716c" strokeDasharray="1 4" strokeWidth={1.5} />
                <text x={W - P.r - 2} y={y(baseline.value) - 4} textAnchor="end" fontSize="10" fill="#6b716c">{baseline.label}</text></g>}
              {prim.length > 1 && <path d={`${linePath(prim)}L${x(prim[prim.length - 1]!.t)},${baseline ? y(baseline.value) : base}L${x(prim[0]!.t)},${baseline ? y(baseline.value) : base}Z`} fill={`url(#trend-${gid})`} />}
              {lines.slice(1).map((l, k) => <path key={l.label} d={linePath(series(k + 1))} fill="none" stroke={colorOf(k + 1)} strokeWidth={1.5} strokeDasharray={l.dashed ? '4 4' : undefined} strokeOpacity={0.85} />)}
              <path d={linePath(series(0))} fill="none" stroke={colorOf(0)} strokeWidth={2.5} strokeLinejoin="round" />
              {proj.length > 1 && <path d={linePath(proj)} fill="none" stroke={GOLD} strokeWidth={2} strokeDasharray="6 5" />}
              {proj.length > 1 && <><line x1={x(nowT)} x2={x(nowT)} y1={P.t} y2={H - P.b} stroke={PRIMARY} strokeOpacity={0.2} /><text x={x(nowT) + 4} y={P.t + 10} fontSize="10" fill="#6b716c">Today</text></>}
              {prim.length === 1 && <circle cx={x(prim[0]!.t)} cy={y(prim[0]!.v)} r={4} fill={dotOf(0, prim[0]!.v)} />}
              {hp && <g><line x1={x(hp.t)} x2={x(hp.t)} y1={P.t} y2={H - P.b} stroke={PRIMARY} strokeOpacity={0.3} />
                {hp.values.map((v, i) => v != null && <circle key={i} cx={x(hp.t)} cy={y(v)} r={i ? 3 : 4} fill={hp.kind === 'projection' ? GOLD : dotOf(i, v)} />)}</g>}
            </svg>
            {hp && <div className="pointer-events-none absolute top-2 rounded-lg border border-line bg-surface px-3 py-1.5 text-xs shadow-md" style={x(hp.t) / W > 0.6 ? { right: `${(1 - x(hp.t) / W) * 100 + 2}%`, maxWidth: `${(x(hp.t) / W) * 100 - 2}%` } : { left: `${(x(hp.t) / W) * 100 + 2}%`, maxWidth: `${(1 - x(hp.t) / W) * 100 - 2}%` }}>
              <p className="font-semibold">{hp.label}</p>
              {hp.kind === 'projection' ? <p>Projected {money(hp.values[0]!)}</p>
                : hp.values.map((v, i) => v != null && <p key={i} className="flex justify-between gap-4"><span className="text-ink-soft">{lines[i]!.label}</span><span className="num">{fmt(v)}</span></p>)}
              {baseline && hp.kind !== 'projection' && hp.values[0] != null && (() => {
                const diff = hp.values[0]! - baseline.value;
                return <p className={`flex justify-between gap-4 ${diff < 0 ? 'text-negative' : 'text-positive'}`}><span>vs {baseline.short ?? 'start'}</span>
                  <span className="num">{format === 'pct' ? `${diff >= 0 ? '+' : '−'}${(Math.abs(diff) * 100).toFixed(2)} pts` : `${diff >= 0 ? '+' : '−'}${money(Math.abs(diff))}`}</span></p>;
              })()}
            </div>}
          </div>
        }
        table={<table className="data-table text-sm"><thead><tr><th>Date</th>{lines.map((l) => <th key={l.label} className="text-right">{l.label}</th>)}</tr></thead>
          <tbody>{all.map((p, i) => <tr key={i}><td>{p.label}{p.kind === 'projection' ? ' (projected)' : ''}</td>{lines.map((l, k) => <td key={l.label} className="text-right">{p.values[k] != null ? (format === 'money' ? <Money value={p.values[k]} /> : <span className="num">{fmt(p.values[k]!)}</span>) : ''}</td>)}</tr>)}</tbody></table>} />
      {(legend || footer) && (
        <ul className="mt-2 flex flex-wrap items-center gap-4 text-xs text-ink-soft">
          {legend && lines.map((l, i) => <li key={l.label} className="flex items-center gap-1"><span className="inline-block w-4" style={{ borderTop: `${i ? 2 : 3}px ${l.dashed ? 'dashed' : 'solid'} ${dotOf(i, lastActual?.values[0] ?? 0)}` }} />{l.label}</li>)}
          {legend && proj.length > 1 && <li className="flex items-center gap-1"><span className="inline-block w-4 border-t-2 border-dashed" style={{ borderColor: GOLD }} />{projection!.label}</li>}
          {footer}
        </ul>
      )}
    </div>
  );
}

/** Small segmented toggle used above charts. */
export function Segmented<T extends string>({ value, onChange, options, label }: { value: T; onChange: (v: T) => void; options: [T, string][]; label: string }) {
  return (
    <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label={label}>
      {options.map(([k, l]) => <button key={k} type="button" className={`rounded-md px-2 py-0.5 text-xs ${value === k ? 'bg-pine text-white' : 'text-ink-soft'}`} aria-pressed={value === k} onClick={() => onChange(k)}>{l}</button>)}
    </div>
  );
}

/** Hour labels within a day; one label per trading day across several days (market time). */
function intradayTicks(t0: number, t1: number, ts: number[]): { t: number; label: string }[] {
  const out: { t: number; label: string }[] = [];
  if (t1 - t0 <= 36 * 3600000) {
    const every = (t1 - t0 > 8 * 3600000 ? 2 : 1) * 3600000;
    for (let h = Math.ceil(t0 / every) * every; h <= t1; h += every) out.push({ t: h, label: new Date(h).toLocaleString('en-US', { timeZone: ET, hour: 'numeric' }) });
    return out;
  }
  let last = '';
  for (const t of ts) {
    const day = new Date(t).toLocaleDateString('en-US', { timeZone: ET });
    if (day !== last) out.push({ t, label: new Date(t).toLocaleString('en-US', { timeZone: ET, weekday: 'short', day: 'numeric' }) });
    last = day;
  }
  return out;
}

/** Year labels for long spans, month labels for shorter ones, weekly labels within about a month. */
function axisTicks(t0: number, t1: number): { t: number; label: string }[] {
  const years = (t1 - t0) / (365.25 * 86400000);
  const out: { t: number; label: string }[] = [];
  if (years < 0.12) {
    for (let t = t0 + 7 * 86400000; t <= t1; t += 7 * 86400000) out.push({ t, label: new Date(t).toLocaleString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' }) });
    return out;
  }
  if (years > 2.5) {
    const every = Math.max(1, Math.ceil(years / 8));
    for (let yr = new Date(t0).getUTCFullYear() + 1; Date.UTC(yr, 0, 1) <= t1; yr++) if (yr % every === 0) out.push({ t: Date.UTC(yr, 0, 1), label: String(yr) });
    return out;
  }
  const months = years * 12;
  const every = months > 18 ? 3 : months > 7 ? 2 : 1;
  const d = new Date(t0);
  for (let m = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 1)); m.getTime() <= t1; m = new Date(Date.UTC(m.getUTCFullYear(), m.getUTCMonth() + every, 1))) {
    out.push({ t: m.getTime(), label: m.getUTCMonth() === 0 ? String(m.getUTCFullYear()) : m.toLocaleString('en-US', { month: 'short', timeZone: 'UTC' }) });
  }
  return out;
}

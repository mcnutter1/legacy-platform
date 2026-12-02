import { useId, useMemo, useState, type PointerEvent, type ReactNode } from 'react';
import { money } from '../lib/format';

export interface Series {
  label: string;
  values: (number | null)[];
  color: string;
  dashed?: boolean;
}

const PALETTE = ['#1f3a33', '#a8823a', '#2f5a7a', '#7a4f2f', '#5b6b3a', '#8a3b5a', '#3a6b6b', '#6b6f6a'];
export const color = (i: number) => PALETTE[i % PALETTE.length] as string;

/** Every chart has an equivalent, keyboard-accessible table. */
export function ChartFrame({ title, chart, table, summary }: { title: string; chart: ReactNode; table: ReactNode; summary?: string }) {
  const [asTable, setAsTable] = useState(false);
  return (
    <figure className="m-0">
      <div className="mb-2 flex items-center justify-between gap-3">
        <figcaption className="text-sm font-medium text-ink-soft">{title}</figcaption>
        <button className="btn-ghost btn-sm" aria-pressed={asTable} onClick={() => setAsTable((v) => !v)}>{asTable ? 'Show chart' : 'Show table'}</button>
      </div>
      {summary && <p className="sr-only">{summary}</p>}
      {asTable ? <div className="table-wrap max-h-96 overflow-y-auto">{table}</div> : <div aria-hidden="true">{chart}</div>}
    </figure>
  );
}

function scale(min: number, max: number, a: number, b: number) {
  const d = max - min || 1;
  return (v: number) => a + ((v - min) / d) * (b - a);
}

function ticks(min: number, max: number, n = 4): number[] {
  const span = max - min || 1;
  const step = Math.pow(10, Math.floor(Math.log10(span / n)));
  const err = (span / n) / step;
  const s = step * (err >= 7.5 ? 10 : err >= 3.5 ? 5 : err >= 1.5 ? 2 : 1);
  const out: number[] = [];
  for (let v = Math.ceil(min / s) * s; v <= max + 1e-9; v += s) out.push(v);
  return out;
}

export interface TipRow { label: string; value: string; color?: string; dashed?: boolean; strong?: boolean }

/** Hover card for charts; `pos` is the hovered point's x as a fraction of the chart width. */
export function ChartTip({ pos, title, rows }: { pos: number; title: ReactNode; rows: TipRow[] }) {
  return (
    <div className="pointer-events-none absolute top-1 z-10 w-max max-w-72 rounded-lg border border-line bg-surface/95 px-3 py-2 text-xs shadow-lg backdrop-blur"
      style={pos > 0.55 ? { right: `calc(${(1 - pos) * 100}% + 10px)`, maxWidth: `calc(${pos * 100}% - 10px)` } : { left: `calc(${pos * 100}% + 10px)`, maxWidth: `calc(${(1 - pos) * 100}% - 10px)` }}>
      <p className="mb-1 font-semibold">{title}</p>
      {rows.map((r) => (
        <p key={r.label} className={`flex items-center justify-between gap-4 ${r.strong ? 'mt-1 border-t border-line pt-1 font-semibold' : ''}`}>
          <span className="flex items-center gap-1.5 text-ink-soft">{r.color && (r.dashed !== undefined
            ? <span className="inline-block w-3 border-t-2" style={{ borderColor: r.color, borderStyle: r.dashed ? 'dashed' : 'solid' }} />
            : <span className="inline-block h-2 w-2 rounded-sm" style={{ background: r.color }} />)}{r.label}</span>
          <span className="num">{r.value}</span>
        </p>
      ))}
    </div>
  );
}

/** Index of the column under the pointer for charts laid out on a W-wide viewBox. */
function pointerX(ev: PointerEvent<SVGSVGElement>, W: number) {
  const rect = ev.currentTarget.getBoundingClientRect();
  return ((ev.clientX - rect.left) / rect.width) * W;
}

/** `xTicks` labels chosen columns (e.g. month starts on a daily axis) instead of every nth label. */
export function LineChart({ labels, series, band, height = 240, zero = true, format = (v: number) => money(v, { compact: true }), xTicks }: {
  labels: (string | number)[]; series: Series[]; band?: { low: (number | null)[]; high: (number | null)[]; color?: string; label?: string }; height?: number; zero?: boolean; format?: (v: number) => string;
  xTicks?: { i: number; label: string }[];
}) {
  const id = useId();
  const [hover, setHover] = useState<number | null>(null);
  const W = 720;
  const H = height;
  const P = { l: 64, r: 12, t: 12, b: 28 };
  const all = [...series.flatMap((s) => s.values), ...(band ? [...band.low, ...band.high] : [])].filter((v): v is number => v !== null && Number.isFinite(v));
  const lo = Math.min(...all), hi = Math.max(...all);
  const min = zero ? Math.min(0, lo) : lo - (hi - lo) * 0.08;
  const max = zero ? Math.max(1, hi) : hi + (hi - lo) * 0.05;
  const x = scale(0, Math.max(1, labels.length - 1), P.l, W - P.r);
  const y = scale(min, max, H - P.b, P.t);
  const path = (vals: (number | null)[]) => vals.map((v, i) => (v === null ? '' : `${i === 0 || vals[i - 1] === null ? 'M' : 'L'}${x(i).toFixed(1)},${y(v).toFixed(1)}`)).join(' ');
  const every = Math.max(1, Math.ceil(labels.length / 8));
  const step = (W - P.l - P.r) / Math.max(1, labels.length - 1);
  return (
    <div className="relative">
    <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full" role="img" aria-labelledby={`${id}-t`}
      onPointerMove={(ev) => setHover(Math.min(labels.length - 1, Math.max(0, Math.round((pointerX(ev, W) - P.l) / step))))} onPointerLeave={() => setHover(null)}>
      <title id={`${id}-t`}>{series.map((s) => s.label).join(', ')}</title>
      {ticks(min, max).map((t) => (
        <g key={t}>
          <line x1={P.l} x2={W - P.r} y1={y(t)} y2={y(t)} stroke="#e3e0d8" strokeWidth={t === 0 ? 1.5 : 1} />
          <text x={P.l - 8} y={y(t) + 4} textAnchor="end" fontSize="11" fill="#6b716c">{format(t)}</text>
        </g>
      ))}
      {xTicks ? xTicks.map((t) => <text key={t.i} x={x(t.i)} y={H - 8} textAnchor={t.i === 0 ? 'start' : 'middle'} fontSize="11" fill="#6b716c">{t.label}</text>)
        : labels.map((l, i) => (i % every === 0 || i === labels.length - 1 ? <text key={i} x={x(i)} y={H - 8} textAnchor="middle" fontSize="11" fill="#6b716c">{l}</text> : null))}
      {band && (
        <path
          d={(() => { const idx = band.high.map((_, i) => i).filter((i) => band.high[i] != null && band.low[i] != null); return idx.length < 2 ? '' : `${idx.map((i, k) => `${k === 0 ? 'M' : 'L'}${x(i)},${y(band.high[i]!)}`).join(' ')} ${[...idx].reverse().map((i) => `L${x(i)},${y(band.low[i]!)}`).join(' ')} Z`; })()}
          fill={band.color ?? '#a8823a'} opacity={0.15}
        />
      )}
      {series.map((s) => (
        <path key={s.label} d={path(s.values)} fill="none" stroke={s.color} strokeWidth={2} strokeDasharray={s.dashed ? '5 4' : undefined} strokeLinejoin="round" />
      ))}
      {hover != null && <g pointerEvents="none">
        <line x1={x(hover)} x2={x(hover)} y1={P.t} y2={H - P.b} stroke="#1f3a33" strokeOpacity={0.3} />
        {series.map((s) => s.values[hover] != null && <circle key={s.label} cx={x(hover)} cy={y(s.values[hover]!)} r={3.5} fill={s.color} stroke="#fff" strokeWidth={1.5} />)}
      </g>}
    </svg>
    {hover != null && <ChartTip pos={x(hover) / W} title={labels[hover]} rows={[
      ...series.filter((s) => s.values[hover] != null).map((s) => ({ label: s.label, value: format(s.values[hover]!), color: s.color, dashed: !!s.dashed })),
      ...(band && band.low[hover] != null && band.high[hover] != null ? [{ label: band.label ?? 'Range', value: `${format(band.low[hover]!)} – ${format(band.high[hover]!)}`, color: band.color ?? '#a8823a' }] : []),
    ]} />}
    </div>
  );
}

export function BarChart({ items, format = (v: number) => money(v, { compact: true }), height = 220 }: { items: { label: string; value: number; color?: string }[]; format?: (v: number) => string; height?: number }) {
  const W = 720;
  const H = height;
  const P = { l: 64, r: 8, t: 10, b: 40 };
  const vals = items.map((i) => i.value);
  const min = Math.min(0, ...vals);
  const max = Math.max(0, ...vals, 1);
  const y = scale(min, max, H - P.b, P.t);
  const bw = (W - P.l - P.r) / Math.max(1, items.length);
  const [hover, setHover] = useState<number | null>(null);
  const hi = hover != null ? items[hover] : null;
  return (
    <div className="relative">
    <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full" role="img"
      onPointerMove={(ev) => setHover(Math.min(items.length - 1, Math.max(0, Math.floor((pointerX(ev, W) - P.l) / bw))))} onPointerLeave={() => setHover(null)}>
      {ticks(min, max).map((t) => (
        <g key={t}>
          <line x1={P.l} x2={W - P.r} y1={y(t)} y2={y(t)} stroke="#e3e0d8" />
          <text x={P.l - 8} y={y(t) + 4} textAnchor="end" fontSize="11" fill="#6b716c">{format(t)}</text>
        </g>
      ))}
      {items.map((it, i) => {
        const top = y(Math.max(0, it.value));
        const bottom = y(Math.min(0, it.value));
        return (
          <g key={it.label}>
            {hover === i && <rect x={P.l + i * bw} y={P.t} width={bw} height={H - P.b - P.t} fill="#00000008" />}
            <rect x={P.l + i * bw + bw * 0.15} y={top} width={bw * 0.7} height={Math.max(1, bottom - top)} rx={3} fill={it.color ?? (it.value < 0 ? '#9b3b2e' : '#1f3a33')} />
            <text x={P.l + i * bw + bw / 2} y={H - 22} textAnchor="middle" fontSize="10" fill="#6b716c">{it.label.length > 14 ? `${it.label.slice(0, 13)}…` : it.label}</text>
          </g>
        );
      })}
    </svg>
    {hi && <ChartTip pos={(P.l + (hover! + 0.5) * bw) / W} title={hi.label} rows={[{ label: 'Value', value: format(hi.value), color: hi.color ?? (hi.value < 0 ? '#9b3b2e' : '#1f3a33') }]} />}
    </div>
  );
}

export function StackedBarChart({ labels, series, lines = [], format = (v: number) => money(v, { compact: true }), height = 240 }: { labels: (string | number)[]; series: Series[]; lines?: Series[]; format?: (v: number) => string; height?: number }) {
  const W = 720;
  const H = height;
  const P = { l: 64, r: 8, t: 10, b: 28 };
  const totals = labels.map((_, i) => series.reduce((s, x) => s + Math.max(0, x.values[i] ?? 0), 0));
  const max = Math.max(1, ...totals, ...lines.flatMap((l) => l.values.filter((v): v is number => v != null && Number.isFinite(v))));
  const y = scale(0, max, H - P.b, P.t);
  const bw = (W - P.l - P.r) / Math.max(1, labels.length);
  const every = Math.max(1, Math.ceil(labels.length / 12));
  const [hover, setHover] = useState<number | null>(null);
  return (
    <div className="relative">
    <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full" role="img"
      onPointerMove={(ev) => setHover(Math.min(labels.length - 1, Math.max(0, Math.floor((pointerX(ev, W) - P.l) / bw))))} onPointerLeave={() => setHover(null)}>
      {hover != null && <rect x={P.l + hover * bw} y={P.t} width={bw} height={H - P.b - P.t} fill="#00000010" />}
      {ticks(0, max).map((t) => (
        <g key={t}>
          <line x1={P.l} x2={W - P.r} y1={y(t)} y2={y(t)} stroke="#e3e0d8" />
          <text x={P.l - 8} y={y(t) + 4} textAnchor="end" fontSize="11" fill="#6b716c">{format(t)}</text>
        </g>
      ))}
      {labels.map((l, i) => {
        let base = 0;
        return (
          <g key={i}>
            {series.map((s) => {
              const v = Math.max(0, s.values[i] ?? 0);
              const top = y(base + v);
              const h = y(base) - top;
              base += v;
              return v > 0 ? <rect key={s.label} x={P.l + i * bw + bw * 0.12} y={top} width={bw * 0.76} height={Math.max(0.5, h)} fill={s.color} opacity={s.dashed ? 0.55 : 1} /> : null;
            })}
            {(i % every === 0 || i === labels.length - 1) && <text x={P.l + i * bw + bw / 2} y={H - 8} textAnchor="middle" fontSize="10" fill="#6b716c">{l}</text>}
          </g>
        );
      })}
      {lines.map((s) => (
        <path key={s.label} d={s.values.map((v, i) => (v == null ? '' : `${i === 0 || s.values[i - 1] == null ? 'M' : 'L'}${(P.l + i * bw + bw / 2).toFixed(1)},${y(Math.max(0, v)).toFixed(1)}`)).join(' ')}
          fill="none" stroke={s.color} strokeWidth={2.25} strokeDasharray={s.dashed ? '5 4' : undefined} strokeLinejoin="round" />
      ))}
    </svg>
    {hover != null && <ChartTip pos={(P.l + (hover + 0.5) * bw) / W} title={labels[hover]} rows={[
      ...series.filter((s) => Math.abs(s.values[hover] ?? 0) >= 0.5).reverse().map((s) => ({ label: s.label, value: format(s.values[hover]!), color: s.color })),
      ...(series.length > 1 ? [{ label: 'Total', value: format(totals[hover]!), strong: true }] : []),
      ...lines.filter((l) => l.values[hover] != null).map((l) => ({ label: l.label, value: format(l.values[hover]!), color: l.color, dashed: !!l.dashed })),
    ]} />}
    </div>
  );
}

/** Inline trend line for table rows; decorative (the row carries the numbers). */
export function Sparkline({ values, width = 120, height = 32, positive }: { values: (number | null)[]; width?: number; height?: number; positive?: boolean }) {
  const pts = values.map((v, i) => [i, v] as const).filter((p): p is readonly [number, number] => p[1] !== null && Number.isFinite(p[1]));
  if (pts.length < 2) return <span className="text-xs text-muted">—</span>;
  const ys = pts.map((p) => p[1]);
  const min = Math.min(...ys);
  const max = Math.max(...ys);
  const x = scale(0, Math.max(1, values.length - 1), 2, width - 2);
  const y = scale(min, max === min ? min + 1 : max, height - 3, 3);
  const up = positive ?? (ys[ys.length - 1]! >= ys[0]!);
  const d = pts.map(([i, v], k) => `${k === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join(' ');
  const c = up ? '#2f7a4f' : '#9b3b2e';
  return (
    <svg viewBox={`0 0 ${width} ${height}`} width={width} height={height} aria-hidden="true" className="inline-block h-auto max-w-full">
      <path d={`${d} L${x(pts[pts.length - 1]![0]).toFixed(1)},${height} L${x(pts[0]![0]).toFixed(1)},${height} Z`} fill={c} opacity={0.08} />
      <path d={d} fill="none" stroke={c} strokeWidth={1.5} strokeLinejoin="round" />
    </svg>
  );
}

export function Donut({ items, size = 180, mode = 'pct', legend = true, format = (v: number) => money(v, { compact: true }) }: { items: { label: string; value: number }[]; size?: number; mode?: 'pct' | 'amount'; legend?: boolean; format?: (v: number) => string }) {
  const total = items.reduce((a, b) => a + Math.max(0, b.value), 0) || 1;
  const r = size / 2 - 14;
  const c = 2 * Math.PI * r;
  let offset = 0;
  const [hover, setHover] = useState<number | null>(null);
  const hi = hover != null ? items[hover] : null;
  return (
    // Stacks unless its own container is wide enough for the ring and a legend side by side (narrow cards on wide screens).
    <div className="@container w-full">
    <div className="flex flex-col items-center gap-4 @md:flex-row">
      <div className="relative shrink-0" onPointerLeave={() => setHover(null)}>
      <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} role="img" aria-label="Allocation" className="h-auto max-w-full">
        <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke="#efece4" strokeWidth={22} />
        {items.map((it, i) => {
          const frac = Math.max(0, it.value) / total;
          const el = (
            <circle key={it.label} cx={size / 2} cy={size / 2} r={r} fill="none" stroke={color(i)} strokeWidth={hover === i ? 28 : 22} onPointerEnter={() => setHover(i)}
              strokeDasharray={`${frac * c} ${c}`} strokeDashoffset={-offset * c} transform={`rotate(-90 ${size / 2} ${size / 2})`} />
          );
          offset += frac;
          return el;
        })}
        {mode === 'amount' && <text x={size / 2} y={size / 2 + 5} textAnchor="middle" fontSize="15" fontWeight="600" fill="#1f3a33">{format(total)}</text>}
      </svg>
      {hi && <ChartTip pos={0.5} title={hi.label} rows={[{ label: 'Value', value: format(hi.value), color: color(hover!) }, { label: 'Share', value: `${((Math.max(0, hi.value) / total) * 100).toFixed(1)}%` }]} />}
      </div>
      {legend && <ul className="w-full min-w-0 space-y-1.5 text-sm @md:w-auto @md:flex-1">
        {items.map((it, i) => (
          <li key={it.label} className="flex items-center gap-2">
            <span className="inline-block h-3 w-3 shrink-0 rounded-sm" style={{ background: color(i) }} aria-hidden="true" />
            <span className="min-w-0 truncate text-ink-soft" title={it.label}>{it.label}</span>
            <span className="num ml-auto shrink-0 pl-4 text-muted">{mode === 'amount' ? format(it.value) : `${((Math.max(0, it.value) / total) * 100).toFixed(1)}%`}</span>
          </li>
        ))}
      </ul>}
    </div>
    </div>
  );
}

export function Waterfall({ steps }: { steps: { label: string; value: number; total?: boolean }[] }) {
  const items = useMemo(() => {
    let running = 0;
    return steps.map((s) => {
      const start = s.total ? 0 : running;
      const end = s.total ? s.value : running + s.value;
      running = end;
      return { ...s, start, end };
    });
  }, [steps]);
  const W = 720;
  const H = 240;
  const P = { l: 64, r: 8, t: 10, b: 48 };
  const all = items.flatMap((i) => [i.start, i.end]);
  const min = Math.min(0, ...all);
  const max = Math.max(1, ...all);
  const y = scale(min, max, H - P.b, P.t);
  const bw = (W - P.l - P.r) / Math.max(1, items.length);
  const [hover, setHover] = useState<number | null>(null);
  const hi = hover != null ? items[hover] : null;
  return (
    <div className="relative">
    <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full" role="img"
      onPointerMove={(ev) => setHover(Math.min(items.length - 1, Math.max(0, Math.floor((pointerX(ev, W) - P.l) / bw))))} onPointerLeave={() => setHover(null)}>
      {hover != null && <rect x={P.l + hover * bw} y={P.t} width={bw} height={H - P.b - P.t} fill="#00000008" />}
      {ticks(min, max).map((t) => (
        <g key={t}>
          <line x1={P.l} x2={W - P.r} y1={y(t)} y2={y(t)} stroke="#e3e0d8" />
          <text x={P.l - 8} y={y(t) + 4} textAnchor="end" fontSize="11" fill="#6b716c">{money(t, { compact: true })}</text>
        </g>
      ))}
      {items.map((it, i) => (
        <g key={it.label}>
          <rect x={P.l + i * bw + bw * 0.15} y={y(Math.max(it.start, it.end))} width={bw * 0.7} height={Math.max(1, Math.abs(y(it.start) - y(it.end)))} rx={2}
            fill={it.total ? '#1f3a33' : it.value >= 0 ? '#2f6b4f' : '#9b3b2e'} />
          <text x={P.l + i * bw + bw / 2} y={H - 28} textAnchor="middle" fontSize="10" fill="#6b716c">{it.label.length > 16 ? `${it.label.slice(0, 15)}…` : it.label}</text>
        </g>
      ))}
    </svg>
    {hi && <ChartTip pos={(P.l + (hover! + 0.5) * bw) / W} title={hi.label} rows={hi.total ? [{ label: 'Total', value: money(hi.end), strong: false, color: '#1f3a33' }]
      : [{ label: hi.value >= 0 ? 'Adds' : 'Subtracts', value: money(Math.abs(hi.value)), color: hi.value >= 0 ? '#2f6b4f' : '#9b3b2e' }, { label: 'Running total', value: money(hi.end) }]} />}
    </div>
  );
}

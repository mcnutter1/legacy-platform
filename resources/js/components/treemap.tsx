import { useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { ChartTip } from './charts';
import { money, pct } from '../lib/format';
import { signedPct } from './investments';

export interface TreeItem { id: string; label: string; name: string | null; value: number; change: number | null; href?: string; detail?: string }
export interface TreeGroup { key: string; label: string; items: TreeItem[] }
interface Rect { x: number; y: number; w: number; h: number }

/** Squarified treemap layout: rectangles with areas proportional to value and aspect ratios close to square. */
export function squarify<T>(items: T[], val: (t: T) => number, r: Rect): (Rect & { item: T })[] {
  const total = items.reduce((s, i) => s + Math.max(0, val(i)), 0);
  if (!total || r.w <= 0 || r.h <= 0) return [];
  const scale = (r.w * r.h) / total;
  const nodes = items.map((item) => ({ item, a: Math.max(0, val(item)) * scale })).filter((n) => n.a > 0).sort((a, b) => b.a - a.a);
  const out: (Rect & { item: T })[] = [];
  const worst = (row: typeof nodes, side: number) => {
    const s = row.reduce((t, n) => t + n.a, 0);
    const mx = Math.max(...row.map((n) => n.a)), mn = Math.min(...row.map((n) => n.a));
    return Math.max((side * side * mx) / (s * s), (s * s) / (side * side * mn));
  };
  const place = (row: typeof nodes, rect: Rect): Rect => {
    const s = row.reduce((t, n) => t + n.a, 0);
    if (rect.w >= rect.h) {
      const cw = s / rect.h;
      let y = rect.y;
      for (const n of row) { const h = n.a / cw; out.push({ x: rect.x, y, w: cw, h, item: n.item }); y += h; }
      return { x: rect.x + cw, y: rect.y, w: rect.w - cw, h: rect.h };
    }
    const rh = s / rect.w;
    let x = rect.x;
    for (const n of row) { const w = n.a / rh; out.push({ x, y: rect.y, w, h: rh, item: n.item }); x += w; }
    return { x: rect.x, y: rect.y + rh, w: rect.w, h: rect.h - rh };
  };
  let rect = { ...r };
  let row: typeof nodes = [];
  for (let i = 0; i < nodes.length;) {
    const side = Math.min(rect.w, rect.h);
    if (!row.length || worst([...row, nodes[i]!], side) <= worst(row, side)) { row.push(nodes[i]!); i++; }
    else { rect = place(row, rect); row = []; }
  }
  if (row.length) place(row, rect);
  return out;
}

/** Red through grey to green for a change, saturating at ±limit. */
export function heat(change: number | null, limit: number): string {
  if (change == null) return '#9aa39f';
  const t = Math.max(-1, Math.min(1, change / limit));
  const grey = [138, 146, 142], red = [178, 34, 52], green = [30, 122, 68];
  const to = t < 0 ? red : green, k = Math.abs(t) ** 0.8;
  const c = grey.map((g, i) => Math.round(g + (to[i]! - g) * k));
  return `rgb(${c.join(',')})`;
}

/** Holdings as a heat map: grouped boxes sized by value and coloured by change; click a box to open the security. */
export function Treemap({ groups, limit, height = 460, caption }: { groups: TreeGroup[]; limit: number; height?: number; caption: string }) {
  const box = useRef<HTMLDivElement>(null);
  const [w, setW] = useState(0);
  const [hover, setHover] = useState<{ item: TreeItem; group: string; x: number; y: number } | null>(null);
  const nav = useNavigate();
  useEffect(() => {
    const el = box.current;
    if (!el) return;
    const ro = new ResizeObserver(([e]) => setW(e!.contentRect.width));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  const H = w < 640 ? Math.max(360, Math.round(w * 1.25)) : height;
  const total = groups.reduce((s, g) => s + g.items.reduce((t, i) => t + Math.max(0, i.value), 0), 0);
  const layout = useMemo(() => {
    if (!w) return [];
    return squarify(groups, (g) => g.items.reduce((t, i) => t + Math.max(0, i.value), 0), { x: 0, y: 0, w, h: H }).map((g) => {
      const head = g.h > 46 && g.w > 60 ? 18 : 0;
      return { ...g, head, cells: squarify(g.item.items, (i) => i.value, { x: g.x + 1, y: g.y + head + 1, w: g.w - 2, h: g.h - head - 2 }) };
    });
  }, [groups, w, H]);
  return (
    <figure className="m-0">
      <div ref={box} className="relative w-full overflow-hidden rounded-lg bg-[#1c2321]" style={{ height: H }} role="img" aria-label={caption} onPointerLeave={() => setHover(null)}>
        {layout.map((g) => (
          <div key={g.item.key}>
            {g.head > 0 && <div className="absolute truncate px-1.5 text-[11px] font-semibold text-white/90" style={{ left: g.x, top: g.y + 2, width: g.w, height: g.head }}>{g.item.label} <span className="font-normal text-white/60">{pct(g.item.items.reduce((t, i) => t + i.value, 0) / (total || 1), 0)}</span></div>}
            {g.cells.map((c) => {
              const area = c.w * c.h;
              const big = c.w > 42 && c.h > 26;
              const fs = Math.max(10, Math.min(34, Math.sqrt(area) / 5));
              return (
                <button key={c.item.id} type="button" className="absolute flex flex-col items-center justify-center overflow-hidden border border-[#1c2321] text-center leading-tight text-white transition-[filter] hover:brightness-110 focus-visible:z-10"
                  style={{ left: c.x, top: c.y, width: c.w, height: c.h, background: heat(c.item.change, limit) }}
                  aria-label={`${c.item.label}: ${money(c.item.value)}, ${c.item.change == null ? 'no change data' : signedPct(c.item.change, 2)}`}
                  onPointerMove={(ev) => { const r = box.current!.getBoundingClientRect(); setHover({ item: c.item, group: g.item.label, x: ev.clientX - r.left, y: ev.clientY - r.top }); }}
                  onClick={() => c.item.href && nav(c.item.href)}>
                  {big && <>
                    <span className="font-bold" style={{ fontSize: fs }}>{c.item.label}</span>
                    {c.h > fs * 2 && <span style={{ fontSize: Math.max(9, fs * 0.55) }}>{c.item.change == null ? '' : signedPct(c.item.change, 2)}</span>}
                  </>}
                </button>
              );
            })}
          </div>
        ))}
        {hover && <ChartTip pos={hover.x / (w || 1)} title={<>{hover.item.label} <span className="font-normal text-muted">{hover.group}</span></>} rows={[
          ...(hover.item.name ? [{ label: hover.item.name, value: '' }] : []),
          { label: 'Value', value: money(hover.item.value) }, { label: 'Share of portfolio', value: pct(hover.item.value / (total || 1), 1) },
          { label: hover.item.detail ?? 'Change', value: hover.item.change == null ? '—' : signedPct(hover.item.change, 2), color: heat(hover.item.change, limit) },
        ]} />}
      </div>
      <figcaption className="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-muted">
        <span>{caption}</span>
        <span className="flex overflow-hidden rounded" aria-hidden>{[-1, -0.66, -0.33, 0, 0.33, 0.66, 1].map((t) => (
          <span key={t} className="px-1.5 py-0.5 text-[10px] text-white" style={{ background: heat(t * limit, limit) }}>{t > 0 ? '+' : t < 0 ? '−' : ''}{pct(Math.abs(t * limit), limit < 0.1 ? 1 : 0)}</span>
        ))}</span>
      </figcaption>
    </figure>
  );
}

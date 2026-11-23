import { useMemo, useRef, useState } from 'react';
import { EVENT_META, eventAnchor, type ForecastConfig, type ForecastEvent, type Result, type Seed } from '../lib/forecast';
import { money } from '../lib/format';

interface Props {
  seed: Seed; config: ForecastConfig; result: Result; compare?: { name: string; result: Result } | null;
  band?: { year: number; p10: number; p90: number }[] | null;
  onMove: (e: ForecastEvent, year: number, done: boolean) => void; onOpen: (e: ForecastEvent) => void; onAdd: (year: number) => void;
}

const W = 960, H = 340, P = { l: 72, r: 16, t: 44, b: 30 };

/** Net worth through the end of the plan with draggable life-event markers, goal annotations and a hover readout. */
export function ForecastChart({ seed, config, result, compare, band, onMove, onOpen, onAdd }: Props) {
  const svg = useRef<SVGSVGElement>(null);
  const [hover, setHover] = useState<number | null>(null);
  const [drag, setDrag] = useState<{ id: string; year: number; from: number } | null>(null);
  const dragged = useRef(false);
  const real = config.display === 'today';
  const val = (v: number, d: number) => (real ? v / d : v);
  const rows = result.rows;
  const years = rows.map((r) => r.year);
  const y0 = years[0] ?? seed.year, y1 = years[years.length - 1] ?? seed.year + 1;
  const series = rows.map((r) => val(r.net_worth, r.deflator));
  const inv = rows.map((r) => val(r.investable, r.deflator));
  const cmp = compare?.result.rows.map((r) => ({ year: r.year, v: val(r.net_worth, r.deflator) })) ?? [];
  const all = [...series, ...inv, ...cmp.map((x) => x.v), ...(band ?? []).flatMap((b) => [b.p10, b.p90]), 0];
  const min = Math.min(...all), max = Math.max(...all, 1);
  const x = (yr: number) => P.l + ((yr - y0) / Math.max(1, y1 - y0)) * (W - P.l - P.r);
  const y = (v: number) => P.t + (1 - (v - min) / (max - min || 1)) * (H - P.t - P.b);
  const yearAt = (clientX: number) => {
    const rect = svg.current!.getBoundingClientRect();
    const px = ((clientX - rect.left) / rect.width) * W;
    return Math.round(Math.min(y1, Math.max(y0, y0 + ((px - P.l) / (W - P.l - P.r)) * (y1 - y0))));
  };
  const line = (pts: { year: number; v: number }[]) => pts.map((p, i) => `${i ? 'L' : 'M'}${x(p.year).toFixed(1)},${y(p.v).toFixed(1)}`).join(' ');
  const ticks = useMemo(() => {
    const span = max - min || 1;
    const step = Math.pow(10, Math.floor(Math.log10(span / 4)));
    const s = step * (span / step / 4 >= 5 ? 5 : span / step / 4 >= 2 ? 2 : 1);
    const out: number[] = [];
    for (let v = Math.ceil(min / s) * s; v <= max; v += s) out.push(v);
    return out;
  }, [min, max]);
  const people = seed.people.filter((p) => config.participants.includes(p.id));
  const markers = config.events.filter((e) => !('owner' in e) || config.participants.includes((e as { owner: string }).owner));
  const lanes: Record<number, number> = {};
  const hr = hover != null ? rows.find((r) => r.year === hover) : null;
  return (
    <div className="relative">
      <svg ref={svg} viewBox={`0 0 ${W} ${H}`} className="h-auto w-full touch-none select-none" role="img" aria-label={`Projected net worth ${y0}-${y1}`}
        onPointerMove={(ev) => {
          const yr = yearAt(ev.clientX);
          if (drag) { setDrag({ ...drag, year: yr }); const e = config.events.find((x) => x.id === drag.id); if (e) onMove(e, yr, false); } else setHover(yr);
        }}
        onPointerUp={() => { if (drag) { dragged.current = drag.year !== drag.from; const e = config.events.find((x) => x.id === drag.id); if (e && dragged.current) onMove(e, drag.year, true); setDrag(null); } }}
        onPointerLeave={() => { if (!drag) setHover(null); }}
        onDoubleClick={(ev) => onAdd(yearAt(ev.clientX))}>
        {ticks.map((t) => (
          <g key={t}><line x1={P.l} x2={W - P.r} y1={y(t)} y2={y(t)} stroke={t === 0 ? '#9c9a94' : '#e3e0d8'} />
            <text x={P.l - 8} y={y(t) + 4} textAnchor="end" fontSize="11" fill="#6b716c">{money(t, { compact: true })}</text></g>
        ))}
        {years.filter((yr, i) => i === 0 || yr % 5 === 0 || i === years.length - 1).map((yr) => (
          <text key={yr} x={x(yr)} y={H - 10} textAnchor="middle" fontSize="11" fill="#6b716c">{yr}</text>
        ))}
        {seed.goals.map((g) => {
          const gy = Number(g.target_date.slice(0, 4));
          if (gy < y0 || gy > y1) return null;
          return <g key={g.id}><line x1={x(gy)} x2={x(gy)} y1={P.t} y2={H - P.b} stroke="#2f5a7a" strokeDasharray="2 3" opacity={0.6} />
            <text x={x(gy) + 3} y={H - P.b - 4} fontSize="10" fill="#2f5a7a">{g.title}</text></g>;
        })}
        {band && band.length > 1 && (
          <path d={`${band.map((b, i) => `${i ? 'L' : 'M'}${x(b.year)},${y(b.p90)}`).join(' ')} ${band.slice().reverse().map((b) => `L${x(b.year)},${y(b.p10)}`).join(' ')} Z`} fill="#a8823a" opacity={0.14} />
        )}
        {cmp.length > 0 && <path d={line(cmp)} fill="none" stroke="#2f5a7a" strokeWidth={2} strokeDasharray="6 4" />}
        <path d={line(rows.map((r, i) => ({ year: r.year, v: inv[i]! })))} fill="none" stroke="#5b6b3a" strokeWidth={1.5} strokeDasharray="3 3" />
        <path d={line(rows.map((r, i) => ({ year: r.year, v: series[i]! })))} fill="none" stroke="#1f3a33" strokeWidth={2.5} />
        {rows.filter((r) => r.shortfall > 1).map((r) => <circle key={r.year} cx={x(r.year)} cy={y(val(r.net_worth, r.deflator))} r={3} fill="#9b3b2e" />)}
        {hr && <g><line x1={x(hr.year)} x2={x(hr.year)} y1={P.t} y2={H - P.b} stroke="#1f3a33" opacity={0.25} /><circle cx={x(hr.year)} cy={y(val(hr.net_worth, hr.deflator))} r={4} fill="#1f3a33" /></g>}
        {markers.map((e) => {
          const yr = drag?.id === e.id ? drag.year : eventAnchor(seed, e);
          if (yr < y0 || yr > y1) return null;
          const lane = (lanes[yr] = (lanes[yr] ?? -1) + 1);
          const m = EVENT_META[e.type];
          const owner = 'owner' in e ? people.find((p) => p.id === (e as { owner: string }).owner)?.name.split(' ')[0] : '';
          return (
            <g key={e.id} transform={`translate(${x(yr)},${14 + lane * 0})`} style={{ cursor: 'grab' }} tabIndex={0} role="button"
              aria-label={`${e.name || m.label}${owner ? ` (${owner})` : ''} in ${yr}. Drag to move, Enter to edit, arrow keys to shift a year.`}
              onPointerDown={(ev) => { ev.stopPropagation(); dragged.current = false; (ev.target as Element).setPointerCapture?.(ev.pointerId); setDrag({ id: e.id, year: yr, from: yr }); }}
              onClick={(ev) => { ev.stopPropagation(); if (dragged.current) { dragged.current = false; return; } onOpen(e); }}
              onKeyDown={(ev) => {
                if (ev.key === 'Enter') onOpen(e);
                if (ev.key === 'ArrowLeft' || ev.key === 'ArrowRight') { ev.preventDefault(); onMove(e, yr + (ev.key === 'ArrowRight' ? 1 : -1), true); }
              }}>
              <line y1={8 + lane * 14} y2={H - P.b - 14} stroke={e.color ?? m.color} strokeWidth={1} opacity={0.35} />
              <circle cy={lane * 14} r={9} fill={e.color ?? m.color} />
              <text y={lane * 14 + 4} textAnchor="middle" fontSize="10" fill="#fff">{m.icon}</text>
              <title>{`${e.name || m.label}${owner ? ` · ${owner}` : ''} · ${yr}`}</title>
            </g>
          );
        })}
      </svg>
      {hr && !drag && (
        <div className="pointer-events-none absolute top-2 rounded-lg border border-line bg-surface px-3 py-2 text-xs shadow-md" style={{ left: `min(calc(${(x(hr.year) / W) * 100}% + 12px), calc(100% - 15rem))` }}>
          <p className="font-semibold">{hr.year} · {people.map((p) => `${p.name.split(' ')[0]} ${hr.ages[p.id] ?? '—'}`).join(' · ')}</p>
          <p>Net worth <strong>{money(val(hr.net_worth, hr.deflator))}</strong> · investable {money(val(hr.investable, hr.deflator))}</p>
          <p>Income {money(val(hr.income_total, hr.deflator))} · spending {money(val(hr.expense_total + hr.debt_payments, hr.deflator))}</p>
          <p className={hr.net < 0 ? 'text-negative' : 'text-positive'}>{hr.net < 0 ? `Drawn from savings ${money(val(hr.withdrawals, hr.deflator))}` : `Saved ${money(val(hr.to_savings, hr.deflator))}`}</p>
          {hr.events.length > 0 && <p className="text-muted">{hr.events.join(' · ')}</p>}
        </div>
      )}
      <ul className="mt-1 flex flex-wrap gap-4 text-xs text-ink-soft">
        <li><span className="mr-1 inline-block h-0.5 w-4 bg-pine align-middle" />Net worth</li>
        <li><span className="mr-1 inline-block w-4 border-t border-dashed border-[#5b6b3a] align-middle" />Investable</li>
        {compare && <li><span className="mr-1 inline-block w-4 border-t-2 border-dashed border-[#2f5a7a] align-middle" />{compare.name}</li>}
        {band && <li><span className="mr-1 inline-block h-2.5 w-4 rounded-sm bg-[#a8823a33] align-middle" />9 in 10 simulated futures</li>}
        <li className="text-muted">Drag a marker to change its timing · double-click the chart to add an event</li>
      </ul>
    </div>
  );
}

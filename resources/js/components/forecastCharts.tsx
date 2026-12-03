import { useId, useMemo, useRef, useState } from 'react';
import { CLASS_LABEL, EVENT_META, describeEvent, eventAnchor, movable, type Cls, type ForecastConfig, type ForecastEvent, type LineKind, type Result, type Row, type Seed } from '../lib/forecast';
import { money } from '../lib/format';

const INK = '#1f3a33', GRID = '#ebe8e1', AXIS = '#6b716c', NEG = '#9b3b2e';
const STACK: (Cls | 'extra' | 'insurance')[] = ['checking', 'cash', 'extra', 'taxable', 'tax_deferred', 'roth', 'hsa', 'education', 'insurance', 'real_estate', 'vehicle', 'personal'];
const STACK_COLOR: Record<string, string> = {
  checking: '#c9d6cf', cash: '#9fbcae', extra: '#7aa58f', taxable: '#4f8a6f', tax_deferred: '#2f6b55', roth: '#1f4f40', hsa: '#5f8a9f', education: '#8a9fbf',
  insurance: '#7f6f9f', real_estate: '#c7a46a', vehicle: '#b9b2a2', personal: '#a88f7a', debt: '#d9a49a',
};

function niceTicks(min: number, max: number, n = 5): number[] {
  const span = max - min || 1;
  const raw = span / n;
  const step = Math.pow(10, Math.floor(Math.log10(raw)));
  const err = raw / step;
  const s = step * (err >= 7.5 ? 10 : err >= 3.5 ? 5 : err >= 1.5 ? 2 : 1);
  const out: number[] = [];
  for (let v = Math.ceil(min / s) * s; v <= max + 1e-9; v += s) out.push(Math.abs(v) < 1e-9 ? 0 : v);
  return out;
}

/** Monotone cubic (Fritsch-Carlson) path: smooth without overshooting between yearly points. */
function smooth(pts: [number, number][]): string {
  const n = pts.length;
  if (n < 3) return pts.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)},${y.toFixed(1)}`).join('');
  const dx: number[] = [], m: number[] = [], t: number[] = new Array(n).fill(0);
  for (let i = 0; i < n - 1; i++) { dx[i] = pts[i + 1]![0] - pts[i]![0]; m[i] = (pts[i + 1]![1] - pts[i]![1]) / (dx[i] || 1); }
  t[0] = m[0]!; t[n - 1] = m[n - 2]!;
  for (let i = 1; i < n - 1; i++) t[i] = m[i - 1]! * m[i]! <= 0 ? 0 : (3 * (dx[i - 1]! + dx[i]!)) / ((2 * dx[i]! + dx[i - 1]!) / m[i - 1]! + (dx[i]! + 2 * dx[i - 1]!) / m[i]!);
  let d = `M${pts[0]![0].toFixed(1)},${pts[0]![1].toFixed(1)}`;
  for (let i = 0; i < n - 1; i++) {
    const [x0, y0] = pts[i]!, [x1, y1] = pts[i + 1]!, h = dx[i]! / 3;
    d += `C${(x0 + h).toFixed(1)},${(y0 + t[i]! * h).toFixed(1)} ${(x1 - h).toFixed(1)},${(y1 - t[i + 1]! * h).toFixed(1)} ${x1.toFixed(1)},${y1.toFixed(1)}`;
  }
  return d;
}

interface Props {
  seed: Seed; config: ForecastConfig; result: Result; compare?: { name: string; result: Result } | null;
  band?: { year: number; p10: number; p90: number }[] | null; mode: 'net_worth' | 'by_type';
  onMove: (e: ForecastEvent, year: number, done: boolean) => void; onOpen: (e: ForecastEvent) => void; onAdd: (year: number) => void;
}

const W = 1000, H = 400, P = { l: 64, r: 20, t: 58, b: 52 };

/** Net worth through the end of the plan: smooth area or stacked by account type, draggable life events, goals, debt payoffs and retirement shading. */
export function ForecastChart({ seed, config, result, compare, band, mode, onMove, onOpen, onAdd }: Props) {
  const gid = useId().replace(/:/g, '');
  const svg = useRef<SVGSVGElement>(null);
  const [hover, setHover] = useState<number | null>(null);
  const [drag, setDrag] = useState<{ id: string; year: number; from: number } | null>(null);
  const [hoverEv, setHoverEv] = useState<string | null>(null);
  const dragged = useRef(false);
  const real = config.display === 'today';
  const val = (v: number, r: Row) => (real ? v / r.deflator : v);
  const rows = result.rows;
  const y0 = rows[0]?.year ?? seed.year, y1 = rows[rows.length - 1]?.year ?? seed.year + 1;
  const nw = rows.map((r) => val(r.net_worth, r));
  const inv = rows.map((r) => val(r.investable, r));
  const stacks = useMemo(() => {
    if (mode !== 'by_type') return null;
    const keys = STACK.filter((k) => rows.some((r) => (r.by_class[k] ?? 0) > 0.5));
    return { keys, tops: rows.map((r) => { let acc = 0; return keys.map((k) => (acc += Math.max(0, val(r.by_class[k] ?? 0, r)))); }), debt: rows.map((r) => val(r.by_class.debt ?? 0, r)) };
  }, [mode, rows, real]); // eslint-disable-line react-hooks/exhaustive-deps
  const cmp = compare?.result.rows.map((r) => ({ year: r.year, v: val(r.net_worth, r) })) ?? [];
  const all = [...nw, ...inv, ...cmp.map((c) => c.v), ...(band ?? []).flatMap((b) => [b.p10, b.p90]), ...(stacks ? stacks.tops.map((t) => t[t.length - 1] ?? 0) : []), ...(stacks?.debt ?? []), 0];
  const ticks = niceTicks(Math.min(...all), Math.max(...all, 1));
  const min = Math.min(ticks[0]!, ...all), max = Math.max(ticks[ticks.length - 1]!, ...all);
  const x = (yr: number) => P.l + ((yr - y0) / Math.max(1, y1 - y0)) * (W - P.l - P.r);
  const y = (v: number) => P.t + (1 - (v - min) / (max - min || 1)) * (H - P.t - P.b);
  const zero = y(0);
  const yearAt = (clientX: number) => {
    const rect = svg.current!.getBoundingClientRect();
    const px = ((clientX - rect.left) / rect.width) * W;
    return Math.round(Math.min(y1, Math.max(y0, y0 + ((px - P.l) / (W - P.l - P.r)) * (y1 - y0))));
  };
  const people = seed.people.filter((p) => config.participants.includes(p.id));
  const retireYears = config.events.filter((e) => e.type === 'retire' && config.participants.includes(e.owner)).map((e) => eventAnchor(seed, e, config.events));
  const retireFrom = retireYears.length ? Math.min(...retireYears) : null;
  const nwPath = smooth(rows.map((r, i) => [x(r.year), y(nw[i]!)]));
  const area = rows.length ? `${nwPath}L${x(y1).toFixed(1)},${zero.toFixed(1)}L${x(y0).toFixed(1)},${zero.toFixed(1)}Z` : '';
  const hr = hover != null ? rows.find((r) => r.year === hover) : null;
  const payoffs = rows.flatMap((r) => r.events.filter((l) => l.endsWith(' paid off')).map((l) => ({ year: r.year, label: l })));
  const markers = config.events.filter((e) => !('owner' in e) || !e.owner || config.participants.includes(e.owner as string) || e.type === 'equity_vesting' || e.type === 'equity_exit');
  // Stack markers that would overlap into lanes.
  const placed: { e: ForecastEvent; yr: number; lane: number }[] = [];
  for (const e of [...markers].sort((a, b) => eventAnchor(seed, a, config.events) - eventAnchor(seed, b, config.events))) {
    const yr = drag?.id === e.id ? drag.year : eventAnchor(seed, e, config.events);
    if (yr < y0 || yr > y1) continue;
    let lane = 0;
    while (placed.some((p) => p.lane === lane && Math.abs(x(p.yr) - x(yr)) < 22)) lane++;
    placed.push({ e, yr, lane: Math.min(lane, 2) });
  }
  const ageLabel = (yr: number) => people.map((p) => (p.birth_date ? yr - Number(p.birth_date.slice(0, 4)) : '—')).join(' / ');
  const xTicks = rows.map((r) => r.year).filter((yr, i) => i === 0 || yr % 5 === 0 || i === rows.length - 1).filter((yr, i, arr) => i === 0 || i === arr.length - 1 || (yr - arr[i - 1]! >= 3 && arr[arr.length - 1]! - yr >= 3));
  return (
    <div className="relative">
      <svg ref={svg} viewBox={`0 0 ${W} ${H}`} className="h-auto w-full touch-none select-none" role="img" aria-label={`Projected net worth ${y0}-${y1}; ${money(nw[0] ?? 0, { compact: true })} now, ${money(nw[nw.length - 1] ?? 0, { compact: true })} at the end`}
        onPointerMove={(ev) => {
          const yr = yearAt(ev.clientX);
          if (drag) { setDrag({ ...drag, year: yr }); const e = config.events.find((z) => z.id === drag.id); if (e) onMove(e, yr, false); } else setHover(yr);
        }}
        onPointerUp={() => { if (drag) { dragged.current = drag.year !== drag.from; const e = config.events.find((z) => z.id === drag.id); if (e && dragged.current) onMove(e, drag.year, true); setDrag(null); } }}
        onPointerLeave={() => { if (!drag) { setHover(null); setHoverEv(null); } }}
        onDoubleClick={(ev) => onAdd(yearAt(ev.clientX))}>
        <defs>
          <linearGradient id={`${gid}-up`} x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stopColor={INK} stopOpacity={0.28} /><stop offset="100%" stopColor={INK} stopOpacity={0.02} /></linearGradient>
          <clipPath id={`${gid}-pos`}><rect x={0} y={0} width={W} height={Math.max(0, zero)} /></clipPath>
          <clipPath id={`${gid}-neg`}><rect x={0} y={zero} width={W} height={Math.max(0, H - zero)} /></clipPath>
          <pattern id={`${gid}-ret`} width="8" height="8" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><line y2="8" stroke="#a8823a" strokeOpacity="0.08" strokeWidth="4" /></pattern>
        </defs>
        {retireFrom != null && retireFrom <= y1 && (
          <g><rect x={x(Math.max(y0, retireFrom))} y={P.t - 8} width={x(y1) - x(Math.max(y0, retireFrom))} height={H - P.b - P.t + 8} fill={`url(#${gid}-ret)`} />
            <text x={x(Math.max(y0, retireFrom)) + 6} y={H - P.b - 6} fontSize="11" fill="#8a6a2a">Retired</text></g>
        )}
        {ticks.map((t) => (
          <g key={t}><line x1={P.l} x2={W - P.r} y1={y(t)} y2={y(t)} stroke={t === 0 ? '#b8b4aa' : GRID} strokeDasharray={t === 0 ? undefined : '2 4'} />
            <text x={P.l - 10} y={y(t) + 4} textAnchor="end" fontSize="11" fill={AXIS}>{money(t, { compact: true })}</text></g>
        ))}
        {xTicks.map((yr, i) => {
          const anchor = i === 0 ? 'start' : i === xTicks.length - 1 ? 'end' : 'middle';
          return (
            <g key={yr}><text x={x(yr)} y={H - P.b + 18} textAnchor={anchor} fontSize="11" fill={AXIS}>{yr}</text>
              {people.length > 0 && <text x={x(yr)} y={H - P.b + 33} textAnchor={anchor} fontSize="10" fill="#9a9f9a">{ageLabel(yr)}</text>}</g>
          );
        })}
        {people.length > 0 && <text x={P.l - 10} y={H - P.b + 33} textAnchor="end" fontSize="10" fill="#9a9f9a">Age{people.length > 1 ? 's' : ''}</text>}
        {seed.goals.map((g) => {
          const gy = Number(g.target_date.slice(0, 4));
          if (gy < y0 || gy > y1) return null;
          return <g key={g.id}><line x1={x(gy)} x2={x(gy)} y1={P.t} y2={H - P.b} stroke="#2f5a7a" strokeDasharray="2 3" opacity={0.5} />
            <text x={x(gy) + 4} y={P.t + 10} fontSize="10" fill="#2f5a7a">◎ {g.title}</text></g>;
        })}
        {band && band.length > 1 && (
          <path d={`${band.map((b, i) => `${i ? 'L' : 'M'}${x(b.year)},${y(b.p90)}`).join(' ')} ${band.slice().reverse().map((b) => `L${x(b.year)},${y(b.p10)}`).join(' ')} Z`} fill="#a8823a" opacity={0.13} />
        )}
        {stacks ? (
          <g>
            {stacks.keys.map((k, ki) => {
              const top = rows.map((r, i) => [x(r.year), y(stacks.tops[i]![ki]!)] as [number, number]);
              const bottom = rows.map((r, i) => [x(r.year), y(ki ? stacks.tops[i]![ki - 1]! : 0)] as [number, number]).reverse();
              return <path key={k} d={`${top.map(([a, b], i) => `${i ? 'L' : 'M'}${a.toFixed(1)},${b.toFixed(1)}`).join('')}${bottom.map(([a, b]) => `L${a.toFixed(1)},${b.toFixed(1)}`).join('')}Z`} fill={STACK_COLOR[k]} opacity={0.92} />;
            })}
            {stacks.debt.some((d) => d < -0.5) && <path d={`${rows.map((r, i) => `${i ? 'L' : 'M'}${x(r.year).toFixed(1)},${y(stacks.debt[i]!).toFixed(1)}`).join('')}L${x(y1)},${zero}L${x(y0)},${zero}Z`} fill={STACK_COLOR.debt} opacity={0.85} />}
            <path d={nwPath} fill="none" stroke={INK} strokeWidth={2} />
          </g>
        ) : (
          <g>
            <path d={area} fill={`url(#${gid}-up)`} clipPath={`url(#${gid}-pos)`} />
            <path d={area} fill={NEG} opacity={0.15} clipPath={`url(#${gid}-neg)`} />
            <path d={smooth(rows.map((r, i) => [x(r.year), y(inv[i]!)]))} fill="none" stroke="#5b6b3a" strokeWidth={1.5} strokeDasharray="4 4" />
            <path d={nwPath} fill="none" stroke={INK} strokeWidth={2.75} strokeLinejoin="round" clipPath={`url(#${gid}-pos)`} />
            <path d={nwPath} fill="none" stroke={NEG} strokeWidth={2.75} strokeLinejoin="round" clipPath={`url(#${gid}-neg)`} />
          </g>
        )}
        {cmp.length > 0 && <path d={smooth(cmp.map((c) => [x(c.year), y(c.v)]))} fill="none" stroke="#2f5a7a" strokeWidth={2} strokeDasharray="7 5" />}
        {rows.filter((r) => r.shortfall > 1).map((r) => <circle key={r.year} cx={x(r.year)} cy={y(val(r.net_worth, r))} r={3.5} fill={NEG} stroke="#fff" strokeWidth={1} />)}
        {payoffs.map((p, i) => (
          <g key={`${p.year}-${i}`} transform={`translate(${x(p.year)},${H - P.b})`}><path d="M0,0 L0,-12 L8,-9 L0,-6" fill="none" stroke="#2f6b4a" strokeWidth={1.5} /><title>{`${p.label} (${p.year})`}</title></g>
        ))}
        {hr && !drag && (
          <g>
            <line x1={x(hr.year)} x2={x(hr.year)} y1={P.t - 8} y2={H - P.b} stroke={INK} strokeOpacity={0.3} />
            <circle cx={x(hr.year)} cy={y(val(hr.investable, hr))} r={3.5} fill="#5b6b3a" />
            <g style={{ cursor: 'pointer' }} onClick={(ev) => { ev.stopPropagation(); onAdd(hr.year); }} role="button" aria-label={`Add an event in ${hr.year}`}>
              <circle cx={x(hr.year)} cy={y(val(hr.net_worth, hr))} r={9} fill="#fff" stroke={INK} strokeWidth={2} />
              <text x={x(hr.year)} y={y(val(hr.net_worth, hr)) + 4} textAnchor="middle" fontSize="13" fontWeight="600" fill={INK}>+</text>
            </g>
          </g>
        )}
        {placed.map(({ e, yr, lane }) => {
          const m = EVENT_META[e.type];
          const color = e.color ?? m.color;
          const row = rows.find((r) => r.year === yr);
          const cy = 16 + lane * 22;
          const owner = 'owner' in e && e.owner ? people.find((p) => p.id === e.owner)?.name.split(' ')[0] : '';
          const canMove = movable(e);
          return (
            <g key={e.id} style={{ cursor: canMove ? 'grab' : 'pointer' }} tabIndex={0} role="button"
              aria-label={`${e.name || m.label}${owner ? ` (${owner})` : ''} in ${yr}. ${canMove ? 'Drag or use arrow keys to move; ' : ''}Enter to edit.`}
              onPointerDown={(ev) => { if (!canMove) return; ev.stopPropagation(); dragged.current = false; (ev.target as Element).setPointerCapture?.(ev.pointerId); setDrag({ id: e.id, year: yr, from: yr }); }}
              onPointerEnter={() => setHoverEv(e.id)} onPointerLeave={() => setHoverEv(null)}
              onClick={(ev) => { ev.stopPropagation(); if (dragged.current) { dragged.current = false; return; } onOpen(e); }}
              onKeyDown={(ev) => {
                if (ev.key === 'Enter') onOpen(e);
                if (canMove && (ev.key === 'ArrowLeft' || ev.key === 'ArrowRight')) { ev.preventDefault(); onMove(e, yr + (ev.key === 'ArrowRight' ? 1 : -1), true); }
              }}>
              {row && <line x1={x(yr)} x2={x(yr)} y1={cy + 11} y2={y(val(row.net_worth, row))} stroke={color} strokeWidth={1} strokeDasharray="2 3" opacity={0.6} />}
              {row && <circle cx={x(yr)} cy={y(val(row.net_worth, row))} r={3.5} fill={color} stroke="#fff" strokeWidth={1.5} />}
              <circle cx={x(yr)} cy={cy} r={11} fill={color} stroke="#fff" strokeWidth={2} style={{ filter: 'drop-shadow(0 1px 1.5px rgba(0,0,0,.25))' }} />
              <text x={x(yr)} y={cy + 4} textAnchor="middle" fontSize="11" fill="#fff" fontWeight="600">{m.icon}</text>
            </g>
          );
        })}
      </svg>
      {(() => {
        const p = placed.find((q) => q.e.id === (drag?.id ?? hoverEv));
        if (p) return <EventTip seed={seed} event={p.e} year={p.yr} row={rows.find((r) => r.year === p.yr)} real={real} people={people} pos={x(p.yr) / W} dragging={!!drag} />;
        return hr && !drag ? <Tooltip row={hr} real={real} people={people} pos={x(hr.year) / W} /> : null;
      })()}
      <ul className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-ink-soft">
        {stacks ? stacks.keys.map((k) => <li key={k} className="flex items-center gap-1"><span className="inline-block h-2.5 w-3 rounded-sm" style={{ background: STACK_COLOR[k] }} />{CLASS_LABEL[k]}</li>)
          : <><li className="flex items-center gap-1"><span className="inline-block h-0.5 w-4 bg-pine" />Net worth</li>
            <li className="flex items-center gap-1"><span className="inline-block w-4 border-t border-dashed border-[#5b6b3a]" />Investable</li></>}
        {stacks?.debt.some((d) => d < -0.5) && <li className="flex items-center gap-1"><span className="inline-block h-2.5 w-3 rounded-sm" style={{ background: STACK_COLOR.debt }} />Debts</li>}
        {compare && <li className="flex items-center gap-1"><span className="inline-block w-4 border-t-2 border-dashed border-[#2f5a7a]" />{compare.name}</li>}
        {band && <li className="flex items-center gap-1"><span className="inline-block h-2.5 w-4 rounded-sm bg-[#a8823a33]" />9 in 10 simulated futures</li>}
        {payoffs.length > 0 && <li className="flex items-center gap-1 text-[#2f6b4a]">⚑ Debt paid off</li>}
        <li className="ml-auto text-muted">Drag a marker to change its timing · hover and click + to add an event</li>
      </ul>
    </div>
  );
}

/** Anchors a hover card beside a point and keeps it inside the chart on narrow screens. */
const tipAt = (pos: number) => (pos > 0.6 ? { right: `calc(${(1 - pos) * 100}% + 14px)`, maxWidth: `calc(${pos * 100}% - 14px)` } : { left: `calc(${pos * 100}% + 14px)`, maxWidth: `calc(${(1 - pos) * 100}% - 14px)` });

function EventTip({ seed, event: e, year, row, real, people, pos, dragging }: { seed: Seed; event: ForecastEvent; year: number; row?: Row; real: boolean; people: { id: string; name: string }[]; pos: number; dragging: boolean }) {
  const m = EVENT_META[e.type];
  const owner = 'owner' in e && e.owner ? people.find((p) => p.id === e.owner)?.name.split(' ')[0] : '';
  const ages = row && people.length ? people.map((p) => `${p.name.split(' ')[0]} ${row.ages[p.id] ?? '—'}`).join(' · ') : '';
  return (
    <div className="pointer-events-none absolute top-14 z-10 w-64 rounded-xl border border-line bg-surface/95 px-3 py-2 text-xs shadow-lg backdrop-blur"
      style={tipAt(pos)}>
      <p className="flex items-center gap-1.5 text-sm font-semibold">
        <span className="inline-block h-2.5 w-2.5 shrink-0 rounded-full" style={{ background: e.color ?? m.color }} />{e.name || m.label}{owner && !(e.name ?? '').includes(owner) ? ` (${owner})` : ''}
      </p>
      <p className="mt-0.5">{describeEvent(e, seed)}</p>
      <p className="mt-1 text-muted">{year}{ages ? ` · ${ages}` : ''}</p>
      {row && <p className="text-muted">Net worth that year {money(real ? row.net_worth / row.deflator : row.net_worth, { compact: true })}</p>}
      {!dragging && <p className="mt-1 border-t border-line pt-1 text-muted">Click to edit{movable(e) ? ' · drag to move' : ''}</p>}
    </div>
  );
}

function Tooltip({ row: r, real, people, pos }: { row: Row; real: boolean; people: { id: string; name: string }[]; pos: number }) {
  const v = (n: number) => money(real ? n / r.deflator : n);
  return (
    <div className="pointer-events-none absolute top-14 z-10 w-64 rounded-xl border border-line bg-surface/95 px-3 py-2 text-xs shadow-lg backdrop-blur"
      style={tipAt(pos)}>
      <p className="font-semibold">{r.year}{people.length ? ` · ${people.map((p) => `${p.name.split(' ')[0]} ${r.ages[p.id] ?? '—'}`).join(' · ')}` : ''}</p>
      <dl className="mt-1 grid grid-cols-2 gap-x-3 gap-y-0.5">
        <dt className="text-ink-soft">Net worth</dt><dd className="text-right font-semibold">{v(r.net_worth)}</dd>
        <dt className="text-ink-soft">Investable</dt><dd className="text-right">{v(r.investable)}</dd>
        <dt className="text-ink-soft">Debts</dt><dd className="text-right">{v(-r.liabilities)}</dd>
        <dt className="text-ink-soft">Income</dt><dd className="text-right">{v(r.income_total)}</dd>
        <dt className="text-ink-soft">Spending</dt><dd className="text-right">{v(r.expense_total + r.debt_payments)}</dd>
        <dt className={r.net < 0 ? 'text-negative' : 'text-positive'}>{r.net < 0 ? 'From savings' : 'Saved'}</dt><dd className="text-right">{v(r.net < 0 ? r.withdrawals : r.to_savings)}</dd>
      </dl>
      {r.events.length > 0 && <p className="mt-1 border-t border-line pt-1 text-muted">{r.events.join(' · ')}</p>}
    </div>
  );
}

const IN_COLOR: Record<string, string> = { work: '#2f6b55', retirement: '#2f5a7a', other: '#7aa58f', savings: '#c7a46a' };
const OUT_COLOR: Record<string, string> = { living: '#b8705f', housing: '#9b5a3e', family: '#8a3b5a', health: '#5f2f7a', tax: '#6b6f6a', other: '#d29a7a', debt: '#7a4f2f' };
const OUT_LABEL: Record<string, string> = { living: 'Living', housing: 'Housing', family: 'Kids & college', health: 'Health', tax: 'Taxes on sales', other: 'One-time & other', debt: 'Debt payments' };
const IN_LABEL: Record<string, string> = { work: 'Work', retirement: 'Social Security, pensions, RMDs', other: 'Other income & windfalls', savings: 'Drawn from savings' };

/** Yearly income (above the line) against spending (below), with the gap covered from savings highlighted. */
export function CashFlowBars({ result, real }: { result: Result; real: boolean }) {
  const [hover, setHover] = useState<number | null>(null);
  const rows = result.rows;
  const v = (n: number, r: Row) => (real ? n / r.deflator : n);
  const sum = (items: { amount: number; kind?: LineKind }[], k: string) => items.filter((i) => (i.kind ?? 'other') === k).reduce((t, i) => t + i.amount, 0);
  const data = rows.map((r) => ({
    year: r.year, row: r,
    up: [['work', sum(r.income, 'work')], ['retirement', sum(r.income, 'retirement')], ['other', sum(r.income, 'other')], ['savings', r.withdrawals - r.withdrawal_taxes - r.withdrawal_penalties]].map(([k, n]) => [k as string, Math.max(0, v(n as number, r))] as const),
    down: [['living', sum(r.expenses, 'living')], ['housing', sum(r.expenses, 'housing')], ['debt', r.debt_payments], ['family', sum(r.expenses, 'family')], ['health', sum(r.expenses, 'health')], ['tax', sum(r.expenses, 'tax')], ['other', sum(r.expenses, 'other')]]
      .map(([k, n]) => [k as string, Math.max(0, v(n as number, r))] as const),
  }));
  const top = Math.max(1, ...data.map((d) => d.up.reduce((t, [, n]) => t + n, 0)), ...data.map((d) => d.down.reduce((t, [, n]) => t + n, 0)));
  const bot = Math.max(1, ...data.map((d) => d.down.reduce((t, [, n]) => t + n, 0)));
  const spendLine = data.map((d) => d.down.reduce((t, [, n]) => t + n, 0));
  const Wc = 1000, Hc = 260, L = 64, R = 12, T = 10, B = 24;
  const bw = (Wc - L - R) / Math.max(1, data.length);
  const yv = (n: number) => T + ((top - n) / (top + bot)) * (Hc - T - B);
  const ticks = niceTicks(-bot, top, 4);
  const hd = hover != null ? data[hover] : null;
  return (
    <div className="relative">
      <svg viewBox={`0 0 ${Wc} ${Hc}`} className="h-auto w-full" role="img" aria-label="Income and spending by year" onPointerLeave={() => setHover(null)}>
        {ticks.map((t) => <g key={t}><line x1={L} x2={Wc - R} y1={yv(t)} y2={yv(t)} stroke={t === 0 ? '#b8b4aa' : GRID} strokeDasharray={t === 0 ? undefined : '2 4'} />
          <text x={L - 8} y={yv(t) + 4} textAnchor="end" fontSize="10" fill={AXIS}>{money(Math.abs(t), { compact: true })}</text></g>)}
        {data.map((d, i) => {
          let acc = 0, dacc = 0;
          return (
            <g key={d.year} onPointerEnter={() => setHover(i)}>
              <rect x={L + i * bw} y={T} width={bw} height={Hc - T - B} fill={hover === i ? '#00000008' : 'transparent'} />
              {d.up.map(([k, n]) => { const yTop = yv(acc + n), h = yv(acc) - yTop; acc += n; return h > 0 ? <rect key={k} x={L + i * bw + bw * 0.15} y={yTop} width={bw * 0.7} height={h} fill={IN_COLOR[k]} opacity={k === 'savings' ? 0.85 : 1} /> : null; })}
              {d.down.map(([k, n]) => { const yTop = yv(-dacc), h = yv(-dacc - n) - yTop; dacc += n; return h > 0 ? <rect key={k} x={L + i * bw + bw * 0.15} y={yTop} width={bw * 0.7} height={h} fill={OUT_COLOR[k]} /> : null; })}
              {(i === 0 || d.year % 5 === 0) && <text x={L + i * bw + bw / 2} y={Hc - 8} textAnchor="middle" fontSize="10" fill={AXIS}>{d.year}</text>}
            </g>
          );
        })}
        <path d={spendLine.map((s, i) => `${i ? 'L' : 'M'}${(L + i * bw + bw / 2).toFixed(1)},${yv(s).toFixed(1)}`).join('')} fill="none" stroke="#9b3b2e" strokeWidth={2} strokeLinejoin="round" pointerEvents="none" />
      </svg>
      {hd && (
        <div className="pointer-events-none absolute top-2 z-10 w-60 rounded-xl border border-line bg-surface/95 px-3 py-2 text-xs shadow-lg"
          style={tipAt((hover! + 0.5) / data.length)}>
          <p className="font-semibold">{hd.year}</p>
          {hd.up.filter(([, n]) => n > 0.5).map(([k, n]) => <p key={k} className="flex justify-between"><span><span className="mr-1 inline-block h-2 w-2 rounded-sm" style={{ background: IN_COLOR[k] }} />{IN_LABEL[k]}</span>{money(n)}</p>)}
          {hd.down.filter(([, n]) => n > 0.5).map(([k, n]) => <p key={k} className="flex justify-between"><span><span className="mr-1 inline-block h-2 w-2 rounded-sm" style={{ background: OUT_COLOR[k] }} />{OUT_LABEL[k]}</span>−{money(n)}</p>)}
          <p className="mt-1 flex justify-between border-t border-line pt-1 font-medium"><span>Total spending</span>{money(spendLine[hover!] ?? 0)}</p>
        </div>
      )}
      <ul className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-ink-soft">
        {Object.entries(IN_LABEL).map(([k, l]) => <li key={k} className="flex items-center gap-1"><span className="inline-block h-2.5 w-3 rounded-sm" style={{ background: IN_COLOR[k] }} />{l}</li>)}
        {Object.entries(OUT_LABEL).map(([k, l]) => <li key={k} className="flex items-center gap-1"><span className="inline-block h-2.5 w-3 rounded-sm" style={{ background: OUT_COLOR[k] }} />{l}</li>)}
        <li className="flex items-center gap-1"><span className="inline-block w-4 border-t-2 border-[#9b3b2e]" />Total spending (mirrored above the line to compare with income)</li>
      </ul>
    </div>
  );
}

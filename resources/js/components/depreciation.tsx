import { useState } from 'react';
import { useWsQuery, useSaveResource } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { Card, FormError, Money, Notice, Query, Stat } from './ui';
import { BarChart, ChartFrame } from './charts';
import { ImprovementsSection } from './property';
import { date, humanize, money, pct } from '../lib/format';

interface Component { id: string | null; edit_version?: number; project?: string | null; description: string; kind: string; method: string; recovery_years: number; placed_in_service_on: string; cost: string; bonus_pct: string | null;
  section_179: string | null; prior_depreciation: string | null; annual_amount: string | null; disposed_on: string | null; amount: string; bonus: string; accumulated: string; remaining: string | null }
interface Excluded { id: string; edit_version: number; description: string; project: string | null; kind: string; placed_in_service_on: string; cost: string }
interface Dep {
  year: number; total: string; components: Component[]; excluded: Excluded[]; building_missing: boolean; schedule: { year: number; amount: string }[];
  basis: { purchase_price: string | null; closing_costs: string | null; land_value: string | null; building_value: string | null; placed_in_service_on: string | null;
    recovery_years: string | null; prior_depreciation: string | null; converted_to_rental_on: string | null; fmv_at_conversion: string | null; edit_version: number };
  suggested_split: { cost: string; building_ratio: string; building: string; land: string } | null;
}
const METHOD: Record<string, string> = { 'SL-MM': 'Straight line, mid-month', SL: 'Straight line', '200DB': 'MACRS 200% DB, half-year', '150DB': 'MACRS 150% DB, half-year', fixed: 'Amount from prior return' };

/** Property › Depreciation: building basis, depreciable assets and the schedule that feeds Schedule E. */
export function DepreciationPanel({ property }: { property: AnyRecord }) {
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const q = useWsQuery<Dep>(['depreciation', property.id, year], `properties/${property.id}/depreciation`, { query: { year } });
  const save = useSaveResource('properties');
  const toggle = useSaveResource('property_improvements');
  const setIncluded = (id: string, version: number, depreciate: boolean) => toggle.mutate({ id, version, data: { depreciate } });
  const [v, setV] = useState<Record<string, string> | null>(null);
  return (
    <Query q={q}>
      {(d) => {
        const b = d.basis;
        const form = v ?? { building_value: b.building_value ?? '', land_value: b.land_value ?? '', closing_costs: b.closing_costs ?? '', placed_in_service_on: b.placed_in_service_on ?? '',
          recovery_years: b.recovery_years ? String(Number(b.recovery_years)) : '27.5', prior_depreciation: b.prior_depreciation ?? '' };
        const set = (k: string, x: string) => setV({ ...form, [k]: x });
        const totalAccum = d.components.reduce((s, c) => s + Number(c.accumulated), 0);
        const totalBasis = d.components.reduce((s, c) => s + Number(c.cost), 0);
        return (
          <div className="space-y-6">
            <div className="flex flex-wrap items-end justify-between gap-3">
              <div className="grid flex-1 grid-cols-2 gap-4 lg:grid-cols-4">
                <Stat label={`Depreciation ${d.year}`} value={money(d.total)} hint="Schedule E, line 18" />
                <Stat label="Depreciable basis" value={money(totalBasis)} hint={`${d.components.length} component${d.components.length === 1 ? '' : 's'}`} />
                <Stat label={`Accumulated through ${d.year}`} value={money(totalAccum)} hint="Reduces basis when sold (recapture at up to 25%)" />
                <Stat label="Next year" value={money(d.schedule.find((s) => s.year === d.year + 1)?.amount)} />
              </div>
              <label className="field"><span className="sr-only">Year</span>
                <select value={year} onChange={(e) => setYear(Number(e.target.value))}>{[thisYear + 1, thisYear, thisYear - 1, thisYear - 2].map((y) => <option key={y} value={y}>{y}</option>)}</select></label>
            </div>
            {d.building_missing && <Notice tone="warning">No depreciation is taken yet. Enter the building basis and the date the property was placed in service as a rental, or add the assets from last year's Form 4562 below.</Notice>}

            <Card title="Building" subtitle="Purchase price plus closing costs, less land (land is never depreciated). Residential rentals use 27.5 years; a short-term rental with average stays of 7 days or less is generally nonresidential (39 years) — follow your return.">
              <form className="grid grid-cols-1 gap-3 sm:grid-cols-3 lg:grid-cols-6" onSubmit={(e) => {
                e.preventDefault();
                save.mutate({ id: String(property.id), version: b.edit_version, data: { building_value: form.building_value || null, land_value: form.land_value || null,
                  closing_costs: form.closing_costs || null, placed_in_service_on: form.placed_in_service_on || null, recovery_years: form.recovery_years || null,
                  prior_depreciation: form.prior_depreciation || null } }, { onSuccess: () => { setV(null); void q.refetch(); } });
              }}>
                <label className="field"><span>Purchase price</span><input value={money(b.purchase_price)} disabled /></label>
                <label className="field"><span>Closing costs</span><input inputMode="decimal" value={form.closing_costs} onChange={(e) => set('closing_costs', e.target.value)} /></label>
                <label className="field"><span>Land value</span><input inputMode="decimal" value={form.land_value} onChange={(e) => set('land_value', e.target.value)} /></label>
                <label className="field"><span>Building basis</span><input inputMode="decimal" value={form.building_value} onChange={(e) => set('building_value', e.target.value)} /></label>
                <label className="field"><span>Placed in service</span><input type="date" value={form.placed_in_service_on} onChange={(e) => set('placed_in_service_on', e.target.value)} /></label>
                <label className="field"><span>Recovery period</span>
                  <select value={form.recovery_years} onChange={(e) => set('recovery_years', e.target.value)}><option value="27.5">27.5 years (residential)</option><option value="39">39 years (nonresidential)</option></select></label>
                <label className="field sm:col-span-2"><span>Depreciation allowed before the in-service date <span className="text-muted">(optional)</span></span>
                  <input inputMode="decimal" value={form.prior_depreciation} onChange={(e) => set('prior_depreciation', e.target.value)} placeholder="Only if a prior schedule used part of this basis" /></label>
                <div className="flex items-end gap-2 sm:col-span-4">
                  <button className="btn-primary" disabled={save.isPending || !v}>Save building</button>
                  {d.suggested_split && (
                    <button type="button" className="btn-secondary" onClick={() => setV({ ...form, building_value: d.suggested_split!.building, land_value: d.suggested_split!.land })}>
                      Use the assessment split ({pct(d.suggested_split.building_ratio, 0)} building: {money(d.suggested_split.building)} / land {money(d.suggested_split.land)})
                    </button>
                  )}
                </div>
              </form>
              <FormError error={save.error} />
            </Card>

            <Card title={`Components · ${d.year}`} subtitle="Untick an improvement to leave it out of depreciation (for example personal-use work or an item expensed instead)." pad={false}>
              {d.components.length === 0 ? <p className="p-5 text-sm text-muted">Nothing is being depreciated yet.</p> : (
                <div className="table-wrap">
                  <table className="data-table">
                    <caption className="sr-only">Depreciation by component for {d.year}</caption>
                    <thead><tr><th className="w-0">Include</th><th>Component</th><th>Method</th><th>In service</th><th className="text-right">Basis</th><th className="text-right">{d.year}</th><th className="text-right">Accumulated</th><th className="text-right">Remaining</th></tr></thead>
                    <tbody>
                      {d.components.map((c, i) => (
                        <tr key={c.id ?? `b${i}`}>
                          <td>{c.id ? <input type="checkbox" className="h-5 w-5 min-h-0" checked aria-label={`Include ${c.description}`} disabled={toggle.isPending}
                            onChange={() => setIncluded(c.id!, c.edit_version ?? 1, false)} /> : null}</td>
                          <td>{c.description}<span className="block text-xs text-muted">{humanize(c.kind)}{c.project ? ` · ${c.project}` : ''}</span></td>
                          <td className="text-sm">{METHOD[c.method] ?? c.method}{c.method !== 'fixed' && <span className="block text-xs text-muted">{c.recovery_years} years{c.bonus_pct ? ` · ${pct(c.bonus_pct, 0)} bonus` : ''}</span>}</td>
                          <td className="num">{date(c.placed_in_service_on)}{c.disposed_on && <span className="block text-xs text-muted">disposed {date(c.disposed_on)}</span>}</td>
                          <td className="text-right">{c.method === 'fixed' && Number(c.cost) === 0 ? '—' : <Money value={c.cost} />}</td>
                          <td className="text-right"><Money value={c.amount} />{Number(c.bonus) > 0 && <span className="block text-xs text-muted">incl. bonus {money(c.bonus)}</span>}</td>
                          <td className="text-right"><Money value={c.accumulated} /></td>
                          <td className="text-right">{c.remaining === null ? '—' : <Money value={c.remaining} />}</td>
                        </tr>
                      ))}
                      <tr><th scope="row" colSpan={5}>Total</th><td className="text-right font-semibold"><Money value={d.total} /></td><td className="text-right font-semibold"><Money value={totalAccum} /></td><td /></tr>
                    </tbody>
                  </table>
                </div>
              )}
              {d.excluded.length > 0 && (
                <div className="border-t border-line">
                  <p className="px-5 pt-4 text-sm font-medium">Not depreciated</p>
                  <div className="table-wrap">
                    <table className="data-table">
                      <caption className="sr-only">Improvements left out of depreciation</caption>
                      <tbody>{d.excluded.map((x) => (
                        <tr key={x.id} className="text-muted">
                          <td className="w-0"><input type="checkbox" className="h-5 w-5 min-h-0" checked={false} aria-label={`Include ${x.description}`} disabled={toggle.isPending}
                            onChange={() => setIncluded(x.id, x.edit_version, true)} /></td>
                          <td>{x.description}<span className="block text-xs">{humanize(x.kind)}{x.project ? ` · ${x.project}` : ''}</span></td>
                          <td className="num">{date(x.placed_in_service_on)}</td>
                          <td className="text-right"><Money value={x.cost} /></td>
                        </tr>
                      ))}</tbody>
                    </table>
                  </div>
                </div>
              )}
              <FormError error={toggle.error} />
            </Card>

            <Card title="Schedule" subtitle="Total depreciation by year with today's components; it changes as you add improvements or dispose of assets.">
              <ChartFrame title="Depreciation by year" chart={<BarChart items={d.schedule.map((s) => ({ label: String(s.year), value: Number(s.amount), color: s.year === d.year ? '#a8823a' : undefined }))} />}
                table={<table className="data-table"><tbody>{d.schedule.map((s) => <tr key={s.year}><td className="num">{s.year}</td><td className="text-right"><Money value={s.amount} /></td></tr>)}</tbody></table>} />
            </Card>

            <ImprovementsSection property={property} depreciation />
          </div>
        );
      }}
    </Query>
  );
}

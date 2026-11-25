import { useMemo, useState } from 'react';
import { useCommand, useJob, useSaveResource } from '../api/hooks';
import type { Job } from '../api/types';
import { Card, DecimalInput, FormError, Money } from './ui';
import { JobStatus } from './security';
import { ChartFrame, StackedBarChart, color } from './charts';
import { Segmented } from './trendChart';
import { date, humanize, money, num, pct, sharePrice } from '../lib/format';
import type { GrantSummary } from '../pages/Employment';

export interface ExitModel {
  id: string; company_name: string; invested_capital: string | null; entry_share_price: string | null; net_debt: string | null; arr: string | null; arr_as_of: string | null;
  arr_plan: { date: string; arr: number }[]; revenue_multiple: string | null; ebitda?: string | null; ebitda_multiple?: string | null; company_value: string | null; performance_hurdle_moic: string | null; below_hurdle_vesting: string | null;
  expected_exit_on: string | null; notes: string | null; edit_version: number; value: string | null; share_price: string | null;
}

const OPTION = new Set(['iso', 'nso', 'sar']);

/** Per-share value at exit: entry price × (company value − net debt) ÷ invested capital. */
export function exitSharePrice(m: Pick<ExitModel, 'invested_capital' | 'entry_share_price' | 'net_debt'>, companyValue: number) {
  const invested = Number(m.invested_capital ?? 0);
  if (!invested || m.entry_share_price == null) return { price: 0, moic: 0 };
  const moic = (companyValue - Number(m.net_debt ?? 0)) / invested;
  return { price: Number(m.entry_share_price) * moic, moic };
}

/**
 * What the grants are worth on a date at a given share price: time-based tranches vested by then, those still to
 * vest, and performance tranches (all of them at or above the MOIC hurdle, otherwise the below-hurdle share).
 */
export function exitValueOn(grants: GrantSummary[], price: number, moic: number, on: string, hurdle: number | null, belowHurdle: number | null) {
  const out = { vestedUnits: 0, unvestedUnits: 0, perfUnits: 0, vestedGross: 0, vestedCost: 0, vestedNet: 0, unvestedNet: 0, perfNet: 0 };
  const perfShare = hurdle == null || moic >= hurdle ? 1 : belowHurdle ?? 1;
  for (const g of grants.filter((x) => x.status === 'active' || x.status === 'fully_vested')) {
    const option = OPTION.has(g.type);
    const threshold = option ? 0 : Number(g.participation_threshold ?? 0);
    for (const t of g.tranches) {
      if (t.status === 'forfeited') continue;
      const strike = option ? Number(t.strike_price ?? g.strike_price ?? 0) : threshold;
      const units = Number(t.units) - (t.bucket === 'vested' ? Number(t.done_units) : 0);
      const spread = Math.max(0, price - strike);
      if (t.condition !== 'time' && t.status !== 'vested') {
        out.perfUnits += units * perfShare;
        out.perfNet += units * perfShare * spread;
      } else if (t.status === 'vested' || t.vest_date <= on) {
        out.vestedUnits += units;
        out.vestedGross += units * price;
        out.vestedCost += units * strike;
        out.vestedNet += units * spread;
      } else {
        out.unvestedUnits += units;
        out.unvestedNet += units * spread;
      }
    }
  }
  return { ...out, total: out.vestedNet + out.unvestedNet + out.perfNet, perfShare };
}

const B = 1e9;
const round2 = (n: number) => { const p = Math.pow(10, Math.floor(Math.log10(Math.max(1, n))) - 1); return Math.round(n / p) * p; };

/** Exit-value calculator: pick a company value (EBITDA × multiple, ARR × multiple or a stated value), see share price, MOIC and what each kind of grant nets. */
export function ExitModelPanel({ model, grants }: { model: ExitModel; grants: GrantSummary[] }) {
  const save = useSaveResource('equity_exit_models');
  const base = Number(model.value ?? 0);
  const [mode, setMode] = useState<'value' | 'ebitda' | 'arr'>(model.company_value ? 'value' : model.ebitda && model.ebitda_multiple ? 'ebitda' : 'arr');
  const [value, setValue] = useState(base || 3 * B);
  const [arr, setArr] = useState(Number(model.arr ?? 0));
  const [multiple, setMultiple] = useState(Number(model.revenue_multiple ?? 10));
  const [ebitda, setEbitda] = useState(Number(model.ebitda ?? 0));
  const [eMultiple, setEMultiple] = useState(Number(model.ebitda_multiple ?? 20));
  const [debt, setDebt] = useState(Number(model.net_debt ?? 0));
  const companyValue = mode === 'value' ? value : mode === 'ebitda' ? ebitda * eMultiple : arr * multiple;
  const m = { ...model, net_debt: String(debt) };
  const { price, moic } = exitSharePrice(m, companyValue);
  const hurdle = model.performance_hurdle_moic != null ? Number(model.performance_hurdle_moic) : null;
  const below = model.below_hurdle_vesting != null ? Number(model.below_hurdle_vesting) : null;
  const today = new Date().toISOString().slice(0, 10);
  const now = exitValueOn(grants, price, moic, today, hurdle, below);
  const timeline = useMemo(() => {
    const last = grants.flatMap((g) => g.tranches.filter((t) => t.condition === 'time').map((t) => t.vest_date)).sort().at(-1) ?? today;
    const dates: string[] = [];
    const d = new Date(`${today}T12:00:00`);
    while (dates.length < 24) {
      const iso = d.toISOString().slice(0, 10);
      dates.push(iso);
      if (iso > last) break;
      d.setMonth(d.getMonth() + 3);
    }
    return dates.map((on) => ({ on, ...exitValueOn(grants, price, moic, on, hurdle, below) }));
  }, [grants, price, moic, hurdle, below, today]);
  const steps = mode === 'ebitda'
    ? [-2, -1, 0, 1, 2].map((d) => eMultiple + d).filter((x) => x > 0)
    : [0.67, 0.83, 1, 1.17, 1.33, 1.67].map((f) => round2(f * (base || companyValue || 3 * B)));
  const stepValue = (s: number) => (mode === 'ebitda' ? ebitda * s : s);
  const unitLabel = grants.every((g) => OPTION.has(g.type)) ? 'options' : 'units';
  const slider = { min: round2((base || value) * 0.25), max: round2((base || value) * 2.5) };
  return (
    <Card title={`If ${model.company_name} exited${model.expected_exit_on ? ` in ${model.expected_exit_on.slice(0, 4)}` : ''}`} subtitle={`Entry ${sharePrice(model.entry_share_price)}/${unitLabel === 'options' ? 'share' : 'unit'} on ${money(model.invested_capital, { compact: true })} invested; value per ${unitLabel === 'options' ? 'share' : 'unit'} = entry × MOIC`}
      actions={<Segmented value={mode} onChange={setMode} options={[['value', 'Company value'], ['ebitda', 'EBITDA × multiple'], ['arr', 'ARR × multiple']]} label="Value by" />}>
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
        <div className="space-y-4 lg:col-span-2">
          {mode === 'value' ? (
            <label className="field"><span>Company value: {money(value, { compact: true })}</span>
              <input type="range" min={slider.min} max={slider.max} step={(slider.max - slider.min) / 200} value={value} onChange={(e) => setValue(Number(e.target.value))} className="accent-pine" /></label>
          ) : mode === 'ebitda' ? (
            <div className="grid grid-cols-2 gap-3">
              <label className="field"><span>Exit-year EBITDA ($M)</span><DecimalInput value={ebitda / 1e6} onChange={(v) => setEbitda((v ?? 0) * 1e6)} /></label>
              <label className="field"><span>EBITDA multiple</span><DecimalInput value={eMultiple} onChange={(v) => setEMultiple(v ?? 0)} /></label>
            </div>
          ) : (
            <div className="grid grid-cols-2 gap-3">
              <label className="field"><span>ARR ($M)</span><DecimalInput value={arr / 1e6} onChange={(v) => setArr((v ?? 0) * 1e6)} /></label>
              <label className="field"><span>Revenue multiple</span><DecimalInput value={multiple} onChange={(v) => setMultiple(v ?? 0)} /></label>
            </div>
          )}
          <label className="field"><span>Net debt ($M), subtracted from company value (negative = net cash)</span><DecimalInput value={debt / 1e6} onChange={(v) => setDebt((v ?? 0) * 1e6)} /></label>
          <dl className="grid grid-cols-2 gap-3 rounded-lg bg-sunken/60 p-3 text-sm">
            <div><dt className="text-xs text-muted">Enterprise value</dt><dd className="num font-semibold">{money(companyValue, { compact: true })}</dd></div>
            <div><dt className="text-xs text-muted">Equity value</dt><dd className="num font-semibold">{money(companyValue - debt, { compact: true })}</dd></div>
            <div><dt className="text-xs text-muted">MOIC</dt><dd className="num font-semibold">{num(moic, 2)}×</dd></div>
            <div><dt className="text-xs text-muted">Value per {unitLabel === 'options' ? 'share' : 'unit'}</dt><dd className="num font-semibold">{sharePrice(price)}</dd></div>
            {mode === 'ebitda' && arr > 0 && <div><dt className="text-xs text-muted">Implied ARR multiple</dt><dd className="num font-semibold">{num(companyValue / arr, 1)}×</dd></div>}
            <div><dt className="text-xs text-muted">Performance vesting</dt><dd className="num font-semibold">{hurdle != null ? `${pct(now.perfShare, 0)} ${moic >= hurdle ? `(≥ ${num(hurdle, 1)}×)` : `(below ${num(hurdle, 1)}×)`}` : '100%'}</dd></div>
          </dl>
          <div className="flex flex-wrap gap-2">
            <button type="button" className="btn-secondary btn-sm" disabled={save.isPending} onClick={() => save.mutate({ id: model.id, version: model.edit_version,
              data: mode === 'value' ? { company_value: String(Math.round(value)), net_debt: String(Math.round(debt)) }
                : mode === 'ebitda' ? { company_value: null, ebitda: String(Math.round(ebitda)), ebitda_multiple: String(eMultiple), net_debt: String(Math.round(debt)) }
                : { company_value: null, ebitda_multiple: null, arr: String(Math.round(arr)), revenue_multiple: String(multiple), net_debt: String(Math.round(debt)) } })}>
              Use this as the current estimate</button>
            <FormError error={save.error} />
          </div>
          <p className="text-xs text-muted">The saved estimate prices these grants everywhere (this page, Net worth's equity note, Forecasting) until a 409A or other company valuation is entered.</p>
        </div>
        <div className="lg:col-span-3">
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            {[['Vested', now.vestedNet, `${num(now.vestedUnits, 0)} ${unitLabel}${now.vestedCost && unitLabel === 'options' ? ` · ${money(now.vestedCost, { compact: true })} to exercise` : ''}`],
              ['Unvested (time)', now.unvestedNet, `${num(now.unvestedUnits, 2)} ${unitLabel}`],
              ['Performance', now.perfNet, `${num(now.perfUnits, 2)} ${unitLabel}`],
              ['Total payout', now.total, 'All units at this value, before tax']].map(([l, v, h]) => (
              <div key={String(l)} className="rounded-lg border border-line p-3"><p className="text-xs text-muted">{l}</p><p className="num font-serif text-xl">{money(Number(v), { compact: true })}</p><p className="text-xs text-muted">{h}</p></div>
            ))}
          </div>
          <div className="mt-4">
            <ChartFrame title="Net value by date at this company value" summary={`Total ${money(now.total)} today`}
              chart={<StackedBarChart labels={timeline.map((t) => new Date(`${t.on}T12:00:00`).toLocaleString('en-US', { month: 'short', year: '2-digit' }))} series={[
                { label: 'Vested', values: timeline.map((t) => t.vestedNet), color: color(0) },
                { label: 'Unvested', values: timeline.map((t) => t.unvestedNet), color: color(2) },
                { label: 'Performance', values: timeline.map((t) => t.perfNet), color: color(1) }]} />}
              table={<table className="data-table"><thead><tr><th>Date</th><th className="text-right">Vested {unitLabel}</th><th className="text-right">Unvested</th><th className="text-right">Vested net</th><th className="text-right">Unvested net</th><th className="text-right">Performance net</th><th className="text-right">Total</th></tr></thead>
                <tbody>{timeline.map((t) => <tr key={t.on}><td>{date(t.on)}</td><td className="num text-right">{num(t.vestedUnits, 0)}</td><td className="num text-right">{num(t.unvestedUnits, 0)}</td>
                  <td className="text-right"><Money value={t.vestedNet} /></td><td className="text-right"><Money value={t.unvestedNet} /></td><td className="text-right"><Money value={t.perfNet} /></td><td className="text-right font-medium"><Money value={t.total} /></td></tr>)}</tbody></table>} />
            <ul className="mt-2 flex flex-wrap gap-4 text-xs text-ink-soft">{['Vested', 'Unvested', 'Performance'].map((l, i) => <li key={l} className="flex items-center gap-1"><span className="inline-block h-2.5 w-2.5 rounded-sm" style={{ background: color([0, 2, 1][i]!) }} />{l}</li>)}</ul>
          </div>
        </div>
      </div>
      <div className="mt-6">
        <p className="text-sm font-medium">Sensitivity: payout by {mode === 'ebitda' ? 'exit multiple' : 'company value'}</p>
        <div className="table-wrap mt-2"><table className="data-table">
          <thead><tr><th>{mode === 'ebitda' ? 'EBITDA multiple' : 'Company value'}</th>{steps.map((s) => <th key={s} className="text-right">{mode === 'ebitda' ? `${num(s, 1)}×` : money(s, { compact: true })}</th>)}</tr></thead>
          <tbody>
            {mode === 'ebitda' && <>
              <tr className="text-xs text-muted"><td>Enterprise value</td>{steps.map((s) => <td key={s} className="num text-right">{money(stepValue(s), { compact: true })}</td>)}</tr>
              <tr className="text-xs text-muted"><td>Equity value</td>{steps.map((s) => <td key={s} className="num text-right">{money(stepValue(s) - debt, { compact: true })}</td>)}</tr>
              {arr > 0 && <tr className="text-xs text-muted"><td>Implied ARR multiple</td>{steps.map((s) => <td key={s} className="num text-right">{num(stepValue(s) / arr, 1)}×</td>)}</tr>}
            </>}
            <tr className="text-xs text-muted"><td>MOIC</td>{steps.map((s) => <td key={s} className="num text-right">{num(exitSharePrice(m, stepValue(s)).moic, 1)}×</td>)}</tr>
            {(['vestedNet', 'unvestedNet', 'perfNet', 'total'] as const).map((k) => (
              <tr key={k} className={k === 'total' ? 'font-semibold' : ''}><td>{{ vestedNet: 'Vested', unvestedNet: 'Unvested (time)', perfNet: 'Performance', total: 'Total payout' }[k]}</td>
                {steps.map((s) => { const p = exitSharePrice(m, stepValue(s)); return <td key={s} className="text-right"><Money value={exitValueOn(grants, p.price, p.moic, today, hurdle, below)[k]} /></td>; })}</tr>
            ))}
            <tr className="text-xs text-muted"><td>Per {unitLabel === 'options' ? 'share' : 'unit'}</td>{steps.map((s) => <td key={s} className="num text-right">{sharePrice(exitSharePrice(m, stepValue(s)).price)}</td>)}</tr>
          </tbody>
        </table></div>
        <p className="mt-2 text-xs text-muted">Before tax. {unitLabel === 'options' ? "Option value is the spread over each tranche's own strike (earlier tranches can carry a higher pre-repricing strike)." : 'Profits-interest units are worth the value per unit above their participation threshold.'}
          {hurdle != null && below != null && ` Performance ${unitLabel} vest in full at a ${num(hurdle, 1)}× MOIC or better, ${pct(below, 0)} below it.`}{model.notes ? ` ${model.notes}` : ''}</p>
      </div>
    </Card>
  );
}

interface Model { grants: { grant_id: string; company: string; type: string; state: Record<string, string>; scenarios: Record<string, string | null>[]; expiring_within_90_days: boolean }[] }

/** Value ranges for each grant at chosen share prices, with estimated tax at assumed marginal rates. */
export function EquityScenarios({ grantIds }: { grantIds?: string[] }) {
  const [prices, setPrices] = useState('20, 42.5, 80');
  const [job, setJob] = useState<string | null>(null);
  const model = useCommand<Record<string, unknown>, { job: Job }>('equity/model');
  const res = useJob(job);
  const m = res.data?.result as Model | undefined;
  const grants = (m?.grants ?? []).filter((g) => !grantIds || grantIds.includes(g.grant_id));
  return (
    <Card title="Scenario values" subtitle="What the grants are worth at different share prices, with estimated tax">
      <div className="flex flex-wrap items-end gap-3">
        <label className="field"><span>Share prices (comma-separated)</span><input value={prices} onChange={(e) => setPrices(e.target.value)} /></label>
        <button className="btn-primary" onClick={() => model.mutate({ price_scenarios: prices.split(',').map((p) => p.trim()).filter(Boolean) }, { onSuccess: (r) => setJob(r.job.id) })}>Model</button>
        <JobStatus jobId={job} label="Equity model" />
      </div>
      {grants.map((g) => (
        <div key={g.grant_id} className="mt-6">
          <h3 className="text-base">{g.company} · {humanize(g.type)} {g.expiring_within_90_days && <span className="badge bg-negative/10 text-negative">Expires within 90 days</span>}</h3>
          <p className="mt-1 text-xs text-muted">{Object.entries(g.state).map(([k, v]) => `${humanize(k)} ${num(v, 0)}`).join(' · ')}</p>
          <div className="table-wrap mt-2">
            <table className="data-table">
              <thead><tr>{Object.keys(g.scenarios[0] ?? {}).filter((k) => k !== 'note').map((k) => <th key={k}>{humanize(k)}</th>)}</tr></thead>
              <tbody>{g.scenarios.map((s, i) => <tr key={i}>{Object.entries(s).filter(([k]) => k !== 'note').map(([k, v]) => <td key={k} className="text-right">{k.includes('shares') ? num(v ?? '', 2) : <Money value={v} />}</td>)}</tr>)}</tbody>
            </table>
          </div>
          {g.scenarios[0]?.note && <p className="mt-1 text-xs text-muted">{g.scenarios[0].note}</p>}
        </div>
      ))}
    </Card>
  );
}

import { useMemo, useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useSaveResource } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { ChartFrame, LineChart } from './charts';
import { DecimalInput, Dialog, FormError, Money, Notice, Stat } from './ui';
import { Segmented } from './trendChart';
import type { Policy } from './insurance';
import { fitCoiGrowth, missingTerms, projectPolicy, surrenderIn, DEFAULT_COI_GROWTH, type PolicyTerms } from '../lib/cashValue';
import { date, money } from '../lib/format';

type RateCase = 'credited' | 'guaranteed' | 'custom';
const pct = (v: number | null | undefined, d = 2) => {
  if (v == null) return '—';
  const s = (Math.round(v * 10 ** (d + 2)) / 10 ** d).toFixed(d);
  return `${s.includes('.') ? s.replace(/\.?0+$/, '') : s}%`;
};

/** Cash value projection and what surrendering would pay, year by year (planning estimate). */
export function CashValueProjection({ p }: { p: Policy }) {
  const { path } = useWorkspace();
  const t = p.terms;
  const [rc, setRc] = useState<RateCase>('credited');
  const [custom, setCustom] = useState<number | undefined>(undefined);
  const [tax, setTax] = useState(0.35);
  const [edit, setEdit] = useState(false);
  const rate = rc === 'guaranteed' ? t?.guaranteed_rate ?? undefined : rc === 'custom' ? custom : t?.credited_rate ?? undefined;
  const proj = useMemo(() => (t ? projectPolicy(t, { rate }) : null), [t, rate]);
  const guaranteed = useMemo(() => (t && t.guaranteed_rate != null && rc !== 'guaranteed' ? projectPolicy(t, { rate: t.guaranteed_rate }) : null), [t, rc]);
  if (!t) return null;
  const missing = missingTerms(t);
  const terms = <button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Policy terms</button>;
  const dialog = edit && <TermsDialog p={p} t={t} onClose={() => setEdit(false)} />;
  if (missing.length || !proj) {
    return (
      <>
        <Notice tone="info">To project the cash value and model a surrender, add {missing.join(', ')}. They&rsquo;re on the annual statement (charges, interest credited, surrender charge) and the illustration (rates, riders). {terms}</Notice>
        {dialog}
      </>
    );
  }
  const y0 = proj.rows[0]?.year ?? new Date().getFullYear();
  const rows = proj.rows.filter((r) => r.in_force);
  const at = (y: number) => proj.rows.find((r) => r.year === y);
  const born = t.insured_birth_date ? Number(t.insured_birth_date.slice(0, 4)) : null;
  const picks = [...new Set([y0, y0 + 1, y0 + 2, y0 + 5, y0 + 10, ...proj.rop_windows.map((w) => Number(w.opens.slice(0, 4))), ...(born ? [born + 60, born + 65, born + 70] : []), y0 + 20])]
    .filter((y) => at(y)?.in_force).sort((a, b) => a - b);
  const options = picks.map((y) => surrenderIn(t, proj, y, tax)).filter((x): x is NonNullable<typeof x> => !!x);
  const peak = rows.reduce((m, r) => (r.account_value > (m?.account_value ?? -1) ? r : m), rows[0]);
  const step = Math.max(1, Math.ceil(rows.length / 40));
  const chartRows = rows.filter((_, i) => i % step === 0);
  const ratePct = pct(proj.rate);
  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-3 text-sm">
          <Segmented label="Interest rate" value={rc} onChange={setRc} options={[['credited', `Current ${pct(t.credited_rate)}`], ...(t.guaranteed_rate != null ? [['guaranteed', `Guaranteed ${pct(t.guaranteed_rate)}`] as [RateCase, string]] : []), ['custom', 'Other']]} />
          {rc === 'custom' && <label className="flex items-center gap-1">Rate <DecimalInput className="w-20" value={custom == null ? undefined : custom * 100} onChange={(v) => setCustom(v == null ? undefined : v / 100)} />%</label>}
          <label className="flex items-center gap-1">Tax on gains <DecimalInput className="w-16" value={Math.round(tax * 1000) / 10} onChange={(v) => setTax((v ?? 0) / 100)} />%</label>
        </div>
        {terms}
      </div>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label={`Account value, end of ${y0 + 10}`} value={money(at(y0 + 10)?.account_value ?? 0, { compact: true })} hint={`At ${ratePct} credited, after charges`} />
        <Stat label="Peak value" value={money(peak?.account_value ?? 0, { compact: true })} hint={peak ? `${peak.year}${peak.age != null ? `, age ${peak.age}` : ''}; charges outgrow interest after that` : undefined} />
        {proj.rop_windows.length > 0
          ? <Stat label="Return of premium" value={money(proj.rop_windows[0]!.value, { compact: true })} tone="positive" hint={proj.rop_windows.map((w) => `${date(w.opens)}: ${money(w.value, { compact: true })}`).join(' · ') + ' (90-day windows)'} />
          : <Stat label="Surrender value now" value={money(rows[0]?.surrender_value ?? 0, { compact: true })} hint={rows[0]?.surrender_charge ? `After a ${money(rows[0].surrender_charge)} surrender charge` : undefined} />}
        <Stat label="Coverage" value={proj.lapse_year ? `Ends ${proj.lapse_year}` : 'Lifetime'} tone={proj.lapse_year && born && proj.lapse_year - born < 95 ? 'negative' : 'neutral'}
          hint={proj.protected_from ? `Account value runs out in ${proj.protected_from}; lapse protection keeps the death benefit${t.lapse_protection_to_age ? ` to age ${t.lapse_protection_to_age}` : ''} if premiums are paid as planned` : `Death benefit ${money(t.face ?? 0, { compact: true })}`} />
      </div>
      <ChartFrame title={`Projected cash value at ${ratePct}`} summary={`Account value ${money(rows[0]?.account_value ?? 0)} in ${y0}, peaking at ${money(peak?.account_value ?? 0)} in ${peak?.year}.`}
        chart={<LineChart labels={chartRows.map((r) => r.year)} series={[
          { label: 'Account value', values: chartRows.map((r) => r.account_value), color: '#2f6b55' },
          { label: 'Surrender value', values: chartRows.map((r) => r.surrender_value), color: '#7aa58f', dashed: true },
          { label: 'Premiums paid', values: chartRows.map((r) => r.basis), color: '#a8823a', dashed: true },
          ...(guaranteed ? [{ label: `Guaranteed ${pct(t.guaranteed_rate)}`, values: chartRows.map((r) => guaranteed.rows.find((g) => g.year === r.year)?.account_value ?? null), color: '#b8705f', dashed: true }] : []),
        ]} />}
        table={<table className="data-table text-sm"><thead><tr><th>Year</th><th>Age</th><th className="text-right">Premiums</th><th className="text-right">Charges</th><th className="text-right">Interest</th>
          <th className="text-right">Account value</th><th className="text-right">Surrender value</th><th className="text-right">Death benefit</th></tr></thead>
          <tbody>{rows.map((r) => <tr key={r.year}><td>{r.year}</td><td>{r.age ?? ''}</td><td className="text-right"><Money value={r.premiums} /></td><td className="text-right"><Money value={r.charges} /></td>
            <td className="text-right"><Money value={r.interest} /></td><td className="text-right"><Money value={r.account_value} /></td><td className="text-right"><Money value={r.rop_value ?? r.surrender_value} />{r.rop_value ? ' (ROP)' : ''}</td>
            <td className="text-right"><Money value={r.death_benefit} />{r.protected ? ' *' : ''}</td></tr>)}</tbody></table>} />
      <ul className="-mt-3 flex flex-wrap gap-4 text-xs text-ink-soft" aria-hidden="true">
        {[['Account value', '#2f6b55', false], ['Surrender value', '#7aa58f', true], ['Premiums paid', '#a8823a', true], ...(guaranteed ? [[`Guaranteed ${pct(t.guaranteed_rate)}`, '#b8705f', true]] : [])].map(([l, c, dashed]) => (
          <li key={String(l)} className="flex items-center gap-1.5"><span className="inline-block h-0.5 w-5" style={{ background: dashed ? `repeating-linear-gradient(90deg, ${c} 0 5px, transparent 5px 9px)` : String(c) }} />{l}</li>
        ))}
      </ul>
      <div>
        <h3 className="text-sm font-semibold">If you surrender</h3>
        <div className="table-wrap mt-2">
          <table className="data-table text-sm">
            <thead><tr><th>End of</th><th>Age</th><th className="text-right">Surrender value</th><th className="text-right">Premiums paid</th><th className="text-right">Taxable gain</th>
              <th className="text-right">Tax</th><th className="text-right">You keep</th><th className="text-right">Death benefit given up</th></tr></thead>
            <tbody>{options.map((o) => (
              <tr key={o.year}><td>{o.year}</td><td>{o.age ?? ''}</td><td className="text-right"><Money value={o.value} />{o.rop && <span className="ml-1 text-xs text-positive">return of premium</span>}</td>
                <td className="text-right"><Money value={o.basis} /></td><td className="text-right"><Money value={o.gain} /></td><td className="text-right"><Money value={o.tax} /></td>
                <td className="text-right font-medium"><Money value={o.after_tax} /></td><td className="text-right"><Money value={o.death_benefit} /></td></tr>
            ))}</tbody>
          </table>
        </div>
        <p className="mt-2 text-xs text-muted">Surrendering ends the coverage and the premiums. Only the amount above premiums paid is taxed, as ordinary income; a loss isn&rsquo;t deductible.
          {' '}To see a surrender in your plan and estate, add a <Link className="link" to={path('forecasting')}>Surrender a policy</Link> event in Forecasting; the estate outlook follows the forecast.</p>
      </div>
      <details className="text-sm"><summary className="cursor-pointer font-medium">How this is projected</summary>
        <ul className="mt-2 list-disc space-y-1 pl-5 text-ink-soft">
          <li>Month by month from the {t.as_of ? date(t.as_of) : 'latest'} statement value of {money(t.account_value ?? 0)}: premiums less the {pct(t.premium_load_pct ?? 0)} premium charge, less {money(t.monthly_policy_fee ?? 0)} a month in fees and riders and the cost of insurance, plus interest at {ratePct}.</li>
          <li>Cost of insurance starts at {money(t.monthly_coi ?? 0)} a month and rises {pct(t.coi_growth ?? DEFAULT_COI_GROWTH, 1)} a year per $1,000 at risk as the insured ages. Fit it to the carrier&rsquo;s illustration under Policy terms.</li>
          {proj.assumptions.map((a) => <li key={a}>{a}</li>)}
          <li>A planning estimate in nominal dollars, not the carrier&rsquo;s illustration. Request an in-force illustration from the carrier before deciding.</li>
        </ul>
      </details>
      {dialog}
    </div>
  );
}

const num = (v: number | null | undefined) => (v == null ? undefined : v);
const Field = ({ label, hint, children }: { label: string; hint?: string; children: ReactNode }) => (
  <label className="field"><span>{label}</span>{children}{hint && <small className="text-xs text-muted">{hint}</small>}</label>
);

function TermsDialog({ p, t, onClose }: { p: Policy; t: PolicyTerms; onClose: () => void }) {
  const save = useSaveResource('insurance_policies');
  const [f, setF] = useState({
    term_start: t.issue_date ?? '', credited_rate: num(t.credited_rate), guaranteed_rate: num(t.guaranteed_rate), premium_load_pct: num(t.premium_load_pct),
    monthly_policy_fee: num(t.monthly_policy_fee), monthly_coi: num(t.monthly_coi), coi_growth: num(t.coi_growth), surrender_charge: num(t.surrender_charge),
    surrender_charge_ends: t.surrender_charge_ends ?? '', cost_basis: num(t.cost_basis), rop: t.rop_anniversaries.join(', '), lapse_protection_to_age: num(t.lapse_protection_to_age),
  });
  const [fit, setFit] = useState<{ year?: number; value?: number; rate?: number }>({});
  const set = (patch: Partial<typeof f>) => setF((x) => ({ ...x, ...patch }));
  const rateIn = (k: 'credited_rate' | 'guaranteed_rate' | 'premium_load_pct' | 'coi_growth') => (
    <DecimalInput value={f[k] == null ? undefined : Math.round(f[k]! * 1e6) / 1e4} onChange={(v) => set({ [k]: v == null ? undefined : v / 100 })} />
  );
  const moneyIn = (k: 'monthly_policy_fee' | 'monthly_coi' | 'surrender_charge' | 'cost_basis') => <DecimalInput value={f[k]} onChange={(v) => set({ [k]: v })} />;
  const draft: PolicyTerms = { ...t, issue_date: f.term_start || null, credited_rate: f.credited_rate ?? null, guaranteed_rate: f.guaranteed_rate ?? null, premium_load_pct: f.premium_load_pct ?? null,
    monthly_policy_fee: f.monthly_policy_fee ?? null, monthly_coi: f.monthly_coi ?? null, coi_growth: null, surrender_charge: f.surrender_charge ?? null, surrender_charge_ends: f.surrender_charge_ends || null,
    cost_basis: f.cost_basis ?? null, rop_anniversaries: f.rop.split(/[ ,]+/).map(Number).filter((n) => n > 0), lapse_protection_to_age: f.lapse_protection_to_age ?? null };
  const fitted = fit.year && fit.value && fit.rate != null ? fitCoiGrowth(draft, [{ year: fit.year, account_value: fit.value }], fit.rate) : null;
  const s = (v: number | undefined, scale = 1) => (v == null ? null : String(Math.round(v * scale * 1e8) / 1e8));
  const submit = () => save.mutate({ id: p.id, version: p.edit_version, data: {
    term_start: f.term_start || null, credited_rate: s(f.credited_rate), guaranteed_rate: s(f.guaranteed_rate), premium_load_pct: s(f.premium_load_pct),
    monthly_policy_fee: s(f.monthly_policy_fee), monthly_coi: s(f.monthly_coi), coi_growth: s(f.coi_growth), surrender_charge: s(f.surrender_charge),
    surrender_charge_ends: f.surrender_charge_ends || null, cost_basis: s(f.cost_basis), rop_anniversaries: draft.rop_anniversaries, lapse_protection_to_age: f.lapse_protection_to_age ?? null,
  } }, { onSuccess: onClose });
  return (
    <Dialog open onClose={onClose} title="Policy terms for the projection" wide>
      <form className="space-y-4 px-6 py-4" onSubmit={(e) => { e.preventDefault(); submit(); }}>
        <p className="text-sm text-ink-soft">From the annual statement and the original illustration. The cash value itself comes from the statement values on this tab (or the linked account); face amount and premium are on the policy.</p>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
          <Field label="Issue date" hint="Policy effective date"><input type="date" value={f.term_start} onChange={(e) => set({ term_start: e.target.value })} /></Field>
          <Field label="Current credited rate (%)" hint="Statement: current interest rate">{rateIn('credited_rate')}</Field>
          <Field label="Guaranteed minimum rate (%)">{rateIn('guaranteed_rate')}</Field>
          <Field label="Premium charge (%)" hint="Statement: premium charges ÷ premium">{rateIn('premium_load_pct')}</Field>
          <Field label="Monthly fees and rider charges" hint="Statement: fees + rider coverage per month">{moneyIn('monthly_policy_fee')}</Field>
          <Field label="Monthly cost of insurance" hint="Statement: basic coverage per month">{moneyIn('monthly_coi')}</Field>
          <Field label="Cost of insurance increase (%/yr)" hint={`Per $1,000 at risk as you age; ${pct(DEFAULT_COI_GROWTH, 0)} if blank`}>{rateIn('coi_growth')}</Field>
          <Field label="Surrender charge now">{moneyIn('surrender_charge')}</Field>
          <Field label="Surrender charge ends" hint="Illustration: e.g. 9-10 years from issue"><input type="date" value={f.surrender_charge_ends} onChange={(e) => set({ surrender_charge_ends: e.target.value })} /></Field>
          <Field label="Premiums paid to date" hint="Tax basis; estimated from the premium if blank">{moneyIn('cost_basis')}</Field>
          <Field label="Return-of-premium anniversaries" hint="Policy years, e.g. 20, 25"><input value={f.rop} onChange={(e) => set({ rop: e.target.value })} /></Field>
          <Field label="Lapse protection to age" hint="Death benefit guaranteed while premiums are paid"><DecimalInput value={f.lapse_protection_to_age} onChange={(v) => set({ lapse_protection_to_age: v == null ? undefined : Math.round(v) })} /></Field>
        </div>
        <fieldset className="rounded-lg border border-line p-3">
          <legend className="px-1 text-sm font-medium">Fit the cost-of-insurance increase to an illustration</legend>
          <p className="text-xs text-muted">Enter one account value from the illustration&rsquo;s current (non-guaranteed) column, ideally 20-30 years out, and its illustrated rate.</p>
          <div className="mt-2 grid grid-cols-2 items-end gap-3 sm:grid-cols-4">
            <Field label="Calendar year"><DecimalInput value={fit.year} onChange={(v) => setFit({ ...fit, year: v == null ? undefined : Math.round(v) })} /></Field>
            <Field label="Illustrated account value"><DecimalInput value={fit.value} onChange={(v) => setFit({ ...fit, value: v })} /></Field>
            <Field label="Illustrated rate (%)"><DecimalInput value={fit.rate == null ? undefined : fit.rate * 100} onChange={(v) => setFit({ ...fit, rate: v == null ? undefined : v / 100 })} /></Field>
            <button type="button" className="btn-secondary" disabled={fitted == null} onClick={() => fitted != null && set({ coi_growth: fitted })}>{fitted != null ? `Use ${pct(fitted, 1)}` : 'Fit'}</button>
          </div>
          {fit.year && fit.value && fit.rate != null && fitted == null && <p className="mt-1 text-xs text-negative">No increase between 0% and 30% reproduces that value; check the year and the monthly charges.</p>}
        </fieldset>
        <FormError error={save.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save</button></div>
      </form>
    </Dialog>
  );
}

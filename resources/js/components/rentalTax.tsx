import { useState } from 'react';
import { useSaveResource, useResourceList, useWsQuery } from '../api/hooks';
import type { AnyRecord, TaxRun } from '../api/types';
import { Card, FormError, KeyValue, Money, Notice, Query } from './ui';
import { humanize, pct } from '../lib/format';

interface Use { year: number; days: { rental: number; personal: number; maintenance: number; blocked: number; available_unrented: number; in_year: number }; rents: string; platform_fees: string;
  guest_stays: number; income_stays: number; use_ratio: number | null; residence_threshold: number; used_as_residence: boolean }
interface RentalEntry { property_id: string; name: string; classification: { category: string; activity: string; passive: boolean; fair_rental_days: number; personal_days: number; residence_threshold: number;
  average_stay_days: string | null; rental_ratio: string; bolton_ratio: string; reasons: string[]; authorities: { cite: string; url: string }[] }; schedule_e: Record<string, string | Record<string, Record<string, string>>>;
  allowed?: string; suspended?: string }

const CATEGORY: Record<string, string> = {
  rental: 'Rental property (personal use within the limit)', residence_rental: 'Vacation home rented 15+ days (expenses limited to rent)',
  minimal_rental: 'Rented under 15 days (rent is tax-free, no rental deductions)', no_use: 'No rental or personal use',
};

/** Property › Rental tax treatment: the day tests, elections and the Schedule E worksheet from the latest tax run. */
export function RentalTaxPanel({ property }: { property: AnyRecord }) {
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const use = useWsQuery<Use>(['rental-use', property.id, year], `properties/${property.id}/rental-use`, { query: { year } });
  const runs = useResourceList('tax_runs', { limit: 10 });
  const latest = runs.data?.data.find((r) => Number(r.tax_year) === year && ['estimate', 'calculated', 'reconciled', 'cpa_reviewed'].includes(String(r.status)));
  const run = useWsQuery<TaxRun>(['tax-run', latest?.id], `tax/runs/${latest?.id}`, { enabled: !!latest });
  const entry = ((run.data?.summary.rentals ?? []) as RentalEntry[]).find((x) => x.property_id === property.id);
  return (
    <div className="space-y-6">
      <div className="flex justify-end"><label className="field"><span className="sr-only">Tax year</span>
        <select value={year} onChange={(e) => setYear(Number(e.target.value))}>{[thisYear, thisYear - 1, thisYear - 2].map((y) => <option key={y} value={y}>{y}</option>)}</select></label></div>
      <Query q={use}>{(u) => <DaysCard u={u} />}</Query>
      <Elections property={property} />
      {!latest ? <Notice>Run a {year} tax calculation to see the Schedule E worksheet for this property.</Notice>
        : !entry ? <Notice>This property wasn't part of the {year} tax run (no rental or personal use was recorded when it ran).</Notice>
        : <Worksheet e={entry} runId={String(latest.id)} status={String(latest.status)} />}
    </div>
  );
}

function DaysCard({ u }: { u: Use }) {
  const d = u.days;
  const used = d.rental + d.personal;
  const seg = (n: number, cls: string, label: string) => n > 0 && <span className={cls} style={{ width: `${(n / d.in_year) * 100}%` }} title={`${label}: ${n} days`} />;
  return (
    <Card title={`Days in ${u.year}`} subtitle="Only nights rented at a fair price and nights of personal use count. Days the home was available but empty don't count either way.">
      <div className="flex h-3 overflow-hidden rounded-full bg-sunken" role="img" aria-label={`${d.rental} rental days, ${d.personal} personal days of ${d.in_year}`}>
        {seg(d.rental, 'bg-pine', 'Rented at fair rent')}{seg(d.personal, 'bg-gold', 'Personal use')}{seg(d.maintenance, 'bg-info/60', 'Repairs & maintenance')}{seg(d.blocked, 'bg-line-strong', 'Blocked')}
      </div>
      <div className="mt-4 grid grid-cols-2 gap-4 text-sm sm:grid-cols-3 lg:grid-cols-6">
        {([['Rented at fair rent', d.rental, 'bg-pine'], ['Personal use', d.personal, 'bg-gold'], ['Repairs & maintenance', d.maintenance, 'bg-info/60'], ['Blocked', d.blocked, 'bg-line-strong'],
          ['Available, not rented', d.available_unrented, 'bg-sunken'], ['Days in year', d.in_year, '']] as const).map(([l, n, c]) => (
          <div key={l}><p className="flex items-center gap-1.5 text-xs text-muted">{c && <span aria-hidden className={`inline-block h-2.5 w-2.5 rounded-sm ${c}`} />}{l}</p><p className="num text-lg font-semibold">{n}</p></div>
        ))}
      </div>
      <dl className="mt-4 grid grid-cols-1 gap-3 rounded-lg bg-sunken/60 p-3 text-sm sm:grid-cols-3">
        <div><dt className="text-xs text-muted">Rental share of expenses</dt><dd className="font-semibold">{u.use_ratio != null ? pct(u.use_ratio, 2) : '—'}</dd>
          <dd className="text-xs text-muted">{d.rental} rental ÷ {used} days used (not days offered)</dd></div>
        <div><dt className="text-xs text-muted">Personal-use limit</dt><dd className="font-semibold">{u.residence_threshold} days</dd>
          <dd className="text-xs text-muted">The greater of 14 days or 10% of rental days</dd></div>
        <div><dt className="text-xs text-muted">Used as a home?</dt><dd className={`font-semibold ${u.used_as_residence ? 'text-warning' : ''}`}>{u.used_as_residence ? `Yes — ${d.personal} personal days` : 'No'}</dd>
          <dd className="text-xs text-muted">{u.used_as_residence ? (d.rental < 15 ? 'Rented under 15 days: rent is tax-free and nothing is deducted' : 'Deductions are limited to rental income') : 'A rental loss can be deducted, subject to passive rules'}</dd></div>
      </dl>
      <p className="mt-3 text-xs text-muted">Personal days include stays by you or family (even at full rent, unless it's their main home), donated stays, and anyone paying less than fair rent; their rent is still income. Nights spent working full time on repairs aren't personal. {u.income_stays} paid stay{u.income_stays === 1 ? '' : 's'} · <Money value={u.rents} cents /> rent.</p>
    </Card>
  );
}

function Elections({ property: p }: { property: AnyRecord }) {
  const save = useSaveResource('properties');
  const tri = (v: unknown) => (v === null || v === undefined ? '' : v ? 'yes' : 'no');
  const set = (field: string, value: unknown) => save.mutate({ id: String(p.id), version: p.edit_version as number, data: { [field]: value } });
  return (
    <Card title="Elections and participation" subtitle="Used by every tax run for this property.">
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <label className="field"><span>Interest &amp; tax allocation</span>
          <select value={String(p.rental_allocation_method ?? 'irs')} disabled={save.isPending} onChange={(e) => set('rental_allocation_method', e.target.value)}>
            <option value="irs">IRS method — rental days ÷ days used</option><option value="bolton">Bolton method — rental days ÷ days in the year</option></select>
          <small className="text-xs text-muted">Only matters when the home is used personally beyond the limit. Bolton usually lets more operating costs and depreciation through; the run compares both.</small></label>
        <label className="field"><span>Active participation</span>
          <select value={tri(p.active_participation)} disabled={save.isPending} onChange={(e) => set('active_participation', e.target.value === '' ? null : e.target.value === 'yes')}>
            <option value="">Assume yes</option><option value="yes">Yes</option><option value="no">No</option></select>
          <small className="text-xs text-muted">You own 10% or more and make management decisions (tenants, rent, repairs). Needed for the $25,000 rental-loss allowance.</small></label>
        <label className="field"><span>Material participation</span>
          <select value={tri(p.material_participation)} disabled={save.isPending} onChange={(e) => set('material_participation', e.target.value === '' ? null : e.target.value === 'yes')}>
            <option value="">From hours logged (over 500)</option><option value="yes">Yes</option><option value="no">No</option></select>
          <small className="text-xs text-muted">For short-term rentals (average stay 7 days or less): makes losses non-passive. Keep a participation log.</small></label>
      </div>
      <FormError error={save.error} />
    </Card>
  );
}

const ROWS: [string, string][] = [
  ['rents', 'Rental income'], ['tier1', 'Fully deductible: rental share of interest, taxes and casualty, plus rental-only costs'], ['direct_expenses', '  of which rental-only costs (platform, management, advertising, turnover cleaning)'],
  ['tier2_allowed', 'Operating expenses allowed (rental share)'], ['tier3_allowed', 'Depreciation allowed (rental share)'], ['deductible_expenses', 'Total rental deductions'],
  ['net', 'Net rental income (loss) before passive rules'], ['excluded_income', 'Rent excluded from income (rented under 15 days)'],
  ['carryover_280a_operating', 'Operating expenses carried to next year'], ['carryover_280a_depreciation', 'Depreciation carried to next year'],
  ['schedule_a_interest', 'Personal share of mortgage interest → Schedule A'], ['schedule_a_taxes', 'Personal share of property tax → Schedule A'],
];

function Worksheet({ e, runId, status }: { e: RentalEntry; runId: string; status: string }) {
  const c = e.classification;
  const se = e.schedule_e as Record<string, string>;
  const cmp = (e.schedule_e.method_comparison ?? null) as Record<string, Record<string, string>> | null;
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
      <Card title="Classification" subtitle={`Tax run ${runId.slice(-6)} · ${humanize(status)}`} className="lg:col-span-2">
        <KeyValue items={[['Treatment', CATEGORY[c.category] ?? humanize(c.category)], ['Activity', humanize(c.activity)], ['Passive', c.passive ? 'Yes' : 'No'],
          ['Rental / personal days', `${c.fair_rental_days} / ${c.personal_days}`], ['Rental share', pct(c.rental_ratio, 2)], ['Average stay', c.average_stay_days ? `${c.average_stay_days} days` : '—']]} />
        <ul className="mt-4 list-disc space-y-1 pl-5 text-sm text-ink-soft">{c.reasons.map((x, i) => <li key={i}>{x}</li>)}</ul>
        <p className="mt-3 text-xs text-muted">{c.authorities.map((a) => <a key={a.cite} className="link mr-3" href={a.url} target="_blank" rel="noreferrer noopener">{a.cite}</a>)}</p>
      </Card>
      <Card title="Schedule E worksheet" subtitle="Pub. 527 Worksheet 5-1 order: fully deductible items, then operating costs, then depreciation." pad={false} className="lg:col-span-3">
        <div className="table-wrap">
          <table className="data-table">
            <caption className="sr-only">Schedule E worksheet for {e.name}</caption>
            <tbody>
              {ROWS.filter(([k]) => se[k] != null && (Number(se[k]) !== 0 || ['rents', 'net', 'deductible_expenses'].includes(k))).map(([k, l]) => (
                <tr key={k} className={k === 'net' ? 'font-semibold' : ''}><td className={l.startsWith('  ') ? 'pl-8 text-sm text-muted' : ''}>{l.trim()}</td><td className="text-right"><Money value={se[k]} cents /></td></tr>
              ))}
              <tr><td>Allowed after passive-loss rules</td><td className="text-right"><Money value={e.allowed} /></td></tr>
              {Number(e.suspended ?? 0) !== 0 && <tr><td>Suspended passive loss (carried forward)</td><td className="text-right"><Money value={e.suspended} /></td></tr>}
            </tbody>
          </table>
        </div>
        {cmp && (
          <div className="border-t border-line p-5">
            <p className="text-sm font-medium">IRS vs. Bolton allocation</p>
            <table className="data-table mt-2">
              <thead><tr><th>Method</th><th className="text-right">Schedule E deductions</th><th className="text-right">Carried over</th><th className="text-right">To Schedule A</th></tr></thead>
              <tbody>{Object.entries(cmp).map(([m, v]) => (
                <tr key={m} className={m === se.allocation_method ? 'font-medium' : ''}><td>{m === 'irs' ? 'IRS' : 'Bolton'}{m === se.allocation_method ? ' (used)' : ''}</td>
                  <td className="text-right"><Money value={v.schedule_e_deductions} cents /></td><td className="text-right"><Money value={v.carryover} cents /></td>
                  <td className="text-right"><Money value={Number(v.schedule_a_interest) + Number(v.schedule_a_taxes)} cents /></td></tr>
              ))}</tbody>
            </table>
            <p className="mt-2 text-xs text-muted">Schedule A amounts only help if you itemize (property tax shares the SALT cap). Change the method under Elections.</p>
          </div>
        )}
      </Card>
    </div>
  );
}

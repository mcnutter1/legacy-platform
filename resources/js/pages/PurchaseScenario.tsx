import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { useArchiveResource, useCommand, useResource, useSaveResource, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, KeyValue, Notice, PageHeader, StatPanel, Tabs } from '../components/ui';
import { ChartFrame, LineChart, StackedBarChart } from '../components/charts';
import { Segmented } from '../components/trendChart';
import { LookupForm, LookupResults, type LookupResult } from '../components/property';
import { STATUSES, USES, assumptionsOf, useLabel, type ScenarioRow } from '../components/purchase';
import { analyze, defaultAssumptions, paymentGrid, type Analysis, type Assumptions, type Operating, type Use } from '../lib/purchase';
import { date, money, pct } from '../lib/format';

type Kind = 'money' | 'pct' | 'num' | 'years';
const isRental = (u: string) => u === 'long_term_rental' || u === 'short_term_rental' || u === 'mixed';
const isHome = (u: string) => u === 'personal' || u === 'second_home' || u === 'mixed';
const tone = (v: number | null | undefined) => (v == null ? '' : v >= 0 ? 'text-positive' : 'text-negative');
const pc = (v: number | null | undefined, d = 1) => (v == null || !Number.isFinite(v) ? '—' : pct(v, d));

export default function PurchaseScenario() {
  const { id = '' } = useParams();
  const q = useResource('property_scenarios', id);
  if (q.isLoading) return <p className="text-sm text-muted">Loading…</p>;
  if (q.isError || !q.data) return <Notice tone="warning">This scenario isn't available.</Notice>;
  return <Editor s={q.data as ScenarioRow} />;
}

function Editor({ s }: { s: ScenarioRow }) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const save = useSaveResource('property_scenarios');
  const archive = useArchiveResource('property_scenarios');
  const [a, setA] = useState<Assumptions>(() => assumptionsOf(s));
  const [use, setUse] = useState<Use>(s.use);
  const [dirty, setDirty] = useState(false);
  const [tab, setTab] = useState(isRental(s.use) ? 'rental' : 'summary');
  const [records, setRecords] = useState(false);
  const [buying, setBuying] = useState(false);
  useEffect(() => { if (!dirty) { setA(assumptionsOf(s)); setUse(s.use); } }, [s, dirty]);
  const set = (patch: Partial<Assumptions>) => { setA((x) => ({ ...x, ...patch })); setDirty(true); };
  const r = useMemo(() => analyze(a, use), [a, use]);
  const persist = () => save.mutate({ id: s.id, version: s.edit_version, data: { assumptions: a, price: String(Math.round(a.price)), use } }, { onSuccess: () => setDirty(false) });
  const setStatus = (status: string) => save.mutate({ id: s.id, version: s.edit_version, data: { status } });
  const rentalM = use === 'short_term_rental' ? r.str : r.ltr;
  const where = [s.address_line, s.municipality ?? s.city, s.state].filter(Boolean).join(', ');
  const tabs = [
    ...(isRental(use) ? [{ id: 'rental', label: 'Rental returns' }] : []), { id: 'summary', label: 'Costs' }, { id: 'financing', label: 'Financing' },
    { id: 'projection', label: `${a.hold_years}-year outlook` }, ...(isHome(use) ? [{ id: 'rent', label: 'Buy vs. rent' }] : []), { id: 'records', label: 'Property & records' },
  ];
  const active = tabs.some((t) => t.id === tab) ? tab : tabs[0]!.id;
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Real estate · Purchase scenario" title={s.name}
        description={<>{where || 'No address yet'}{s.property_id ? <> · <Link className="link" to={path(`real-estate/${s.property_id}`)}>Purchased: open the property</Link></> : ' · Modeled only; not in net worth'}</>}
        scope={<select aria-label="Status" value={s.status} onChange={(e) => setStatus(e.target.value)} disabled={save.isPending}>{STATUSES.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>}
        actions={<>
          <button className="btn-secondary btn-sm" onClick={() => setRecords(true)}>{s.parcel_pin ? 'Refresh public records' : 'Look up public records'}</button>
          {!s.property_id && <button className="btn-secondary btn-sm" onClick={() => setBuying(true)}>Mark as purchased</button>}
          <button className="btn-ghost btn-sm" onClick={() => { if (confirm(`Delete the scenario "${s.name}"?`)) archive.mutate({ id: s.id, version: s.edit_version }, { onSuccess: () => nav(path('real-estate')) }); }}>Delete</button>
        </>} />

      <StatPanel items={[
        { label: 'Price', value: money(a.price, { compact: a.price >= 1e6 }), hint: s.estimated_value ? `Estimate ${money(s.estimated_value, { compact: true })}${s.estimate_source ? ` (${s.estimate_source})` : ''}` : s.last_sale_price ? `Last sold ${money(s.last_sale_price, { compact: true })} ${date(s.last_sale_date as string)}` : undefined },
        { label: 'Cash to close', value: money(r.upfront.total, { compact: true }), hint: `${a.financing === 'cash' ? 'All cash' : `${pc(a.down_pct, 0)} down`} + closing${a.furnishing ? ' + furnishing' : ''}` },
        { label: 'Monthly owner cost', value: money(r.monthly_total), hint: a.financing === 'cash' ? 'No mortgage' : `${money(r.monthly.pi)} P&I at ${pc(a.rate, 2)}` },
        ...(isRental(use) ? [
          { label: `Cash flow / mo (${use === 'short_term_rental' ? 'short-term' : 'long-term'})`, value: money(rentalM.cash_flow / 12), tone: rentalM.cash_flow >= 0 ? 'positive' as const : 'negative' as const, hint: `Year 1, before tax · ${pc(rentalM.cash_on_cash)} cash-on-cash` },
          { label: `IRR over ${a.hold_years} years`, value: pc(rentalM.irr), tone: rentalM.irr == null ? 'neutral' as const : rentalM.irr >= 0 ? 'positive' as const : 'negative' as const, hint: `Cap rate ${pc(rentalM.cap_rate)} · after tax, with sale` },
        ] : [
          { label: 'Buying beats renting', value: r.break_even_year ? `Year ${r.break_even_year}` : `Not in ${a.hold_years} yrs`, tone: r.break_even_year ? 'positive' as const : 'negative' as const, hint: `vs renting at ${money(a.rent_alternative_monthly)}/mo` },
          { label: `Equity after ${a.hold_years} years`, value: money(r.rows[r.rows.length - 1]!.equity, { compact: true }), hint: `At ${pc(a.appreciation)} a year appreciation` },
        ]),
      ]} />

      {dirty && <div className="sticky top-14 z-20 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gold/40 bg-gold-tint px-4 py-2 text-sm">
        <span>Unsaved changes to the assumptions.</span>
        <span className="flex gap-2"><button className="btn-ghost btn-sm" onClick={() => { setA(assumptionsOf(s)); setUse(s.use); setDirty(false); }}>Discard</button>
          <button className="btn-primary btn-sm" onClick={persist} disabled={save.isPending}>{save.isPending ? 'Saving…' : 'Save'}</button></span>
      </div>}
      <FormError error={save.error} />

      <div className="grid grid-cols-1 gap-6 xl:grid-cols-12">
        <div className="order-2 xl:order-1 xl:col-span-4"><Inputs a={a} set={set} use={use} setUse={(u) => { setUse(u); setDirty(true); }} s={s} /></div>
        <div className="order-1 min-w-0 space-y-6 xl:order-2 xl:col-span-8">
          <Tabs value={active} onChange={setTab} tabs={tabs} />
          {active === 'rental' && <RentalTab a={a} r={r} use={use} />}
          {active === 'summary' && <CostsTab a={a} r={r} />}
          {active === 'financing' && <FinancingTab a={a} r={r} />}
          {active === 'projection' && <ProjectionTab a={a} r={r} use={use} />}
          {active === 'rent' && <RentTab a={a} r={r} />}
          {active === 'records' && <RecordsTab s={s} />}
          <p className="text-xs text-muted">A planning projection in round numbers (not accounting), from your assumptions and public records. Taxes are simplified: rental income at your marginal rate with depreciation; losses aren't credited (passive-loss rules usually suspend them); sale taxed with 25% depreciation recapture and capital-gains rate{isHome(use) ? '; the home-sale exclusion ($500,000 married) applies if you lived there 2 of 5 years' : ''}. Mortgage interest and property-tax deductions on a personal home aren't modeled. Not tax or investment advice.</p>
        </div>
      </div>

      {records && <RecordsDialog s={s} onClose={() => setRecords(false)} />}
      {buying && <PurchaseDialog s={s} a={a} r={r} onClose={() => setBuying(false)} onDone={(pid) => nav(path(`real-estate/${pid}`))} />}
    </div>
  );
}

function Num({ label, value, onChange, kind = 'money', step, hint }: { label: string; value: number; onChange: (v: number) => void; kind?: Kind; step?: number; hint?: string }) {
  const shown = kind === 'pct' ? Math.round(value * 100000) / 1000 : value;
  return (
    <label className="field">
      <span>{label}{kind === 'pct' ? ' (%)' : kind === 'money' ? ' ($)' : ''}</span>
      <input type="number" inputMode="decimal" step={step ?? (kind === 'pct' ? 0.05 : kind === 'money' ? 100 : 1)} value={Number.isFinite(shown) ? shown : ''}
        onChange={(e) => { const v = Number(e.target.value); onChange(kind === 'pct' ? v / 100 : v); }} />
      {hint && <span className="text-xs font-normal text-muted">{hint}</span>}
    </label>
  );
}

function Group({ title, children, open = true }: { title: string; children: ReactNode; open?: boolean }) {
  return (
    <details open={open} className="border-b border-line last:border-b-0">
      <summary className="cursor-pointer select-none px-5 py-3 text-sm font-semibold">{title}</summary>
      <div className="grid grid-cols-2 gap-3 px-5 pb-4">{children}</div>
    </details>
  );
}

function Inputs({ a, set, use, setUse, s }: { a: Assumptions; set: (p: Partial<Assumptions>) => void; use: Use; setUse: (u: Use) => void; s: ScenarioRow }) {
  const d = defaultAssumptions(s);
  return (
    <section className="card xl:sticky xl:top-20">
      <div className="flex items-center justify-between gap-2 border-b border-line px-5 py-4">
        <h2 className="text-lg">Assumptions</h2>
        <select aria-label="How you'd use it" value={use} onChange={(e) => setUse(e.target.value as Use)} className="max-w-[60%]">{USES.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
      </div>
      <Group title="Purchase">
        <Num label="Price" value={a.price} onChange={(v) => set({ price: v })} step={1000} />
        <Num label="Closing costs" kind="pct" value={a.closing_pct} onChange={(v) => set({ closing_pct: v })} hint={money(a.price * a.closing_pct)} />
        <Num label="Inspection & fees" value={a.inspection} onChange={(v) => set({ inspection: v })} />
        <Num label="Renovation" value={a.renovation} onChange={(v) => set({ renovation: v })} step={1000} hint="Added to value and basis" />
        {(use === 'short_term_rental' || use === 'mixed') && <Num label="Furnishing" value={a.furnishing} onChange={(v) => set({ furnishing: v })} step={1000} hint="Depreciated over 5 years" />}
      </Group>
      <Group title="Financing">
        <div className="col-span-2"><Segmented value={a.financing} onChange={(v) => set({ financing: v })} options={[['mortgage', 'Mortgage'], ['cash', 'All cash']]} label="Financing" /></div>
        {a.financing === 'mortgage' && <>
          <Num label="Down payment" kind="pct" value={a.down_pct} onChange={(v) => set({ down_pct: Math.min(1, Math.max(0, v)) })} step={1} hint={money(a.price * a.down_pct)} />
          <Num label="Interest rate" kind="pct" value={a.rate} onChange={(v) => set({ rate: v })} step={0.125} />
          <label className="field"><span>Term</span><select value={a.term_years} onChange={(e) => set({ term_years: Number(e.target.value) })}>{[30, 25, 20, 15, 10].map((y) => <option key={y} value={y}>{y} years</option>)}</select></label>
          <Num label="Points" kind="pct" value={a.points_pct} onChange={(v) => set({ points_pct: v })} step={0.25} hint="Of the loan, paid at closing" />
          <Num label="Interest-only years" kind="years" value={a.interest_only_years} onChange={(v) => set({ interest_only_years: Math.max(0, Math.round(v)) })} />
          {a.down_pct < 0.2 && <Num label="PMI rate" kind="pct" value={a.pmi_rate} onChange={(v) => set({ pmi_rate: v })} step={0.05} hint="Per year, until 78% loan-to-value" />}
        </>}
      </Group>
      <Group title="Carrying costs">
        <Num label="Property tax / yr" value={a.property_tax} onChange={(v) => set({ property_tax: v })} hint={s.annual_property_tax ? `Records: ${money(s.annual_property_tax)} last year` : 'Estimated at 2% of price'} />
        <Num label="Insurance / yr" value={a.insurance} onChange={(v) => set({ insurance: v })} />
        <Num label="HOA / mo" value={a.hoa_monthly} onChange={(v) => set({ hoa_monthly: v })} />
        <Num label="Maintenance" kind="pct" value={a.maintenance_pct} onChange={(v) => set({ maintenance_pct: v })} hint="Of value, per year" />
        <Num label="Utilities / mo" value={a.utilities_monthly} onChange={(v) => set({ utilities_monthly: v })} />
        {isRental(use) && <Num label="Capital reserve" kind="pct" value={a.capex_pct} onChange={(v) => set({ capex_pct: v })} hint="Of rent" />}
      </Group>
      {isRental(use) && <>
        <Group title="Long-term rental" open={use !== 'short_term_rental'}>
          <Num label="Rent / mo" value={a.ltr_rent_monthly} onChange={(v) => set({ ltr_rent_monthly: v })} step={25} />
          <Num label="Vacancy" kind="pct" value={a.ltr_vacancy} onChange={(v) => set({ ltr_vacancy: v })} step={0.5} />
          <Num label="Management" kind="pct" value={a.ltr_management} onChange={(v) => set({ ltr_management: v })} step={0.5} hint="Of collected rent" />
          <Num label="Leasing fee (months)" kind="num" value={a.ltr_leasing_months} onChange={(v) => set({ ltr_leasing_months: v })} step={0.25} hint="Per year" />
          <label className="col-span-2 flex items-center gap-2 text-sm"><input type="checkbox" checked={a.ltr_owner_utilities} onChange={(e) => set({ ltr_owner_utilities: e.target.checked })} /> Owner pays utilities</label>
        </Group>
        <Group title="Short-term rental" open={use === 'short_term_rental'}>
          <Num label="Nightly rate" value={a.str_nightly} onChange={(v) => set({ str_nightly: v })} step={5} />
          <Num label="Occupancy" kind="pct" value={a.str_occupancy} onChange={(v) => set({ str_occupancy: Math.min(1, Math.max(0, v)) })} step={1} />
          <Num label="Average stay (nights)" kind="num" value={a.str_avg_stay} onChange={(v) => set({ str_avg_stay: Math.max(1, v) })} step={0.5} />
          <Num label="Your nights / yr" kind="num" value={a.str_personal_nights} onChange={(v) => set({ str_personal_nights: Math.max(0, Math.min(365, Math.round(v))) })} />
          <Num label="Cleaning fee charged" value={a.str_cleaning_fee} onChange={(v) => set({ str_cleaning_fee: v })} step={5} hint="Per stay" />
          <Num label="Cleaning cost" value={a.str_cleaning_cost} onChange={(v) => set({ str_cleaning_cost: v })} step={5} hint="Per stay" />
          <Num label="Platform fee" kind="pct" value={a.str_platform_fee} onChange={(v) => set({ str_platform_fee: v })} step={0.5} />
          <Num label="Management" kind="pct" value={a.str_management} onChange={(v) => set({ str_management: v })} step={1} hint="Of rent" />
          <Num label="Supplies / mo" value={a.str_supplies_monthly} onChange={(v) => set({ str_supplies_monthly: v })} step={10} />
        </Group>
      </>}
      {isHome(use) && <Group title="Renting instead" open={!isRental(use)}>
        <Num label="Comparable rent / mo" value={a.rent_alternative_monthly} onChange={(v) => set({ rent_alternative_monthly: v })} step={25} />
        <Num label="Investment return" kind="pct" value={a.invest_return} onChange={(v) => set({ invest_return: v })} hint="On cash not put into the house" />
      </Group>}
      <Group title="Growth, hold & taxes" open={false}>
        <Num label="Appreciation" kind="pct" value={a.appreciation} onChange={(v) => set({ appreciation: v })} />
        <Num label="Rent growth" kind="pct" value={a.rent_growth} onChange={(v) => set({ rent_growth: v })} />
        <Num label="Cost inflation" kind="pct" value={a.inflation} onChange={(v) => set({ inflation: v })} />
        <Num label="Hold (years)" kind="years" value={a.hold_years} onChange={(v) => set({ hold_years: Math.max(1, Math.min(40, Math.round(v))) })} />
        <Num label="Selling costs" kind="pct" value={a.selling_pct} onChange={(v) => set({ selling_pct: v })} />
        <Num label="Marginal tax rate" kind="pct" value={a.marginal_rate} onChange={(v) => set({ marginal_rate: v })} hint="Federal + state on rental income" />
        <Num label="Capital-gains rate" kind="pct" value={a.cap_gains_rate} onChange={(v) => set({ cap_gains_rate: v })} />
        <Num label="Land share" kind="pct" value={a.land_share} onChange={(v) => set({ land_share: v })} hint={s.assessed_total ? 'From the assessment' : 'Not depreciable'} />
        {isHome(use) && <label className="col-span-2 flex items-center gap-2 text-sm"><input type="checkbox" checked={a.sec121} onChange={(e) => set({ sec121: e.target.checked })} /> Home-sale exclusion on sale ($500,000 married)</label>}
      </Group>
      <div className="flex justify-end px-5 py-3"><button className="link text-xs" onClick={() => set({ ...d, price: a.price })}>Reset to estimates</button></div>
    </section>
  );
}

function Statement({ title, op, debt, extra }: { title: string; op: Operating; debt: number; extra?: ReactNode }) {
  return (
    <div>
      <p className="text-sm font-semibold">{title}</p>
      <table className="data-table mt-2 text-sm"><tbody>
        <tr><td>Gross income</td><td className="num text-right">{money(op.gross)}</td></tr>
        {op.vacancy > 0.5 && <tr><td className="text-muted">Vacancy</td><td className="num text-right text-muted">−{money(op.vacancy)}</td></tr>}
        {op.lines.map((l) => <tr key={l.label}><td className="text-muted">{l.label}</td><td className="num text-right text-muted">−{money(l.amount)}</td></tr>)}
        <tr className="font-semibold"><td>Net operating income</td><td className="num text-right">{money(op.noi)}</td></tr>
        <tr><td className="text-muted">Mortgage{debt ? ' & PMI' : ''}</td><td className="num text-right text-muted">−{money(debt)}</td></tr>
        <tr className="font-semibold"><td>Cash flow</td><td className={`num text-right ${tone(op.noi - debt)}`}>{money(op.noi - debt)} <span className="text-xs font-normal text-muted">({money((op.noi - debt) / 12)}/mo)</span></td></tr>
      </tbody></table>
      {extra}
    </div>
  );
}

function RentalTab({ a, r, use }: { a: Assumptions; r: Analysis; use: Use }) {
  const debt = r.rows[0] ? r.rows[0].interest + r.rows[0].principal + r.rows[0].pmi : 0;
  const metric = (label: string, l: ReactNode, s: ReactNode, hint?: string) => (
    <tr><td>{label}{hint && <span className="block text-xs text-muted">{hint}</span>}</td><td className="num text-right">{l}</td><td className="num text-right">{s}</td></tr>
  );
  const s1 = r.year1.str;
  return (
    <div className="space-y-6">
      <Card title="Long-term vs. short-term" subtitle="Year 1 before tax, then the whole hold after tax including the sale" pad={false}>
        <div className="table-wrap"><table className="data-table">
          <thead><tr><th /><th className={`text-right ${use !== 'short_term_rental' ? 'text-ink' : ''}`}>Long-term</th><th className={`text-right ${use === 'short_term_rental' ? 'text-ink' : ''}`}>Short-term</th></tr></thead>
          <tbody>
            {metric('Gross income', money(r.year1.ltr.gross), money(s1.gross))}
            {metric('Net operating income', money(r.year1.ltr.noi), money(s1.noi))}
            {metric('Cash flow / mo', <span className={tone(r.ltr.cash_flow)}>{money(r.ltr.cash_flow / 12)}</span>, <span className={tone(r.str.cash_flow)}>{money(r.str.cash_flow / 12)}</span>)}
            {metric('Cap rate', pc(r.ltr.cap_rate), pc(r.str.cap_rate), 'NOI ÷ price')}
            {metric('Cash-on-cash', pc(r.ltr.cash_on_cash), pc(r.str.cash_on_cash), 'Cash flow ÷ cash to close')}
            {metric('Debt coverage', r.ltr.dscr != null ? `${r.ltr.dscr.toFixed(2)}×` : '—', r.str.dscr != null ? `${r.str.dscr.toFixed(2)}×` : '—', 'Lenders usually want 1.2× or more')}
            {metric('Year-1 tax', money(r.rows[0]!.ltr.tax), money(r.rows[0]!.str.tax), 'After depreciation and interest')}
            {metric(`IRR, ${a.hold_years} years`, <span className={tone(r.ltr.irr)}>{pc(r.ltr.irr)}</span>, <span className={tone(r.str.irr)}>{pc(r.str.irr)}</span>, 'After tax, including the sale')}
            {metric(`Total profit, ${a.hold_years} years`, money(r.ltr.total_profit, { compact: true }), money(r.str.total_profit, { compact: true }))}
          </tbody>
        </table></div>
      </Card>
      <Card title="Operating statements" subtitle="Year 1">
        <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
          <Statement title="Long-term rental" op={r.year1.ltr} debt={debt} />
          <Statement title="Short-term rental" op={s1} debt={debt} extra={
            <p className="mt-2 text-xs text-muted">{Math.round(s1.nights ?? 0)} booked nights in {Math.round(s1.stays ?? 0)} stays at {money(s1.adr ?? 0)} a night ({pc(s1.occupancy, 0)} of {365 - a.str_personal_nights} available).
              {r.str.break_even_occupancy != null && ` Breaks even at about ${pc(r.str.break_even_occupancy, 0)} occupancy.`}</p>} />
        </div>
      </Card>
      <Card title="Annual cash flow">
        <ChartFrame title="After-tax cash flow by year" summary="Long-term and short-term after-tax cash flow by year"
          chart={<LineChart labels={r.rows.map((x) => `Y${x.year}`)} series={[{ label: 'Long-term', values: r.rows.map((x) => x.ltr.after_tax), color: '#2f5a7a' }, { label: 'Short-term', values: r.rows.map((x) => x.str.after_tax), color: '#a8823a' }]} height={220} />}
          table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Long-term</th><th className="text-right">Short-term</th></tr></thead>
            <tbody>{r.rows.map((x) => <tr key={x.year}><td>{x.year}</td><td className="num text-right">{money(x.ltr.after_tax)}</td><td className="num text-right">{money(x.str.after_tax)}</td></tr>)}</tbody></table>} />
        <p className="mt-2 text-xs text-muted">Depreciation: {money(r.depreciation.ltr)}/yr long-term (27.5 years on the building, {pc(1 - a.land_share, 0)} of basis); short-term {money(r.depreciation.str)}/yr over {r.depreciation.str_years} years
          {r.depreciation.str_years === 39 ? ' because stays average 7 nights or less' : ''}{a.furnishing ? ` plus furnishing ${money(r.depreciation.furnishing)}/yr for 5 years` : ''}. Short stays with real services or material participation can change the tax treatment; check with a CPA.</p>
      </Card>
    </div>
  );
}

function CostsTab({ a, r }: { a: Assumptions; r: Analysis }) {
  const up = r.upfront;
  const rows: [string, number][] = [['Down payment', up.down], ['Closing costs', up.closing], ['Points', up.points], ['Inspection & fees', up.inspection], ['Renovation', up.renovation], ['Furnishing', up.furnishing]];
  const m = r.monthly;
  const monthly: [string, number][] = [['Principal & interest', m.pi], ['PMI', m.pmi], ['Property tax', m.tax], ['Insurance', m.insurance], ['HOA', m.hoa], ['Maintenance', m.maintenance], ['Utilities', m.utilities]];
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <Card title="Cash to close" subtitle={money(up.total)}>
        <ul className="space-y-2 text-sm">{rows.filter(([, v]) => v > 0.5).map(([l, v]) => (
          <li key={l}><div className="flex justify-between"><span>{l}</span><span className="num">{money(v)}</span></div>
            <div className="mt-1 h-1.5 rounded-full bg-sunken"><div className="h-1.5 rounded-full bg-pine" style={{ width: `${(v / (up.total || 1)) * 100}%` }} /></div></li>
        ))}</ul>
        <p className="mt-3 text-xs text-muted">Closing costs are an estimate ({pc(a.closing_pct, 1)} of price): lender and title fees, recording and any buyer-paid transfer or mansion tax. Ask the lender for a Loan Estimate.</p>
      </Card>
      <Card title="Monthly cost of owning" subtitle={`${money(r.monthly_total)} a month in year 1`}>
        <ul className="space-y-2 text-sm">{monthly.filter(([, v]) => v > 0.5).map(([l, v]) => (
          <li key={l}><div className="flex justify-between"><span>{l}</span><span className="num">{money(v)}</span></div>
            <div className="mt-1 h-1.5 rounded-full bg-sunken"><div className="h-1.5 rounded-full bg-gold" style={{ width: `${(v / (r.monthly_total || 1)) * 100}%` }} /></div></li>
        ))}</ul>
        <p className="mt-3 text-xs text-muted">{a.interest_only_years ? `Interest-only for ${a.interest_only_years} years, then ${money(r.loan.monthly_pi)}/mo. ` : ''}{r.loan.pmi_until_month ? `PMI ends after about ${Math.ceil(r.loan.pmi_until_month / 12)} years. ` : ''}Utilities are what you'd pay living there or running it yourself.</p>
      </Card>
    </div>
  );
}

function FinancingTab({ a, r }: { a: Assumptions; r: Analysis }) {
  const g = paymentGrid(a);
  const totalInterest = r.rows.reduce((s, x) => s + x.interest, 0);
  return (
    <div className="space-y-6">
      <Card title="Loan">
        {a.financing === 'cash' ? <p className="text-sm text-muted">All-cash purchase; no mortgage.</p> : (
          <KeyValue items={[
            ['Loan amount', money(r.loan.amount)], ['Loan-to-value', pc(r.loan.ltv, 0)], ['Rate & term', `${pc(a.rate, 3)} · ${a.term_years} years${a.interest_only_years ? ` (${a.interest_only_years} interest-only)` : ''}`],
            ['Principal & interest', `${money(a.interest_only_years ? r.loan.io_monthly : r.loan.monthly_pi)}/mo`], ['PMI', r.loan.pmi_monthly ? `${money(r.loan.pmi_monthly)}/mo` : 'None (20%+ down)'],
            [`Interest over ${a.hold_years} years`, money(totalInterest)], [`Balance after ${a.hold_years} years`, money(r.rows[r.rows.length - 1]!.balance)],
          ]} />
        )}
      </Card>
      {a.financing === 'mortgage' && <Card title="Payment by down payment and rate" subtitle={`Monthly principal & interest on a ${a.term_years}-year loan at ${money(a.price)}`} pad={false}>
        <div className="table-wrap"><table className="data-table">
          <thead><tr><th>Down</th>{g.rates.map((x) => <th key={x} className={`text-right ${Math.abs(x - a.rate) < 1e-6 ? 'text-ink' : ''}`}>{pc(x, 2)}</th>)}</tr></thead>
          <tbody>{g.downs.map((d, i) => (
            <tr key={d} className={Math.abs(d - a.down_pct) < 1e-6 ? 'bg-pine-tint/40' : ''}><td>{pc(d, 0)} <span className="text-xs text-muted">{money(a.price * d, { compact: true })}</span></td>
              {g.cells[i]!.map((v, j) => <td key={j} className={`num text-right ${Math.abs(g.rates[j]! - a.rate) < 1e-6 && Math.abs(d - a.down_pct) < 1e-6 ? 'font-semibold' : ''}`}>{money(v)}</td>)}</tr>
          ))}</tbody>
        </table></div>
        <p className="px-5 py-3 text-xs text-muted">Below 20% down, add PMI (about {pc(a.pmi_rate, 2)} of the loan a year) until the balance reaches 78% of the price.</p>
      </Card>}
      {a.financing === 'mortgage' && <Card title="Loan balance and equity">
        <ChartFrame title="Balance vs. equity by year" summary="Mortgage balance and equity by year"
          chart={<StackedBarChart labels={r.rows.map((x) => `Y${x.year}`)} series={[{ label: 'Equity', values: r.rows.map((x) => x.equity), color: '#2f6b4f' }, { label: 'Loan balance', values: r.rows.map((x) => x.balance), color: '#c9b48a' }]} height={220} />}
          table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Interest</th><th className="text-right">Principal</th><th className="text-right">Balance</th><th className="text-right">Equity</th></tr></thead>
            <tbody>{r.rows.map((x) => <tr key={x.year}><td>{x.year}</td><td className="num text-right">{money(x.interest)}</td><td className="num text-right">{money(x.principal)}</td><td className="num text-right">{money(x.balance)}</td><td className="num text-right">{money(x.equity)}</td></tr>)}</tbody></table>} />
      </Card>}
    </div>
  );
}

function ProjectionTab({ a, r, use }: { a: Assumptions; r: Analysis; use: Use }) {
  const k = use === 'short_term_rental' ? 'str' : 'ltr';
  const rental = isRental(use);
  const ex = rental ? r.exits[k] : r.exits.personal;
  return (
    <div className="space-y-6">
      <Card title={`Selling after ${a.hold_years} years`}>
        <KeyValue items={[
          ['Sale price', money(ex.value)], ['Selling costs', `−${money(ex.selling)}`], ['Mortgage payoff', `−${money(ex.balance)}`], ['Net proceeds', money(ex.proceeds)],
          ['Taxable gain', money(Math.max(0, ex.gain))], ...(ex.recapture > 0.5 ? [['Depreciation recapture', money(ex.recapture)] as [string, string]] : []), ['Estimated tax on sale', money(ex.tax)], ['After tax', money(ex.after_tax)],
        ]} />
      </Card>
      <Card title="Year by year" pad={false}>
        <div className="table-wrap"><table className="data-table">
          <thead><tr><th>Year</th><th className="text-right">Value</th><th className="text-right">Loan</th><th className="text-right">Equity</th>
            {rental ? <><th className="text-right">NOI</th><th className="text-right">Cash flow</th><th className="text-right">Tax</th><th className="text-right">After tax</th></> : <><th className="text-right">Owner cost</th><th className="text-right">Rent instead</th></>}</tr></thead>
          <tbody>{r.rows.map((x) => (
            <tr key={x.year}><td>{x.year}</td><td className="num text-right">{money(x.value, { compact: true })}</td><td className="num text-right">{money(x.balance, { compact: true })}</td><td className="num text-right">{money(x.equity, { compact: true })}</td>
              {rental ? <><td className="num text-right">{money(x[k].noi)}</td><td className={`num text-right ${tone(x[k].cash_flow)}`}>{money(x[k].cash_flow)}</td><td className="num text-right">{money(x[k].tax)}</td><td className={`num text-right ${tone(x[k].after_tax)}`}>{money(x[k].after_tax)}</td></>
                : <><td className="num text-right">{money(x.owner_cost)}</td><td className="num text-right">{money(x.rent_alternative)}</td></>}</tr>
          ))}</tbody>
        </table></div>
      </Card>
    </div>
  );
}

function RentTab({ a, r }: { a: Assumptions; r: Analysis }) {
  const last = r.compare[r.compare.length - 1]!;
  return (
    <Card title="Buy vs. rent" subtitle={r.break_even_year ? `Owning comes out ahead from year ${r.break_even_year}` : `Renting stays ahead for all ${a.hold_years} years at these assumptions`}>
      <ChartFrame title="Net worth from this decision" summary="Owner's home equity after selling costs vs. renter's invested savings"
        chart={<LineChart labels={r.compare.map((x) => `Y${x.year}`)} series={[{ label: 'Buy: equity after selling costs', values: r.compare.map((x) => x.owner_net_worth), color: '#2f6b4f' }, { label: 'Rent: cash invested instead', values: r.compare.map((x) => x.renter_net_worth), color: '#a8823a', dashed: true }]} height={240} />}
        table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Buy</th><th className="text-right">Rent</th><th className="text-right">Paid to own</th><th className="text-right">Paid in rent</th></tr></thead>
          <tbody>{r.compare.map((x) => <tr key={x.year}><td>{x.year}</td><td className="num text-right">{money(x.owner_net_worth)}</td><td className="num text-right">{money(x.renter_net_worth)}</td><td className="num text-right">{money(x.own_paid)}</td><td className="num text-right">{money(x.rent_paid)}</td></tr>)}</tbody></table>} />
      <p className="mt-2 text-sm">After {a.hold_years} years: buying leaves <strong>{money(last.owner_net_worth, { compact: true })}</strong> in equity after selling costs; renting and investing the {money(r.upfront.total, { compact: true })} up front (plus any monthly savings) at {pc(a.invest_return)} grows to <strong>{money(last.renter_net_worth, { compact: true })}</strong>.</p>
      <p className="mt-1 text-xs text-muted">Compares only what differs: mortgage, tax, insurance, HOA and maintenance against rent. Utilities are left out of both. Tax on investment gains and deductions for mortgage interest aren't modeled.</p>
    </Card>
  );
}

interface Comps { status: string; message?: string; value?: string; low?: string; high?: string; method: string; comps: { location: string; sale_date: string; sale_price: string; assessed_total: string; distance_m: number | null; year_built: number | null }[] }

function RecordsTab({ s }: { s: ScenarioRow }) {
  const comps = useWsQuery<Comps>(['scenario-comps', s.id], `property-scenarios/${s.id}/comps`, { retry: false, enabled: !!s.assessed_total && !!s.latitude });
  return (
    <div className="space-y-6">
      <Card title="Property & public records" subtitle={s.records_source ? `${s.records_source}${s.records_refreshed_at ? ` · ${date(String(s.records_refreshed_at).slice(0, 10))}` : ''}` : 'No public records yet'}>
        <KeyValue items={[
          ['Address', (s.normalized_address as string) ?? ([s.address_line, s.city, s.state, s.postal_code].filter(Boolean).join(', ') || '—')],
          ['Municipality', [s.municipality, s.county ? `${s.county} County` : null].filter(Boolean).join(' · ') || '—'],
          ['Block / lot', s.block ? `${s.block} / ${s.lot}${s.qualifier ? ` (${s.qualifier})` : ''}` : '—'],
          ['Year built', s.year_built ? String(s.year_built) : '—'], ['Living area', s.living_area_sqft ? `${Number(s.living_area_sqft).toLocaleString()} sq ft` : '—'],
          ['Beds / baths', s.bedrooms ? `${Number(s.bedrooms)} / ${Number(s.bathrooms ?? 0)}` : '—'], ['Lot', s.lot_acres ? `${Number(s.lot_acres)} acres` : '—'],
          ['Assessed (land + improvements)', s.assessed_total ? `${money(s.assessed_total)} (${money(s.assessed_land)} + ${money(s.assessed_improvement as string | null)})` : '—'],
          ['Property tax, last year', s.annual_property_tax ? money(s.annual_property_tax) : '—'],
          ['Last sale', s.last_sale_price ? `${money(s.last_sale_price)} on ${date(s.last_sale_date as string)}` : '—'],
          ['Value estimate', s.estimated_value ? `${money(s.estimated_value)}${s.estimate_source ? ` (${s.estimate_source})` : ''}` : '—'],
          ['Listing', s.listing_url ? <a className="link" href={String(s.listing_url)} target="_blank" rel="noreferrer noopener">Open listing ↗</a> : '—'],
        ]} />
        {s.assessed_total && s.annual_property_tax && <p className="mt-3 text-xs text-muted">Effective tax rate on the assessment: {pc(Number(s.annual_property_tax) / Number(s.assessed_total), 2)}. New Jersey doesn't reassess on sale, but a town-wide revaluation can move it.</p>}
      </Card>
      <Card title="Comparable sales" subtitle="Recent sales of similar nearby parcels from the public tax list">
        {!s.assessed_total || !s.latitude ? <p className="text-sm text-muted">Look up public records first.</p> : comps.isLoading ? <p className="text-sm text-muted">Searching…</p>
          : !comps.data ? <p className="text-sm text-muted">Comparable sales aren't available.</p> : (
            <>
              {comps.data.status === 'ok' ? <p className="text-sm">Indicated value <strong>{money(comps.data.value)}</strong> (range {money(comps.data.low)} – {money(comps.data.high)}).</p> : <p className="text-sm text-muted">{comps.data.message}</p>}
              {comps.data.comps.length > 0 && <div className="table-wrap mt-3"><table className="data-table text-sm">
                <thead><tr><th>Address</th><th>Sold</th><th className="text-right">Price</th><th className="text-right">Assessed</th><th className="text-right">Built</th><th className="text-right">Distance</th></tr></thead>
                <tbody>{comps.data.comps.map((c) => <tr key={c.location + c.sale_date}><td>{c.location}</td><td>{date(c.sale_date)}</td><td className="num text-right">{money(c.sale_price)}</td><td className="num text-right">{money(c.assessed_total)}</td><td className="num text-right">{c.year_built ?? '—'}</td><td className="num text-right">{c.distance_m != null ? `${(c.distance_m / 1609).toFixed(1)} mi` : '—'}</td></tr>)}</tbody>
              </table></div>}
              <p className="mt-2 text-xs text-muted">{comps.data.method}</p>
            </>
          )}
      </Card>
    </div>
  );
}

function RecordsDialog({ s, onClose }: { s: ScenarioRow; onClose: () => void }) {
  const [res, setRes] = useState<{ r: LookupResult; q: Record<string, string> } | null>(null);
  const [pin, setPin] = useState<string | null>((s.parcel_pin as string) ?? null);
  const apply = useCommand<Record<string, unknown>, { updated_fields: string[] }>(`property-scenarios/${s.id}/public-records`);
  const initial = [s.address_line, s.city, s.state, s.postal_code].filter(Boolean).join(', ');
  return (
    <Dialog open onClose={onClose} title="Public records" wide>
      <div className="space-y-6">
        {apply.data ? (<><Notice tone="success">Updated {apply.data.updated_fields.length} fields from public records.</Notice><div className="flex justify-end"><button className="btn-primary" onClick={onClose}>Done</button></div></>) : (
          <>
            <LookupForm initial={initial} onResult={(r, q) => { setRes({ r, q }); setPin((p) => (p && r.parcels.some((x) => x.pin === p) ? p : r.parcels[0]?.pin ?? null)); }} />
            {res && (<>
              <LookupResults r={res.r} pin={pin} onPin={setPin} />
              <FormError error={apply.error} />
              <div className="flex justify-end gap-2"><button className="btn-secondary" onClick={onClose}>Cancel</button>
                <button className="btn-primary" disabled={apply.isPending} onClick={() => apply.mutate({ ...res.q, pin })}>Apply to scenario</button></div>
            </>)}
          </>
        )}
      </div>
    </Dialog>
  );
}

function PurchaseDialog({ s, a, r, onClose, onDone }: { s: ScenarioRow; a: Assumptions; r: Analysis; onClose: () => void; onDone: (id: string) => void }) {
  const [v, setV] = useState({ acquired_on: new Date().toISOString().slice(0, 10), purchase_price: String(Math.round(a.price)), closing_costs: String(Math.round(r.upfront.closing + r.upfront.points)) });
  const buy = useCommand<Record<string, unknown>, { property_id: string }>(`property-scenarios/${s.id}/purchase`);
  return (
    <Dialog open onClose={onClose} title="Mark as purchased">
      <div className="space-y-4">
        <p className="text-sm text-ink-soft">Creates <strong>{s.name}</strong> under Real estate as a {useLabel(s.use).toLowerCase()} you own, with its address and public-record details, and links this scenario to it. Add the mortgage on Debts afterwards.</p>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <label className="field"><span>Closed on</span><input type="date" value={v.acquired_on} max={new Date().toISOString().slice(0, 10)} onChange={(e) => setV({ ...v, acquired_on: e.target.value })} /></label>
          <label className="field"><span>Purchase price</span><input inputMode="decimal" value={v.purchase_price} onChange={(e) => setV({ ...v, purchase_price: e.target.value.replace(/[^0-9.]/g, '') })} /></label>
          <label className="field"><span>Closing costs</span><input inputMode="decimal" value={v.closing_costs} onChange={(e) => setV({ ...v, closing_costs: e.target.value.replace(/[^0-9.]/g, '') })} /></label>
        </div>
        <FormError error={buy.error} />
        <div className="flex justify-end gap-2"><button className="btn-secondary" onClick={onClose}>Cancel</button>
          <button className="btn-primary" disabled={buy.isPending} onClick={() => buy.mutate({ acquired_on: v.acquired_on, purchase_price: Number(v.purchase_price), closing_costs: v.closing_costs ? Number(v.closing_costs) : undefined }, { onSuccess: (d) => onDone(d.property_id) })}>
            {buy.isPending ? 'Creating…' : 'Create the property'}</button></div>
      </div>
    </Dialog>
  );
}

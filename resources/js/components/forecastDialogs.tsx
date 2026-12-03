import { useState, type ReactNode } from 'react';
import { DecimalInput, Dialog, Money } from './ui';
import { CLASS_LABEL, DEFAULT_GROWTH, DEFAULT_ORDER, EVENT_GROUPS, EVENT_META, PRESETS, eventYear, initialConfig, newEvent, presetEvent, type AccountSettings, type DebtSettings, type EventType, type ForecastConfig,
  type ForecastEvent, type Growth, type IncomeSource, type Seed, type SeedGrant, type When, type WithdrawCls } from '../lib/forecast';
import { date, humanize, money, num } from '../lib/format';
import { projectPolicy, surrenderIn } from '../lib/cashValue';
import { Combobox, type PickOption } from './refPicker';

const Field = ({ label, children, hint }: { label: string; children: ReactNode; hint?: string }) => (
  <label className="field"><span>{label}</span>{children}{hint && <small className="text-xs text-muted">{hint}</small>}</label>
);
/** A grant as a picker option: company and type, with vested/unvested units, next vest, strike and expiry. */
function grantOption(g: SeedGrant): PickOption {
  const unvested = g.tranches.reduce((t, z) => t + z.units, 0);
  const next = [...g.tranches].sort((a, b) => a.date.localeCompare(b.date))[0];
  const type = g.type.length <= 4 ? g.type.toUpperCase() : humanize(g.type);
  return { id: g.id, title: `${g.company} ${type}`, subtitle: [`${num(g.vested_unexercised, 0)} vested`, unvested ? `${num(unvested, 0)} unvested` : null,
    next ? `next vest ${date(next.date)}` : null, g.strike ? `strike ${money(g.strike, { cents: true })}` : null, g.expiration_date ? `expires ${date(g.expiration_date)}` : null].filter(Boolean).join(' · ') };
}
const NumIn = ({ value, onChange, suffix }: { value: number | undefined | null; onChange: (v: number | undefined) => void; suffix?: string }) => (
  <div className="flex items-center gap-1"><DecimalInput className="w-full" value={value} onChange={onChange} />{suffix && <span className="text-xs text-muted">{suffix}</span>}</div>
);
const Pct = ({ value, onChange }: { value: number | undefined; onChange: (v: number | undefined) => void }) => (
  <NumIn value={value == null ? undefined : Math.round(value * 10000) / 100} onChange={(v) => onChange(v == null ? undefined : v / 100)} suffix="%" />
);

export function GrowthIn({ value, onChange }: { value: Growth | undefined; onChange: (g: Growth) => void }) {
  const g = value ?? { mode: 'inflation' };
  return (
    <div className="grid grid-cols-2 gap-2">
      <Field label="Change over time">
        <select value={g.mode} onChange={(e) => onChange({ ...g, mode: e.target.value as Growth['mode'] })}>
          <option value="inflation">Match inflation</option><option value="increase">Increase at % per year</option><option value="decrease">Decrease at % per year</option><option value="fixed">Doesn't change</option>
        </select>
      </Field>
      {(g.mode === 'increase' || g.mode === 'decrease') && <Field label="Rate"><Pct value={g.rate} onChange={(rate) => onChange({ ...g, rate })} /></Field>}
    </div>
  );
}

function WhenIn({ seed, value, onChange, people }: { seed: Seed; value: When; onChange: (w: When) => void; people: string[] }) {
  const byAge = value.age != null;
  return (
    <div className="grid grid-cols-3 gap-2">
      <Field label="When"><select value={byAge ? 'age' : 'year'} onChange={(e) => onChange(e.target.value === 'age' ? { age: eventYear(seed, value) - Number((seed.people.find((p) => p.id === (value.owner ?? people[0]))?.birth_date ?? '1980').slice(0, 4)), owner: value.owner ?? people[0] } : { year: eventYear(seed, value) })}>
        <option value="year">In year</option><option value="age">At age</option></select></Field>
      {byAge ? <>
        <Field label="Whose age"><select value={value.owner ?? ''} onChange={(e) => onChange({ ...value, owner: e.target.value })}>{people.map((pid) => <option key={pid} value={pid}>{seed.people.find((p) => p.id === pid)?.name}</option>)}</select></Field>
        <Field label="Age"><NumIn value={value.age} onChange={(age) => onChange({ ...value, age: age ?? 0 })} /></Field>
      </> : <Field label="Year"><NumIn value={value.year} onChange={(year) => onChange({ year: year ?? seed.year })} /></Field>}
    </div>
  );
}

const PersonSel = ({ seed, people, value, onChange }: { seed: Seed; people: string[]; value: string; onChange: (v: string) => void }) => (
  <Field label="Who"><select value={value} onChange={(e) => onChange(e.target.value)}>{people.map((pid) => <option key={pid} value={pid}>{seed.people.find((p) => p.id === pid)?.name}</option>)}</select></Field>
);

/** Add or edit a life event. */
export function EventDialog({ seed, config, event, onSave, onDelete, onClose }: { seed: Seed; config: ForecastConfig; event: ForecastEvent; onSave: (e: ForecastEvent) => void; onDelete?: () => void; onClose: () => void }) {
  const [e, setE] = useState<ForecastEvent>(event);
  const [picked, setPicked] = useState<string | null>(null);
  const set = (patch: Partial<ForecastEvent>) => setE((x) => ({ ...x, ...patch }) as ForecastEvent);
  const ppl = config.participants;
  const meta = EVENT_META[e.type];
  const isNew = !config.events.some((x) => x.id === e.id);
  return (
    <Dialog open onClose={onClose} title={`${isNew ? 'Add' : 'Edit'} event: ${meta.label}`} wide>
      <form className="space-y-4 px-6 py-4" onSubmit={(ev) => { ev.preventDefault(); onSave(e); }}>
        {isNew && (
          <div className="space-y-2 rounded-xl bg-sunken p-3">
            {EVENT_GROUPS.map((g) => {
              const types = (Object.keys(EVENT_META) as EventType[]).filter((t) => EVENT_META[t].group === g && t !== 'end_of_plan');
              const presets = PRESETS.filter((p) => p.group === g);
              return (
                <div key={g} className="flex flex-wrap items-center gap-1.5">
                  <span className="w-32 shrink-0 text-xs font-medium text-ink-soft">{g}</span>
                  {types.map((t) => (
                    <button key={t} type="button" className={`rounded-full border px-2.5 py-0.5 text-xs ${t === e.type && !picked ? 'border-pine bg-pine text-white' : 'border-line bg-surface'}`}
                      onClick={() => { setPicked(null); setE({ ...newEvent(seed, t, eventYear(seed, (e as { when?: When }).when), ppl[0]), id: e.id }); }}>{EVENT_META[t].icon} {EVENT_META[t].label}</button>
                  ))}
                  {presets.map((p) => (
                    <button key={p.key} type="button" className={`rounded-full border border-dashed px-2.5 py-0.5 text-xs ${picked === p.key ? 'border-pine bg-pine text-white' : 'border-line bg-surface'}`}
                      onClick={() => { setPicked(p.key); setE({ ...presetEvent(seed, p.key, eventYear(seed, (e as { when?: When }).when), ppl[0]), id: e.id }); }}>{p.label}</button>
                  ))}
                </div>
              );
            })}
          </div>
        )}
        <p className="text-xs text-muted">{meta.hint}. Amounts are in today's dollars and grow with inflation to the year they happen.</p>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <Field label="Name"><input value={e.name ?? ''} placeholder={meta.label} onChange={(x) => set({ name: x.target.value })} /></Field>
          <Field label="Color"><input type="color" value={e.color ?? meta.color} onChange={(x) => set({ color: x.target.value })} /></Field>
        </div>
        {e.type === 'retire' && <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <PersonSel seed={seed} people={ppl} value={e.owner} onChange={(owner) => set({ owner })} />
          <Field label="Retire at age"><NumIn value={e.age} onChange={(age) => set({ age: age ?? 65 })} /></Field>
          <Field label="Income that stops" hint="Below 100% models part-time work"><NumIn value={e.income_reduction} onChange={(v) => set({ income_reduction: v ?? 100 })} suffix="%" /></Field>
          <Field label="Spending in retirement" hint="% of today's living expenses"><NumIn value={e.expense_pct} onChange={(v) => set({ expense_pct: v ?? 100 })} suffix="%" /></Field>
          <Field label="Added yearly costs" hint="Travel, healthcare before Medicare, hobbies"><NumIn value={e.extra_expenses} onChange={(v) => set({ extra_expenses: v ?? 0 })} /></Field>
          <GrowthIn value={e.growth} onChange={(growth) => set({ growth })} />
        </div>}
        {e.type === 'social_security' && <SsFields seed={seed} e={e} set={set} people={ppl} />}
        {e.type === 'end_of_plan' && <div className="grid grid-cols-2 gap-3">
          <PersonSel seed={seed} people={ppl} value={e.owner} onChange={(owner) => set({ owner })} />
          <Field label="Plan to age" hint="Plan longer than average: 92-95 is common"><NumIn value={e.age} onChange={(age) => set({ age: age ?? 90 })} /></Field></div>}
        {(e.type === 'income' || e.type === 'expense') && <div className="space-y-3">
          <WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
            <Field label={e.recurring ? 'Amount per occurrence' : 'Amount'}><NumIn value={e.amount} onChange={(v) => set({ amount: v ?? 0 })} /></Field>
            <Field label="Repeats"><select value={e.recurring ? 'yes' : 'no'} onChange={(x) => set({ recurring: x.target.value === 'yes' })}><option value="no">One time</option><option value="yes">Recurring</option></select></Field>
            {e.recurring && <><Field label="Every (years)"><NumIn value={e.every ?? 1} onChange={(v) => set({ every: v ?? 1 })} /></Field>
              <Field label="Through year (optional)"><NumIn value={e.end_year ?? undefined} onChange={(v) => set({ end_year: v ?? null })} /></Field></>}
          </div>
          {e.recurring && <GrowthIn value={e.growth} onChange={(growth) => set({ growth })} />}
          {e.type === 'income' && <div className="grid grid-cols-2 gap-3">
            <Field label="Belongs to"><select value={e.owner ?? ''} onChange={(x) => set({ owner: x.target.value || null })}><option value="">Household</option>{ppl.map((pid) => <option key={pid} value={pid}>{seed.people.find((p) => p.id === pid)?.name}</option>)}</select></Field>
            {e.owner && <label className="flex items-center gap-2 pt-6 text-sm"><input type="checkbox" checked={e.ends_at_retirement !== false} onChange={(x) => set({ ends_at_retirement: x.target.checked })} /> Ends when they retire</label>}
          </div>}
        </div>}
        {e.type === 'windfall' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3"><Field label="Amount"><NumIn value={e.amount} onChange={(v) => set({ amount: v ?? 0 })} /></Field>
            <Field label="Tax on it" hint="0% for an inheritance; ~40% for a bonus"><Pct value={e.tax_rate} onChange={(v) => set({ tax_rate: v ?? 0 })} /></Field>
            <Field label="Goes into"><select value={e.account_id ?? ''} onChange={(x) => set({ account_id: x.target.value || null })}><option value="">Cash flow (Extra Savings or splits)</option>
              {seed.accounts.filter((a) => config.accounts[a.id]?.include ?? a.default_include).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select></Field></div></div>}
        {(e.type === 'buy_home' || e.type === 'buy_rental') && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Field label="Home price"><NumIn value={e.price} onChange={(v) => set({ price: v ?? 0 })} /></Field>
            <Field label="How"><select value={e.finance ? 'finance' : 'cash'} onChange={(x) => set({ finance: x.target.value === 'finance' })}><option value="finance">Finance</option><option value="cash">Pay cash</option></select></Field>
            {e.finance && <><Field label="Down payment"><NumIn value={e.down_pct} onChange={(v) => set({ down_pct: v ?? 20 })} suffix="%" /></Field>
              <Field label="Term (years)"><NumIn value={e.term} onChange={(v) => set({ term: v ?? 30 })} /></Field>
              <Field label="Mortgage rate"><Pct value={e.rate} onChange={(v) => set({ rate: v ?? 0.065 })} /></Field>
              {e.down_pct < 20 && <Field label="PMI (% of loan / yr)"><NumIn value={e.pmi_pct} onChange={(v) => set({ pmi_pct: v ?? 1 })} suffix="%" /></Field>}</>}
            <Field label="Property tax (% of value)"><NumIn value={e.tax_pct} onChange={(v) => set({ tax_pct: v ?? 1 })} suffix="%" /></Field>
            <Field label="Insurance (% of value)"><NumIn value={e.insurance_pct} onChange={(v) => set({ insurance_pct: v ?? 0.5 })} suffix="%" /></Field>
            <Field label="Maintenance (% of value)"><NumIn value={e.maintenance_pct} onChange={(v) => set({ maintenance_pct: v ?? 1 })} suffix="%" /></Field>
            <Field label="Appreciation"><Pct value={e.appreciation} onChange={(v) => set({ appreciation: v ?? 0.03 })} /></Field>
          </div>
          {e.finance && <p className="text-xs text-muted">Monthly principal and interest: {money(mortgagePayment(e.price * (1 - e.down_pct / 100), e.rate, e.term))} (today's dollars at purchase).</p>}
          {e.type === 'buy_rental' && <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Field label="Monthly rent"><NumIn value={e.rent_monthly} onChange={(v) => set({ rent_monthly: v ?? 0 })} /></Field>
            <Field label="Vacancy"><NumIn value={e.vacancy_pct} onChange={(v) => set({ vacancy_pct: v ?? 0 })} suffix="%" /></Field>
            <Field label="Management & repairs" hint="% of rent"><NumIn value={e.rent_costs_pct} onChange={(v) => set({ rent_costs_pct: v ?? 0 })} suffix="%" /></Field>
            <GrowthIn value={e.rent_growth} onChange={(rent_growth) => set({ rent_growth })} />
          </div>}
        </div>}
        {e.type === 'have_kid' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-3 gap-3"><Field label="Yearly costs"><NumIn value={e.yearly} onChange={(v) => set({ yearly: v ?? 0 })} /></Field>
            <Field label="Years of costs"><NumIn value={e.years} onChange={(v) => set({ years: v ?? 13 })} /></Field>
            <Field label="Upfront costs"><NumIn value={e.upfront} onChange={(v) => set({ upfront: v ?? 0 })} /></Field></div>
          <GrowthIn value={e.growth} onChange={(growth) => set({ growth })} /></div>}
        {e.type === 'college' && <div className="space-y-3">
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Field label="For"><select value={e.child_id ?? ''} onChange={(x) => { const kid = x.target.value || null; set({ child_id: kid, when: kid ? { owner: kid, age: 18 } : { year: eventYear(seed, e.when) } }); }}>
              <option value="">Someone else / not set</option>{seed.people.filter((p) => !p.adult && p.birth_date).map((p) => <option key={p.id} value={p.id}>{p.name} ({p.age})</option>)}</select></Field>
          </div>
          <WhenIn seed={seed} people={e.child_id ? [e.child_id, ...ppl] : ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4"><Field label="Yearly cost" hint="Public in-state ~$30k; private ~$85k"><NumIn value={e.yearly} onChange={(v) => set({ yearly: v ?? 0 })} /></Field>
            <Field label="Years"><NumIn value={e.years} onChange={(v) => set({ years: v ?? 4 })} /></Field>
            <Field label="Scholarships & aid"><NumIn value={e.aid_pct} onChange={(v) => set({ aid_pct: v ?? 0 })} suffix="%" /></Field>
            <Field label="Pay from first"><select value={e.account_id ?? ''} onChange={(x) => set({ account_id: x.target.value || null })}><option value="">Household cash flow</option>
              {seed.accounts.filter((a) => a.class === 'education' || a.kind === '529').map((a) => <option key={a.id} value={a.id}>{a.name} ({money(a.balance)})</option>)}</select></Field></div>
          <GrowthIn value={e.growth} onChange={(growth) => set({ growth })} />
          <p className="text-xs text-muted">Tuition has risen faster than general inflation; 5% a year is a common assumption.</p></div>}
        {e.type === 'new_job' && <div className="space-y-3">
          <div className="grid grid-cols-2 gap-3"><PersonSel seed={seed} people={ppl} value={e.owner} onChange={(owner) => set({ owner })} /></div>
          <WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-3 gap-3"><Field label="Yearly take-home"><NumIn value={e.take_home} onChange={(v) => set({ take_home: v ?? 0 })} /></Field>
            <Field label="Signing bonus (after tax)"><NumIn value={e.signing_bonus} onChange={(v) => set({ signing_bonus: v ?? 0 })} /></Field>
            <Field label="Current pay that stops"><NumIn value={e.reduction} onChange={(v) => set({ reduction: v ?? 100 })} suffix="%" /></Field></div>
          <GrowthIn value={e.growth} onChange={(growth) => set({ growth })} /></div>}
        {e.type === 'career_break' && <div className="space-y-3">
          <div className="grid grid-cols-2 gap-3"><PersonSel seed={seed} people={ppl} value={e.owner} onChange={(owner) => set({ owner })} /></div>
          <div className="grid grid-cols-2 gap-3"><Field label="Starts (year)"><NumIn value={eventYear(seed, e.start, e.owner)} onChange={(v) => set({ start: { year: v ?? seed.year } })} /></Field>
            <Field label="Back at work (year)"><NumIn value={eventYear(seed, e.end, e.owner)} onChange={(v) => set({ end: { year: v ?? seed.year + 1 } })} /></Field>
            <Field label="Income that stops" hint="25% ≈ 3 months off"><NumIn value={e.income_reduction} onChange={(v) => set({ income_reduction: v ?? 100 })} suffix="%" /></Field>
            <Field label="Spending during the break"><NumIn value={e.expense_pct} onChange={(v) => set({ expense_pct: v ?? 100 })} suffix="%" /></Field></div>
          <p className="text-xs text-muted">Paycheck contributions pause during the break.</p></div>}
        {e.type === 'sell_property' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <Field label="Property"><select value={e.property_id} onChange={(x) => set({ property_id: x.target.value })}>
              {[...seed.property.filter((p) => p.class === 'real_estate').map((p) => ({ id: p.id, name: `${p.name} (${money(p.balance, { compact: true })})` })),
                ...config.events.filter((x) => x.type === 'buy_home' || x.type === 'buy_rental').map((x) => ({ id: x.id, name: x.name || EVENT_META[x.type].label }))].map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
            <Field label="Selling costs" hint="Agent, transfer tax, closing"><NumIn value={e.selling_cost_pct} onChange={(v) => set({ selling_cost_pct: v ?? 6 })} suffix="%" /></Field>
            <Field label="Buy a replacement for" hint="Cash purchase; 0 for none (downsizing or renting)"><NumIn value={e.replace_price ?? 0} onChange={(v) => set({ replace_price: v ?? 0 })} /></Field>
            <Field label="Yearly spending change after" hint="Negative when costs go down"><NumIn value={e.expense_change} onChange={(v) => set({ expense_change: v ?? 0 })} /></Field>
            <Field label="Yearly income change after" hint="Negative for lost rent"><NumIn value={e.income_change ?? 0} onChange={(v) => set({ income_change: v ?? 0 })} /></Field>
          </div>
          <fieldset className="rounded-lg border border-line p-3"><legend className="px-1 text-sm font-medium">Capital-gains tax</legend>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={e.tax !== false} onChange={(x) => set({ tax: x.target.checked })} /> Estimate tax on the gain</label>
            {e.tax !== false && <div className="mt-2 grid grid-cols-2 gap-3">
              <Field label="Capital-gains rate" hint="Federal 15-20% plus state"><Pct value={e.gains_rate ?? 0.15} onChange={(v) => set({ gains_rate: v ?? 0.15 })} /></Field>
              <Field label="Depreciation recapture rate" hint="Rentals: 25% federal"><Pct value={e.recapture_rate ?? 0.25} onChange={(v) => set({ recapture_rate: v ?? 0.25 })} /></Field></div>}
            <p className="mt-1 text-xs text-muted">{saleNote(seed, e.property_id)}</p>
          </fieldset>
          <p className="text-xs text-muted">Proceeds are the projected value less selling costs and any mortgage on it; taxes and insurance paid through the mortgage stop.</p></div>}
        {e.type === 'pension' && <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <PersonSel seed={seed} people={ppl} value={e.owner} onChange={(owner) => set({ owner })} />
          <Field label="Starts at age"><NumIn value={e.start_age} onChange={(v) => set({ start_age: v ?? 65 })} /></Field>
          <Field label="Yearly amount (today's $)"><NumIn value={e.annual} onChange={(v) => set({ annual: v ?? 0 })} /></Field>
          <Field label="Cost-of-living raise" hint="0% if fixed"><Pct value={e.cola} onChange={(v) => set({ cola: v ?? 0 })} /></Field>
          <Field label="Survivor keeps"><NumIn value={e.survivor_pct} onChange={(v) => set({ survivor_pct: v ?? 0 })} suffix="%" /></Field>
          <Field label="Tax on it"><Pct value={e.tax_rate} onChange={(v) => set({ tax_rate: v ?? 0 })} /></Field></div>}
        {e.type === 'healthcare' && <div className="space-y-3"><div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <PersonSel seed={seed} people={ppl} value={e.owner} onChange={(owner) => set({ owner })} />
          <Field label="Starts"><select value={e.from_retirement ? 'retire' : 'year'} onChange={(x) => set({ from_retirement: x.target.value === 'retire', when: { year: seed.year } })}><option value="retire">When they retire</option><option value="year">In a year</option></select></Field>
          {!e.from_retirement && <Field label="Year"><NumIn value={eventYear(seed, e.when)} onChange={(v) => set({ when: { year: v ?? seed.year } })} /></Field>}
          <Field label="Until age" hint="Medicare starts at 65"><NumIn value={e.until_age} onChange={(v) => set({ until_age: v ?? 65 })} /></Field>
          <Field label="Yearly premiums and costs" hint="Today's dollars"><NumIn value={e.yearly} onChange={(v) => set({ yearly: v ?? 0 })} /></Field></div>
          <GrowthIn value={e.growth} onChange={(growth) => set({ growth })} /></div>}
        {e.type === 'long_term_care' && <div className="space-y-3"><div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
          <PersonSel seed={seed} people={ppl} value={e.owner} onChange={(owner) => set({ owner })} />
          <Field label="Starting at age"><NumIn value={e.age} onChange={(v) => set({ age: v ?? 85 })} /></Field>
          <Field label="Years" hint="About 3 on average"><NumIn value={e.years} onChange={(v) => set({ years: v ?? 3 })} /></Field>
          <Field label="Yearly cost" hint="Assisted living ~$70k; nursing home ~$110k"><NumIn value={e.yearly} onChange={(v) => set({ yearly: v ?? 0 })} /></Field></div>
          <GrowthIn value={e.growth} onChange={(growth) => set({ growth })} /></div>}
        {e.type === 'buy_car' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Field label="Price"><NumIn value={e.price} onChange={(v) => set({ price: v ?? 0 })} /></Field>
            <Field label="How"><select value={e.finance ? 'finance' : 'cash'} onChange={(x) => set({ finance: x.target.value === 'finance' })}><option value="finance">Finance</option><option value="cash">Pay cash</option></select></Field>
            {e.finance && <><Field label="Down payment"><NumIn value={e.down_pct} onChange={(v) => set({ down_pct: v ?? 20 })} suffix="%" /></Field>
              <Field label="Loan rate"><Pct value={e.rate} onChange={(v) => set({ rate: v ?? 0.065 })} /></Field>
              <Field label="Term (years)"><NumIn value={e.term} onChange={(v) => set({ term: v ?? 5 })} /></Field></>}
            <Field label="Replace every (years)" hint="0 for once; the old car is traded in"><NumIn value={e.replace_every} onChange={(v) => set({ replace_every: v ?? 0 })} /></Field>
            <Field label="Loses value per year"><Pct value={e.depreciation} onChange={(v) => set({ depreciation: v ?? 0.15 })} /></Field></div></div>}
        {e.type === 'renovation' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Field label="Property"><select value={e.property_id ?? ''} onChange={(x) => set({ property_id: x.target.value || null })}><option value="">Not tied to a property</option>
              {seed.property.filter((p) => p.class === 'real_estate').map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
            <Field label="Cost"><NumIn value={e.cost} onChange={(v) => set({ cost: v ?? 0 })} /></Field>
            <Field label="Added to the home's value" hint="Kitchens and baths recoup ~60-70%"><NumIn value={e.value_add_pct} onChange={(v) => set({ value_add_pct: v ?? 0 })} suffix="%" /></Field></div>
          <p className="text-xs text-muted">The cost also raises the home's basis, lowering capital-gains tax if you sell.</p></div>}
        {e.type === 'pay_off_debt' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <Field label="Debt"><select value={e.debt_id} onChange={(x) => set({ debt_id: x.target.value })}>{seed.debts.map((d) => <option key={d.id} value={d.id}>{d.name} ({money(d.balance)})</option>)}</select></Field>
          <p className="text-xs text-muted">The remaining balance that year comes out of cash flow and savings; payments stop afterwards.</p></div>}
        {e.type === 'surrender_policy' && <SurrenderFields seed={seed} config={config} e={e} set={set} people={ppl} />}
        {e.type === 'spending_change' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Field label="Living expenses become" hint="% of what they would have been"><NumIn value={e.pct} onChange={(v) => set({ pct: v ?? 100 })} suffix="%" /></Field>
            <Field label="One-time cost" hint="Moving, setup"><NumIn value={e.one_time} onChange={(v) => set({ one_time: v ?? 0 })} /></Field>
            <Field label="Through year (optional)"><NumIn value={e.end_year ?? undefined} onChange={(v) => set({ end_year: v ?? null })} /></Field></div></div>}
        {e.type === 'equity_vesting' && <EquityVestingFields seed={seed} e={e} set={set} />}
        {e.type === 'equity_exit' && <div className="space-y-3"><WhenIn seed={seed} people={ppl} value={e.when} onChange={(when) => set({ when })} />
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <Field label="Grant"><Combobox label="Grant" placeholder="Not linked (enter below)" clearLabel="Not linked (enter below)" value={e.grant_id ?? ''} options={(seed.equity ?? []).map(grantOption)} onChange={(id) => {
              const g = seed.equity?.find((z) => z.id === id);
              set(g ? { grant_id: g.id, company: g.company, owner: g.person_id, price: g.price ?? e.price, strike: g.strike ?? 0, shares: Math.round(g.vested_unexercised + g.tranches.reduce((t, z) => t + z.units, 0)) } : { grant_id: null });
            }} /></Field>
            <Field label="Company"><input value={e.company} onChange={(x) => set({ company: x.target.value })} /></Field>
            <Field label="Shares or options"><NumIn value={e.shares} onChange={(v) => set({ shares: v ?? 0 })} /></Field>
            <Field label="Price per share today"><NumIn value={e.price} onChange={(v) => set({ price: v ?? 0 })} /></Field>
            <Field label="Price growth to the exit" hint="Yearly"><Pct value={e.price_growth} onChange={(v) => set({ price_growth: v ?? 0 })} /></Field>
            <Field label="Strike / cost per share"><NumIn value={e.strike} onChange={(v) => set({ strike: v ?? 0 })} /></Field>
            <Field label="Tax on the gain" hint="ISO/shares held 1yr+: ~20%; NSO: ~37%"><Pct value={e.tax_rate} onChange={(v) => set({ tax_rate: v ?? 0.2 })} /></Field></div>
          <p className="text-xs text-muted">After-tax value at the exit: {money(e.shares * Math.max(0, e.price * Math.pow(1 + e.price_growth, Math.max(0, eventYear(seed, e.when) - seed.year)) - e.strike) * (1 - e.tax_rate))} (future dollars).</p></div>}
        <div className="flex items-center justify-between border-t border-line pt-4">
          {onDelete && !['end_of_plan'].includes(e.type) ? <button type="button" className="btn-ghost text-negative" onClick={onDelete}>Remove event</button> : <span />}
          <div className="flex gap-2"><button type="button" className="btn-ghost" onClick={onClose}>Cancel</button><button className="btn-primary">Save</button></div>
        </div>
      </form>
    </Dialog>
  );
}

function SsFields({ seed, e, set, people }: { seed: Seed; e: Extract<ForecastEvent, { type: 'social_security' }>; set: (p: Partial<ForecastEvent>) => void; people: string[] }) {
  const est = seed.social_security[e.owner];
  const at = est?.claim_options.find((o) => o.age === Math.round(e.start_age));
  return (
    <div className="space-y-2">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <PersonSel seed={seed} people={people} value={e.owner} onChange={(owner) => set({ owner })} />
        <Field label="Start at age" hint="62-70; later means a bigger check"><NumIn value={e.start_age} onChange={(v) => set({ start_age: Math.min(70, Math.max(62, v ?? 67)) })} /></Field>
        <Field label="Monthly benefit (today's $)"><NumIn value={e.monthly} onChange={(v) => set({ monthly: v ?? 0 })} /></Field>
      </div>
      {est ? <p className="text-xs">From your Social Security record: <strong>{money(at?.monthly ?? est.pia)}/month</strong> at {Math.round(e.start_age)}.{' '}
        {at && Math.abs(at.monthly - e.monthly) >= 1 && <button type="button" className="link" onClick={() => set({ monthly: at.monthly })}>Use it</button>}</p>
        : <p className="text-xs text-muted">No earnings record on file; $2,000 is a placeholder. Add the record under Planning › Retirement for a real estimate.</p>}
    </div>
  );
}

function mortgagePayment(loan: number, rate: number, years: number) {
  const r = rate / 12, n = years * 12;
  return r ? (loan * r) / (1 - Math.pow(1 + r, -n)) : loan / n;
}

function saleNote(seed: Seed, propertyId: string): string {
  const p = seed.property.find((x) => x.id === propertyId);
  if (!p) return 'Basis is the purchase price of the home bought in this forecast.';
  if (p.basis == null) return `No purchase price on file for ${p.name}; add it under Real estate to estimate the tax.`;
  const parts = [`Basis ${money(p.basis)} (purchase, closing costs and improvements)`];
  if (p.depreciation_taken) parts.push(`${money(p.depreciation_taken)} depreciation taken so far${p.depreciation_yearly ? `, ${money(p.depreciation_yearly)} more each year` : ''}`);
  if (p.kind === 'primary') parts.push('$250k of gain per owner is excluded for a home you live in');
  return `${parts.join('; ')}.`;
}

function SurrenderFields({ seed, config, e, set, people }: { seed: Seed; config: ForecastConfig; e: Extract<ForecastEvent, { type: 'surrender_policy' }>; set: (p: Partial<ForecastEvent>) => void; people: string[] }) {
  const options = (seed.policies ?? []).filter((p) => p.terms);
  const pol = options.find((p) => p.id === e.policy_id);
  const year = eventYear(seed, e.when);
  const proj = pol?.terms ? projectPolicy(pol.terms, { rate: config.policies?.[pol.id]?.rate }) : null;
  const sv = pol?.terms && proj ? surrenderIn(pol.terms, proj, year, e.tax_rate) : null;
  if (!options.length) return <p className="text-sm text-muted">No permanent life policy with a cash value on file. Add one under Insurance, with a statement value and its terms.</p>;
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label="Policy"><select value={e.policy_id} onChange={(x) => set({ policy_id: x.target.value })}>{options.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
        <Field label="Tax on the gain" hint="Ordinary income: your top federal + NJ rate"><Pct value={e.tax_rate} onChange={(v) => set({ tax_rate: v ?? 0 })} /></Field>
      </div>
      <WhenIn seed={seed} people={people} value={e.when} onChange={(when) => set({ when })} />
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={e.premiums_in_spending !== false} onChange={(x) => set({ premiums_in_spending: x.target.checked })} />
        Premiums are part of my living expenses (they stop after surrendering)</label>
      {sv ? (
        <div className="rounded-lg bg-sunken p-3 text-sm">
          <p>Surrendering at the end of {year}{sv.age != null ? ` (age ${sv.age})` : ''}: <strong>{money(sv.value)}</strong>{sv.rop ? ' from the return-of-premium rider' : ' surrender value'}
            {sv.tax > 0 ? <>, less {money(sv.tax)} tax on {money(sv.gain)} of gain over premiums paid, leaves <strong>{money(sv.after_tax)}</strong></> : ' — no tax, it doesn\u2019t exceed the premiums paid'}.</p>
          <p className="mt-1 text-ink-soft">Gives up a {money(sv.death_benefit, { compact: true })} death benefit and saves {money(sv.annual_premium)} a year in premiums. Projected at {Math.round((proj!.rate) * 1000) / 10}% credited (nominal dollars).</p>
        </div>
      ) : pol && <p className="text-sm text-muted">The policy isn&apos;t projected to be in force at the end of {year}.</p>}
    </div>
  );
}

function EquityVestingFields({ seed, e, set }: { seed: Seed; e: Extract<ForecastEvent, { type: 'equity_vesting' }>; set: (p: Partial<ForecastEvent>) => void }) {
  const grants = (seed.equity ?? []).filter((g) => !['iso', 'nso', 'sar'].includes(g.type));
  const g = grants.find((x) => x.id === e.grant_id);
  const byYear = new Map<number, number>();
  for (const t of g?.tranches ?? []) if (!t.condition || t.condition === 'time') byYear.set(Number(t.date.slice(0, 4)), (byYear.get(Number(t.date.slice(0, 4))) ?? 0) + t.units);
  if (!grants.length) return <p className="text-sm text-ink-soft">No RSU grants with future vesting on file. Add grants under Earnings › Equity, or use an Equity exit or Income event.</p>;
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label="Grant"><Combobox label="Grant" required value={e.grant_id} options={grants.map(grantOption)}
          onChange={(id) => { const n = grants.find((z) => z.id === id); set({ grant_id: id, owner: n?.person_id ?? e.owner, price: n?.price ?? e.price }); }} /></Field>
        <Field label="Share price" hint={g?.price_source ?? undefined}><NumIn value={e.price} onChange={(v) => set({ price: v ?? 0 })} /></Field>
        <Field label="Price growth" hint="Yearly"><Pct value={e.price_growth} onChange={(v) => set({ price_growth: v ?? 0 })} /></Field>
        <Field label="Tax withheld and owed" hint="Ordinary income: ~22-37% federal + FICA + state"><Pct value={e.tax_rate} onChange={(v) => set({ tax_rate: v ?? 0.4 })} /></Field>
        <label className="flex items-center gap-2 pt-6 text-sm"><input type="checkbox" checked={e.stops_at_retirement} onChange={(x) => set({ stops_at_retirement: x.target.checked })} /> Unvested shares are forfeited at retirement</label>
      </div>
      {byYear.size > 0 && <table className="data-table text-xs"><thead><tr><th>Year</th><th className="text-right">Shares</th><th className="text-right">After tax</th></tr></thead>
        <tbody>{[...byYear].map(([y, u]) => <tr key={y}><td>{y}</td><td className="text-right">{Math.round(u).toLocaleString()}</td><td className="text-right">{money(u * e.price * Math.pow(1 + e.price_growth, y - seed.year) * (1 - e.tax_rate))}</td></tr>)}</tbody></table>}
    </div>
  );
}

/** Settings for one account, debt or property. */
export function AccountDialog({ seed, config, id, onSave, onClose }: { seed: Seed; config: ForecastConfig; id: string; onSave: (c: ForecastConfig) => void; onClose: () => void }) {
  const acct = seed.accounts.find((a) => a.id === id);
  const debt = seed.debts.find((d) => d.id === id);
  const prop = seed.property.find((p) => p.id === id);
  const [a, setA] = useState<AccountSettings>(config.accounts[id] ?? { include: acct?.default_include });
  const [d, setD] = useState<DebtSettings>(config.debts[id] ?? { include: debt?.default_include });
  const [p, setP] = useState(config.property[id] ?? { include: false });
  const [extraRate, setExtraRate] = useState(config.extra_savings_rate);
  const name = id === 'extra' ? 'Extra Savings' : acct?.name ?? debt?.name ?? prop?.name ?? '';
  const save = () => onSave(id === 'extra' ? { ...config, extra_savings_rate: extraRate } : acct ? { ...config, accounts: { ...config.accounts, [id]: a } } : debt ? { ...config, debts: { ...config.debts, [id]: d } } : { ...config, property: { ...config.property, [id]: p } });
  const penaltyEligible = acct && ['tax_deferred', 'roth', 'hsa'].includes(acct.class);
  return (
    <Dialog open onClose={onClose} title={name} wide>
      <div className="space-y-4 px-6 py-4">
        {id === 'extra' && <><p className="text-sm text-ink-soft">Surplus income each year lands here unless you split it across accounts (Assumptions › Savings splits).</p>
          <Field label="Growth rate"><Pct value={extraRate} onChange={(v) => setExtraRate(v ?? 0.03)} /></Field></>}
        {acct && <>
          <p className="text-sm text-ink-soft">{CLASS_LABEL[acct.class]} · balance {money(acct.balance)}{acct.note ? ` · ${acct.note}` : ''}</p>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={a.include ?? acct.default_include} onChange={(e) => setA({ ...a, include: e.target.checked })} /> Include in forecast</label>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Field label="Growth rate" hint={`Default ${(DEFAULT_GROWTH[acct.class] * 100).toFixed(0)}%`}><Pct value={a.growth ?? DEFAULT_GROWTH[acct.class]} onChange={(v) => setA({ ...a, growth: v })} /></Field>
            {['tax_deferred', 'roth', 'hsa'].includes(acct.class) && <Field label="Yearly paycheck contribution" hint="Include employer match; stops at retirement"><NumIn value={a.contribution} onChange={(v) => setA({ ...a, contribution: v })} /></Field>}
          </div>
          <fieldset className="rounded-lg border border-line p-3"><legend className="px-1 text-sm font-medium">Glide path (optional)</legend>
            <p className="text-xs text-muted">Add rates for later years; the rate moves in a straight line between them (for example 8% now to 5% at retirement).</p>
            {(a.schedule ?? []).map((pt, i) => (
              <div key={i} className="mt-2 grid grid-cols-3 items-end gap-2">
                <Field label="Year"><NumIn value={pt.year} onChange={(v) => setA({ ...a, schedule: a.schedule!.map((x, j) => (j === i ? { ...x, year: v ?? seed.year } : x)) })} /></Field>
                <Field label="Rate"><Pct value={pt.rate} onChange={(v) => setA({ ...a, schedule: a.schedule!.map((x, j) => (j === i ? { ...x, rate: v ?? 0 } : x)) })} /></Field>
                <button type="button" className="btn-ghost btn-sm" onClick={() => setA({ ...a, schedule: a.schedule!.filter((_, j) => j !== i) })}>Remove</button>
              </div>
            ))}
            <button type="button" className="btn-secondary btn-sm mt-2" onClick={() => setA({ ...a, schedule: [...(a.schedule ?? []), { year: seed.year + 10, rate: a.growth ?? DEFAULT_GROWTH[acct.class] }] })}>Add a point</button>
          </fieldset>
          <fieldset className="rounded-lg border border-line p-3"><legend className="px-1 text-sm font-medium">Withdrawals</legend>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <Field label="Can draw from it"><select value={a.withdrawal ?? (acct.class === 'education' ? 'never' : 'anytime')} onChange={(e) => setA({ ...a, withdrawal: e.target.value as AccountSettings['withdrawal'] })}>
                <option value="anytime">Anytime</option><option value="start">Starting in a year</option><option value="never">Never</option></select></Field>
              {a.withdrawal === 'start' && <Field label="Starting year"><NumIn value={a.withdrawal_start} onChange={(v) => setA({ ...a, withdrawal_start: v })} /></Field>}
              {acct.class === 'taxable' && <><Field label="Taxable gain share" hint="Default 80%"><NumIn value={a.gain_pct} onChange={(v) => setA({ ...a, gain_pct: v })} suffix="%" /></Field>
                <Field label="Capital gains rate" hint="Default 15%"><Pct value={a.tax_rate} onChange={(v) => setA({ ...a, tax_rate: v })} /></Field></>}
              {acct.class === 'tax_deferred' && <Field label="Income tax at withdrawal" hint="Default 20%; also used for required distributions"><Pct value={a.tax_rate} onChange={(v) => setA({ ...a, tax_rate: v })} /></Field>}
              {penaltyEligible && <><Field label="Early withdrawal penalty" hint={acct.class === 'hsa' ? 'Default 20%' : 'Default 10%'}><Pct value={a.penalty_rate} onChange={(v) => setA({ ...a, penalty_rate: v })} /></Field>
                <Field label="Penalty-free age" hint={acct.class === 'hsa' ? 'Default 65' : 'Default 59.5'}><NumIn value={a.penalty_age} onChange={(v) => setA({ ...a, penalty_age: v })} /></Field></>}
            </div>
          </fieldset>
        </>}
        {debt && <>
          <p className="text-sm text-ink-soft">Balance {money(debt.balance)}{debt.escrow_monthly ? ` · escrow ${money(debt.escrow_monthly)}/mo stays as a housing cost after payoff` : ''}{debt.note ? ` · ${debt.note}` : ''}</p>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={d.include ?? debt.default_include} onChange={(e) => setD({ ...d, include: e.target.checked })} /> Include in forecast</label>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Field label="Interest rate"><Pct value={d.rate ?? debt.rate} onChange={(v) => setD({ ...d, rate: v })} /></Field>
            <Field label="Monthly payment (principal & interest)"><NumIn value={d.monthly_payment ?? debt.monthly_payment} onChange={(v) => setD({ ...d, monthly_payment: v })} /></Field>
          </div>
          <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={d.in_living_expenses ?? false} onChange={(e) => setD({ ...d, in_living_expenses: e.target.checked })} />
            <span>This payment is already in my living expenses (spending drops by the payment once it's paid off). Leave off when spending comes from Legacy's burn rate, which excludes loan payments.</span></label>
        </>}
        {prop && <>
          <p className="text-sm text-ink-soft">{CLASS_LABEL[prop.class]} · value {money(prop.balance)}</p>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={p.include ?? false} onChange={(e) => setP({ ...p, include: e.target.checked })} /> Include in net worth</label>
          <Field label="Growth rate" hint={prop.growth != null ? `The asset's own rate: ${(prop.growth * 100).toFixed(1)}% (Assets › value)` : `Default ${(DEFAULT_GROWTH[prop.class] * 100).toFixed(0)}%`}><Pct value={p.growth ?? prop.growth ?? DEFAULT_GROWTH[prop.class]} onChange={(v) => setP({ ...p, growth: v })} /></Field>
          <p className="text-xs text-muted">By default rentals and mortgaged homes count (so the mortgage is offset by the home's value); a paid-off home you live in is left out so it doesn't inflate retirement money. Add a Sell a property event to turn equity into savings.</p>
        </>}
        <div className="flex justify-end gap-2 border-t border-line pt-4"><button className="btn-ghost" onClick={onClose}>Cancel</button><button className="btn-primary" onClick={save}>Save</button></div>
      </div>
    </Dialog>
  );
}

/** High-level assumptions: people, income, spending, inflation, display, withdrawal order, savings splits, success target. */
export function AssumptionsDialog({ seed, config, onSave, onClose }: { seed: Seed; config: ForecastConfig; onSave: (c: ForecastConfig) => void; onClose: () => void }) {
  const [c, setC] = useState<ForecastConfig>(config);
  const set = (patch: Partial<ForecastConfig>) => setC((x) => ({ ...x, ...patch }));
  const adults = seed.people.filter((p) => p.adult);
  const setInc = (i: number, patch: Partial<IncomeSource>) => set({ income: c.income.map((x, j) => (j === i ? { ...x, ...patch } : x)) });
  const move = (i: number, d: number) => { const o = [...c.withdrawal_order]; const [x] = o.splice(i, 1); o.splice(i + d, 0, x!); set({ withdrawal_order: o }); };
  const toggleParticipant = (pid: string, on: boolean) => {
    if (!on) return set({ participants: c.participants.filter((x) => x !== pid) });
    const fresh = initialConfig(seed).events.filter((e) => 'owner' in e && (e as { owner: string }).owner === pid && !c.events.some((x) => x.type === e.type && 'owner' in x && (x as { owner: string }).owner === pid));
    set({ participants: [...c.participants, pid], events: [...c.events, ...fresh] });
  };
  return (
    <Dialog open onClose={onClose} title="Assumptions" wide>
      <div className="max-h-[70vh] space-y-6 overflow-y-auto px-6 py-4">
        <section><h3 className="text-sm font-semibold">People</h3>
          <div className="mt-2 flex flex-wrap gap-4">{adults.map((p) => (
            <label key={p.id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={c.participants.includes(p.id)} disabled={!p.birth_date} onChange={(e) => toggleParticipant(p.id, e.target.checked)} />
              {p.name} {p.age != null ? `(${p.age})` : '(add a birth date first)'}</label>
          ))}</div>
          <p className="mt-1 text-xs text-muted">Each person has their own retirement, Social Security and end-of-plan events.</p>
          {seed.retirement && <label className="mt-2 flex items-start gap-2 text-sm"><input type="checkbox" checked={c.follow_retirement !== false} onChange={(e) => set({ follow_retirement: e.target.checked })} />
            <span>Follow my retirement plan “{seed.retirement.name}”: when it changes, this scenario takes its ages, Social Security, pensions, spending, healthcare and life events again. Turn off to keep this scenario's own versions.</span></label>}</section>
        <section><h3 className="text-sm font-semibold">Take-home income</h3>
          <p className="text-xs text-muted">After taxes and payroll deductions. Paycheck contributions to a 401(k) are set on the account, not here.</p>
          {c.income.map((src, i) => (
            <div key={src.id} className="mt-2 grid grid-cols-2 items-end gap-2 sm:grid-cols-5">
              <Field label="Name"><input value={src.name} onChange={(e) => setInc(i, { name: e.target.value })} /></Field>
              <Field label="Per year"><NumIn value={src.amount} onChange={(v) => setInc(i, { amount: v ?? 0 })} /></Field>
              <Field label="Belongs to"><select value={src.owner ?? ''} onChange={(e) => setInc(i, { owner: e.target.value || null })}><option value="">Household</option>{c.participants.map((pid) => <option key={pid} value={pid}>{seed.people.find((p) => p.id === pid)?.name}</option>)}</select></Field>
              <GrowthIn value={src.growth} onChange={(growth) => setInc(i, { growth })} />
              <button className="btn-ghost btn-sm col-span-full justify-self-start sm:col-span-5" onClick={() => set({ income: c.income.filter((_, j) => j !== i) })}>Remove</button>
            </div>
          ))}
          <button className="btn-secondary btn-sm mt-2" onClick={() => set({ income: [...c.income, { id: Math.random().toString(36).slice(2), name: 'Other income', owner: c.participants[0] ?? null, amount: 0, growth: { mode: 'inflation' } }] })}>Add income</button>
          {seed.income.length > 0 && <p className="mt-1 text-xs text-muted">From payroll: {seed.income.map((i) => `${i.name} ${money(i.amount)} (${i.basis})`).join('; ')}.</p>}
        </section>
        <section><h3 className="text-sm font-semibold">Living expenses</h3>
          <label className="mt-1 flex items-center gap-2 text-sm"><input type="checkbox" checked={c.expenses.use_actual} onChange={(e) => set({ expenses: { ...c.expenses, use_actual: e.target.checked } })} />
            Use actual spending ({seed.expenses ? `${money(seed.expenses.annual)}/yr from ${seed.expenses.months} month${seed.expenses.months === 1 ? '' : 's'}` : 'none yet'}; excludes loan payments, which come from your debts)</label>
          {!c.expenses.use_actual && <div className="mt-2 max-w-xs"><Field label="Yearly living expenses"><NumIn value={c.expenses.amount} onChange={(v) => set({ expenses: { ...c.expenses, amount: v ?? 0 } })} /></Field></div>}
        </section>
        <section className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <Field label="Inflation" hint="Default 3%"><Pct value={c.inflation} onChange={(v) => set({ inflation: v ?? 0.03 })} /></Field>
          <Field label="Show values in"><select value={c.display} onChange={(e) => set({ display: e.target.value as 'today' | 'future' })}><option value="today">Today's dollars</option><option value="future">Future dollars</option></select></Field>
          <Field label="Spending after a death" hint="Share of household spending for the survivor"><NumIn value={c.survivor_expense_pct} onChange={(v) => set({ survivor_expense_pct: v ?? 100 })} suffix="%" /></Field>
          <Field label="Tax on Social Security" hint="Effective rate; up to 85% of benefits are taxable"><Pct value={c.ss_tax_rate} onChange={(v) => set({ ss_tax_rate: v ?? 0 })} /></Field>
          <Field label="Chance-of-success target" hint="Ending net worth to count as success (today's $)"><NumIn value={c.success_target} onChange={(v) => set({ success_target: v ?? 0 })} /></Field>
        </section>
        <section><h3 className="text-sm font-semibold">Withdrawal order</h3>
          <p className="text-xs text-muted">When spending is more than income, savings are used in this order.</p>
          <ol className="mt-2 space-y-1">{c.withdrawal_order.map((cls, i) => (
            <li key={cls} className="flex items-center gap-2 text-sm"><span className="w-5 text-muted">{i + 1}.</span>{CLASS_LABEL[cls]}
              <button className="btn-ghost btn-sm" aria-label={`Move ${CLASS_LABEL[cls]} up`} disabled={i === 0} onClick={() => move(i, -1)}>↑</button>
              <button className="btn-ghost btn-sm" aria-label={`Move ${CLASS_LABEL[cls]} down`} disabled={i === c.withdrawal_order.length - 1} onClick={() => move(i, 1)}>↓</button></li>
          ))}</ol>
          <button className="btn-ghost btn-sm mt-1" onClick={() => set({ withdrawal_order: [...DEFAULT_ORDER] as WithdrawCls[] })}>Reset to default</button>
        </section>
        <section><h3 className="text-sm font-semibold">Savings splits</h3>
          <p className="text-xs text-muted">Where surplus goes before Extra Savings. Percentages apply to what's left after the previous line; dollar amounts grow with inflation.</p>
          {c.splits.map((sp, i) => (
            <div key={i} className="mt-2 grid grid-cols-4 items-end gap-2">
              <Field label="Account"><select value={sp.account_id} onChange={(e) => set({ splits: c.splits.map((x, j) => (j === i ? { ...x, account_id: e.target.value } : x)) })}>{seed.accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select></Field>
              <Field label="As"><select value={sp.mode} onChange={(e) => set({ splits: c.splits.map((x, j) => (j === i ? { ...x, mode: e.target.value as 'pct' | 'amount' } : x)) })}><option value="pct">% of remaining</option><option value="amount">$ per year</option></select></Field>
              <Field label="Value"><NumIn value={sp.value} onChange={(v) => set({ splits: c.splits.map((x, j) => (j === i ? { ...x, value: v ?? 0 } : x)) })} /></Field>
              <button className="btn-ghost btn-sm" onClick={() => set({ splits: c.splits.filter((_, j) => j !== i) })}>Remove</button>
            </div>
          ))}
          <button className="btn-secondary btn-sm mt-2" disabled={!seed.accounts.length} onClick={() => set({ splits: [...c.splits, { account_id: seed.accounts.find((a) => a.class === 'taxable')?.id ?? seed.accounts[0]!.id, mode: 'pct', value: 50 }] })}>Add a split</button>
        </section>
      </div>
      <div className="flex justify-end gap-2 border-t border-line px-6 py-4"><button className="btn-ghost" onClick={onClose}>Cancel</button><button className="btn-primary" onClick={() => onSave(c)}>Save</button></div>
    </Dialog>
  );
}

/** First-run setup, mirroring Monarch's flow with Legacy's records pre-filled. */
export function SetupWizard({ seed, onDone }: { seed: Seed; onDone: (c: ForecastConfig) => void }) {
  const [step, setStep] = useState(0);
  const [c, setC] = useState<ForecastConfig>(() => initialConfig(seed));
  const set = (patch: Partial<ForecastConfig>) => setC((x) => ({ ...x, ...patch }));
  const adults = seed.people.filter((p) => p.adult);
  const steps = ['Household', 'Take-home income', 'Accounts', 'Paycheck contributions', 'Retirement age', 'Ready'];
  const total = seed.accounts.reduce((t, a) => t + a.balance, 0);
  const owed = seed.debts.reduce((t, d) => t + d.balance, 0);
  const contribAccts = seed.accounts.filter((a) => ['tax_deferred', 'roth', 'hsa'].includes(a.class) && ['401k', '403b', '457b', 'roth_401k', 'hsa', 'sep_ira', 'solo_401k'].includes(a.kind));
  const visibleSteps = steps.filter((s) => s !== 'Paycheck contributions' || contribAccts.length);
  const name = visibleSteps[step]!;
  return (
    <div className="card card-pad space-y-5">
      <ol className="flex flex-wrap gap-2 text-xs">{visibleSteps.map((t, i) => <li key={t} className={`rounded-full px-3 py-1 ${i === step ? 'bg-pine text-white' : i < step ? 'bg-pine-tint text-pine' : 'bg-sunken text-ink-soft'}`}>{i + 1}. {t}</li>)}</ol>
      {name === 'Household' && <div className="space-y-3">
        <h2 className="text-lg">Confirm your household</h2>
        {adults.map((p) => <label key={p.id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={c.participants.includes(p.id)} disabled={!p.birth_date}
          onChange={(e) => set({ participants: e.target.checked ? [...c.participants, p.id] : c.participants.filter((x) => x !== p.id), events: e.target.checked ? c.events : c.events.filter((x) => !('owner' in x) || (x as { owner: string }).owner !== p.id) })} />
          {p.name} · {p.birth_date ? `age ${p.age}` : 'no birth date (add it under People to include)'}</label>)}
        <dl className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
          <div><dt className="text-xs text-muted">Take-home income</dt><dd className="font-semibold">{money(c.income.reduce((t, i) => t + i.amount, 0))}/yr</dd></div>
          <div><dt className="text-xs text-muted">Living expenses</dt><dd>{seed.expenses?.annual
            ? <label className="flex items-center gap-2"><input type="checkbox" checked={c.expenses.use_actual} onChange={(e) => set({ expenses: { ...c.expenses, use_actual: e.target.checked, amount: c.expenses.amount || seed.expenses!.annual } })} />
              <span className="font-semibold">{money(seed.expenses.annual)}/yr</span> actual</label> : <span className="text-xs text-muted">No spending history yet</span>}
            {(!c.expenses.use_actual || !seed.expenses?.annual) && <NumIn value={c.expenses.amount || undefined} onChange={(v) => set({ expenses: { use_actual: false, amount: v ?? 0 } })} />}</dd></div>
          <div><dt className="text-xs text-muted">Accounts</dt><dd className="font-semibold"><Money value={total} /></dd></div>
          <div><dt className="text-xs text-muted">Debts</dt><dd className="font-semibold"><Money value={owed} /></dd></div>
        </dl>
      </div>}
      {name === 'Take-home income' && <div className="space-y-3">
        <h2 className="text-lg">Take-home income</h2>
        <p className="text-sm text-ink-soft">After taxes and deductions. Each source belongs to a person and stops when they retire. Add freelance, rental or other income you expect to keep.</p>
        {c.income.map((src, i) => (
          <div key={src.id} className="grid grid-cols-3 items-end gap-2">
            <Field label="Name"><input value={src.name} onChange={(e) => set({ income: c.income.map((x, j) => (j === i ? { ...x, name: e.target.value } : x)) })} /></Field>
            <Field label="Per year"><NumIn value={src.amount} onChange={(v) => set({ income: c.income.map((x, j) => (j === i ? { ...x, amount: v ?? 0 } : x)) })} /></Field>
            <Field label="Belongs to"><select value={src.owner ?? ''} onChange={(e) => set({ income: c.income.map((x, j) => (j === i ? { ...x, owner: e.target.value || null } : x)) })}><option value="">Household</option>{c.participants.map((pid) => <option key={pid} value={pid}>{seed.people.find((p) => p.id === pid)?.name}</option>)}</select></Field>
          </div>
        ))}
        <button className="btn-secondary btn-sm" onClick={() => set({ income: [...c.income, { id: Math.random().toString(36).slice(2), name: 'Other income', owner: c.participants[0] ?? null, amount: 0, growth: { mode: 'inflation' } }] })}>Add income</button>
      </div>}
      {name === 'Accounts' && <div className="space-y-2">
        <h2 className="text-lg">Accounts to forecast</h2>
        <p className="text-sm text-ink-soft">Credit cards paid in full and homes you live in are usually left out. Include a rental or a home you plan to sell.</p>
        {[...seed.accounts.map((a) => ({ id: a.id, name: a.name, label: CLASS_LABEL[a.class], bal: a.balance, kind: 'account' as const, on: c.accounts[a.id]?.include ?? a.default_include, note: a.note })),
          ...seed.debts.map((d) => ({ id: d.id, name: d.name, label: 'Debt', bal: -d.balance, kind: 'debt' as const, on: c.debts[d.id]?.include ?? d.default_include, note: d.note })),
          ...seed.property.map((p) => ({ id: p.id, name: p.name, label: CLASS_LABEL[p.class], bal: p.balance, kind: 'property' as const, on: c.property[p.id]?.include ?? false, note: null })),
          ...(seed.policies ?? []).filter((p) => p.terms?.account_value != null).map((p) => ({ id: p.id, name: p.name, label: CLASS_LABEL.insurance, bal: p.terms!.account_value!, kind: 'policy' as const,
            on: c.policies?.[p.id]?.include ?? true, note: 'Cash value; the death benefit is paid to the survivor in the forecast' }))].map((r) => (
          <label key={r.id} className="flex items-center justify-between gap-3 rounded-lg border border-line px-3 py-2 text-sm">
            <span className="flex items-center gap-2"><input type="checkbox" checked={r.on} onChange={(e) => {
              const on = e.target.checked;
              if (r.kind === 'account') set({ accounts: { ...c.accounts, [r.id]: { ...c.accounts[r.id], include: on } } });
              else if (r.kind === 'debt') set({ debts: { ...c.debts, [r.id]: { ...c.debts[r.id], include: on } } });
              else if (r.kind === 'policy') set({ policies: { ...c.policies, [r.id]: { ...c.policies?.[r.id], include: on } } });
              else set({ property: { ...c.property, [r.id]: { ...c.property[r.id], include: on } } });
            }} />{r.name} <span className="text-xs text-muted">{r.label}{r.note ? ` · ${r.note}` : ''}</span></span>
            <Money value={r.bal} />
          </label>
        ))}
      </div>}
      {name === 'Paycheck contributions' && <div className="space-y-2">
        <h2 className="text-lg">Paycheck contributions</h2>
        <p className="text-sm text-ink-soft">Yearly amounts taken from pay before it reaches the bank, including any employer match. They stop when the owner retires.</p>
        {contribAccts.map((a) => (
          <div key={a.id} className="grid grid-cols-2 items-end gap-2"><span className="text-sm">{a.name}</span>
            <Field label="Per year"><NumIn value={c.accounts[a.id]?.contribution} onChange={(v) => set({ accounts: { ...c.accounts, [a.id]: { ...c.accounts[a.id], contribution: v } } })} /></Field></div>
        ))}
      </div>}
      {name === 'Retirement age' && <div className="space-y-3">
        <h2 className="text-lg">When do you plan to stop working?</h2>
        <p className="text-sm text-ink-soft">If you're not sure, err earlier; you can drag it on the chart later.</p>
        {c.events.filter((e) => e.type === 'retire' && c.participants.includes(e.owner)).map((e) => {
          const r = e as Extract<ForecastEvent, { type: 'retire' }>;
          const by = Number(seed.people.find((p) => p.id === r.owner)?.birth_date?.slice(0, 4));
          return (
            <label key={e.id} className="block max-w-md text-sm">{seed.people.find((p) => p.id === r.owner)?.name}: retire at <strong>{r.age}</strong> ({by + r.age})
              <input type="range" min={Math.max(40, seed.year - by)} max={80} value={r.age} className="w-full" onChange={(x) => set({ events: c.events.map((y) => (y.id === e.id ? { ...r, age: Number(x.target.value) } : y)) })} /></label>
          );
        })}
      </div>}
      {name === 'Ready' && <div className="space-y-2">
        <h2 className="text-lg">You're good to go</h2>
        <ul className="list-disc space-y-1 pl-5 text-sm text-ink-soft">
          <li>Drag the retirement, Social Security and other markers on the chart to see how timing changes the outcome.</li>
          <li>Add life events (buy a home, college, a career break, an inheritance) with Add event.</li>
          <li>Open an account to set its growth rate, glide path, contributions and withdrawal rules.</li>
          <li>Create scenarios to compare choices, and check the chance of success across 1,000 simulated markets.</li>
        </ul>
      </div>}
      <div className="flex justify-between border-t border-line pt-4">
        <button className="btn-ghost" disabled={step === 0} onClick={() => setStep(step - 1)}>Back</button>
        {step < visibleSteps.length - 1
          ? <button className="btn-primary" disabled={!c.participants.length} onClick={() => setStep(step + 1)}>Continue</button>
          : <button className="btn-primary" onClick={() => onDone(c)}>Go to forecast</button>}
      </div>
    </div>
  );
}

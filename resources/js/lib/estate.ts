/**
 * Estate outlook: what the family's estate would look like, and what heirs would receive, if both spouses died in a
 * given year of a forecast scenario. Planning estimate in floats from the forecast's projected balances plus life
 * insurance; the detailed, document-driven model is the estate runner (`runners/legacy_runners/estate.py`).
 */
import { simulate, type ForecastConfig, type Result, type Row, type Seed } from './forecast';

export interface EstateFacts {
  year: number;
  exemption: { amount: number; year: number; source: string };
  people: { id: string; name: string; birth_date: string | null; role: 'adult' | 'child' | 'other'; married: boolean }[];
  trusts: { id: string; name: string; type: string | null; revocable: boolean; funding_status: string | null }[];
  policies: { id: string; name: string; kind: string; face_amount: number | null; insured: string[]; owner_type: string | null; owner_id: string | null; owner_is_trust: boolean; term_end: string | null; renewable_to?: string | null; employer_sponsored: boolean; employer?: string | null; has_beneficiary: boolean }[];
  accounts: { id: string; name: string; retirement: boolean; owner: string | null; has_beneficiary: boolean }[];
  in_trust: string[];
  documents: { kind: string; person_id: string | null; status: string; review_due_on: string | null; executed_on: string | null }[];
  roles: { kind: string; subject_type: string | null; subject_id: string | null }[];
  scenarios: { id: string; name: string; death_order: string[]; assumed_year: number }[];
  latest_run: { id: string; scenario_id: string; created_at: string; total_transfer_taxes: string | null; unresolved: number } | null;
}

export interface EstateAssumptions { heir_tax_rate: number; admin_pct: number; funeral: number; portability: boolean; pay_debts: boolean }
export const DEFAULT_ASSUMPTIONS: EstateAssumptions = { heir_tax_rate: 0.3, admin_pct: 0.03, funeral: 15000, portability: true, pay_debts: true };

export interface DebtLine { id: string; name: string; amount: number; in_forecast: boolean }
/** Every debt owed at the end of the row's year: projected balances, plus today's balance of debts the forecast leaves out (an estate still owes them). */
export function debtsAt(seed: Seed, cfg: ForecastConfig, row: Row): DebtLine[] {
  const out: DebtLine[] = row.debts.filter((d) => d.balance > 0.5).map((d) => ({ id: d.id, name: d.name, amount: d.balance, in_forecast: true }));
  for (const d of seed.debts) {
    if (!(cfg.debts[d.id]?.include ?? d.default_include) && d.balance > 0.5 && !row.debts.some((x) => x.id === d.id)) out.push({ id: d.id, name: d.name, amount: d.balance, in_forecast: false });
  }
  return out;
}

export interface EstateLine { label: string; amount: number; probate: boolean }
export interface PolicyStatus { id: string; name: string; face: number; insured: string; death_year: number | null; status: 'in_estate' | 'outside' | 'expired' | 'group_ended' | 'child' | 'surrendered' | 'paid'; detail: string }
export interface EstateOutcome {
  year: number; row: Row; first_death_year: number;
  assets: EstateLine[]; insurance_in: EstateLine[]; insurance_outside: EstateLine[]; policies: PolicyStatus[];
  gross: number; debts: number; debt_lines: DebtLine[]; costs: number; exemption: number; taxable: number; federal_tax: number; state_tax: number;
  heir_income_tax: number; net_to_heirs: number; step_up: number; liquid: number; liquidity_gap: number; outside_total: number;
  heirs: { id: string | null; name: string; age: number | null; amount: number }[];
  notes: string[];
}

// IRC §2001(c) rate schedule (same as the estate runner).
const RATES: [number | null, number][] = [[10000, 0.18], [20000, 0.20], [40000, 0.22], [60000, 0.24], [80000, 0.26], [100000, 0.28], [150000, 0.30], [250000, 0.32], [500000, 0.34], [750000, 0.37], [1000000, 0.39], [null, 0.40]];
export function tentativeTax(x: number): number {
  let tax = 0, lo = 0;
  for (const [hi, r] of RATES) {
    if (x <= lo) break;
    const top = hi == null ? x : Math.min(x, hi);
    tax += (top - lo) * r;
    lo = hi ?? lo;
  }
  return tax;
}

const yearOf = (d: string | null) => (d ? Number(d.slice(0, 4)) : null);

/** Year each participant's plan ends (their assumed death), earliest first. */
export function deathYears(seed: Seed, cfg: ForecastConfig): { id: string; year: number }[] {
  return cfg.participants.flatMap((pid) => {
    const by = yearOf(seed.people.find((p) => p.id === pid)?.birth_date ?? null);
    const e = cfg.events.find((x) => x.type === 'end_of_plan' && x.owner === pid) as { age: number } | undefined;
    return by == null ? [] : [{ id: pid, year: by + (e?.age ?? 90) }];
  }).sort((a, b) => a.year - b.year);
}

/** Estate if the last surviving spouse dies in `year` (the first death `firstDeathYear`, everything passing to the survivor). */
export function estateAt(seed: Seed, cfg: ForecastConfig, res: Result, facts: EstateFacts, year: number, firstDeathYear: number, a: EstateAssumptions = DEFAULT_ASSUMPTIONS): EstateOutcome {
  const row = res.rows.find((r) => r.year === year) ?? res.rows[res.rows.length - 1]!;
  const firstRow = res.rows.find((r) => r.year === firstDeathYear) ?? row;
  const notes: string[] = [];
  const inTrust = new Set(facts.in_trust);
  const sum = (cls: string[]) => row.accounts.filter((x) => cls.includes(x.cls)).reduce((t, x) => t + x.end, 0);
  const assets: EstateLine[] = [];
  const add = (label: string, amount: number, probate: boolean) => { if (Math.abs(amount) > 0.5) assets.push({ label, amount, probate }); };
  const noBen = facts.accounts.filter((x) => x.retirement && !x.has_beneficiary).length;
  add('Cash, savings and surplus', sum(['checking', 'cash', 'extra']), true);
  add('Taxable investments', sum(['taxable']), true);
  add('Pre-tax retirement accounts and HSAs', sum(['tax_deferred', 'hsa']), noBen > 0);
  add('Roth accounts', sum(['roth']), false);
  const edu = sum(['education']);
  if (edu > 0.5) notes.push('529 balances are completed gifts and stay outside the estate; they pass to the successor owner named on each plan.');
  for (const p of row.all_property) add(p.name, p.value, !inTrust.has(`property:${p.id}`) && !inTrust.has(`asset:${p.id}`));
  // A forecast shortfall is money that ran out, not a debt the estate owes.
  const debt_lines = debtsAt(seed, cfg, row);
  const debts = debt_lines.reduce((t, d) => t + d.amount, 0);
  if (debt_lines.some((d) => !d.in_forecast)) notes.push(`${debt_lines.filter((d) => !d.in_forecast).map((d) => d.name).join(', ')}: left out of the forecast, so counted at today\u2019s balance; the estate still has to pay it.`);
  if (row.shortfall_debt > 1) notes.push(`The forecast runs out of money before ${row.year}, so savings are exhausted by then; see Forecasting for the year it starts.`);

  // Life insurance in force at each death: term ends, group cover ends at retirement.
  const retireYear = (pid: string) => {
    const by = yearOf(seed.people.find((p) => p.id === pid)?.birth_date ?? null);
    const r = cfg.events.find((e) => e.type === 'retire' && e.owner === pid) as { age: number } | undefined;
    return by != null && r ? by + r.age : Infinity;
  };
  const deaths = deathYears(seed, cfg);
  const diesIn = (pid: string) => (deaths.length > 1 && deaths[0]!.id === pid ? firstDeathYear : year);
  const insurance_in: EstateLine[] = [], insurance_outside: EstateLine[] = [];
  const policies: PolicyStatus[] = [];
  const first = (pid: string) => seed.people.find((x) => x.id === pid)?.name.split(' ')[0] ?? '';
  for (const p of facts.policies) {
    if (!p.face_amount) continue;
    const who = p.insured.find((id) => cfg.participants.includes(id));
    const base = { id: p.id, name: p.name, face: p.face_amount, insured: p.insured.map(first).join(' & ') };
    // Policies on the children pay on their death, not the parents'.
    if (p.insured.length && !who) { policies.push({ ...base, death_year: null, status: 'child', detail: 'Pays if a child dies, not at a parent’s death' }); continue; }
    const at = who ? diesIn(who) : year;
    // The forecast already cashed in a surrendered policy, or paid one out to the survivor at the first death; both are in savings now.
    const done = row.policies?.find((x) => x.id === p.id && x.year != null && x.year < year + (x.state === 'surrendered' ? 1 : 0));
    if (done?.state === 'surrendered') { policies.push({ ...base, death_year: null, status: 'surrendered', detail: `Surrendered in ${done.year} for its cash value, which is in savings` }); continue; }
    if (done?.state === 'paid') { policies.push({ ...base, death_year: done.year, status: 'paid', detail: `Paid at ${who ? `${first(who)}’s` : 'the first'} death in ${done.year}; the proceeds are in the survivor’s savings` }); continue; }
    const ends = yearOf(p.term_end);
    const group = p.employer_sponsored || p.kind === 'group_life';
    // Level term only; renewal past it (annually rising premiums to ~95) is not assumed to be kept.
    if (ends != null && at > ends) {
      policies.push({ ...base, death_year: at, status: 'expired', detail: group ? `Coverage through ${p.employer ?? 'the employer'} ends ${p.term_end!.slice(0, 4)}`
        : `Level term ends ${p.term_end!.slice(0, 4)}${p.renewable_to ? ` (renewable to ${p.renewable_to.slice(0, 4)} at much higher premiums, not counted)` : ''}` });
      continue;
    }
    if (group && who && at >= retireYear(who)) { policies.push({ ...base, death_year: at, status: 'group_ended', detail: `Employer coverage ends when ${first(who)} retires (${retireYear(who)})` }); continue; }
    (p.owner_is_trust ? insurance_outside : insurance_in).push({ label: p.name, amount: p.face_amount, probate: !p.has_beneficiary });
    policies.push({ ...base, death_year: at, status: p.owner_is_trust ? 'outside' : 'in_estate',
      detail: `${group ? `Through ${p.employer ?? 'the employer'}${ends ? ` until ${p.term_end!.slice(0, 4)}` : ' while employed'}` : ends ? `In force until ${p.term_end!.slice(0, 4)}` : 'Permanent'}; pays at ${who ? `${first(who)}’s` : 'the'} death in ${at}${p.owner_is_trust ? ' to the trust, outside the estate' : ''}` });
  }
  if (insurance_in.length && !insurance_outside.length) notes.push('Life insurance you own counts in your taxable estate; an irrevocable life insurance trust (ILIT) keeps it out.');

  const assetTotal = assets.reduce((t, x) => t + x.amount, 0);
  const insIn = insurance_in.reduce((t, x) => t + x.amount, 0);
  const outside = insurance_outside.reduce((t, x) => t + x.amount, 0);
  const gross = assetTotal + insIn;
  const probate = [...assets, ...insurance_in].filter((x) => x.probate).reduce((t, x) => t + Math.max(0, x.amount), 0);
  const costs = a.funeral * row.deflator + a.admin_pct * probate;
  // Basic exclusion indexed with the forecast's inflation; the first spouse's unused exclusion carries over (portability).
  const married = cfg.participants.length > 1;
  const exemption = facts.exemption.amount * row.deflator + (married && a.portability ? facts.exemption.amount * firstRow.deflator : 0);
  const taxable = Math.max(0, gross - debts - costs);
  const federal_tax = taxable > exemption ? tentativeTax(taxable) - tentativeTax(exemption) : 0;
  const preTax = sum(['tax_deferred', 'hsa']);
  const heir_income_tax = preTax * a.heir_tax_rate;
  const net_to_heirs = Math.max(0, gross - debts - costs - federal_tax - heir_income_tax) + outside;
  const liquid = sum(['checking', 'cash', 'extra', 'taxable']) + insIn;
  const step_up = row.all_property.reduce((t, p) => t + (p.basis != null ? Math.max(0, p.value - p.basis) : 0), 0);

  const kids = facts.people.filter((p) => p.role === 'child');
  const heirs = kids.length
    ? kids.map((k) => ({ id: k.id, name: k.name, age: k.birth_date ? year - Number(k.birth_date.slice(0, 4)) : null, amount: net_to_heirs / kids.length }))
    : [{ id: null, name: 'Heirs', age: null, amount: net_to_heirs }];
  if (!kids.length) notes.push('No children on file, so the estate is shown going to "heirs"; add family members under People to see each share.');
  const young = heirs.filter((h) => h.age != null && h.age < 25);
  if (young.length && !facts.trusts.some((t) => t.revocable || t.type === 'testamentary')) notes.push(`${young.map((h) => `${h.name.split(' ')[0]} would be ${h.age}`).join(', ')}: without a trust, a minor's share goes to a court-supervised guardianship and passes outright at 18 (21 under a UTMA custodianship).`);
  if (federal_tax > 0 && insIn > 0) notes.push('Insurance owned by an ILIT instead of you would lower the estate tax by about 40% of the death benefit.');
  if (married && a.portability && taxable > facts.exemption.amount * row.deflator) notes.push('This uses the first spouse\u2019s unused exemption, which only carries over if an estate tax return (Form 706) is filed at the first death.');

  return { year: row.year, row, first_death_year: firstDeathYear, assets, insurance_in, insurance_outside, policies, gross, debts, debt_lines, costs, exemption, taxable, federal_tax, state_tax: 0,
    heir_income_tax, net_to_heirs, step_up, liquid, liquidity_gap: Math.max(0, federal_tax + costs + debts - liquid), outside_total: outside, heirs, notes };
}

/** The forecast with one spouse's plan ending in `year`: their income stops, the survivor's spending, Social Security and pensions change, and insurance pays. */
export function survivorConfig(seed: Seed, cfg: ForecastConfig, deceased: string, year: number): ForecastConfig {
  const by = yearOf(seed.people.find((p) => p.id === deceased)?.birth_date ?? null) ?? year - 60;
  const has = cfg.events.some((e) => e.type === 'end_of_plan' && e.owner === deceased);
  const events = has ? cfg.events.map((e) => (e.type === 'end_of_plan' && e.owner === deceased ? { ...e, age: year - by } : e))
    : [...cfg.events, { id: `survivor-${deceased}`, type: 'end_of_plan' as const, owner: deceased, age: year - by }];
  return { ...cfg, events };
}

export interface SurvivorOutcome {
  deceased: string; survivor: string; year: number; config: ForecastConfig; result: Result; row: Row; next: Row | null;
  inherited: EstateLine[]; inherited_total: number; rollover: number; debts: DebtLine[]; debts_paid: number; payments_stopped: number;
  insurance: { id: string; name: string; amount: number; to_household: boolean }[]; insurance_total: number;
  exemption: number; first_shortfall: number | null; survivor_end: number; heirs_at_end: EstateOutcome; notes: string[];
}

/**
 * Only one spouse dies, in `year`: everything passes to the survivor free of estate tax (marital deduction), life
 * insurance on the decedent pays out, and the forecast carries on for the survivor alone to their own plan age, when
 * the children inherit. Same planning-estimate basis as `estateAt`.
 */
export function survivorAt(seed: Seed, cfg: ForecastConfig, facts: EstateFacts, deceased: string, year: number, a: EstateAssumptions = DEFAULT_ASSUMPTIONS): SurvivorOutcome {
  const survivor = cfg.participants.find((p) => p !== deceased) ?? deceased;
  const base = survivorConfig(seed, cfg, deceased, year);
  // Paying off debts happens the year after the death, when the insurance arrives; payments stop after that.
  const forecastDebts = seed.debts.filter((d) => cfg.debts[d.id]?.include ?? d.default_include);
  const config: ForecastConfig = a.pay_debts
    ? { ...base, events: [...base.events, ...forecastDebts.map((d) => ({ id: `survivor-payoff-${d.id}`, type: 'pay_off_debt' as const, name: `Pay off ${d.name}`, debt_id: d.id, when: { year: year + 1 } }))] }
    : base;
  const result = simulate(seed, config);
  const row = result.rows.find((r) => r.year === year) ?? result.rows[result.rows.length - 1]!;
  const next = result.rows.find((r) => r.year === year + 1) ?? null;
  const first = (pid: string) => seed.people.find((x) => x.id === pid)?.name.split(' ')[0] ?? '';
  const inherited: EstateLine[] = [];
  const add = (label: string, amount: number) => { if (Math.abs(amount) > 0.5) inherited.push({ label, amount, probate: false }); };
  const owned = (cls: string[], who?: string) => row.accounts.filter((x) => cls.includes(x.cls) && (who === undefined || seed.accounts.find((s) => s.id === x.id)?.owner === who)).reduce((t, x) => t + x.end, 0);
  add('Cash, savings and surplus', owned(['checking', 'cash', 'extra']));
  add('Taxable investments', owned(['taxable']));
  const rollover = owned(['tax_deferred', 'roth', 'hsa'], deceased);
  add(`${first(deceased)}\u2019s retirement accounts and HSA (spousal rollover)`, rollover);
  add(`${first(survivor)}\u2019s own retirement accounts`, owned(['tax_deferred', 'roth', 'hsa']) - rollover);
  add('529 plans (successor owner)', owned(['education']));
  for (const p of row.all_property) add(p.name, p.value);
  // Cash value of policies that stay in force; a policy on the decedent pays its death benefit instead.
  for (const p of row.policies.filter((x) => x.state === 'in_force' && x.value > 0 && seed.policies?.find((s) => s.id === x.id)?.insured_id !== deceased)) add(`${p.name} cash value`, p.value);
  const debts = debtsAt(seed, config, row);
  for (const d of debts) inherited.push({ label: `Less ${d.name}${d.in_forecast ? '' : ' (not in the forecast)'}`, amount: -d.amount, probate: false });
  const paidLines = next ? next.expenses.filter((x) => x.label.startsWith('Pay off ')) : [];
  const debtsPaid = a.pay_debts ? paidLines.reduce((t, x) => t + x.amount, 0) : 0;
  const paidIds = new Set(a.pay_debts ? forecastDebts.filter((d) => debts.some((x) => x.id === d.id && x.in_forecast)).map((d) => d.id) : []);
  const paymentsStopped = seed.debts.filter((d) => paidIds.has(d.id)).reduce((t, d) => t + (cfg.debts[d.id]?.monthly_payment ?? d.monthly_payment) * 12, 0);
  const insurance = (seed.policies ?? []).filter((p) => p.insured_id === deceased).flatMap((p) => {
    const st = next?.policies.find((x) => x.id === p.id);
    if (st?.state !== 'paid') return [];
    return [{ id: p.id, name: p.name, amount: row.policies.find((x) => x.id === p.id)?.death_benefit || p.face, to_household: p.pays_household }];
  });
  const exemption = facts.exemption.amount * row.deflator;
  const deaths = deathYears(seed, config);
  const survivorEnd = deaths.find((d) => d.id === survivor)?.year ?? result.end;
  const notes: string[] = [];
  const kids = facts.people.filter((p) => p.role === 'child');
  const minors = kids.filter((k) => k.birth_date && year - Number(k.birth_date.slice(0, 4)) < 18);
  notes.push(`No estate tax at ${first(deceased)}\u2019s death: what passes to a U.S.-citizen spouse is fully deductible (the unlimited marital deduction), and New Jersey doesn\u2019t tax transfers to a spouse.`);
  notes.push(`File an estate tax return (Form 706) for ${first(deceased)}, within 9 months or up to 5 years later under Rev. Proc. 2022-32, to pass the unused exemption (about ${Math.round(exemption / 1e5) / 10}M) to ${first(survivor)}; it shelters the estate at ${first(survivor)}\u2019s death.`);
  if (rollover > 0.5) notes.push(`${first(survivor)} can roll ${first(deceased)}\u2019s IRAs and 401(k)s into an IRA of their own, so required distributions follow ${first(survivor)}\u2019s age and the 10-year rule doesn\u2019t apply.`);
  notes.push(`${first(deceased)}\u2019s share of property gets a stepped-up basis (half of anything held jointly), so gains to date on it are never taxed.`);
  if (minors.length) notes.push(`${first(survivor)} files jointly for ${year}, then can file as a qualifying surviving spouse for ${year + 1}\u2013${year + 2} with a dependent child at home (joint brackets and standard deduction), then as head of household.`);
  if (insurance.some((i) => !i.to_household)) notes.push('Some insurance names a trust or other beneficiaries, so it isn\u2019t added to the survivor\u2019s savings here.');
  if (a.pay_debts && debtsPaid > 0.5) notes.push(`${first(survivor)} pays off ${paidLines.map((x) => x.label.replace(/^Pay off /, '')).join(', ')} in ${year + 1} (${Math.round(debtsPaid).toLocaleString('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 })}) from the insurance and savings, so about ${Math.round(paymentsStopped).toLocaleString('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 })} a year in loan payments stop; property taxes and insurance carry on.`);
  else if (debts.length) notes.push(`Debts are kept: ${first(survivor)} keeps making the payments from one income. Turn on "pay off debts" to clear them with the insurance instead.`);
  if (debts.some((d) => !d.in_forecast)) notes.push(`${debts.filter((d) => !d.in_forecast).map((d) => d.name).join(', ')} isn't in the forecast, so it's counted at today's balance and isn't paid off here.`);
  notes.push(`Retitle accounts and update ${first(survivor)}\u2019s own beneficiary designations, will and guardianship nominations, which likely name ${first(deceased)} first.`);
  return {
    deceased, survivor, year, config, result, row, next, inherited, inherited_total: inherited.reduce((t, x) => t + x.amount, 0), rollover, debts, debts_paid: debtsPaid, payments_stopped: paymentsStopped,
    insurance, insurance_total: insurance.filter((i) => i.to_household).reduce((t, x) => t + x.amount, 0), exemption,
    first_shortfall: result.rows.find((r) => r.year > year && r.shortfall > 1)?.year ?? null, survivor_end: survivorEnd,
    heirs_at_end: estateAt(seed, config, result, facts, survivorEnd, year, a), notes,
  };
}

export interface CheckItem { key: string; ok: boolean; title: string; detail: string; tab?: string }
/** Estate readiness from the records: documents, guardians, designations and insurance. */
export function readiness(facts: EstateFacts, cfg: ForecastConfig | null): CheckItem[] {
  const adults = facts.people.filter((p) => p.role === 'adult');
  const kids = facts.people.filter((p) => p.role === 'child');
  const minors = kids.filter((k) => k.birth_date && facts.year - Number(k.birth_date.slice(0, 4)) < 18);
  const doc = (pid: string, kinds: string[]) => facts.documents.some((d) => d.person_id === pid && kinds.includes(d.kind) && d.status === 'executed');
  const first = (n: string) => n.split(' ')[0];
  const out: CheckItem[] = [];
  for (const p of adults) {
    out.push({ key: `will:${p.id}`, ok: doc(p.id, ['will', 'revocable_trust']), title: `Will or living trust for ${first(p.name)}`, detail: 'Without one, New Jersey intestacy rules decide who inherits and who is in charge.', tab: 'documents' });
    out.push({ key: `poa:${p.id}`, ok: doc(p.id, ['poa_financial']), title: `Financial power of attorney for ${first(p.name)}`, detail: 'Lets someone pay bills and manage accounts if they can\u2019t.', tab: 'documents' });
    out.push({ key: `hc:${p.id}`, ok: doc(p.id, ['healthcare_directive', 'healthcare_proxy']), title: `Healthcare directive and proxy for ${first(p.name)}`, detail: 'Medical decisions and end-of-life wishes.', tab: 'documents' });
  }
  if (minors.length) out.push({ key: 'guardian', ok: facts.roles.some((r) => r.kind === 'guardian'), title: `Guardian named for ${minors.map((m) => first(m.name)).join(' and ')}`, detail: 'Who raises the children if both parents die.', tab: 'roles' });
  out.push({ key: 'executor', ok: facts.roles.some((r) => r.kind === 'executor' || r.kind === 'successor_trustee'), title: 'Executor or successor trustee named', detail: 'Who settles the estate.', tab: 'roles' });
  const missing = facts.accounts.filter((a) => a.retirement && !a.has_beneficiary);
  out.push({ key: 'ben:accounts', ok: !missing.length, title: 'Beneficiaries on retirement accounts', detail: missing.length ? `Missing on ${missing.map((a) => a.name).join(', ')}. Designations override the will; without one the account goes through probate and loses stretch options.` : 'Every retirement account names a beneficiary.', tab: 'beneficiaries' });
  const polMissing = facts.policies.filter((p) => !p.has_beneficiary);
  if (facts.policies.length) out.push({ key: 'ben:policies', ok: !polMissing.length, title: 'Beneficiaries on life insurance', detail: polMissing.length ? `Missing on ${polMissing.map((p) => p.name).join(', ')}.` : 'Every policy names a beneficiary.', tab: 'beneficiaries' });
  if (kids.length && facts.policies.length) {
    const youngest = Math.max(...kids.map((k) => Number(k.birth_date?.slice(0, 4) ?? 0)));
    const short = facts.policies.filter((p) => p.term_end && Number(p.term_end.slice(0, 4)) < youngest + 22);
    out.push({ key: 'term', ok: !short.length, title: 'Life insurance lasts until the kids are through college', detail: short.length ? `${short.map((p) => `${p.name} ends ${p.term_end!.slice(0, 4)}`).join('; ')}; the youngest turns 22 in ${youngest + 22}.` : 'Coverage runs past the youngest turning 22.' });
  }
  if (kids.length) out.push({ key: 'trust', ok: facts.trusts.length > 0, title: 'A trust for the children\u2019s inheritance', detail: 'Holds and manages their shares until the ages you choose instead of outright at 18.', tab: 'trusts' });
  if (!cfg) out.push({ key: 'forecast', ok: false, title: 'A forecast', detail: 'The outlook projects your estate from Planning \u203a Forecasting; it uses today\u2019s balances until you build one.' });
  return out;
}

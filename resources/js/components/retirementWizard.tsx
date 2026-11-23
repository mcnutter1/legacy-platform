import { useEffect, useMemo, useState } from 'react';
import { api, ws } from '../api/client';
import { useCommand } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Dialog, FormError, Money, Notice } from './ui';
import { ClaimTable, EVENT_KINDS, SsSummary, type Dashboard, type PayInfo, type PlanEvent, type SsEstimate } from './retirement';
import { money } from '../lib/format';
import { parseEarnings } from '../lib/ssa';

const STEPS = ['People', 'Social Security', 'Spending', 'Income & windfalls', 'Savings & investing', 'Review'] as const;

const OUTLOOK: Record<string, { label: string; hint: string; classes: Record<string, { mean: number; sd: number }> | null }> = {
  conservative: { label: 'Conservative', hint: 'Stocks 5.5%, bonds 3.5%, cash 2.5% a year', classes: {
    us_equity: { mean: 0.055, sd: 0.16 }, intl_equity: { mean: 0.055, sd: 0.18 }, bonds: { mean: 0.035, sd: 0.06 }, cash: { mean: 0.025, sd: 0.01 }, real_estate: { mean: 0.045, sd: 0.14 }, alternatives: { mean: 0.05, sd: 0.12 } } },
  balanced: { label: 'Balanced (default)', hint: 'Stocks 7%, bonds 4%, cash 3% a year', classes: null },
  optimistic: { label: 'Optimistic', hint: 'Stocks 8%, bonds 4.5%, cash 3% a year', classes: {
    us_equity: { mean: 0.08, sd: 0.16 }, intl_equity: { mean: 0.075, sd: 0.18 }, bonds: { mean: 0.045, sd: 0.06 }, cash: { mean: 0.03, sd: 0.01 }, real_estate: { mean: 0.065, sd: 0.14 }, alternatives: { mean: 0.07, sd: 0.12 } } },
};

interface WPerson {
  id: string; name: string; include: boolean; birth_date: string; original_birth_date: string | null; edit_version: number; retire_age: string; death_age: string; ss_claim_age: number; salary: string; pay?: PayInfo;
  ss_mode: 'earnings' | 'statement' | 'none'; earnings: Record<string, number>; paste: string; statement_pia: string; future_earnings: string; profile_id?: string; profile_version?: number;
  w2: Record<string, number>; pension: { annual: string; start_age: string; cola: string; survivor_pct: string };
}
interface Stream { label: string; amount: string; start_year: string; end_year: string; tax: string; indexed: boolean }
interface WState {
  people: WPerson[]; current_spending: string; retirement_pct: string; essential_pct: string; slow_down: boolean; hc_pre65: string; hc_65: string; survivor_pct: string;
  events: (PlanEvent & { when: 'year' | 'age' })[]; streams: Stream[]; contributions: Record<string, string>; matches: Record<string, string>;
  inflation: string; outlook: string; min_cash: string; roth_annual: string; roth_start: string; roth_end: string; guardrails: boolean;
}

const s = (v: unknown) => (v === null || v === undefined ? '' : String(v));
const n = (v: string) => (v.trim() === '' ? null : Number(v.replace(/[$,\s]/g, '')));

function initial(d: Dashboard): WState {
  const a = (d.scenario?.assumptions ?? {}) as Record<string, unknown>;
  const wz = (a.wizard ?? {}) as Record<string, unknown>;
  const st = (d.scenario?.strategy ?? {}) as Record<string, unknown>;
  const planned = d.plan?.participant_person_ids;
  const people: WPerson[] = d.household.filter((h) => h.age === null || h.age >= 18).map((h) => {
    const p = d.people.find((x) => x.id === h.id);
    const prof = p?.ss_profile;
    const hasEarnings = prof && Object.keys(prof.earnings ?? {}).length > 0;
    return {
      id: h.id, name: h.name, include: planned ? planned.includes(h.id) : true, birth_date: h.birth_date ?? '', original_birth_date: h.birth_date, edit_version: h.edit_version,
      retire_age: s(p?.retire_age ?? 65), death_age: s(p?.death_age ?? h.life_expectancy_age ?? 95), ss_claim_age: p?.ss_claim_age ?? 67,
      salary: p?.salary ? s(Math.round(p.salary)) : h.pay?.base ? s(Math.round(h.pay.base)) : '', pay: h.pay,
      ss_mode: p?.no_social_security ? 'none' : hasEarnings ? 'earnings' : prof?.statement_pia || p?.ss_pia_override ? 'statement' : 'earnings',
      earnings: (prof?.earnings as Record<string, number>) ?? {}, paste: '', statement_pia: s(prof?.statement_pia ?? p?.ss_pia_override), future_earnings: s(prof?.future_earnings),
      profile_id: prof?.id, profile_version: prof?.edit_version, w2: h.w2_earnings ?? {},
      pension: { annual: s(p?.pension?.annual), start_age: s(p?.pension?.start_age ?? 65), cola: s(p?.pension?.cola ?? 0), survivor_pct: s(p?.pension?.survivor_pct ?? 0.5) },
    };
  });
  const ess = Number(a.essential_spending ?? 0);
  const disc = Number(a.discretionary_spending ?? 0);
  const baseline = d.spending?.annualized ? Math.round(d.spending.annualized / 1000) * 1000 : 0;
  const contributions: Record<string, string> = {};
  const matches: Record<string, string> = {};
  const accts = (a.accounts ?? {}) as Record<string, { annual_contribution?: number; employer_match?: number }>;
  for (const acc of d.accounts) {
    contributions[acc.id] = s(accts[acc.id]?.annual_contribution ?? (acc.payroll_contribution || ''));
    matches[acc.id] = s(accts[acc.id]?.employer_match ?? (acc.payroll_match || ''));
  }
  const returns = (a.returns ?? {}) as { classes?: Record<string, { mean: number }> };
  const outlook = (wz.outlook as string) ?? (returns.classes ? 'custom' : 'balanced');
  const roth = st as { roth_conversion_annual?: number; roth_conversion_start?: number; roth_conversion_end?: number; min_cash?: number; guardrails?: { enabled?: boolean } };
  return {
    people, current_spending: s(wz.current_spending ?? (ess + disc || baseline || '')), retirement_pct: s(wz.retirement_pct ?? 100), essential_pct: s(wz.essential_pct ?? (ess + disc ? Math.round((ess / (ess + disc)) * 100) : 70)),
    slow_down: (wz.slow_down as boolean) ?? true, hc_pre65: s(a.healthcare_pre65 ?? 15000), hc_65: s(a.healthcare_65 ?? 7000), survivor_pct: s(Math.round(Number(a.survivor_multiplier ?? 0.75) * 100)),
    events: (d.scenario?.events ?? []).map((e) => ({ ...e, when: e.year ? 'year' : 'age' })),
    streams: ((a.streams ?? []) as { label: string; amount: number; start_year: number; end_year: number; tax: string; growth?: number }[]).map((x) => ({
      label: x.label, amount: s(x.amount), start_year: s(x.start_year), end_year: s(x.end_year), tax: x.tax ?? 'ordinary', indexed: (x.growth ?? 0) > 0 })),
    contributions, matches, inflation: s(Number(a.inflation ?? 0.025) * 100), outlook, min_cash: s(roth.min_cash ?? 25000),
    roth_annual: s(roth.roth_conversion_annual ?? ''), roth_start: s(roth.roth_conversion_start ?? ''), roth_end: s(roth.roth_conversion_end ?? ''), guardrails: roth.guardrails?.enabled ?? false,
  };
}

export function RetirementWizard({ data, open, onClose, startStep = 0, onSaved }: { data: Dashboard; open: boolean; onClose: () => void; startStep?: number; onSaved: () => void }) {
  const [step, setStep] = useState(startStep);
  const [w, setW] = useState<WState>(() => initial(data));
  useEffect(() => { if (open) { setW(initial(data)); setStep(startStep); } }, [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const save = useCommand<Record<string, unknown>, { plan_id: string; scenario_id: string }>('planning/retirement/setup');
  const included = w.people.filter((p) => p.include);
  const setP = (id: string, patch: Partial<WPerson>) => setW((x) => ({ ...x, people: x.people.map((p) => (p.id === id ? { ...p, ...patch } : p)) }));
  const problems = validate(w, step);

  const submit = () => {
    const by = (p: WPerson) => Number(p.birth_date.slice(0, 4));
    const retireYears = included.map((p) => by(p) + Number(p.retire_age));
    const fullyRetired = Math.max(...retireYears);
    const oldest = Math.min(...included.map(by));
    const r = Number(w.retirement_pct) / 100;
    const phases = [{ from_year: fullyRetired, multiplier: r }];
    if (w.slow_down) phases.push({ from_year: oldest + 75, multiplier: r * 0.9 }, { from_year: oldest + 85, multiplier: r * 0.8 });
    phases.sort((x, y) => x.from_year - y.from_year);
    const cur = n(w.current_spending) ?? 0;
    const essPct = Number(w.essential_pct) / 100;
    const prev = (data.scenario?.assumptions ?? {}) as Record<string, unknown>;
    const accounts: Record<string, { annual_contribution?: number; employer_match?: number }> = { ...((prev.accounts ?? {}) as Record<string, object>) };
    for (const acc of data.accounts) {
      const c = n(w.contributions[acc.id] ?? '');
      const m = n(w.matches[acc.id] ?? '');
      const changed = c !== null && c !== acc.payroll_contribution;
      if (changed || m) accounts[acc.id] = { ...(changed ? { annual_contribution: c! } : {}), ...(m ? { employer_match: m } : {}) };
      else delete accounts[acc.id];
    }
    const infl = Number(w.inflation) / 100;
    const outlook = OUTLOOK[w.outlook];
    const assumptions: Record<string, unknown> = {
      ...prev, inflation: infl, essential_spending: Math.round(cur * essPct), discretionary_spending: Math.round(cur * (1 - essPct)),
      healthcare_pre65: n(w.hc_pre65) ?? 0, healthcare_65: n(w.hc_65) ?? 0, survivor_multiplier: Number(w.survivor_pct) / 100, spending_phases: phases,
      streams: w.streams.filter((x) => x.label && n(x.amount)).map((x) => ({ label: x.label, amount: n(x.amount), start_year: Number(x.start_year), end_year: Number(x.end_year), tax: x.tax, growth: x.indexed ? infl : 0 })),
      accounts, wizard: { current_spending: cur, retirement_pct: Number(w.retirement_pct), essential_pct: Number(w.essential_pct), slow_down: w.slow_down, outlook: w.outlook },
    };
    if (outlook) {
      if (outlook.classes) assumptions.returns = { classes: outlook.classes };
      else delete assumptions.returns;
    }
    const strategy = { ...(data.scenario?.strategy ?? {}), min_cash: n(w.min_cash) ?? 25000, roth_conversion_annual: n(w.roth_annual) ?? 0,
      roth_conversion_start: n(w.roth_start), roth_conversion_end: n(w.roth_end), guardrails: { enabled: w.guardrails, upper_rate: 0.06, cut: 0.1 } };
    save.mutate({
      plan_id: data.plan?.id, plan_version: data.plan?.edit_version, scenario_id: data.scenario?.id, scenario_version: data.scenario?.edit_version,
      participants: included.map((p) => p.id),
      people: included.map((p) => ({
        id: p.id, ...(p.birth_date && p.birth_date !== p.original_birth_date ? { birth_date: p.birth_date, edit_version: p.edit_version } : {}),
        retire_age: Number(p.retire_age), death_age: Number(p.death_age), ss_claim_age: p.ss_claim_age,
        // Matching payroll is not saved, so the plan keeps following paychecks as they change.
        salary: p.pay?.base && n(p.salary) === Math.round(p.pay.base) ? null : n(p.salary), no_social_security: p.ss_mode === 'none',
        ...(p.ss_mode === 'none' ? {} : { ss: { earnings: p.ss_mode === 'earnings' ? p.earnings : {}, statement_pia: p.ss_mode === 'statement' ? n(p.statement_pia) : null,
          future_earnings: n(p.future_earnings), source: p.ss_mode === 'statement' || Object.keys(p.earnings).length ? 'ssa_statement' : 'manual', profile_id: p.profile_id, profile_version: p.profile_version } }),
        ...(n(p.pension.annual) ? { pension: { annual: n(p.pension.annual), start_age: Number(p.pension.start_age || 65), cola: Number(p.pension.cola || 0), survivor_pct: Number(p.pension.survivor_pct || 0) } } : {}),
      })),
      assumptions, strategy,
      events: w.events.filter((e) => e.amount > 0).map(({ when, ...e }) => (when === 'year' ? { ...e, age: undefined, person: undefined } : { ...e, year: undefined })),
    }, { onSuccess: () => { onSaved(); onClose(); } });
  };

  return (
    <Dialog open={open} onClose={onClose} title="Retirement plan" wide>
      <div className="px-6 py-4">
        <ol className="mb-5 flex flex-wrap gap-2 text-xs" aria-label="Steps">
          {STEPS.map((t, i) => (
            <li key={t}><button className={`rounded-full px-3 py-1 ${i === step ? 'bg-pine text-white' : i < step ? 'bg-pine-tint text-pine' : 'bg-sunken text-ink-soft'}`} aria-current={i === step ? 'step' : undefined}
              onClick={() => setStep(i)}>{i + 1}. {t}</button></li>
          ))}
        </ol>
        <div className="max-h-[65vh] overflow-y-auto pr-1">
          {step === 0 && <PeopleStep w={w} setP={setP} />}
          {step === 1 && <SocialSecurityStep w={w} setP={setP} />}
          {step === 2 && <SpendingStep w={w} setW={setW} data={data} />}
          {step === 3 && <IncomeStep w={w} setW={setW} />}
          {step === 4 && <SavingsStep w={w} setW={setW} data={data} />}
          {step === 5 && <ReviewStep w={w} data={data} />}
        </div>
        {problems.length > 0 && <Notice tone="warning">{problems.join(' ')}</Notice>}
        <FormError error={save.error} />
        <div className="mt-4 flex items-center justify-between border-t border-line pt-4">
          <button className="btn-ghost" onClick={() => (step === 0 ? onClose() : setStep(step - 1))}>{step === 0 ? 'Cancel' : 'Back'}</button>
          {step < STEPS.length - 1
            ? <button className="btn-primary" disabled={problems.length > 0} onClick={() => setStep(step + 1)}>Next: {STEPS[step + 1]}</button>
            : <button className="btn-primary" disabled={save.isPending || validate(w, -1).length > 0} onClick={submit}>{save.isPending ? 'Saving…' : 'Save and run projection'}</button>}
        </div>
      </div>
    </Dialog>
  );
}

function validate(w: WState, step: number): string[] {
  const out: string[] = [];
  const inc = w.people.filter((p) => p.include);
  if ((step === 0 || step === -1) && inc.length === 0) out.push('Choose at least one person.');
  if (step === 0 || step === -1) {
    for (const p of inc) {
      if (!p.birth_date) out.push(`Enter ${p.name}'s birth date.`);
      if (!(Number(p.death_age) > Number(p.retire_age))) out.push(`${p.name}'s planning age must be after retirement.`);
      if (Number(p.retire_age) < 30 || Number(p.retire_age) > 85) out.push(`${p.name}'s retirement age must be 30-85.`);
    }
  }
  if ((step === 2 || step === -1) && !(n(w.current_spending) ?? 0)) out.push('Enter your annual spending.');
  return out;
}

function PeopleStep({ w, setP }: { w: WState; setP: (id: string, p: Partial<WPerson>) => void }) {
  return (
    <div className="space-y-4">
      <p className="text-sm text-ink-soft">Who is in the plan, when each of you wants to stop working, and how long to plan for. Planning to an older age is safer: about 1 in 4 people who reach 65 live past 90, and for a couple the chance that one of you reaches 92 is roughly 50%.</p>
      {w.people.map((p) => (
        <fieldset key={p.id} className="rounded-xl border border-line p-4">
          <legend className="px-1"><label className="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" checked={p.include} onChange={(e) => setP(p.id, { include: e.target.checked })} /> {p.name}</label></legend>
          {p.include && (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-4">
              <label className="field"><span>Birth date</span><input type="date" value={p.birth_date} onChange={(e) => setP(p.id, { birth_date: e.target.value })} /></label>
              <label className="field"><span>Retire at age</span><input inputMode="numeric" value={p.retire_age} onChange={(e) => setP(p.id, { retire_age: e.target.value })} />
                {p.birth_date && <small className="text-xs text-muted">in {Number(p.birth_date.slice(0, 4)) + Number(p.retire_age || 0)}</small>}</label>
              <label className="field"><span>Plan to age</span><input inputMode="numeric" value={p.death_age} onChange={(e) => setP(p.id, { death_age: e.target.value })} />
                <small className="text-xs text-muted">92-95 is typical</small></label>
              <label className="field"><span>Base pay / year</span><input inputMode="decimal" value={p.salary} onChange={(e) => setP(p.id, { salary: e.target.value })} placeholder="0 if not working" />
                <small className="text-xs text-muted">{p.pay?.base ? `From payroll${p.pay.employers.length ? ` (${p.pay.employers.join(', ')})` : ''}; grows 3%/yr` : 'No paychecks on file; enter it'}</small></label>
              {p.pay && p.pay.gross > 0 && (
                <p className="col-span-full rounded-lg bg-sunken px-3 py-2 text-xs text-ink-soft">
                  Current pay from paychecks{p.pay.as_of ? ` through ${p.pay.as_of}` : ''}: base {money(p.pay.base)}{p.pay.bonus ? ` + bonus ${money(p.pay.bonus)}` : ''}{p.pay.equity ? ` + stock vesting ${money(p.pay.equity)}` : ''} = <strong>{money(p.pay.gross)}</strong> a year;
                  take-home about {money(p.pay.take_home)}{p.pay.pretax_401k + p.pay.roth_401k ? `; 401(k) ${money(p.pay.pretax_401k + p.pay.roth_401k)}${p.pay.employer_match ? ` + ${money(p.pay.employer_match)} match` : ''}` : ''}.
                  <span className="block text-muted">{p.pay.basis.join('; ')}.</span>
                </p>
              )}
            </div>
          )}
        </fieldset>
      ))}
    </div>
  );
}

function SocialSecurityStep({ w, setP }: { w: WState; setP: (id: string, p: Partial<WPerson>) => void }) {
  return (
    <div className="space-y-5">
      <p className="text-sm text-ink-soft">
        The most accurate estimate comes from your earnings record. Sign in at <a className="link" href="https://www.ssa.gov/myaccount/" target="_blank" rel="noreferrer noopener">ssa.gov/myaccount</a>,
        open <em>Earnings record</em>, select the table and paste it below. We index each year's earnings to wages, take your best 35 years and apply the benefit formula, then project your current pay until you retire.
      </p>
      {w.people.filter((p) => p.include).map((p) => <SsPerson key={p.id} p={p} setP={setP} />)}
    </div>
  );
}

function SsPerson({ p, setP }: { p: WPerson; setP: (id: string, x: Partial<WPerson>) => void }) {
  const { id: wsId } = useWorkspace();
  const [est, setEst] = useState<SsEstimate | null>(null);
  const [err, setErr] = useState<unknown>(null);
  const by = Number(p.birth_date.slice(0, 4));
  const future = n(p.future_earnings) ?? n(p.salary) ?? 0;
  const key = JSON.stringify([p.birth_date, p.ss_mode, p.earnings, p.statement_pia, future, p.retire_age]);
  useEffect(() => {
    if (!p.birth_date || p.ss_mode === 'none') { setEst(null); return; }
    const ctl = new AbortController();
    const t = setTimeout(() => {
      api<{ data: SsEstimate }>(ws(wsId, 'planning/social-security/estimate'), { method: 'POST', signal: ctl.signal, body: {
        birth_date: p.birth_date, earnings: p.ss_mode === 'earnings' ? p.earnings : {}, future_earnings: p.ss_mode === 'earnings' ? future : 0,
        retire_year: by + Number(p.retire_age || 65), statement_pia: p.ss_mode === 'statement' ? n(p.statement_pia) : null } })
        .then((r) => { setEst(r.data); setErr(null); }).catch((e) => { if (!ctl.signal.aborted) setErr(e); });
    }, 350);
    return () => { clearTimeout(t); ctl.abort(); };
  }, [key, wsId]); // eslint-disable-line react-hooks/exhaustive-deps
  const years = Object.keys(p.earnings).sort();
  const w2Years = Object.keys(p.w2).filter((y) => !(y in p.earnings));
  return (
    <fieldset className="rounded-xl border border-line p-4">
      <legend className="px-1 text-sm font-semibold">{p.name}</legend>
      <div role="radiogroup" className="mb-3 flex flex-wrap gap-4 text-sm">
        {([['earnings', 'Earnings record (best)'], ['statement', 'Benefit from my SSA statement'], ['none', 'Not covered by Social Security']] as const).map(([v, l]) => (
          <label key={v} className="flex items-center gap-2"><input type="radio" checked={p.ss_mode === v} onChange={() => setP(p.id, { ss_mode: v })} /> {l}</label>
        ))}
      </div>
      {p.ss_mode === 'earnings' && (
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
          <div>
            <label className="field"><span>Paste the earnings table</span>
              <textarea rows={5} className="font-mono text-xs" value={p.paste} placeholder={'2023\t$160,200\t$185,000\n2024\t$168,600\t$190,000'}
                onChange={(e) => { const parsed = parseEarnings(e.target.value); setP(p.id, { paste: e.target.value, earnings: Object.keys(parsed).length ? { ...p.earnings, ...parsed } : p.earnings }); }} /></label>
            <div className="mt-2 flex flex-wrap gap-2">
              {w2Years.length > 0 && <button type="button" className="btn-secondary btn-sm" onClick={() => setP(p.id, { earnings: { ...Object.fromEntries(w2Years.map((y) => [y, p.w2[y]!])), ...p.earnings } })}>Add {w2Years.length} year{w2Years.length === 1 ? '' : 's'} from W-2s</button>}
              {years.length > 0 && <button type="button" className="btn-ghost btn-sm" onClick={() => setP(p.id, { earnings: {}, paste: '' })}>Clear {years.length} years</button>}
            </div>
            <label className="field mt-3"><span>Pay until retirement (today's dollars)</span><input inputMode="decimal" value={p.future_earnings} placeholder={p.salary ? `${money(Number(p.salary))} (current pay)` : '0'} onChange={(e) => setP(p.id, { future_earnings: e.target.value })} /></label>
          </div>
          <div>
            <p className="text-xs text-muted">{years.length ? `${years.length} years on record (${years[0]}-${years[years.length - 1]})` : 'No years entered yet.'}</p>
            {years.length > 0 && (
              <div className="table-wrap mt-1 max-h-44 overflow-y-auto"><table className="data-table text-xs"><tbody>
                {years.slice().reverse().map((y) => (
                  <tr key={y}><td className="num">{y}</td><td className="text-right">
                    <input aria-label={`Earnings ${y}`} className="w-28 text-right" inputMode="decimal" value={p.earnings[y]} onChange={(e) => setP(p.id, { earnings: { ...p.earnings, [y]: Number(e.target.value.replace(/[$,]/g, '')) || 0 } })} /></td></tr>
                ))}
              </tbody></table></div>
            )}
            {est && est.missing_years.length > 0 && <p className="mt-2 text-xs text-warning">No earnings entered for {est.missing_years.length} working year{est.missing_years.length === 1 ? '' : 's'} ({est.missing_years.slice(0, 6).join(', ')}{est.missing_years.length > 6 ? '…' : ''}); they count as zero.</p>}
          </div>
        </div>
      )}
      {p.ss_mode === 'statement' && (
        <label className="field max-w-xs"><span>Monthly benefit at full retirement age</span><input inputMode="decimal" value={p.statement_pia} onChange={(e) => setP(p.id, { statement_pia: e.target.value })} />
          <small className="text-xs text-muted">From your Social Security Statement; this is your PIA.</small></label>
      )}
      {p.ss_mode !== 'none' && (
        <div className="mt-4 space-y-3">
          <FormError error={err} />
          {est && <SsSummary ss={est} />}
          {est && est.pia > 0 && (
            <>
              <label className="field max-w-md"><span>Start benefits at age {p.ss_claim_age}</span>
                <input type="range" min={62} max={70} step={1} value={p.ss_claim_age} onChange={(e) => setP(p.id, { ss_claim_age: Number(e.target.value) })} /></label>
              <ClaimTable ss={est} birthYear={est.birth_year} deathAge={Number(p.death_age) || 92} chosen={p.ss_claim_age} onPick={(age) => setP(p.id, { ss_claim_age: age })} />
            </>
          )}
        </div>
      )}
    </fieldset>
  );
}

function SpendingStep({ w, setW, data }: { w: WState; setW: (f: (x: WState) => WState) => void; data: Dashboard }) {
  const b = data.spending;
  const set = (k: keyof WState, v: unknown) => setW((x) => ({ ...x, [k]: v }));
  const cur = n(w.current_spending) ?? 0;
  const ret = cur * Number(w.retirement_pct || 0) / 100;
  return (
    <div className="space-y-4">
      <div className="rounded-xl bg-sunken p-4">
        <h3 className="text-sm font-semibold">Your burn rate</h3>
        {b && b.complete_months > 0 ? (
          <>
            <p className="mt-1 text-sm">Over {b.complete_months} full month{b.complete_months === 1 ? '' : 's'} you spent about <strong><Money value={b.monthly_average} />/month</strong> (<Money value={b.annualized} />/year), excluding mortgage and loan payments, which the plan takes from your debts.</p>
            <ul className="mt-2 grid grid-cols-2 gap-x-6 text-xs sm:grid-cols-3">{b.by_category.slice(0, 9).map((c) => <li key={c.category} className="flex justify-between"><span>{c.category}</span><Money value={c.monthly} /></li>)}</ul>
            <button className="btn-secondary btn-sm mt-3" onClick={() => set('current_spending', String(Math.round(b.annualized / 1000) * 1000))}>Use {money(Math.round(b.annualized / 1000) * 1000)} a year</button>
          </>
        ) : <p className="mt-1 text-sm text-muted">No categorized spending yet; enter an estimate. Connect Monarch to calculate it from your transactions.</p>}
      </div>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <label className="field"><span>Household spending today / year</span><input inputMode="decimal" value={w.current_spending} onChange={(e) => set('current_spending', e.target.value)} />
          <small className="text-xs text-muted">Excluding mortgage, loans, taxes and savings</small></label>
        <label className="field"><span>In retirement, spend (% of today)</span><input inputMode="numeric" value={w.retirement_pct} onChange={(e) => set('retirement_pct', e.target.value)} />
          <small className="text-xs text-muted">{money(ret)} a year in today's dollars; 70-100% is common</small></label>
        <label className="field"><span>Essential share (%)</span><input inputMode="numeric" value={w.essential_pct} onChange={(e) => set('essential_pct', e.target.value)} />
          <small className="text-xs text-muted">Housing, food, utilities, insurance; the rest is discretionary</small></label>
        <label className="field"><span>Healthcare before Medicare, per person / year</span><input inputMode="decimal" value={w.hc_pre65} onChange={(e) => set('hc_pre65', e.target.value)} />
          <small className="text-xs text-muted">Only after you retire; marketplace plans run $10-20k</small></label>
        <label className="field"><span>Healthcare from 65, per person / year</span><input inputMode="decimal" value={w.hc_65} onChange={(e) => set('hc_65', e.target.value)} />
          <small className="text-xs text-muted">Medicare Parts B and D plus Medigap ≈ $6-8k; rises 5%/yr</small></label>
        <label className="field"><span>Survivor spending (%)</span><input inputMode="numeric" value={w.survivor_pct} onChange={(e) => set('survivor_pct', e.target.value)} />
          <small className="text-xs text-muted">After the first death; 70-80% is typical</small></label>
      </div>
      <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={w.slow_down} onChange={(e) => set('slow_down', e.target.checked)} />
        <span>Spend less as we age: 10% less from 75 and 20% less from 85 (the typical "go-go, slow-go, no-go" pattern).</span></label>
    </div>
  );
}

function IncomeStep({ w, setW }: { w: WState; setW: (f: (x: WState) => WState) => void }) {
  const inc = w.people.filter((p) => p.include);
  const setEvent = (i: number, patch: Partial<WState['events'][number]>) => setW((x) => ({ ...x, events: x.events.map((e, j) => (j === i ? { ...e, ...patch } : e)) }));
  const setStream = (i: number, patch: Partial<Stream>) => setW((x) => ({ ...x, streams: x.streams.map((e, j) => (j === i ? { ...e, ...patch } : e)) }));
  const year = new Date().getFullYear();
  return (
    <div className="space-y-6">
      <section>
        <h3 className="text-sm font-semibold">Pensions</h3>
        <div className="mt-2 space-y-2">
          {inc.map((p) => (
            <div key={p.id} className="grid grid-cols-2 items-end gap-3 sm:grid-cols-5">
              <span className="text-sm">{p.name}</span>
              <label className="field"><span>Annual pension</span><input inputMode="decimal" value={p.pension.annual} onChange={(e) => setW((x) => ({ ...x, people: x.people.map((q) => (q.id === p.id ? { ...q, pension: { ...q.pension, annual: e.target.value } } : q)) }))} /></label>
              <label className="field"><span>From age</span><input inputMode="numeric" value={p.pension.start_age} onChange={(e) => setW((x) => ({ ...x, people: x.people.map((q) => (q.id === p.id ? { ...q, pension: { ...q.pension, start_age: e.target.value } } : q)) }))} /></label>
              <label className="field"><span>COLA (0.02 = 2%)</span><input inputMode="decimal" value={p.pension.cola} onChange={(e) => setW((x) => ({ ...x, people: x.people.map((q) => (q.id === p.id ? { ...q, pension: { ...q.pension, cola: e.target.value } } : q)) }))} /></label>
              <label className="field"><span>Survivor share (0.5 = 50%)</span><input inputMode="decimal" value={p.pension.survivor_pct} onChange={(e) => setW((x) => ({ ...x, people: x.people.map((q) => (q.id === p.id ? { ...q, pension: { ...q.pension, survivor_pct: e.target.value } } : q)) }))} /></label>
            </div>
          ))}
        </div>
      </section>
      <section>
        <h3 className="text-sm font-semibold">Other income</h3>
        <p className="text-xs text-muted">Part-time or consulting work, annuities, royalties. Rental income comes from your properties.</p>
        {w.streams.map((x, i) => (
          <div key={i} className="mt-2 grid grid-cols-2 items-end gap-3 sm:grid-cols-6">
            <label className="field sm:col-span-2"><span>Description</span><input value={x.label} onChange={(e) => setStream(i, { label: e.target.value })} /></label>
            <label className="field"><span>Per year</span><input inputMode="decimal" value={x.amount} onChange={(e) => setStream(i, { amount: e.target.value })} /></label>
            <label className="field"><span>From</span><input inputMode="numeric" value={x.start_year} onChange={(e) => setStream(i, { start_year: e.target.value })} /></label>
            <label className="field"><span>Through</span><input inputMode="numeric" value={x.end_year} onChange={(e) => setStream(i, { end_year: e.target.value })} /></label>
            <div className="flex items-center gap-2 pb-2 text-xs"><label className="flex items-center gap-1"><input type="checkbox" checked={x.indexed} onChange={(e) => setStream(i, { indexed: e.target.checked })} /> Rises with inflation</label>
              <button className="btn-ghost btn-sm" aria-label="Remove income" onClick={() => setW((s2) => ({ ...s2, streams: s2.streams.filter((_, j) => j !== i) }))}>✕</button></div>
          </div>
        ))}
        <button className="btn-secondary btn-sm mt-2" onClick={() => setW((x) => ({ ...x, streams: [...x.streams, { label: '', amount: '', start_year: String(year + 1), end_year: String(year + 5), tax: 'ordinary', indexed: true }] }))}>Add income</button>
      </section>
      <section>
        <h3 className="text-sm font-semibold">Windfalls and big expenses</h3>
        <p className="text-xs text-muted">Inheritances, selling a business, college, a new car, a wedding. Amounts are in today's dollars; we grow them with inflation to the year they happen.</p>
        {w.events.map((e, i) => (
          <div key={i} className="mt-2 grid grid-cols-2 items-end gap-3 rounded-lg border border-line p-3 sm:grid-cols-6">
            <label className="field sm:col-span-2"><span>What</span>
              <select value={e.kind} onChange={(ev) => setEvent(i, { kind: ev.target.value, tax: EVENT_KINDS.find((k) => k.id === ev.target.value)?.tax })}>{EVENT_KINDS.map((k) => <option key={k.id} value={k.id}>{k.label}</option>)}</select></label>
            <label className="field sm:col-span-2"><span>Label</span><input value={e.label ?? ''} onChange={(ev) => setEvent(i, { label: ev.target.value })} /></label>
            <label className="field"><span>Amount</span><input inputMode="decimal" value={e.amount || ''} onChange={(ev) => setEvent(i, { amount: Number(ev.target.value.replace(/[$,]/g, '')) || 0 })} /></label>
            <label className="field"><span>Years in a row</span><input inputMode="numeric" value={e.repeat_years ?? 1} onChange={(ev) => setEvent(i, { repeat_years: Number(ev.target.value) || 1 })} /></label>
            <label className="field"><span>When</span><select value={e.when} onChange={(ev) => setEvent(i, { when: ev.target.value as 'year' | 'age' })}><option value="year">In year</option><option value="age">At age</option></select></label>
            {e.when === 'year'
              ? <label className="field"><span>Year</span><input inputMode="numeric" value={e.year ?? ''} onChange={(ev) => setEvent(i, { year: Number(ev.target.value) || undefined })} /></label>
              : <>
                <label className="field"><span>Whose age</span><select value={e.person ?? ''} onChange={(ev) => setEvent(i, { person: ev.target.value })}><option value="">Choose…</option>{inc.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
                <label className="field"><span>Age</span><input inputMode="numeric" value={e.age ?? ''} onChange={(ev) => setEvent(i, { age: Number(ev.target.value) || undefined })} /></label>
              </>}
            {EVENT_KINDS.find((k) => k.id === e.kind)?.inflow && (
              <label className="field"><span>Taxed as</span><select value={e.tax ?? 'none'} onChange={(ev) => setEvent(i, { tax: ev.target.value })}><option value="none">Not taxable</option><option value="ordinary">Ordinary income</option><option value="qualified">Capital gain</option></select></label>
            )}
            <div className="flex items-end pb-1"><button className="btn-ghost btn-sm" onClick={() => setW((x) => ({ ...x, events: x.events.filter((_, j) => j !== i) }))}>Remove</button></div>
          </div>
        ))}
        <button className="btn-secondary btn-sm mt-2" onClick={() => setW((x) => ({ ...x, events: [...x.events, { kind: 'inheritance', label: '', amount: 0, year: year + 5, when: 'year', tax: 'none', today_dollars: true, repeat_years: 1 }] }))}>Add an event</button>
      </section>
    </div>
  );
}

function SavingsStep({ w, setW, data }: { w: WState; setW: (f: (x: WState) => WState) => void; data: Dashboard }) {
  const set = (k: keyof WState, v: unknown) => setW((x) => ({ ...x, [k]: v }));
  const total = data.accounts.reduce((a, b) => a + (b.balance ?? 0), 0);
  return (
    <div className="space-y-5">
      <section>
        <h3 className="text-sm font-semibold">What you have: <Money value={total} /></h3>
        <p className="text-xs text-muted">Balances come from your accounts. Contributions stop when the owner retires; 401(k) amounts default to your latest paycheck.</p>
        <div className="table-wrap mt-2 max-h-64 overflow-y-auto">
          <table className="data-table text-sm">
            <thead><tr><th>Account</th><th>Type</th><th className="text-right">Balance</th><th className="text-right">You add / year</th><th className="text-right">Employer adds / year</th></tr></thead>
            <tbody>{data.accounts.map((a) => (
              <tr key={a.id}><td>{a.name}</td><td className="text-xs">{BUCKET_LABEL[a.bucket] ?? a.bucket}</td><td className="text-right"><Money value={a.balance} /></td>
                <td className="text-right"><input aria-label={`Contribution to ${a.name}`} className="w-24 text-right" inputMode="decimal" value={w.contributions[a.id] ?? ''} onChange={(e) => setW((x) => ({ ...x, contributions: { ...x.contributions, [a.id]: e.target.value } }))} /></td>
                <td className="text-right"><input aria-label={`Employer contribution to ${a.name}`} className="w-24 text-right" inputMode="decimal" value={w.matches[a.id] ?? ''} onChange={(e) => setW((x) => ({ ...x, matches: { ...x.matches, [a.id]: e.target.value } }))} /></td></tr>
            ))}</tbody>
          </table>
        </div>
      </section>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <label className="field"><span>Inflation (% a year)</span><input inputMode="decimal" value={w.inflation} onChange={(e) => set('inflation', e.target.value)} /><small className="text-xs text-muted">2.5% is the long-run planning norm</small></label>
        <label className="field sm:col-span-2"><span>Market outlook</span>
          <select value={w.outlook} onChange={(e) => set('outlook', e.target.value)}>
            {Object.entries(OUTLOOK).map(([k, o]) => <option key={k} value={k}>{o.label} · {o.hint}</option>)}
            {w.outlook === 'custom' && <option value="custom">Custom (set on the scenario page)</option>}
          </select><small className="text-xs text-muted">Each account earns the blend of its holdings; Monte Carlo varies returns around these averages.</small></label>
        <label className="field"><span>Cash cushion to keep</span><input inputMode="decimal" value={w.min_cash} onChange={(e) => set('min_cash', e.target.value)} /></label>
        <label className="field"><span>Roth conversion / year (optional)</span><input inputMode="decimal" value={w.roth_annual} onChange={(e) => set('roth_annual', e.target.value)} /></label>
        <div className="grid grid-cols-2 gap-2"><label className="field"><span>From</span><input inputMode="numeric" value={w.roth_start} onChange={(e) => set('roth_start', e.target.value)} /></label>
          <label className="field"><span>Through</span><input inputMode="numeric" value={w.roth_end} onChange={(e) => set('roth_end', e.target.value)} /></label></div>
      </div>
      <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={w.guardrails} onChange={(e) => set('guardrails', e.target.checked)} />
        <span>Spending guardrails: trim discretionary spending 10% in any year withdrawals exceed 6% of savings.</span></label>
      <p className="text-xs text-muted">Withdrawals come from cash first, then taxable accounts, then pre-tax (401(k)/IRA), then Roth, with taxes calculated each year and required minimum distributions from age 73-75.</p>
    </div>
  );
}

export const BUCKET_LABEL: Record<string, string> = { cash: 'Cash', taxable: 'Taxable', pretax: 'Pre-tax (401k/IRA)', roth: 'Roth', hsa: 'HSA', education: '529 / education', illiquid: 'Illiquid' };

function ReviewStep({ w, data }: { w: WState; data: Dashboard }) {
  const inc = w.people.filter((p) => p.include);
  const cur = n(w.current_spending) ?? 0;
  const items = useMemo(() => [
    ...inc.map((p) => `${p.name}: retire at ${p.retire_age} (${Number(p.birth_date.slice(0, 4)) + Number(p.retire_age)}), plan to ${p.death_age}, Social Security at ${p.ss_claim_age}${p.ss_mode === 'none' ? ' (not covered)' : ''}.`),
    `Spending ${money(cur)} a year today; ${w.retirement_pct}% of that in retirement${w.slow_down ? ', easing at 75 and 85' : ''}. Healthcare ${money(n(w.hc_pre65))} before 65 and ${money(n(w.hc_65))} after, per person.`,
    `${w.events.length} windfall/expense event${w.events.length === 1 ? '' : 's'}; ${w.streams.length} other income stream${w.streams.length === 1 ? '' : 's'}.`,
    `Inflation ${w.inflation}%; ${OUTLOOK[w.outlook]?.label ?? 'custom'} market outlook; ${data.accounts.length} accounts.`,
  ], [w, data, inc, cur]);
  return (
    <div className="space-y-3">
      <ul className="list-disc space-y-1 pl-5 text-sm">{items.map((t) => <li key={t}>{t}</li>)}</ul>
      <Notice>Saving runs a year-by-year projection through {Math.max(...inc.map((p) => Number(p.birth_date.slice(0, 4)) + Number(p.death_age)))} and 1,000 Monte Carlo market simulations. Results usually appear within a minute.</Notice>
    </div>
  );
}

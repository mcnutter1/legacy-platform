import { useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { Card } from './ui';
import { describeTweaks, planOnly, resetTweak, socialSecurityAt, type ForecastConfig, type ForecastEvent, type Seed } from '../lib/forecast';
import { money } from '../lib/format';

const OPEN_KEY = 'forecast-plan-basis-open';

type Retire = Extract<ForecastEvent, { type: 'retire' }>;
type Social = Extract<ForecastEvent, { type: 'social_security' }>;

/**
 * Scenario built on the retirement plan: quick tunes for spending (from the plan, which starts from the burn rate),
 * retirement and Social Security ages, and the list of tweaks this scenario keeps while everything else follows the plan.
 */
export function PlanBasis({ seed, cfg, persist, isBase }: { seed: Seed; cfg: ForecastConfig; persist: (c: ForecastConfig, immediate?: boolean) => void; isBase: boolean }) {
  const { path } = useWorkspace();
  const plan = seed.retirement!;
  const planCfg = useMemo(() => planOnly(seed, cfg), [seed, cfg]);
  const tweaks = useMemo(() => describeTweaks(seed, cfg), [seed, cfg]);
  const burn = seed.expenses && seed.expenses.months > 0 && seed.expenses.annual > 0 ? seed.expenses.annual : null;
  const spendOf = (c: ForecastConfig) => (c.expenses.use_actual ? burn ?? 0 : c.expenses.amount);
  const spend = spendOf(cfg);
  const planSpend = spendOf(planCfg);
  const setSpend = (amount: number, immediate = false) => persist({ ...cfg, expenses: { ...cfg.expenses, use_actual: false, amount: Math.max(0, Math.round(amount)) } }, immediate);
  const people = seed.people.filter((p) => cfg.participants.includes(p.id) && p.birth_date);
  const ev = <T extends ForecastEvent>(type: T['type'], pid: string) => cfg.events.find((e) => e.type === type && 'owner' in e && e.owner === pid) as T | undefined;
  const planEv = <T extends ForecastEvent>(type: T['type'], pid: string) => planCfg.events.find((e) => e.type === type && 'owner' in e && e.owner === pid) as T | undefined;
  const update = (e: ForecastEvent) => persist({ ...cfg, events: cfg.events.map((x) => (x.id === e.id ? e : x)) });
  const diff = (mine: number, theirs: number | undefined) => (theirs != null && Math.round(mine) !== Math.round(theirs) ? 'border-gold' : '');

  const [open, setOpenState] = useState(() => localStorage.getItem(OPEN_KEY) === '1');
  const setOpen = (v: boolean) => { setOpenState(v); localStorage.setItem(OPEN_KEY, v ? '1' : '0'); };
  const title = isBase ? `Your retirement plan “${plan.name}”` : `Based on your retirement plan “${plan.name}”`;
  const summary = [`Spending ${money(spend)}/yr`, ...people.map((p) => { const r = ev<Retire>('retire', p.id); return r ? `${p.name.split(' ')[0]} retires at ${r.age}` : null; }),
    tweaks.length ? `${tweaks.length} tweak${tweaks.length === 1 ? '' : 's'} from the plan` : 'matches the plan'].filter(Boolean).join(' · ');

  return (
    <Card title={<button type="button" className="flex items-center gap-2 text-left hover:text-pine" aria-expanded={open} onClick={() => setOpen(!open)}>
        <span aria-hidden className={`inline-block text-sm text-muted transition-transform ${open ? 'rotate-90' : ''}`}>›</span>{title}</button>}
      subtitle={!open ? summary : isBase ? 'This forecast mirrors the plan and keeps following it. Tune it here or duplicate it to model another version; changes are kept as tweaks.'
        : 'Everything follows the plan except the tweaks below, which this scenario keeps when the plan changes.'}
      pad={open}
      actions={<><button type="button" className="btn-ghost btn-sm" onClick={() => setOpen(!open)}>{open ? 'Hide' : 'Tune'}</button><Link className="btn-ghost btn-sm" to={path('planning')}>Open the plan</Link></>}>
      {open && <>
      <div className="grid gap-4 md:grid-cols-[minmax(0,1.2fr)_minmax(0,2fr)]">
        <div>
          <label className="field">
            <span>Living expenses today (per year)</span>
            <input type="number" inputMode="numeric" min={0} step={1000} className={diff(spend, planSpend)} value={Math.round(spend)} onChange={(e) => setSpend(Number(e.target.value || 0))} />
          </label>
          <p className="mt-1 text-xs text-muted">
            Plan {money(planSpend)}/yr{burn != null && <> · burn rate {money(burn)}/yr (last {seed.expenses?.months ?? 12} months)</>}
          </p>
          <div className="mt-2 flex flex-wrap gap-1.5">
            {[-0.2, -0.1, 0.1, 0.2].map((f) => (
              <button key={f} type="button" className="btn-secondary btn-sm" onClick={() => setSpend(spend * (1 + f), true)}>{f > 0 ? '+' : '−'}{Math.abs(f * 100)}%</button>
            ))}
            {burn != null && Math.round(burn) !== Math.round(spend) && <button type="button" className="btn-ghost btn-sm" onClick={() => setSpend(burn, true)}>Use burn rate</button>}
            {Math.round(planSpend) !== Math.round(spend) && <button type="button" className="btn-ghost btn-sm" onClick={() => persist(resetTweak(seed, cfg, 'expenses'), true)}>Plan amount</button>}
          </div>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          {people.map((p) => {
            const r = ev<Retire>('retire', p.id);
            const ss = ev<Social>('social_security', p.id);
            const pr = planEv<Retire>('retire', p.id);
            const ps = planEv<Social>('social_security', p.id);
            const first = p.name.split(' ')[0];
            return (
              <fieldset key={p.id} className="rounded-lg border border-line p-3">
                <legend className="px-1 text-sm font-medium">{first}</legend>
                <div className="grid grid-cols-2 gap-2">
                  {r && <label className="field"><span>Retire at</span>
                    <input type="number" min={40} max={85} className={diff(r.age, pr?.age)} value={r.age} onChange={(e) => update({ ...r, age: Number(e.target.value || r.age) })} /></label>}
                  {ss && <label className="field"><span>Social Security at</span>
                    <input type="number" min={62} max={70} className={diff(ss.start_age, ps?.start_age)} value={ss.start_age}
                      onChange={(e) => { const age = Math.min(70, Math.max(62, Number(e.target.value || ss.start_age))); update({ ...ss, start_age: age, monthly: socialSecurityAt(seed, p.id, age) ?? ss.monthly }); }} /></label>}
                </div>
                <p className="mt-1 text-xs text-muted">Plan: retire {pr?.age ?? '—'}{ps ? `, Social Security ${ps.start_age} (${money(ps.monthly)}/mo)` : ''}{ss && ps && ss.start_age !== ps.start_age ? ` · here ${money(ss.monthly)}/mo` : ''}</p>
              </fieldset>
            );
          })}
        </div>
      </div>
      <div className="mt-4 border-t border-line pt-3">
        {tweaks.length === 0 ? <p className="text-sm text-muted">No tweaks: this scenario matches the plan exactly.</p> : (
          <>
            <div className="flex items-center justify-between gap-2">
              <p className="text-sm font-medium">{tweaks.length} tweak{tweaks.length === 1 ? '' : 's'} from the plan</p>
              <button type="button" className="btn-ghost btn-sm" onClick={() => persist(resetTweak(seed, cfg), true)}>Reset all to plan</button>
            </div>
            <ul className="mt-1 divide-y divide-line text-sm">{tweaks.map((t) => (
              <li key={t.key} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                <span><span className="font-medium">{t.label}</span><span className="block text-xs text-muted">Plan: {t.plan} → here: {t.mine}</span></span>
                <button type="button" className="btn-ghost btn-sm" onClick={() => persist(resetTweak(seed, cfg, t.key), true)}>Reset</button>
              </li>
            ))}</ul>
          </>
        )}
      </div>
      </>}
    </Card>
  );
}

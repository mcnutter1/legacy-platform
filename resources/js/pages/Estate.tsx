import { useMemo, useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useCommand, useResourceList, useWsQuery } from '../api/hooks';
import type { AnyRecord, Job } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, Money, Notice, PageHeader, Stat, Tabs } from '../components/ui';
import { ChartFrame, StackedBarChart, Waterfall } from '../components/charts';
import { ResourceSection } from '../components/resource';
import { JobStatus } from '../components/security';
import { defaultConfig, effectiveConfig, initialConfig, simulate, type ForecastConfig, type Seed } from '../lib/forecast';
import { DEFAULT_ASSUMPTIONS, deathYears, estateAt, readiness, type EstateAssumptions, type EstateFacts } from '../lib/estate';
import { money, pct } from '../lib/format';

export default function Estate() {
  const facts = useWsQuery<EstateFacts>(['estate-outlook'], 'estate/outlook');
  const [tab, setTab] = useState('documents');
  const [setup, setSetup] = useState(false);
  const details = useRef<HTMLDivElement>(null);
  const open = (t: string) => { setTab(t); details.current?.scrollIntoView({ behavior: 'smooth' }); };
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Planning" title="Estate"
        description="What your estate would be worth, what it would cost, and what your children would receive, projected from your forecast, insurance and records. No setup needed to start."
        actions={facts.data && <button className="btn-primary" onClick={() => setSetup(true)}>Quick setup</button>} />
      {facts.isError && <FormError error={facts.error} />}
      {facts.data && <Outlook facts={facts.data} />}
      {facts.data && <Readiness facts={facts.data} open={open} onSetup={() => setSetup(true)} />}
      {facts.data && <DetailedModel facts={facts.data} />}
      <div ref={details} className="space-y-4">
        <Tabs value={tab} onChange={setTab} tabs={[{ id: 'documents', label: 'Documents' }, { id: 'beneficiaries', label: 'Beneficiaries' }, { id: 'roles', label: 'Guardians, executors & agents' },
          { id: 'trusts', label: 'Trusts' }, { id: 'scenarios', label: 'Death orders' }, { id: 'runs', label: 'Detailed runs' }]} />
        {tab === 'documents' && <ResourceSection type="estate_documents" description="Wills, trusts, powers of attorney and directives with execution and review dates." />}
        {tab === 'beneficiaries' && <ResourceSection type="beneficiary_designations" description="Verify designations with the custodian; they override the will." />}
        {tab === 'roles' && <ResourceSection type="authority_roles" description="Guardians, executors, trustees, agents and healthcare proxies, in succession order." />}
        {tab === 'trusts' && <ResourceSection type="trust_details" description="Trust terms used by the detailed model: type, revocability, funding status, distribution standards." />}
        {tab === 'scenarios' && <ResourceSection type="estate_scenarios" description="Who dies first, for the detailed model. Quick setup creates both orders for a couple." />}
        {tab === 'runs' && <RunsList />}
      </div>
      {setup && facts.data && <QuickSetup facts={facts.data} onClose={() => setSetup(false)} />}
    </div>
  );
}

function RunsList() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  return <ResourceSection type="estate_runs" onOpen={(r) => nav(path(`estate/runs/${r.id}`))} />;
}

type Timing = 'plan' | 'now' | 'year';

function Outlook({ facts }: { facts: EstateFacts }) {
  const { path } = useWorkspace();
  const seedQ = useWsQuery<Seed>(['forecast-seed'], 'planning/forecast/seed', { retry: false });
  const list = useResourceList('forecast_scenarios', { limit: 50 });
  const scenarios = (list.data?.data ?? []) as AnyRecord[];
  const [scId, setScId] = useState<string>('');
  const [timing, setTiming] = useState<Timing>('plan');
  const [custom, setCustom] = useState<number | null>(null);
  const [real, setReal] = useState(true);
  const [a, setA] = useState<EstateAssumptions>(DEFAULT_ASSUMPTIONS);
  const seed = seedQ.data;
  const chosen = scenarios.find((x) => x.id === scId) ?? scenarios.find((x) => x.is_primary) ?? scenarios[0];
  const cfg: ForecastConfig | null = useMemo(() => {
    if (!seed) return null;
    return chosen ? effectiveConfig(seed, { ...defaultConfig(seed), ...(chosen.config as Partial<ForecastConfig>) }) : initialConfig(seed);
  }, [seed, chosen]);
  const res = useMemo(() => (seed && cfg ? simulate(seed, cfg) : null), [seed, cfg]);
  if (seedQ.isError) return <Notice tone="warning">The outlook projects balances from Planning › Forecasting, which you don't have access to.</Notice>;
  if (!seed || !cfg || !res) return <Card title="Estate outlook"><p className="text-sm text-muted">Loading your forecast…</p></Card>;
  const deaths = deathYears(seed, cfg);
  const firstPlanned = deaths[0]?.year ?? res.end;
  const year = timing === 'now' ? res.start : timing === 'plan' ? res.end : Math.min(res.end, Math.max(res.start, custom ?? res.start + 20));
  const first = timing === 'now' ? res.start : Math.min(year, firstPlanned);
  const o = estateAt(seed, cfg, res, facts, year, first, a);
  const d = (n: number) => (real ? n / o.row.deflator : n);
  const taxes = o.federal_tax + o.state_tax + o.costs + o.heir_income_tax;
  const name = (id: string) => seed.people.find((p) => p.id === id)?.name.split(' ')[0] ?? '';
  const timeline = res.rows.filter((_, i) => i % Math.max(1, Math.ceil(res.rows.length / 30)) === 0 || _.year === res.end).map((r) => {
    const x = estateAt(seed, cfg, res, facts, r.year, Math.min(r.year, timing === 'now' ? r.year : firstPlanned), a);
    const k = real ? r.deflator : 1;
    return { year: r.year, heirs: x.net_to_heirs / k, taxes: (x.federal_tax + x.costs + x.heir_income_tax) / k, outside: x.outside_total / k };
  });
  return (
    <Card title="Estate outlook" subtitle={chosen ? `From the forecast "${String(chosen.name)}"${cfg.retirement_sync ? ', which follows your retirement plan' : ''}` : 'From today\u2019s records (build a forecast to project further)'}
      actions={<div className="flex flex-wrap items-center gap-2 text-sm">
        {scenarios.length > 0 && <select aria-label="Forecast scenario" value={String(chosen?.id ?? '')} onChange={(e) => setScId(e.target.value)}>
          {scenarios.map((x) => <option key={String(x.id)} value={String(x.id)}>{String(x.name)}{x.is_primary ? ' (primary)' : ''}</option>)}</select>}
        <select aria-label="When" value={timing} onChange={(e) => setTiming(e.target.value as Timing)}>
          <option value="plan">As planned ({deaths.map((x) => `${name(x.id)} ${x.year}`).join(', ') || res.end})</option>
          <option value="now">If we both died this year</option><option value="year">In a year I choose</option></select>
        <select aria-label="Dollars" value={real ? 'today' : 'future'} onChange={(e) => setReal(e.target.value === 'today')}><option value="today">Today's dollars</option><option value="future">Future dollars</option></select>
      </div>}>
      {timing === 'year' && <label className="mb-3 flex items-center gap-3 text-sm">Second death in <input type="range" min={res.start} max={res.end} value={year} onChange={(e) => setCustom(Number(e.target.value))} /><strong className="num">{year}</strong></label>}
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Stat label={`Estate in ${o.year}`} value={money(d(o.gross + o.outside_total), { compact: true })} hint={`Assets ${money(d(o.gross - o.insurance_in.reduce((t, x) => t + x.amount, 0)), { compact: true })} + life insurance paying ${money(o.insurance_in.reduce((t, x) => t + x.amount, 0) + o.outside_total, { compact: true })}`} />
        <Stat label="Taxes and costs" value={money(d(taxes), { compact: true })} tone={o.federal_tax > 0 ? 'negative' : 'neutral'}
          hint={o.federal_tax > 0 ? `Includes ${money(d(o.federal_tax), { compact: true })} federal estate tax` : `No federal estate tax (exemption ${money(d(o.exemption), { compact: true })})`} />
        <Stat label="To your heirs" value={money(d(o.net_to_heirs), { compact: true })} tone="positive" hint={`${pct(o.net_to_heirs / Math.max(1, o.gross + o.outside_total), 0)} of the estate`} />
        <Stat label={o.heirs.length > 1 ? 'Each child' : 'Heir'} value={money(d(o.heirs[0]?.amount ?? 0), { compact: true })} hint={o.heirs.map((h) => `${h.name.split(' ')[0]}${h.age != null ? ` (${h.age})` : ''}`).join(', ')} />
      </div>
      {deaths.length > 1 && timing !== 'now' && (
        <p className="mt-3 text-sm text-ink-soft">At the first death ({name(deaths[0]!.id)}, {first}) everything passes to {name(deaths[1]!.id)} free of estate tax (the marital deduction) and the forecast continues with survivor spending and Social Security.
          {o.insurance_in.length + o.insurance_outside.length > 0 && ' Life insurance on the first spouse is added to the survivor\u2019s estate.'}</p>
      )}
      <div className="mt-5 grid grid-cols-1 gap-6 xl:grid-cols-2">
        <ChartFrame title="What heirs would receive, by year of death" summary={`If the second death is in ${timeline[0]?.year}, heirs receive ${money(timeline[0]?.heirs ?? 0)}; in ${timeline[timeline.length - 1]?.year}, ${money(timeline[timeline.length - 1]?.heirs ?? 0)}.`}
          chart={<StackedBarChart labels={timeline.map((t) => t.year)} series={[{ label: 'To heirs', values: timeline.map((t) => t.heirs), color: '#2f6b55' }, { label: 'Taxes and costs', values: timeline.map((t) => t.taxes), color: '#b8705f' }]} />}
          table={<table className="data-table text-sm"><thead><tr><th>Year</th><th className="text-right">To heirs</th><th className="text-right">Taxes and costs</th><th className="text-right">Insurance outside the estate</th></tr></thead>
            <tbody>{timeline.map((t) => <tr key={t.year}><td>{t.year}</td><td className="text-right"><Money value={t.heirs} /></td><td className="text-right"><Money value={t.taxes} /></td><td className="text-right"><Money value={t.outside} /></td></tr>)}</tbody></table>} />
        <ChartFrame title={`From estate to heirs, ${o.year}`} summary={`Estate ${money(d(o.gross))}, heirs receive ${money(d(o.net_to_heirs))}.`}
          chart={<Waterfall steps={[{ label: 'Assets', value: d(o.gross - o.insurance_in.reduce((t, x) => t + x.amount, 0)) }, { label: 'Life insurance', value: d(o.insurance_in.reduce((t, x) => t + x.amount, 0) + o.outside_total) },
            { label: 'Debts', value: -d(o.debts) }, { label: 'Funeral & settlement', value: -d(o.costs) }, { label: 'Estate tax', value: -d(o.federal_tax) }, { label: 'Heirs\u2019 income tax', value: -d(o.heir_income_tax) },
            { label: 'To heirs', value: d(o.net_to_heirs), total: true }]} />}
          table={<Breakdown o={o} d={d} />} />
      </div>
      {o.policies.length > 0 && (
        <div className="mt-5">
          <h3 className="text-sm font-semibold">Life insurance at these deaths</h3>
          <div className="table-wrap mt-2">
            <table className="data-table text-sm">
              <thead><tr><th>Policy</th><th>Insured</th><th className="text-right">Pays on death</th><th>Counted</th><th>Why</th></tr></thead>
              <tbody>{o.policies.map((p) => (
                <tr key={p.id} className={p.status === 'in_estate' || p.status === 'outside' ? '' : 'text-muted'}>
                  <td>{p.name}</td><td>{p.insured}</td><td className="text-right"><Money value={p.face} /></td>
                  <td>{p.status === 'in_estate' ? 'Yes, in the estate' : p.status === 'outside' ? 'Yes, outside the estate' : 'No'}</td><td className="text-xs">{p.detail}</td>
                </tr>
              ))}</tbody>
            </table>
          </div>
          {real && o.insurance_in.length > 0 && <p className="mt-1 text-xs text-muted">Death benefits are fixed dollar amounts. Paid in {o.year}, {money(o.insurance_in[0]!.amount)} buys what about {money(o.insurance_in[0]!.amount / o.row.deflator)} buys today, which is how the totals above (in today's dollars) count it.</p>}
        </div>
      )}
      <details className="mt-4"><summary className="cursor-pointer text-sm font-medium">Line by line and assumptions</summary>
        <div className="mt-3 grid grid-cols-1 gap-6 lg:grid-cols-2">
          <Breakdown o={o} d={d} />
          <div className="space-y-3 text-sm">
            <div className="grid grid-cols-2 gap-3">
              <label className="field"><span>Heirs' income tax on pre-tax accounts</span><input inputMode="decimal" value={Math.round(a.heir_tax_rate * 100)} onChange={(e) => setA({ ...a, heir_tax_rate: Number(e.target.value) / 100 || 0 })} /></label>
              <label className="field"><span>Settlement costs (% of probate assets)</span><input inputMode="decimal" value={a.admin_pct * 100} onChange={(e) => setA({ ...a, admin_pct: Number(e.target.value) / 100 || 0 })} /></label>
            </div>
            <label className="flex items-center gap-2"><input type="checkbox" checked={a.portability} onChange={(e) => setA({ ...a, portability: e.target.checked })} /> File Form 706 at the first death to keep the unused exemption (portability)</label>
            <p className="text-xs text-muted">Federal exemption {money(facts.exemption.amount)} in {facts.exemption.year}, indexed with the forecast's inflation ({facts.exemption.source}). New Jersey has no estate tax; its inheritance tax doesn't apply to a spouse, children or grandchildren (Class A). Heirs must empty inherited IRAs and 401(k)s within 10 years and pay income tax on them. Planning estimate, not legal or tax advice.</p>
          </div>
        </div>
      </details>
      {o.notes.length > 0 && <ul className="mt-4 space-y-1 text-sm text-ink-soft">{o.notes.map((n) => <li key={n}>• {n}</li>)}</ul>}
      {!seed.retirement && <p className="mt-3 text-xs text-muted">Ages at death come from the forecast's plan ages. <Link className="link" to={path('planning')}>Set up your retirement plan</Link> to drive them, and the forecast, from one place.</p>}
    </Card>
  );
}

function Breakdown({ o, d }: { o: ReturnType<typeof estateAt>; d: (n: number) => number }) {
  const line = (label: string, v: number, cls = '') => <tr key={label} className={cls}><td>{label}</td><td className="text-right"><Money value={d(v)} /></td></tr>;
  return (
    <table className="data-table text-sm"><tbody>
      {o.assets.map((x) => line(x.label, x.amount))}
      {o.insurance_in.map((x) => line(`${x.label} (pays ${money(x.amount)})`, x.amount))}
      {line('Gross estate', o.gross, 'font-semibold')}
      {line('Debts', -o.debts)}
      {line('Funeral and settlement costs', -o.costs)}
      {line(`Federal estate tax (exemption ${money(d(o.exemption), { compact: true })})`, -o.federal_tax)}
      {line('New Jersey inheritance tax (children are exempt)', -o.state_tax)}
      {line('Heirs\u2019 income tax on inherited pre-tax accounts', -o.heir_income_tax)}
      {o.insurance_outside.map((x) => line(`${x.label} (pays ${money(x.amount)}, trust-owned, outside the estate)`, x.amount))}
      {line('To heirs', o.net_to_heirs, 'font-semibold')}
      {o.step_up > 0 && <tr><td colSpan={2} className="text-xs text-muted">Heirs also get a stepped-up basis: about {money(d(o.step_up), { compact: true })} of capital gains on property is never taxed.</td></tr>}
    </tbody></table>
  );
}

function Readiness({ facts, open, onSetup }: { facts: EstateFacts; open: (tab: string) => void; onSetup: () => void }) {
  const items = readiness(facts, null).filter((i) => i.key !== 'forecast');
  const done = items.filter((i) => i.ok).length;
  return (
    <Card title="Estate checklist" subtitle={`${done} of ${items.length} in place`} actions={<button className="btn-secondary btn-sm" onClick={onSetup}>Quick setup</button>}>
      <div className="mb-3 h-2 overflow-hidden rounded-full bg-sunken"><div className="h-full bg-pine" style={{ width: `${(done / Math.max(1, items.length)) * 100}%` }} /></div>
      <ul className="grid grid-cols-1 gap-x-6 gap-y-2 md:grid-cols-2">{items.map((i) => (
        <li key={i.key} className="flex items-start gap-2 text-sm">
          <span aria-hidden className={`mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs ${i.ok ? 'bg-positive text-white' : 'border border-line text-muted'}`}>{i.ok ? '✓' : ''}</span>
          <span><span className="font-medium">{i.title}</span><span className="sr-only">{i.ok ? ' (done)' : ' (to do)'}</span>
            <span className="block text-xs text-muted">{i.detail}{!i.ok && i.tab && <> <button className="link" onClick={() => open(i.tab!)}>Add</button></>}</span></span>
        </li>
      ))}</ul>
    </Card>
  );
}

function DetailedModel({ facts }: { facts: EstateFacts }) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const [sc, setSc] = useState(facts.scenarios[0]?.id ?? '');
  const [job, setJob] = useState<{ id: string; run: string } | null>(null);
  const run = useCommand<{ id: string }, { run_id: string; job: Job }>((b) => `estate/scenarios/${b.id}/runs`);
  return (
    <Card title="Detailed model for your attorney" subtitle="Follows titles, beneficiary designations, wills and trusts asset by asset, with federal estate tax, New Jersey inheritance tax, liquidity and issues to review">
      {facts.scenarios.length ? (
        <div className="flex flex-wrap items-end gap-3">
          <label className="field min-w-64"><span>Death order</span><select value={sc} onChange={(e) => setSc(e.target.value)}>{facts.scenarios.map((s) => <option key={s.id} value={s.id}>{s.name} ({s.assumed_year})</option>)}</select></label>
          <button className="btn-primary" disabled={!sc || run.isPending} onClick={() => run.mutate({ id: sc }, { onSuccess: (r) => setJob({ id: r.job.id, run: r.run_id }) })}>Run</button>
          {job && <JobStatus jobId={job.id} label="Estate model" onDone={(j) => j.status === 'succeeded' && nav(path(`estate/runs/${job.run}`))} />}
          {facts.latest_run && <Link className="link text-sm" to={path(`estate/runs/${facts.latest_run.id}`)}>Last run {facts.latest_run.created_at.slice(0, 10)}: {facts.latest_run.unresolved} item{facts.latest_run.unresolved === 1 ? '' : 's'} for counsel</Link>}
        </div>
      ) : <p className="text-sm text-ink-soft">Quick setup creates the death orders for you; then run the model with one click.</p>}
      <FormError error={run.error} />
      <p className="mt-2 text-xs text-muted">A workpaper for your attorney; it does not interpret documents or determine enforceability.</p>
    </Card>
  );
}

function QuickSetup({ facts, onClose }: { facts: EstateFacts; onClose: () => void }) {
  const adults = facts.people.filter((p) => p.role === 'adult');
  const kids = facts.people.filter((p) => p.role === 'child');
  const hasWill = (pid: string) => facts.documents.some((d) => d.kind === 'will' && d.person_id === pid);
  const [wills, setWills] = useState<Record<string, { has_will: boolean; plan: string }>>(() => Object.fromEntries(adults.filter((p) => !hasWill(p.id)).map((p) => [p.id, { has_will: false, plan: adults.length > 1 ? 'spouse_then_children' : 'children_equally' }])));
  const missing = facts.accounts.filter((a) => a.retirement && !a.has_beneficiary && a.owner).length + facts.policies.filter((p) => !p.has_beneficiary && p.owner_type === 'person').length;
  const [fill, setFill] = useState(missing > 0);
  const [scen, setScen] = useState(!facts.scenarios.length);
  const save = useCommand<Record<string, unknown>, { wills: number; beneficiaries: number; scenarios: number }>('estate/quick-setup');
  const first = (n: string) => n.split(' ')[0];
  return (
    <Dialog open onClose={onClose} title="Estate quick setup" wide>
      <div className="space-y-5 px-6 py-4 text-sm">
        <p className="text-ink-soft">A few answers make the outlook and the detailed model reflect your plans. Anything here can be refined later in the tabs below.</p>
        {adults.filter((p) => !hasWill(p.id)).map((p) => (
          <fieldset key={p.id} className="rounded-lg border border-line p-3"><legend className="px-1 font-medium">{p.name}</legend>
            <label className="flex items-center gap-2"><input type="checkbox" checked={wills[p.id]?.has_will ?? false} onChange={(e) => setWills({ ...wills, [p.id]: { ...wills[p.id]!, has_will: e.target.checked } })} /> Has a signed will</label>
            {wills[p.id]?.has_will && <label className="field mt-2 max-w-md"><span>It leaves everything to</span>
              <select value={wills[p.id]!.plan} onChange={(e) => setWills({ ...wills, [p.id]: { ...wills[p.id]!, plan: e.target.value } })}>
                {adults.length > 1 && <option value="spouse_then_children">{first(adults.find((x) => x.id !== p.id)!.name)}, then {kids.length ? 'the children equally' : 'heirs'}</option>}
                <option value="children_equally">{kids.length ? 'The children equally' : 'Heirs equally'}</option></select></label>}
          </fieldset>
        ))}
        {adults.every((p) => hasWill(p.id)) && <p className="text-ink-soft">Wills are already on file for {adults.map((p) => first(p.name)).join(' and ')}.</p>}
        {missing > 0 && <label className="flex items-start gap-2"><input type="checkbox" checked={fill} onChange={(e) => setFill(e.target.checked)} />
          <span>Fill in the {missing} missing beneficiary designation{missing === 1 ? '' : 's'} on retirement accounts and life insurance as {adults.length > 1 ? 'spouse first, then the children equally' : 'the children equally'}. They're marked unverified until you confirm them with each custodian.</span></label>}
        {!facts.scenarios.length && <label className="flex items-center gap-2"><input type="checkbox" checked={scen} onChange={(e) => setScen(e.target.checked)} /> Create death-order scenarios for the detailed model{adults.length > 1 ? ' (each of you first)' : ''}</label>}
        <FormError error={save.error} />
        {save.data && <Notice tone="success">Added {save.data.wills} will{save.data.wills === 1 ? '' : 's'}, {save.data.beneficiaries} beneficiary designation{save.data.beneficiaries === 1 ? '' : 's'} and {save.data.scenarios} scenario{save.data.scenarios === 1 ? '' : 's'}.</Notice>}
        <div className="flex justify-end gap-2 border-t border-line pt-4">
          <button className="btn-ghost" onClick={onClose}>{save.data ? 'Done' : 'Cancel'}</button>
          {!save.data && <button className="btn-primary" disabled={save.isPending} onClick={() => save.mutate({ wills, fill_beneficiaries: fill, scenarios: scen })}>Save</button>}
        </div>
      </div>
    </Dialog>
  );
}

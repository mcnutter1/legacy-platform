import { Fragment, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useArchiveResource, useResourceList, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, Money, Notice, PageHeader, Query, Stat, Tabs } from '../components/ui';
import { CashFlowBars, ForecastChart } from '../components/forecastCharts';
import { DollarToggle } from '../components/retirement';
import { AccountDialog, AssumptionsDialog, EventDialog, SetupWizard } from '../components/forecastDialogs';
import { PlanBasis } from '../components/forecastPlan';
import { CLASS_LABEL, EVENT_META, chanceOfSuccess, defaultConfig, describeEvent, effectiveConfig, eventAnchor, initialConfig, moveEvent, newEvent, simulate, stats, suggestions, withTweaks, type Chance, type ForecastConfig, type ForecastEvent,
  type Result, type Row, type Seed } from '../lib/forecast';
import { money, pct } from '../lib/format';

export default function Forecasting() {
  const seed = useWsQuery<Seed>(['forecast-seed'], 'planning/forecast/seed');
  const list = useResourceList('forecast_scenarios', { limit: 50 });
  return (
    <Query q={seed}>
      {(s) => (
        <Query q={list}>
          {(l) => <ForecastApp seed={s} scenarios={l.data} reload={() => void list.refetch()} />}
        </Query>
      )}
    </Query>
  );
}

const withDefaults = (s: Seed, raw: unknown): ForecastConfig => ({ ...defaultConfig(s), ...((raw ?? {}) as Partial<ForecastConfig>) });
const isBase = (x: AnyRecord | undefined) => (x?.config as Partial<ForecastConfig> | undefined)?.base === 'retirement_plan';

function ForecastApp({ seed, scenarios, reload }: { seed: Seed; scenarios: AnyRecord[]; reload: () => void }) {
  const { id: wsId, path: wsPath } = useWorkspace();
  const qc = useQueryClient();
  const archive = useArchiveResource('forecast_scenarios');
  const primary = scenarios.find((x) => x.is_primary) ?? scenarios[0];
  const [currentId, setCurrentId] = useState<string | undefined>(primary?.id as string | undefined);
  const current = scenarios.find((x) => x.id === currentId) ?? primary;
  const [cfg, setCfg] = useState<ForecastConfig | null>(current ? effectiveConfig(seed, withDefaults(seed, current.config)) : null);
  const version = useRef<number>(Number(current?.edit_version ?? 1));
  const [saveErr, setSaveErr] = useState<unknown>(null);
  const [saving, setSaving] = useState(false);
  const [synced, setSynced] = useState(false);
  const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const loaded = useRef<string | null>(null);
  useEffect(() => {
    if (!current) return;
    const fresh = loaded.current !== current.id;
    if (fresh) version.current = Number(current.edit_version);
    loaded.current = String(current.id);
    const base = fresh || !cfg ? withDefaults(seed, current.config) : cfg;
    const eff = effectiveConfig(seed, base);
    setCfg(eff);
    setSynced(eff !== base);
    if (eff !== base) persist(eff, true);
  }, [current?.id, seed.retirement?.updated_at]); // eslint-disable-line react-hooks/exhaustive-deps

  const persist = (raw: ForecastConfig, immediate = false) => {
    // Differences from the retirement plan are kept as tweaks so they survive the next plan change.
    const next = withTweaks(seed, raw);
    setCfg(next);
    if (!current) return;
    clearTimeout(timer.current);
    timer.current = setTimeout(async () => {
      setSaving(true);
      try {
        const r = await api<{ data: AnyRecord }>(ws(wsId, `r/forecast_scenarios/${current.id}`), { method: 'PATCH', body: { config: next }, ifMatch: version.current });
        version.current = Number(r.data.edit_version);
        setSaveErr(null);
        void qc.invalidateQueries({ queryKey: [wsId, 'r', 'forecast_scenarios'] });
      } catch (e) { setSaveErr(e); } finally { setSaving(false); }
    }, immediate ? 0 : 700);
  };
  /** One primary forecast: it drives projected net worth and the estate view. */
  const unsetOtherPrimaries = async (keep: string) => {
    for (const x of scenarios.filter((x) => x.is_primary && x.id !== keep)) {
      await api(ws(wsId, `r/forecast_scenarios/${x.id}`), { method: 'PATCH', body: { is_primary: false }, ifMatch: Number(x.edit_version) }).catch(() => undefined);
    }
  };
  const makePrimary = async (id: string) => {
    const x = scenarios.find((y) => y.id === id);
    if (!x) return;
    await api(ws(wsId, `r/forecast_scenarios/${id}`), { method: 'PATCH', body: { is_primary: true }, ifMatch: id === current?.id ? version.current : Number(x.edit_version) })
      .then((r) => { if (id === current?.id) version.current = Number((r as { data: AnyRecord }).data.edit_version); });
    await unsetOtherPrimaries(id);
    await qc.invalidateQueries({ queryKey: [wsId, 'r', 'forecast_scenarios'] });
    reload();
  };
  const create = async (name: string, config: ForecastConfig, isPrimary: boolean) => {
    const r = await api<{ data: AnyRecord }>(ws(wsId, 'r/forecast_scenarios'), { method: 'POST', body: { name, config, is_primary: isPrimary, ...(seed.scope_id ? { scope_id: seed.scope_id } : {}) } });
    if (isPrimary) await unsetOtherPrimaries(String(r.data.id));
    await qc.invalidateQueries({ queryKey: [wsId, 'r', 'forecast_scenarios'] });
    reload();
    setCurrentId(String(r.data.id));
    setCfg(config);
    version.current = Number(r.data.edit_version);
  };

  // The "Retirement Plan" forecast mirrors the retirement plan; it is created once and becomes the primary forecast.
  const ensuring = useRef(false);
  const hasBase = scenarios.some(isBase);
  useEffect(() => {
    if (!seed.retirement || hasBase || ensuring.current) return;
    ensuring.current = true;
    void create('Retirement Plan', { ...initialConfig(seed), base: 'retirement_plan', follow_retirement: true, overrides: undefined }, true);
  }, [seed.retirement?.scenario_id, hasBase]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!current || !cfg) {
    if (seed.retirement) return <div className="space-y-6"><PageHeader eyebrow="Planning" title="Forecasting" /><Notice>Setting up the “Retirement Plan” forecast from your retirement plan…</Notice></div>;
    return (
      <div className="space-y-6">
        <PageHeader eyebrow="Planning" title="Forecasting" description="Project net worth and cash flow year by year through the end of your plan, and see how retirement, a home, kids or a windfall change it." />
        <Notice>Forecasts build on your retirement plan. <Link className="link" to={wsPath('planning')}>Set it up first</Link> (Social Security from your earnings record, spending, healthcare and life events), or continue with simple defaults.</Notice>
        <SetupWizard seed={seed} onDone={(c) => void create('My forecast', c, true)} />
      </div>
    );
  }
  return <ForecastView seed={seed} cfg={cfg} persist={persist} scenarios={scenarios} current={current} setCurrent={setCurrentId} create={create} makePrimary={(id) => void makePrimary(id)}
    remove={(id) => archive.mutate({ id, version: Number(scenarios.find((x) => x.id === id)?.edit_version ?? 1) }, { onSuccess: () => { reload(); setCurrentId(undefined); } })}
    saving={saving} saveErr={saveErr} synced={synced} />;
}

function ForecastView({ seed, cfg, persist, scenarios, current, setCurrent, create, makePrimary, remove, saving, saveErr, synced }: {
  seed: Seed; cfg: ForecastConfig; persist: (c: ForecastConfig, immediate?: boolean) => void; scenarios: AnyRecord[]; current: AnyRecord; setCurrent: (id: string) => void; makePrimary: (id: string) => void;
  create: (name: string, c: ForecastConfig, primary: boolean) => Promise<void>; remove: (id: string) => void; saving: boolean; saveErr: unknown; synced: boolean;
}) {
  const [draft, setDraft] = useState<ForecastConfig | null>(null);
  const live = draft ?? cfg;
  const result = useMemo(() => simulate(seed, live), [seed, live]);
  const st = stats(seed, live, result);
  const [compareId, setCompareId] = useState('');
  const compareCfg = scenarios.find((x) => x.id === compareId);
  const compare = useMemo(() => (compareCfg ? { name: String(compareCfg.name), cfg: withDefaults(seed, compareCfg.config) } : null), [compareCfg, seed]);
  const compareRes = useMemo(() => (compare ? simulate(seed, compare.cfg) : null), [compare, seed]);
  const [chance, setChance] = useState<{ key: string; data: Chance } | null>(null);
  const [running, setRunning] = useState(false);
  const cfgKey = JSON.stringify(cfg);
  const mc = chance?.key === cfgKey ? chance.data : null;
  const [showBand, setShowBand] = useState(true);
  const [chartMode, setChartMode] = useState<'net_worth' | 'by_type'>('net_worth');
  const ideas = suggestions(seed, cfg);
  const { path } = useWorkspace();
  const [editing, setEditing] = useState<ForecastEvent | null>(null);
  const [acct, setAcct] = useState<string | null>(null);
  const [assumptions, setAssumptions] = useState(false);
  const [tab, setTab] = useState('accounts');
  const real = live.display === 'today';
  const v = (r: Row | undefined, x: number) => (r ? (real ? x / r.deflator : x) : 0);
  const runChance = () => { setRunning(true); setTimeout(() => { setChance({ key: cfgKey, data: chanceOfSuccess(seed, cfg, 1000) }); setRunning(false); }, 30); };
  const saveEvent = (e: ForecastEvent) => { persist({ ...cfg, events: cfg.events.some((x) => x.id === e.id) ? cfg.events.map((x) => (x.id === e.id ? e : x)) : [...cfg.events, e] }, true); setEditing(null); };
  const ppl = seed.people.filter((p) => live.participants.includes(p.id));
  const endAges = ppl.map((p) => `${p.name.split(' ')[0]} ${(result.rows[result.rows.length - 1]?.ages[p.id]) ?? '—'}`).join(' · ');
  return (
    <div className="space-y-5">
      <PageHeader eyebrow="Planning" title="Forecasting"
        description="Net worth and cash flow through the end of your plan from your real balances, pay, spending and debts. Drag events on the chart to explore timing."
        actions={<div className="flex flex-wrap items-center gap-2">
          <DollarToggle real={live.display === 'today'} onChange={(r) => persist({ ...cfg, display: r ? 'today' : 'future' }, true)} />
          <label className="field"><span className="sr-only">Scenario</span>
            <select value={String(current.id)} onChange={(e) => setCurrent(e.target.value)}>{scenarios.map((x) => <option key={String(x.id)} value={String(x.id)}>{String(x.name)}{x.is_primary ? ' (primary)' : ''}</option>)}</select></label>
          <button className="btn-secondary btn-sm" onClick={() => { const n = prompt('Name for the copy', `${current.name} (copy)`); if (n) void create(n, { ...cfg, base: undefined }, false); }}>Duplicate</button>
          <button className="btn-secondary btn-sm" onClick={() => { const n = prompt('Name for the new scenario', 'New scenario'); if (n) void create(n, initialConfig(seed), false); }}>New</button>
          {!current.is_primary && <button className="btn-ghost btn-sm" onClick={() => makePrimary(String(current.id))}>Make primary</button>}
          {!current.is_primary && !isBase(current) && <button className="btn-ghost btn-sm" onClick={() => { if (confirm(`Delete "${current.name}"?`)) remove(String(current.id)); }}>Delete</button>}
          <button className="btn-secondary btn-sm" onClick={() => setAssumptions(true)}>Assumptions</button>
          <button className="btn-primary btn-sm" onClick={() => setEditing(newEvent(seed, 'expense', seed.year + 1, live.participants[0]))}>Add event</button>
        </div>} />
      <FormError error={saveErr} />
      {synced && seed.retirement && <Notice tone="success">Updated from your retirement plan “{seed.retirement.name}” (retirement and planning ages, Social Security, pensions, spending, healthcare and its life events). Your own events are unchanged.</Notice>}
      {seed.retirement && live.follow_retirement !== false && <PlanBasis seed={seed} cfg={cfg} persist={persist} isBase={isBase(current)} />}
      {!seed.retirement && <Notice>This forecast uses simple defaults for retirement ages, Social Security and spending. <Link className="link" to={path('planning')}>Set up your retirement plan</Link> and the forecast will build on it automatically.</Notice>}
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
        <Stat label={`Net worth (end of ${seed.year})`} value={money(st.nwEoy, { compact: true })} hint={saving ? 'Saving…' : real ? "Today's dollars" : 'Future dollars'} />
        <Stat label="Investable at retirement" value={st.nwAtRetirement != null ? money(st.nwAtRetirement, { compact: true }) : '—'} hint={result.retireYear ? `Start of ${result.retireYear}` : 'Add a retirement event'} />
        <Stat label="Retirement age" value={st.retireAges.map((r) => r.age).join(' / ') || '—'} hint={st.retireAges.map((r) => r.name).join(' / ')} />
        <Stat label="Net worth at end" value={money(st.nwEnd, { compact: true })} tone={st.nwEnd < 0 ? 'negative' : 'neutral'} hint={`${st.endYear} · ${endAges}`} />
        <div className="card card-pad">
          <p className="text-sm text-ink-soft">Chance of success</p>
          {mc ? <p className={`mt-1 text-2xl font-semibold ${mc.probability >= 0.8 ? 'text-positive' : mc.probability >= 0.6 ? '' : 'text-negative'}`}>{pct(mc.probability, 0)}</p>
            : <button className="btn-secondary btn-sm mt-2" disabled={running} onClick={runChance}>{running ? 'Simulating…' : 'Calculate'}</button>}
          <p className="mt-1 text-xs text-muted">{mc ? `${mc.paths} simulated markets; ${mc.failedByShortfall} ran short${mc.target ? `, ${mc.failedByTarget} ended below ${money(mc.target, { compact: true })}` : ''}` : 'Random returns and inflation, 1,000 futures'}</p>
        </div>
      </div>
      {st.firstShortfall && <Notice tone="danger">From {st.firstShortfall} income and savings no longer cover spending; the gap is shown as an unfunded shortfall that reduces net worth. Retire later, spend less, or add income.</Notice>}
      {result.issues.length > 0 && <Notice tone="warning"><ul className="list-disc pl-5">{result.issues.map((x) => <li key={x}>{x}</li>)}</ul></Notice>}
      {ideas.length > 0 && <NotIncluded ideas={ideas} cfg={cfg} persist={persist} />}
      <Card title="Net worth" actions={<div className="flex flex-wrap items-center gap-2 text-sm">
        <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label="Chart view">
          {([['net_worth', 'Net worth'], ['by_type', 'By account type']] as const).map(([k, l]) => (
            <button key={k} className={`rounded-md px-2.5 py-1 text-xs ${chartMode === k ? 'bg-pine text-white' : 'text-ink-soft'}`} aria-pressed={chartMode === k} onClick={() => setChartMode(k)}>{l}</button>
          ))}
        </div>
        <select aria-label="Compare with" value={compareId} onChange={(e) => setCompareId(e.target.value)}><option value="">Compare with…</option>{scenarios.filter((x) => x.id !== current.id).map((x) => <option key={String(x.id)} value={String(x.id)}>{String(x.name)}</option>)}</select>
        {mc && <label className="flex items-center gap-1"><input type="checkbox" checked={showBand} onChange={(e) => setShowBand(e.target.checked)} /> Range</label>}
      </div>}>
        <ForecastChart seed={seed} config={live} result={result} compare={compare && compareRes ? { name: compare.name, result: compareRes } : null} band={mc && showBand ? mc.bands : null} mode={chartMode}
          onMove={(e, year, done) => {
            const next = { ...cfg, events: cfg.events.map((x) => (x.id === e.id ? moveEvent(seed, e, year) : x)) };
            if (done) { setDraft(null); persist(next, true); } else setDraft(next);
          }}
          onOpen={setEditing} onAdd={(year) => setEditing(newEvent(seed, 'expense', year, live.participants[0]))} />
        {compare && compareRes && <CompareTable seed={seed} a={{ name: String(current.name), cfg: live, res: result }} b={{ name: compare.name, cfg: compare.cfg, res: compareRes }} />}
      </Card>
      <Tabs value={tab} onChange={setTab} tabs={[{ id: 'accounts', label: 'Accounts' }, { id: 'cashflow', label: 'Cash flow' }, { id: 'events', label: 'Events', count: cfg.events.length }]} />
      {tab === 'accounts' && <AccountsTab seed={seed} cfg={live} result={result} v={v} open={setAcct} persist={persist} />}
      {tab === 'cashflow' && <CashFlowTab result={result} v={v} people={ppl} real={real} />}
      {tab === 'events' && (
        <Card pad={false}>
          <ul className="divide-y divide-line">{[...cfg.events].sort((a, b) => eventAnchor(seed, a, cfg.events) - eventAnchor(seed, b, cfg.events)).map((e) => {
            const m = EVENT_META[e.type];
            const owner = 'owner' in e && e.owner ? seed.people.find((p) => p.id === e.owner)?.name : null;
            return (
              <li key={e.id} className="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                <span className="flex items-center gap-3"><span className="flex h-7 w-7 items-center justify-center rounded-full text-white" style={{ background: e.color ?? m.color }}>{m.icon}</span>
                  <span><span className="font-medium">{e.name || m.label}</span>{owner && <span className="text-muted"> · {owner}</span>}
                    {e.source === 'retirement' && <span className="badge ml-2 bg-sunken text-ink-soft">Retirement plan</span>}{e.source?.startsWith('equity:') && <span className="badge ml-2 bg-sunken text-ink-soft">Equity</span>}
                    <span className="block text-xs text-muted">{eventAnchor(seed, e, cfg.events)} · {describeEvent(e, seed)}</span></span></span>
                <span className="flex gap-2"><button className="btn-ghost btn-sm" onClick={() => setEditing(e)}>Edit</button></span>
              </li>
            );
          })}</ul>
        </Card>
      )}
      {seed.retirement && (
        <p className="text-xs text-muted">
          {live.retirement_sync ? <>Retirement ages, Social Security and plan events come from <Link className="link" to={path('planning')}>your retirement plan</Link>{live.retirement_sync.updated_at === seed.retirement.updated_at ? ' and are up to date' : ' (it has changed since)'}.</>
            : <>You also have a <Link className="link" to={path('planning')}>retirement plan</Link>; apply it above to use the same ages and events.</>}
          {seed.retirement.probability_success != null && <> Its tax-aware Monte Carlo puts the chance of success at {pct(seed.retirement.probability_success, 0)}.</>}
        </p>
      )}
      <p className="text-xs text-muted">Forecasts are directional estimates from today's records and the assumptions shown; small changes compound over decades. Not investment, tax or legal advice. Balances, pay, spending and debts refresh from your records automatically; your choices are saved with the scenario.</p>
      {editing && <EventDialog seed={seed} config={cfg} event={editing} onSave={saveEvent} onClose={() => setEditing(null)}
        onDelete={cfg.events.some((x) => x.id === editing.id) ? () => { persist({ ...cfg, events: cfg.events.filter((x) => x.id !== editing.id) }, true); setEditing(null); } : undefined} />}
      {acct && <AccountDialog seed={seed} config={cfg} id={acct} onSave={(c) => { persist(c, true); setAcct(null); }} onClose={() => setAcct(null)} />}
      {assumptions && <AssumptionsDialog seed={seed} config={cfg} onSave={(c) => { persist(c, true); setAssumptions(false); }} onClose={() => setAssumptions(false)} />}
    </div>
  );
}

function AccountsTab({ seed, cfg, result, v, open, persist }: { seed: Seed; cfg: ForecastConfig; result: Result; v: (r: Row | undefined, x: number) => number; open: (id: string) => void; persist: (c: ForecastConfig, i?: boolean) => void }) {
  const [year, setYear] = useState(result.start);
  const row = result.rows.find((r) => r.year === year) ?? result.rows[0];
  const atRet = result.retireYear ? result.rows.find((r) => r.year === result.retireYear) : undefined;
  const last = result.rows[result.rows.length - 1];
  const bal = (r: Row | undefined, id: string) => r?.accounts.find((a) => a.id === id)?.end ?? r?.debts.find((d) => d.id === id)?.balance ?? r?.property.find((p) => p.id === id)?.value;
  const excluded = [...seed.accounts.filter((a) => !(cfg.accounts[a.id]?.include ?? a.default_include)).map((a) => ({ id: a.id, name: a.name, bal: a.balance, kind: 'account' })),
    ...seed.debts.filter((d) => !(cfg.debts[d.id]?.include ?? d.default_include)).map((d) => ({ id: d.id, name: d.name, bal: -d.balance, kind: 'debt' })),
    ...seed.property.filter((p) => !(cfg.property[p.id]?.include ?? false)).map((p) => ({ id: p.id, name: p.name, bal: p.balance, kind: 'property' }))];
  return (
    <Card pad={false}>
      <div className="flex flex-wrap items-center gap-3 px-5 pt-4 text-sm">
        <label className="flex items-center gap-2">Year <input type="range" min={result.start} max={result.end} value={year} onChange={(e) => setYear(Number(e.target.value))} /> <strong className="num">{year}</strong></label>
      </div>
      <div className="table-wrap mt-2">
        <table className="data-table text-sm">
          <thead><tr><th>Account</th><th className="text-right">Start {year}</th><th className="text-right">Contributions</th><th className="text-right">Deposits</th><th className="text-right">Growth</th>
            <th className="text-right">Withdrawals</th><th className="text-right">Taxes & penalties</th><th className="text-right">End {year}</th><th className="text-right">At retirement</th><th className="text-right">End of plan</th><th /></tr></thead>
          <tbody>
            {row?.accounts.map((a) => (
              <tr key={a.id}>
                <td>{a.name}<span className="block text-xs text-muted">{CLASS_LABEL[a.cls]}{a.rmd ? ` · RMD ${money(v(row, a.rmd))}` : ''}</span></td>
                <td className="text-right"><Money value={v(row, a.start)} /></td><td className="text-right"><Money value={v(row, a.contributions)} /></td><td className="text-right"><Money value={v(row, a.deposits)} /></td>
                <td className="text-right"><Money value={v(row, a.growth)} /></td><td className="text-right"><Money value={v(row, -a.withdrawals - a.rmd)} /></td><td className="text-right"><Money value={v(row, -(a.taxes + a.penalties))} /></td>
                <td className="text-right font-medium"><Money value={v(row, a.end)} /></td><td className="text-right"><Money value={v(atRet, bal(atRet, a.id) ?? 0)} /></td><td className="text-right"><Money value={v(last, bal(last, a.id) ?? 0)} /></td>
                <td><button className="btn-ghost btn-sm" aria-label={`Settings for ${a.name}`} onClick={() => open(a.id)}>⚙</button></td>
              </tr>
            ))}
            {row?.property.map((p) => (
              <tr key={p.id}><td>{p.name}<span className="block text-xs text-muted">Property</span></td><td colSpan={6} /><td className="text-right font-medium"><Money value={v(row, p.value)} /></td>
                <td className="text-right"><Money value={v(atRet, bal(atRet, p.id) ?? 0)} /></td><td className="text-right"><Money value={v(last, bal(last, p.id) ?? 0)} /></td>
                <td><button className="btn-ghost btn-sm" aria-label={`Settings for ${p.name}`} onClick={() => open(p.id)}>⚙</button></td></tr>
            ))}
            {row?.debts.map((d) => (
              <tr key={d.id}><td>{d.name}<span className="block text-xs text-muted">Debt · interest {money(v(row, d.interest))}</span></td><td colSpan={4} /><td className="text-right"><Money value={v(row, d.paid)} /></td><td />
                <td className="text-right font-medium text-negative"><Money value={v(row, -d.balance)} /></td><td className="text-right"><Money value={v(atRet, -(bal(atRet, d.id) ?? 0))} /></td><td className="text-right"><Money value={v(last, -(bal(last, d.id) ?? 0))} /></td>
                <td>{seed.debts.some((x) => x.id === d.id) && <button className="btn-ghost btn-sm" aria-label={`Settings for ${d.name}`} onClick={() => open(d.id)}>⚙</button>}</td></tr>
            ))}
            <tr><th scope="row">Net worth</th><td colSpan={6} /><td className="text-right font-semibold"><Money value={v(row, row?.net_worth ?? 0)} /></td><td className="text-right font-semibold"><Money value={v(atRet, atRet?.net_worth ?? 0)} /></td>
              <td className="text-right font-semibold"><Money value={v(last, last?.net_worth ?? 0)} /></td><td /></tr>
          </tbody>
        </table>
      </div>
      {excluded.length > 0 && (
        <details className="px-5 py-3"><summary className="cursor-pointer text-sm text-ink-soft">{excluded.length} not in the forecast</summary>
          <ul className="mt-2 space-y-1 text-sm">{excluded.map((x) => (
            <li key={x.id} className="flex items-center justify-between"><span>{x.name}</span><span className="flex items-center gap-3"><Money value={x.bal} />
              <button className="btn-ghost btn-sm" onClick={() => persist(x.kind === 'account' ? { ...cfg, accounts: { ...cfg.accounts, [x.id]: { ...cfg.accounts[x.id], include: true } } }
                : x.kind === 'debt' ? { ...cfg, debts: { ...cfg.debts, [x.id]: { ...cfg.debts[x.id], include: true } } } : { ...cfg, property: { ...cfg.property, [x.id]: { ...cfg.property[x.id], include: true } } }, true)}>Include</button>
              <button className="btn-ghost btn-sm" aria-label={`Settings for ${x.name}`} onClick={() => open(x.id)}>⚙</button></span></li>
          ))}</ul></details>
      )}
    </Card>
  );
}

function CashFlowTab({ result, v, people, real }: { result: Result; v: (r: Row | undefined, x: number) => number; people: { id: string; name: string }[]; real: boolean }) {
  const [openYear, setOpenYear] = useState<number | null>(null);
  return (
    <Card pad={false}>
      <div className="px-5 pt-4"><CashFlowBars result={result} real={real} /></div>
      <div className="table-wrap max-h-[36rem] overflow-y-auto">
        <table className="data-table text-sm">
          <thead className="sticky top-0 bg-surface"><tr><th>Year</th><th>Ages</th><th className="text-right">Income</th><th className="text-right">Living & events</th><th className="text-right">Debt payments</th>
            <th className="text-right">Net</th><th className="text-right">From savings</th><th className="text-right">Withdrawal tax & penalty</th><th className="text-right">Saved</th><th>Events</th></tr></thead>
          <tbody>{result.rows.map((r) => (
            <Fragment key={r.year}>
              <tr className={r.shortfall > 1 ? 'bg-negative/10' : undefined}>
                <td><button className="link num" aria-expanded={openYear === r.year} onClick={() => setOpenYear(openYear === r.year ? null : r.year)}>{r.year}{r.partial < 1 ? '*' : ''}</button></td>
                <td className="text-xs">{people.map((p) => `${p.name.split(' ')[0]} ${r.ages[p.id] ?? '—'}`).join(' · ')}</td>
                <td className="text-right"><Money value={v(r, r.income_total)} /></td><td className="text-right"><Money value={v(r, r.expense_total)} /></td><td className="text-right"><Money value={v(r, r.debt_payments)} /></td>
                <td className={`text-right ${r.net < 0 ? 'text-negative' : ''}`}><Money value={v(r, r.net)} /></td><td className="text-right"><Money value={v(r, r.withdrawals)} /></td>
                <td className="text-right"><Money value={v(r, r.withdrawal_taxes + r.withdrawal_penalties)} /></td><td className="text-right"><Money value={v(r, r.to_savings)} /></td>
                <td className="text-xs">{r.shortfall > 1 && <span className="text-negative">Shortfall {money(v(r, r.shortfall))} · </span>}{r.events.join(' · ')}</td>
              </tr>
              {openYear === r.year && (
                <tr><td colSpan={10} className="bg-sunken">
                  <div className="grid grid-cols-1 gap-6 p-2 sm:grid-cols-2">
                    <div><p className="text-xs font-semibold">Income</p><ul className="text-xs">{r.income.map((x, i) => <li key={i} className="flex justify-between"><span>{x.label}</span><Money value={v(r, x.amount)} /></li>)}</ul></div>
                    <div><p className="text-xs font-semibold">Spending</p><ul className="text-xs">{r.expenses.map((x, i) => <li key={i} className="flex justify-between"><span>{x.label}</span><Money value={v(r, x.amount)} /></li>)}
                      {r.debts.filter((d) => d.paid > 0).map((d) => <li key={d.id} className="flex justify-between"><span>{d.name} payments</span><Money value={v(r, d.paid)} /></li>)}</ul></div>
                  </div>
                </td></tr>
              )}
            </Fragment>
          ))}</tbody>
        </table>
      </div>
      <p className="px-5 py-2 text-xs text-muted">* Rest of {result.start} from today. Income is take-home; Social Security net of the assumed tax; withdrawals are grossed up for tax and early-withdrawal penalties.</p>
    </Card>
  );
}

function CompareTable({ seed, a, b }: { seed: Seed; a: { name: string; cfg: ForecastConfig; res: Result }; b: { name: string; cfg: ForecastConfig; res: Result } }) {
  const sa = stats(seed, a.cfg, a.res), sb = stats(seed, b.cfg, b.res);
  const rows: [string, number | null, number | null][] = [
    ['Net worth at retirement (investable)', sa.nwAtRetirement, sb.nwAtRetirement], ['Net worth at end of plan', sa.nwEnd, sb.nwEnd],
  ];
  return (
    <div className="table-wrap mt-4">
      <table className="data-table text-sm">
        <thead><tr><th /><th className="text-right">{a.name}</th><th className="text-right">{b.name}</th><th className="text-right">Difference</th></tr></thead>
        <tbody>
          <tr><th scope="row">Retirement age</th><td className="text-right">{sa.retireAges.map((x) => x.age).join(' / ')}</td><td className="text-right">{sb.retireAges.map((x) => x.age).join(' / ')}</td><td /></tr>
          {rows.map(([l, x, y]) => <tr key={l}><th scope="row">{l}</th><td className="text-right"><Money value={x} /></td><td className="text-right"><Money value={y} /></td><td className="text-right"><Money value={(x ?? 0) - (y ?? 0)} sign /></td></tr>)}
          <tr><th scope="row">First shortfall</th><td className="text-right">{sa.firstShortfall ?? 'None'}</td><td className="text-right">{sb.firstShortfall ?? 'None'}</td><td /></tr>
        </tbody>
      </table>
    </div>
  );
}

/** Events found in the records that the scenario doesn't model yet; collapsed by default (choice remembered). */
function NotIncluded({ ideas, cfg, persist }: { ideas: { key: string; title: string; detail: string; apply: (c: ForecastConfig) => ForecastConfig }[]; cfg: ForecastConfig;
  persist: (c: ForecastConfig, immediate?: boolean) => void }) {
  const KEY = 'forecast-not-included-open';
  const [open, setOpenState] = useState(() => localStorage.getItem(KEY) === '1');
  const setOpen = (v: boolean) => { setOpenState(v); localStorage.setItem(KEY, v ? '1' : '0'); };
  const names = ideas.map((x) => x.title);
  return (
    <Card pad={open}
      title={<button type="button" className="flex items-center gap-2 text-left hover:text-pine" aria-expanded={open} onClick={() => setOpen(!open)}>
        <span aria-hidden className={`inline-block text-sm text-muted transition-transform ${open ? 'rotate-90' : ''}`}>›</span>Forecastable events not included</button>}
      subtitle={open ? "Things Legacy knows about from your records that this scenario doesn't include yet"
        : `${ideas.length} from your records: ${names.slice(0, 3).join(', ')}${names.length > 3 ? ` and ${names.length - 3} more` : ''}`}
      actions={<button type="button" className="btn-ghost btn-sm" onClick={() => setOpen(!open)}>{open ? 'Hide' : 'Review'}</button>}>
      {open && (
        <ul className="divide-y divide-line">{ideas.map((x) => (
          <li key={x.key} className="flex flex-wrap items-center justify-between gap-3 py-2 text-sm">
            <span><span className="font-medium">{x.title}</span><span className="block text-xs text-muted">{x.detail}</span></span>
            <span className="flex gap-2">
              <button className="btn-secondary btn-sm" onClick={() => persist(x.apply(cfg), true)}>{x.key.startsWith('retirement:') ? 'Apply' : 'Add'}</button>
              <button className="btn-ghost btn-sm" onClick={() => persist({ ...cfg, dismissed: [...(cfg.dismissed ?? []), x.key] }, true)}>Dismiss</button>
            </span>
          </li>
        ))}</ul>
      )}
    </Card>
  );
}

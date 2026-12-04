import { useState } from 'react';
import { useSearchParams } from 'react-router';
import { useCommand, useResource, useResourceList, useSaveResource, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, KeyValue, Money, Notice, Query, StatusBadge } from './ui';
import { ResourceSection } from './resource';
import { DueChip } from './people';
import { DocumentField } from './upload';
import { date, humanize, money } from '../lib/format';

interface Rule { key: string; title: string; form: string; authority: string; jurisdiction: string; cadence: string; fee: string | null; applies: boolean; reason: string; note: string; source: string; portal: string }
interface Figure { title: string; rows: Record<string, string | number | null>[]; total?: string; note?: string }
interface Step { label: string; value: string | null; hint: string | null; source: string | null; missing: boolean }
interface Packet {
  obligation: AnyRecord; entity: { id: string; name: string } | null; facts: [string, string][]; figures: Figure[]; warnings: string[]; note: string; steps: Step[]; inbox_address: string | null;
  rule: { key: string; title: string; form: string; authority: string; note: string; source: string; checklist: string[]; portal: string; version: string } | null;
}

const OPEN = ['open', 'prepared', 'extended'];
const today = () => new Date().toISOString().slice(0, 10);
const STATUS_LABEL: Record<string, string> = { open: 'To do', prepared: 'Prepared', extended: 'Extended', filed: 'Filed', waived: 'Not required', na: 'Doesn’t apply' };

/**
 * A business's filing calendar: what it has to file and why (from the filing rules and the facts below), every
 * upcoming filing with its packet, and the history of what was filed. New periods are added automatically.
 */
export function EntityFilings({ entityId, scopeId }: { entityId: string; scopeId: string }) {
  const [params, setParams] = useSearchParams();
  const entity = useResource('legal_entities', entityId);
  const rules = useWsQuery<Rule[]>(['filing-rules', entityId], `family/entities/${entityId}/filing-rules`);
  const list = useResourceList('legal_obligations', { filter: { entity_id: entityId }, limit: 200 });
  const sync = useCommand<Record<string, never>, { created: number; adopted: number; updated: number; retired: number }>(`family/entities/${entityId}/filings/sync`);
  const [facts, setFacts] = useState(false);
  const [showPast, setShowPast] = useState(false);
  const [showRules, setShowRules] = useState(false);
  const open = params.get('filing');
  const setOpen = (id: string | null) => setParams((p) => { if (id) p.set('filing', id); else p.delete('filing'); return p; }, { replace: true });
  const rows = (list.data?.data ?? []) as AnyRecord[];
  const upcoming = rows.filter((r) => OPEN.includes(String(r.status))).sort((a, b) => String(a.due_on).localeCompare(String(b.due_on)));
  const past = rows.filter((r) => !OPEN.includes(String(r.status))).sort((a, b) => String(b.due_on).localeCompare(String(a.due_on)));
  const e = entity.data;
  const applying = (rules.data ?? []).filter((r) => r.applies);
  const fees = upcoming.reduce((s, r) => s + Number(r.fee ?? 0), 0);
  const overdue = upcoming.filter((r) => String(r.due_on) < today()).length;

  return (
    <div className="space-y-6">
      <Card title="Filing calendar" subtitle="Generated from the filing rules for this business’s state, tax classification and activity. New periods are added automatically each day; filings you entered yourself are matched, not duplicated."
        actions={<div className="flex gap-2">
          <button className="btn-secondary btn-sm" onClick={() => setFacts(true)} disabled={!e}>Business facts</button>
          <button className="btn-primary btn-sm" disabled={sync.isPending} onClick={() => sync.mutate({})}>{sync.isPending ? 'Updating…' : 'Update calendar'}</button>
        </div>}>
        <div className="space-y-4">
          <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
            <div><dt className="text-xs text-muted">Files</dt><dd className="font-medium">{applying.length} kind{applying.length === 1 ? '' : 's'} of filing</dd></div>
            <div><dt className="text-xs text-muted">Coming up</dt><dd className="font-medium">{upcoming.length}{overdue ? <span className="text-negative"> · {overdue} overdue</span> : null}</dd></div>
            <div><dt className="text-xs text-muted">Fees due</dt><dd className="font-medium">{money(fees, { cents: true })}</dd></div>
            <div><dt className="text-xs text-muted">Facts the rules use</dt><dd className="text-ink-soft">{e ? [
              e.jurisdiction ? `${String(e.jurisdiction)}${Array.isArray(e.foreign_states) && e.foreign_states.length ? ` + ${(e.foreign_states as string[]).join(', ')}` : ''}` : 'No state',
              e.tax_classification ? humanize(String(e.tax_classification)) : 'No tax classification',
              e.has_employees ? 'employees' : null, e.pays_contractors ? 'contractors' : null, e.collects_sales_tax ? `sales tax (${String(e.sales_tax_frequency ?? 'quarterly')})` : null,
            ].filter(Boolean).join(' · ') : '…'}</dd></div>
          </dl>
          {e && !e.auto_filings && <Notice tone="warning">Automatic filings are off for this business; turn them on in Business facts.</Notice>}
          {sync.data && <Notice tone="success">Calendar updated: {sync.data.created} added, {sync.data.adopted} matched to filings you entered, {sync.data.retired} no longer apply.</Notice>}
          <FormError error={sync.error} />
          <p className="text-xs text-muted">Beneficial ownership (BOI) reports: not required for companies formed in the U.S. since FinCEN’s interim final rule of March 2025. Filing happens on each agency’s portal; McNutt Legacy prepares and tracks it.</p>
        </div>
      </Card>

      <Card title="Upcoming filings" pad={false}>
        <Query q={list}>
          {() => upcoming.length === 0 ? <p className="p-5 text-sm text-muted">Nothing due. {applying.length ? 'The next periods are added as they come up.' : 'Set the business facts so the rules know what applies.'}</p> : (
            <div className="table-wrap">
              <table className="data-table">
                <caption className="sr-only">Upcoming filings</caption>
                <thead><tr><th>Due</th><th>Filing</th><th>Form</th><th>Authority</th><th className="text-right">Fee</th><th>Status</th></tr></thead>
                <tbody>
                  {upcoming.map((r) => (
                    <tr key={r.id} className="cursor-pointer hover:bg-sunken/50" onClick={() => setOpen(r.id)} tabIndex={0} onKeyDown={(ev) => { if (ev.key === 'Enter') setOpen(r.id); }}>
                      <td className="whitespace-nowrap"><div className="num">{date(String(r.due_on))}</div><DueChip date={String(r.due_on)} status={String(r.due_on) < today() ? 'expired' : 'current'} /></td>
                      <td><span className="font-medium text-ink">{String(r.title)}</span>{r.period ? <span className="block text-xs text-muted">Period {String(r.period)}</span> : null}</td>
                      <td className="text-sm">{String(r.form ?? '—')}</td>
                      <td className="text-sm text-ink-soft">{String(r.authority ?? r.jurisdiction ?? '—')}</td>
                      <td className="text-right">{r.fee ? <Money value={String(r.fee)} cents /> : '—'}</td>
                      <td><StatusBadge status={r.status === 'prepared' ? 'active' : r.status === 'extended' ? 'needs_review' : 'pending'} label={STATUS_LABEL[String(r.status)]} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Query>
      </Card>

      {past.length > 0 && (
        <Card title="Filed and closed" actions={<button className="btn-ghost btn-sm" onClick={() => setShowPast(!showPast)} aria-expanded={showPast}>{showPast ? 'Hide' : `Show ${past.length}`}</button>} pad={false}>
          {showPast && (
            <div className="table-wrap">
              <table className="data-table">
                <thead><tr><th>Filing</th><th>Due</th><th>Filed</th><th>Confirmation</th><th className="text-right">Paid</th><th>Status</th></tr></thead>
                <tbody>{past.map((r) => (
                  <tr key={r.id} className="cursor-pointer hover:bg-sunken/50" onClick={() => setOpen(r.id)}>
                    <td>{String(r.title)}</td><td className="num">{date(String(r.due_on))}</td><td className="num">{r.filed_on ? date(String(r.filed_on)) : '—'}</td>
                    <td className="text-sm">{String(r.confirmation ?? '—')}</td><td className="text-right">{r.amount_paid ? <Money value={String(r.amount_paid)} cents /> : '—'}</td>
                    <td><StatusBadge status={r.status === 'filed' ? 'active' : 'draft'} label={STATUS_LABEL[String(r.status)]} /></td>
                  </tr>
                ))}</tbody>
              </table>
            </div>
          )}
        </Card>
      )}

      <Card title="What this business files" subtitle="Every filing rule and whether it applies, with the reason and source."
        actions={<button className="btn-ghost btn-sm" onClick={() => setShowRules(!showRules)} aria-expanded={showRules}>{showRules ? 'Hide' : 'Show all rules'}</button>}>
        <Query q={rules}>
          {(rs) => (
            <ul className="divide-y divide-line text-sm">
              {rs.filter((r) => r.applies || showRules).map((r) => (
                <li key={r.key} className="flex items-start gap-3 py-2">
                  <span className={`badge mt-0.5 shrink-0 ${r.applies ? 'bg-positive/10 text-positive' : 'bg-sunken text-muted'}`}>{r.applies ? 'Files' : 'No'}</span>
                  <div className="min-w-0 flex-1">
                    <p className={r.applies ? 'font-medium text-ink' : 'text-ink-soft'}>{r.title} <span className="text-xs font-normal text-muted">· {r.form} · {humanize(r.cadence.replace('_non_quarter', ''))}</span></p>
                    <p className="text-xs text-muted">{r.reason}{r.applies ? ` — ${r.note}` : ''}</p>
                    {r.applies && <p className="text-[11px] text-muted">Source: {r.source}</p>}
                  </div>
                  {r.applies && r.fee && <Money value={r.fee} cents />}
                </li>
              ))}
            </ul>
          )}
        </Query>
      </Card>

      <ResourceSection type="legal_obligations" title="All filings and obligations" filter={{ entity_id: entityId }} defaults={{ status: 'open', recurrence: 'annual', scope_id: scopeId }} view="table"
        hidden={['entity_id']} noun="filing" onOpen={(r) => setOpen(r.id)} columns={['title', 'form', 'period', 'due_on', 'fee', 'status']}
        description="Add anything the rules don’t cover (licenses, permits, registered-agent renewals). Reminders go out 30 days ahead." />

      {open && <FilingDialog id={open} onClose={() => setOpen(null)} />}
      {facts && e && <FactsDialog e={e} onClose={() => setFacts(false)} />}
    </div>
  );
}

/** The facts the filing rules and forms use, in plain controls. */
function FactsDialog({ e, onClose }: { e: AnyRecord; onClose: () => void }) {
  const save = useSaveResource('legal_entities');
  const [v, setV] = useState({
    state_entity_id: String(e.state_entity_id ?? ''), naics_code: String(e.naics_code ?? ''), principal_address: String(e.principal_address ?? ''), registered_agent: String(e.registered_agent ?? ''),
    has_employees: !!e.has_employees, pays_contractors: !!e.pays_contractors, collects_sales_tax: !!e.collects_sales_tax, sales_tax_frequency: String(e.sales_tax_frequency ?? 'quarterly'),
    foreign_states: (Array.isArray(e.foreign_states) ? (e.foreign_states as string[]) : []).join(', '), auto_filings: e.auto_filings !== false,
  });
  const flag = (k: 'has_employees' | 'pays_contractors' | 'collects_sales_tax' | 'auto_filings', label: string, hint: string) => (
    <label className="flex items-start gap-3 text-sm"><input type="checkbox" className="mt-0.5 h-5 w-5 min-h-0" checked={v[k]} onChange={(ev) => setV({ ...v, [k]: ev.target.checked })} />
      <span><span className="font-medium">{label}</span><span className="block text-xs text-muted">{hint}</span></span></label>
  );
  return (
    <Dialog open onClose={onClose} title="Business facts for filings" wide>
      <form className="space-y-5" onSubmit={(ev) => {
        ev.preventDefault();
        save.mutate({ id: String(e.id), version: Number(e.edit_version), data: { ...v, state_entity_id: v.state_entity_id || null, naics_code: v.naics_code || null, principal_address: v.principal_address || null,
          registered_agent: v.registered_agent || null, sales_tax_frequency: v.collects_sales_tax ? v.sales_tax_frequency : null,
          foreign_states: v.foreign_states.split(/[,\s]+/).map((s) => s.trim().toUpperCase()).filter(Boolean) } }, { onSuccess: onClose });
      }}>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <label className="field"><span>State entity ID</span><input value={v.state_entity_id} onChange={(ev) => setV({ ...v, state_entity_id: ev.target.value })} placeholder="NJ: 10-digit business entity ID" /></label>
          <label className="field"><span>NAICS code</span><input value={v.naics_code} inputMode="numeric" onChange={(ev) => setV({ ...v, naics_code: ev.target.value })} placeholder="e.g. 541611" /></label>
          <label className="field sm:col-span-2"><span>Principal business address</span><textarea rows={2} value={v.principal_address} onChange={(ev) => setV({ ...v, principal_address: ev.target.value })} /></label>
          <label className="field"><span>Registered agent</span><input value={v.registered_agent} onChange={(ev) => setV({ ...v, registered_agent: ev.target.value })} /></label>
          <label className="field"><span>Also registered in (states)</span><input value={v.foreign_states} onChange={(ev) => setV({ ...v, foreign_states: ev.target.value })} placeholder="e.g. DE, NY" /></label>
        </div>
        <fieldset className="space-y-3"><legend className="mb-1 text-sm font-medium">What the business does</legend>
          {flag('has_employees', 'Has employees (W-2 payroll)', 'Adds quarterly 941 and NJ-927/WR-30, and annual 940 and W-2s.')}
          {flag('pays_contractors', 'Pays contractors', 'Adds 1099-NEC filings each January.')}
          {flag('collects_sales_tax', 'Collects sales tax', 'Adds NJ ST-50 quarterly returns (and ST-51 monthly payments if monthly).')}
          {v.collects_sales_tax && <label className="field max-w-xs"><span>Sales tax filing frequency</span><select value={v.sales_tax_frequency} onChange={(ev) => setV({ ...v, sales_tax_frequency: ev.target.value })}>
            <option value="quarterly">Quarterly</option><option value="monthly">Monthly + quarterly</option><option value="annual">Annual</option></select></label>}
          {flag('auto_filings', 'Keep the filing calendar up to date automatically', 'Turn off to manage this business’s filings by hand.')}
        </fieldset>
        <FormError error={save.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save</button></div>
      </form>
    </Dialog>
  );
}

function CopyButton({ text, label }: { text: string; label: string }) {
  const [done, setDone] = useState(false);
  return (
    <button type="button" className="btn-ghost btn-sm shrink-0" aria-label={`Copy ${label}`}
      onClick={() => void navigator.clipboard?.writeText(text).then(() => { setDone(true); setTimeout(() => setDone(false), 1500); })}>{done ? 'Copied' : 'Copy'}</button>
  );
}

/** The portal's fields in the order it asks for them, each with the value to enter and a copy button. */
function PortalSteps({ p, id }: { p: Packet; id: string }) {
  const check = useCommand<Record<string, never>, { status: string; confirmation?: string }>(`filings/${id}/check-inbox`);
  const o = p.obligation;
  return (
    <section aria-label="File on the portal" className="rounded-lg border border-pine/30 bg-pine-tint/40 p-4">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h3 className="text-sm font-semibold">File on the portal, step by step</h3>
        {o.portal_url ? <a className="btn-primary btn-sm" href={String(o.portal_url)} target="_blank" rel="noopener noreferrer">Open the portal ↗</a> : null}
      </div>
      <ol className="space-y-2">
        {p.steps.map((st, i) => (
          <li key={i} className="flex items-start gap-3 rounded-md bg-surface px-3 py-2">
            <span className="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-pine text-[11px] font-semibold text-white" aria-hidden>{i + 1}</span>
            <div className="min-w-0 flex-1">
              <p className="text-sm">{st.label}</p>
              {st.value ? <p className="whitespace-pre-line break-words font-mono text-sm text-ink">{st.value}</p>
                : st.missing ? <p className="text-xs text-warning">{st.source === 'inbox' ? 'No emailed-imports address yet; set one up under Imports → Email.' : 'Not on file yet; add it in Business facts.'}</p> : null}
              {st.hint && <p className="text-xs text-muted">{st.hint}</p>}
            </div>
            {st.value && <CopyButton text={st.value} label={st.label} />}
          </li>
        ))}
      </ol>
      <div className="mt-3 flex flex-wrap items-center gap-3 text-xs text-ink-soft">
        <span className="flex-1">{p.inbox_address
          ? <>When the agency emails the confirmation to <strong>{p.inbox_address}</strong>, it’s matched to this filing and recorded as filed with the confirmation number and receipt.</>
          : 'Record the confirmation below once filed.'}</span>
        {p.inbox_address && <button type="button" className="btn-secondary btn-sm" disabled={check.isPending} onClick={() => check.mutate({})}>{check.isPending ? 'Checking…' : 'Check the inbox now'}</button>}
      </div>
      {check.data && <p className="mt-2 text-xs" role="status">{check.data.status === 'filed' ? `Found it — recorded as filed (confirmation ${check.data.confirmation}).` : 'No confirmation in the inbox yet.'}</p>}
      <FormError error={check.error} />
    </section>
  );
}

/** One filing: what to have ready, the facts and figures to enter, and recording it once filed. */
export function FilingDialog({ id, onClose }: { id: string; onClose: () => void }) {
  const ws = useWorkspace();
  const q = useWsQuery<Packet>(['filing-packet', id], `filings/${id}/packet`);
  const rec = useResource('legal_obligations', id);
  const save = useSaveResource('legal_obligations');
  const [mode, setMode] = useState<'view' | 'filed' | 'extend'>('view');
  const [f, setF] = useState({ filed_on: today(), confirmation: '', amount_paid: '', document_id: '' });
  const [ext, setExt] = useState('');
  const update = (data: Record<string, unknown>, done = true) => rec.data && save.mutate({ id, version: Number(rec.data.edit_version), data }, { onSuccess: () => (done ? onClose() : setMode('view')) });
  return (
    <Dialog open onClose={onClose} title={String(q.data?.obligation.title ?? 'Filing')} wide>
      <Query q={q}>
        {(p) => {
          const o = p.obligation;
          const isOpen = OPEN.includes(String(o.status));
          return (
            <div className="space-y-5">
              <div className="flex flex-wrap items-center gap-3 text-sm">
                <StatusBadge status={o.status === 'filed' ? 'active' : isOpen ? 'pending' : 'draft'} label={STATUS_LABEL[String(o.status)]} />
                {isOpen && <DueChip date={String(o.due_on)} status={String(o.due_on) < today() ? 'expired' : 'current'} />}
                <span className="text-ink-soft">{[o.form, p.rule?.authority ?? o.authority, o.period ? `Period ${String(o.period)}` : null, `Due ${date(String(o.due_on))}`].filter(Boolean).map(String).join(' · ')}</span>
                {o.fee ? <span className="ml-auto font-medium">Fee <Money value={String(o.fee)} cents /></span> : null}
              </div>
              {p.warnings.map((w, i) => <Notice key={i} tone="warning">{w}</Notice>)}
              {isOpen && p.steps.length > 0 && <PortalSteps p={p} id={id} />}
              {o.status === 'filed' && <Notice tone="success">Filed {o.filed_on ? date(String(o.filed_on)) : ''}{o.confirmation ? ` · confirmation ${String(o.confirmation)}` : ''}{o.amount_paid ? ` · paid ${money(String(o.amount_paid), { cents: true })}` : ''}.</Notice>}
              <div className="grid gap-5 lg:grid-cols-2">
                {p.rule && (
                  <section aria-label="Checklist"><h3 className="mb-2 text-sm font-semibold">Before you file</h3>
                    <ul className="space-y-1.5 text-sm">{p.rule.checklist.map((c) => <li key={c} className="flex gap-2"><span aria-hidden className="text-muted">☐</span>{c}</li>)}</ul>
                    <p className="mt-3 text-xs text-ink-soft">{p.rule.note}</p>
                    <p className="mt-1 text-[11px] text-muted">Source: {p.rule.source} · rules {p.rule.version}</p>
                  </section>
                )}
                {p.facts.length > 0 && <section aria-label="Entity facts"><h3 className="mb-2 text-sm font-semibold">What the form asks for</h3><KeyValue items={p.facts.map(([k, v]) => [k, v])} /></section>}
              </div>
              {p.figures.map((fig) => (
                <section key={fig.title} aria-label={fig.title}>
                  <h3 className="mb-1 text-sm font-semibold">{fig.title}</h3>
                  {fig.note && <p className="mb-2 text-xs text-muted">{fig.note}</p>}
                  {fig.rows.length === 0 ? <p className="text-sm text-muted">Nothing in the books for this period.</p> : (
                    <div className="table-wrap"><table className="data-table">
                      <thead><tr>{Object.keys(fig.rows[0]!).map((k) => <th key={k} className={k === 'amount' || k === 'lines' ? 'text-right' : ''}>{humanize(k)}</th>)}</tr></thead>
                      <tbody>{fig.rows.map((r, i) => <tr key={i}>{Object.entries(r).map(([k, v]) => <td key={k} className={k === 'amount' || k === 'lines' ? 'text-right' : ''}>{k === 'amount' ? <Money value={String(v ?? 0)} cents /> : k === 'section' ? humanize(String(v)) : String(v ?? '—')}</td>)}</tr>)}</tbody>
                      {fig.total && <tfoot><tr className="font-semibold"><td colSpan={Object.keys(fig.rows[0]!).length - 1}>Total</td><td className="text-right"><Money value={fig.total} cents /></td></tr></tfoot>}
                    </table></div>
                  )}
                </section>
              ))}
              {mode === 'filed' && (
                <form className="space-y-4 rounded-lg border border-line p-4" onSubmit={(ev) => { ev.preventDefault(); update({ status: 'filed', filed_on: f.filed_on, confirmation: f.confirmation || null, amount_paid: f.amount_paid || null, document_id: f.document_id || null }); }}>
                  <p className="text-sm font-medium">Record the filing</p>
                  <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <label className="field"><span>Filed on</span><input type="date" required value={f.filed_on} onChange={(ev) => setF({ ...f, filed_on: ev.target.value })} /></label>
                    <label className="field"><span>Confirmation number</span><input value={f.confirmation} onChange={(ev) => setF({ ...f, confirmation: ev.target.value })} /></label>
                    <label className="field"><span>Amount paid</span><input inputMode="decimal" value={f.amount_paid} onChange={(ev) => setF({ ...f, amount_paid: ev.target.value })} placeholder={o.fee ? String(Number(o.fee)) : ''} /></label>
                  </div>
                  <div><span className="mb-1 block text-sm">Receipt or filed copy</span><DocumentField value={f.document_id} onChange={(d) => setF({ ...f, document_id: d })} scopeId={String(o.scope_id)} docType="receipt" title={`${String(o.title)} — filed`} /></div>
                  <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={() => setMode('view')}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save as filed</button></div>
                </form>
              )}
              {mode === 'extend' && (
                <form className="flex flex-wrap items-end gap-3 rounded-lg border border-line p-4" onSubmit={(ev) => { ev.preventDefault(); update({ status: 'extended', due_on: ext }, false); }}>
                  <label className="field"><span>Extended due date</span><input type="date" required value={ext} onChange={(ev) => setExt(ev.target.value)} /></label>
                  <p className="flex-1 text-xs text-muted">An extension moves the filing, not any tax owed. File the extension form first, then record the new date here.</p>
                  <button type="button" className="btn-secondary" onClick={() => setMode('view')}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save</button>
                </form>
              )}
              <FormError error={save.error} />
              <p className="text-xs text-muted">{p.note}</p>
              <div className="flex flex-wrap items-center justify-end gap-2 border-t border-line pt-4">
                <a className="btn-secondary btn-sm" href={`/api/v1/workspaces/${ws.id}/print/filing/${id}`} target="_blank" rel="noopener noreferrer">Worksheet PDF</a>
                {o.portal_url && !(isOpen && p.steps.length) ? <a className="btn-secondary btn-sm" href={String(o.portal_url)} target="_blank" rel="noopener noreferrer">Open the filing portal ↗</a> : null}
                {isOpen && mode === 'view' && <>
                  <button className="btn-ghost btn-sm" disabled={save.isPending} onClick={() => update({ status: 'waived' })}>Not required</button>
                  {o.status !== 'prepared' && <button className="btn-secondary btn-sm" disabled={save.isPending} onClick={() => update({ status: 'prepared' }, false)}>Mark prepared</button>}
                  <button className="btn-secondary btn-sm" onClick={() => setMode('extend')}>Extend</button>
                  <button className="btn-primary btn-sm" onClick={() => setMode('filed')}>Record filing</button>
                </>}
                {!isOpen && rec.data && <button className="btn-ghost btn-sm" disabled={save.isPending} onClick={() => update({ status: 'open' }, false)}>Reopen</button>}
              </div>
            </div>
          );
        }}
      </Query>
    </Dialog>
  );
}

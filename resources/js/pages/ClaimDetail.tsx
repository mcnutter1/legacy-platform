import { useState, type ReactNode } from 'react';
import { Link, useParams, useSearchParams } from 'react-router';
import { useResource, useSaveResource, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, KeyValue, Money, Notice, PageHeader, PrintButton, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { ResourceForm, ResourceSection, useMetaFor } from '../components/resource';
import { DocumentsSection, useLinkedDocs } from '../components/documents';
import { date, humanize, money } from '../lib/format';

type Stage = { id: string; label: string; reached_on: string | null };
type Item = AnyRecord & { line: { id: string; coverage: string; limit: string | null; suggested: boolean } | null; approved_effective: string };
type Totals = {
  basis: 'breakdown' | 'quotes' | 'estimate'; loss: string; quoted: string; claimed: string; covered: string; covered_after_limits: string; not_covered: string; pending: string;
  withdrawn: string; depreciation: string; deductible: string; expected_payout: string; payable_now: string; potential_payout: string; paid: string; outstanding: string;
  public_adjuster_fee: string; public_adjuster_fee_estimated: boolean; net_recovery: string; out_of_pocket: string;
};
export type ClaimWorksheet = {
  claim: AnyRecord; policy: { id: string; name: string; carrier: string | null; kind: string } | null; subject: { type: 'property' | 'asset'; id: string; name: string } | null;
  stages: Stage[]; events: AnyRecord[]; quotes: AnyRecord[]; items: Item[]; payments: AnyRecord[];
  coverage_lines: { coverage: string; limit: string | null; claimed: string; covered: string }[];
  deductibles: { coverage_id: string; label: string; amount: string }[]; deductible: { amount: string; source: 'claim' | 'policy' | 'none'; label: string | null };
  totals: Totals; warnings: { level: 'info' | 'warning'; text: string }[]; note: string;
};

const PIPELINE = ['reported', 'opened', 'inspection', 'contractor_assessment', 'submitted', 'negotiation', 'approved', 'paid', 'repairs', 'closed'];
const ENDED = ['denied', 'withdrawn'];
const DECISION_CLS: Record<string, string> = {
  covered: 'bg-positive/10 text-positive', partial: 'bg-gold-tint text-warning', not_covered: 'bg-negative/10 text-negative', pending: 'bg-sunken text-ink-soft', withdrawn: 'bg-sunken text-muted',
};
const today = () => new Date().toISOString().slice(0, 10);

/** The claim's stages left to right; reached ones carry their date, the current one is highlighted. */
function StageTracker({ w, onPick }: { w: ClaimWorksheet; onPick: (stage: string) => void }) {
  const current = String(w.claim.stage);
  const ended = ENDED.includes(current);
  const at = PIPELINE.indexOf(current);
  const steps = w.stages.filter((s) => PIPELINE.includes(s.id) || s.id === current);
  return (
    <nav aria-label="Claim stages" className="card px-2 py-4">
      <ol className="flex items-start">
        {steps.map((s, i) => {
          const idx = PIPELINE.indexOf(s.id);
          const done = !ended && idx >= 0 && idx < at;
          const isCurrent = s.id === current;
          const dot = isCurrent ? (ended ? 'border-negative bg-negative text-white' : 'border-pine bg-pine text-white') : done || s.reached_on ? 'border-pine bg-pine-tint text-pine' : 'border-line bg-surface text-muted';
          return (
            <li key={s.id} className="relative flex min-w-0 flex-1 justify-center">
              {i > 0 && <span aria-hidden className={`absolute right-1/2 top-[17px] h-0.5 w-full ${done || isCurrent ? 'bg-pine' : 'bg-line'}`} />}
              <button type="button" onClick={() => onPick(s.id)} aria-current={isCurrent ? 'step' : undefined}
                className="relative flex w-full flex-col items-center gap-1 rounded-lg px-0.5 py-1 text-center hover:bg-sunken/60 focus-visible:outline-2" title={`Set the stage to ${s.label}`}>
                <span className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 text-xs font-semibold ${dot}`}>{done || (s.reached_on && !isCurrent) ? '✓' : i + 1}</span>
                <span className={`text-[11px] leading-tight sm:text-xs ${isCurrent ? 'font-semibold text-ink' : 'text-ink-soft'}`}>{s.label}</span>
                <span className="text-[10px] text-muted">{s.reached_on ? date(s.reached_on) : '\u00a0'}</span>
              </button>
            </li>
          );
        })}
      </ol>
    </nav>
  );
}

/** Set the stage on a chosen date with an optional note; the timeline entry is written first so it keeps that date. */
function StageDialog({ w, stage, onClose }: { w: ClaimWorksheet; stage: string; onClose: () => void }) {
  const label = w.stages.find((s) => s.id === stage)?.label ?? humanize(stage);
  const [on, setOn] = useState(today());
  const [notes, setNotes] = useState('');
  const event = useSaveResource('claim_events');
  const claim = useSaveResource('insurance_claims');
  const busy = event.isPending || claim.isPending;
  const save = async () => {
    await event.mutateAsync({ data: { scope_id: w.claim.scope_id, claim_id: w.claim.id, stage, occurred_on: on, title: label, notes: notes.trim() || null } });
    await claim.mutateAsync({ id: String(w.claim.id), data: { stage, ...(['closed', 'denied', 'withdrawn'].includes(stage) ? { closed_on: on } : {}) }, version: Number(w.claim.edit_version) });
    onClose();
  };
  return (
    <Dialog open onClose={onClose} title={`Move to: ${label}`}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
        <label className="field"><span>Date</span><input type="date" required value={on} onChange={(e) => setOn(e.target.value)} /></label>
        <label className="field"><span>Note (optional)</span><textarea rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="e.g. Adjuster visit booked; claim number assigned" /></label>
        <FormError error={event.error ?? claim.error} />
        <div className="flex justify-end gap-2">
          <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
          <button type="submit" className="btn-primary" disabled={busy}>Save</button>
        </div>
      </form>
    </Dialog>
  );
}

/** From the loss to what the family ends up paying, one line per step. */
function PayoutMath({ w }: { w: ClaimWorksheet }) {
  const t = w.totals;
  const n = (v: string) => Number(v);
  const lossLabel = t.basis === 'breakdown' ? 'Claimed (breakdown)' : t.basis === 'quotes' ? 'Contractor quotes' : 'Estimated loss';
  const rows: [ReactNode, string | null, 'minus' | 'total' | 'plain' | 'sub'][] = [[lossLabel, t.loss, 'plain']];
  if (t.basis === 'breakdown') {
    if (n(t.not_covered)) rows.push(['Not covered', t.not_covered, 'minus']);
    if (n(t.pending)) rows.push(['Awaiting a decision', t.pending, 'minus']);
    if (n(t.covered) !== n(t.covered_after_limits)) rows.push(['Above coverage limits', String(n(t.covered) - n(t.covered_after_limits)), 'minus']);
    rows.push(['Covered', t.covered_after_limits, 'total']);
  }
  rows.push([<>Deductible{w.deductible.label ? <span className="text-muted"> · {w.deductible.label}</span> : null}</>, t.deductible, 'minus']);
  const payout = t.basis === 'breakdown' ? t.expected_payout : t.potential_payout;
  rows.push([t.basis === 'breakdown' ? 'Expected payout' : 'Potential payout (if all of it is covered)', payout, 'total']);
  if (t.basis === 'breakdown' && n(t.pending)) rows.push(['If the lines awaiting a decision are approved', t.potential_payout, 'sub']);
  if (n(t.depreciation)) rows.push(['of which recoverable depreciation, paid after repairs', t.depreciation, 'sub']);
  if (n(t.public_adjuster_fee)) rows.push([`Public adjuster fee${t.public_adjuster_fee_estimated ? ` (${Number(w.claim.public_adjuster_fee_pct)}%, estimated)` : ''}`, t.public_adjuster_fee, 'minus']);
  rows.push(['Net to you', t.net_recovery, 'total']);
  rows.push(['Paid so far', t.paid, 'plain'], ['Still to come', t.outstanding, 'plain'], ['Your out-of-pocket cost', t.out_of_pocket, 'total']);
  const max = Math.max(n(t.loss), 1);
  const seg = (v: string, cls: string, label: string) => n(v) > 0 && <span key={label} className={`h-full ${cls}`} style={{ width: `${(n(v) / max) * 100}%` }} title={`${label}: ${money(v, { cents: true })}`} />;
  const toCome = Math.max(0, n(t.net_recovery) - n(t.paid));
  return (
    <div className="space-y-4">
      <div>
        <div className="flex h-3 w-full overflow-hidden rounded-full bg-sunken" aria-hidden>
          {seg(t.paid, 'bg-pine', 'Paid')}{seg(String(toCome), 'bg-info/60', 'Still to come')}{seg(t.public_adjuster_fee, 'bg-gold', 'Adjuster fee')}
          {seg(t.deductible, 'bg-ink-soft/50', 'Deductible')}{seg(t.basis === 'breakdown' ? t.not_covered : '0', 'bg-negative/60', 'Not covered')}
        </div>
        <p className="mt-1.5 flex flex-wrap gap-x-4 gap-y-1 text-xs text-ink-soft">
          <span><i className="mr-1 inline-block h-2 w-2 rounded-full bg-pine" />Paid</span><span><i className="mr-1 inline-block h-2 w-2 rounded-full bg-info/60" />Still to come</span>
          <span><i className="mr-1 inline-block h-2 w-2 rounded-full bg-gold" />Adjuster fee</span><span><i className="mr-1 inline-block h-2 w-2 rounded-full bg-ink-soft/50" />Deductible</span>
          <span><i className="mr-1 inline-block h-2 w-2 rounded-full bg-negative/60" />Not covered</span>
        </p>
      </div>
      <table className="data-table">
        <caption className="sr-only">How the payout is calculated</caption>
        <tbody>
          {rows.map(([label, v, kind], i) => (
            <tr key={i} className={kind === 'total' ? 'font-semibold' : ''}>
              <th scope="row" className={`text-left text-sm font-normal normal-case tracking-normal ${kind === 'total' ? 'font-semibold text-ink' : kind === 'sub' ? 'pl-6 text-xs text-muted' : 'text-ink-soft'}`}>{label}</th>
              <td className={`text-right ${kind === 'sub' ? 'text-xs text-muted' : ''}`}>{kind === 'minus' ? '−' : ''}<Money value={v} cents /></td>
            </tr>
          ))}
        </tbody>
      </table>
      <p className="text-xs text-muted">{w.note}</p>
    </div>
  );
}

function CoverageByLine({ w }: { w: ClaimWorksheet }) {
  if (!w.coverage_lines.length) return <p className="text-sm text-muted">Tie breakdown lines to a coverage (or pick a category) to compare them with the policy limits.</p>;
  return (
    <div className="table-wrap">
      <table className="data-table">
        <caption className="sr-only">Claimed and covered amounts by coverage line</caption>
        <thead><tr><th>Coverage</th><th className="text-right">Limit</th><th className="text-right">Claimed</th><th className="text-right">Covered</th></tr></thead>
        <tbody>
          {w.coverage_lines.map((l) => (
            <tr key={l.coverage}>
              <td>{l.coverage}</td><td className="text-right">{l.limit ? <Money value={l.limit} /> : '—'}</td><td className="text-right"><Money value={l.claimed} cents /></td>
              <td className={`text-right ${l.limit && Number(l.covered) > Number(l.limit) ? 'text-negative' : ''}`}><Money value={l.covered} cents /></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Covered, partly covered and denied lines with the reason, grouped by decision. */
function Breakdown({ w }: { w: ClaimWorksheet }) {
  const order = ['covered', 'partial', 'pending', 'not_covered', 'withdrawn'];
  const items = [...w.items].sort((a, b) => order.indexOf(String(a.decision ?? 'pending')) - order.indexOf(String(b.decision ?? 'pending')));
  return (
    <div className="space-y-6">
      {items.length > 0 && (
        <Card title="What was covered and what wasn’t" pad={false}>
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">Claim breakdown</caption>
              <thead><tr><th>Item</th><th>Coverage</th><th className="text-right">Claimed</th><th className="text-right">Covered</th><th className="text-right">Depreciation</th><th>Decision</th></tr></thead>
              <tbody>
                {items.map((i) => (
                  <tr key={String(i.id)}>
                    <td><div className="font-medium text-ink">{String(i.description)}</div><div className="text-xs text-muted">{humanize(String(i.category))}{i.reason ? ` · ${String(i.reason)}` : ''}</div></td>
                    <td className="text-sm">{i.line ? <>{i.line.coverage}{i.line.suggested && <span className="text-xs text-muted"> (by category)</span>}</> : <span className="text-muted">—</span>}</td>
                    <td className="text-right"><Money value={String(i.claimed_amount)} cents /></td>
                    <td className="text-right"><Money value={i.approved_effective} cents /></td>
                    <td className="text-right">{i.depreciation ? <Money value={String(i.depreciation)} cents /> : '—'}</td>
                    <td><span className={`badge ${DECISION_CLS[String(i.decision ?? 'pending')]}`}>{humanize(String(i.decision ?? 'pending'))}</span></td>
                  </tr>
                ))}
              </tbody>
              <tfoot>
                <tr className="font-semibold"><td colSpan={2}>Total</td><td className="text-right"><Money value={w.totals.claimed} cents /></td><td className="text-right"><Money value={w.totals.covered} cents /></td>
                  <td className="text-right"><Money value={w.totals.depreciation} cents /></td><td /></tr>
              </tfoot>
            </table>
          </div>
        </Card>
      )}
      <ResourceSection type="claim_items" filter={{ claim_id: String(w.claim.id) }} defaults={{ scope_id: w.claim.scope_id }} hidden={['claim_id']} view="table" title="Edit the breakdown" noun="line"
        columns={['category', 'description', 'claimed_amount', 'approved_amount', 'depreciation', 'decision']}
        description="One line per repair or item: what you claimed, what the insurer approved (replacement cost), any depreciation held back, and why anything was denied. Link the quote it came from and the coverage it falls under." />
    </div>
  );
}

function Timeline({ w }: { w: ClaimWorksheet }) {
  const [adding, setAdding] = useState(false);
  const [v, setV] = useState({ occurred_on: today(), title: '', notes: '' });
  const save = useSaveResource('claim_events');
  return (
    <Card title="Timeline" subtitle="Stage changes and notes: calls, adjuster visits, letters, supplements." actions={<button className="btn-secondary btn-sm" onClick={() => setAdding(true)}>Add note</button>}>
      {!w.events.length && <p className="text-sm text-muted">Nothing yet.</p>}
      <ol className="relative space-y-4 border-l border-line pl-5">
        {w.events.map((e) => (
          <li key={String(e.id)}>
            <span className={`absolute -left-[5px] mt-1.5 h-2.5 w-2.5 rounded-full ${e.stage === 'note' ? 'bg-line' : 'bg-pine'}`} aria-hidden />
            <p className="text-sm"><span className="font-medium text-ink">{String(e.title)}</span> <span className="text-xs text-muted">· {date(String(e.occurred_on))}</span>
              {e.stage !== 'note' && <span className="ml-2"><StatusBadge status="active" label="Stage" /></span>}</p>
            {e.notes ? <p className="whitespace-pre-line text-sm text-ink-soft">{String(e.notes)}</p> : null}
          </li>
        ))}
      </ol>
      <Dialog open={adding} onClose={() => setAdding(false)} title="Add a note">
        <form className="space-y-4" onSubmit={(ev) => { ev.preventDefault(); save.mutate({ data: { scope_id: w.claim.scope_id, claim_id: w.claim.id, stage: 'note', ...v, notes: v.notes || null } }, { onSuccess: () => { setAdding(false); setV({ occurred_on: today(), title: '', notes: '' }); } }); }}>
          <label className="field"><span>Date</span><input type="date" required value={v.occurred_on} onChange={(e) => setV({ ...v, occurred_on: e.target.value })} /></label>
          <label className="field"><span>What happened</span><input required maxLength={200} value={v.title} onChange={(e) => setV({ ...v, title: e.target.value })} placeholder="e.g. Sent quotes to the adjuster" /></label>
          <label className="field"><span>Details (optional)</span><textarea rows={3} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} /></label>
          <FormError error={save.error} />
          <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={() => setAdding(false)}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Add</button></div>
        </form>
      </Dialog>
    </Card>
  );
}

export default function ClaimDetail() {
  const { id = '' } = useParams();
  const { path } = useWorkspace();
  const q = useWsQuery<ClaimWorksheet>(['insurance-claim', id], `insurance/claims/${id}`);
  const record = useResource('insurance_claims', id);
  const meta = useMetaFor('insurance_claims');
  const docs = useLinkedDocs('claim', id);
  const [params] = useSearchParams();
  const [tab, setTab] = useState(params.get('tab') ?? 'overview');
  const [edit, setEdit] = useState(false);
  const [stage, setStage] = useState<string | null>(null);
  return (
    <Query q={q}>
      {(w) => {
        const c = w.claim;
        const t = w.totals;
        const next = PIPELINE[PIPELINE.indexOf(String(c.stage)) + 1];
        const subjectPath = w.subject ? path(w.subject.type === 'property' ? `real-estate/${w.subject.id}` : `assets/${w.subject.id}`) : null;
        const cid = String(c.id);
        return (
          <div className="space-y-6">
            <PageHeader eyebrow={`Insurance claim${c.cause ? ` · ${humanize(String(c.cause))}` : ''}`} title={String(c.description)}
              crumbs={w.policy ? [{ label: w.policy.name, to: `insurance/${w.policy.id}` }, { label: 'Claims', to: `insurance/${w.policy.id}?tab=claims` }] : undefined}
              description={<>
                {w.policy ? <Link className="link" to={path(`insurance/${w.policy.id}`)}>{w.policy.name}</Link> : 'Policy'}
                {w.subject && subjectPath && <> · <Link className="link" to={subjectPath}>{w.subject.name}</Link></>}
                {` · Loss on ${date(String(c.loss_date))}`}{c.claim_number ? ` · Claim #${String(c.claim_number)}` : ''}
              </>}
              actions={<div className="flex gap-2">
                {next && !ENDED.includes(String(c.stage)) && <button className="btn-primary btn-sm" onClick={() => setStage(next)}>Move to {w.stages.find((s) => s.id === next)?.label}</button>}
                <PrintButton subject="claim" id={cid} />
                <button className="btn-secondary btn-sm" onClick={() => setEdit(true)} disabled={!record.data}>Edit</button>
              </div>} />
            <StageTracker w={w} onPick={setStage} />
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
              <Stat label={t.basis === 'breakdown' ? 'Claimed' : t.basis === 'quotes' ? 'Quoted' : 'Estimated loss'} value={money(t.loss, { cents: true })}
                hint={`${w.quotes.length} quote${w.quotes.length === 1 ? '' : 's'}`} />
              <Stat label="Deductible" value={money(t.deductible, { cents: true })} hint={w.deductible.source === 'claim' ? 'Set on the claim' : w.deductible.label ?? 'Not set'} />
              {t.basis === 'breakdown' && !Number(t.pending)
                ? <Stat label="Expected payout" value={money(t.expected_payout, { cents: true })} hint={Number(t.not_covered) ? `${money(t.not_covered)} not covered` : undefined} />
                : <Stat label="Potential payout" value={money(t.potential_payout, { cents: true })}
                  hint={t.basis === 'breakdown' ? `${money(t.expected_payout, { cents: true })} approved so far` : 'Before the insurer’s decision'} />}
              <Stat label="Paid" value={money(t.paid, { cents: true })} tone={Number(t.paid) ? 'positive' : 'neutral'} hint={Number(t.outstanding) ? `${money(t.outstanding, { cents: true })} to come` : undefined} />
              <Stat label="Out of pocket" value={money(t.out_of_pocket, { cents: true })} tone={Number(t.out_of_pocket) ? 'negative' : 'neutral'} hint="After the payout and fees" />
            </div>
            {w.warnings.map((x, i) => <Notice key={i} tone={x.level === 'warning' ? 'warning' : 'info'}>{x.text}</Notice>)}
            <Tabs value={tab} onChange={setTab} tabs={[{ id: 'overview', label: 'Overview' }, { id: 'breakdown', label: 'Breakdown', count: w.items.length },
              { id: 'quotes', label: 'Contractors & quotes', count: w.quotes.length }, { id: 'payments', label: 'Payments', count: w.payments.length },
              { id: 'timeline', label: 'Timeline', count: w.events.length }, { id: 'documents', label: 'Documents', count: docs.data?.length }]} />
            {tab === 'overview' && (
              <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <Card title="Payout calculation" subtitle="What changes the number: coverage decisions, limits, the deductible and fees."><PayoutMath w={w} /></Card>
                <div className="space-y-6">
                  <Card title="Claim details">
                    <KeyValue items={[
                      ['Stage', <StatusBadge key="s" status={String(c.status)} label={w.stages.find((s) => s.id === c.stage)?.label} />],
                      ['Cause', c.cause ? humanize(String(c.cause)) : '—'], ['Date of loss', date(String(c.loss_date))], ['Reported', c.reported_on ? date(String(c.reported_on)) : '—'],
                      ['Claim number', c.claim_number ? String(c.claim_number) : '—'], ['Insurer', w.policy?.carrier ?? '—'],
                      ['Adjuster', [c.adjuster, c.adjuster_contact].filter(Boolean).map(String).join(' · ') || '—'],
                      ['Public adjuster', c.public_adjuster ? `${String(c.public_adjuster)}${c.public_adjuster_fee_pct ? ` (${Number(c.public_adjuster_fee_pct)}% fee)` : ''}` : '—'],
                      ['Deductible basis', c.deductible_basis ? humanize(String(c.deductible_basis)) : w.deductible.label ?? '—'], ['Closed', c.closed_on ? date(String(c.closed_on)) : '—'],
                    ]} />
                    {c.notes ? <p className="mt-4 whitespace-pre-line text-sm text-ink-soft">{String(c.notes)}</p> : null}
                  </Card>
                  <Card title="Against the policy limits" pad={false}><div className="p-4"><CoverageByLine w={w} /></div></Card>
                  {w.deductibles.length > 0 && (
                    <Card title="Deductibles on the policy">
                      <ul className="space-y-1 text-sm">{w.deductibles.map((d) => <li key={d.coverage_id} className="flex justify-between"><span>{d.label}</span><Money value={d.amount} /></li>)}</ul>
                    </Card>
                  )}
                </div>
              </div>
            )}
            {tab === 'breakdown' && <Breakdown w={w} />}
            {tab === 'quotes' && (
              <ResourceSection type="claim_quotes" filter={{ claim_id: cid }} defaults={{ scope_id: c.scope_id }} hidden={['claim_id']} noun="quote"
                description="Each contractor’s assessment and price: scope of work, exclusions and the quote document. Mark the one you go with as selected."
                card={(r) => (
                  <div className="space-y-1">
                    <p className="font-medium text-ink">{String(r.contractor)}</p>
                    <p className="text-sm text-ink-soft">{[r.trade ? humanize(String(r.trade)) : null, r.quoted_on ? date(String(r.quoted_on)) : null].filter(Boolean).join(' · ')}</p>
                    <p className="text-lg font-semibold"><Money value={String(r.total)} cents /></p>
                    {r.subtotal ? <p className="text-xs text-muted">{money(String(r.subtotal), { cents: true })} + {money(String(r.tax ?? 0), { cents: true })} tax</p> : null}
                    <StatusBadge status={String(r.status ?? 'received')} />
                  </div>
                )} />
            )}
            {tab === 'payments' && (
              <ResourceSection type="claim_payments" filter={{ claim_id: cid }} defaults={{ scope_id: c.scope_id, payer: w.policy?.carrier ?? undefined }} hidden={['claim_id']} view="table" noun="payment"
                columns={['paid_on', 'kind', 'amount', 'payer', 'payee']}
                description="Checks and transfers from the insurer: advances, the actual-cash-value payment, released depreciation and supplements. Record a public adjuster’s fee as its own line." />
            )}
            {tab === 'timeline' && <Timeline w={w} />}
            {tab === 'documents' && <DocumentsSection subjectType="claim" subjectId={cid} scopeId={String(c.scope_id)} docType="correspondence"
              description="Photos of the damage, contractor quotes, the adjuster’s estimate, letters and proof of payment. They also show on the policy." />}
            {stage && <StageDialog w={w} stage={stage} onClose={() => setStage(null)} />}
            <Dialog open={edit} onClose={() => setEdit(false)} title="Edit claim" wide>
              {meta && record.data && <ResourceForm key={String(record.data.edit_version)} meta={meta} record={record.data} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
            </Dialog>
          </div>
        );
      }}
    </Query>
  );
}

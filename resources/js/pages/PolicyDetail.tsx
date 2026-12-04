import { Fragment, useState, type ReactNode } from 'react';
import { Link, useParams, useSearchParams } from 'react-router';
import { useResource, useResourceList, useSaveResource, useTabCounts, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, KeyValue, Money, Notice, PageHeader, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { ResourceForm, ResourceSection, useMetaFor } from '../components/resource';
import { DocThumb, DocumentsSection, useLinkedDocs } from '../components/documents';
import { ActionList, useActionItems } from '../components/actionItems';
import { DueChip } from '../components/people';
import { AddCoveredItemDialog, CASH_VALUE_KINDS, LIFE_KINDS, annualPremium, coveredItems, headline, kindLabel, lineLimit, protectedPeople, renewal, useCoverageCommands, type Policy, type PolicyLine } from '../components/insurance';
import { TrendChart } from '../components/trendChart';
import { CashValueProjection } from '../components/cashValue';
import { date, humanize, money } from '../lib/format';
import { Combobox, recordOption } from '../components/refPicker';
import { RecordMark } from '../components/media';
import { PROTECTION_KINDS, PolicyProtection } from '../components/policyProtection';

/** Coverage lines grouped by the item they insure, with policy-level fees and credits last. */
function CoverageSchedule({ p }: { p: Policy }) {
  const { path } = useWorkspace();
  const groups = new Map<string, { label: ReactNode; rows: PolicyLine[] }>();
  for (const c of p.coverages.filter((x) => !x.placeholder)) {
    const k = c.line_kind !== 'coverage' && !c.subject_id ? 'policy' : `${c.subject_type ?? ''}|${c.subject_id ?? ''}`;
    if (!groups.has(k)) {
      const to = c.subject_type === 'property' ? `real-estate/${c.subject_id}` : c.subject_type === 'asset' || c.subject_type === 'vehicle' ? `assets/${c.subject_id}` : `family/people/${c.subject_id}`;
      groups.set(k, { label: k === 'policy' ? 'Policy fees, riders & credits' : !c.subject_id ? 'Whole policy' : <Link className="link" to={path(to)}>{c.subject_name}</Link>, rows: [] });
    }
    groups.get(k)!.rows.push(c);
  }
  const ordered = [...groups.entries()].sort(([a], [b]) => (a === 'policy' ? 1 : b === 'policy' ? -1 : 0));
  if (!ordered.length) return <p className="p-5 text-sm text-muted">No coverage lines recorded. Add them on the Coverages tab.</p>;
  return (
    <div className="table-wrap">
      <table className="data-table">
        <caption className="sr-only">Coverage lines for {p.name}</caption>
        <thead><tr><th>Coverage</th><th className="text-right">Limit</th><th className="text-right">Deductible</th><th className="text-right">Premium</th></tr></thead>
        <tbody>
          {ordered.map(([k, g]) => (
            <Fragment key={k}>
              {ordered.length > 1 || k !== '|' ? <tr className="bg-sunken/50"><th colSpan={4} scope="colgroup" className="text-left text-xs font-semibold uppercase tracking-wide">{g.label}</th></tr> : null}
              {g.rows.map((c) => (
                <tr key={c.id}>
                  <td>{c.coverage}{c.line_kind !== 'coverage' && <span className="ml-2 text-xs text-muted">{humanize(c.line_kind)}</span>}
                    {c.limit_text && (c.line_kind !== 'coverage' || c.limit_amount !== null) && <span className="block text-xs text-muted">{c.limit_text}</span>}</td>
                  <td className="text-right">{c.line_kind === 'coverage' ? lineLimit(c) : <span className="text-muted">—</span>}</td>
                  <td className="text-right">{c.deductible !== null && Number(c.deductible) !== 0 ? <Money value={c.deductible} /> : <span className="text-muted">—</span>}</td>
                  <td className="text-right">{c.premium !== null ? <Money value={c.premium} cents /> : <span className="text-muted">—</span>}</td>
                </tr>
              ))}
            </Fragment>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Choose the people a policy insures (stored on the policy as `insured`). */
function InsuredDialog({ p, onClose }: { p: Policy; onClose: () => void }) {
  const people = useResourceList('persons', { limit: 200 });
  const save = useSaveResource('insurance_policies');
  const [ids, setIds] = useState<string[]>(p.insured.map((i) => i.person_id).filter((x): x is string => !!x));
  const unlinked = p.insured.filter((i) => !i.person_id);
  return (
    <Dialog open onClose={onClose} title={`Insured people — ${p.name}`}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save.mutate({ id: p.id, version: p.edit_version, data: { insured: [...ids.map((person_id) => ({ person_id })), ...unlinked] } }, { onSuccess: onClose }); }}>
        <fieldset>
          <legend className="mb-2 text-sm font-medium">Who this policy insures</legend>
          <div className="grid grid-cols-1 gap-1 sm:grid-cols-2">
            {(people.data?.data ?? []).map((x) => (
              <label key={x.id} className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={ids.includes(x.id)} onChange={(e) => setIds(e.target.checked ? [...ids, x.id] : ids.filter((i) => i !== x.id))} />{x._title}
              </label>
            ))}
          </div>
        </fieldset>
        {unlinked.length > 0 && <p className="text-xs text-muted">Also listed without a family record: {unlinked.map((u) => u.name).join(', ')}.</p>}
        <FormError error={save.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save</button></div>
      </form>
    </Dialog>
  );
}

function Covered({ p }: { p: Policy }) {
  const { path } = useWorkspace();
  const [adding, setAdding] = useState(false);
  const [insured, setInsured] = useState(false);
  const { unlink } = useCoverageCommands();
  const life = LIFE_KINDS.includes(p.kind);
  const items = coveredItems(p);
  const people = protectedPeople(p);
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <Card title="People" subtitle={life ? 'Whose life is insured' : 'Named insureds, drivers and household members'} actions={<button className="btn-secondary btn-sm" onClick={() => setInsured(true)}>Edit</button>}>
        {people.length === 0 ? <p className="text-sm text-muted">No one recorded.</p> : (
          <ul className="divide-y divide-line">{people.map((x) => (
            <li key={x.id ?? x.name} className="py-2 text-sm">{x.id ? <Link className="link" to={path(`family/people/${x.id}`)}>{x.name}</Link> : x.name}</li>
          ))}</ul>
        )}
      </Card>
      {!life && (
        <Card title="Property & assets" subtitle="Homes, vehicles and valuables on this policy" actions={<button className="btn-secondary btn-sm" onClick={() => setAdding(true)}>Add item</button>}>
          {items.length === 0 ? <p className="text-sm text-muted">No property or asset linked.</p> : (
            <ul className="divide-y divide-line">{items.map((i) => (
              <li key={`${i.type}:${i.id}`} className="flex items-center justify-between gap-3 py-2 text-sm">
                <span><Link className="link" to={path(i.type === 'property' ? `real-estate/${i.id}` : `assets/${i.id}`)}>{i.name}</Link>
                  <span className="ml-2 text-xs text-muted">{i.type === 'property' ? 'Real estate' : 'Asset'} · {p.coverages.filter((c) => c.subject_id === i.id && !c.placeholder).length} coverage lines</span></span>
                <button className="btn-ghost btn-sm" disabled={unlink.isPending} aria-label={`Remove ${i.name} from ${p.name}`}
                  onClick={() => { if (window.confirm(`Remove ${i.name} from ${p.name}? Its coverage lines stay on the policy.`)) unlink.mutate({ policy: p.id, subject_type: i.type, subject_id: i.id }); }}>Remove</button>
              </li>
            ))}</ul>
          )}
          <FormError error={unlink.error} />
        </Card>
      )}
      {adding && <AddCoveredItemDialog policy={p} lines={p.coverages.filter((c) => !c.subject_id && c.line_kind === 'coverage')} onClose={() => setAdding(false)} />}
      {insured && <InsuredDialog p={p} onClose={() => setInsured(false)} />}
    </div>
  );
}

/** A summary card on the Overview that opens its tab for the detail. */
function Summary({ title, more, onMore, children }: { title: string; more: string; onMore: () => void; children: ReactNode }) {
  return (
    <Card title={title} actions={<button className="btn-ghost btn-sm" onClick={onMore}>{more} →</button>}>
      {children}
    </Card>
  );
}

function Overview({ p, open }: { p: Policy; open: (tab: string) => void }) {
  const { path } = useWorkspace();
  const life = LIFE_KINDS.includes(p.kind);
  const hist = p.premiums;
  const last = hist.at(-1), prev = hist.at(-2);
  const change = last && prev && Number(prev.amount) ? (Number(last.amount) / Number(prev.amount) - 1) * 100 : null;
  const lines = p.coverages.filter((c) => !c.placeholder);
  const best = new Map<string, PolicyLine>();
  for (const c of lines.filter((x) => x.line_kind === 'coverage' && x.limit_amount)) {
    const cur = best.get(c.coverage);
    if (!cur || Number(c.limit_amount) > Number(cur.limit_amount)) best.set(c.coverage, c);
  }
  const top = [...best.values()].sort((a, b) => Number(b.limit_amount) - Number(a.limit_amount)).slice(0, 5);
  const deductibles = lines.map((c) => Number(c.deductible ?? 0)).filter((d) => d > 0);
  const items = coveredItems(p);
  const people = protectedPeople(p);
  const yr = annualPremium(p);
  const names = (xs: string[]) => (xs.length > 4 ? `${xs.slice(0, 4).join(', ')} and ${xs.length - 4} more` : xs.join(', '));
  return (
    <div className="space-y-6">
      <Card>
        <KeyValue items={[
          ['Type', kindLabel(p.kind)], ['Carrier', p.carrier ?? '—'], ['Agent', p.agent ?? '—'], ['Policy number', p.policy_number_last4 ? `••${p.policy_number_last4}` : '—'],
          ['Term', p.term_start || p.term_end ? `${p.term_start ? date(p.term_start) : '…'} – ${p.term_end ? date(p.term_end) : 'open'}` : '—'],
          ...(p.extended_term_end ? [['Extendable to', date(p.extended_term_end)] as [string, ReactNode]] : []),
          ['Premium', p.premium ? <><Money value={p.premium} cents /> per {p.premium_frequency === 'annual' ? 'year' : humanize(p.premium_frequency)}</> : '—'],
          ...(p.deductible ? [['Deductible', <Money key="d" value={p.deductible} />] as [string, ReactNode]] : []),
          ...(life ? [['Death benefit', p.face_amount ? <Money key="f" value={p.face_amount} /> : '—'] as [string, ReactNode]] : []),
          ...(p.cash ? [['Cash value', <><Money value={p.cash.cash_value} />{p.cash.as_of ? ` as of ${date(p.cash.as_of)}` : ''} <span className="text-xs text-muted">({p.cash.method})</span></>] as [string, ReactNode]] : []),
          ...(p.loan_balance && Number(p.loan_balance) ? [['Policy loan', <Money key="l" value={p.loan_balance} />] as [string, ReactNode]] : []),
          ...(p.carrier_rating ? [['Carrier rating', p.carrier_rating] as [string, ReactNode]] : []),
          ...(p.employment_id ? [['Through', <Link key="e" className="link" to={path(`employment/${p.employment_id}?tab=benefits`)}>{p.employer ?? 'Employer'}</Link>] as [string, ReactNode]] : p.employer_sponsored ? [['Through', 'Employer']] as [string, ReactNode][] : []),
          ['Status', <StatusBadge key="s" status={p.status} />],
        ]} />
        {p.notes && <p className="mt-4 whitespace-pre-line text-sm text-ink-soft">{p.notes}</p>}
      </Card>
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
        {(
          <Summary title="Coverage" more="All coverages" onMore={() => open('coverages')}>
            {top.length === 0 ? <p className="text-sm text-muted">No limits recorded yet.</p> : (
              <ul className="divide-y divide-line text-sm">{top.map((c) => (
                <li key={c.id} className="flex items-baseline justify-between gap-3 py-1.5">
                  <span className="min-w-0 truncate">{c.coverage}{c.subject_name && <span className="ml-1 text-xs text-muted">· {c.subject_name}</span>}</span>
                  <Money value={c.limit_amount} className="num font-medium" />
                </li>
              ))}</ul>
            )}
            <p className="mt-3 text-xs text-muted">{lines.length} coverage line{lines.length === 1 ? '' : 's'}{items.length ? ` across ${items.length} item${items.length === 1 ? '' : 's'}` : ''}
              {deductibles.length ? ` · deductibles ${money(Math.min(...deductibles))}${Math.max(...deductibles) !== Math.min(...deductibles) ? `–${money(Math.max(...deductibles))}` : ''}` : ''}</p>
          </Summary>
        )}
        <Summary title={life ? 'Insured' : 'Who & what’s covered'} more="Details" onMore={() => open('covered')}>
          <dl className="space-y-2 text-sm">
            <div><dt className="text-xs text-muted">People</dt><dd>{people.length ? names(people.map((x) => x.name)) : <span className="text-muted">No one recorded</span>}</dd></div>
            {!life && <div><dt className="text-xs text-muted">Property &amp; assets</dt><dd>{items.length ? items.slice(0, 4).map((i, k) => (
              <span key={i.id}>{k > 0 && ', '}<Link className="link" to={path(i.type === 'property' ? `real-estate/${i.id}` : `assets/${i.id}`)}>{i.name}</Link></span>
            )) : <span className="text-muted">Nothing linked</span>}{items.length > 4 && ` and ${items.length - 4} more`}</dd></div>}
          </dl>
        </Summary>
        <Summary title="Premium" more="History" onMore={() => open('premiums')}>
          <p className="text-2xl font-semibold num">{yr != null ? money(yr, { cents: true }) : '—'}<span className="ml-1 text-sm font-normal text-muted">per year</span></p>
          {hist.length > 0 ? (
            <p className="mt-2 text-xs text-muted">{hist.slice(-4).map((h) => `${h.year} ${money(h.amount, { cents: true })}`).join(' · ')}
              {change !== null && <span className={change > 0 ? 'text-negative' : 'text-positive'}> ({change > 0 ? '+' : ''}{change.toFixed(1)}% vs prior year)</span>}</p>
          ) : <p className="mt-2 text-xs text-muted">No premium history recorded.</p>}
        </Summary>
        <Summary title="Documents & claims" more="Documents" onMore={() => open('documents')}>
          <div className="flex gap-4">
            {p.document && <DocThumb d={p.document} className="h-24 w-20 shrink-0" />}
            <div className="space-y-1 text-sm">
              <p>{p.document_count} document{p.document_count === 1 ? '' : 's'}{p.document ? <span className="block truncate text-xs text-muted">Latest: {p.document.title}</span> : <span className="block text-xs text-muted">Add the declarations page or policy.</span>}</p>
              <p>{p.open_claims ? <button className="link" onClick={() => open('claims')}>{p.open_claims} open claim{p.open_claims === 1 ? '' : 's'}</button> : <span className="text-muted">No open claims</span>}</p>
            </div>
          </div>
        </Summary>
      </div>
    </div>
  );
}

/** Permanent life: surrender/cash value history, entered by hand or read from a linked account (counted once in net worth). */
function CashValue({ p }: { p: Policy }) {
  const { path } = useWorkspace();
  const accounts = useResourceList('accounts', { limit: 200 });
  const save = useSaveResource('insurance_policies');
  const [acct, setAcct] = useState(p.account_id ?? '');
  const hist = p.cash_history ?? [];
  const linked = (accounts.data?.data ?? []).find((a) => a.id === p.account_id);
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <Card title="Current value" className="lg:col-span-1">
          {p.cash ? (
            <div className="space-y-1">
              <p className="num text-3xl font-semibold">{money(p.cash.value)}</p>
              <p className="text-sm text-ink-soft">Net surrender value{p.cash.cash_value !== p.cash.value && <> · cash value {money(p.cash.cash_value)}</>}</p>
              <p className="text-xs text-muted">{p.cash.as_of ? `As of ${date(p.cash.as_of)} · ` : ''}{p.cash.method}. The newest of your entries, the linked account and the policy's own figures is used.</p>
            </div>
          ) : <p className="text-sm text-muted">No cash value yet. Add a statement value below or link the account that reports it.</p>}
        </Card>
        <Card title="Linked account" subtitle="If an account (e.g. from Monarch) reports this policy's value" className="lg:col-span-2">
          <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate({ id: p.id, version: p.edit_version, data: { account_id: acct || null } }); }}>
            <label className="field min-w-64 flex-1"><span>Account</span>
              <Combobox label="Account" placeholder="Not linked — enter values by hand" clearLabel="Not linked — enter values by hand" value={acct} onChange={setAcct}
                loading={accounts.isLoading} options={(accounts.data?.data ?? []).map((a) => recordOption(a))} /></label>
            <button className="btn-primary" disabled={save.isPending || acct === (p.account_id ?? '')}>Save</button>
          </form>
          <FormError error={save.error} />
          <p className="mt-3 text-xs text-muted">{p.account_id
            ? <>Its balance history feeds this policy, and net worth counts it once, here under insurance cash value, not again as an account. {linked && <Link className="link" to={path(`accounts/${linked.id}`)}>Open {String(linked.name)}</Link>}</>
            : 'Linking an account keeps the value current from its syncs and removes it from the account totals in net worth so it isn’t counted twice.'}</p>
        </Card>
      </div>
      {hist.length > 1 && (
        <TrendChart title="Cash value over time" summary={money(hist[hist.length - 1]!.cash_value)}
          times={hist.map((h) => new Date(`${h.date}T12:00:00`).getTime())}
          lines={[{ label: 'Cash value', values: hist.map((h) => Number(h.cash_value)) }, ...(hist.some((h) => h.surrender_value != null) ? [{ label: 'Surrender value', values: hist.map((h) => (h.surrender_value == null ? null : Number(h.surrender_value))), dashed: true }] : [])]} />
      )}
      <Card title="Projection and surrender" subtitle="How the cash value could grow, and what surrendering would pay after tax, year by year">
        <CashValueProjection p={p} />
      </Card>
      <ResourceSection type="policy_values" filter={{ policy_id: p.id }} view="table" title="Statement values" noun="value"
        description="Cash value, surrender value (after surrender charges) and any policy loan from annual or quarterly statements." />
    </div>
  );
}

export default function PolicyDetail() {
  const { id = '' } = useParams();
  const { path } = useWorkspace();
  const q = useWsQuery<Policy>(['insurance-policy', id], `insurance/policies/${id}`);
  const record = useResource('insurance_policies', id);
  const meta = useMetaFor('insurance_policies');
  const [params] = useSearchParams();
  const [chosen, setTab] = useState(params.get('tab'));
  const actions = useActionItems({ subject_type: 'policy', subject_id: id });
  const [edit, setEdit] = useState(false);
  const docs = useLinkedDocs('policy', id);
  const byPolicy = { policy_id: id };
  const counts = useTabCounts({ coverages: { type: 'policy_coverages', filter: byPolicy }, premiums: { type: 'policy_premiums', filter: byPolicy }, claims: { type: 'insurance_claims', filter: byPolicy }, documents: docs.data?.length });
  return (
    <Query q={q}>
      {(p) => {
        const life = LIFE_KINDS.includes(p.kind);
        const cashKind = CASH_VALUE_KINDS.includes(p.kind);
        const yr = annualPremium(p);
        const h = headline(p);
        const protects = PROTECTION_KINDS.includes(p.kind);
        const tab = chosen ?? (protects ? 'protection' : 'overview');
        return (
          <div className="space-y-6">
            <PageHeader leading={<RecordMark type="insurance_policies" id={id} name={String(p.carrier || p.name)} />} eyebrow={`Insurance · ${kindLabel(p.kind)}`} title={p.name}
              description={<><Link className="link" to={path('insurance')}>All policies</Link>{p.carrier ? ` · ${p.carrier}` : ''}{p.policy_number_last4 ? ` · ••${p.policy_number_last4}` : ''}</>}
              actions={<button className="btn-secondary btn-sm" onClick={() => setEdit(true)} disabled={!record.data}>Edit</button>} />
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
              <Stat label="Premium per year" value={yr != null ? money(yr, { cents: true }) : '—'} hint={p.premium_frequency !== 'annual' && p.premium ? `${money(p.premium, { cents: true })} ${humanize(p.premium_frequency)}` : undefined} />
              <Stat label={h?.label ?? (life ? 'Death benefit' : 'Limit')} value={h ? money(h.value, { compact: true }) : '—'} />
              <Stat label={life ? 'Level to' : 'Renews'} value={p.term_end ? date(p.term_end) : p.employment_id || p.employer_sponsored ? 'With the job' : '—'}
                hint={p.term_end && p.status === 'active' ? <DueChip date={p.term_end} status={renewal(p)} /> : p.status !== 'active' ? <StatusBadge status={p.status} /> : undefined} />
              {cashKind && <Stat label="Net surrender value" value={p.cash ? money(p.cash.value) : '—'} hint={p.cash ? `${p.cash.as_of ? `As of ${date(p.cash.as_of)} · ` : ''}${p.cash.method}` : 'Not recorded yet'} />}
              <Stat label="Documents" value={p.document_count} hint={p.open_claims ? `${p.open_claims} open claim${p.open_claims === 1 ? '' : 's'}` : undefined} />
            </div>
            {(actions.data ?? []).length > 0 && <Card title="Action items"><ActionList items={actions.data ?? []} /></Card>}
            {p.status !== 'active' && p.status !== 'quoted' && <Notice tone="warning">This policy is {humanize(p.status).toLowerCase()}; it no longer counts toward coverage.</Notice>}
            <Tabs value={tab} onChange={setTab} tabs={[...(protects ? [{ id: 'protection', label: 'Protection' }] : []), { id: 'overview', label: 'Overview' }, ...(cashKind ? [{ id: 'cash', label: 'Cash value' }] : []), { id: 'coverages', label: 'Coverages', count: counts.coverages },
              { id: 'covered', label: life ? 'Insured' : 'Who & what’s covered', count: protectedPeople(p).length + (life ? 0 : coveredItems(p).length) }, { id: 'documents', label: 'Documents', count: counts.documents },
              { id: 'premiums', label: 'Premiums', count: counts.premiums }, { id: 'claims', label: 'Claims', count: counts.claims }]} />
            {tab === 'protection' && protects && <PolicyProtection policyId={p.id} kind={p.kind} />}
            {tab === 'overview' && <Overview p={p} open={setTab} />}
            {tab === 'cash' && cashKind && <CashValue p={p} />}
            {tab === 'coverages' && (
              <div className="space-y-6">
                <Card title="Coverage schedule" subtitle="Every line with its limit, deductible and premium, grouped by the item or person it covers" pad={false}><CoverageSchedule p={p} /></Card>
                <ResourceSection type="policy_coverages" filter={{ policy_id: p.id }} view="table" title="Edit coverage lines" noun="coverage line"
                  columns={['coverage', 'line_kind', 'subject_type', 'subject_id', 'limit_amount', 'deductible', 'premium', 'valuation_basis']}
                  description="One row per coverage with its own limit, sublimit, deductible and valuation basis. Tie a line to the item it covers." />
              </div>
            )}
            {tab === 'covered' && <Covered p={p} />}
            {tab === 'documents' && <DocumentsSection subjectType="policy" subjectId={p.id} scopeId={p.scope_id} docType="declarations"
              description="Declarations pages, the full policy, endorsements, ID cards and renewal notices." />}
            {tab === 'premiums' && <ResourceSection type="policy_premiums" filter={{ policy_id: p.id }} view="table" noun="premium year" />}
            {tab === 'claims' && <ResourceSection type="insurance_claims" filter={{ policy_id: p.id }} view="table" noun="claim" />}
            <Dialog open={edit} onClose={() => setEdit(false)} title="Edit policy" wide>
              {meta && record.data && <ResourceForm key={record.data.edit_version} meta={meta} record={record.data} hidden={['insured']} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
            </Dialog>
          </div>
        );
      }}
    </Query>
  );
}

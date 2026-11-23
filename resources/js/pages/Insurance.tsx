import { Fragment, useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useCommand, useResourceList, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, KeyValue, Money, Notice, PageHeader, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { ResourceSection } from '../components/resource';
import { AddCoveredItemDialog, useCoverageCommands } from '../components/insurance';
import { date, humanize, money } from '../lib/format';

interface Coverage { id: string; coverage: string; line_kind: string; limit_amount: string | null; limit_text: string | null; deductible: string | null; premium: string | null;
  valuation_basis: string | null; subject_type: string | null; subject_id: string | null; subject_name: string | null; placeholder: boolean }
interface Policy {
  id: string; name: string; kind: string; carrier: string | null; policy_number_last4: string | null; status: string; term_start: string | null; term_end: string | null;
  extended_term_end: string | null; premium: string | null; premium_frequency: string; face_amount: string | null; cash_value: string | null; employer_sponsored: boolean; notes: string | null;
  employment_id: string | null; employer: string | null; employment_end_on: string | null;
  insured: { person_id: string | null; name: string | null }[]; coverages: Coverage[]; premiums: { year: number; amount: string }[];
}
const LIFE = ['term_life', 'whole_life', 'universal_life', 'variable_life', 'permanent_life', 'group_life'];
const KIND_LABEL: Record<string, string> = { homeowners: 'Homeowners', flood: 'Flood', auto: 'Auto', boat: 'Boat', umbrella: 'Umbrella', cyber: 'Cyber', term_life: 'Term life',
  permanent_life: 'Permanent life', group_life: 'Group life (employer)', whole_life: 'Whole life', universal_life: 'Universal life', variable_life: 'Variable life' };

function limitCell(c: Coverage) {
  if (c.limit_amount !== null) return <Money value={c.limit_amount} />;
  if (c.limit_text) return <span className="text-muted">{c.limit_text}</span>;
  if (c.valuation_basis) return <span className="text-muted">{c.valuation_basis === 'ACV' ? 'Actual cash value' : c.valuation_basis === 'RC' ? 'Replacement cost' : humanize(c.valuation_basis)}</span>;
  return <span className="text-muted">—</span>;
}

function PolicyCard({ p }: { p: Policy }) {
  const { path } = useWorkspace();
  const [adding, setAdding] = useState(false);
  const { unlink } = useCoverageCommands();
  const items = [...new Map(p.coverages.filter((c) => (c.subject_type === 'property' || c.subject_type === 'asset') && c.subject_id)
    .map((c) => [`${c.subject_type}:${c.subject_id}`, { type: c.subject_type as 'property' | 'asset', id: c.subject_id as string, name: c.subject_name ?? 'Item' }])).values()];
  const groups = new Map<string, { label: ReactNode; rows: Coverage[] }>();
  for (const c of p.coverages.filter((x) => !x.placeholder)) {
    const k = c.line_kind !== 'coverage' && !c.subject_id ? 'policy' : `${c.subject_type ?? ''}|${c.subject_id ?? ''}`;
    if (!groups.has(k)) {
      const label = k === 'policy' ? 'Policy fees, taxes & credits' : !c.subject_id ? 'Whole policy'
        : <Link className="link" to={path(c.subject_type === 'property' ? `real-estate/${c.subject_id}` : c.subject_type === 'asset' ? `assets/${c.subject_id}` : 'family')}>{c.subject_name}</Link>;
      groups.set(k, { label, rows: [] });
    }
    groups.get(k)!.rows.push(c);
  }
  const ordered = [...groups.entries()].sort(([a], [b]) => (a === 'policy' ? 1 : b === 'policy' ? -1 : 0));
  const hist = p.premiums;
  const last = hist.at(-1);
  const prev = hist.at(-2);
  const change = last && prev && Number(prev.amount) ? (Number(last.amount) / Number(prev.amount) - 1) * 100 : null;
  return (
    <Card title={p.name}
      subtitle={<>{KIND_LABEL[p.kind] ?? humanize(p.kind)}{p.carrier ? ` · ${p.carrier}` : ''}{p.policy_number_last4 ? ` · ••${p.policy_number_last4}` : ''}
        {p.term_end ? ` · ${LIFE.includes(p.kind) ? 'level to' : 'renews'} ${date(p.term_end)}` : ''}{p.extended_term_end ? ` (extendable to ${date(p.extended_term_end)})` : ''}
        {p.employment_id ? <> · through <Link className="link" to={path(`employment/${p.employment_id}?tab=benefits`)}>{p.employer ?? 'employer'}</Link>{p.employment_end_on ? ` (job ended ${date(p.employment_end_on)})` : ', ends with the job'}</>
          : p.employer_sponsored ? ' · through employer' : ''}</>}
      actions={<div className="text-right"><Money value={p.premium} cents className="font-semibold" /><span className="block text-xs text-muted">per {p.premium_frequency === 'annual' ? 'year' : humanize(p.premium_frequency)}</span></div>}>
      {!LIFE.includes(p.kind) && (
        <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
          <span className="font-medium">Covers:</span>
          {items.length === 0 && <span className="text-muted">No property or asset linked</span>}
          {items.map((i) => (
            <span key={`${i.type}:${i.id}`} className="inline-flex items-center gap-1 rounded-full border border-line px-2.5 py-0.5">
              <Link className="link" to={path(i.type === 'property' ? `real-estate/${i.id}` : `assets/${i.id}`)}>{i.name}</Link>
              <button className="text-muted hover:text-ink" aria-label={`Remove ${i.name} from ${p.name}`} disabled={unlink.isPending}
                onClick={() => { if (window.confirm(`Remove ${i.name} from ${p.name}? Its coverage lines stay on the policy.`)) unlink.mutate({ policy: p.id, subject_type: i.type, subject_id: i.id }); }}>×</button>
            </span>
          ))}
          <button className="btn-ghost btn-sm" onClick={() => setAdding(true)}>+ Add item</button>
          <FormError error={unlink.error} />
        </div>
      )}
      {adding && <AddCoveredItemDialog policy={p} lines={p.coverages.filter((c) => !c.subject_id && c.line_kind === 'coverage')} onClose={() => setAdding(false)} />}
      {(p.insured.length > 0 || p.face_amount) && (
        <div className="mb-3 flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
          {p.insured.length > 0 && <span>Insured: {p.insured.map((i) => i.name ?? 'Unlinked person').join(', ')}</span>}
          {p.face_amount && <span>{LIFE.includes(p.kind) ? 'Death benefit' : 'Limit'}: <Money value={p.face_amount} /></span>}
          {p.cash_value && <span>Cash value: <Money value={p.cash_value} /></span>}
        </div>
      )}
      {p.coverages.length > 0 && (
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
                      <td>{c.coverage}{c.line_kind !== 'coverage' && <span className="ml-2 text-xs text-muted">{humanize(c.line_kind)}</span>}</td>
                      <td className="text-right">{c.line_kind === 'coverage' ? limitCell(c) : <span className="text-muted">—</span>}</td>
                      <td className="text-right">{c.deductible !== null && Number(c.deductible) !== 0 ? <Money value={c.deductible} /> : <span className="text-muted">—</span>}</td>
                      <td className="text-right">{c.premium !== null ? <Money value={c.premium} cents /> : <span className="text-muted">—</span>}</td>
                    </tr>
                  ))}
                </Fragment>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {hist.length > 0 && (
        <p className="mt-3 text-xs text-muted">Premium history: {hist.map((h) => `${h.year} ${money(h.amount, { cents: true })}`).join(' · ')}
          {change !== null && <span className={change > 0 ? 'text-negative' : 'text-positive'}> ({change > 0 ? '+' : ''}{change.toFixed(1)}% vs prior year)</span>}</p>
      )}
      {p.notes && <p className="mt-1 text-xs text-muted">{p.notes}</p>}
    </Card>
  );
}

function PolicySchedule() {
  const q = useWsQuery<Policy[]>(['insurance-schedule'], 'insurance/schedule');
  return (
    <Query q={q}>
      {(all) => {
        const life = all.filter((p) => LIFE.includes(p.kind));
        const pc = all.filter((p) => !LIFE.includes(p.kind));
        const lifeTotal = life.reduce((s, p) => s + Number(p.face_amount ?? 0), 0);
        return (
          <div className="space-y-6">
            {pc.length > 0 && <section aria-labelledby="pc-h" className="space-y-4"><h2 id="pc-h" className="text-xl">Property &amp; casualty</h2>{pc.map((p) => <PolicyCard key={p.id} p={p} />)}</section>}
            {life.length > 0 && (
              <section aria-labelledby="life-h" className="space-y-4">
                <h2 id="life-h" className="text-xl">Life</h2>
                <Card pad={false}>
                  <div className="table-wrap">
                    <table className="data-table">
                      <caption className="sr-only">Life insurance policies</caption>
                      <thead><tr><th>Policy</th><th>Insured</th><th>Type</th><th className="text-right">Death benefit</th><th>Level to</th><th className="text-right">Premium / yr</th><th className="text-right">Per $1,000</th></tr></thead>
                      <tbody>
                        {life.map((p) => (
                          <tr key={p.id}>
                            <td>{p.name}<span className="block text-xs text-muted">{p.carrier}{p.policy_number_last4 ? ` · ••${p.policy_number_last4}` : ''}</span></td>
                            <td>{p.insured.map((i) => i.name ?? 'Unlinked').join(', ') || '—'}</td>
                            <td>{KIND_LABEL[p.kind] ?? humanize(p.kind)}</td>
                            <td className="text-right"><Money value={p.face_amount} /></td>
                            <td>{p.term_end ? date(p.term_end) : p.kind === 'group_life' ? 'While employed' : '—'}{p.extended_term_end && <span className="block text-xs text-muted">extendable to {date(p.extended_term_end)}</span>}</td>
                            <td className="text-right"><Money value={p.premium} cents /></td>
                            <td className="num text-right">{Number(p.face_amount) ? money((Number(p.premium ?? 0) / Number(p.face_amount)) * 1000, { cents: true }) : '—'}</td>
                          </tr>
                        ))}
                        <tr><th scope="row" colSpan={3}>Total death benefit</th><td className="text-right font-semibold"><Money value={lifeTotal} /></td><td />
                          <td className="text-right font-semibold"><Money value={life.reduce((s, p) => s + Number(p.premium ?? 0), 0)} cents /></td><td /></tr>
                      </tbody>
                    </table>
                  </div>
                </Card>
              </section>
            )}
            {all.length === 0 && <Notice>No policies yet. Add them below.</Notice>}
          </div>
        );
      }}
    </Query>
  );
}

interface Analysis { policies: number; annual_premiums: string; life_death_benefit: string; net_surrender_value: string; flags: { severity: string; code: string; message: string }[]; note: string }
interface Loss { loss: string; deductible: string; applicable_limit: string | null; primary_recovery: string; excess_recovery: string; uninsured: string; valuation_basis: string | null; exclusions_to_review: string[]; unknown_terms: string[]; note: string }
interface QuoteCompare { baseline: Record<string, unknown>; quotes: { quote_id: string; carrier: string; premium: string; carrier_rating: string | null; differences: { field: string; kind: string; message: string }[] }[]; note: string }

export default function Insurance() {
  const a = useWsQuery<Analysis>(['insurance-analysis'], 'insurance/analysis');
  const [tab, setTab] = useState('policies');
  const coverages = useResourceList('policy_coverages', { limit: 200 }, tab === 'loss');
  const cases = useResourceList('insurance_shopping_cases', { limit: 50 }, tab === 'shopping');
  const [cov, setCov] = useState('');
  const [amount, setAmount] = useState('');
  const [caseId, setCaseId] = useState('');
  const loss = useCommand<{ coverage_id: string; loss_amount: string }, Loss>('insurance/loss-summary');
  const cmp = useWsQuery<QuoteCompare>(['quote-compare', caseId], `insurance/cases/${caseId}/compare`, { enabled: !!caseId });
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Planning" title="Insurance" description="Policies, coverages and limits by insured item; gaps, overlaps and umbrella requirements; loss scenarios and quote comparison. Coverage is never bound from here." />
      <Query q={a}>
        {(d) => (
          <>
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
              <Stat label="Policies" value={d.policies} />
              <Stat label="Annual premiums" value={money(d.annual_premiums)} />
              <Stat label="Life death benefit" value={money(d.life_death_benefit, { compact: true })} />
              <Stat label="Net surrender value" value={money(d.net_surrender_value, { compact: true })} />
            </div>
            {d.flags.length > 0 && (
              <Card title="Review">
                <ul className="space-y-2 text-sm">{d.flags.map((f, i) => <li key={i} className="flex items-start gap-3"><StatusBadge status={f.severity === 'high' ? 'failed' : f.severity === 'normal' ? 'needs_review' : 'draft'} label={humanize(f.code)} />{f.message}</li>)}</ul>
                <p className="mt-3 text-xs text-muted">{d.note}</p>
              </Card>
            )}
          </>
        )}
      </Query>
      <Tabs value={tab} onChange={setTab} tabs={[{ id: 'policies', label: 'Policies' }, { id: 'coverages', label: 'Coverages' }, { id: 'claims', label: 'Claims' }, { id: 'loss', label: 'Loss scenario' }, { id: 'shopping', label: 'Shopping' }]} />
      {tab === 'policies' && <div className="space-y-6"><PolicySchedule /><ResourceSection type="insurance_policies" title="Edit policies" /><ResourceSection type="policy_premiums" /></div>}
      {tab === 'coverages' && <ResourceSection type="policy_coverages" description="One row per coverage with its own limit, sublimit, deductible and valuation basis." />}
      {tab === 'claims' && <ResourceSection type="insurance_claims" />}
      {tab === 'loss' && (
        <Card title="What would a loss cost us?">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <label className="field sm:col-span-2"><span>Coverage</span><select value={cov} onChange={(e) => setCov(e.target.value)}><option value="">— Select —</option>{(coverages.data?.data ?? []).map((c) => <option key={c.id} value={c.id}>{c._title}</option>)}</select></label>
            <label className="field"><span>Loss amount</span><input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} /></label>
          </div>
          <div className="mt-4"><button className="btn-primary" disabled={!cov || !amount} onClick={() => loss.mutate({ coverage_id: cov, loss_amount: amount })}>Estimate</button></div>
          <FormError error={loss.error} />
          {loss.data && (
            <div className="mt-5 space-y-3">
              <KeyValue items={[['Loss', <Money key="l" value={loss.data.loss} />], ['Deductible', <Money key="d" value={loss.data.deductible} />], ['Applicable limit', loss.data.applicable_limit ? <Money value={loss.data.applicable_limit} /> : 'Unknown'],
                ['Primary recovery', <Money key="p" value={loss.data.primary_recovery} />], ['Umbrella / excess', <Money key="e" value={loss.data.excess_recovery} />], ['Out of pocket', <Money key="u" value={loss.data.uninsured} />],
                ['Valuation basis', loss.data.valuation_basis ?? 'Unknown']]} />
              {(loss.data.unknown_terms.length > 0 || loss.data.exclusions_to_review.length > 0) && <Notice tone="warning">Unknown: {loss.data.unknown_terms.join(', ') || 'none'}. Exclusions to review: {loss.data.exclusions_to_review.join(', ') || 'none'}.</Notice>}
              <p className="text-xs text-muted">{loss.data.note}</p>
            </div>
          )}
        </Card>
      )}
      {tab === 'shopping' && (
        <div className="space-y-6">
          <ResourceSection type="insurance_shopping_cases" />
          <ResourceSection type="insurance_quotes" description="Enter limits and deductibles as JSON maps (e.g. {&quot;dwelling&quot;: 1200000}) so quotes normalize against the baseline." />
          <Card title="Compare quotes">
            <label className="field max-w-md"><span>Case</span><select value={caseId} onChange={(e) => setCaseId(e.target.value)}><option value="">— Select —</option>{(cases.data?.data ?? []).map((c) => <option key={c.id} value={c.id}>{c._title}</option>)}</select></label>
            {caseId && (
              <Query q={cmp}>
                {(c) => (
                  <div className="table-wrap mt-4">
                    <table className="data-table"><thead><tr><th>Carrier</th><th className="text-right">Premium</th><th>Rating</th><th>Differences vs. baseline</th></tr></thead>
                      <tbody>{c.quotes.map((x) => <tr key={x.quote_id}><td>{x.carrier}</td><td className="text-right"><Money value={x.premium} /></td><td>{x.carrier_rating ?? '—'}</td>
                        <td className="text-xs">{x.differences.length ? x.differences.map((d) => d.message).join(' ') : <span className="text-positive">Matches or exceeds baseline</span>}</td></tr>)}</tbody></table>
                    <p className="mt-2 text-xs text-muted">{c.note}</p>
                  </div>
                )}
              </Query>
            )}
          </Card>
        </div>
      )}
    </div>
  );
}

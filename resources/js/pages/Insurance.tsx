import { Fragment, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { useCommand, useResourceCount, useResourceList, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Empty, FormError, KeyValue, Money, Notice, PageHeader, Query, StatPanel, StatusBadge, TabIntro, Tabs } from '../components/ui';
import { CardGrid, CardLink, ResourceForm, ResourceSection, SectionHeader, ViewToggle, useMetaFor, useView } from '../components/resource';
import { DocThumb } from '../components/documents';
import { DueChip } from '../components/people';
import { ActionList, useActionItems } from '../components/actionItems';
import { CATEGORIES, LIFE_KINDS, annualPremium, categoryOf, coveredEntities, coveredItems, headline, kindLabel, protectedPeople, renewal, type Policy } from '../components/insurance';
import { Legend, MatrixTable, Recommendations, type CoverageMatrixData } from '../components/coverageMatrix';
import { date, humanize, money } from '../lib/format';
import { Combobox, recordOption } from '../components/refPicker';
import { MarkFor } from '../components/media';

const ENDED = ['lapsed', 'cancelled', 'expired'];

function RenewalChip({ p }: { p: Policy }) {
  if (p.status !== 'active') return <StatusBadge status={p.status} />;
  if (!p.term_end) return <span className="badge bg-sunken text-muted">{p.employment_id || p.employer_sponsored ? 'With the job' : 'No end date'}</span>;
  return <DueChip date={p.term_end} status={renewal(p)} />;
}

function PolicyCardBody({ p }: { p: Policy }) {
  const yr = annualPremium(p);
  const h = headline(p);
  const life = LIFE_KINDS.includes(p.kind);
  const who = life ? protectedPeople(p).map((x) => x.name) : [...coveredItems(p), ...coveredEntities(p)].map((x) => x.name);
  return (
    <>
      <div className="flex items-start justify-between gap-3">
        <MarkFor type="insurance_policies" id={p.id} name={p.carrier || p.name} size={40} />
        <div className="min-w-0 flex-1">
          <p className="eyebrow truncate">{kindLabel(p.kind)}</p>
          <p className="mt-1 truncate font-medium" title={p.name}>{p.name}</p>
          <p className="truncate text-xs text-muted">{[p.carrier, p.policy_number_last4 ? `••${p.policy_number_last4}` : null].filter(Boolean).join(' · ') || 'No carrier recorded'}</p>
        </div>
        <RenewalChip p={p} />
      </div>
      {p.document && <DocThumb d={p.document} className="mt-3 h-28" />}
      <dl className="mt-3 grid grid-cols-2 gap-3 text-sm">
        <div><dt className="text-xs text-muted">Premium / yr</dt><dd className="num font-medium">{yr != null ? money(yr, { cents: yr < 1000 }) : '—'}</dd></div>
        <div className="min-w-0"><dt className="truncate text-xs text-muted">{h?.label ?? (life ? 'Death benefit' : 'Limit')}</dt><dd className="num font-medium">{h ? money(h.value, { compact: true }) : '—'}</dd></div>
      </dl>
      <p className="mt-3 truncate text-xs text-ink-soft" title={who.join(', ')}>{life ? 'Insures' : 'Covers'}: {who.length ? who.join(', ') : <span className="text-muted">{life ? 'no one recorded' : 'nothing linked'}</span>}</p>
      <div className="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
        <span>{p.document_count} document{p.document_count === 1 ? '' : 's'}{p.open_claims ? ` · ${p.open_claims} open claim${p.open_claims === 1 ? '' : 's'}` : ''}</span>
        {p.employment_id && <CardLink to={`employment/${p.employment_id}?tab=benefits`}>{p.employer ?? 'Employer'}</CardLink>}
      </div>
    </>
  );
}

function PolicyTable({ rows }: { rows: Policy[] }) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  return (
    <div className="table-wrap">
      <table className="data-table">
        <caption className="sr-only">Insurance policies</caption>
        <thead><tr><th>Policy</th><th>Covers / insures</th><th className="text-right">Limit</th><th className="text-right">Premium / yr</th><th>Renews</th><th className="text-right">Docs</th></tr></thead>
        <tbody>
          {CATEGORIES.map((c) => {
            const rs = rows.filter((p) => categoryOf(p.kind) === c.id);
            return rs.length === 0 ? null : (
              <Fragment key={c.id}>
                <tr className="bg-sunken/50"><th colSpan={6} scope="colgroup" className="text-left text-xs font-semibold uppercase tracking-wide">{c.label}</th></tr>
                {rs.map((p) => {
                  const h = headline(p);
                  const yr = annualPremium(p);
                  const who = LIFE_KINDS.includes(p.kind) ? protectedPeople(p).map((x) => x.name) : [...coveredItems(p), ...coveredEntities(p)].map((x) => x.name);
                  return (
                    <tr key={p.id} className="cursor-pointer hover:bg-sunken/40" onClick={() => nav(path(`insurance/${p.id}`))}>
                      <td><span className="flex items-center gap-2"><MarkFor type="insurance_policies" id={p.id} name={p.carrier || p.name} size={28} /><span className="min-w-0"><Link className="link font-medium" to={path(`insurance/${p.id}`)} onClick={(e) => e.stopPropagation()}>{p.name}</Link>
                        <span className="block text-xs text-muted">{kindLabel(p.kind)}{p.carrier ? ` · ${p.carrier}` : ''}{p.policy_number_last4 ? ` · ••${p.policy_number_last4}` : ''}</span></span></span></td>
                      <td className="max-w-64 truncate text-sm" title={who.join(', ')}>{who.join(', ') || <span className="text-muted">—</span>}</td>
                      <td className="text-right">{h ? <><Money value={h.value} /><span className="block text-xs text-muted">{h.label}</span></> : '—'}</td>
                      <td className="text-right">{yr != null ? <Money value={yr} cents /> : '—'}</td>
                      <td>{p.term_end ? date(p.term_end) : ''} <RenewalChip p={p} /></td>
                      <td className="num text-right">{p.document_count}</td>
                    </tr>
                  );
                })}
              </Fragment>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

/** The policy list: category filter, Cards | Table, ended policies hidden by default; each policy opens its own page. */
function Policies() {
  const q = useWsQuery<Policy[]>(['insurance-schedule'], 'insurance/schedule');
  const { path } = useWorkspace();
  const nav = useNavigate();
  const meta = useMetaFor('insurance_policies');
  const [view, setView] = useView('insurance_policies', 'cards');
  const [cat, setCat] = useState('all');
  const [ended, setEnded] = useState(false);
  const [adding, setAdding] = useState<string | null>(null);
  return (
    <section className="card">
      <SectionHeader title="Policies" description="Grouped by what they protect. Open a policy for its coverages, who and what it covers, documents, premiums and claims.">
        <label className="flex items-center gap-1.5 text-xs text-ink-soft"><input type="checkbox" checked={ended} onChange={(e) => setEnded(e.target.checked)} />Show ended</label>
        <ViewToggle label="Policies view" view={view} onChange={setView} />
        <button className="btn-primary btn-sm" onClick={() => setAdding(cat === 'all' ? '' : CATEGORIES.find((c) => c.id === cat)!.kinds[0]!)}>Add</button>
      </SectionHeader>
      <div className="card-pad">
        <Query q={q}>
          {(all) => {
            const live = all.filter((p) => ended || !ENDED.includes(p.status));
            const counts = Object.fromEntries(CATEGORIES.map((c) => [c.id, live.filter((p) => categoryOf(p.kind) === c.id).length]));
            const shown = live.filter((p) => cat === 'all' || categoryOf(p.kind) === cat);
            const hiddenEnded = all.length - live.length;
            return (
              <div className="space-y-5">
                <div className="flex flex-wrap gap-2" role="group" aria-label="Category">
                  {[{ id: 'all', label: 'All', n: live.length }, ...CATEGORIES.filter((c) => counts[c.id] || cat === c.id).map((c) => ({ id: c.id, label: c.label, n: counts[c.id] ?? 0 }))].map((c) => (
                    <button key={c.id} type="button" aria-pressed={cat === c.id} onClick={() => setCat(c.id)}
                      className={`rounded-full border px-3 py-1 text-xs ${cat === c.id ? 'border-pine bg-pine text-white' : 'border-line text-ink-soft hover:border-pine/50'}`}>
                      {c.label} <span className={cat === c.id ? 'text-white/80' : 'text-muted'}>{c.n}</span>
                    </button>
                  ))}
                </div>
                {shown.length === 0 ? <Empty title="No policies here" action={<button className="btn-primary" onClick={() => setAdding('')}>Add policy</button>}>
                  {hiddenEnded ? `${hiddenEnded} ended polic${hiddenEnded === 1 ? 'y is' : 'ies are'} hidden.` : 'Add a policy to start tracking coverage and renewals.'}</Empty>
                  : view === 'table' ? <PolicyTable rows={shown} /> : (
                    CATEGORIES.filter((c) => shown.some((p) => categoryOf(p.kind) === c.id)).map((c, i, groups) => (
                      <div key={c.id}>
                        {cat === 'all' && <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-soft">{c.label}</h3>}
                        <CardGrid items={shown.filter((p) => categoryOf(p.kind) === c.id)} card={(p) => <PolicyCardBody p={p} />} openLabel={(p) => `Open ${p.name}`}
                          onOpen={(p) => nav(path(`insurance/${p.id}`))} onAdd={cat !== 'all' || i === groups.length - 1 ? () => setAdding(cat === 'all' ? '' : c.kinds[0]!) : undefined}
                          addLabel={cat === 'all' ? 'Add policy' : `Add ${c.label.toLowerCase()} policy`} />
                      </div>
                    ))
                  )}
                {!ended && hiddenEnded > 0 && shown.length > 0 && <p className="text-xs text-muted">{hiddenEnded} ended polic{hiddenEnded === 1 ? 'y' : 'ies'} hidden.</p>}
              </div>
            );
          }}
        </Query>
      </div>
      <Dialog open={adding !== null} onClose={() => setAdding(null)} title="Add policy" wide>
        {meta && adding !== null && <ResourceForm meta={meta} defaults={adding ? { kind: adding, status: 'active' } : { status: 'active' }} hidden={['insured']}
          onSaved={(r) => { setAdding(null); nav(path(`insurance/${r.id}`)); }} onCancel={() => setAdding(null)} />}
      </Dialog>
    </section>
  );
}

interface Analysis { policies: number; annual_premiums: string; life_death_benefit: string; net_surrender_value: string; flags: { severity: string; code: string; message: string; policy_id?: string }[]; note: string }

/** Every home, vehicle, person and the household against the coverages each needs. */
function Coverage() {
  const q = useWsQuery<CoverageMatrixData>(['insurance-matrix'], 'insurance/matrix');
  return (
    <Query q={q}>
      {(m) => (
        <div className="space-y-6">
          <TabIntro title="Coverage matrix" description="What each home, vehicle and person is insured for, read from the policies on file, and where the gaps are."
            facts={[{ label: 'Covered', value: m.summary.covered, tone: 'positive' }, { label: 'Partial', value: m.summary.partial }, { label: 'Gaps', value: m.summary.gap, tone: m.summary.gap ? 'negative' : 'neutral' },
              { label: 'To confirm', value: m.summary.review }]} />
          <div className="flex flex-wrap items-center justify-between gap-2"><Legend /><p className="text-xs text-muted">Hover a cell for the policy, limit and deductible.</p></div>
          {m.sections.map((s) => <MatrixTable key={s.id} s={s} />)}
          <p className="text-xs text-muted">{m.note}</p>
        </div>
      )}
    </Query>
  );
}

/** The gaps the matrix found, with what to do about them, and policy-level checks. */
function RecommendationsTab({ analysis }: { analysis: Analysis | undefined }) {
  const { path } = useWorkspace();
  const q = useWsQuery<CoverageMatrixData>(['insurance-matrix'], 'insurance/matrix');
  // Renewals and lapses are action items; the rest are policy-level checks.
  const flags = (analysis?.flags ?? []).filter((f) => f.code !== 'renewal' && f.code !== 'lapsed');
  return (
    <Query q={q}>
      {(m) => {
        const by = (p: string) => m.recommendations.filter((r) => r.priority === p).length;
        return (
          <div className="space-y-6">
            <TabIntro title="Gaps & recommendations" description="Highest priority first. Rules of thumb to discuss with your agent, not advice. High and medium items also appear in Action items."
              facts={[{ label: 'High', value: by('high'), tone: by('high') ? 'negative' : 'neutral' }, { label: 'Medium', value: by('medium') }, { label: 'Low', value: by('low') }, { label: 'Excluded', value: m.excluded.length }]} />
            <Card><Recommendations items={m.recommendations} excluded={m.excluded} /></Card>
            {flags.length > 0 && (
              <Card title="Policy checks" subtitle="Duplicates, dependencies and other issues found on individual policies.">
                <ul className="space-y-2 text-sm">{flags.map((f, i) => <li key={i} className="flex items-start gap-3"><StatusBadge status={f.severity === 'high' ? 'failed' : f.severity === 'normal' ? 'needs_review' : 'draft'} label={humanize(f.code)} />
                  <span>{f.message}{f.policy_id && <> <Link className="link" to={path(`insurance/${f.policy_id}`)}>Open policy</Link></>}</span></li>)}</ul>
              </Card>
            )}
          </div>
        );
      }}
    </Query>
  );
}
interface Loss { loss: string; deductible: string; applicable_limit: string | null; primary_recovery: string; excess_recovery: string; uninsured: string; valuation_basis: string | null; exclusions_to_review: string[]; unknown_terms: string[]; note: string }
interface QuoteCompare { baseline: Record<string, unknown>; quotes: { quote_id: string; carrier: string; premium: string; carrier_rating: string | null; differences: { field: string; kind: string; message: string }[] }[]; note: string }

export default function Insurance() {
  const { path } = useWorkspace();
  const navigate = useNavigate();
  const a = useWsQuery<Analysis>(['insurance-analysis'], 'insurance/analysis');
  const mx = useWsQuery<CoverageMatrixData>(['insurance-matrix'], 'insurance/matrix');
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') ?? 'coverage';
  const setTab = (t: string) => setParams((p) => { p.set('tab', t); return p; }, { replace: true });
  const coverages = useResourceList('policy_coverages', { limit: 200 }, tab === 'loss');
  const cases = useResourceList('insurance_shopping_cases', { limit: 50 }, tab === 'shopping');
  const schedule = useWsQuery<Policy[]>(['insurance-schedule'], 'insurance/schedule');
  const claims = useResourceCount('insurance_claims');
  const [cov, setCov] = useState('');
  const [amount, setAmount] = useState('');
  const [caseId, setCaseId] = useState('');
  const loss = useCommand<{ coverage_id: string; loss_amount: string }, Loss>('insurance/loss-summary');
  const cmp = useWsQuery<QuoteCompare>(['quote-compare', caseId], `insurance/cases/${caseId}/compare`, { enabled: !!caseId });
  const actions = useActionItems({ subject_type: 'policy' });
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Planning" title="Insurance" description="A coverage matrix across home, vehicles, liability, family and cyber with gaps and recommendations; policies with their coverages, documents and renewals; loss scenarios and quote comparison. Coverage is never bound from here." />
      <Query q={a}>
        {(d) => (
          <StatPanel items={[{ label: 'Annual premiums', value: money(d.annual_premiums) }, { label: 'Active policies', value: d.policies },
            { label: 'Life death benefit', value: money(d.life_death_benefit, { compact: true }) }, { label: 'Net surrender value', value: money(d.net_surrender_value, { compact: true }) },
            { label: 'Coverage gaps', value: mx.data ? mx.data.summary.gap : '—', tone: mx.data?.summary.gap ? 'negative' : 'neutral', hint: mx.data ? `${mx.data.recommendations.filter((r) => r.priority === 'high').length} high priority` : undefined }]} />
        )}
      </Query>
      {(actions.data ?? []).length > 0 && <Card title="Action items" subtitle="Renewals and missing policy documents"><ActionList items={actions.data ?? []} limit={6} /></Card>}
      <Tabs value={tab} onChange={setTab} tabs={[{ id: 'coverage', label: 'Coverage' }, { id: 'recommendations', label: 'Recommendations', count: mx.data?.recommendations.length }, { id: 'policies', label: 'Policies', count: schedule.data?.filter((p) => !ENDED.includes(p.status)).length }, { id: 'claims', label: 'Claims', count: claims.data }, { id: 'loss', label: 'Loss scenario' }, { id: 'shopping', label: 'Shopping' }]} />
      {tab === 'coverage' && <Coverage />}
      {tab === 'recommendations' && <RecommendationsTab analysis={a.data} />}
      {tab === 'policies' && <Policies />}
      {tab === 'claims' && <ResourceSection type="insurance_claims" view="table" noun="claim" onOpen={(r) => navigate(path(`insurance/claims/${r.id}`))}
        columns={['loss_date', 'description', 'policy_id', 'stage', 'estimated_loss', 'paid_amount']} />}
      {tab === 'loss' && (
        <Card title="What would a loss cost us?">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <label className="field sm:col-span-2"><span>Coverage</span><Combobox label="Coverage" value={cov} onChange={setCov} loading={coverages.isLoading} options={(coverages.data?.data ?? []).map((c) => recordOption(c))} /></label>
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
            <label className="field max-w-md"><span>Case</span><Combobox label="Case" value={caseId} onChange={setCaseId} loading={cases.isLoading} options={(cases.data?.data ?? []).map((c) => recordOption(c))} /></label>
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

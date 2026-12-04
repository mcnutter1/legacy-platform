import { useState } from 'react';
import { Link } from 'react-router';
import { useCommand, useResourceList, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, Money, Notice, Query, StatusBadge } from './ui';
import type { VaultDoc } from './documents';
import { date, humanize } from '../lib/format';
import type { PolicyTerms } from '../lib/cashValue';
import { Combobox, recordOption } from './refPicker';
import { InsuranceValueCard } from './valueEquity';

export const LIFE_KINDS = ['term_life', 'whole_life', 'universal_life', 'variable_life', 'permanent_life', 'group_life'];
export const CASH_VALUE_KINDS = ['whole_life', 'universal_life', 'variable_life', 'permanent_life'];

export const KIND_LABEL: Record<string, string> = { homeowners: 'Homeowners', flood: 'Flood', auto: 'Auto', boat: 'Boat', umbrella: 'Umbrella', cyber: 'Cyber', term_life: 'Term life',
  permanent_life: 'Permanent life', group_life: 'Group life (employer)', whole_life: 'Whole life', universal_life: 'Universal life', variable_life: 'Variable life',
  valuable_articles: 'Valuable articles', long_term_care: 'Long-term care', general_liability: 'General liability', professional_liability: 'Professional liability',
  business_owners: "Business owner's", workers_comp: "Workers' comp" };
export const kindLabel = (k: string) => KIND_LABEL[k] ?? humanize(k);

/** Policy categories for the Insurance page, in display order. */
export const CATEGORIES: { id: string; label: string; kinds: string[] }[] = [
  { id: 'home', label: 'Home & valuables', kinds: ['homeowners', 'flood', 'jewelry', 'valuable_articles'] },
  { id: 'vehicles', label: 'Vehicles', kinds: ['auto', 'boat'] },
  { id: 'liability', label: 'Liability', kinds: ['umbrella', 'cyber', 'general_liability', 'professional_liability'] },
  { id: 'life', label: 'Life', kinds: LIFE_KINDS },
  { id: 'health', label: 'Health & disability', kinds: ['health', 'disability', 'long_term_care'] },
  { id: 'business', label: 'Business', kinds: ['business_owners', 'workers_comp'] },
  { id: 'other', label: 'Other', kinds: ['other'] },
];
export const categoryOf = (kind: string) => CATEGORIES.find((c) => c.kinds.includes(kind))?.id ?? 'other';

export interface PolicyLine { id: string; coverage: string; line_kind: string; limit_amount: string | null; limit_text: string | null; deductible: string | null; premium: string | null;
  valuation_basis: string | null; subject_type: string | null; subject_id: string | null; subject_name: string | null; placeholder: boolean }
export interface Policy {
  id: string; name: string; kind: string; carrier: string | null; agent: string | null; policy_number_last4: string | null; status: string; term_start: string | null; term_end: string | null;
  extended_term_end: string | null; premium: string | null; premium_frequency: string; deductible: string | null; face_amount: string | null; cash_value: string | null; cash_value_as_of: string | null;
  loan_balance: string | null; carrier_rating: string | null; employer_sponsored: boolean; notes: string | null; scope_id: string; edit_version: number;
  employment_id: string | null; employer: string | null; employment_end_on: string | null;
  insured: { person_id: string | null; name: string | null }[]; coverages: PolicyLine[]; premiums: { year: number; amount: string }[];
  document: VaultDoc | null; document_count: number; open_claims: number;
  account_id: string | null; cash: { value: string; cash_value: string; as_of: string | null; source: string; method: string } | null;
  cash_history: { date: string; cash_value: string; surrender_value: string | null; source: string }[] | null;
  terms?: PolicyTerms | null;
}

const PER_YEAR: Record<string, number> = { annual: 1, semiannual: 2, quarterly: 4, monthly: 12, single: 0 };
export const annualPremium = (p: Policy) => (p.premium == null ? null : Number(p.premium) * (PER_YEAR[p.premium_frequency] ?? 1));

/** Renewal state for a policy's term end: expired, expiring (within 60 days) or active. */
export function renewal(p: Policy): string {
  if (!p.term_end) return 'active';
  const days = (new Date(`${p.term_end}T12:00:00`).getTime() - Date.now()) / 86400000;
  return days < 0 ? 'expired' : days <= 60 ? 'expiring' : 'active';
}

/** Distinct properties and assets a policy covers. */
export function coveredItems(p: Policy) {
  return [...new Map(p.coverages.filter((c) => (c.subject_type === 'property' || c.subject_type === 'asset' || c.subject_type === 'vehicle') && c.subject_id)
    .map((c) => [`${c.subject_type}:${c.subject_id}`, { type: (c.subject_type === 'property' ? 'property' : 'asset') as 'property' | 'asset', id: c.subject_id!, name: c.subject_name ?? 'Item' }])).values()];
}

/** Businesses a policy covers (e.g. a home-business endorsement linked to the LLC). */
export function coveredEntities(p: Policy) {
  return [...new Map(p.coverages.filter((c) => c.subject_type === 'entity' && c.subject_id).map((c) => [c.subject_id!, { id: c.subject_id!, name: c.subject_name ?? 'Business' }])).values()];
}

/** People a policy protects: the insured list plus anyone named on a coverage line. */
export function protectedPeople(p: Policy) {
  const out = new Map<string, { id: string | null; name: string }>();
  for (const i of p.insured) out.set(i.person_id ?? `n:${i.name}`, { id: i.person_id, name: i.name ?? 'Unlinked person' });
  for (const c of p.coverages) if (c.subject_type === 'person' && c.subject_id) out.set(c.subject_id, { id: c.subject_id, name: c.subject_name ?? 'Person' });
  return [...out.values()];
}

/** The headline amount: death benefit, the policy limit, or the first coverage line with a limit. */
export function headline(p: Policy): { label: string; value: string } | null {
  if (LIFE_KINDS.includes(p.kind)) return p.face_amount ? { label: 'Death benefit', value: p.face_amount } : null;
  if (p.face_amount) return { label: 'Limit', value: p.face_amount };
  const c = p.coverages.find((x) => x.line_kind === 'coverage' && x.limit_amount && !x.placeholder);
  return c ? { label: c.coverage, value: c.limit_amount! } : null;
}

export function lineLimit(l: { limit_amount: string | null; limit_text: string | null; valuation_basis: string | null }) {
  if (l.limit_amount !== null) return <Money value={l.limit_amount} />;
  if (l.limit_text) return <span className="text-muted">{l.limit_text}</span>;
  if (l.valuation_basis) return <span className="text-muted">{l.valuation_basis === 'ACV' ? 'Actual cash value' : l.valuation_basis === 'RC' ? 'Replacement cost' : humanize(l.valuation_basis)}</span>;
  return <span className="text-muted">—</span>;
}

interface Line { id: string; coverage: string; line_kind: string; limit_amount: string | null; limit_text: string | null; deductible: string | null; premium: string | null; valuation_basis: string | null }
interface CoverageWarning { level: 'warning' | 'info'; text: string }
interface CoveringPolicy {
  id: string; name: string; kind: string; carrier: string | null; status: string; term_end: string | null; premium: string | null; premium_frequency: string; lines: Line[];
  /** Set when the item isn't named on the policy but is covered through where it's kept (a home's personal property). */
  via: { type: 'property'; id: string; name: string | null; item_value: string | null } | null;
  warnings: CoverageWarning[];
}
interface Coverage { visible: boolean; policies: CoveringPolicy[]; expected: string | null }
export type CoveredType = 'property' | 'asset' | 'entity';
type Subject = { subject_type: CoveredType; subject_id: string };

export function useCoverageCommands() {
  const link = useCommand<Subject & { policy: string; coverage_ids: string[] }>((b) => `insurance/policies/${b.policy}/covers`);
  const unlink = useCommand<Subject & { policy: string }>((b) => `insurance/policies/${b.policy}/covers/remove`);
  return { link, unlink };
}

/** Checkboxes for a policy's coverage lines that are not yet tied to an item. */
export function LineChoices({ lines, value, onChange }: { lines: { id: string; coverage: string; limit_amount?: string | null; limit_text?: string | null }[]; value: string[]; onChange: (v: string[]) => void }) {
  if (lines.length === 0) return <p className="text-xs text-muted">The item is recorded as covered by the policy. Add its own limits later on the policy’s coverage lines.</p>;
  return (
    <fieldset>
      <legend className="mb-1 text-sm font-medium">Coverage lines that apply to this item <span className="font-normal text-muted">(optional)</span></legend>
      <div className="grid grid-cols-1 gap-1 sm:grid-cols-2">
        {lines.map((l) => (
          <label key={l.id} className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={value.includes(l.id)} onChange={(e) => onChange(e.target.checked ? [...value, l.id] : value.filter((x) => x !== l.id))} />
            {l.coverage}{l.limit_amount ? <span className="text-muted"> · <Money value={l.limit_amount} /></span> : l.limit_text ? <span className="text-muted"> · {l.limit_text}</span> : null}
          </label>
        ))}
      </div>
    </fieldset>
  );
}

/** Property / asset › Insurance: the policies that cover this item, and linking it to another policy. */
/** Policies covering a property or asset (what `CoveragePanel` lists); `visible` is false without insurance access. */
export function useSubjectCoverage(type: 'property' | 'asset', id: string) {
  return useWsQuery<Coverage>(['insurance-coverage', type, id], `insurance/coverage/${type}/${id}`);
}

export function CoveragePanel({ type, id }: { type: 'property' | 'asset'; id: string }) {
  const { path } = useWorkspace();
  const q = useSubjectCoverage(type, id);
  const policies = useResourceList('insurance_policies', { limit: 200 });
  const [policy, setPolicy] = useState('');
  const [chosen, setChosen] = useState<string[]>([]);
  const lines = useResourceList('policy_coverages', { filter: { policy_id: policy }, limit: 200 }, !!policy);
  const { link, unlink } = useCoverageCommands();
  return (
    <Query q={q}>
      {(c) => !c.visible ? <Notice>You don't have access to insurance in this workspace.</Notice> : (
        <div className="space-y-6">
          <InsuranceValueCard type={type} id={id} />
          {c.policies.length === 0 && <Notice tone="warning">No policy covers this {type === 'property' ? 'property' : 'item'} yet{c.expected ? `; it usually needs ${c.expected}` : ''}. Link one below.</Notice>}
          {c.policies.map((p) => (
            <Card key={p.id} title={<Link className="link" to={path(`insurance/${p.id}`)}>{p.name}</Link>}
              subtitle={<>{humanize(p.kind)}{p.carrier ? ` · ${p.carrier}` : ''}{p.term_end ? ` · renews ${date(p.term_end)}` : ''}{p.status !== 'active' && <> · <StatusBadge status={p.status} /></>}</>}
              actions={<div className="flex items-center gap-3">
                {p.premium && <span className="text-right text-sm"><Money value={p.premium} cents /><span className="block text-xs text-muted">per {p.premium_frequency === 'annual' ? 'year' : humanize(p.premium_frequency)} (whole policy)</span></span>}
                {!p.via && <button className="btn-ghost btn-sm" disabled={unlink.isPending} onClick={() => { if (window.confirm(`Remove this ${type} from ${p.name}? Its coverage lines stay on the policy.`)) unlink.mutate({ policy: p.id, subject_type: type, subject_id: id }); }}>Remove</button>}
              </div>} pad={false}>
              {p.via && (
                <p className="border-b border-line px-5 py-3 text-sm text-ink-soft">
                  Covered as personal property because it’s kept at {p.via.name ? <Link className="link" to={path(`real-estate/${p.via.id}`)}>{p.via.name}</Link> : 'a home on this policy'}; it isn’t named on the policy.
                  {p.via.item_value && <> Replacement value <Money value={p.via.item_value} />.</>}
                </p>
              )}
              {p.warnings.length > 0 && (
                <ul className="space-y-1.5 border-b border-line px-5 py-3 text-sm" aria-label={`Coverage concerns for ${p.name}`}>
                  {p.warnings.map((w, k) => (
                    <li key={k} className={`flex items-start gap-2 ${w.level === 'warning' ? 'text-warning' : 'text-ink-soft'}`}>
                      <span aria-hidden className="shrink-0">{w.level === 'warning' ? '⚠' : 'ℹ'}</span><span><span className="sr-only">{w.level === 'warning' ? 'Warning: ' : 'Note: '}</span>{w.text}</span>
                    </li>
                  ))}
                </ul>
              )}
              {p.lines.length === 0 ? <p className="p-5 text-sm text-muted">{p.via ? 'No personal property lines are recorded on this policy yet.' : 'Listed as covered; no limits are recorded for this item on the policy.'}</p> : (
                <div className="table-wrap">
                  <table className="data-table">
                    <caption className="sr-only">Coverage for this item under {p.name}</caption>
                    <thead><tr><th>Coverage</th><th className="text-right">Limit</th><th className="text-right">Deductible</th><th className="text-right">Premium</th></tr></thead>
                    <tbody>{p.lines.map((l) => (
                      <tr key={l.id}><td>{l.coverage}{l.line_kind !== 'coverage' && <span className="ml-2 text-xs text-muted">{humanize(l.line_kind)}</span>}</td><td className="text-right">{l.line_kind === 'coverage' ? lineLimit(l) : '—'}</td>
                        <td className="text-right">{l.deductible && Number(l.deductible) ? <Money value={l.deductible} /> : '—'}</td><td className="text-right">{l.premium ? <Money value={l.premium} cents /> : '—'}</td></tr>
                    ))}</tbody>
                  </table>
                </div>
              )}
            </Card>
          ))}
          <Card title="Add to a policy">
            <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); link.mutate({ policy, subject_type: type, subject_id: id, coverage_ids: chosen }, { onSuccess: () => { setPolicy(''); setChosen([]); } }); }}>
              <label className="field max-w-md"><span>Policy</span>
                <Combobox label="Policy" required value={policy} onChange={(v) => { setPolicy(v); setChosen([]); }} loading={policies.isLoading}
                  options={(policies.data?.data ?? []).filter((p) => !LIFE_KINDS.includes(String(p.kind)) && !c.policies.some((x) => x.id === p.id && !x.via)).map((p) => recordOption(p))} /></label>
              {policy && <LineChoices lines={(lines.data?.data ?? []).filter((l: AnyRecord) => !l.subject_id && l.line_kind === 'coverage') as unknown as Line[]} value={chosen} onChange={setChosen} />}
              <FormError error={link.error ?? unlink.error} />
              <button className="btn-primary" disabled={!policy || link.isPending}>Link policy</button>
            </form>
          </Card>
        </div>
      )}
    </Query>
  );
}

const ADD_GROUPS: { type: CoveredType; label: string }[] = [{ type: 'property', label: 'Real estate' }, { type: 'asset', label: 'Vehicles & assets' }, { type: 'entity', label: 'Businesses' }];
const TRUST_KINDS = ['trust', 'estate', 'foundation'];

/** Policy › add an insured home, asset or business (optionally limited to one kind), skipping what is already on the policy. */
export function AddCoveredItemDialog({ policy, lines, only, exclude = [], onClose }: {
  policy: { id: string; name: string }; lines: { id: string; coverage: string; limit_amount?: string | null; limit_text?: string | null }[];
  only?: CoveredType; exclude?: string[]; onClose: () => void;
}) {
  const want = (t: CoveredType) => !only || only === t;
  const lists: Record<CoveredType, ReturnType<typeof useResourceList>> = {
    property: useResourceList('properties', { limit: 200 }, want('property')),
    asset: useResourceList('assets', { limit: 200 }, want('asset')),
    entity: useResourceList('legal_entities', { limit: 200 }, want('entity')),
  };
  const [item, setItem] = useState('');
  const [chosen, setChosen] = useState<string[]>([]);
  const { link } = useCoverageCommands();
  const [subjectType, subjectId] = item.split(':') as [CoveredType, string];
  const groups = ADD_GROUPS.filter((g) => want(g.type)).map((g) => ({ ...g, rows: (lists[g.type].data?.data ?? [])
    .filter((r) => !exclude.includes(r.id) && (g.type !== 'entity' || !TRUST_KINDS.includes(String(r.kind)))) }));
  const noun = only === 'property' ? 'home or property' : only === 'asset' ? 'vehicle or asset' : only === 'entity' ? 'business' : 'item';
  return (
    <Dialog open onClose={onClose} title={`Add a covered ${noun} — ${policy.name}`}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); link.mutate({ policy: policy.id, subject_type: subjectType, subject_id: subjectId, coverage_ids: chosen }, { onSuccess: onClose }); }}>
        <label className="field"><span>{only ? humanize(noun) : 'Home, asset or business'}</span>
          <select value={item} onChange={(e) => setItem(e.target.value)} required>
            <option value="">— Select —</option>
            {groups.filter((g) => g.rows.length).map((g) => (
              <optgroup key={g.type} label={g.label}>{g.rows.map((r) => <option key={r.id} value={`${g.type}:${r.id}`}>{r._title ?? String(r.name)}</option>)}</optgroup>
            ))}
          </select></label>
        {groups.every((g) => !g.rows.length && !lists[g.type].isLoading) && <p className="text-xs text-muted">Nothing left to add.</p>}
        <LineChoices lines={lines} value={chosen} onChange={setChosen} />
        <FormError error={link.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={!item || link.isPending}>Add</button></div>
      </form>
    </Dialog>
  );
}

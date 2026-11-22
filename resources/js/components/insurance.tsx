import { useState } from 'react';
import { Link } from 'react-router';
import { useCommand, useResourceList, useWsQuery } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, Money, Notice, Query, StatusBadge } from './ui';
import { date, humanize } from '../lib/format';

export const LIFE_KINDS = ['term_life', 'whole_life', 'universal_life', 'variable_life', 'permanent_life', 'group_life'];

interface Line { id: string; coverage: string; line_kind: string; limit_amount: string | null; limit_text: string | null; deductible: string | null; premium: string | null; valuation_basis: string | null }
interface CoveringPolicy { id: string; name: string; kind: string; carrier: string | null; status: string; term_end: string | null; premium: string | null; premium_frequency: string; lines: Line[] }
interface Coverage { visible: boolean; policies: CoveringPolicy[]; expected: string | null }
type Subject = { subject_type: 'property' | 'asset'; subject_id: string };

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

function limit(l: Line) {
  if (l.limit_amount !== null) return <Money value={l.limit_amount} />;
  if (l.limit_text) return <span className="text-muted">{l.limit_text}</span>;
  if (l.valuation_basis) return <span className="text-muted">{l.valuation_basis === 'ACV' ? 'Actual cash value' : l.valuation_basis === 'RC' ? 'Replacement cost' : humanize(l.valuation_basis)}</span>;
  return <span className="text-muted">—</span>;
}

/** Property / asset › Insurance: the policies that cover this item, and linking it to another policy. */
export function CoveragePanel({ type, id }: { type: 'property' | 'asset'; id: string }) {
  const { path } = useWorkspace();
  const q = useWsQuery<Coverage>(['insurance-coverage', type, id], `insurance/coverage/${type}/${id}`);
  const policies = useResourceList('insurance_policies', { limit: 200 });
  const [policy, setPolicy] = useState('');
  const [chosen, setChosen] = useState<string[]>([]);
  const lines = useResourceList('policy_coverages', { filter: { policy_id: policy }, limit: 200 }, !!policy);
  const { link, unlink } = useCoverageCommands();
  return (
    <Query q={q}>
      {(c) => !c.visible ? <Notice>You don't have access to insurance in this workspace.</Notice> : (
        <div className="space-y-6">
          {c.policies.length === 0 && <Notice tone="warning">No policy covers this {type === 'property' ? 'property' : 'item'} yet{c.expected ? `; it usually needs ${c.expected}` : ''}. Link one below.</Notice>}
          {c.policies.map((p) => (
            <Card key={p.id} title={<Link className="link" to={path('insurance')}>{p.name}</Link>}
              subtitle={<>{humanize(p.kind)}{p.carrier ? ` · ${p.carrier}` : ''}{p.term_end ? ` · renews ${date(p.term_end)}` : ''}{p.status !== 'active' && <> · <StatusBadge status={p.status} /></>}</>}
              actions={<div className="flex items-center gap-3">
                {p.premium && <span className="text-right text-sm"><Money value={p.premium} cents /><span className="block text-xs text-muted">per {p.premium_frequency === 'annual' ? 'year' : humanize(p.premium_frequency)} (whole policy)</span></span>}
                <button className="btn-ghost btn-sm" disabled={unlink.isPending} onClick={() => { if (window.confirm(`Remove this ${type} from ${p.name}? Its coverage lines stay on the policy.`)) unlink.mutate({ policy: p.id, subject_type: type, subject_id: id }); }}>Remove</button>
              </div>} pad={false}>
              {p.lines.length === 0 ? <p className="p-5 text-sm text-muted">Listed as covered; no limits are recorded for this item on the policy.</p> : (
                <div className="table-wrap">
                  <table className="data-table">
                    <caption className="sr-only">Coverage for this item under {p.name}</caption>
                    <thead><tr><th>Coverage</th><th className="text-right">Limit</th><th className="text-right">Deductible</th><th className="text-right">Premium</th></tr></thead>
                    <tbody>{p.lines.map((l) => (
                      <tr key={l.id}><td>{l.coverage}{l.line_kind !== 'coverage' && <span className="ml-2 text-xs text-muted">{humanize(l.line_kind)}</span>}</td><td className="text-right">{l.line_kind === 'coverage' ? limit(l) : '—'}</td>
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
                <select value={policy} onChange={(e) => { setPolicy(e.target.value); setChosen([]); }} required>
                  <option value="">— Select —</option>
                  {(policies.data?.data ?? []).filter((p) => !LIFE_KINDS.includes(String(p.kind)) && !c.policies.some((x) => x.id === p.id))
                    .map((p) => <option key={p.id} value={p.id}>{p._title ?? String(p.name)}{p.status !== 'active' ? ` (${humanize(String(p.status))})` : ''}</option>)}
                </select></label>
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

/** Policy › add an insured property or asset. */
export function AddCoveredItemDialog({ policy, lines, onClose }: { policy: { id: string; name: string }; lines: { id: string; coverage: string; limit_amount?: string | null; limit_text?: string | null }[]; onClose: () => void }) {
  const props = useResourceList('properties', { limit: 200 });
  const assets = useResourceList('assets', { limit: 200 });
  const [item, setItem] = useState('');
  const [chosen, setChosen] = useState<string[]>([]);
  const { link } = useCoverageCommands();
  const [subjectType, subjectId] = item.split(':') as ['property' | 'asset', string];
  return (
    <Dialog open onClose={onClose} title={`Add a covered item — ${policy.name}`}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); link.mutate({ policy: policy.id, subject_type: subjectType, subject_id: subjectId, coverage_ids: chosen }, { onSuccess: onClose }); }}>
        <label className="field"><span>Property or asset</span>
          <select value={item} onChange={(e) => setItem(e.target.value)} required>
            <option value="">— Select —</option>
            {(props.data?.data.length ?? 0) > 0 && <optgroup label="Real estate">{props.data!.data.map((p) => <option key={p.id} value={`property:${p.id}`}>{p._title ?? String(p.name)}</option>)}</optgroup>}
            {(assets.data?.data.length ?? 0) > 0 && <optgroup label="Assets">{assets.data!.data.map((a) => <option key={a.id} value={`asset:${a.id}`}>{a._title ?? String(a.name)}</option>)}</optgroup>}
          </select></label>
        <LineChoices lines={lines} value={chosen} onChange={setChosen} />
        <FormError error={link.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={!item || link.isPending}>Add</button></div>
      </form>
    </Dialog>
  );
}

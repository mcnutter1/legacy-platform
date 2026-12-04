import { useState } from 'react';
import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Money, Query } from './ui';
import { Recommendations, type CoverageMatrixData } from './coverageMatrix';
import { date, money } from '../lib/format';

type RowStatus = 'short' | 'tight' | 'ok' | 'info' | 'missing';
interface ProtectionItem { name: string; value: string | null; basis: string | null; link: string; tag: string | null }
interface ProtectionRow {
  key: string; label: string; limit: string | null; limit_estimated: boolean; recorded: string | null; recorded_label: string | null; share_pct: number | null;
  status: RowStatus; note: string | null; items: ProtectionItem[]; links: { name: string; link: string }[];
}
interface ProtectionSubject {
  type: 'property' | 'asset'; id: string; name: string; link: string; rows: ProtectionRow[]; inventory_link?: string; counts?: { systems: number; belongings: number };
  refs: { label: string; value?: string; text?: string; as_of?: string | null }[];
}
export interface PolicyProtectionData { policy_id: string; kind: string; subjects: ProtectionSubject[]; liability: ProtectionRow | null; hidden: number; note: string }

/** Policies whose limits protect things (homes, vehicles, valuables) or net worth (umbrella). */
export const PROTECTION_KINDS = ['homeowners', 'flood', 'auto', 'boat', 'jewelry', 'valuable_articles', 'umbrella'];

const STATUS: Record<RowStatus, { label: string; cls: string; bar: string }> = {
  short: { label: 'Under-insured', cls: 'bg-negative/10 text-negative', bar: 'bg-negative' },
  tight: { label: 'Close to limit', cls: 'bg-gold-tint text-warning', bar: 'bg-warning' },
  ok: { label: 'Within limit', cls: 'bg-positive/10 text-positive', bar: 'bg-positive' },
  info: { label: 'For reference', cls: 'bg-sunken text-ink-soft', bar: 'bg-ink-soft' },
  missing: { label: 'Not recorded', cls: 'bg-info/10 text-info', bar: 'bg-info' },
};

function Row({ r }: { r: ProtectionRow }) {
  const { path } = useWorkspace();
  const [open, setOpen] = useState(false);
  const s = STATUS[r.status];
  const pct = r.share_pct;
  return (
    <li className="py-4 first:pt-0 last:pb-0">
      <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <div className="flex min-w-0 items-center gap-2">
          <h4 className="text-sm font-semibold">{r.label}</h4>
          <span className={`badge ${s.cls}`}>{s.label}</span>
        </div>
        <p className="text-sm">
          {r.recorded !== null && <><span className="num font-medium">{money(r.recorded)}</span><span className="text-muted"> {r.recorded_label?.toLowerCase() ?? 'recorded'}{r.limit !== null ? ' of ' : ' · '}</span></>}
          {r.limit !== null ? <><span className="num font-semibold">{money(r.limit)}</span><span className="text-muted"> {r.limit_estimated ? 'typical limit' : 'limit'}</span></> : <span className="text-muted">{r.recorded !== null ? 'no limit on file' : 'No limit on file'}</span>}
          {pct !== null && <span className={`ml-2 num ${r.status === 'short' ? 'text-negative' : r.status === 'tight' ? 'text-warning' : 'text-muted'}`}>{pct}%</span>}
        </p>
      </div>
      {pct !== null && (
        <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-sunken" role="meter" aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.min(pct, 100)}
          aria-label={`${r.label}: ${pct}% of the limit is recorded`}>
          <div className={`h-2 rounded-full ${s.bar}`} style={{ width: `${Math.min(pct, 100)}%` }} />
        </div>
      )}
      {r.note && <p className="mt-2 text-xs text-ink-soft">{r.note}</p>}
      {r.links.length > 0 && <p className="mt-1 text-xs">{r.links.map((l) => <Link key={l.link} className="link mr-3" to={path(l.link)}>{l.name}</Link>)}</p>}
      {r.items.length > 0 && (
        <div className="mt-2">
          <button className="btn-ghost btn-sm -ml-2" aria-expanded={open} onClick={() => setOpen(!open)}>{open ? 'Hide' : 'Show'} {r.items.length} item{r.items.length === 1 ? '' : 's'}</button>
          {open && (
            <div className="table-wrap mt-1">
              <table className="data-table">
                <caption className="sr-only">What counts toward {r.label}</caption>
                <thead><tr><th scope="col">Item</th><th scope="col">Basis</th><th scope="col" className="text-right">Value</th></tr></thead>
                <tbody>{r.items.map((i, k) => (
                  <tr key={`${i.link}-${k}`}>
                    <td><Link className="link" to={path(i.link)}>{i.name}</Link>{i.tag && <span className="ml-2 text-xs text-muted">{i.tag}</span>}</td>
                    <td className="text-xs text-muted">{i.basis ?? 'no value yet'}</td>
                    <td className="text-right">{i.value !== null ? <Money value={i.value} /> : <span className="text-muted">—</span>}</td>
                  </tr>
                ))}</tbody>
              </table>
            </div>
          )}
        </div>
      )}
    </li>
  );
}

function SubjectCard({ s }: { s: ProtectionSubject }) {
  const { path } = useWorkspace();
  const short = s.rows.filter((r) => r.status === 'short').length;
  return (
    <Card title={<Link className="link" to={path(s.link)}>{s.name}</Link>}
      subtitle={s.refs.map((x) => `${x.label}: ${x.text ?? money(x.value)}${x.as_of ? ` (${date(x.as_of)})` : ''}`).join(' · ') || (s.type === 'property' ? 'Home' : 'Insured item')}
      actions={<>
        {short > 0 && <span className="badge bg-negative/10 text-negative">{short} under-insured</span>}
        {s.inventory_link && <Link className="btn-secondary btn-sm" to={path(s.inventory_link)}>Home inventory{s.counts ? ` (${s.counts.systems} systems, ${s.counts.belongings} belongings)` : ''}</Link>}
      </>}>
      <ul className="divide-y divide-line">{s.rows.map((r) => <Row key={r.key} r={r} />)}</ul>
    </Card>
  );
}

/** Each limit on the policy next to what it protects on record, with the coverage matrix's recommendations for those items. */
export function PolicyProtection({ policyId, kind }: { policyId: string; kind: string }) {
  const q = useWsQuery<PolicyProtectionData>(['insurance-policy-protection', policyId], `insurance/policies/${policyId}/protection`);
  const matrix = useWsQuery<CoverageMatrixData>(['insurance-matrix'], 'insurance/matrix', { retry: false });
  return (
    <Query q={q}>
      {(d) => {
        const ids = new Set(d.subjects.map((s) => s.id));
        const recs = (matrix.data?.recommendations ?? []).filter((r) => (r.subject && ids.has(r.subject.id)) || r.policy_id === policyId || (kind === 'umbrella' && r.area === 'Liability'));
        const excluded = (matrix.data?.excluded ?? []).filter((r) => (r.subject && ids.has(r.subject.id)) || r.policy_id === policyId);
        const empty = !d.subjects.length && !d.liability;
        return (
          <div className="space-y-6">
            {empty && (
              <Card><p className="text-sm text-muted">No home, vehicle or valuable is tied to this policy's coverage lines yet. Link them on the “Who &amp; what’s covered” tab (or set the item on each coverage line) to compare limits with what's on record.</p></Card>
            )}
            {d.liability && (
              <Card title="Liability protection" subtitle="The umbrella limit next to net worth and the underlying policies it sits on">
                <ul><Row r={d.liability} /></ul>
              </Card>
            )}
            {d.subjects.map((s) => <SubjectCard key={`${s.type}:${s.id}`} s={s} />)}
            {d.hidden > 0 && <p className="text-xs text-muted">{d.hidden} insured item{d.hidden === 1 ? ' is' : 's are'} outside what you can see.</p>}
            {(recs.length > 0 || excluded.length > 0) && (
              <Card title="Recommendations" subtitle="From the coverage matrix, for what this policy covers. Rules of thumb to discuss with your agent, not advice.">
                <Recommendations items={recs} excluded={excluded} />
              </Card>
            )}
            <p className="text-xs text-muted">{d.note}</p>
          </div>
        );
      }}
    </Query>
  );
}

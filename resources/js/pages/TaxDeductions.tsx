import { Fragment, useState } from 'react';
import { Link } from 'react-router';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Empty, FormError, Money, Notice, PageHeader, Query, StatusBadge } from '../components/ui';
import { date } from '../lib/format';

interface Txn { id: string; posted_on: string; amount: string; description: string | null; category: string | null; account: string | null; status: string; bucket_source: string; notes: string | null }
interface Line { label: string; amount: string; count: number; excluded: number; transactions: Txn[] }
interface Bucket { key: string; label: string; form: string; feeds: string | null; note: string; total: string; count: number; excluded: number; override: string | null; lines: Line[] }
interface Data {
  year: number; tax_unit_id: string | null; buckets: Bucket[];
  categories: { name: string; bucket: string | null; overridden: boolean }[]; bucket_options: { key: string; label: string }[];
}

function BucketCard({ b, options, onChanged }: { b: Bucket; options: { key: string; label: string }[]; onChanged: () => void }) {
  const [open, setOpen] = useState<string | null>(null);
  const update = useCommand<{ id: string; status?: string; bucket?: string }>((v) => `tax/deductions/items/${v.id}`);
  const act = (v: { id: string; status?: string; bucket?: string }) => update.mutate(v, { onSuccess: onChanged });
  return (
    <Card title={b.label} subtitle={`${b.form} · ${b.count} transaction${b.count === 1 ? '' : 's'}${b.excluded ? ` · ${b.excluded} excluded` : ''}`}
      actions={<div className="text-right"><Money value={b.total} cents className="text-lg font-semibold" />
        {b.feeds && <span className="block text-xs text-muted">{b.override !== null ? <>Forecast uses your entered <Money value={b.override} /></> : 'Used in the tax forecast'}</span>}</div>}>
      <p className="mb-3 text-xs text-muted">{b.note}</p>
      {b.lines.length === 0 ? <p className="text-sm text-muted">No transactions in this category yet.</p> : (
        <div className="table-wrap">
          <table className="data-table">
            <caption className="sr-only">{b.label} by payee; expand a payee for its transactions</caption>
            <thead><tr><th>Payee</th><th className="text-right">Transactions</th><th className="text-right">Amount</th></tr></thead>
            <tbody>
              {b.lines.map((l) => (
                <Fragment key={l.label}>
                  <tr>
                    <td><button className="link text-left" aria-expanded={open === l.label} onClick={() => setOpen(open === l.label ? null : l.label)}>
                      <span aria-hidden="true">{open === l.label ? '▾' : '▸'}</span> {l.label}</button></td>
                    <td className="num text-right">{l.count}{l.excluded ? <span className="text-xs text-muted"> (+{l.excluded} excluded)</span> : null}</td>
                    <td className="text-right"><Money value={l.amount} cents /></td>
                  </tr>
                  {open === l.label && l.transactions.map((t) => (
                    <tr key={t.id} className={`bg-sunken/40 text-sm ${t.status === 'excluded' ? 'text-muted line-through' : ''}`}>
                      <td className="pl-8">{date(t.posted_on)} · {t.description ?? ''}<span className="block text-xs text-muted no-underline">{[t.account, t.category].filter(Boolean).join(' · ')}</span></td>
                      <td className="text-right">
                        <span className="inline-flex flex-wrap justify-end gap-2 no-underline">
                          <button className="link text-xs" disabled={update.isPending} onClick={() => act({ id: t.id, status: t.status === 'excluded' ? 'included' : 'excluded' })}>
                            {t.status === 'excluded' ? 'Include' : 'Exclude'}</button>
                          <label className="sr-only" htmlFor={`mv-${t.id}`}>Move to</label>
                          <select id={`mv-${t.id}`} className="text-xs" value={b.key} onChange={(e) => act({ id: t.id, bucket: e.target.value })}>
                            {options.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}
                          </select>
                        </span>
                      </td>
                      <td className="text-right"><Money value={t.amount} cents /></td>
                    </tr>
                  ))}
                </Fragment>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <FormError error={update.error} />
    </Card>
  );
}

function CategoryMap({ d, onSaved }: { d: Data; onSaved: () => void }) {
  const [edits, setEdits] = useState<Record<string, string>>({});
  const save = useCommand<{ map: Record<string, string> }>('tax/deductions/category-map', 'PUT');
  if (!d.categories.length) return null;
  return (
    <Card title="Which categories count" subtitle="Categories seen in your connected accounts. Transactions in a mapped category are kept here with their details; others are summarized only by your aggregator.">
      <div className="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2 lg:grid-cols-3">
        {d.categories.map((c) => (
          <label key={c.name} className="flex items-center justify-between gap-3 text-sm">
            <span>{c.name}{c.overridden && <span className="ml-1 text-xs text-muted">(set by you)</span>}</span>
            <select value={edits[c.name] ?? c.bucket ?? 'none'} onChange={(e) => setEdits({ ...edits, [c.name]: e.target.value })}>
              <option value="none">Not deductible</option>
              {d.bucket_options.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}
            </select>
          </label>
        ))}
      </div>
      <div className="mt-4 flex items-center gap-3">
        <button className="btn-primary" disabled={!Object.keys(edits).length || save.isPending}
          onClick={() => save.mutate({ map: edits }, { onSuccess: () => { setEdits({}); onSaved(); } })}>Save categories</button>
        <span className="text-xs text-muted">Newly included categories fill in from the past on the next sync.</span>
      </div>
      <FormError error={save.error} />
    </Card>
  );
}

export default function TaxDeductions() {
  const { path } = useWorkspace();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const q = useWsQuery<Data>(['tax-deductions', year], 'tax/deductions', { query: { year } });
  const refresh = () => void q.refetch();
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Tax" title="Deductible spending"
        description="Medical, charitable, child-care and other tax-relevant spending, taken from your connected accounts' categories. Each total traces to its payees and transactions."
        actions={<>
          <label className="field"><span className="sr-only">Year</span>
            <select value={year} onChange={(e) => setYear(Number(e.target.value))}>{[thisYear, thisYear - 1].map((y) => <option key={y} value={y}>{y}</option>)}</select></label>
          <Link className="btn-secondary" to={path('integrations')}>Connections</Link>
        </>} />
      <Query q={q}>
        {(d) => (
          <>
            {!d.tax_unit_id && <Notice>No tax return is set up for {d.year}; these totals are tracked but not yet used in a forecast.</Notice>}
            {d.buckets.every((b) => b.count === 0 && b.excluded === 0) && (
              <Card><Empty title="No deductible spending yet" action={<Link className="btn-primary" to={path('integrations')}>Sync Monarch</Link>}>
                After the next sync, transactions in categories like Medical and Charity appear here.</Empty></Card>
            )}
            <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
              {d.buckets.map((b) => <BucketCard key={b.key} b={b} options={d.bucket_options} onChanged={refresh} />)}
            </div>
            <CategoryMap d={d} onSaved={refresh} />
            <p className="text-xs text-muted">Medical and cash charity totals feed the tax forecast unless you enter an amount on the tax unit (Other inputs), which takes precedence. <StatusBadge status="draft" label="Review" /> items before filing.</p>
          </>
        )}
      </Query>
    </div>
  );
}

import { Fragment, useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Empty, FormError, Money, Notice, PageHeader, Query } from '../components/ui';
import { DonatedGoods } from '../components/donations';
import { TaxNav } from '../components/taxNav';
import { ReductionsBreakdown, type Reductions } from '../components/taxReductions';
import { date, money, pct, relative } from '../lib/format';

interface Item {
  id: string; bucket: string; bucket_source: string; status: 'included' | 'excluded'; posted_on: string; amount: string; amount_override: string | null; effective: string;
  merchant: string | null; description: string | null; category: string | null; account: string | null; notes: string | null; source: string; url: string | null; edit_version: number; sheltered?: boolean;
}
interface Bucket { key: string; label: string; form: string; feeds: string | null; note: string; total: string; count: number; excluded: number; sheltered?: number; override: string | null;
  forecast?: { received: string; rest: string; used: string; source: 'transactions' | 'document'; document_total: string | null; form: string | null } }
interface Conn { id: string; label: string; status: string; last_success_at: string | null; last_error: string | null }
interface Data {
  year: number; kind: 'deduction' | 'income'; tax_unit_id: string | null; buckets: Bucket[]; items: Item[]; connections: Conn[]; qualified_share?: [string, string];
  categories: { name: string; bucket: string | null; overridden: boolean }[]; bucket_options: { key: string; label: string }[]; on_return?: Reductions | null;
}
type Patch = Partial<Pick<Item, 'status' | 'bucket' | 'notes' | 'amount_override' | 'posted_on' | 'amount' | 'merchant' | 'description'>>;

const payee = (i: Item) => i.merchant || i.description || 'Unknown';

function useItemMutations() {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const done = () => qc.invalidateQueries({ queryKey: [wsId] });
  const update = useMutation({
    mutationFn: ({ item, patch }: { item: Item; patch: Patch }) => api(ws(wsId, `tax/deductions/items/${item.id}`), { body: patch, ifMatch: item.edit_version }),
    onSuccess: done,
  });
  const create = useMutation({ mutationFn: (body: Record<string, unknown>) => api(ws(wsId, 'tax/deductions/items'), { body }), onSuccess: done });
  const remove = useMutation({ mutationFn: (item: Item) => api(ws(wsId, `tax/deductions/items/${item.id}/remove`), { body: {} }), onSuccess: done });
  return { update, create, remove };
}

function MonarchLink({ i, children }: { i: Item; children?: React.ReactNode }) {
  if (!i.url) return null;
  return <a className="link whitespace-nowrap text-xs" href={i.url} target="_blank" rel="noreferrer noopener" aria-label={`Open ${payee(i)} on ${date(i.posted_on)} in Monarch (new tab)`}>{children ?? 'Monarch ↗'}</a>;
}

function SyncBar({ conns }: { conns: Conn[] }) {
  const { path } = useWorkspace();
  if (!conns.length) return null;
  return (
    <p className="text-xs text-muted">
      {conns.map((c) => `${c.label} ${c.last_success_at ? `last synced ${relative(c.last_success_at)}` : 'not synced yet'}`).join(' · ')} ·{' '}
      <Link className="link" to={path('integrations')}>Sync schedule in Integrations</Link>
    </p>
  );
}

function EditDialog({ item, options, onClose }: { item: Item; options: Data['bucket_options']; onClose: () => void }) {
  const { update, remove } = useItemMutations();
  const manual = item.source === 'manual';
  const [v, setV] = useState({ bucket: item.bucket, counted: item.status === 'included', override: item.amount_override ?? '', notes: item.notes ?? '',
    posted_on: item.posted_on, amount: item.amount, merchant: item.merchant ?? '', description: item.description ?? '' });
  const save = () => {
    const patch: Patch = { bucket: v.bucket, status: v.counted ? 'included' : 'excluded', notes: v.notes || null };
    if (manual) Object.assign(patch, { posted_on: v.posted_on, amount: v.amount, merchant: v.merchant, description: v.description || null });
    else patch.amount_override = v.override.trim() === '' ? null : v.override.trim();
    update.mutate({ item, patch }, { onSuccess: onClose });
  };
  return (
    <Dialog open onClose={onClose} title={`${payee(item)} · ${date(item.posted_on)}`}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save(); }}>
        {manual ? (
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label className="field"><span>Date</span><input type="date" required value={v.posted_on} onChange={(e) => setV({ ...v, posted_on: e.target.value })} /></label>
            <label className="field"><span>Amount</span><input inputMode="decimal" required value={v.amount} onChange={(e) => setV({ ...v, amount: e.target.value })} /></label>
            <label className="field sm:col-span-2"><span>Paid to</span><input required value={v.merchant} onChange={(e) => setV({ ...v, merchant: e.target.value })} /></label>
            <label className="field sm:col-span-2"><span>Description</span><input value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} /></label>
          </div>
        ) : (
          <div className="rounded-lg bg-sunken/50 p-3 text-sm">
            <p><strong><Money value={item.amount} cents /></strong> in Monarch{item.category ? ` · ${item.category}` : ''}{item.account ? ` · ${item.account}` : ''}</p>
            {item.description && item.description !== item.merchant && <p className="text-muted">{item.description}</p>}
            <p className="mt-1 text-xs text-muted">To change the payee, date, category or split it, edit it in Monarch, then sync. <MonarchLink i={item}>Open in Monarch ↗</MonarchLink></p>
          </div>
        )}
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <label className="field"><span>Deduction type</span>
            <select value={v.bucket} onChange={(e) => setV({ ...v, bucket: e.target.value })}>{options.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}</select></label>
          {!manual && (
            <label className="field"><span>Amount that counts</span>
              <input inputMode="decimal" value={v.override} placeholder={item.amount} onChange={(e) => setV({ ...v, override: e.target.value })} aria-describedby="ov-help" />
              <small id="ov-help" className="text-xs text-muted">Leave blank to use Monarch’s amount (e.g. enter the part not reimbursed by insurance).</small></label>
          )}
        </div>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={v.counted} onChange={(e) => setV({ ...v, counted: e.target.checked })} /> Count toward {options.find((o) => o.key === v.bucket)?.label ?? 'this deduction'}</label>
        <label className="field"><span>Notes</span><textarea rows={2} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} placeholder="Receipt location, acknowledgment received, reimbursement…" /></label>
        <FormError error={update.error ?? remove.error} />
        <div className="flex flex-wrap justify-between gap-2">
          {manual ? <button type="button" className="btn-ghost text-negative" disabled={remove.isPending} onClick={() => { if (window.confirm('Delete this item?')) remove.mutate(item, { onSuccess: onClose }); }}>Delete</button> : <span />}
          <div className="flex gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={update.isPending}>Save</button></div>
        </div>
      </form>
    </Dialog>
  );
}

function AddDialog({ year, bucket, options, onClose }: { year: number; bucket: string; options: Data['bucket_options']; onClose: () => void }) {
  const { create } = useItemMutations();
  const today = new Date().toISOString().slice(0, 10);
  const [v, setV] = useState({ bucket, posted_on: today.startsWith(String(year)) ? today : `${year}-12-31`, amount: '', merchant: '', description: '', notes: '' });
  return (
    <Dialog open onClose={onClose} title="Add a deductible expense">
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); create.mutate({ ...v, description: v.description || null, notes: v.notes || null }, { onSuccess: onClose }); }}>
        <p className="text-sm text-muted">For spending Monarch doesn’t see — a cash or check gift, a bill paid from an unlinked account.</p>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <label className="field"><span>Deduction type</span><select value={v.bucket} onChange={(e) => setV({ ...v, bucket: e.target.value })}>{options.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}</select></label>
          <label className="field"><span>Date</span><input type="date" required value={v.posted_on} onChange={(e) => setV({ ...v, posted_on: e.target.value })} /></label>
          <label className="field"><span>Paid to</span><input required value={v.merchant} onChange={(e) => setV({ ...v, merchant: e.target.value })} /></label>
          <label className="field"><span>Amount</span><input inputMode="decimal" required value={v.amount} onChange={(e) => setV({ ...v, amount: e.target.value })} placeholder="0.00" /></label>
          <label className="field sm:col-span-2"><span>Description</span><input value={v.description} onChange={(e) => setV({ ...v, description: e.target.value })} /></label>
          <label className="field sm:col-span-2"><span>Notes</span><textarea rows={2} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} /></label>
        </div>
        <FormError error={create.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={create.isPending}>Add</button></div>
      </form>
    </Dialog>
  );
}

function BucketTiles({ buckets, value, onChange }: { buckets: Bucket[]; value: string; onChange: (k: string) => void }) {
  return (
    <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4" role="group" aria-label="Filter by deduction type">
      {buckets.map((b) => {
        const on = value === b.key;
        return (
          <button key={b.key} aria-pressed={on} onClick={() => onChange(on ? 'all' : b.key)}
            className={`rounded-xl border p-4 text-left transition ${on ? 'border-pine bg-pine/5 ring-1 ring-pine' : 'border-line bg-surface hover:border-ink-soft'}`}>
            <span className="block text-sm font-medium">{b.label}</span>
            <span className="mt-1 block text-2xl font-semibold"><Money value={b.total} /></span>
            <span className="mt-1 block text-xs text-muted">{b.count} item{b.count === 1 ? '' : 's'}{b.excluded - (b.sheltered ?? 0) > 0 ? ` · ${b.excluded - (b.sheltered ?? 0)} excluded` : ''}{b.sheltered ? ` · ${b.sheltered} in tax-advantaged accounts` : ''} · {b.form}</span>
            {b.forecast ? (
              <span className="mt-1 block text-xs">{b.forecast.source === 'document'
                ? <span className="text-warning">Forecast uses the approved {b.forecast.form}: {money(b.forecast.used)}</span>
                : Number(b.forecast.rest) > 0
                  ? <span className="text-positive">Forecast: {money(b.forecast.used)} ({money(b.forecast.rest)} expected for the rest of the year)</span>
                  : <span className="text-positive">In the tax forecast: {money(b.forecast.used)}</span>}</span>
            ) : b.feeds && <span className="mt-1 block text-xs">{b.override !== null ? <span className="text-warning">Forecast uses your entered {money(b.override)}</span> : <span className="text-positive">In the tax forecast</span>}</span>}
          </button>
        );
      })}
    </div>
  );
}

function ItemsTable({ d, bucket, onEdit }: { d: Data; bucket: string; onEdit: (i: Item) => void }) {
  const { update } = useItemMutations();
  const [search, setSearch] = useState('');
  const [show, setShow] = useState<'all' | 'included' | 'excluded' | 'edited'>('all');
  const [grouped, setGrouped] = useState(false);
  const label = (k: string) => d.bucket_options.find((o) => o.key === k)?.label ?? k;
  const rows = useMemo(() => d.items.filter((i) => (bucket === 'all' || i.bucket === bucket)
    && (show === 'all' || (show === 'edited' ? i.amount_override !== null || i.bucket_source === 'manual' || i.source === 'manual' || !!i.notes : i.status === show))
    && (!search || [i.merchant, i.description, i.category, i.account, i.notes].some((x) => x?.toLowerCase().includes(search.toLowerCase())))), [d.items, bucket, show, search]);
  const counted = rows.filter((i) => i.status === 'included' && !i.sheltered).reduce((s, i) => s + Number(i.effective), 0);
  const groups = useMemo(() => {
    const m = new Map<string, Item[]>();
    for (const i of rows) { const k = payee(i).toLowerCase(); m.set(k, [...(m.get(k) ?? []), i]); }
    return [...m.values()].sort((a, b) => b.reduce((s, i) => s + (i.status === 'included' ? Number(i.effective) : 0), 0) - a.reduce((s, i) => s + (i.status === 'included' ? Number(i.effective) : 0), 0));
  }, [rows]);
  const row = (i: Item) => (
    <tr key={i.id} className={i.status === 'excluded' || i.sheltered ? 'text-muted' : ''}>
      <td className="num whitespace-nowrap">{date(i.posted_on)}</td>
      <td>
        <span className={`font-medium ${i.status === 'excluded' ? 'line-through' : ''}`}>{payee(i)}</span>
        {i.sheltered && <span className="ml-2 rounded bg-sunken px-1.5 py-0.5 text-[11px]" title="Income inside retirement, HSA, 529 or education (child's) accounts is not taxed on your return when received">Tax-advantaged account · not counted</span>}
        {i.source === 'manual' && <span className="ml-2 rounded bg-sunken px-1.5 py-0.5 text-[11px]">Added by you</span>}
        {i.amount_override !== null && <span className="ml-2 rounded bg-sunken px-1.5 py-0.5 text-[11px]">Amount edited</span>}
        {i.bucket_source === 'manual' && i.source !== 'manual' && <span className="ml-2 rounded bg-sunken px-1.5 py-0.5 text-[11px]">Moved</span>}
        <span className="block text-xs text-muted">{[i.description !== i.merchant ? i.description : null, i.account, i.category].filter(Boolean).join(' · ')}</span>
        {i.notes && <span className="block text-xs italic text-ink-soft">{i.notes}</span>}
      </td>
      {bucket === 'all' && <td className="text-sm">{label(i.bucket)}</td>}
      <td className="text-right whitespace-nowrap">
        <Money value={i.effective} cents className={i.status === 'excluded' ? 'line-through' : ''} />
        {i.amount_override !== null && <span className="block text-xs text-muted">Monarch <Money value={i.amount} cents /></span>}
      </td>
      <td className="text-center">
        <input type="checkbox" checked={i.status === 'included' && !i.sheltered} disabled={update.isPending || i.sheltered} aria-label={`Count ${payee(i)} on ${date(i.posted_on)}`}
          onChange={(e) => update.mutate({ item: i, patch: { status: e.target.checked ? 'included' : 'excluded' } })} />
      </td>
      <td className="text-right whitespace-nowrap">
        <span className="inline-flex items-center gap-3">
          <button className="link text-xs" onClick={() => onEdit(i)}>Edit</button>
          <MonarchLink i={i} />
        </span>
      </td>
    </tr>
  );
  const cols = bucket === 'all' ? 6 : 5;
  return (
    <Card pad={false} title={bucket === 'all' ? 'All items' : label(bucket)}
      subtitle={bucket !== 'all' ? d.buckets.find((b) => b.key === bucket)?.note : `Every transaction kept for ${d.kind === 'income' ? 'income' : 'deductions'} this year. Untick to exclude; Edit to change the type, the amount that counts, or add notes.`}
      actions={<span className="text-right text-sm">Counted <strong><Money value={counted} cents /></strong><span className="block text-xs text-muted">{rows.length} shown</span></span>}>
      <div className="flex flex-wrap items-end gap-3 border-b border-line px-5 py-3">
        <label className="field min-w-56 flex-1"><span className="sr-only">Search</span><input type="search" placeholder="Search payee, account, category, notes" value={search} onChange={(e) => setSearch(e.target.value)} /></label>
        <label className="field"><span className="sr-only">Show</span>
          <select value={show} onChange={(e) => setShow(e.target.value as typeof show)}>
            <option value="all">All</option><option value="included">Counted</option><option value="excluded">Excluded</option><option value="edited">Edited or added</option>
          </select></label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={grouped} onChange={(e) => setGrouped(e.target.checked)} /> Group by payee</label>
      </div>
      {rows.length === 0 ? <p className="p-5 text-sm text-muted">Nothing matches.</p> : (
        <div className="table-wrap">
          <table className="data-table">
            <caption className="sr-only">Deductible items</caption>
            <thead><tr><th>Date</th><th>Payee</th>{bucket === 'all' && <th>Type</th>}<th className="text-right">Amount</th><th className="text-center">Counts</th><th><span className="sr-only">Actions</span></th></tr></thead>
            <tbody>
              {grouped ? groups.map((g) => (
                <Fragment key={payee(g[0]!)}>
                  <tr className="bg-sunken/50"><th scope="rowgroup" colSpan={cols - 3} className="text-left text-sm">{payee(g[0]!)} <span className="font-normal text-muted">· {g.length}</span></th>
                    <td className="text-right text-sm font-semibold"><Money value={g.reduce((s, i) => s + (i.status === 'included' ? Number(i.effective) : 0), 0)} cents /></td><td colSpan={2} /></tr>
                  {g.map(row)}
                </Fragment>
              )) : rows.map(row)}
            </tbody>
          </table>
        </div>
      )}
      <div className="px-5 pb-3"><FormError error={update.error} /></div>
    </Card>
  );
}

function CategoryMap({ d }: { d: Data }) {
  const [edits, setEdits] = useState<Record<string, string>>({});
  const save = useCommand<{ map: Record<string, string> }>('tax/deductions/category-map', 'PUT');
  if (!d.categories.length) return null;
  return (
    <details className="rounded-xl border border-line bg-surface">
      <summary className="cursor-pointer px-5 py-4 font-medium">Category rules <span className="font-normal text-muted">· which Monarch categories count ({d.categories.filter((c) => c.bucket).length} of {d.categories.length})</span></summary>
      <div className="border-t border-line p-5">
        <div className="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2 lg:grid-cols-3">
          {d.categories.map((c) => (
            <label key={c.name} className="flex items-center justify-between gap-3 text-sm">
              <span>{c.name}{c.overridden && <span className="ml-1 text-xs text-muted">(set by you)</span>}</span>
              <select value={edits[c.name] ?? c.bucket ?? 'none'} onChange={(e) => setEdits({ ...edits, [c.name]: e.target.value })}>
                <option value="none">{d.kind === 'income' ? 'Not income' : 'Not deductible'}</option>
                {d.bucket_options.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}
              </select>
            </label>
          ))}
        </div>
        <div className="mt-4 flex items-center gap-3">
          <button className="btn-primary" disabled={!Object.keys(edits).length || save.isPending} onClick={() => save.mutate({ map: edits }, { onSuccess: () => setEdits({}) })}>Save rules</button>
          <span className="text-xs text-muted">Newly included categories fill in from the past on the next sync.</span>
        </div>
        <FormError error={save.error} />
      </div>
    </details>
  );
}

function OnReturn({ r }: { r: Reductions }) {
  const { path } = useWorkspace();
  const deduction = r.parts.find((p) => p.key === 'deduction');
  const others = r.parts.filter((p) => p.key !== 'deduction');
  return (
    <Card title="How this reaches your return"
      subtitle={<>The <Link className="link" to={path('tax')}>Taxes &amp; Returns</Link> figure of <strong>{money(r.total)}</strong> in deductions &amp; exclusions is broader than this page:
        {' '}{others.map((p) => `${p.label.toLowerCase()} ${money(p.amount)}`).join(', ')}{others.length ? ', and ' : ''}the {r.deduction_type ?? 'standard'} deduction of {money(deduction?.amount)}.
        {' '}{r.deduction_type === 'itemized' ? 'This page feeds that itemized deduction.' : 'Spending here only matters if itemizing beats the standard deduction.'}</>}>
      <details>
        <summary className="cursor-pointer text-sm font-medium">Show the full breakdown</summary>
        <div className="mt-3"><ReductionsBreakdown r={r} compact /></div>
      </details>
    </Card>
  );
}

function QualifiedShare({ d }: { d: Data }) {
  const [v, setV] = useState('');
  const save = useCommand<{ share: number | null }>('tax/income/qualified-share', 'PUT');
  if (!d.qualified_share) return null;
  const [share, basis] = d.qualified_share;
  return (
    <Card title="Qualified dividends" subtitle="Qualified dividends are taxed at long-term capital-gain rates; the rest as ordinary income. Accounts don't report the split until the 1099-DIV, so the forecast uses this share.">
      <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate({ share: v.trim() === '' ? null : Number(v) / 100 }, { onSuccess: () => setV('') }); }}>
        <p className="text-sm">Using <strong>{pct(share, 0)}</strong> <span className="text-muted">({basis})</span></p>
        <label className="field w-32"><span>Qualified %</span><input inputMode="decimal" value={v} onChange={(e) => setV(e.target.value)} placeholder={String(Math.round(Number(share) * 100))} /></label>
        <button className="btn-secondary" disabled={save.isPending}>{v.trim() === '' ? 'Use last year’s 1099s' : 'Save'}</button>
      </form>
      <FormError error={save.error} />
    </Card>
  );
}

export default function TaxDeductions() {
  return <DeductionsPage kind="deduction" />;
}

export function DeductionsPage({ kind }: { kind: 'deduction' | 'income' }) {
  const { path } = useWorkspace();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [bucket, setBucket] = useState('all');
  const [editing, setEditing] = useState<Item | null>(null);
  const [adding, setAdding] = useState(false);
  const q = useWsQuery<Data>(['tax-deductions', kind, year], 'tax/deductions', { query: { year, kind } });
  const income = kind === 'income';
  return (
    <div className="space-y-6">
      <PageHeader title={income ? 'Investment & other income' : 'Deductions'}
        description={income
          ? 'Dividends, interest and other taxable income (prizes, awards, jury duty and the like) from your connected accounts. Only taxable accounts count — income inside retirement, HSA and 529 accounts is shown but left out. Until the 1099s arrive, these totals feed the tax forecast.'
          : 'Medical, charitable, child-care and other tax-relevant spending from Monarch, plus donated goods. Exclude, re-type or adjust any item here; fix the source in Monarch and sync to check.'}
        actions={<>
          <label className="field"><span className="sr-only">Year</span>
            <select value={year} onChange={(e) => setYear(Number(e.target.value))}>{[thisYear, thisYear - 1].map((y) => <option key={y} value={y}>{y}</option>)}</select></label>
          {income && <Link className="btn-secondary" to={path('portfolio?tab=income')}>Dividends by holding</Link>}
          <button className="btn-primary" onClick={() => setAdding(true)}>Add item</button>
        </>} />
      <TaxNav />
      <Query q={q}>
        {(d) => (
          <>
            <SyncBar conns={d.connections} />
            {d.on_return && <OnReturn r={d.on_return} />}
            {!d.tax_unit_id && <Notice>No tax return is set up for {d.year}; these totals are tracked but not yet used in a forecast.</Notice>}
            <BucketTiles buckets={d.buckets} value={bucket} onChange={setBucket} />
            {d.items.length === 0 ? (
              <Card><Empty title={income ? 'No dividend, interest or other income yet' : 'No deductible spending yet'} action={<Link className="btn-primary" to={path('integrations')}>Connections</Link>}>
                {income ? 'After the next sync, transactions categorized as dividends, interest or other income appear here. You can also add an item by hand.' : 'After the next sync, transactions in categories like Medical and Charity appear here.'}</Empty></Card>
            ) : (
              <ItemsTable d={d} bucket={bucket} onEdit={setEditing} />
            )}
            {income && <QualifiedShare d={d} />}
            {!income && <DonatedGoods year={d.year} />}
            <CategoryMap d={d} />
            <p className="text-xs text-muted">{income
              ? 'Dividend, interest and other-income totals feed the forecast only when no 1099-DIV / 1099-INT for the year is approved; for the current year, last year’s amounts for the remaining months are added. Capital gains from sales come from 1099-Bs and tax lots, not from here.'
              : 'Medical, cash charity, donated goods, NJ 529 and vehicle-registration totals feed the tax forecast unless you enter an amount on the tax unit (Other inputs), which takes precedence. Review items before filing.'}</p>
            {editing && <EditDialog item={editing} options={d.bucket_options} onClose={() => setEditing(null)} />}
            {adding && <AddDialog year={d.year} bucket={bucket === 'all' ? (income ? 'dividends' : 'charity') : bucket} options={d.bucket_options} onClose={() => setAdding(false)} />}
          </>
        )}
      </Query>
    </div>
  );
}

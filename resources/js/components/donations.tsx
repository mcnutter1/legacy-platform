import { useMemo, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, DecimalInput, Dialog, Empty, FormError, Money, Notice, Query } from './ui';
import { useScopes } from './resource';
import { date, money, today } from '../lib/format';

interface DonationItem { category: string; item: string; condition: string; quantity: number; unit_value: string; guide?: boolean }
interface Donation { id: string; scope_id: string; donated_on: string; charity_name: string; charity_address: string | null; items: DonationItem[]; total_value: string; acknowledgment: boolean;
  how_acquired: string | null; acquired_on: string | null; cost_basis: string | null; appraisal: boolean; notes: string | null; edit_version: number; checks: string[] }
interface Data { year: number; total: string; count: number; donations: Donation[]; flags: { code: string; level: string; message: string }[]; by_category: { category: string; value: string }[];
  guide: Record<string, Record<string, [number, number]>>; conditions: Record<string, string>; charities: string[]; method: string }

const guidePrice = (g: Data['guide'], cat: string, item: string, cond: string): number | null => {
  const r = g[cat]?.[item];
  if (!r) return null;
  return cond === 'poor' ? 0 : cond === 'like_new' ? r[1] : cond === 'very_good' ? (r[0] + r[1]) / 2 : r[0];
};

/** Non-cash gifts (Goodwill, Salvation Army drop-offs) valued item by item at thrift-store prices; feeds Schedule A line 12. */
export function DonatedGoods({ year }: { year: number }) {
  const q = useWsQuery<Data>(['tax-donations', year], 'tax/donations', { query: { year } });
  const [editing, setEditing] = useState<Donation | 'new' | null>(null);
  return (
    <Query q={q}>
      {(d) => (
        <Card title="Donated goods (non-cash)" pad={false}
          subtitle="Clothing, household items and furniture given to Goodwill and other charities, valued item by item at what they'd sell for in a thrift store. Feeds Schedule A line 12."
          actions={<><span className="self-center text-sm text-muted">{d.count} donation{d.count === 1 ? '' : 's'} · <Money value={d.total} cents /></span>
            <button className="btn-primary btn-sm" onClick={() => setEditing('new')}>Add donation</button></>}>
          {d.flags.length > 0 && <div className="space-y-2 px-5 pt-4">{d.flags.map((f) => <Notice key={f.code + f.message} tone={f.level === 'warning' ? 'warning' : 'info'}>{f.message}</Notice>)}</div>}
          {d.donations.length === 0 ? (
            <div className="card-pad"><Empty title="No donated goods recorded for this year" action={<button className="btn-primary" onClick={() => setEditing('new')}>Add a donation</button>}>
              Dropped off bags at Goodwill? List what was in them — the value guide suggests a fair price for each item and condition.</Empty></div>
          ) : (
            <div className="table-wrap">
              <table className="data-table">
                <caption className="sr-only">Donated goods for {year}</caption>
                <thead><tr><th>Date</th><th>Charity</th><th>Items</th><th className="text-right">Value</th><th>Records</th></tr></thead>
                <tbody>{d.donations.map((x) => (
                  <tr key={x.id} className="cursor-pointer hover:bg-sunken/50" onClick={() => setEditing(x)}>
                    <td className="num">{date(x.donated_on)}</td>
                    <td><button className="link text-left" onClick={(e) => { e.stopPropagation(); setEditing(x); }}>{x.charity_name}</button></td>
                    <td className="max-w-80 text-sm text-ink-soft"><span className="line-clamp-2">{x.items.map((i) => `${i.quantity} × ${i.item}`).join(', ')}</span></td>
                    <td className="text-right"><Money value={x.total_value} cents /></td>
                    <td className="text-sm">{x.checks.length ? <span className="badge bg-gold-tint text-warning" title={x.checks.join(' ')}>{x.checks.length} to do</span>
                      : <span className="badge bg-positive/10 text-positive">Complete</span>}</td>
                  </tr>
                ))}</tbody>
              </table>
            </div>
          )}
          <p className="px-5 py-3 text-xs text-muted">{d.method}</p>
          {editing && <DonationDialog d={d} donation={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
        </Card>
      )}
    </Query>
  );
}

function DonationDialog({ d, donation, onClose }: { d: Data; donation: Donation | null; onClose: () => void }) {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const { scopes } = useScopes('tax');
  const cats = Object.keys(d.guide);
  const [f, setF] = useState({
    donated_on: donation?.donated_on ?? today(), charity_name: donation?.charity_name ?? 'Goodwill', charity_address: donation?.charity_address ?? '',
    acknowledgment: donation?.acknowledgment ?? false, how_acquired: donation?.how_acquired ?? 'purchase', acquired_on: donation?.acquired_on ?? 'Various',
    cost_basis: donation?.cost_basis ?? '', appraisal: donation?.appraisal ?? false, notes: donation?.notes ?? '',
  });
  const [items, setItems] = useState<DonationItem[]>(donation?.items.length ? donation.items : [{ category: cats[0]!, item: Object.keys(d.guide[cats[0]!]!)[0]!, condition: 'good', quantity: 1, unit_value: String(guidePrice(d.guide, cats[0]!, Object.keys(d.guide[cats[0]!]!)[0]!, 'good') ?? 0) }]);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<unknown>(null);
  const total = useMemo(() => items.reduce((s, i) => s + i.quantity * (i.condition === 'poor' ? 0 : Number(i.unit_value) || 0), 0), [items]);
  const setItem = (k: number, patch: Partial<DonationItem>) => setItems(items.map((it, j) => {
    if (j !== k) return it;
    const next = { ...it, ...patch };
    // Picking a guide item or changing condition re-prices from the guide; a typed value is kept.
    if (('item' in patch || 'condition' in patch || 'category' in patch) && !('unit_value' in patch)) {
      const p = guidePrice(d.guide, next.category, next.item, next.condition);
      if (p != null) next.unit_value = String(p);
    }
    return next;
  }));
  const save = async () => {
    setBusy(true); setErr(null);
    try {
      const body = { ...f, cost_basis: f.cost_basis === '' ? null : f.cost_basis, scope_id: donation?.scope_id ?? scopes[0]?.id,
        items: items.map((i) => ({ category: i.category, item: i.item, condition: i.condition, quantity: i.quantity, unit_value: Number(i.unit_value || 0).toFixed(2) })) };
      if (donation) await api(ws(wsId, `tax/donations/${donation.id}`), { method: 'PUT', body, ifMatch: donation.edit_version });
      else await api(ws(wsId, 'tax/donations'), { body });
      await qc.invalidateQueries({ queryKey: [wsId] });
      onClose();
    } catch (e) { setErr(e); } finally { setBusy(false); }
  };
  const remove = async () => {
    if (!donation || !confirm('Remove this donation?')) return;
    setBusy(true);
    try { await api(ws(wsId, `tax/donations/${donation.id}/remove`), { body: {} }); await qc.invalidateQueries({ queryKey: [wsId] }); onClose(); } catch (e) { setErr(e); } finally { setBusy(false); }
  };
  return (
    <Dialog open onClose={onClose} title={donation ? `Donation to ${donation.charity_name}` : 'Add a donation'} wide>
      <form className="space-y-5" onSubmit={(e) => { e.preventDefault(); void save(); }}>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <label className="field"><span>Date donated</span><input type="date" required max={today()} value={f.donated_on} onChange={(e) => setF({ ...f, donated_on: e.target.value })} /></label>
          <label className="field sm:col-span-2"><span>Charity</span><input required list="charity-names" value={f.charity_name} onChange={(e) => setF({ ...f, charity_name: e.target.value })} />
            <datalist id="charity-names">{[...new Set(['Goodwill', 'The Salvation Army', 'Habitat for Humanity ReStore', ...d.charities])].map((c) => <option key={c} value={c} />)}</datalist></label>
        </div>
        <fieldset>
          <legend className="mb-2 text-sm font-medium">Items</legend>
          <ul className="space-y-3">{items.map((it, k) => {
            const inGuide = !!d.guide[it.category];
            const range = d.guide[it.category]?.[it.item];
            return (
              <li key={k} className="grid grid-cols-2 items-end gap-2 rounded-lg border border-line p-3 sm:grid-cols-[1.1fr_1.3fr_1fr_4.5rem_6rem_auto]">
                <label className="field"><span className="text-xs">Category</span>
                  <select value={inGuide ? it.category : 'Other'} onChange={(e) => {
                    const c = e.target.value;
                    setItem(k, c === 'Other' ? { category: 'Other', item: '' } : { category: c, item: Object.keys(d.guide[c]!)[0]! });
                  }}>{[...cats, 'Other'].map((c) => <option key={c}>{c}</option>)}</select></label>
                <label className="field"><span className="text-xs">Item{range ? <span className="ml-1 font-normal text-muted">guide {money(range[0], { cents: range[0] < 1 })}–{money(range[1])}</span> : null}</span>
                  {inGuide ? <select value={it.item} onChange={(e) => setItem(k, { item: e.target.value })}>{Object.keys(d.guide[it.category]!).map((n) => <option key={n}>{n}</option>)}</select>
                    : <input required placeholder="Describe the item" value={it.item} onChange={(e) => setItem(k, { item: e.target.value })} />}</label>
                <label className="field"><span className="text-xs">Condition</span>
                  <select value={it.condition} onChange={(e) => setItem(k, { condition: e.target.value })}>{Object.entries(d.conditions).map(([c, l]) => <option key={c} value={c}>{l}</option>)}</select></label>
                <label className="field"><span className="text-xs">Qty</span>
                  <input inputMode="numeric" className="text-right" value={it.quantity} onChange={(e) => setItem(k, { quantity: Math.max(1, Number(e.target.value.replace(/\D/g, '')) || 1) })} /></label>
                <label className="field"><span className="text-xs">Each ($)</span>
                  <DecimalInput className="text-right" value={Number(it.unit_value)} onChange={(v) => setItem(k, { unit_value: String(v ?? 0) })} /></label>
                <div className="flex items-center justify-end gap-2 pb-2">
                  <span className="num whitespace-nowrap text-sm font-medium"><Money value={it.condition === 'poor' ? 0 : it.quantity * (Number(it.unit_value) || 0)} cents /></span>
                  <button type="button" className="btn-ghost btn-sm" aria-label={`Remove ${it.item || 'item'}`} disabled={items.length === 1} onClick={() => setItems(items.filter((_, j) => j !== k))}>✕</button>
                </div>
              </li>
            );
          })}</ul>
          <div className="mt-2 flex items-center justify-between">
            <button type="button" className="btn-secondary btn-sm" onClick={() => {
              const last = items[items.length - 1]!;
              const cat = d.guide[last.category] ? last.category : cats[0]!;
              const item = Object.keys(d.guide[cat]!)[0]!;
              setItems([...items, { category: cat, item, condition: 'good', quantity: 1, unit_value: String(guidePrice(d.guide, cat, item, 'good') ?? 0) }]);
            }}>Add item</button>
            <span className="text-sm">Total fair market value <strong className="num ml-1">{money(total, { cents: true })}</strong></span>
          </div>
          {items.some((i) => i.condition === 'poor') && <p className="mt-2 text-xs text-warning">Worn or damaged clothing and household items aren't deductible (IRC 170(f)(16)); they count as $0.</p>}
        </fieldset>
        <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={f.acknowledgment} onChange={(e) => setF({ ...f, acknowledgment: e.target.checked })} />
          <span>I have a receipt from the charity (name, date and a description of the items){total >= 250 && <span className="block text-xs text-muted">Required for gifts of $250 or more, before you file.</span>}</span></label>
        {total > 500 && (
          <div className="grid grid-cols-1 gap-3 rounded-lg bg-sunken/60 p-3 sm:grid-cols-3">
            <p className="text-xs text-muted sm:col-span-3">Over $500, Form 8283 asks how you got the items, roughly when, and what you paid.</p>
            <label className="field"><span>How acquired</span><select value={f.how_acquired} onChange={(e) => setF({ ...f, how_acquired: e.target.value })}>
              <option value="purchase">Purchased</option><option value="gift">Gift</option><option value="inheritance">Inheritance</option><option value="exchange">Exchange</option></select></label>
            <label className="field"><span>When acquired</span><input value={f.acquired_on} maxLength={24} placeholder="Various" onChange={(e) => setF({ ...f, acquired_on: e.target.value })} /></label>
            <label className="field"><span>Approximate cost</span><DecimalInput value={f.cost_basis === '' ? null : Number(f.cost_basis)} onChange={(v) => setF({ ...f, cost_basis: v == null ? '' : v.toFixed(2) })} /></label>
            {total > 5000 && <label className="flex items-start gap-2 text-sm sm:col-span-3"><input type="checkbox" checked={f.appraisal} onChange={(e) => setF({ ...f, appraisal: e.target.checked })} />
              <span>A qualified appraisal was obtained (required over $5,000 for similar items; Form 8283 Section B)</span></label>}
          </div>
        )}
        <label className="field"><span>Notes</span><textarea rows={2} value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} placeholder="e.g. 3 bags of clothes, receipt photo in the Vault" /></label>
        <FormError error={err} />
        <div className="flex items-center justify-between gap-2 border-t border-line pt-4">
          {donation ? <button type="button" className="btn-danger btn-sm" disabled={busy} onClick={() => void remove()}>Remove</button> : <span />}
          <div className="flex gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
            <button className="btn-primary" disabled={busy || !items.length}>{busy ? 'Saving…' : `Save · ${money(total, { cents: true })}`}</button></div>
        </div>
      </form>
    </Dialog>
  );
}

import { useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router';
import { useCommand, useResourceList } from '../api/hooks';
import type { AnyRecord } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, FormError, Notice, StatusBadge } from './ui';
import { useScopes } from './resource';
import { LookupForm, LookupResults, type LookupResult } from './property';
import { analyze, withDefaults, type Assumptions, type Use } from '../lib/purchase';
import { humanize, money, pct } from '../lib/format';

export const USES: [Use, string][] = [['personal', 'Primary home'], ['second_home', 'Second home'], ['long_term_rental', 'Long-term rental'], ['short_term_rental', 'Short-term rental'], ['mixed', 'Part personal, part rental']];
export const useLabel = (u: string) => USES.find(([k]) => k === u)?.[1] ?? humanize(u);
export const STATUSES: [string, string][] = [['exploring', 'Exploring'], ['offer', 'Offer made'], ['under_contract', 'Under contract'], ['passed', 'Passed'], ['purchased', 'Purchased']];

export type ScenarioRow = AnyRecord & {
  id: string; name: string; status: string; use: Use; price: string | null; city: string | null; state: string | null; address_line: string | null; assumptions: Partial<Assumptions> | null;
  estimated_value: string | null; last_sale_price: string | null; annual_property_tax: string | null; assessed_land: string | null; assessed_total: string | null; edit_version: number;
};

export const assumptionsOf = (s: ScenarioRow) => withDefaults(s.assumptions, s);

/** Real estate: potential purchases being modeled, each with its headline numbers. */
export function ScenarioSection() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const q = useResourceList('property_scenarios', { limit: 50 });
  const [adding, setAdding] = useState(false);
  const rows = (q.data?.data ?? []) as ScenarioRow[];
  return (
    <Card title="Purchase scenarios" subtitle="Homes and rentals you're considering: financing, costs, rental income and returns. Modeled only; they don't count in net worth."
      actions={<button className="btn-primary btn-sm" onClick={() => setAdding(true)}>Model a purchase</button>}>
      {rows.length === 0 ? (
        <div className="rounded-xl border border-dashed border-line p-6 text-center text-sm text-muted">
          <p>Look up an address to pull the tax records, then try down payments, rates, and long- or short-term rental income.</p>
          <button className="btn-secondary btn-sm mt-3" onClick={() => setAdding(true)}>Model a purchase</button>
        </div>
      ) : (
        <ul className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">{rows.map((s) => {
          const a = assumptionsOf(s);
          const r = analyze(a, s.use);
          const rental = s.use === 'long_term_rental' || s.use === 'short_term_rental' || s.use === 'mixed';
          const m = s.use === 'short_term_rental' ? r.str : r.ltr;
          return (
            <li key={s.id}>
              <Link to={path(`real-estate/scenarios/${s.id}`)} className="block h-full rounded-xl border border-line p-4 transition hover:border-pine/40 hover:shadow-sm">
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0"><p className="eyebrow truncate">{useLabel(s.use)}</p><p className="mt-1 truncate font-medium">{s.name}</p>
                    <p className="truncate text-xs text-muted">{[s.city, s.state].filter(Boolean).join(', ') || 'No address'}</p></div>
                  <StatusBadge status={s.status === 'exploring' ? 'draft' : s.status === 'passed' ? 'archived' : s.status === 'purchased' ? 'active' : 'pending'} label={STATUSES.find(([k]) => k === s.status)?.[1] ?? s.status} />
                </div>
                <p className="num mt-3 text-2xl font-semibold">{money(a.price, { compact: a.price >= 1e6 })}</p>
                <dl className="mt-2 grid grid-cols-2 gap-2 text-sm">
                  <div><dt className="text-xs text-muted">Cash to close</dt><dd className="num">{money(r.upfront.total, { compact: true })}</dd></div>
                  {rental ? <>
                    <div><dt className="text-xs text-muted">Cash flow / mo</dt><dd className={`num ${m.cash_flow >= 0 ? 'text-positive' : 'text-negative'}`}>{money(m.cash_flow / 12)}</dd></div>
                    <div><dt className="text-xs text-muted">Cap rate</dt><dd className="num">{m.cap_rate != null ? pct(m.cap_rate, 1) : '—'}</dd></div>
                    <div><dt className="text-xs text-muted">IRR ({a.hold_years} yr)</dt><dd className="num">{m.irr != null ? pct(m.irr, 1) : '—'}</dd></div>
                  </> : <>
                    <div><dt className="text-xs text-muted">Monthly cost</dt><dd className="num">{money(r.monthly_total)}</dd></div>
                    <div><dt className="text-xs text-muted">Payment (P&amp;I)</dt><dd className="num">{money(r.monthly.pi)}</dd></div>
                    <div><dt className="text-xs text-muted">Beats renting</dt><dd className="num">{r.break_even_year ? `after ${r.break_even_year} yr` : `not in ${a.hold_years} yr`}</dd></div>
                  </>}
                </dl>
              </Link>
            </li>
          );
        })}</ul>
      )}
      {adding && <NewScenarioDialog onClose={() => setAdding(false)} onCreated={(id) => nav(path(`real-estate/scenarios/${id}`))} />}
    </Card>
  );
}

/** Start a scenario: look up the address (or skip), then name it and choose how it would be used. */
export function NewScenarioDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (id: string) => void }) {
  const { scopes } = useScopes('real_estate');
  const [res, setRes] = useState<{ r: LookupResult; q: Record<string, string> } | null>(null);
  const [manual, setManual] = useState(false);
  const [pin, setPin] = useState<string | null>(null);
  const [v, setV] = useState({ name: '', use: 'personal' as Use, price: '', listing_url: '', scope_id: '' });
  const create = useCommand<Record<string, unknown>, { id: string }>('property-scenarios');
  const submit = (e: FormEvent) => {
    e.preventDefault();
    create.mutate({ ...(res?.q ?? {}), pin, name: v.name, use: v.use, price: v.price ? Number(v.price) : undefined, listing_url: v.listing_url || undefined, scope_id: v.scope_id || scopes[0]?.id },
      { onSuccess: (d) => onCreated(d.id) });
  };
  return (
    <Dialog open onClose={onClose} title="Model a purchase" wide>
      <div className="space-y-6">
        {!res && !manual && (
          <>
            <p className="text-sm text-ink-soft">Look up the address to bring in the tax parcel, assessment, last year's tax and last sale (New Jersey), plus value estimates where configured. Nothing is added to what you own.</p>
            <LookupForm onResult={(r, q) => { setRes({ r, q }); setPin(r.parcels.find((p) => p.match === 'exact' || p.match === 'likely')?.pin ?? r.parcels[0]?.pin ?? null);
              setV((x) => ({ ...x, name: x.name || r.address?.line || r.parcels[0]?.location || '', price: x.price || (r.valuations[0]?.value ? String(Math.round(Number(r.valuations[0].value))) : '') })); }} />
            <button className="link text-sm" onClick={() => setManual(true)}>Skip the lookup and enter details myself</button>
          </>
        )}
        {res && <LookupResults r={res.r} pin={pin} onPin={setPin} />}
        {(res || manual) && (
          <form onSubmit={submit} className="grid grid-cols-1 gap-3 border-t border-line pt-4 sm:grid-cols-2">
            <label className="field"><span>Name</span><input value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} required placeholder="12 Ocean Ave" /></label>
            <label className="field"><span>How you'd use it</span><select value={v.use} onChange={(e) => setV({ ...v, use: e.target.value as Use })}>{USES.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
            <label className="field"><span>Asking or offer price</span><input inputMode="decimal" value={v.price} onChange={(e) => setV({ ...v, price: e.target.value.replace(/[^0-9.]/g, '') })} placeholder={res?.r.valuations[0] ? 'Estimate used if blank' : ''} /></label>
            <label className="field"><span>Listing link (optional)</span><input type="url" value={v.listing_url} onChange={(e) => setV({ ...v, listing_url: e.target.value })} placeholder="https://" /></label>
            {scopes.length > 1 && <label className="field"><span>Privacy scope</span><select value={v.scope_id} onChange={(e) => setV({ ...v, scope_id: e.target.value })}>{scopes.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>}
            {res && !res.r.parcels.length && <div className="sm:col-span-2"><Notice tone="warning">No tax parcel matched; the scenario keeps the verified address and you can enter tax and size yourself.</Notice></div>}
            <div className="sm:col-span-2"><FormError error={create.error} /></div>
            <div className="flex justify-end gap-2 sm:col-span-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
              <button className="btn-primary" disabled={create.isPending || !v.name}>{create.isPending ? 'Creating…' : 'Create scenario'}</button></div>
          </form>
        )}
      </div>
    </Dialog>
  );
}

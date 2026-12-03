import { Link, useParams, useSearchParams } from 'react-router';
import { useResource, useTabCounts, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, KeyValue, Money, Notice, PageHeader, PrintButton, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { ResourceSection } from '../components/resource';
import { SubjectCoverage } from '../components/coverageMatrix';
import { DepreciationPanel } from '../components/depreciation';
import { RentalTaxPanel } from '../components/rentalTax';
import { ProfitAndLoss, change, type Pnl, type Rental } from '../components/business';
import { date, humanize, money, relative } from '../lib/format';

// Stay kinds that bring in rent (Stays & bookings) vs. the owner's own, maintenance and blocked nights (Use & participation).
export const RENTED = ['guest', 'family_main_home', 'family_fair_rent', 'below_fair_rent'];
export const UNRENTED = ['personal', 'family_free', 'donated', 'owner_maintenance', 'blocked'];

interface Detail extends Rental {
  address: string; prior: { rents: string; net: string; days: Record<string, number> };
  upcoming: { id: string; check_in: string; check_out: string; kind: string; channel: string | null; amount: string | null }[];
  pnl: Pnl & { depreciation: Record<string, string> };
}

const KIND: Record<string, string> = { rental_str: 'Short-term rental', rental_ltr: 'Long-term rental', mixed: 'Mixed use', second_home: 'Second home', commercial: 'Commercial' };

export default function RentalDetail() {
  const { id = '' } = useParams();
  const { path } = useWorkspace();
  const [params, setParams] = useSearchParams();
  const thisYear = new Date().getFullYear();
  const year = Number(params.get('year')) || thisYear;
  const tab = params.get('tab') ?? 'overview';
  const set = (k: string, v: string) => { const p = new URLSearchParams(params); p.set(k, v); setParams(p, { replace: true }); };
  const q = useWsQuery<Detail>(['rental', id, year], `rentals/${id}`, { query: { year } });
  const prop = useResource('properties', id);
  const counts = useTabCounts({ stays: { type: 'property_stays', filter: { property_id: id, kind: RENTED.join(',') } }, expenses: { type: 'property_expenses', filter: { property_id: id } } });
  return (
    <Query q={q}>{(r) => {
      const rental = r.days.rental ?? 0;
      const personal = r.days.personal ?? 0;
      const afterDep = Number(r.net) - Number(r.depreciation ?? 0);
      const growth = change(r.rents, r.prior.rents);
      const diff = r.connection?.reconciliation?.revenue_difference;
      const exp = Object.entries(r.expenses_by_category).filter(([, v]) => Number(v) !== 0);
      const years = [...new Set([thisYear, thisYear - 1, thisYear - 2, ...r.pnl.years])].sort((a, b) => b - a);
      const propertyLink = <Link className="link" to={path(`real-estate/${id}`)}>Property details ›</Link>;
      return (
        <div className="space-y-6">
          <PageHeader eyebrow={`Rental · ${KIND[r.kind] ?? humanize(r.kind)}`} title={r.name}
            description={<>{r.address ? `${r.address} · ` : ''}<Link className="link" to={path('businesses')}>All businesses & rentals</Link></>}
            actions={<>
              <label className="field"><span className="sr-only">Year</span>
                <select value={year} onChange={(e) => set('year', e.target.value)}>{years.map((y) => <option key={y} value={y}>{y}</option>)}</select></label>
              {r.connection && <StatusBadge status={r.connection.status} label={humanize(r.connection.status)} />}
              <Link className="btn-secondary btn-sm" to={path(`real-estate/${id}`)}>Property details</Link>
              <PrintButton subject="property" id={id} />
            </>} />
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Stat label={`Rents ${year}`} value={money(r.rents, { compact: true })} hint={growth != null ? `${growth >= 0 ? '+' : ''}${(growth * 100).toFixed(0)}% vs ${year - 1}` : `${r.guest_stays} guest stays`} />
            <Stat label="Net after depreciation" value={money(afterDep, { compact: true })} tone={afterDep < 0 ? 'negative' : 'neutral'} hint={`${money(r.net, { compact: true })} before depreciation`} />
            <Stat label="Rental / personal days" value={`${rental} / ${personal}`} hint={rental + personal ? `${((personal / (rental + personal)) * 100).toFixed(0)}% personal use` : undefined} />
            <Stat label="Average per rental night" value={rental ? money(Number(r.rents) / rental) : '—'} hint={`${r.guest_stays} guest stays`} />
          </div>
          <Tabs value={tab} onChange={(t) => set('tab', t)} tabs={[{ id: 'overview', label: 'Overview' }, { id: 'pnl', label: 'P&L' }, { id: 'taxes', label: 'Taxes' },
            { id: 'stays', label: 'Stays & bookings', count: counts.stays }, { id: 'use', label: 'Use & participation' },
            { id: 'expenses', label: 'Expenses', count: counts.expenses }, { id: 'depreciation', label: 'Depreciation' }, { id: 'insurance', label: 'Insurance' }]} />
          {r.undetermined > 0 && (tab === 'overview' || tab === 'taxes') && (
            <Notice tone="warning">{r.undetermined} expense{r.undetermined === 1 ? '' : 's'} (<Money value={r.undetermined_amount} cents />) need classifying as repair or improvement before the return is clean.{' '}
              <button className="link" onClick={() => set('tab', 'expenses')}>Classify them</button></Notice>
          )}
          {tab === 'overview' && (
            <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
              <Card title={`Activity, ${year}`} actions={<button className="btn-ghost btn-sm" onClick={() => set('tab', 'pnl')}>Open P&amp;L</button>}>
                <KeyValue items={[
                  ['Rents', <span key="r"><Money value={r.rents} cents /><span className="ml-2 text-xs text-muted">{year - 1}: <Money value={r.prior.rents} /></span></span>],
                  ['Platform fees', <Money key="f" value={r.platform_fees} cents />],
                  ['Operating expenses', <Money key="e" value={r.expenses} cents />],
                  ['Net before depreciation', <span key="n" className="font-semibold"><Money value={r.net} cents /><span className="ml-2 text-xs font-normal text-muted">{year - 1}: <Money value={r.prior.net} /></span></span>],
                  ['Improvements (capitalized)', <Money key="i" value={r.improvements} cents />],
                  ['Guest stays', String(r.guest_stays)],
                  ['Personal days', <span key="p">{personal}{r.days.owner_maintenance ? <span className="text-xs text-muted"> (+{r.days.owner_maintenance} maintenance)</span> : null}</span>],
                ]} />
                {r.connection?.reconciliation && (
                  <p className="mt-3 text-xs text-muted">PMS gross revenue <Money value={r.connection.reconciliation.pms_gross_revenue} cents />
                    {diff != null && diff !== '0.00' && diff !== '-0.00' ? <span className="text-warning"> · differs from Legacy by {diff}</span> : ' · matches'}</p>
                )}
              </Card>
              <Card title="Coming up" pad={false} actions={<button className="btn-ghost btn-sm" onClick={() => set('tab', 'stays')}>All stays</button>}>
                {r.upcoming.length ? <ul className="divide-y divide-line">{r.upcoming.map((s) => (
                  <li key={s.id} className="flex items-center justify-between gap-3 px-5 py-2.5">
                    <span>{date(s.check_in)} – {date(s.check_out)}<span className="block text-xs text-muted">{humanize(s.kind)}{s.channel ? ` · ${s.channel}` : ''}</span></span>
                    {s.amount != null && RENTED.includes(s.kind) ? <Money value={s.amount} cents /> : null}
                  </li>
                ))}</ul> : <p className="px-5 py-4 text-sm text-muted">No upcoming stays.</p>}
              </Card>
              <Card title="Source" subtitle={r.connection ? `${r.connection.label}${r.connection.last_success_at ? ` · synced ${relative(r.connection.last_success_at)}` : ''}` : 'Entered in Legacy'}>
                <p className="text-sm text-ink-soft">{r.connection
                  ? <>Bookings, owner stays and expenses come from the property-management system; reclassifications made here survive re-syncs. <Link className="link" to={`${path('integrations')}?open=${r.connection.id}`}>Manage connection</Link></>
                  : <>Add stays and expenses on the tabs above, or <Link className="link" to={path('integrations')}>connect a property-management system</Link>.</>}</p>
              </Card>
              <Card title="The property">
                <p className="text-sm text-ink-soft">Public records, owners, loans and equity, property taxes, valuations, insurance policies, key documents and files are kept with the property, not duplicated here.</p>
                <p className="mt-3">{propertyLink}</p>
              </Card>
            </div>
          )}
          {tab === 'pnl' && (
            <Card title={`Profit & loss · ${r.name}`}>
              <ProfitAndLoss pnl={r.pnl} name={r.name} grossLabel="Rents after platform fees" netLabel="Net before depreciation"
                empty="No stays or expenses recorded yet."
                note={`Rents by check-in date (rent, cleaning fees and kept damage deposits, less refunds); expenses by date incurred. Improvements are capitalized and left out; depreciation for ${year} is ${money(r.pnl.depreciation[String(year)] ?? r.depreciation ?? 0)}.`} />
            </Card>
          )}
          {tab === 'taxes' && (
            <div className="space-y-6">
              <Card title={`Schedule E view, ${year}`} subtitle="Before the vacation-home allocation, mortgage interest and passive-loss limits">
                <div className="table-wrap">
                  <table className="data-table">
                    <caption className="sr-only">Schedule E lines for {r.name}</caption>
                    <tbody>
                      <tr><th scope="row">Rents received</th><td className="text-right"><Money value={r.rents} cents /></td></tr>
                      {Number(r.platform_fees) !== 0 && <tr><th scope="row">Platform fees</th><td className="text-right"><Money value={r.platform_fees} cents /></td></tr>}
                      {exp.map(([k, v]) => <tr key={k}><th scope="row">{humanize(k)}</th><td className="text-right"><Money value={v} cents /></td></tr>)}
                      <tr><th scope="row">Net before depreciation &amp; limits</th><td className="text-right font-semibold"><Money value={r.net} cents /></td></tr>
                      <tr><th scope="row"><button className="link" onClick={() => set('tab', 'depreciation')}>Depreciation</button></th><td className="text-right"><Money value={-Number(r.depreciation ?? 0)} cents /></td></tr>
                      <tr><th scope="row">Net after depreciation, before limits</th><td className="text-right font-semibold"><Money value={afterDep} cents /></td></tr>
                    </tbody>
                  </table>
                </div>
              </Card>
              {prop.data && <RentalTaxPanel property={prop.data} />}
            </div>
          )}
          {tab === 'stays' && <ResourceSection type="property_stays" filter={{ property_id: id, kind: RENTED.join(',') }} defaults={{ kind: 'guest' }} noun="booking"
            description="Paid stays. Guests at fair rent and family renting it as their main home count as rental days; family paying fair rent and discounted stays are income but count as personal days. Your own use, maintenance and blocked nights are under Use & participation." />}
          {tab === 'use' && (
            <div className="space-y-6">
              <ResourceSection type="property_stays" filter={{ property_id: id, kind: UNRENTED.join(',') }} defaults={{ kind: 'personal' }} columns={['check_in', 'check_out', 'kind', 'cancelled']} title="Personal use, maintenance & blocked nights" noun="night range"
                description="Owner and family stays (including donated ones) are personal days. Nights spent working substantially full time on repairs and nights blocked off count as neither personal nor rental. Imported from the PMS where it's connected." />
              <ResourceSection type="property_use_logs" filter={{ property_id: id }} title="Participation log" description="Log participation hours with evidence. Material participation is evaluated separately from the vacation-home day tests." />
            </div>
          )}
          {tab === 'expenses' && <ResourceSection type="property_expenses" filter={{ property_id: id }} description="Classify each expense as a repair (deductible) or an improvement (capitalized). Undetermined items block a calculated tax status." />}
          {tab === 'depreciation' && (prop.data ? <DepreciationPanel property={prop.data} /> : null)}
          {tab === 'insurance' && (
            <div className="space-y-6">
              <SubjectCoverage sectionId="home" subject={{ type: 'property', id }} card />
              <p className="text-sm text-muted">Confirm the policy covers paying guests and lost rent (a home-sharing endorsement or landlord policy). Policies and coverage lines are on the <Link className="link" to={path(`real-estate/${id}?tab=insurance`)}>property's Insurance tab</Link>.</p>
            </div>
          )}
        </div>
      );
    }}</Query>
  );
}

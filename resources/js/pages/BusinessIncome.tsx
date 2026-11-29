import { useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { CardGrid, ResourceForm, ViewToggle, useMetaFor, useView } from '../components/resource';
import { SourceIcon } from '../components/sources';
import { Card, Dialog, Empty, KeyValue, Money, Notice, PageHeader, Query, Stat, StatusBadge } from '../components/ui';
import { SubjectCoverage } from '../components/coverageMatrix';
import { change, eligible, type Business } from '../components/business';
import { date, humanize, money, relative } from '../lib/format';

interface Conn { id: string; label: string; status: string; last_success_at: string | null }
interface Rental {
  property_id: string; name: string; kind: string; rents: string; platform_fees: string; expenses: string; improvements: string; undetermined: number; undetermined_amount: string;
  days: Record<string, number>; stays: number; guest_stays: number; expenses_by_category: Record<string, string>; net: string; depreciation?: string;
  connection: (Conn & { reconciliation: { pms_gross_revenue: string | null; revenue_difference: string | null } | null }) | null;
}
interface Data { year: number; businesses: Business[]; rentals: Rental[]; connections: { id: string; provider: string; label: string; status: string }[] }

const kindLabel = (b: Business) => (b.kind === 'llc' ? 'LLC' : humanize(b.kind ?? 'business'));

function Growth({ now, before }: { now: string; before?: string | null }) {
  const c = change(now, before);
  return c == null ? null : <span className={`text-xs ${c >= 0 ? 'text-positive' : 'text-negative'}`}>{c >= 0 ? '▲' : '▼'} {Math.abs(c * 100).toFixed(0)}%</span>;
}

function BusinessCard({ b, year }: { b: Business; year: number }) {
  const warn = b.status !== 'dissolved' ? eligible(b) : null;
  const dissolved = b.status === 'dissolved';
  return (
    <div className={dissolved ? 'opacity-70' : ''}>
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="eyebrow">{kindLabel(b)}{b.jurisdiction ? ` · ${b.jurisdiction}` : ''}{b.tax_classification ? ` · ${humanize(b.tax_classification).toLowerCase()}` : ''}</p>
          <p className="mt-1 flex items-center gap-2 truncate font-serif text-lg">{b.connection && <SourceIcon provider="invoices" size={18} />}{b.name}</p>
        </div>
        {b.status && <StatusBadge status={b.status} />}
      </div>
      {b.lines > 0 || Number(b.book.income) ? (
        <dl className="mt-3 grid grid-cols-2 gap-3 text-sm">
          <div><dt className="text-xs text-muted">Revenue {year}</dt><dd className="num font-semibold"><Money value={b.book.income} /> <Growth now={b.book.income} before={b.prior_book?.income} /></dd></div>
          <div><dt className="text-xs text-muted">Net profit</dt><dd className={`num font-semibold ${Number(b.book.net) < 0 ? 'text-negative' : ''}`}><Money value={b.book.net} /></dd></div>
        </dl>
      ) : <p className="mt-3 text-sm text-muted">{dissolved ? 'Dissolved' : 'No books'} in {year}.</p>}
      <p className="mt-2 text-xs text-muted">
        {b.connection ? `${b.connection.label}${b.connection.last_success_at ? ` · synced ${relative(b.connection.last_success_at)}` : ''}` : dissolved ? 'Historical records' : 'No books connected'}
      </p>
      {b.next_filing && <p className={`mt-1 text-xs ${b.next_filing.overdue ? 'text-negative' : 'text-ink-soft'}`}>Next filing: {b.next_filing.title} · {date(b.next_filing.due_on)}</p>}
      {(warn || b.schedule_c.unmapped > 0) && <p className="mt-1 text-xs text-warning">{warn ?? `${b.schedule_c.unmapped} account(s) need a Schedule C line`}</p>}
    </div>
  );
}

function BusinessesTable({ rows, year, open }: { rows: Business[]; year: number; open: (b: Business) => void }) {
  return (
    <div className="table-wrap">
      <table className="data-table">
        <caption className="sr-only">Businesses with revenue and net profit for {year}</caption>
        <thead><tr><th>Business</th><th>Status</th><th className="text-right">Revenue</th><th className="text-right">Costs</th><th className="text-right">Net profit</th>
          <th className="text-right">{year - 1} net</th><th className="text-right">Schedule C net</th><th>Next filing</th></tr></thead>
        <tbody>{rows.map((b) => (
          <tr key={b.entity_id} className="cursor-pointer hover:bg-sunken/40" onClick={() => open(b)}>
            <td><button type="button" className="link text-left" onClick={(e) => { e.stopPropagation(); open(b); }}>{b.name}</button><span className="block text-xs text-muted">{kindLabel(b)}{b.jurisdiction ? ` · ${b.jurisdiction}` : ''}</span></td>
            <td>{b.status ? <StatusBadge status={b.status} /> : '—'}</td>
            <td className="text-right"><Money value={b.book.income} cents /></td>
            <td className="text-right"><Money value={Number(b.book.cogs) + Number(b.book.expense)} cents /></td>
            <td className="text-right font-semibold"><Money value={b.book.net} cents /></td>
            <td className="text-right">{b.prior_book ? <Money value={b.prior_book.net} cents /> : '—'}</td>
            <td className="text-right"><Money value={b.schedule_c.net} cents /></td>
            <td className="text-xs">{b.next_filing ? <span className={b.next_filing.overdue ? 'text-negative' : ''}>{b.next_filing.title} · {date(b.next_filing.due_on)}</span> : '—'}</td>
          </tr>
        ))}</tbody>
      </table>
    </div>
  );
}

function sum(rows: Rental[], f: (r: Rental) => number): number {
  return rows.reduce((a, r) => a + f(r), 0);
}

function RentalsTable({ rentals, year }: { rentals: Rental[]; year: number }) {
  const { path } = useWorkspace();
  return (
    <div className="table-wrap">
      <table className="data-table">
        <caption className="sr-only">Rental income, expenses and days by property for {year}</caption>
        <thead><tr><th>Property</th><th className="text-right">Rents</th><th className="text-right">Platform fees</th><th className="text-right">Expenses</th>
          <th className="text-right">Net</th><th className="text-right">Depreciation</th><th className="text-right">Rental days</th><th className="text-right">Personal days</th><th>Needs review</th></tr></thead>
        <tbody>
          {rentals.map((r) => (
            <tr key={r.property_id}>
              <td><Link className="link" to={path(`real-estate/${r.property_id}`)}>{r.name}</Link><span className="block text-xs text-muted">{humanize(r.kind)} · {r.stays} stays</span></td>
              <td className="text-right"><Money value={r.rents} cents /></td>
              <td className="text-right"><Money value={r.platform_fees} cents /></td>
              <td className="text-right"><Money value={r.expenses} cents /></td>
              <td className="text-right"><Money value={r.net} cents /></td>
              <td className="text-right"><Link className="hover:underline" to={path(`real-estate/${r.property_id}?tab=depreciation`)}><Money value={r.depreciation ?? 0} cents /></Link></td>
              <td className="num text-right">{r.days.rental}</td>
              <td className="num text-right">{r.days.personal}</td>
              <td className="text-xs">{r.undetermined > 0 ? <span className="text-warning">{r.undetermined} expense{r.undetermined === 1 ? '' : 's'}</span> : '—'}</td>
            </tr>
          ))}
          <tr>
            <th scope="row">All rentals</th>
            <td className="text-right font-semibold"><Money value={sum(rentals, (r) => Number(r.rents))} cents /></td>
            <td className="text-right font-semibold"><Money value={sum(rentals, (r) => Number(r.platform_fees))} cents /></td>
            <td className="text-right font-semibold"><Money value={sum(rentals, (r) => Number(r.expenses))} cents /></td>
            <td className="text-right font-semibold"><Money value={sum(rentals, (r) => Number(r.net))} cents /></td>
            <td className="text-right font-semibold"><Money value={sum(rentals, (r) => Number(r.depreciation ?? 0))} cents /></td>
            <td className="num text-right font-semibold">{sum(rentals, (r) => r.days.rental ?? 0)}</td>
            <td className="num text-right font-semibold">{sum(rentals, (r) => r.days.personal ?? 0)}</td>
            <td className="text-xs">{sum(rentals, (r) => r.undetermined) || '—'}</td>
          </tr>
        </tbody>
      </table>
    </div>
  );
}

function RentalCard({ r, year }: { r: Rental; year: number }) {
  const { path } = useWorkspace();
  const diff = r.connection?.reconciliation?.revenue_difference;
  const exp = Object.entries(r.expenses_by_category).filter(([, v]) => Number(v) !== 0);
  const rental = r.days.rental ?? 0;
  const personal = r.days.personal ?? 0;
  return (
    <Card title={<span className="flex items-center gap-2"><SourceIcon provider="property_manager" size={22} /><Link className="link" to={path(`real-estate/${r.property_id}`)}>{r.name}</Link></span>}
      subtitle={<>{humanize(r.kind)} · {r.stays} stays in {year}{r.connection?.last_success_at ? ` · synced ${relative(r.connection.last_success_at)}` : r.connection ? '' : ' · entered in Legacy'}</>}
      actions={r.connection ? <StatusBadge status={r.connection.status} label={humanize(r.connection.status)} /> : undefined}>
      {r.undetermined > 0 && <Notice tone="warning">{r.undetermined} expense{r.undetermined === 1 ? '' : 's'} (<Money value={r.undetermined_amount} cents />) need classifying as repair or improvement before the return is clean.</Notice>}
      <div className="mt-3 grid grid-cols-1 gap-6 md:grid-cols-2">
        <div>
          <h3 className="mb-2 text-sm font-semibold">Activity</h3>
          <KeyValue items={[
            ['Rents', <Money key="r" value={r.rents} cents />],
            ['Guest stays', String(r.guest_stays)],
            ['Rental days', String(rental)],
            ['Personal days', <span key="p">{personal}{r.days.owner_maintenance ? <span className="text-xs text-muted"> (+{r.days.owner_maintenance} maintenance)</span> : null}</span>],
            ['Average per rental night', rental ? <Money key="a" value={Number(r.rents) / rental} cents /> : '—'],
            ['Personal-use share', rental + personal ? `${((personal / (rental + personal)) * 100).toFixed(1)}%` : '—'],
            ['Improvements (capitalized)', <Money key="i" value={r.improvements} cents />],
          ]} />
          {r.connection?.reconciliation && (
            <p className="mt-2 text-xs text-muted">PMS gross revenue <Money value={r.connection.reconciliation.pms_gross_revenue} cents />
              {diff != null && diff !== '0.00' && diff !== '-0.00' ? <span className="text-warning"> · differs from Legacy by {diff}</span> : ' · matches'}</p>
          )}
        </div>
        <div>
          <h3 className="mb-2 text-sm font-semibold">Schedule E view</h3>
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">Schedule E lines for {r.name}</caption>
              <tbody>
                <tr><th scope="row">Rents received</th><td className="text-right"><Money value={r.rents} cents /></td></tr>
                {Number(r.platform_fees) !== 0 && <tr><th scope="row">Platform fees</th><td className="text-right"><Money value={r.platform_fees} cents /></td></tr>}
                {exp.map(([k, v]) => <tr key={k}><th scope="row">{humanize(k)}</th><td className="text-right"><Money value={v} cents /></td></tr>)}
                <tr><th scope="row">Net before depreciation &amp; limits</th><td className="text-right font-semibold"><Money value={r.net} cents /></td></tr>
                <tr><th scope="row"><Link className="link" to={path(`real-estate/${r.property_id}?tab=depreciation`)}>Depreciation</Link></th><td className="text-right"><Money value={-Number(r.depreciation ?? 0)} cents /></td></tr>
                <tr><th scope="row">Net after depreciation, before limits</th><td className="text-right font-semibold"><Money value={Number(r.net) - Number(r.depreciation ?? 0)} cents /></td></tr>
              </tbody>
            </table>
          </div>
          <p className="mt-2 text-xs text-muted">
            The vacation-home allocation (personal days), mortgage interest and passive-loss limits are applied in the tax calculation.{' '}
            {r.connection && <Link className="link" to={`${path('integrations')}?open=${r.connection.id}`}>Manage connection</Link>}
          </p>
        </div>
      </div>
      <SubjectCoverage sectionId="home" subject={{ type: 'property', id: r.property_id }} section />
    </Card>
  );
}

export default function BusinessIncome() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const thisYear = new Date().getFullYear();
  const [year, setYear] = useState(thisYear);
  const [view, setView] = useView('businesses', 'cards');
  const [adding, setAdding] = useState(false);
  const meta = useMetaFor('legal_entities');
  const q = useWsQuery<Data>(['business-and-rentals'], 'earnings/business-and-rentals', { query: { year } });
  const open = (b: Business) => nav(`${path(`businesses/${b.entity_id}`)}?year=${year}`);
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Earnings" title="Businesses & rentals"
        description="Your businesses with their books, filings and coverage, plus rental activity for the year. Open a business for its P&L, taxes, transactions, people, filings, insurance and documents."
        actions={<>
          <label className="field"><span className="sr-only">Tax year</span>
            <select value={year} onChange={(e) => setYear(Number(e.target.value))}>{[thisYear, thisYear - 1, thisYear - 2].map((y) => <option key={y} value={y}>{y}</option>)}</select></label>
          <Link className="btn-secondary" to={path('integrations')}>Manage connections</Link>
        </>} />
      <Query q={q}>
        {(d) => {
          const active = d.businesses.filter((b) => b.status !== 'dissolved');
          const total = (f: (b: Business) => string | undefined) => active.reduce((a, b) => a + Number(f(b) ?? 0), 0);
          const rentNet = d.rentals.reduce((a, r) => a + Number(r.net) - Number(r.depreciation ?? 0), 0);
          return (
          <>
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
              <Stat label="Active businesses" value={String(active.length)} hint={d.businesses.length > active.length ? `${d.businesses.length - active.length} dissolved` : undefined} />
              <Stat label={`Business revenue ${d.year}`} value={money(total((b) => b.book.income), { compact: true })} />
              <Stat label="Business net profit" value={money(total((b) => b.book.net), { compact: true })} tone={total((b) => b.book.net) < 0 ? 'negative' : 'neutral'}
                hint={active.some((b) => b.prior_book) ? `${d.year - 1}: ${money(total((b) => b.prior_book?.net), { compact: true })}` : undefined} />
              <Stat label="Rental net after depreciation" value={money(rentNet, { compact: true })} tone={rentNet < 0 ? 'negative' : 'neutral'} hint={`${d.rentals.length} propert${d.rentals.length === 1 ? 'y' : 'ies'}`} />
            </div>

            <section aria-labelledby="biz-h" className="space-y-4">
              <div className="flex items-center justify-between gap-3">
                <h2 id="biz-h" className="text-xl">Businesses</h2>
                {d.businesses.length > 0 && <ViewToggle label="Businesses view" view={view} onChange={setView} />}
              </div>
              {d.businesses.length === 0 ? (
                <Card><Empty title="No businesses yet" action={<button className="btn-primary" onClick={() => setAdding(true)}>Add business</button>}>
                  Add each LLC, corporation, partnership or sole proprietorship, then connect its books under Integrations.</Empty></Card>
              ) : view === 'cards' ? (
                <CardGrid items={d.businesses.map((b) => ({ ...b, id: b.entity_id }))} card={(b) => <BusinessCard b={b} year={d.year} />} onOpen={open}
                  openLabel={(b) => `Open ${b.name}`} onAdd={() => setAdding(true)} addLabel="Add business" />
              ) : (
                <Card pad={false}><BusinessesTable rows={d.businesses} year={d.year} open={open} /></Card>
              )}
            </section>

            <section aria-labelledby="rent-h" className="space-y-4">
              <h2 id="rent-h" className="text-xl">Rental properties</h2>
              {d.rentals.length === 0 ? (
                <Card><Empty title="No rental activity" action={<Link className="btn-primary" to={path('integrations')}>Connect Beach House PMS</Link>}>
                  Connect the property-management system to bring in bookings, owner stays and expenses, or add stays on the property page.</Empty></Card>
              ) : (
                <>
                  {d.rentals.length > 1 && (
                    <Card title="All rental properties" subtitle={`${d.rentals.length} properties · ${d.year}`} pad={false}>
                      <RentalsTable rentals={d.rentals} year={d.year} />
                    </Card>
                  )}
                  {d.rentals.map((r) => <RentalCard key={r.property_id} r={r} year={d.year} />)}
                </>
              )}
              <p className="text-xs text-muted">Rents include cleaning fees and kept damage deposits, net of refunds. Lodging taxes the PMS collected and remitted are not income. Reclassify family or donated stays on the property page; your changes survive re-syncs.</p>
            </section>
          </>
          );
        }}
      </Query>
      <Dialog open={adding} onClose={() => setAdding(false)} title="Add business" wide>
        {meta && <ResourceForm meta={meta} defaults={{ kind: 'llc', status: 'active' }} onSaved={(r) => { setAdding(false); nav(path(`businesses/${r.id}`)); }} onCancel={() => setAdding(false)} />}
      </Dialog>
    </div>
  );
}

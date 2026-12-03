import { useState } from 'react';
import { useNavigate } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Money, PageHeader, Query, Stat, StatusBadge } from '../components/ui';
import { CardLink, ResourceForm, useMetaFor } from '../components/resource';
import { AddPropertyDialog } from '../components/property';
import { NewScenarioDialog, ScenarioSection } from '../components/purchase';
import { ActionList, useActionItems } from '../components/actionItems';
import { KindBreakdown, LtvBar, OverviewList, useHoldings, type Column } from '../components/holdings';
import { date, humanize, money } from '../lib/format';
import { CardPhoto, Thumb } from '../components/media';

interface PropertyRow {
  id: string; name: string; kind: string; status: string; acquired_on: string | null; value: string | null; value_method: string; value_as_of: string | null; at_cost: boolean;
  cost: string | null; gain: string | null; debt: string | null; equity: string | null; ltv: string | null; loans: { id: string; name: string; balance: string | null; rate: string | null }[];
  city: string | null; state: string | null; annual_property_tax: string | null; year_built: number | null; living_area_sqft: number | null;
}

const KIND: Record<string, string> = { primary: 'Primary home', second_home: 'Second home', rental_ltr: 'Long-term rental', rental_str: 'Short-term rental', land: 'Land' };
const kindLabel = (k: string) => KIND[k] ?? humanize(k);
const signed = (v: string | null) => (v == null ? '—' : `${Number(v) >= 0 ? '+' : '−'}${money(Math.abs(Number(v)), { compact: true })}`);
const where = (p: PropertyRow) => [p.city, p.state].filter(Boolean).join(', ');

function PropertyCard({ p }: { p: PropertyRow }) {
  return (
    <>
      <CardPhoto type="properties" id={p.id} name={p.name} />
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0"><p className="eyebrow truncate">{kindLabel(p.kind)}</p><p className="mt-1 truncate font-medium" title={p.name}>{p.name}</p>
          <p className="truncate text-xs text-muted">{[where(p), p.year_built ? `built ${p.year_built}` : null, p.living_area_sqft ? `${Number(p.living_area_sqft).toLocaleString()} sq ft` : null].filter(Boolean).join(' · ') || '—'}</p></div>
        {p.status !== 'owned' && <StatusBadge status={p.status} />}
      </div>
      <p className="mt-3 text-2xl font-semibold num">{p.value != null ? money(p.value) : '—'}</p>
      <p className="text-xs text-muted">{p.value == null ? 'No value recorded' : p.at_cost ? 'At purchase price (no valuation)' : `Valued ${date(p.value_as_of)}`}
        {p.gain != null && <span className={Number(p.gain) >= 0 ? 'text-positive' : 'text-negative'}> · {signed(p.gain)} since purchase</span>}</p>
      <div className="mt-3 space-y-2 text-sm">
        <p className="flex justify-between gap-2"><span className="truncate text-ink-soft">{p.loans.length ? p.loans.map((l, i) => <span key={l.id}>{i > 0 && ', '}<CardLink to={`debts/${l.id}`}>{l.name}</CardLink></span>) : 'No mortgage'}</span>
          {p.loans.length > 0 && <span className="num shrink-0">−{money(p.debt, { compact: true })}</span>}</p>
        <LtvBar ltv={p.ltv} />
        <dl className="grid grid-cols-2 gap-2">
          <div><dt className="text-xs text-muted">Equity</dt><dd className="num font-medium">{p.equity != null ? money(p.equity) : '—'}</dd></div>
          <div><dt className="text-xs text-muted">Property tax / yr</dt><dd className="num">{p.annual_property_tax ? money(p.annual_property_tax) : '—'}</dd></div>
        </dl>
      </div>
    </>
  );
}

const COLUMNS: Column<PropertyRow>[] = [
  { label: 'Property', render: (p) => <span className="flex items-center gap-3"><Thumb type="properties" id={p.id} /><span className="min-w-0"><span className="font-medium">{p.name}</span><span className="block text-xs text-muted">{[kindLabel(p.kind), where(p)].filter(Boolean).join(' · ')}</span></span></span> },
  { label: 'Value', align: 'right', render: (p) => (p.value != null ? <><Money value={p.value} /><span className="block text-xs text-muted">{p.at_cost ? 'at cost' : date(p.value_as_of)}</span></> : '—') },
  { label: 'Purchase', align: 'right', render: (p) => (p.cost != null ? <><Money value={p.cost} /><span className="block text-xs text-muted">{date(p.acquired_on)}</span></> : '—') },
  { label: 'Mortgage', align: 'right', render: (p) => (p.debt && Number(p.debt) ? <Money value={p.debt} /> : '—') },
  { label: 'Equity', align: 'right', render: (p) => (p.equity != null ? <Money value={p.equity} /> : '—') },
  { label: 'LTV', align: 'right', render: (p) => (p.ltv != null ? `${Math.round(Number(p.ltv) * 100)}%` : '—') },
  { label: 'Tax / yr', align: 'right', render: (p) => (p.annual_property_tax ? <Money value={p.annual_property_tax} /> : '—') },
];

export default function RealEstate() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const q = useHoldings<PropertyRow>('property');
  const meta = useMetaFor('properties');
  const actions = useActionItems({ subject_type: 'property' });
  const [lookup, setLookup] = useState(false);
  const [manual, setManual] = useState(false);
  const [modeling, setModeling] = useState(false);
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Wealth" title="Real estate" description="Homes, rentals and land with value, mortgages and equity. Open a property for stays, expenses, taxes, insurance, documents and depreciation."
        actions={<><button className="btn-secondary" onClick={() => setModeling(true)}>Model a purchase</button><button className="btn-secondary" onClick={() => setManual(true)}>Add manually</button><button className="btn-primary" onClick={() => setLookup(true)}>Add by address lookup</button></>} />
      <Query q={q}>
        {(d) => {
          const t = d.totals;
          return (
            <>
              <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <Stat label="Total value" value={money(t.value as string)} hint={`${t.count} propert${t.count === 1 ? 'y' : 'ies'}${Number(t.at_cost) ? ` · ${t.at_cost} at purchase price` : ''}`} />
                <Stat label="Mortgages" value={t.debt != null ? money(t.debt as string) : '—'} />
                <Stat label="Equity" value={t.equity != null ? money(t.equity as string) : '—'} hint={t.equity != null && Number(t.value) ? `${Math.round((Number(t.equity) / Number(t.value)) * 100)}% of value` : undefined} />
                <Stat label="Property tax / yr" value={money(t.property_tax as string)} />
              </div>
              <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <KindBreakdown title="Value by use" items={d.by_kind} labels={KIND} />
                <Card title="Needs attention" subtitle="Tax installments, stale values and documents">
                  <ActionList items={actions.data ?? []} limit={6} empty={<p className="text-sm text-muted">Nothing due.</p>} />
                </Card>
              </div>
            </>
          );
        }}
      </Query>
      <OverviewList viewKey="properties-overview" title="Properties" q={q} active={(p) => p.status === 'owned'} card={(p) => <PropertyCard p={p} />} columns={COLUMNS}
        onOpen={(p) => nav(path(`real-estate/${p.id}`))} onAdd={() => setLookup(true)} addLabel="Add property" endedLabel="Show sold" />
      <ScenarioSection />
      {lookup && <AddPropertyDialog onClose={() => setLookup(false)} onCreated={(id) => nav(path(`real-estate/${id}`))} />}
      {modeling && <NewScenarioDialog onClose={() => setModeling(false)} onCreated={(id) => nav(path(`real-estate/scenarios/${id}`))} />}
      <Dialog open={manual} onClose={() => setManual(false)} title="Add property" wide>
        {meta && manual && <ResourceForm meta={meta} defaults={{ status: 'owned' }} onSaved={(r) => { setManual(false); nav(path(`real-estate/${r.id}`)); }} onCancel={() => setManual(false)} />}
      </Dialog>
    </div>
  );
}

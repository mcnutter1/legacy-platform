import { useState, type ReactNode } from 'react';
import { Link, Navigate, useParams, useSearchParams } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { RENTAL_KINDS } from '../components/business';
import { DepreciationPanel } from '../components/depreciation';
import { useResource } from '../api/hooks';
import { useMetaFor, ResourceForm, ResourceSection } from '../components/resource';
import { Card, Dialog, KeyValue, Notice, PageHeader, Query, Tabs } from '../components/ui';
import { date, humanize, money } from '../lib/format';
import { FinancingPanel, PublicRecordsPanel, ValuationsPanel } from '../components/property';
import { PropertyTaxesPanel, TitlePanel } from '../components/title';
import { CoveragePanel } from '../components/insurance';
import { SubjectCoverage } from '../components/coverageMatrix';
import { KeyDocumentsSection } from '../components/keyDocuments';
import { DocumentsSection } from '../components/documents';
import { RentalTaxPanel } from '../components/rentalTax';

// Stay kinds that bring in rent (Stays & bookings) vs. the owner's own, maintenance and blocked nights (Use & participation).
const RENTED = ['guest', 'family_main_home', 'family_fair_rent', 'below_fair_rent'];
const UNRENTED = ['personal', 'family_free', 'donated', 'owner_maintenance', 'blocked'];
const RENTAL_TABS: Record<string, string> = { stays: 'stays', use: 'use', expenses: 'expenses', depreciation: 'depreciation', tax: 'taxes' };

export default function PropertyDetail() {
  const { id = '' } = useParams();
  const { path } = useWorkspace();
  const q = useResource('properties', id);
  const meta = useMetaFor('properties');
  const [params] = useSearchParams();
  const [tab, setTab] = useState(params.get('tab') ?? 'records');
  const [edit, setEdit] = useState(false);
  return (
    <Query q={q}>
      {(p) => {
        const rental = RENTAL_KINDS.includes(String(p.kind));
        // Rental operations live on the rental page; old links to those tabs land there.
        if (rental && RENTAL_TABS[tab]) return <Navigate to={path(`businesses/rentals/${id}?tab=${RENTAL_TABS[tab]}`)} replace />;
        return (
        <div className="space-y-6">
          <PageHeader eyebrow={humanize(String(p.kind))} title={String(p.name)}
            description={[p.normalized_address ?? [p.city, p.state].filter(Boolean).join(', '), p.block ? `Block ${p.block} Lot ${p.lot ?? '—'}${p.qualifier ? ` Qual ${p.qualifier}` : ''}` : null].filter(Boolean).join(' · ')}
            actions={<>{rental && <Link className="btn-primary btn-sm" to={path(`businesses/rentals/${id}`)}>Rental activity &amp; P&amp;L</Link>}<button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button></>} />
          {rental && <Notice>Stays, personal use, rental expenses, depreciation and the rental tax treatment are on the <Link className="link" to={path(`businesses/rentals/${id}`)}>rental page</Link>.</Notice>}
          <Card>
            {(() => {
              const pair = (a: unknown, b: unknown) => `${money(a as string)} / ${money(b as string)}`;
              const items: [string, ReactNode][] = [['Acquired', date(p.acquired_on as string)], ['Purchase price', money(p.purchase_price as string)]];
              if (p.assessed_total) {
                items.push(['Assessed land / improvements', <>{pair(p.assessed_land, p.assessed_improvement)}<span className="block text-xs text-muted">{money(p.assessed_total as string)} total · public record</span></>]);
              }
              items.push(['Status', humanize(String(p.status))]);
              if (p.flood_zone || p.flood_risk) items.push(['Flood zone', [p.flood_zone ? `Zone ${String(p.flood_zone).toUpperCase()}` : null, p.flood_risk ? `${humanize(String(p.flood_risk))} risk` : null].filter(Boolean).join(' · ')]);
              return <KeyValue items={items} />;
            })()}
          </Card>
          <Tabs value={tab} onChange={setTab} tabs={[{ id: 'records', label: 'Public records' }, { id: 'key', label: 'Key documents' }, { id: 'documents', label: 'Documents' }, { id: 'taxes', label: 'Property taxes' }, { id: 'ownership', label: 'Owners' },
            { id: 'financing', label: 'Loans & equity' }, { id: 'insurance', label: 'Insurance' }, ...(rental ? [] : [{ id: 'stays', label: 'Stays & bookings' }, { id: 'use', label: 'Use & participation' }, { id: 'expenses', label: 'Expenses' },
            { id: 'depreciation', label: 'Depreciation' }]), { id: 'valuations', label: 'Valuations' }, ...(rental ? [] : [{ id: 'tax', label: 'Rental tax treatment' }])]} />
          {tab === 'taxes' && <PropertyTaxesPanel property={p} />}
          {tab === 'key' && <KeyDocumentsSection type="property_documents" parentId={id} scopeId={String(p.scope_id ?? '')} subjectKind={String(p.kind)}
            description="Deed, owner's title policy, closing disclosure, survey, elevation certificate, permits and warranties, each with its own numbers and dates. An elevation certificate's flood zone updates the property." />}
          {tab === 'documents' && <DocumentsSection subjectType="property" subjectId={id} scopeId={String(p.scope_id ?? '')} docType="deed" />}
          {tab === 'records' && <PublicRecordsPanel property={p} />}
          {tab === 'financing' && <FinancingPanel type="property" id={id} />}
          {tab === 'insurance' && (
            <div className="space-y-6">
              <SubjectCoverage sectionId="home" subject={{ type: 'property', id }} card />
              <CoveragePanel type="property" id={id} />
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
          {tab === 'depreciation' && <DepreciationPanel property={p} />}
          {tab === 'valuations' && <ValuationsPanel type="property" id={id} />}
          {tab === 'ownership' && <TitlePanel type="property" id={id} />}
          {tab === 'tax' && <RentalTaxPanel property={p} />}
          <Dialog open={edit} onClose={() => setEdit(false)} title="Edit property" wide>
            {meta && <ResourceForm meta={meta} record={p} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
        );
      }}
    </Query>
  );
}

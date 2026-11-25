import { useState } from 'react';
import { useParams, useSearchParams } from 'react-router';
import { DepreciationPanel } from '../components/depreciation';
import { useResource } from '../api/hooks';
import { useMetaFor, ResourceForm, ResourceSection } from '../components/resource';
import { Card, Dialog, KeyValue, PageHeader, Query, Tabs } from '../components/ui';
import { date, humanize, money } from '../lib/format';
import { FinancingPanel, PublicRecordsPanel, ValuationsPanel } from '../components/property';
import { PropertyTaxesPanel, TitlePanel } from '../components/title';
import { CoveragePanel } from '../components/insurance';
import { DocumentsSection } from '../components/documents';
import { RentalTaxPanel } from '../components/rentalTax';

export default function PropertyDetail() {
  const { id = '' } = useParams();
  const q = useResource('properties', id);
  const meta = useMetaFor('properties');
  const [params] = useSearchParams();
  const [tab, setTab] = useState(params.get('tab') ?? 'records');
  const [edit, setEdit] = useState(false);
  return (
    <Query q={q}>
      {(p) => (
        <div className="space-y-6">
          <PageHeader eyebrow={humanize(String(p.kind))} title={String(p.name)}
            description={[p.normalized_address ?? [p.city, p.state].filter(Boolean).join(', '), p.block ? `Block ${p.block} Lot ${p.lot ?? '—'}${p.qualifier ? ` Qual ${p.qualifier}` : ''}` : null].filter(Boolean).join(' · ')}
            actions={<button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button>} />
          <Card>
            <KeyValue items={[['Acquired', date(p.acquired_on as string)], ['Purchase price', money(p.purchase_price as string)], ['Land / building', `${money(p.land_value as string)} / ${money(p.building_value as string)}`],
              ['Placed in service', date(p.placed_in_service_on as string)], ['Recovery period', p.recovery_years ? `${p.recovery_years} years` : '—'], ['Status', humanize(String(p.status))]]} />
          </Card>
          <Tabs value={tab} onChange={setTab} tabs={[{ id: 'records', label: 'Public records' }, { id: 'documents', label: 'Documents' }, { id: 'taxes', label: 'Property taxes' }, { id: 'ownership', label: 'Owners' },
            { id: 'financing', label: 'Loans & equity' }, { id: 'insurance', label: 'Insurance' }, { id: 'stays', label: 'Stays & bookings' }, { id: 'use', label: 'Use & participation' }, { id: 'expenses', label: 'Expenses' },
            { id: 'depreciation', label: 'Depreciation' }, { id: 'valuations', label: 'Valuations' }, { id: 'tax', label: 'Rental tax treatment' }]} />
          {tab === 'taxes' && <PropertyTaxesPanel property={p} />}
          {tab === 'documents' && <DocumentsSection subjectType="property" subjectId={id} scopeId={String(p.scope_id ?? '')} docType="deed" />}
          {tab === 'records' && <PublicRecordsPanel property={p} />}
          {tab === 'financing' && <FinancingPanel type="property" id={id} />}
          {tab === 'insurance' && <CoveragePanel type="property" id={id} />}
          {tab === 'stays' && <ResourceSection type="property_stays" filter={{ property_id: id }} description="Guests at fair rent and family renting it as their main home count as rental days. You and family (even paying rent), donated stays and discounted stays count as personal days; their rent is still income. Availability alone never counts." />}
          {tab === 'use' && <ResourceSection type="property_use_logs" filter={{ property_id: id }} description="Log participation hours with evidence. Material participation is evaluated separately from the vacation-home day tests." />}
          {tab === 'expenses' && <ResourceSection type="property_expenses" filter={{ property_id: id }} description="Classify each expense as a repair (deductible) or an improvement (capitalized). Undetermined items block a calculated tax status." />}
          {tab === 'depreciation' && <DepreciationPanel property={p} />}
          {tab === 'valuations' && <ValuationsPanel type="property" id={id} />}
          {tab === 'ownership' && <TitlePanel type="property" id={id} />}
          {tab === 'tax' && <RentalTaxPanel property={p} />}
          <Dialog open={edit} onClose={() => setEdit(false)} title="Edit property" wide>
            {meta && <ResourceForm meta={meta} record={p} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
      )}
    </Query>
  );
}

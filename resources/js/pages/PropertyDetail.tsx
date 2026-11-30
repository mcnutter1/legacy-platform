import { useState, type ReactNode } from 'react';
import { Link, Navigate, useParams, useSearchParams } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { RENTAL_KINDS } from '../components/business';
import { useResource } from '../api/hooks';
import { useMetaFor, ResourceForm, ResourceSection } from '../components/resource';
import { Card, Dialog, KeyValue, Notice, PageHeader, Query, Tabs } from '../components/ui';
import { date, humanize, money } from '../lib/format';
import { CostBasisCard, FinancingPanel, PublicRecordsPanel, useCostBasis, ValuationsPanel } from '../components/property';
import { PropertyTaxesPanel, TitlePanel } from '../components/title';
import { CoveragePanel } from '../components/insurance';
import { SubjectCoverage } from '../components/coverageMatrix';
import { KeyDocumentsSection } from '../components/keyDocuments';
import { DocumentsSection } from '../components/documents';

const RENTAL_TABS: Record<string, string> = { stays: 'stays', use: 'use', expenses: 'expenses', depreciation: 'depreciation', tax: 'taxes' };
// Rental-only tabs; stale links on a non-rental property fall back to the first tab.
const RENTAL_ONLY = ['stays', 'use', 'tax'];

export default function PropertyDetail() {
  const { id = '' } = useParams();
  const { path } = useWorkspace();
  const q = useResource('properties', id);
  const meta = useMetaFor('properties');
  const [params] = useSearchParams();
  const [tab, setTab] = useState(params.get('tab') ?? 'records');
  const [edit, setEdit] = useState(false);
  const basis = useCostBasis(id);
  return (
    <Query q={q}>
      {(p) => {
        const rental = RENTAL_KINDS.includes(String(p.kind));
        // Rental operations live on the rental page; old links to those tabs land there.
        if (rental && RENTAL_TABS[tab]) return <Navigate to={path(`businesses/rentals/${id}?tab=${RENTAL_TABS[tab]}`)} replace />;
        const current = RENTAL_ONLY.includes(tab) ? 'records' : tab === 'depreciation' ? 'improvements' : tab;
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
              const b = basis.data;
              if (b?.adjusted_basis) {
                items.push(['Cost basis', <button key="b" type="button" className="text-left" onClick={() => setTab('improvements')}>{money(b.adjusted_basis)}
                  <span className="block text-xs text-muted">{money(b.purchase_price)} purchase{b.closing_costs ? ` + ${money(b.closing_costs)} closing` : ''} + {money(b.improvements)} improvements{Number(b.depreciation) > 0 ? ` − ${money(b.depreciation)} depreciation` : ''}</span></button>]);
              }
              if (p.assessed_total) {
                items.push(['Assessed land / improvements', <>{pair(p.assessed_land, p.assessed_improvement)}<span className="block text-xs text-muted">{money(p.assessed_total as string)} total · public record</span></>]);
              }
              items.push(['Status', humanize(String(p.status))]);
              if (p.flood_zone || p.flood_risk) items.push(['Flood zone', [p.flood_zone ? `Zone ${String(p.flood_zone).toUpperCase()}` : null, p.flood_risk ? `${humanize(String(p.flood_risk))} risk` : null].filter(Boolean).join(' · ')]);
              return <KeyValue items={items} />;
            })()}
          </Card>
          <Tabs value={current} onChange={setTab} tabs={[{ id: 'records', label: 'Public records' }, { id: 'key', label: 'Key documents' }, { id: 'documents', label: 'Documents' }, { id: 'taxes', label: 'Property taxes' }, { id: 'ownership', label: 'Owners' },
            { id: 'financing', label: 'Loans & equity' }, { id: 'insurance', label: 'Insurance' }, ...(rental ? [] : [{ id: 'expenses', label: 'Expenses' },
            { id: 'improvements', label: 'Improvements' }]), { id: 'valuations', label: 'Valuations' }]} />
          {current === 'taxes' && <PropertyTaxesPanel property={p} />}
          {current === 'key' && <KeyDocumentsSection type="property_documents" parentId={id} scopeId={String(p.scope_id ?? '')} subjectKind={String(p.kind)}
            description="Deed, owner's title policy, closing disclosure, survey, elevation certificate, permits and warranties, each with its own numbers and dates. An elevation certificate's flood zone updates the property." />}
          {current === 'documents' && <DocumentsSection subjectType="property" subjectId={id} scopeId={String(p.scope_id ?? '')} docType="deed" />}
          {current === 'records' && <PublicRecordsPanel property={p} />}
          {current === 'financing' && <FinancingPanel type="property" id={id} />}
          {current === 'insurance' && (
            <div className="space-y-6">
              <SubjectCoverage sectionId="home" subject={{ type: 'property', id }} card />
              <CoveragePanel type="property" id={id} />
            </div>
          )}
          {current === 'expenses' && <ResourceSection type="property_expenses" filter={{ property_id: id }} description="Classify each expense as a repair (deductible) or an improvement (capitalized). Undetermined items block a calculated tax status." />}
          {current === 'improvements' && (
            <div className="space-y-6">
              <CostBasisCard id={id} />
              <ResourceSection type="property_improvements" filter={{ property_id: id }} defaults={{ property_id: id, kind: 'building' }} title="Improvements" noun="improvement"
                groupBy="project" subtotal="cost" ungrouped="Not in a project"
                columns={['description', 'contractor_id', 'kind', 'placed_in_service_on', 'cost', 'disposed_on']}
                hidden={['property_id', 'recovery_years', 'method', 'bonus_eligible', 'bonus_pct', 'section_179', 'prior_depreciation', 'annual_amount']}
                description="Capital improvements (additions, renovations, new roof or systems) with the date completed, cost and the contractor or vendor. Group related work into a project (e.g. “Backyard” or “Kitchen”). They add to the cost basis, which lowers the taxable gain when the home is sold; repairs and upkeep do not." />
            </div>
          )}
          {current === 'valuations' && <ValuationsPanel type="property" id={id} />}
          {current === 'ownership' && <TitlePanel type="property" id={id} />}
          <Dialog open={edit} onClose={() => setEdit(false)} title="Edit property" wide>
            {meta && <ResourceForm meta={meta} record={p} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
        );
      }}
    </Query>
  );
}

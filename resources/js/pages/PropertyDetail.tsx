import { useState, type ReactNode } from 'react';
import { Link, Navigate, useParams, useSearchParams } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { RENTAL_KINDS } from '../components/business';
import { useResource, useTabCounts } from '../api/hooks';
import { useMetaFor, ResourceForm, ResourceSection } from '../components/resource';
import { Dialog, KeyValue, Notice, PrintButton, Query, Tabs } from '../components/ui';
import { date, humanize, money } from '../lib/format';
import { CostBasisCard, ImprovementsSection, PublicRecordsPanel, useCostBasis } from '../components/property';
import { Chip, SummaryCard, ValueEquityTab } from '../components/valueEquity';
import { PropertyTaxesPanel, TitlePanel, useTitle } from '../components/title';
import { CoveragePanel, useSubjectCoverage } from '../components/insurance';
import { SubjectCoverage } from '../components/coverageMatrix';
import { KeyDocumentsSection } from '../components/keyDocuments';
import { DocumentsSection, useLinkedDocs } from '../components/documents';
import { HomeSystemsPanel, isActiveSystem, useHomeInventory } from '../components/homeSystems';

const RENTAL_TABS: Record<string, string> = { stays: 'stays', use: 'use', expenses: 'expenses', depreciation: 'depreciation', tax: 'taxes' };
// Rental-only tabs; stale links on a non-rental property fall back to the first tab.
const RENTAL_ONLY = ['stays', 'use', 'tax'];

export default function PropertyDetail() {
  const { id = '' } = useParams();
  const { path } = useWorkspace();
  const q = useResource('properties', id);
  const meta = useMetaFor('properties');
  const [params] = useSearchParams();
  const [tab, setTab] = useState(params.get('tab') ?? 'value');
  const [edit, setEdit] = useState(false);
  const basis = useCostBasis(id);
  const docs = useLinkedDocs('property', id);
  const title = useTitle('property', id);
  const coverage = useSubjectCoverage('property', id);
  const systems = useHomeInventory(id);
  const counts = useTabCounts({ key: { type: 'property_documents', filter: { property_id: id } }, expenses: { type: 'property_expenses', filter: { property_id: id } },
    improvements: { type: 'property_improvements', filter: { property_id: id } }, documents: docs.data?.length, ownership: title.data?.owners.length,
    insurance: coverage.data?.visible ? coverage.data.policies.length : undefined, systems: systems.data?.systems.filter(isActiveSystem).length });
  return (
    <Query q={q}>
      {(p) => {
        const rental = RENTAL_KINDS.includes(String(p.kind));
        // Rental operations live on the rental page; old links to those tabs land there.
        if (rental && RENTAL_TABS[tab]) return <Navigate to={path(`businesses/rentals/${id}?tab=${RENTAL_TABS[tab]}`)} replace />;
        // Value & loans replaced the Loans & equity and Valuations tabs; old links land on it.
        const current = RENTAL_ONLY.includes(tab) ? 'records' : tab === 'depreciation' ? 'improvements' : tab === 'financing' || tab === 'valuations' ? 'value' : tab;
        return (
        <div className="space-y-6">
          <SummaryCard type="property" id={id} eyebrow={humanize(String(p.kind))} title={String(p.name)}
            subtitle={[p.normalized_address ?? [p.city, p.state].filter(Boolean).join(', '), p.block ? `Block ${p.block} Lot ${p.lot ?? '—'}${p.qualifier ? ` Qual ${p.qualifier}` : ''}` : null].filter(Boolean).join(' · ') || null}
            actions={<>{rental && <Link className="btn-primary btn-sm" to={path(`businesses/rentals/${id}`)}>Rental activity &amp; P&amp;L</Link>}<PrintButton subject="property" id={id} /><button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button></>}
            chips={<>{p.status && p.status !== 'owned' ? <Chip>{humanize(String(p.status))}</Chip> : <Chip>Owned</Chip>}{p.flood_zone ? <Chip>Flood zone {String(p.flood_zone).toUpperCase()}</Chip> : null}{p.year_built ? <Chip>Built {String(p.year_built)}</Chip> : null}</>}
            facts={(() => {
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
            })()} />
          {rental && <Notice>Stays, personal use, rental expenses, depreciation and the rental tax treatment are on the <Link className="link" to={path(`businesses/rentals/${id}`)}>rental page</Link>.</Notice>}
          <Tabs value={current} onChange={setTab} tabs={[{ id: 'value', label: 'Value & loans' }, { id: 'records', label: 'Public records' }, { id: 'key', label: 'Key documents', count: counts.key }, { id: 'documents', label: 'Documents', count: counts.documents },
            { id: 'taxes', label: 'Property taxes' }, { id: 'ownership', label: 'Owners', count: counts.ownership }, { id: 'insurance', label: 'Insurance', count: counts.insurance }, ...(rental ? [] : [{ id: 'expenses', label: 'Expenses', count: counts.expenses }]),
            { id: 'improvements', label: 'Improvements', count: counts.improvements }, { id: 'systems', label: 'Systems & fixtures', count: counts.systems }]} />
          {current === 'value' && <ValueEquityTab type="property" id={id} />}
          {current === 'systems' && <HomeSystemsPanel property={p} />}
          {current === 'taxes' && <PropertyTaxesPanel property={p} />}
          {current === 'key' && <KeyDocumentsSection type="property_documents" parentId={id} scopeId={String(p.scope_id ?? '')} subjectKind={String(p.kind)}
            description="Deed, owner's title policy, closing disclosure, survey, elevation certificate, permits and warranties, each with its own numbers and dates. An elevation certificate's flood zone updates the property." />}
          {current === 'documents' && <DocumentsSection subjectType="property" subjectId={id} scopeId={String(p.scope_id ?? '')} docType="deed" />}
          {current === 'records' && <PublicRecordsPanel property={p} />}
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
              {rental && <Notice>Each improvement is depreciated with the rental unless you turn it off; the schedule is on the rental's <Link className="link" to={path(`businesses/rentals/${id}?tab=depreciation`)}>Depreciation</Link> tab.</Notice>}
              <ImprovementsSection property={p} depreciation={rental} />
            </div>
          )}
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

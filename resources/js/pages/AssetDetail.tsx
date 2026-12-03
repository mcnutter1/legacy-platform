import { useState, type ReactNode } from 'react';
import { useParams, useSearchParams } from 'react-router';
import { useMeta, useResource } from '../api/hooks';
import { CellValue, ResourceForm, useMetaFor } from '../components/resource';
import { Card, Dialog, KeyValue, PageHeader, PrintButton, Query, Tabs } from '../components/ui';
import { FinancingPanel, ValuationsPanel } from '../components/property';
import { TitlePanel } from '../components/title';
import { CoveragePanel } from '../components/insurance';
import { DocumentsSection } from '../components/documents';
import { KeyDocumentsSection } from '../components/keyDocuments';
import { ActionList, useActionItems } from '../components/actionItems';
import { date, humanize, money } from '../lib/format';
import { RecordPhoto } from '../components/media';
import { AssetValuePanel } from '../components/assetValue';
import { AssetSpecsPanel } from '../components/assetSpecs';

/** Asset kinds with a specs tab, and what it is called for that kind. */
const SPEC_TAB: Record<string, string> = { vehicle: 'Specs & options', boat: 'Specs & equipment' };

export default function AssetDetail() {
  const { id = '' } = useParams();
  const q = useResource('assets', id);
  const meta = useMetaFor('assets');
  const [params] = useSearchParams();
  const [chosen, setTab] = useState<string | null>(params.get('tab'));
  // Kinds with specs open on that tab; the rest on key documents.
  const kind = String((q.data as { kind?: unknown } | undefined)?.kind ?? '');
  const tab = chosen ?? (SPEC_TAB[kind] ? 'specs' : 'key');
  const lists = useMeta().data?.options ?? {};
  const actions = useActionItems({ subject_type: 'asset', subject_id: id });
  const [edit, setEdit] = useState(false);
  return (
    <Query q={q}>
      {(a) => (
        <div className="space-y-6">
          <PageHeader eyebrow={humanize(String(a.kind))} title={String(a.name)}
            description={[a.model_year, a.make, a.model].filter(Boolean).join(' ') || undefined}
            actions={<><PrintButton subject="asset" id={id} /><button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button></>} />
          {['vehicle', 'boat', 'aircraft', 'trailer', 'art', 'collectible', 'jewelry', 'handbag', 'musical_instrument'].includes(String(a.kind)) && <RecordPhoto type="assets" id={id} name={String(a.name)} />}
          <Card>
            <KeyValue items={[['Acquired', date(a.acquired_on as string)], ['Cost', money(a.cost as string)],
              ...Object.entries(meta?.variants?.kinds[String(a.kind)] ?? {}).map(([f, label]): [string, ReactNode] => {
                const v = a[f as keyof typeof a] as unknown;
                const field = meta?.fields.find((x) => x.name === f);
                const type = field?.type;
                if (v === null || v === undefined || v === '') return [label, '—'];
                if ((a._redacted ?? []).includes(f)) return [label, '•••'];
                if (field && type === 'ref') return [label, <CellValue field={field} record={a} />];
                const list = meta?.fields.find((x) => x.name === f)?.options;
                const opt = list ? lists[list]?.find(([c]) => c === String(v))?.[1] : undefined;
                if (opt) return [label, opt];
                return [label, type === 'd' ? date(String(v)) : type === 'm' ? money(String(v)) : type === 'i' || type === 'pct' ? Number(v).toLocaleString() : String(v)];
              }),
              ['Status', humanize(String(a.status ?? '—'))]]} />
          </Card>
          <AssetValuePanel id={id} />
          {(actions.data ?? []).length > 0 && <Card title="Action items"><ActionList items={actions.data ?? []} /></Card>}
          <Tabs value={tab} onChange={setTab} tabs={[...(SPEC_TAB[String(a.kind)] ? [{ id: 'specs', label: SPEC_TAB[String(a.kind)]! }] : []),
            { id: 'key', label: 'Key documents' }, { id: 'documents', label: 'Documents' }, { id: 'financing', label: 'Loans & equity' }, { id: 'insurance', label: 'Insurance' }, { id: 'valuations', label: 'Valuations' }, { id: 'ownership', label: 'Owners' }]} />
          {tab === 'specs' && SPEC_TAB[String(a.kind)] && <AssetSpecsPanel id={id} title={SPEC_TAB[String(a.kind)]!} />}
          {tab === 'key' && <KeyDocumentsSection type="asset_documents" parentId={id} scopeId={String(a.scope_id ?? '')} subjectKind={String(a.kind)}
            description="Registration, title, inspection, appraisal and other documents with their own numbers and dates. A registration keeps the plate, state and expiry above current; renew it each year to keep the old one in its history." />}
          {tab === 'documents' && <DocumentsSection subjectType="asset" subjectId={id} scopeId={String(a.scope_id ?? '')} docType={a.kind === 'vehicle' || a.kind === 'boat' || a.kind === 'trailer' || a.kind === 'aircraft' ? 'title' : 'appraisal'} />}
          {tab === 'financing' && <FinancingPanel type="asset" id={id} />}
          {tab === 'insurance' && <CoveragePanel type="asset" id={id} />}
          {tab === 'valuations' && <ValuationsPanel type="asset" id={id} />}
          {tab === 'ownership' && <TitlePanel type="asset" id={id} />}
          <Dialog open={edit} onClose={() => setEdit(false)} title="Edit asset" wide>
            {meta && <ResourceForm meta={meta} record={a} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
      )}
    </Query>
  );
}

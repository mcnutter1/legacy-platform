import { useState } from 'react';
import { useNavigate } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { Card, Dialog, Money, PageHeader, Query, Stat, StatusBadge } from '../components/ui';
import { CardLink, ResourceForm, useMetaFor } from '../components/resource';
import { ActionList, useActionItems } from '../components/actionItems';
import { KindBreakdown, LtvBar, OverviewList, useHoldings, type Column } from '../components/holdings';
import { date, humanize, money } from '../lib/format';
import { CardPhoto, Thumb } from '../components/media';

interface AssetRow {
  id: string; name: string; kind: string; status: string; acquired_on: string | null; value: string | null; value_method: string; value_as_of: string | null; at_cost: boolean;
  cost: string | null; gain: string | null; debt: string | null; equity: string | null; ltv: string | null; loans: { id: string; name: string; balance: string | null }[];
  make: string | null; model: string | null; model_year: number | null; stored_at: { id: string; name: string } | null;
}

const signed = (v: string | null) => (v == null ? '—' : `${Number(v) >= 0 ? '+' : '−'}${money(Math.abs(Number(v)), { compact: true })}`);
const tone = (v: string | null) => (v == null ? '' : Number(v) >= 0 ? 'text-positive' : 'text-negative');
const describe = (a: AssetRow) => [a.model_year, a.make, a.model].filter(Boolean).join(' ');
const valued = (a: AssetRow) => (a.value == null ? 'No value recorded' : a.at_cost ? 'At cost (no valuation)' : `Valued ${date(a.value_as_of)}${a.value_method ? ` · ${a.value_method === 'model' ? 'AI estimate' : humanize(a.value_method)}` : ''}`);

function AssetCard({ a }: { a: AssetRow }) {
  return (
    <>
      <CardPhoto type="assets" id={a.id} name={a.name} />
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0"><p className="eyebrow truncate">{humanize(a.kind)}</p><p className="mt-1 truncate font-medium" title={a.name}>{a.name}</p>
          {describe(a) && <p className="truncate text-xs text-muted">{describe(a)}</p>}
          {a.stored_at && <p className="truncate text-xs text-muted">Stored at <CardLink to={`real-estate/${a.stored_at.id}`}>{a.stored_at.name}</CardLink></p>}</div>
        {a.status !== 'owned' && <StatusBadge status={a.status} />}
      </div>
      <p className="mt-3 text-2xl font-semibold num">{a.value != null ? money(a.value) : '—'}</p>
      <p className="text-xs text-muted">{valued(a)}</p>
      <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
        <div><dt className="text-xs text-muted">Cost</dt><dd className="num">{a.cost != null ? money(a.cost) : '—'}</dd></div>
        <div><dt className="text-xs text-muted">Gain</dt><dd className={`num ${tone(a.gain)}`}>{signed(a.gain)}</dd></div>
      </dl>
      {a.loans.length > 0 && (
        <div className="mt-3 space-y-2 text-sm">
          <p className="flex justify-between gap-2"><span className="truncate">{a.loans.map((l, i) => <span key={l.id}>{i > 0 && ', '}<CardLink to={`debts/${l.id}`}>{l.name}</CardLink></span>)}</span>
            <span className="num shrink-0">−{money(a.debt, { compact: true })}</span></p>
          <LtvBar ltv={a.ltv} />
          <p className="flex justify-between text-xs"><span className="text-muted">Equity</span><span className="num font-medium">{money(a.equity)}</span></p>
        </div>
      )}
    </>
  );
}

const COLUMNS: Column<AssetRow>[] = [
  { label: 'Asset', render: (a) => <span className="flex items-center gap-3"><Thumb type="assets" id={a.id} /><span className="min-w-0"><span className="font-medium">{a.name}</span><span className="block text-xs text-muted">{[humanize(a.kind), describe(a), a.stored_at ? `at ${a.stored_at.name}` : null].filter(Boolean).join(' · ')}</span></span></span> },
  { label: 'Value', align: 'right', render: (a) => (a.value != null ? <><Money value={a.value} /><span className="block text-xs text-muted">{a.at_cost ? 'at cost' : date(a.value_as_of)}</span></> : '—') },
  { label: 'Cost', align: 'right', render: (a) => (a.cost != null ? <Money value={a.cost} /> : '—') },
  { label: 'Gain', align: 'right', render: (a) => <span className={`num ${tone(a.gain)}`}>{signed(a.gain)}</span> },
  { label: 'Loan', align: 'right', render: (a) => (a.debt && Number(a.debt) ? <Money value={a.debt} /> : '—') },
  { label: 'Equity', align: 'right', render: (a) => (a.equity != null ? <Money value={a.equity} /> : '—') },
  { label: 'Status', render: (a) => <StatusBadge status={a.status} /> },
];

export default function Assets() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const q = useHoldings<AssetRow>('asset');
  const meta = useMetaFor('assets');
  const actions = useActionItems({ subject_type: 'asset' });
  const [adding, setAdding] = useState(false);
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Wealth" title="Personal & business assets" description="Vehicles, boats, jewelry, art, collectibles, business interests and private funds, with current value, loans and equity. Open an asset for its documents, financing, insurance and valuations." />
      <Query q={q}>
        {(d) => {
          const t = d.totals;
          return (
            <>
              <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <Stat label="Total value" value={money(t.value as string)} hint={`${t.count} asset${t.count === 1 ? '' : 's'}${Number(t.at_cost) ? ` · ${t.at_cost} at cost` : ''}${Number(t.unvalued) ? ` · ${t.unvalued} unvalued` : ''}`} />
                <Stat label="Loans against them" value={t.debt != null ? money(t.debt as string) : '—'} />
                <Stat label="Equity" value={t.equity != null ? money(t.equity as string) : '—'} />
                <Stat label="Gain over cost" value={signed(t.gain as string | null)} tone={t.gain == null ? 'neutral' : Number(t.gain) >= 0 ? 'positive' : 'negative'} hint="Assets with a valuation and a cost" />
              </div>
              <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <KindBreakdown title="Value by type" items={d.by_kind} />
                <Card title="Needs attention" subtitle="Registrations, missing values and documents">
                  <ActionList items={actions.data ?? []} limit={6} empty={<p className="text-sm text-muted">Nothing due.</p>} />
                </Card>
              </div>
            </>
          );
        }}
      </Query>
      <OverviewList viewKey="assets-overview" title="Assets" q={q} active={(a) => a.status === 'owned'} card={(a) => <AssetCard a={a} />} columns={COLUMNS}
        onOpen={(a) => nav(path(`assets/${a.id}`))} onAdd={() => setAdding(true)} addLabel="Add asset" endedLabel="Show sold or gifted" />
      <Dialog open={adding} onClose={() => setAdding(false)} title="Add asset" wide>
        {meta && adding && <ResourceForm meta={meta} defaults={{ status: 'owned' }} onSaved={(r) => { setAdding(false); nav(path(`assets/${r.id}`)); }} onCancel={() => setAdding(false)} />}
      </Dialog>
    </div>
  );
}

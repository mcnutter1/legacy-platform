import { useMemo, useState } from 'react';
import { useNavigate, useParams } from 'react-router';
import { securityPath } from '../components/investments';
import { useWorkspace } from '../app/workspace';
import { useResource, useResourceList, useTabCounts, useWsQuery } from '../api/hooks';
import { useMetaFor, ResourceForm, ResourceSection } from '../components/resource';
import { Card, Dialog, KeyValue, Money, Notice, PageHeader, Query, StatusBadge, Tabs } from '../components/ui';
import { DocumentsSection, useLinkedDocs } from '../components/documents';
import { ChartFrame, LineChart, color } from '../components/charts';
import { date, humanize, pct } from '../lib/format';
import { AccountSources } from '../components/sourcesPanel';
import { DuplicatesPanel, VisibilityButton, VisibilityNotice } from '../components/accountCuration';
import { TitlePanel, useTitle } from '../components/title';
import { recordSources, SourceIcons } from '../components/sources';
import { RecordMark } from '../components/media';

interface Perf { status: string; message?: string; start_value?: number; end_value?: number; net_flows?: number; time_weighted?: { cumulative: number; annualized: number | null }; money_weighted?: { irr_annualized: number }; explanation?: string }

function BalanceChart({ accountId }: { accountId: string }) {
  const q = useResourceList('balance_snapshots', { filter: { account_id: accountId }, limit: 500 });
  const pts = useMemo(() => {
    const by = new Map<string, number>();
    for (const s of q.data?.data ?? []) by.set(String(s.as_of).slice(0, 10), Number(s.balance));
    return [...by.entries()].sort(([a], [b]) => a.localeCompare(b));
  }, [q.data]);
  if (pts.length < 2) return null;
  return (
    <Card title="Balance history">
      <ChartFrame title="Balance" chart={<LineChart labels={pts.map(([d]) => d.slice(2))} series={[{ label: 'Balance', values: pts.map(([, v]) => v), color: color(0) }]} />}
        table={<table className="data-table"><tbody>{pts.map(([d, v]) => <tr key={d}><td className="num">{date(d)}</td><td className="text-right"><Money value={v} cents /></td></tr>)}</tbody></table>} />
    </Card>
  );
}

export default function AccountDetail() {
  const { id = '' } = useParams();
  const nav = useNavigate();
  const { path } = useWorkspace();
  const q = useResource('accounts', id);
  const meta = useMetaFor('accounts');
  const [tab, setTab] = useState('activity');
  const [edit, setEdit] = useState(false);
  const perf = useWsQuery<Perf>(['perf', id], `portfolio/performance/${id}`, { enabled: tab === 'performance' });
  const docs = useLinkedDocs('account', id);
  const title = useTitle('account', id);
  const byAccount = { account_id: id };
  const counts = useTabCounts({ activity: { type: 'transactions', filter: byAccount }, balances: { type: 'balance_snapshots', filter: byAccount }, holdings: { type: 'holdings', filter: byAccount },
    lots: { type: 'lots', filter: byAccount }, beneficiaries: { type: 'beneficiary_designations', filter: { subject_type: 'account', subject_id: id } }, ownership: title.data?.owners.length, documents: docs.data?.length });
  return (
    <Query q={q}>
      {(a) => (
        <div className="space-y-6">
          <PageHeader leading={<RecordMark type="accounts" id={String(a.id)} name={String(a.institution || a.name)} />} eyebrow={`${humanize(String(a.kind))} · ${a.institution ?? ''}`} title={String(a.name)}
            description={<span>Tax bucket: {humanize(String(a.tax_bucket))} · Liquidity: {humanize(String(a.liquidity))} {a.mask ? `· ••${a.mask}` : ''}</span>}
            actions={<><SourceIcons sources={recordSources(a)} size={22} /><StatusBadge status={String(a.status)} /><VisibilityButton account={a} /><button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button></>} />
          <VisibilityNotice account={a} />
          <Tabs value={tab} onChange={setTab} tabs={[{ id: 'activity', label: 'Transactions', count: counts.activity }, { id: 'balances', label: 'Balances', count: counts.balances }, { id: 'holdings', label: 'Holdings', count: counts.holdings },
            { id: 'sources', label: 'Sources & duplicates' },
            { id: 'lots', label: 'Tax lots', count: counts.lots }, { id: 'performance', label: 'Performance' }, { id: 'beneficiaries', label: 'Beneficiaries', count: counts.beneficiaries }, { id: 'ownership', label: 'Ownership', count: counts.ownership }, { id: 'documents', label: 'Documents', count: counts.documents }]} />
          {tab === 'documents' && <DocumentsSection subjectType="account" subjectId={id} scopeId={String(a.scope_id ?? '')} docType="statement" />}
          {tab === 'sources' && <><AccountSources accountId={id} /><DuplicatesPanel accountId={id} /></>}
          {tab === 'activity' && <ResourceSection type="transactions" filter={{ account_id: id }} />}
          {tab === 'balances' && <><BalanceChart accountId={id} /><ResourceSection type="balance_snapshots" filter={{ account_id: id }} description="Statement balances are the reconciliation anchor for imports." /></>}
          {tab === 'holdings' && <ResourceSection type="holdings" filter={{ account_id: id }} onOpen={(r) => nav(path(securityPath(String(r.instrument_id))))}
            description="Select a holding for its full drill-down: performance, lots, dividends and every account that holds it." />}
          {tab === 'lots' && <ResourceSection type="lots" filter={{ account_id: id }} description="Lot provenance is preserved; custodian statements take precedence in basis disputes." />}
          {tab === 'beneficiaries' && <ResourceSection type="beneficiary_designations" filter={{ subject_type: 'account', subject_id: id }} />}
          {tab === 'ownership' && <TitlePanel type="account" id={id} />}
          {tab === 'performance' && (
            <Card title="Performance (trailing 12 months)">
              <Query q={perf}>
                {(p) => p.status !== 'ok' ? <Notice tone="warning">{p.message}</Notice> : (
                  <div className="space-y-4">
                    <KeyValue items={[['Time-weighted return', pct(p.time_weighted?.cumulative)], ['Annualized (TWR)', pct(p.time_weighted?.annualized)],
                      ['Money-weighted (IRR)', pct(p.money_weighted?.irr_annualized)], ['Net contributions', String(p.net_flows)]]} />
                    <p className="text-xs text-muted">{p.explanation}</p>
                  </div>
                )}
              </Query>
            </Card>
          )}
          <Dialog open={edit} onClose={() => setEdit(false)} title="Edit account" wide>
            {meta && <ResourceForm meta={meta} record={a} onSaved={() => setEdit(false)} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
      )}
    </Query>
  );
}

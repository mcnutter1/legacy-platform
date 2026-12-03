import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
import { useResourceCount, useResourceList } from '../api/hooks';
import { Card, PageHeader, Query, StatusBadge, Tabs } from '../components/ui';
import { ActionDialog, ActionList, CATEGORY_LABEL, useActionItems, type ActionItem } from '../components/actionItems';
import { date, humanize, relative } from '../lib/format';

const GROUPS = [['now', 'Due now'], ['soon', 'Due soon'], ['info', 'Missing info'], ['snoozed', 'Snoozed'], ['done', 'Resolved']] as const;

/** Decisions already made on raised items (extractions, carryforwards, estate issues, proposals). */
function Resolved() {
  const q = useResourceList('review_items', { filter: { status: 'resolved,dismissed' }, limit: 100, full: 1 });
  return (
    <Query q={q}>
      {(p) => p.data.length === 0 ? <p className="text-sm text-muted">No decisions recorded yet.</p> : (
        <ul className="divide-y divide-line">{p.data.map((r) => (
          <li key={r.id} className="flex flex-wrap items-center justify-between gap-3 py-2.5 text-sm">
            <span className="min-w-0"><span className="block truncate font-medium">{String(r.title)}</span>
              <span className="block text-xs text-muted">{[humanize(String(r.domain)), humanize(String(r.kind)), r.resolved_at ? relative(String(r.resolved_at)) : date(String(r.updated_at)),
                (r.resolution as { note?: string } | null)?.note].filter(Boolean).join(' · ')}</span></span>
            <StatusBadge status={String(r.status)} />
          </li>
        ))}</ul>
      )}
    </Query>
  );
}

export default function ActionItems() {
  const q = useActionItems({ snoozed: true });
  const [params, setParams] = useSearchParams();
  const [tab, setTab] = useState<string>('now');
  const [cat, setCat] = useState<string>(params.get('category') ?? 'all');
  const [open, setOpen] = useState<ActionItem | null>(null);
  const wanted = params.get('item');
  const resolved = useResourceCount('review_items', { status: 'resolved,dismissed' });
  useEffect(() => {
    const hit = wanted ? q.data?.find((i) => i.key === wanted) : undefined;
    if (hit) {
      setOpen(hit);
      setTab(hit.snoozed_until ? 'snoozed' : hit.urgency);
    }
  }, [wanted, q.data]);
  const close = () => { setOpen(null); if (wanted) { const p = new URLSearchParams(params); p.delete('item'); setParams(p, { replace: true }); } };
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Overview" title="Action items"
        description="Renewals, expirations, payments, filings, decisions to review and missing information, worked out from your records. Open one to renew, upload the new scan, approve or mark it done, or snooze it. You're notified (and emailed, per your Settings) when an item becomes due now." />
      <Query q={q}>
        {(items) => {
          const active = items.filter((i) => !i.snoozed_until && (cat === 'all' || i.category === cat));
          const snoozed = items.filter((i) => i.snoozed_until && (cat === 'all' || i.category === cat));
          const count = (k: string) => (k === 'done' ? resolved.data : (k === 'snoozed' ? snoozed : active.filter((i) => i.urgency === k)).length);
          const rows = tab === 'snoozed' ? snoozed : active.filter((i) => i.urgency === tab);
          const inTab = (tab === 'snoozed' ? items.filter((i) => i.snoozed_until) : items.filter((i) => !i.snoozed_until && (tab === 'done' || i.urgency === tab)));
          const cats = Object.keys(CATEGORY_LABEL).filter((c) => items.some((i) => i.category === c));
          return (
            <>
              <Tabs value={tab} onChange={setTab} tabs={GROUPS.map(([k, l]) => ({ id: k, label: l, count: count(k) }))} />
              {tab !== 'done' && cats.length > 1 && (
                <div className="flex flex-wrap gap-2" role="group" aria-label="Category">
                  {[['all', 'All'] as const, ...cats.map((c) => [c, CATEGORY_LABEL[c]!] as const)].map(([k, l]) => {
                    const n = k === 'all' ? inTab.length : inTab.filter((i) => i.category === k).length;
                    return <button key={k} type="button" aria-pressed={cat === k} onClick={() => setCat(k)}
                      className={`rounded-full border px-3 py-1 text-xs ${cat === k ? 'border-pine bg-pine text-white' : 'border-line text-ink-soft hover:bg-sunken'}`}>{l}{n ? ` · ${n}` : ''}</button>;
                  })}
                </div>
              )}
              <Card>
                {tab === 'done' ? <Resolved /> : (
                  <ActionList items={rows} empty={tab === 'now' ? 'Nothing due in the next two weeks, overdue or waiting on a decision.' : tab === 'snoozed' ? 'Nothing snoozed.' : 'Nothing here.'} />
                )}
              </Card>
            </>
          );
        }}
      </Query>
      {open && <ActionDialog item={open} onClose={close} />}
    </div>
  );
}

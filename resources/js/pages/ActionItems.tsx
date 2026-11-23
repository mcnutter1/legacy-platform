import { useState } from 'react';
import { Card, PageHeader, Query, Tabs } from '../components/ui';
import { ActionList, useActionItems } from '../components/actionItems';

const GROUPS = [['now', 'Due now'], ['soon', 'Due soon'], ['info', 'Missing info'], ['snoozed', 'Snoozed']] as const;

export default function ActionItems() {
  const q = useActionItems({ snoozed: true });
  const [tab, setTab] = useState<string>('now');
  return (
    <div className="space-y-6">
      <PageHeader eyebrow="Overview" title="Action items"
        description="Renewals, expirations, payments, filings and missing information, worked out from your records. Open one to renew, upload the new scan or mark it done, or snooze it for a while." />
      <Query q={q}>
        {(items) => {
          const active = items.filter((i) => !i.snoozed_until);
          const rows = tab === 'snoozed' ? items.filter((i) => i.snoozed_until) : active.filter((i) => i.urgency === tab);
          return (
            <>
              <Tabs value={tab} onChange={setTab} tabs={GROUPS.map(([k, l]) => ({ id: k, label: l, count: (k === 'snoozed' ? items.filter((i) => i.snoozed_until) : active.filter((i) => i.urgency === k)).length || undefined }))} />
              <Card>
                <ActionList items={rows} empty={tab === 'now' ? 'Nothing due in the next two weeks or overdue.' : tab === 'snoozed' ? 'Nothing snoozed.' : 'Nothing here.'} />
              </Card>
            </>
          );
        }}
      </Query>
    </div>
  );
}

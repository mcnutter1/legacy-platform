import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Money, Query } from './ui';
import { date, money } from '../lib/format';

type State = 'paid' | 'partial' | 'upcoming' | 'due' | 'late' | 'missed' | 'no_data';
interface Month { month: string; due_on: string; expected: string; paid: string; payments: { paid_on: string; amount: string; source: string }[]; state: State }
export interface TrackedDebt {
  id: string; name: string; kind: string; lender: string | null; payee: string | null; payment_day: number; day_source: 'bank' | 'schedule' | 'assumed'; expected: string; bank_linked: boolean;
  last_paid: { paid_on: string; amount: string } | null; next: Month | null; months: Month[];
}

const STATE: Record<State, [string, string, string]> = {
  paid: ['Paid', '✓', 'bg-positive/10 text-positive'], partial: ['Partly paid', '½', 'bg-gold-tint text-warning'], upcoming: ['Upcoming', '·', 'bg-sunken text-ink-soft'],
  due: ['Due', '!', 'bg-info/10 text-info'], late: ['Late', '!', 'bg-gold-tint text-warning'], missed: ['Not found', '×', 'bg-negative/10 text-negative'], no_data: ['Before tracking', '–', 'bg-sunken text-muted'],
};
const SOURCE: Record<string, string> = { bank_transaction: 'bank', manual: 'entered', statement: 'statement', form_1098: 'Form 1098' };
const monthLabel = (m: string) => new Date(`${m}-15T00:00:00`).toLocaleDateString(undefined, { month: 'short', year: '2-digit' });

function Cell({ m }: { m: Month }) {
  const [label, icon, cls] = STATE[m.state];
  const title = m.payments.length ? m.payments.map((p) => `${date(p.paid_on)} ${money(p.amount, { cents: true })} (${SOURCE[p.source] ?? p.source})`).join(', ') : `${label} · due ${date(m.due_on)}`;
  return (
    <td className="text-center" title={title}>
      <span className={`badge ${cls}`}><span aria-hidden>{icon}</span><span className="sr-only">{label}</span>{m.payments.length > 0 && <span className="ml-1 num">{date(m.payments[m.payments.length - 1]!.paid_on).replace(/,? \d{4}$/, '')}</span>}</span>
    </td>
  );
}

function NextDue({ d }: { d: TrackedDebt }) {
  if (!d.next) return <span className="text-muted">—</span>;
  const [label] = STATE[d.next.state];
  return (
    <>
      <span className="num">{date(d.next.due_on)}</span> · <Money value={d.next.expected} cents />
      <span className={`block text-xs ${d.next.state === 'missed' || d.next.state === 'late' ? 'text-negative' : 'text-muted'}`}>{label}{Number(d.next.paid) > 0 ? ` · ${money(d.next.paid, { cents: true })} so far` : ''}</span>
    </>
  );
}

/** Month-by-month loan payments matched from the bank (Monarch) and statements, with the next payment projected. */
export function LoanPaymentTracker({ liabilityId }: { liabilityId?: string }) {
  const { path } = useWorkspace();
  const q = useWsQuery<{ debts: TrackedDebt[] }>(['debt-payments', liabilityId ?? 'all'], 'debts/payments', { query: liabilityId ? { liability_id: liabilityId } : {} });
  return (
    <Card title={liabilityId ? 'Payments by month' : 'Payment tracker'} pad={false}
      subtitle="Each bank payment (Monarch) or recorded payment is counted toward the nearest due date. Hover a month for the payments.">
      <Query q={q}>
        {(d) => d.debts.length === 0 ? <p className="p-5 text-sm text-muted">No debts with a monthly payment yet.</p> : (
          <div className="table-wrap">
            <table className="data-table">
              <caption className="sr-only">Loan payments by month</caption>
              <thead><tr>
                {!liabilityId && <th>Debt</th>}
                {d.debts[0]!.months.map((m) => <th key={m.month} className="text-center">{monthLabel(m.month)}</th>)}
                <th>Next payment</th><th className="text-right">Last paid</th>
              </tr></thead>
              <tbody>
                {d.debts.map((x) => (
                  <tr key={x.id}>
                    {!liabilityId && <td><Link className="link" to={path(`debts/${x.id}`)}>{x.name}</Link>
                      <span className="block text-xs text-muted">{x.payee ?? x.lender ?? '—'} · {x.day_source === 'bank' ? `paid around day ${x.payment_day}` : x.day_source === 'assumed' ? 'assumed due the 1st' : `due day ${x.payment_day}`}{!x.bank_linked && ' · no bank payments matched'}</span></td>}
                    {x.months.map((m) => <Cell key={m.month} m={m} />)}
                    <td><NextDue d={x} /></td>
                    <td className="text-right">{x.last_paid ? <><Money value={x.last_paid.amount} cents /><span className="block text-xs text-muted">{date(x.last_paid.paid_on)}</span></> : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <p className="px-5 pb-4 pt-2 text-xs text-muted">✓ paid · ½ partly paid · ! due or late · × no payment found after the grace period · – before payments were tracked. The expected amount is what is usually paid each month (escrow and second installments included).</p>
          </div>
        )}
      </Query>
    </Card>
  );
}

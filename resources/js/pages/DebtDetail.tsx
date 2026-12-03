import { useMemo, useState } from 'react';
import { Link, useParams } from 'react-router';
import { useResource, useResourceCount, useWsQuery } from '../api/hooks';
import { ResourceForm, ResourceSection, useMetaFor } from '../components/resource';
import { Card, Dialog, KeyValue, Money, Notice, PageHeader, Query, Stat, StatusBadge, Tabs } from '../components/ui';
import { DocumentsSection, useLinkedDocs } from '../components/documents';
import { LoanPaymentTracker } from '../components/loanTracker';
import { ChartFrame, LineChart, StackedBarChart, color } from '../components/charts';
import { useWorkspace } from '../app/workspace';
import { date, humanize, money, pct } from '../lib/format';
import { RecordMark } from '../components/media';

interface Row { due: string; payment: string; interest: string; principal: string; extra: string; balance: string; kind: 'history' | 'projected'; recorded?: boolean }
interface YearRow { year: number; interest: string; principal: string; payments: string; end_balance: string; kind: string }
interface Remaining { payoff_date: string | null; months: number; interest: string; payments?: string }
interface InterestYear { year: number; ytd: string; ytd_as_of: string | null; ytd_source: string; projected: string; method: string; note: string | null }
interface Form1098 { year: number; interest: string | null; schedule_interest: string | null; opening_principal: string | null; schedule_opening: string | null; year_end_balance: string | null; schedule_year_end: string | null; points: string | null; property_tax: string | null }
interface Detail {
  id: string; treatment: string; interest: InterestYear[]; forms_1098: Form1098[];
  schedule: null | {
    amortizing: boolean; note: string | null; balance: string; as_of: string; rate: string; payment: string | null; payment_source: string | null; escrow: string; total_payment: string | null;
    next: Row | null; opening_balance: string; history_from: string | null; interest_to_date: string; principal_to_date: string; paid_down: string | null;
    remaining: Remaining; with_extra: (Remaining & { extra_monthly: string; interest_saved: string; months_saved: number }) | null; years: YearRow[]; rows: Row[];
  };
}
interface Financing { subject: { name: string }; value: string | null; value_method: string; total_debt: string; equity: string | null; loan_to_value: string | null }

const TREATMENT: Record<string, string> = { schedule_a: 'Schedule A · home mortgage interest', schedule_e: 'Schedule E · rental expense', not_modeled: 'Deductible, not yet in the forecast', not_deductible: 'Not deductible' };
const METHOD: Record<string, string> = { actual: 'Actual', form_1098: 'Form 1098', schedule: 'Amortization schedule', ytd_plus_schedule: 'Year to date + schedule', ytd_plus_rate: 'Year to date + balance × rate', ytd_pace: 'Year-to-date pace', balance_rate: 'Balance × rate', none: 'Missing' };
const months = (n: number) => (n >= 12 ? `${Math.floor(n / 12)} yr${n % 12 ? ` ${n % 12} mo` : ''}` : `${n} mo`);

export default function DebtDetail() {
  const { id = '' } = useParams();
  const { path } = useWorkspace();
  const rec = useResource('liabilities', id);
  const meta = useMetaFor('liabilities');
  const [extra, setExtra] = useState('');
  const [applied, setApplied] = useState('');
  const q = useWsQuery<Detail>(['debt-detail', id, applied], `debts/${id}`, { query: applied ? { extra_monthly: applied } : {} });
  const l = rec.data;
  const collateral = l && (l.collateral_type === 'property' || l.collateral_type === 'asset') && l.collateral_id ? { type: String(l.collateral_type), id: String(l.collateral_id) } : null;
  const fin = useWsQuery<Financing>(['collateral', collateral?.type, collateral?.id], `collateral/${collateral?.type}/${collateral?.id}`, { enabled: !!collateral });
  const [tab, setTab] = useState('overview');
  const [edit, setEdit] = useState(false);
  const payments = useResourceCount('liability_payments', { liability_id: id });
  const docs = useLinkedDocs('liability', id);
  return (
    <Query q={rec}>
      {(l) => (
        <div className="space-y-6">
          <PageHeader leading={<RecordMark type="liabilities" id={String(l.id)} name={String(l.lender || l.name)} />} eyebrow={humanize(String(l.kind))} title={String(l.name)}
            description={<>{[l.lender, l.rate_type ? `${humanize(String(l.rate_type))} rate` : null].filter(Boolean).join(' · ')}
              {collateral && fin.data && <> · secured by <Link className="link" to={path(`${collateral.type === 'property' ? 'real-estate' : 'assets'}/${collateral.id}`)}>{fin.data.subject.name}</Link></>}</>}
            actions={<><Link className="btn-ghost btn-sm" to={path('debts')}>All debts</Link><button className="btn-secondary btn-sm" onClick={() => setEdit(true)}>Edit</button></>} />
          <Query q={q}>
            {(d) => {
              const s = d.schedule;
              const thisYear = d.interest.find((i) => i.year === new Date().getFullYear());
              return (
                <>
                  <div className="grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-6">
                    <Stat label="Balance" value={money(s?.balance ?? (l.current_balance as string))} hint={s ? `as of ${date(s.as_of)}` : undefined} />
                    <Stat label="Rate" value={l.interest_rate ? pct(String(l.interest_rate), 3) : '—'} hint={humanize(String(l.rate_type ?? ''))} />
                    <Stat label="Monthly payment" value={s?.total_payment ? money(s.total_payment, { cents: true }) : '—'}
                      hint={s?.payment ? `${money(s.payment, { cents: true })} P&I${Number(s.escrow) > 0 ? ` + ${money(s.escrow, { cents: true })} escrow` : ''}` : 'Not entered'} />
                    <Stat label="Payoff" value={s?.remaining.payoff_date ? date(s.remaining.payoff_date) : '—'} hint={s?.remaining.payoff_date ? `${months(s.remaining.months)} left` : 'Cannot project'} />
                    <Stat label="Interest to payoff" value={s?.remaining.payoff_date ? money(s.remaining.interest) : '—'} tone="negative" />
                    <Stat label={`Interest in ${thisYear?.year ?? ''}`} value={thisYear ? money(thisYear.projected) : '—'} hint={thisYear ? METHOD[thisYear.method] : undefined} />
                  </div>
                  {s?.note && <Notice tone="warning">{s.note}</Notice>}
                  <Tabs value={tab} onChange={setTab} tabs={[{ id: 'overview', label: 'Amortization' }, { id: 'schedule', label: 'Schedule' }, { id: 'interest', label: 'Interest & tax' },
                    { id: 'payments', label: 'Payments', count: payments.data }, { id: 'details', label: 'Loan terms' }, { id: 'documents', label: 'Documents', count: docs.data?.length }]} />
                  {tab === 'overview' && (s ? <Overview s={s} extra={extra} setExtra={setExtra} apply={() => setApplied(extra && Number(extra) > 0 ? extra : '')} fin={collateral ? fin.data : undefined} />
                    : <Notice>Enter the balance and interest rate to build an amortization schedule.</Notice>)}
                  {tab === 'schedule' && s && <ScheduleTables s={s} />}
                  {tab === 'interest' && <InterestTax d={d} />}
                </>
              );
            }}
          </Query>
          {tab === 'payments' && <LoanPaymentTracker liabilityId={id} />}
          {tab === 'payments' && <ResourceSection type="liability_payments" filter={{ liability_id: id }} defaults={{ liability_id: id }} hidden={['liability_id']}
            description="Recorded payments with their principal, interest and escrow split. Interest on payments dated after a statement’s year-to-date figure is added to it." />}
          {tab === 'documents' && <DocumentsSection subjectType="liability" subjectId={id} scopeId={String(l.scope_id ?? '')} docType="statement" />}
          {tab === 'details' && (
            <Card>
              <KeyValue items={[['Original principal', money(l.original_principal as string)], ['Originated', date(l.origination_on as string)], ['First payment', date(l.first_payment_on as string)],
                ['Term', l.term_months ? months(Number(l.term_months)) : '—'], ['Maturity', date(l.maturity_on as string)], ['Payment', `${money(l.payment_amount as string, { cents: true })} ${humanize(String(l.payment_frequency ?? ''))}`],
                ['Escrow', money(l.escrow_amount as string, { cents: true })], ['Compounding', humanize(String(l.compounding ?? '—'))], ['Balloon', money(l.balloon_amount as string)],
                ['Credit limit', money(l.credit_limit as string)], ['Interest deductibility', humanize(String(l.deductible_interest_kind ?? '—'))], ['Recourse', l.recourse ? 'Yes' : 'No'],
                ['Prepayment terms', String(l.prepayment_terms ?? '—')], ['Status', <StatusBadge key="s" status={String(l.status ?? 'active')} />]]} />
            </Card>
          )}
          <Dialog open={edit} onClose={() => setEdit(false)} title="Edit debt" wide>
            {meta && <ResourceForm meta={meta} record={l} onSaved={() => { setEdit(false); void q.refetch(); }} onCancel={() => setEdit(false)} />}
          </Dialog>
        </div>
      )}
    </Query>
  );
}

function Overview({ s, extra, setExtra, apply, fin }: { s: NonNullable<Detail['schedule']>; extra: string; setExtra: (v: string) => void; apply: () => void; fin?: Financing }) {
  const monthly = useMemo(() => {
    const step = s.rows.length > 240 ? 3 : 1;
    return s.rows.filter((_, i) => i % step === 0 || i === s.rows.length - 1);
  }, [s.rows]);
  const r = Number(s.rate) / 12;
  const n = s.next;
  const hist = s.years.filter((y) => y.kind !== 'projected');
  const recordedCount = s.rows.filter((x) => x.recorded).length;
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
        <Card title="Balance over time" subtitle={s.history_from ? `Rebuilt back to ${date(s.history_from)} from today’s balance${recordedCount ? ` using ${recordedCount} recorded payments; other months assume` : ', assuming'} each scheduled payment was made; projected forward to payoff.` : undefined}>
          <ChartFrame title="Remaining balance" summary={`Balance ${money(s.balance)} today, paid off ${date(s.remaining.payoff_date)}.`}
            chart={<LineChart labels={monthly.map((x) => x.due.slice(0, 7))} series={[
              { label: 'Balance (history)', values: monthly.map((x) => (x.kind === 'history' ? Number(x.balance) : null)), color: color(0) },
              { label: 'Balance (projected)', values: monthly.map((x, i) => (x.kind === 'projected' || monthly[i + 1]?.kind === 'projected' ? Number(x.balance) : null)), color: color(0), dashed: true },
            ]} />}
            table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">Year-end balance</th><th>Basis</th></tr></thead>
              <tbody>{s.years.map((y) => <tr key={y.year}><td className="num">{y.year}</td><td className="text-right"><Money value={y.end_balance} /></td><td>{humanize(y.kind)}</td></tr>)}</tbody></table>} />
          <Legend items={[['Rebuilt history', color(0), false], ['Projected', color(0), true]]} />
        </Card>
        <Card title="Interest vs. principal by year" subtitle="Each year’s payments split between interest (cost) and principal (equity). Lighter bars are projected.">
          <ChartFrame title="Annual interest and principal"
            chart={<StackedBarChart labels={s.years.map((y) => y.year)} series={[
              { label: 'Interest', values: s.years.map((y) => (y.kind !== 'projected' ? Number(y.interest) : 0)), color: color(1) },
              { label: 'Principal', values: s.years.map((y) => (y.kind !== 'projected' ? Number(y.principal) : 0)), color: color(0) },
              { label: 'Interest (projected)', values: s.years.map((y) => (y.kind === 'projected' ? Number(y.interest) : 0)), color: color(1), dashed: true },
              { label: 'Principal (projected)', values: s.years.map((y) => (y.kind === 'projected' ? Number(y.principal) : 0)), color: color(0), dashed: true },
            ]} />}
            table={<YearTable years={s.years} />} />
          <Legend items={[['Interest', color(1), false], ['Principal', color(0), false]]} />
        </Card>
      </div>
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
        <Card title="How this month’s payment is calculated">
          {n ? (
            <dl className="space-y-2 text-sm">
              <Calc label="Monthly rate" formula={`${pct(s.rate, 3)} ÷ 12`} value={`${(r * 100).toFixed(4)}%`} />
              <Calc label={`Interest due ${date(n.due)}`} formula={`${money(s.balance, { cents: true })} × ${(r * 100).toFixed(4)}%`} value={money(n.interest, { cents: true })} />
              <Calc label="Principal" formula={`${money(s.payment, { cents: true })} − ${money(n.interest, { cents: true })}`} value={money(n.principal, { cents: true })} />
              <Calc label="Balance after payment" formula={`${money(s.balance, { cents: true })} − ${money(Number(n.principal) + Number(n.extra), { cents: true })}`} value={money(n.balance, { cents: true })} />
              <p className="pt-2 text-xs text-muted">{pct(Number(n.interest) / Number(s.payment ?? 1), 0)} of this payment is interest. P&amp;I {s.payment_source === 'term' ? 'is the level payment over the remaining term' : s.payment_source === 'interest_only' ? 'is interest only' : 'is the payment entered'}{Number(s.escrow) > 0 ? ', excluding escrow' : ''}. Interest is computed monthly on the outstanding balance and rounded to the cent.</p>
            </dl>
          ) : <p className="text-sm text-muted">Paid off.</p>}
        </Card>
        <Card title="Progress & payoff">
          <KeyValue items={[
            ['Rebuilt opening balance', s.history_from ? `${money(s.opening_balance)} (${date(s.history_from)})` : '—'],
            ['Paid down since then', s.paid_down !== null ? `${money(Number(s.opening_balance) - Number(s.balance))} · ${pct(s.paid_down, 1)}` : '—'],
            ['Interest paid since then', money(s.interest_to_date)],
            ['Remaining payments', s.remaining.payments ? money(s.remaining.payments) : '—'],
            ['Remaining interest', s.remaining.payoff_date ? money(s.remaining.interest) : '—'],
            ...(fin ? [['Collateral value', money(fin.value)], ['Equity', money(fin.equity)], ['Loan-to-value', fin.loan_to_value !== null ? pct(fin.loan_to_value, 1) : '—']] as [string, string][] : []),
          ]} />
          {s.amortizing && (
            <form className="mt-4 flex flex-wrap items-end gap-3 border-t border-line pt-4" onSubmit={(e) => { e.preventDefault(); apply(); }}>
              <label className="field w-40"><span>Extra principal / month</span><input inputMode="decimal" value={extra} onChange={(e) => setExtra(e.target.value)} placeholder="0" /></label>
              <button className="btn-secondary">Recalculate</button>
            </form>
          )}
          {s.with_extra && (
            <p className="mt-3 text-sm">With {money(s.with_extra.extra_monthly)} extra each month: paid off {date(s.with_extra.payoff_date)} ({months(s.with_extra.months_saved)} sooner), saving <strong><Money value={s.with_extra.interest_saved} /></strong> of interest.</p>
          )}
          {hist.length > 0 && <p className="mt-3 text-xs text-muted">History assumes no prepayments. Compare with the Form 1098 on the Interest &amp; tax tab; a lower actual balance means extra principal was paid.</p>}
        </Card>
      </div>
    </div>
  );
}

function Calc({ label, formula, value }: { label: string; formula: string; value: string }) {
  return <div className="flex flex-wrap items-baseline justify-between gap-2 border-b border-line pb-2"><dt className="font-medium">{label}</dt><dd className="num text-right"><span className="mr-3 text-muted">{formula} =</span>{value}</dd></div>;
}

function Legend({ items }: { items: [string, string, boolean][] }) {
  return <ul className="mt-2 flex flex-wrap gap-4 text-xs text-muted" aria-hidden="true">{items.map(([l, c, dashed]) => <li key={l} className="flex items-center gap-1.5"><span className="inline-block h-2.5 w-4 rounded-sm" style={{ background: c, opacity: dashed ? 0.55 : 1 }} />{l}</li>)}</ul>;
}

function YearTable({ years }: { years: YearRow[] }) {
  return (
    <table className="data-table">
      <thead><tr><th>Year</th><th className="text-right">Payments</th><th className="text-right">Interest</th><th className="text-right">Principal</th><th className="text-right">Year-end balance</th><th>Basis</th></tr></thead>
      <tbody>{years.map((y) => (
        <tr key={y.year}><td className="num">{y.year}</td><td className="text-right"><Money value={y.payments} /></td><td className="text-right"><Money value={y.interest} /></td>
          <td className="text-right"><Money value={y.principal} /></td><td className="text-right"><Money value={y.end_balance} /></td><td>{y.kind === 'history' ? 'Rebuilt' : y.kind === 'mixed' ? 'Rebuilt + projected' : 'Projected'}</td></tr>
      ))}</tbody>
    </table>
  );
}

function ScheduleTables({ s }: { s: NonNullable<Detail['schedule']> }) {
  const years = s.years.map((y) => y.year);
  const [year, setYear] = useState<number>(new Date().getFullYear());
  const rows = s.rows.filter((r) => r.due.startsWith(String(year)));
  const total = (k: keyof Row) => rows.reduce((a, r) => a + Number(r[k]), 0);
  return (
    <div className="space-y-6">
      <Card title="By year" pad={false}><div className="table-wrap"><YearTable years={s.years} /></div></Card>
      <Card title={`Monthly schedule · ${year}`} pad={false}
        actions={<label className="field"><span className="sr-only">Year</span><select value={year} onChange={(e) => setYear(Number(e.target.value))}>{years.map((y) => <option key={y} value={y}>{y}</option>)}</select></label>}>
        <div className="table-wrap">
          <table className="data-table">
            <caption className="sr-only">Monthly amortization for {year}</caption>
            <thead><tr><th>Due</th><th className="text-right">Payment</th><th className="text-right">Interest</th><th className="text-right">Principal</th><th className="text-right">Extra</th><th className="text-right">Balance</th><th>Basis</th></tr></thead>
            <tbody>{rows.map((r) => (
              <tr key={r.due}><td className="num">{date(r.due)}</td><td className="text-right"><Money value={r.payment} cents /></td><td className="text-right"><Money value={r.interest} cents /></td>
                <td className="text-right"><Money value={r.principal} cents /></td><td className="text-right">{Number(r.extra) > 0 ? <Money value={r.extra} cents /> : '—'}</td>
                <td className="text-right"><Money value={r.balance} cents /></td><td className="text-xs text-muted">{r.kind === 'history' ? (r.recorded ? 'Recorded' : 'Rebuilt') : 'Projected'}</td></tr>
            ))}</tbody>
            <tfoot><tr><th>Total</th><th className="text-right"><Money value={total('payment')} cents /></th><th className="text-right"><Money value={total('interest')} cents /></th>
              <th className="text-right"><Money value={total('principal')} cents /></th><th className="text-right"><Money value={total('extra')} cents /></th><th /><th /></tr></tfoot>
          </table>
        </div>
      </Card>
    </div>
  );
}

function InterestTax({ d }: { d: Detail }) {
  const diff = (a: string | null, b: string | null) => (a !== null && b !== null ? Number(a) - Number(b) : null);
  return (
    <div className="space-y-6">
      <Card title="Interest by year" subtitle={`On the return: ${TREATMENT[d.treatment] ?? humanize(d.treatment)}. A Form 1098 marked approved replaces any estimate.`} pad={false}>
        <div className="table-wrap">
          <table className="data-table">
            <thead><tr><th>Year</th><th className="text-right">Paid to date</th><th className="text-right">Full year</th><th>Basis</th><th>Note</th></tr></thead>
            <tbody>{d.interest.map((i) => (
              <tr key={i.year}><td className="num">{i.year}</td>
                <td className="text-right">{i.ytd_source === 'none' ? '—' : <><Money value={i.ytd} cents /><span className="block text-xs text-muted">{i.ytd_source === 'form_1098' ? 'Form 1098' : i.ytd_source === 'schedule' ? 'schedule' : i.ytd_source} through {date(i.ytd_as_of)}</span></>}</td>
                <td className="text-right"><Money value={i.projected} cents /></td><td>{METHOD[i.method] ?? humanize(i.method)}</td><td className="text-xs text-muted">{i.note}</td></tr>
            ))}</tbody>
          </table>
        </div>
      </Card>
      <Card title="Form 1098 reconciliation" subtitle="What the lender reported against this schedule. Differences usually mean extra principal payments, a rate change, or a payment that is not P&I." pad={false}>
        {d.forms_1098.length === 0 ? <p className="p-5 text-sm text-muted">No approved Form 1098 is linked to this debt. Link one from the tax unit’s forms.</p> : (
          <div className="table-wrap">
            <table className="data-table">
              <thead><tr><th>Year</th><th className="text-right">Interest (1098)</th><th className="text-right">Schedule</th><th className="text-right">Difference</th><th className="text-right">Jan 1 principal (1098)</th><th className="text-right">Schedule</th><th className="text-right">Year-end (1098)</th><th className="text-right">Schedule</th></tr></thead>
              <tbody>{d.forms_1098.map((f) => {
                const di = diff(f.interest, f.schedule_interest);
                return (
                  <tr key={f.year}><td className="num">{f.year}</td><td className="text-right"><Money value={f.interest} cents /></td><td className="text-right">{f.schedule_interest ? <Money value={f.schedule_interest} cents /> : '—'}</td>
                    <td className={`text-right ${di !== null && Math.abs(di) > 100 ? 'text-warning' : ''}`}>{di !== null ? <Money value={di} cents sign /> : '—'}</td>
                    <td className="text-right">{f.opening_principal ? <Money value={f.opening_principal} cents /> : '—'}</td><td className="text-right">{f.schedule_opening ? <Money value={f.schedule_opening} cents /> : '—'}</td>
                    <td className="text-right">{f.year_end_balance ? <Money value={f.year_end_balance} cents /> : '—'}</td><td className="text-right">{f.schedule_year_end ? <Money value={f.schedule_year_end} cents /> : '—'}</td></tr>
                );
              })}</tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  );
}

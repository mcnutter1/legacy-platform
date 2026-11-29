import { useState, type ReactNode } from 'react';
import { Link } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { humanize, money } from '../lib/format';
import { ChartFrame, LineChart, color } from './charts';
import { Segmented } from './trendChart';
import { Money } from './ui';

export const BUSINESS_KINDS = ['llc', 'corporation', 's_corp', 'c_corp', 'partnership', 'sole_prop'];
export const isBusiness = (kind: string | null | undefined) => !!kind && BUSINESS_KINDS.includes(kind);

export interface Book { income: string; cogs: string; expense: string; net: string }
export interface Business {
  entity_id: string; name: string; kind: string | null; tax_classification: string | null; status: string | null; jurisdiction: string | null; formed_on: string | null;
  owners: number; lines: number; book: Book; prior_book: Book | null;
  schedule_c: { gross: string; returns: string; cogs: string; expenses: Record<string, string>; net: string; meals_nondeductible: string; excluded: string; unmapped: number };
  next_filing: { title: string; due_on: string; overdue: boolean } | null;
  connection: { id: string; label: string; status: string; last_success_at: string | null; tax_estimate: { net_business_income: string | null; business_tax: string | null } | null } | null;
}
interface Row { values: string[]; total: string; prior?: string }
interface Grid { sections: (Row & { type: string; label: string; accounts: (Row & { key: string; name: string; code: string | null })[] })[]; gross_profit: Row; net: Row }
export interface Pnl { year: number; years: number[]; as_of: string | null; prior_through?: string; months: string[]; monthly: Grid | null; annual: Grid | null }

export const RENTAL_KINDS = ['rental_ltr', 'rental_str', 'mixed', 'second_home', 'commercial'];
export interface Rental {
  property_id: string; name: string; kind: string; rents: string; platform_fees: string; expenses: string; improvements: string; undetermined: number; undetermined_amount: string;
  days: Record<string, number>; stays: number; guest_stays: number; expenses_by_category: Record<string, string>; net: string; depreciation?: string;
  connection: { id: string; label: string; status: string; last_success_at: string | null; reconciliation: { pms_gross_revenue: string | null; revenue_difference: string | null } | null } | null;
}

const LINE: Record<string, string> = {
  advertising: 'Advertising', car_truck: 'Car & truck', commissions: 'Commissions & fees', contract_labor: 'Contract labor', depreciation: 'Depreciation', insurance: 'Insurance',
  interest: 'Interest', legal_professional: 'Legal & professional', office: 'Office', rent: 'Rent or lease', repairs: 'Repairs', supplies: 'Supplies', taxes_licenses: 'Taxes & licenses',
  travel: 'Travel', meals: 'Meals (deductible 50%)', utilities: 'Utilities', wages: 'Wages', other: 'Other',
};

/** Why a business might not reach Schedule C, or null when it does. */
export function eligible(b: Pick<Business, 'kind' | 'tax_classification' | 'owners'>): string | null {
  if (b.kind === 'sole_prop' || (b.kind === 'llc' && b.tax_classification === 'disregarded')) return b.owners > 0 ? null : 'Record the owner so this reaches the right Schedule C.';
  if (b.kind === 'llc' && !b.tax_classification) return 'Set the LLC tax classification (disregarded for a single-member LLC) to report it on Schedule C.';
  return 'Reported through a K-1, not Schedule C. Add the K-1 under Tax when it arrives.';
}

/** Percent change, or null when there is no base to compare against. */
export function change(now: string | number, before: string | number | null | undefined): number | null {
  const b = Number(before ?? 0);
  return b ? (Number(now) - b) / Math.abs(b) : null;
}

export function ScheduleCView({ b }: { b: Business }) {
  const { path } = useWorkspace();
  const exp = Object.entries(b.schedule_c.expenses).filter(([, v]) => Number(v) !== 0);
  return (
    <>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">Schedule C lines for {b.name}</caption>
          <tbody>
            <tr><th scope="row">Gross receipts</th><td className="text-right"><Money value={b.schedule_c.gross} cents /></td></tr>
            {Number(b.schedule_c.returns) !== 0 && <tr><th scope="row">Returns &amp; allowances</th><td className="text-right"><Money value={b.schedule_c.returns} cents /></td></tr>}
            {Number(b.schedule_c.cogs) !== 0 && <tr><th scope="row">Cost of goods sold</th><td className="text-right"><Money value={b.schedule_c.cogs} cents /></td></tr>}
            {exp.map(([k, v]) => <tr key={k}><th scope="row">{LINE[k] ?? humanize(k)}</th><td className="text-right"><Money value={v} cents /></td></tr>)}
            <tr><th scope="row">Net profit</th><td className="text-right font-semibold"><Money value={b.schedule_c.net} cents /></td></tr>
          </tbody>
        </table>
      </div>
      <p className="mt-2 text-xs text-muted">
        {Number(b.schedule_c.meals_nondeductible) > 0 && <>Meals limited to 50% (<Money value={b.schedule_c.meals_nondeductible} cents /> not deducted). </>}
        {Number(b.schedule_c.excluded) !== 0 && <>Excluded from Schedule C: <Money value={b.schedule_c.excluded} cents /> (owner draws, income-tax payments). </>}
        {b.schedule_c.unmapped > 0 && <span className="text-warning">{b.schedule_c.unmapped} account(s) need a Schedule C line. </span>}
        {b.connection && <Link className="link" to={`${path('integrations')}?open=${b.connection.id}`}>Edit account mapping</Link>}
      </p>
      {b.connection?.tax_estimate && <p className="mt-1 text-xs text-muted">Finance's own estimate (provisional): added tax <Money value={b.connection.tax_estimate.business_tax} cents />.</p>}
    </>
  );
}

const MONTH = (ym: string) => new Date(`${ym}-15T12:00:00`).toLocaleString('en-US', { month: 'short' });
const cell = (v: string | undefined) => (v == null || Number(v) === 0 ? <span className="text-muted">—</span> : <Money value={v} cents />);

function PctChange({ now, before }: { now: string; before?: string }) {
  const c = change(now, before);
  return c == null ? <span className="text-muted">—</span> : <span className={c >= 0 ? 'text-positive' : 'text-negative'}>{c >= 0 ? '+' : ''}{(c * 100).toFixed(0)}%</span>;
}

/** Cash-basis P&L: income, cost of goods sold and expenses by account, by month (with the same period last year) or by year. */
export function ProfitAndLoss({ pnl, name, note, empty, grossLabel = 'Gross profit', netLabel = 'Net profit' }: {
  pnl: Pnl; name: string; note?: string; empty?: string; grossLabel?: string; netLabel?: string;
}) {
  const [view, setView] = useState<'month' | 'year'>('month');
  const [open, setOpen] = useState<Record<string, boolean>>({ income: true, cogs: true, expense: true });
  const grid = view === 'month' ? pnl.monthly : pnl.annual;
  if (!grid || !pnl.years.length) return <p className="text-sm text-muted">{empty ?? 'No income or expenses recorded for this business yet. Connect its books under Integrations.'}</p>;
  const cols = view === 'month' ? pnl.months.map(MONTH) : pnl.years.map(String);
  const monthly = view === 'month';
  const thisYear = pnl.as_of ? Number(pnl.as_of.slice(5, 7)) : 12;
  const upto = (vals: string[]) => vals.map((v, i) => (monthly && pnl.year === new Date().getFullYear() && i >= thisYear ? null : Number(v)));
  const income = grid.sections.find((s) => s.type === 'income');
  const costs = grid.sections.filter((s) => s.type !== 'income');
  const costVals = cols.map((_, i) => costs.reduce((a, s) => a + Number(s.values[i] ?? 0), 0).toFixed(2));
  const row = (label: ReactNode, r: Row, cls = '', key?: string) => (
    <tr key={key} className={cls}>
      <th scope="row" className="whitespace-nowrap">{label}</th>
      {r.values.map((v, i) => <td key={i} className="num text-right">{cell(v)}</td>)}
      {monthly ? <><td className="num text-right font-semibold">{cell(r.total)}</td><td className="num text-right">{cell(r.prior)}</td><td className="num text-right text-xs"><PctChange now={r.total} before={r.prior} /></td></>
        : <td className="num text-right text-xs"><PctChange now={r.values[r.values.length - 1] ?? '0'} before={r.values[r.values.length - 2]} /></td>}
    </tr>
  );
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-xs text-muted">{note ?? `Cash basis, from the business's books${pnl.as_of ? `, through ${pnl.as_of}` : ''}. Owner draws, transfers and balance-sheet lines are left out.`}</p>
        <Segmented label="P&L period" value={view} onChange={setView} options={[['month', `By month · ${pnl.year}`], ['year', 'By year']]} />
      </div>
      <ChartFrame title={monthly ? `Income, costs and net profit by month, ${pnl.year}` : 'Income, costs and net profit by year'}
        summary={`Net profit ${money(Number(grid.net.total), {})} for the period shown.`}
        chart={<LineChart labels={cols} series={[
          { label: 'Income', values: upto(income?.values ?? []), color: color(0) },
          { label: 'Costs', values: upto(costVals), color: color(1) },
          { label: netLabel, values: upto(grid.net.values), color: color(2), dashed: true },
        ]} />}
        table={<table className="data-table"><caption className="sr-only">Income, costs and net profit</caption>
          <thead><tr><th>Period</th><th className="text-right">Income</th><th className="text-right">Costs</th><th className="text-right">Net profit</th></tr></thead>
          <tbody>{cols.map((c, i) => <tr key={c}><th scope="row">{c}</th><td className="text-right">{cell(income?.values[i])}</td><td className="text-right">{cell(costVals[i])}</td><td className="text-right">{cell(grid.net.values[i])}</td></tr>)}</tbody></table>} />
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">Profit and loss for {name}{monthly ? `, ${pnl.year} by month` : ', by year'}</caption>
          <thead><tr><th>Account</th>{cols.map((c) => <th key={c} className="text-right">{c}</th>)}
            {monthly ? <><th className="text-right">{pnl.year}</th><th className="text-right" title={`${pnl.year - 1} through ${pnl.prior_through?.slice(5)}`}>Same period {pnl.year - 1}</th><th className="text-right">Change</th></>
              : <th className="text-right">vs prior year</th>}</tr></thead>
          <tbody>
            {grid.sections.map((s) => (
              <SectionRows key={s.type} open={open[s.type] ?? true} toggle={() => setOpen((o) => ({ ...o, [s.type]: !(o[s.type] ?? true) }))} s={s} row={row} span={cols.length + (monthly ? 4 : 2)} />
            )).flatMap((el, i) => grid.sections[i]!.type === 'cogs' && grid.sections[i]!.accounts.length ? [el, row(grossLabel, grid.gross_profit, 'font-semibold', 'gp')] : [el])}
            {row(netLabel, grid.net, 'border-t-2 border-ink/20 font-semibold', 'net')}
          </tbody>
        </table>
      </div>
    </div>
  );
}

function SectionRows({ s, open, toggle, row, span }: { s: Grid['sections'][number]; open: boolean; toggle: () => void; span: number; row: (label: ReactNode, r: Row, cls?: string, key?: string) => ReactNode }) {
  if (!s.accounts.length) return null;
  const btn = (label: string) => <button type="button" className="font-semibold hover:underline" aria-expanded={open} onClick={toggle}>{open ? '▾' : '▸'} {label}</button>;
  if (!open) return <>{row(btn(s.label), s, 'font-semibold')}</>;
  return (
    <>
      <tr className="bg-sunken/40"><th scope="rowgroup" colSpan={span} className="text-left">{btn(s.label)}</th></tr>
      {s.accounts.map((a) => row(<span className="pl-4 font-normal">{a.name}</span>, a, '', a.key))}
      {row(`Total ${s.label.toLowerCase()}`, s, 'font-semibold', `${s.type}-total`)}
    </>
  );
}

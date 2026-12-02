import { Link } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { ChartFrame, color, LineChart } from './charts';
import { Card, Money, StatusBadge } from './ui';
import { money, pct } from '../lib/format';

interface History { year: number; run_id: string | null; status: string | null; kind: string | null; agi: string | null; total_tax: string | null; federal_tax: string | null; nj_tax: string | null;
  effective_rate: string | null; balance_due: string | null; refund: string | null; payroll_gross: string; filed?: boolean; nj_filed?: boolean }

const n = (v: string | number | null | undefined) => Number(v ?? 0);

function Legend({ items }: { items: { label: string; color: string; dashed?: boolean }[] }) {
  return (
    <ul className="mt-2 flex flex-wrap gap-4 text-xs text-ink-soft" aria-hidden="true">
    {items.map((i) => (
      <li key={i.label} className="flex items-center gap-1.5">
        <span className="inline-block h-0.5 w-5" style={{ background: i.dashed ? `repeating-linear-gradient(90deg, ${i.color} 0 5px, transparent 5px 9px)` : i.color }} />{i.label}
      </li>
    ))}
    </ul>
  );
}

/** AGI, tax and refund for every tax year: the return as filed when recorded, else the latest calculation. */
export function YearOverYear() {
  const { path } = useWorkspace();
  const q = useWsQuery<{ years: History[] }>(['earnings-history'], 'earnings/history');
  const hist = (q.data?.years ?? []).filter((h) => h.total_tax !== null || n(h.payroll_gross) > 0);
  if (!hist.length) return null;
  return (
    <Card title="Year over year" subtitle="Latest calculation for each year.">
      {hist.length > 1 && (
        <>
          <ChartFrame title="AGI and total tax by year" summary={hist.map((h) => `${h.year}: AGI ${money(h.agi)}, tax ${money(h.total_tax)}`).join('; ')}
            chart={<LineChart labels={hist.map((h) => h.year)} series={[
              { label: 'AGI', values: hist.map((h) => (h.agi === null ? null : n(h.agi))), color: color(0) },
              { label: 'Total tax', values: hist.map((h) => (h.total_tax === null ? null : n(h.total_tax))), color: color(1) },
              { label: 'Payroll gross', values: hist.map((h) => n(h.payroll_gross)), color: color(2), dashed: true },
            ]} />}
            table={<table className="data-table"><thead><tr><th>Year</th><th className="text-right">AGI</th><th className="text-right">Total tax</th><th className="text-right">Payroll gross</th></tr></thead>
              <tbody>{hist.map((h) => <tr key={h.year}><td>{h.year}</td><td className="text-right"><Money value={h.agi} /></td><td className="text-right"><Money value={h.total_tax} /></td>
                <td className="text-right"><Money value={h.payroll_gross} /></td></tr>)}</tbody></table>} />
          <Legend items={[{ label: 'AGI', color: color(0) }, { label: 'Total tax', color: color(1) }, { label: 'Payroll gross (approved paychecks)', color: color(2), dashed: true }]} />
        </>
      )}
      <div className="table-wrap mt-4">
        <table className="data-table">
          <thead><tr><th>Year</th><th className="text-right">AGI</th><th className="text-right">Federal</th><th className="text-right">NJ</th><th className="text-right">Effective</th>
            <th className="text-right">Refund / (due)</th><th>Status</th></tr></thead>
          <tbody>{[...hist].reverse().map((h) => (
            <tr key={h.year}>
              <td>{h.run_id ? <Link className="link" to={path(`tax/runs/${h.run_id}`)}>{h.year}</Link> : h.year}</td>
              <td className="text-right"><Money value={h.agi} /></td><td className="text-right"><Money value={h.federal_tax} /></td><td className="text-right"><Money value={h.nj_tax} /></td>
              <td className="num text-right">{h.effective_rate ? pct(h.effective_rate) : '—'}</td>
              <td className="text-right">{h.run_id || h.filed ? <Money value={n(h.refund) - n(h.balance_due)} /> : '—'}</td>
              <td>{h.status ? <StatusBadge status={h.status === 'filed' ? 'completed' : h.status} label={h.status === 'filed' ? (h.nj_filed ? 'Filed' : 'Filed (federal)') : undefined} /> : <span className="text-xs text-muted">No calculation</span>}</td>
            </tr>
          ))}</tbody>
        </table>
      </div>
    </Card>
  );
}

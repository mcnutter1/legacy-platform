import type { ReactNode } from 'react';
import { Link } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { money, pct } from '../lib/format';
import { TickerLogo } from './media';

export const securityPath = (key: string) => `portfolio/securities/${encodeURIComponent(key)}`;

export const tone = (v: number | null | undefined) => (v == null ? '' : v >= 0 ? 'text-positive' : 'text-negative');
export const signedPct = (v: number | null | undefined, d = 1) => (v == null || !Number.isFinite(v) ? '—' : `${v > 0 ? '+' : v < 0 ? '−' : ''}${pct(Math.abs(v), d)}`);
export const signedMoney = (v: number, compact = true) => `${v >= 0 ? '+' : '−'}${money(Math.abs(v), { compact })}`;

/** A security symbol that opens its drill-down (keeps the owner scope in the URL). */
export function SecurityLink({ symbol, id, children, className = 'font-medium hover:text-pine hover:underline', logo }: { symbol: string | null | undefined; id?: string | null; children?: ReactNode; className?: string;
  /** Show the company/fund logo before the link, at this size. */
  logo?: number }) {
  const { path } = useWorkspace();
  const key = symbol && symbol !== 'CASH' ? symbol : id;
  if (!key) return <>{children ?? symbol}</>;
  const owners = new URLSearchParams(window.location.search).get('owners');
  const link = <Link className={className} to={`${path(securityPath(key))}${owners ? `?owners=${owners}` : ''}`}>{children ?? symbol}</Link>;
  return logo ? <span className="inline-flex items-center gap-2"><TickerLogo symbol={symbol} id={id} size={logo} />{link}</span> : link;
}

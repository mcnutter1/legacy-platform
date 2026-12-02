/** Display formatting only. Arithmetic on money stays on the server; these helpers never feed values back. */

const moneyCache = new Map<string, Intl.NumberFormat>();

export function money(value: string | number | null | undefined, opts: { currency?: string; cents?: boolean; compact?: boolean; sign?: boolean } = {}): string {
  if (value === null || value === undefined || value === '') return '—';
  const n = typeof value === 'number' ? value : Number(value);
  if (!Number.isFinite(n)) return '—';
  const key = `${opts.currency ?? 'USD'}|${opts.cents ? 1 : 0}|${opts.compact ? 1 : 0}|${opts.sign ? 1 : 0}`;
  let f = moneyCache.get(key);
  if (!f) {
    f = new Intl.NumberFormat('en-US', {
      style: 'currency',
      currency: opts.currency ?? 'USD',
      notation: opts.compact ? 'compact' : 'standard',
      minimumFractionDigits: opts.cents ? 2 : 0,
      maximumFractionDigits: opts.cents ? 2 : opts.compact ? 1 : 0,
      signDisplay: opts.sign ? 'exceptZero' : 'auto',
    });
    moneyCache.set(key, f);
  }
  return f.format(n);
}

/** Per-share price: always cents, up to 4 decimals for sub-dollar or fractional prices ($0.0425, $12.375). */
export function sharePrice(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—';
  const n = Number(value);
  return Number.isFinite(n) ? n.toLocaleString('en-US', { style: 'currency', currency: 'USD', minimumFractionDigits: 2, maximumFractionDigits: 4 }) : '—';
}

export function num(value: string | number | null | undefined, digits = 2): string {
  if (value === null || value === undefined || value === '') return '—';
  const n = Number(value);
  return Number.isFinite(n) ? n.toLocaleString('en-US', { maximumFractionDigits: digits }) : '—';
}

export function pct(value: string | number | null | undefined, digits = 1): string {
  if (value === null || value === undefined || value === '') return '—';
  const n = Number(value);
  return Number.isFinite(n) ? `${(n * 100).toFixed(digits)}%` : '—';
}

export function date(value: string | null | undefined, style: 'short' | 'long' = 'short'): string {
  if (!value) return '—';
  const d = /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T12:00:00`) : new Date(value);
  if (Number.isNaN(d.getTime())) return value;
  return d.toLocaleDateString('en-US', style === 'long' ? { year: 'numeric', month: 'long', day: 'numeric' } : { year: 'numeric', month: 'short', day: 'numeric' });
}

export function relative(value: string | null | undefined): string {
  if (!value) return '—';
  const diff = (Date.now() - new Date(value).getTime()) / 1000;
  if (diff < 60) return 'just now';
  if (diff < 3600) return `${Math.floor(diff / 60)} min ago`;
  if (diff < 86400) return `${Math.floor(diff / 3600)} h ago`;
  if (diff < 86400 * 30) return `${Math.floor(diff / 86400)} d ago`;
  return date(value);
}

/** Proper names for coded values that humanize() can't spell out. */
export const LABELS: Record<string, string> = {
  iso: 'Incentive Stock Options (ISO)', nso: 'Non-Qualified Stock Options (NSO)', rsu: 'Restricted Stock Units (RSU)', psu: 'Performance Stock Units (PSU)',
  rsa: 'Restricted Stock Award (RSA)', miu: 'Management Incentive Units (MIU)', profits_interest: 'Profits Interest', espp: 'Employee Stock Purchase Plan (ESPP)',
  carry: 'Carried Interest', sar: 'Stock Appreciation Rights (SAR)', phantom: 'Phantom Stock', common_stock: 'Common Stock',
  central_ac: 'Central air conditioner', erv_hrv: 'ERV / HRV ventilator', water_heater_tank: 'Water heater (tank)', water_heater_tankless: 'Water heater (tankless)',
  solar_pv: 'Solar panels (PV)', ev_charger: 'EV charger', co_detectors: 'Carbon monoxide detectors', built_ins: 'Built-ins', ductless_mini_split: 'Ductless mini-split',
  came_with_home: 'Came with the home', parts_and_labor: 'Parts and labor', home_warranty: 'Home warranty', ai_research: 'AI-researched', other_structures: 'Other structures',
  personal_property: 'Personal property', needs_repair: 'Needs repair', in_service: 'In service',
  rsu_vest: 'Restricted stock unit vest', option_exercise: 'Option exercise',
  single: 'Single', mfj: 'Married Filing Jointly', mfs: 'Married Filing Separately', hoh: 'Head of Household', qss: 'Qualifying Surviving Spouse',
  w2: 'W-2 employee', k1_partner: 'K-1 partner', etf: 'ETF', reit: 'REIT',
  family_fair_rent: 'Family, paying fair rent (personal day)', family_main_home: 'Family, fair rent as their main home', below_fair_rent: 'Discounted stay (personal day)',
  family_free: 'Family, free (personal day)', owner_maintenance: 'Owner repairs & maintenance', cleaning_turnover: 'Turnover cleaning (between guests)', casualty: 'Casualty or theft loss',
  rental_280a_operating: 'Vacation-home operating expenses (carried over)', rental_280a_depreciation: 'Vacation-home depreciation (carried over)',
};

export function humanize(s: string | null | undefined): string {
  if (!s) return '';
  if (LABELS[s]) return LABELS[s];
  return s.replace(/_/g, ' ').replace(/\b(\w)/, (c) => c.toUpperCase()).replace(/\bnj\b/gi, 'NJ').replace(/\bus\b/g, 'US').replace(/\b(\d+)k\b/i, '$1(k)');
}

export function today(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

export function isNegative(v: string | number | null | undefined): boolean {
  return v !== null && v !== undefined && Number(v) < 0;
}

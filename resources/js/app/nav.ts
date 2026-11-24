export interface NavItem { to: string; label: string; icon: string }

export const NAV: { group: string; items: NavItem[] }[] = [
  { group: '', items: [{ to: 'home', label: 'Home', icon: '◎' }, { to: 'actions', label: 'Action items', icon: '⚑' }] },
  { group: 'Wealth', items: [
    { to: 'net-worth', label: 'Net worth', icon: '◇' }, { to: 'accounts', label: 'Accounts', icon: '▤' }, { to: 'portfolio', label: 'Investments', icon: '◔' },
    { to: 'real-estate', label: 'Real estate', icon: '⌂' }, { to: 'assets', label: 'Assets', icon: '◆' }, { to: 'debts', label: 'Debts', icon: '⊖' },
  ] },
  { group: 'Earnings & tax', items: [{ to: 'earnings', label: 'Overview', icon: '▥' }, { to: 'employment', label: 'Employment', icon: '¤' }, { to: 'business-income', label: 'Businesses & rentals', icon: '▤' }, { to: 'tax', label: 'Tax', icon: '§' }, { to: 'tax/deductions', label: 'Deductions', icon: '✚' }, { to: 'tax/income', label: 'Dividends & income', icon: '↗' }] },
  { group: 'Planning', items: [{ to: 'planning', label: 'Retirement', icon: '↗' }, { to: 'forecasting', label: 'Forecasting', icon: '∿' }, { to: 'estate', label: 'Estate', icon: '⚖' }, { to: 'insurance', label: 'Insurance', icon: '☂' }] },
  { group: 'Family', items: [{ to: 'family', label: 'People & entities', icon: '⚇' }, { to: 'governance', label: 'Governance', icon: '✦' }, { to: 'vault', label: 'Vault', icon: '▣' }, { to: 'reports', label: 'Reports', icon: '⎙' }] },
  { group: 'Operations', items: [{ to: 'integrations', label: 'Integrations', icon: '⇄' }, { to: 'imports', label: 'Imports', icon: '⇪' }, { to: 'schedules', label: 'Schedules', icon: '◷' }, { to: 'year-close', label: 'Year close', icon: '▦' }] },
  { group: 'Admin', items: [{ to: 'access', label: 'Access', icon: '⚿' }, { to: 'settings', label: 'Settings', icon: '⚙' }, { to: 'activity', label: 'Activity', icon: '≋' }, { to: 'records', label: 'All records', icon: '⋯' }] },
];

/** Routes outside the sidebar, mapped to the section they belong to. */
const EXTRA: Record<string, { to: string; label: string }> = {
  equity: { to: 'employment', label: 'Employment' }, extractions: { to: 'vault', label: 'Vault' },
  notifications: { to: 'notifications', label: 'Notifications' }, search: { to: 'search', label: 'Search' },
};

/** The sidebar section a workspace-relative path lives under (longest match wins, so tax/deductions beats tax). */
export function sectionOf(rel: string): { to: string; label: string; group: string } | null {
  let best: { to: string; label: string; group: string } | null = null;
  for (const g of NAV) {
    for (const i of g.items) {
      if ((rel === i.to || rel.startsWith(`${i.to}/`)) && (!best || i.to.length > best.to.length)) best = { to: i.to, label: g.group === 'Earnings & tax' && i.to === 'earnings' ? 'Earnings & tax' : i.label, group: g.group };
    }
  }
  if (best) return best;
  const extra = EXTRA[rel.split('/')[0] ?? ''];
  return extra ? { ...extra, group: '' } : null;
}

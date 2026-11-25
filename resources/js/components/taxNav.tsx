import { NavLink } from 'react-router';
import { useWorkspace } from '../app/workspace';

const SECTIONS: [string, string, boolean][] = [['tax', 'Overview', true], ['tax/income', 'Investment & other income', false], ['tax/deductions', 'Deductions', false], ['tax/returns', 'Returns & filings', false]];

/** Navigation through Taxes & Returns, shown under each section page's header. */
export function TaxNav() {
  const { path } = useWorkspace();
  return (
    <nav aria-label="Taxes & Returns" className="-mt-2 mb-2 flex gap-1 overflow-x-auto overflow-y-hidden border-b border-line">
      {SECTIONS.map(([to, label, end]) => (
        <NavLink key={to} to={path(to)} end={end}
          className={({ isActive }) => `-mb-px flex min-h-11 items-center whitespace-nowrap border-b-2 px-3 text-sm ${isActive ? 'border-pine font-medium text-ink' : 'border-transparent text-muted hover:text-ink'}`}>
          {label}
        </NavLink>
      ))}
    </nav>
  );
}

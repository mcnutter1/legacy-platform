import { StrictMode, Suspense, lazy } from 'react';
import { createRoot } from 'react-dom/client';
import { createBrowserRouter, Navigate, RouterProvider, useRouteError } from 'react-router';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ApiError } from './api/client';
import { WorkspaceLayout } from './app/Layout';
import { ErrorState, Loading } from './components/ui';
import Root from './pages/Root';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      retry: (n, e) => !(e instanceof ApiError && e.status < 500) && n < 2,
      refetchOnWindowFocus: true,
      staleTime: 15_000,
      gcTime: 5 * 60_000,
    },
  },
});

const page = (load: () => Promise<{ default: React.ComponentType }>) => {
  const C = lazy(load);
  return (
    <Suspense fallback={<Loading rows={4} />}>
      <C />
    </Suspense>
  );
};

function RouteError() {
  const e = useRouteError();
  return <div className="p-8"><ErrorState error={e} /></div>;
}

const router = createBrowserRouter([
  { path: '/', element: <Root />, errorElement: <RouteError /> },
  { path: '/integrations/oauth/callback', element: page(() => import('./pages/IntegrationCallback')), errorElement: <RouteError /> },
  {
    path: '/w/:workspace',
    element: <WorkspaceLayout />,
    errorElement: <RouteError />,
    children: [
      { index: true, element: <Navigate to="home" replace /> },
      { path: 'home', element: page(() => import('./pages/Home')) },
      { path: 'review', element: <Navigate to="../actions" replace /> },
      { path: 'actions', element: page(() => import('./pages/ActionItems')) },
      { path: 'net-worth', element: page(() => import('./pages/NetWorth')) },
      { path: 'accounts', element: page(() => import('./pages/Accounts')) },
      { path: 'accounts/:id', element: page(() => import('./pages/AccountDetail')) },
      { path: 'portfolio', element: page(() => import('./pages/Portfolio')) },
      { path: 'portfolio/dividends', element: page(() => import('./pages/Dividends')) },
      { path: 'portfolio/securities/:key', element: page(() => import('./pages/Security')) },
      { path: 'real-estate', element: page(() => import('./pages/RealEstate')) },
      { path: 'real-estate/scenarios/:id', element: page(() => import('./pages/PurchaseScenario')) },
      { path: 'real-estate/:id', element: page(() => import('./pages/PropertyDetail')) },
      { path: 'assets/:id', element: page(() => import('./pages/AssetDetail')) },
      { path: 'assets', element: page(() => import('./pages/Assets')) },
      { path: 'debts', element: page(() => import('./pages/Debts')) },
      { path: 'debts/:id', element: page(() => import('./pages/DebtDetail')) },
      { path: 'imports', element: page(() => import('./pages/Imports')) },
      { path: 'imports/email/:message', element: page(() => import('./pages/InboxMessage')) },
      { path: 'integrations', element: page(() => import('./pages/Integrations')) },
      { path: 'imports/:batch', element: page(() => import('./pages/ImportBatch')) },
      { path: 'year-close', element: page(() => import('./pages/YearClose')) },
      { path: 'earnings', element: <Navigate to="../tax" replace /> },
      { path: 'payroll', element: <Navigate to="../employment" replace /> },
      { path: 'employment', element: page(() => import('./pages/Employment')) },
      { path: 'employment/:id', element: page(() => import('./pages/EmploymentDetail')) },
      { path: 'employment/grants/:id', element: page(() => import('./pages/EquityGrant')) },
      { path: 'business-income', element: <Navigate to="../businesses" replace /> },
      { path: 'businesses', element: page(() => import('./pages/BusinessIncome')) },
      { path: 'businesses/rentals/:id', element: page(() => import('./pages/RentalDetail')) },
      { path: 'businesses/:id', element: page(() => import('./pages/BusinessDetail')) },
      { path: 'schedules', element: page(() => import('./pages/Schedules')) },
      { path: 'equity', element: <Navigate to="../employment" replace /> },
      { path: 'equity/:id', element: page(() => import('./pages/EquityGrant')) },
      { path: 'tax', element: page(() => import('./pages/EarningsOverview')) },
      { path: 'tax/returns', element: page(() => import('./pages/Tax')) },
      { path: 'tax/deductions', element: page(() => import('./pages/TaxDeductions')) },
      { path: 'tax/income', element: page(() => import('./pages/TaxIncome')) },
      { path: 'tax/units/:unit', element: page(() => import('./pages/TaxUnit')) },
      { path: 'tax/runs/:run', element: page(() => import('./pages/TaxRun')) },
      { path: 'tax/packs', element: page(() => import('./pages/TaxPacks')) },
      { path: 'planning', element: page(() => import('./pages/Retirement')) },
      { path: 'forecasting', element: page(() => import('./pages/Forecasting')) },
      { path: 'planning/scenarios', element: page(() => import('./pages/Planning')) },
      { path: 'planning/scenarios/:scenario', element: page(() => import('./pages/Scenario')) },
      { path: 'planning/runs/:run', element: page(() => import('./pages/PlanRun')) },
      { path: 'estate', element: page(() => import('./pages/Estate')) },
      { path: 'estate/runs/:run', element: page(() => import('./pages/EstateRun')) },
      { path: 'insurance', element: page(() => import('./pages/Insurance')) },
      { path: 'insurance/claims/:id', element: page(() => import('./pages/ClaimDetail')) },
      { path: 'insurance/:id', element: page(() => import('./pages/PolicyDetail')) },
      { path: 'family', element: page(() => import('./pages/Family')) },
      { path: 'family/people/:id', element: page(() => import('./pages/PersonDetail')) },
      { path: 'family/entities/:id', element: page(() => import('./pages/EntityDetail')) },
      { path: 'key-documents/:type/:id', element: page(() => import('./pages/KeyDocument')) },
      { path: 'governance', element: page(() => import('./pages/Governance')) },
      { path: 'vault', element: page(() => import('./pages/Vault')) },
      { path: 'vault/:id', element: page(() => import('./pages/DocumentDetail')) },
      { path: 'extractions/:id', element: page(() => import('./pages/ExtractionDetail')) },
      { path: 'reports', element: page(() => import('./pages/Reports')) },
      { path: 'access', element: page(() => import('./pages/Access')) },
      { path: 'settings', element: page(() => import('./pages/Settings')) },
      { path: 'backups', element: page(() => import('./pages/Backups')) },
      { path: 'activity', element: page(() => import('./pages/Activity')) },
      { path: 'notifications', element: page(() => import('./pages/Notifications')) },
      { path: 'search', element: page(() => import('./pages/Search')) },
      { path: 'records', element: page(() => import('./pages/Records')) },
      { path: 'records/:type', element: page(() => import('./pages/Records')) },
      { path: '*', element: <div className="p-8"><ErrorState error={new ApiError(404, 'not_found', 'Not found')} /></div> },
    ],
  },
  { path: '*', element: <Navigate to="/" replace /> },
]);

createRoot(document.getElementById('root') as HTMLElement).render(
  <StrictMode>
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>
  </StrictMode>,
);

import { useEffect, useState, type ReactNode } from 'react';
import { NavLink, Outlet, useLocation, useNavigate, useParams } from 'react-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '../api/client';
import type { Me } from '../api/types';
import { WorkspaceContext } from './workspace';
import { SecurityPrompts } from '../components/security';
import { Breadcrumbs, ErrorState, Loading } from '../components/ui';
import { useWsQuery } from '../api/hooks';
import { NAV } from './nav';
import { GlobalSearch } from '../components/globalSearch';

export function useMe() {
  return useQuery<Me>({ queryKey: ['me'], queryFn: () => api<{ data: Me }>('me').then((r) => r.data), staleTime: 30_000 });
}

export function WorkspaceLayout() {
  const { workspace } = useParams();
  const me = useMe();
  const qc = useQueryClient();
  const nav = useNavigate();
  const loc = useLocation();
  const [menu, setMenu] = useState(false);
  useEffect(() => setMenu(false), [loc.pathname]);
  // Switching workspace drops every cached query belonging to the previous one.
  useEffect(() => () => { qc.removeQueries({ predicate: (q) => q.queryKey[0] === workspace }); }, [workspace, qc]);
  if (me.isLoading) return <div className="p-10"><Loading /></div>;
  if (me.error || !me.data) return <div className="p-10"><ErrorState error={me.error} /></div>;
  const w = me.data.workspaces.find((x) => x.id === workspace && x.status === 'active');
  if (!w) return <div className="p-10"><ErrorState error={new Error('Workspace not found')} /></div>;
  const ctx = { id: w.id, name: w.name, role: w.role, me: me.data, path: (p: string) => `/w/${w.id}/${p.replace(/^\//, '')}` };
  return (
    <WorkspaceContext.Provider value={ctx}>
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded focus:bg-surface focus:px-3 focus:py-2">Skip to content</a>
      <div className="flex min-h-screen">
        <aside className={`${menu ? 'fixed inset-0 z-40 flex' : 'hidden'} w-full flex-col border-r border-line bg-surface lg:sticky lg:top-0 lg:flex lg:h-screen lg:w-64`} aria-label="Primary">
          <div className="flex items-center justify-between gap-3 px-5 py-5">
            <div className="flex items-center gap-3">
              <span className="inline-flex h-9 w-9 items-center justify-center rounded-full bg-pine text-xs font-semibold tracking-wide text-white" aria-hidden="true">ML</span>
              <div className="min-w-0">
                <p className="font-serif text-base leading-tight">McNutt Legacy</p>
                <WorkspaceSwitcher current={w.id} me={me.data} onPick={(id) => nav(`/w/${id}/home`)} />
              </div>
            </div>
            <button className="btn-ghost h-11 w-11 p-0 text-2xl leading-none lg:hidden" onClick={() => setMenu(false)} aria-label="Close menu">✕</button>
          </div>
          <nav className="flex-1 overflow-y-auto px-3 pb-6">
            {NAV.map((g) => (
              <div key={g.group || 'top'} className="mb-4">
                {g.group && <p className="eyebrow px-3 pb-1">{g.group}</p>}
                <ul>
                  {g.items.map((i) => (
                    <li key={i.to}>
                      <NavLink to={ctx.path(i.to)} className={({ isActive }) => `flex min-h-10 items-center gap-3 rounded-lg px-3 text-sm ${isActive ? 'bg-pine-tint font-medium text-pine' : 'text-ink-soft hover:bg-sunken'}`}>
                        <span className="w-4 text-center text-muted" aria-hidden="true">{i.icon}</span>{i.label}
                      </NavLink>
                    </li>
                  ))}
                </ul>
              </div>
            ))}
          </nav>
          <div className="border-t border-line px-5 py-4 text-xs text-muted">
            <p className="truncate">{me.data.user.name ?? me.data.user.email}</p>
            <form method="post" action="/auth/logout" className="mt-2" onSubmit={() => qc.clear()}>
              <input type="hidden" name="_token" value={document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''} />
              <button className="link text-xs">Sign out</button>
            </form>
          </div>
        </aside>
        <div className="flex min-w-0 flex-1 flex-col">
          <TopBar onMenu={() => setMenu(true)} />
          <main id="main" className="mx-auto w-full min-w-0 max-w-7xl flex-1 px-4 py-6 sm:px-8 sm:py-8">
            <Outlet />
          </main>
        </div>
      </div>
      <SecurityPrompts />
    </WorkspaceContext.Provider>
  );
}

function WorkspaceSwitcher({ current, me, onPick }: { current: string; me: Me; onPick: (id: string) => void }) {
  const active = me.workspaces.filter((w) => w.status === 'active');
  if (active.length <= 1) return <p className="truncate text-xs text-muted">{active[0]?.name}</p>;
  return (
    <select aria-label="Workspace" className="max-w-40 truncate border-0 bg-transparent p-0 text-xs text-muted" value={current} onChange={(e) => onPick(e.target.value)}>
      {active.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
    </select>
  );
}

function TopBar({ onMenu }: { onMenu: () => void }) {
  const { workspace } = useParams();
  const notes = useWsQuery<{ unread: number }>(['notifications', 'count'], 'notifications', { query: { unread: true }, refetchInterval: 60_000 });
  return (
    <header className="sticky top-0 z-30 flex h-14 items-center gap-2 border-b border-line bg-canvas/90 px-4 backdrop-blur sm:gap-3 sm:px-8">
      <button className="btn-ghost -ml-2 h-11 w-11 p-0 text-2xl leading-none lg:hidden" onClick={onMenu} aria-label="Open menu">☰</button>
      <div className="flex min-w-0 flex-1 items-center"><Breadcrumbs /></div>
      <GlobalSearch />
      <NavLink to={`/w/${workspace}/notifications`} className="relative flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-ink-soft hover:bg-sunken" aria-label={`Notifications${notes.data?.unread ? `, ${notes.data.unread} unread` : ''}`}>
        <svg viewBox="0 0 20 20" className="h-[18px] w-[18px]" fill="none" stroke="currentColor" strokeWidth="1.6" aria-hidden="true"><path d="M5 8a5 5 0 0 1 10 0c0 4 1.5 5.5 1.5 5.5h-13S5 12 5 8Z" strokeLinejoin="round" /><path d="M8.5 16.5a1.6 1.6 0 0 0 3 0" strokeLinecap="round" /></svg>
        {!!notes.data?.unread && <span className="absolute -right-0.5 -top-0.5 rounded-full bg-gold px-1.5 text-[10px] font-semibold text-white">{notes.data.unread}</span>}
      </NavLink>
    </header>
  );
}

export function Section({ children }: { children: ReactNode }) {
  return <div className="space-y-6">{children}</div>;
}

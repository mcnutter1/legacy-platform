import { useEffect, useId, useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { recordPath } from '../lib/paths';
import { money } from '../lib/format';
import { securityPath } from './investments';

export interface Hit { type: string; label: string; id: string; title: string; symbol?: string | null; value?: string; accounts?: number }

export const hitPath = (h: Hit) => (h.type === 'security' ? securityPath(h.symbol ?? h.id) : recordPath(h.type, h.id));

/** Top-bar search with suggestions as you type: holdings first (by ticker or name), then records. Enter opens all results. */
export function GlobalSearch() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const [q, setQ] = useState('');
  const [debounced, setDebounced] = useState('');
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(-1);
  const root = useRef<HTMLFormElement>(null);
  const listId = useId();
  useEffect(() => { const t = setTimeout(() => setDebounced(q.trim()), 180); return () => clearTimeout(t); }, [q]);
  const res = useWsQuery<Hit[]>(['search', debounced], 'search', { query: { q: debounced }, enabled: debounced.length > 1, staleTime: 30_000 });
  const hits = (debounced.length > 1 ? res.data ?? [] : []).slice(0, 8);
  useEffect(() => setActive(-1), [debounced]);
  useEffect(() => {
    const close = (e: MouseEvent) => { if (!root.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, []);
  const go = (to: string) => { setOpen(false); setQ(''); nav(to); };
  const all = () => q.trim().length > 1 && go(`${path('search')}?q=${encodeURIComponent(q.trim())}`);
  const show = open && q.trim().length > 1;
  return (
    <form ref={root} role="search" className="relative flex-1" onSubmit={(e) => { e.preventDefault(); active >= 0 && hits[active] ? go(path(hitPath(hits[active]!))) : all(); }}>
      <input className="input max-w-md" type="search" placeholder="Search holdings, people, accounts, documents…" aria-label="Search" value={q}
        role="combobox" aria-expanded={show} aria-controls={listId} aria-autocomplete="list" aria-activedescendant={active >= 0 ? `${listId}-${active}` : undefined}
        onChange={(e) => { setQ(e.target.value); setOpen(true); }} onFocus={() => setOpen(true)}
        onKeyDown={(e) => {
          if (e.key === 'ArrowDown') { e.preventDefault(); setOpen(true); setActive((a) => Math.min(hits.length, a + 1)); }
          else if (e.key === 'ArrowUp') { e.preventDefault(); setActive((a) => Math.max(-1, a - 1)); }
          else if (e.key === 'Escape') setOpen(false);
        }} />
      {show && (
        <div id={listId} role="listbox" aria-label="Suggestions" className="absolute left-0 top-full z-40 mt-1 w-full max-w-md overflow-hidden rounded-xl border border-line bg-surface shadow-lg">
          {debounced.length > 1 && res.isLoading && <p className="px-4 py-3 text-sm text-muted">Searching…</p>}
          {!res.isLoading && hits.length === 0 && debounced.length > 1 && <p className="px-4 py-3 text-sm text-muted">No matches for “{debounced}”.</p>}
          <ul>{hits.map((h, i) => (
            <li key={`${h.type}${h.id}`} id={`${listId}-${i}`} role="option" aria-selected={active === i}>
              <button type="button" className={`flex w-full items-center justify-between gap-3 px-4 py-2 text-left text-sm ${active === i ? 'bg-pine-tint' : 'hover:bg-sunken'}`}
                onMouseEnter={() => setActive(i)} onClick={() => go(path(hitPath(h)))}>
                <span className="min-w-0 truncate">{h.type === 'security' && h.symbol ? <><span className="font-semibold">{h.symbol}</span><span className="text-muted">{h.title.slice(h.symbol.length)}</span></> : h.title}</span>
                <span className="shrink-0 text-right text-xs text-muted">{h.value != null ? <span className="num text-ink">{money(h.value, { compact: true })}</span> : h.label}</span>
              </button>
            </li>
          ))}</ul>
          <button type="button" id={`${listId}-${hits.length}`} className={`block w-full border-t border-line px-4 py-2 text-left text-xs ${active === hits.length ? 'bg-pine-tint' : 'text-pine hover:bg-sunken'}`} onClick={all}>
            See all results for “{q.trim()}” →</button>
        </div>
      )}
    </form>
  );
}

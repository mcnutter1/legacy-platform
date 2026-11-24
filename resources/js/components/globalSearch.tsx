import { useEffect, useId, useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { recordPath } from '../lib/paths';
import { money } from '../lib/format';
import { securityPath } from './investments';

export interface Hit { type: string; label: string; id: string; title: string; symbol?: string | null; value?: string; accounts?: number }

export const hitPath = (h: Hit) => (h.type === 'security' ? securityPath(h.symbol ?? h.id) : recordPath(h.type, h.id));

/** Collapsible top-bar search (opens on click, "/" or ⌘K) with suggestions as you type: holdings first, then records. Enter opens all results. */
export function GlobalSearch() {
  const { path } = useWorkspace();
  const nav = useNavigate();
  const [q, setQ] = useState('');
  const [debounced, setDebounced] = useState('');
  const [open, setOpen] = useState(false);
  const [expanded, setExpanded] = useState(false);
  const [active, setActive] = useState(-1);
  const root = useRef<HTMLFormElement>(null);
  const input = useRef<HTMLInputElement>(null);
  const listId = useId();
  useEffect(() => { const t = setTimeout(() => setDebounced(q.trim()), 180); return () => clearTimeout(t); }, [q]);
  const res = useWsQuery<Hit[]>(['search', debounced], 'search', { query: { q: debounced }, enabled: debounced.length > 1, staleTime: 30_000 });
  const hits = (debounced.length > 1 ? res.data ?? [] : []).slice(0, 8);
  useEffect(() => setActive(-1), [debounced]);
  const collapse = () => { setOpen(false); setExpanded(false); setQ(''); };
  const expand = () => { setExpanded(true); setOpen(true); requestAnimationFrame(() => input.current?.focus()); };
  useEffect(() => {
    const close = (e: MouseEvent) => { if (!root.current?.contains(e.target as Node)) { setOpen(false); if (!input.current?.value) setExpanded(false); } };
    const key = (e: KeyboardEvent) => {
      const typing = e.target instanceof HTMLElement && (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName) || e.target.isContentEditable);
      if ((e.key === 'k' && (e.metaKey || e.ctrlKey)) || (e.key === '/' && !typing)) { e.preventDefault(); expand(); }
    };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', key);
    return () => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', key); };
  }, []);
  const go = (to: string) => { collapse(); nav(to); };
  const all = () => q.trim().length > 1 && go(`${path('search')}?q=${encodeURIComponent(q.trim())}`);
  const show = open && q.trim().length > 1;
  return (
    <form ref={root} role="search" className="relative flex shrink-0 justify-end" onSubmit={(e) => { e.preventDefault(); active >= 0 && hits[active] ? go(path(hitPath(hits[active]!))) : all(); }}>
      <div className={`flex h-9 items-center overflow-hidden rounded-full border transition-all duration-200 ease-out ${expanded ? 'w-[min(22rem,calc(100vw-7rem))] border-line-strong bg-surface shadow-sm' : 'w-9 border-transparent hover:bg-sunken'}`}>
        <button type="button" className="flex h-9 w-9 shrink-0 items-center justify-center text-ink-soft" aria-label="Open search" aria-expanded={expanded} onClick={() => (expanded ? input.current?.focus() : expand())}>
          <svg viewBox="0 0 20 20" className="h-[18px] w-[18px]" fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true"><circle cx="8.5" cy="8.5" r="5.5" /><path d="m13 13 4 4" strokeLinecap="round" /></svg>
        </button>
        <input ref={input} className={`h-full min-w-0 flex-1 border-0 bg-transparent pr-2 text-sm text-ink outline-none placeholder:text-muted ${expanded ? '' : 'pointer-events-none'}`} tabIndex={expanded ? 0 : -1}
          type="search" placeholder="Search holdings, people, accounts…" aria-label="Search" value={q}
          role="combobox" aria-expanded={show} aria-controls={listId} aria-autocomplete="list" aria-activedescendant={active >= 0 ? `${listId}-${active}` : undefined}
          onChange={(e) => { setQ(e.target.value); setOpen(true); }} onFocus={() => setOpen(true)}
          onKeyDown={(e) => {
            if (e.key === 'ArrowDown') { e.preventDefault(); setOpen(true); setActive((a) => Math.min(hits.length, a + 1)); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); setActive((a) => Math.max(-1, a - 1)); }
            else if (e.key === 'Escape') { collapse(); input.current?.blur(); }
          }} />
        {expanded && !q && <kbd className="mr-3 hidden rounded border border-line px-1.5 text-[10px] text-muted sm:inline">⌘K</kbd>}
      </div>
      {show && (
        <div id={listId} role="listbox" aria-label="Suggestions" className="absolute right-0 top-full z-40 mt-2 w-[min(26rem,calc(100vw-2rem))] overflow-hidden rounded-xl border border-line bg-surface shadow-lg">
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

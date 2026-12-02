import { useEffect, useId, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { useMeta, useResource, useResourceList } from '../api/hooks';
import type { AnyRecord, FieldMeta } from '../api/types';

export interface PickOption { id: string; title: string; subtitle?: string | null; badge?: string | null }

const str = (v: unknown) => (v == null ? '' : String(v));

/** A record as a picker option: what it is, plus a detail line to tell similar records apart. */
export const recordOption = (r: AnyRecord, extra?: string | null): PickOption => ({
  id: r.id, title: str(r._title) || 'Untitled record', subtitle: [str(r._subtitle), extra].filter(Boolean).join(' · ') || null,
});

function OptionBody({ o }: { o: PickOption }) {
  return (
    <span className="min-w-0 flex-1 text-left">
      <span className="flex items-center gap-2"><span className="truncate font-medium text-ink">{o.title}</span>{o.badge && <span className="badge shrink-0">{o.badge}</span>}</span>
      {o.subtitle && <span className="block truncate text-xs font-normal text-muted">{o.subtitle}</span>}
    </span>
  );
}

/**
 * The standard picker for anything that links to another record: a searchable, keyboard-accessible listbox whose
 * options show a title and a detail line. `RefPicker` feeds it from the API; pass `options` directly for curated lists.
 */
export function Combobox({ options, value, onChange, selected, loading, required, disabled, placeholder = '— Select —', clearLabel, label, footer, onSearch, emptyText }: {
  options: PickOption[]; value: string; onChange: (v: string) => void; selected?: PickOption | null; loading?: boolean; required?: boolean; disabled?: boolean;
  placeholder?: string; clearLabel?: string; label?: string; footer?: ReactNode; onSearch?: (term: string) => void; emptyText?: string;
}) {
  const [open, setOpen] = useState(false);
  const [search, setSearch] = useState('');
  const [active, setActive] = useState(0);
  const root = useRef<HTMLDivElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);
  const listId = useId();
  useEffect(() => { if (!onSearch) return; const t = setTimeout(() => onSearch(search.trim()), 250); return () => clearTimeout(t); }, [search, onSearch]);
  const shown = useMemo(() => {
    const term = search.trim().toLowerCase();
    return term ? options.filter((o) => `${o.title} ${o.subtitle ?? ''} ${o.badge ?? ''}`.toLowerCase().includes(term)) : options;
  }, [options, search]);
  const allowClear = !required && !!value;
  const items: (PickOption | null)[] = [...(allowClear ? [null] : []), ...shown];
  const current = selected ?? options.find((o) => o.id === value) ?? null;

  useEffect(() => {
    if (!open) return;
    const away = (e: MouseEvent) => { if (!root.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', away);
    return () => document.removeEventListener('mousedown', away);
  }, [open]);
  useEffect(() => { setActive(0); }, [search, open]);
  useEffect(() => { if (open) document.getElementById(`${listId}-${active}`)?.scrollIntoView({ block: 'nearest' }); }, [active, open, listId]);

  const pick = (o: PickOption | null) => { onChange(o?.id ?? ''); setOpen(false); setSearch(''); trigger.current?.focus(); };
  const onKey = (e: KeyboardEvent) => {
    if (!open) return;
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); setOpen(false); trigger.current?.focus(); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); setActive((a) => Math.min(items.length - 1, a + 1)); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setActive((a) => Math.max(0, a - 1)); }
    else if (e.key === 'Enter') { e.preventDefault(); if (items[active] !== undefined) pick(items[active]!); }
  };

  return (
    <div className="dropdown w-full" ref={root} onKeyDown={onKey}>
      <button ref={trigger} type="button" className="dropdown-trigger w-full py-1.5" disabled={disabled} aria-haspopup="listbox" aria-expanded={open} aria-controls={listId}
        aria-label={label ? `${label}: ${current?.title ?? 'none selected'}` : undefined} onClick={() => setOpen((o) => !o)}
        onKeyDown={(e) => { if (!open && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) { e.preventDefault(); setOpen(true); } }}>
        {value ? (current ? <OptionBody o={current} /> : <span className="text-muted">{loading ? 'Loading…' : 'Restricted record'}</span>) : <span className="text-muted">{placeholder}</span>}
      </button>
      {/* Lets the browser enforce `required` on the surrounding form. */}
      <input className="sr-only" tabIndex={-1} aria-hidden="true" required={required} value={value ? "selected" : ""} onChange={() => undefined} onFocus={() => trigger.current?.focus()} />
      {open && (
        // preventDefault: inside a <label>, a click would otherwise re-activate the trigger and reopen the panel.
        <div className="dropdown-panel left-0 right-auto w-full min-w-72 sm:min-w-96" onClick={(e) => e.preventDefault()}>
          <div className="border-b border-line p-2">
            <input type="search" autoFocus className="w-full rounded-md border border-line px-2 py-1.5 text-sm" placeholder="Search…" value={search}
              onChange={(e) => setSearch(e.target.value)} aria-label={label ? `Search ${label}` : 'Search'} aria-controls={listId}
              aria-activedescendant={items.length ? `${listId}-${active}` : undefined} />
          </div>
          <ul id={listId} role="listbox" aria-label={label} className="max-h-80 overflow-y-auto py-1">
            {loading && <li className="px-4 py-3 text-sm text-muted">Loading…</li>}
            {!loading && items.length === 0 && <li className="px-4 py-3 text-sm text-muted">{search ? 'Nothing matches.' : (emptyText ?? 'Nothing to choose from.')}</li>}
            {items.map((o, i) => (
              <li key={o?.id ?? '__clear'} id={`${listId}-${i}`} role="option" aria-selected={(o?.id ?? '') === value}
                className={`dropdown-option items-start ${i === active ? 'bg-sunken' : ''}`}
                onMouseEnter={() => setActive(i)} onMouseDown={(e) => e.preventDefault()} onClick={() => pick(o)}>
                {o ? <OptionBody o={o} /> : <span className="text-muted">{clearLabel ?? 'Clear selection'}</span>}
                {o && o.id === value && <span aria-hidden className="text-pine">✓</span>}
              </li>
            ))}
          </ul>
          {footer && <div className="dropdown-footer">{footer}</div>}
        </div>
      )}
    </div>
  );
}

/** Combobox over a resource type, optionally narrowed (`filter`) and hiding the record being edited (`exclude`). */
export function RefPicker({ type, value, onChange, required, disabled, filter, exclude, placeholder, clearLabel, label, filterNote, only }: {
  type: string; value: string; onChange: (v: string) => void; required?: boolean; disabled?: boolean; filter?: Record<string, string>; exclude?: string;
  placeholder?: string; clearLabel?: string; label?: string; filterNote?: string; only?: (r: AnyRecord) => boolean;
}) {
  const meta = useMeta();
  const searchable = !!meta.data?.resources[type]?.searchable;
  const [term, setTerm] = useState('');
  const [touched, setTouched] = useState(false);
  const list = useResourceList(type, { limit: 200, filter: filter ?? {}, q: searchable ? term : undefined }, !!type && touched);
  const selected = useResource(type, value || undefined);
  const options = useMemo(() => (list.data?.data ?? []).filter((r) => r.id !== exclude && (!only || only(r))).map((r) => recordOption(r)), [list.data, exclude, only]);
  const more = !!list.data?.next_cursor;
  if (!type) return <button type="button" className="dropdown-trigger w-full" disabled><span className="text-muted">Choose a type first</span></button>;
  return (
    <div onFocusCapture={() => setTouched(true)} onPointerDownCapture={() => setTouched(true)}>
      <Combobox options={options} value={value} onChange={onChange} selected={selected.data ? recordOption(selected.data) : null} loading={list.isLoading || selected.isLoading}
        required={required} disabled={disabled} placeholder={placeholder} clearLabel={clearLabel} label={label} onSearch={searchable ? setTerm : undefined}
        footer={filterNote || more ? <>{filterNote && <p>{filterNote}</p>}{more && <p>Showing the first 200{searchable ? ' — type to search for more' : ''}.</p>}</> : undefined} />
    </div>
  );
}

/** Resolves a field's Registry `ref_filter` against the form's current values ("grant_id.person_id" reads the linked grant). */
export function useRefFilter(field: FieldMeta, fields: FieldMeta[], vals: Record<string, unknown>): { filter: Record<string, string>; note?: string } {
  const rules = field.ref_filter ?? {};
  const dotted = Object.values(rules).find((p) => p.includes('.'));
  const src = (dotted ?? '').split('.')[0] ?? '';
  const srcType = fields.find((f) => f.name === src)?.ref ?? '';
  const linked = useResource(srcType, dotted && vals[src] ? String(vals[src]) : undefined);
  const filter: Record<string, string> = {};
  const by: string[] = [];
  for (const [target, path] of Object.entries(rules)) {
    const [s = '', sub] = path.split('.');
    const v = sub ? (linked.data as Record<string, unknown> | undefined)?.[sub] : vals[s];
    if (v != null && v !== '') { filter[target] = String(v); by.push(s.replace(/_id$/, '').replace(/_/g, ' ')); }
  }
  return { filter, note: by.length ? `Showing only records for the selected ${[...new Set(by)].join(' and ')}.` : undefined };
}

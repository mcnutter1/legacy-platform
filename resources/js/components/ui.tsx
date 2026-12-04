import { useContext, useEffect, useId, useRef, useState, useSyncExternalStore, type ReactNode, type KeyboardEvent } from 'react';
import { Link, useLocation } from 'react-router';
import { ApiError } from '../api/client';
import { WorkspaceContext } from '../app/workspace';
import { sectionOf } from '../app/nav';
import { humanize, money } from '../lib/format';

export interface Crumb { label: string; to?: string }

/** The current page's title and parent crumbs, published by PageHeader and shown in the top bar. */
let page: { title: string; trail: Crumb[]; path: string } | null = null;
const listeners = new Set<() => void>();
const pageStore = {
  set(v: typeof page) { page = v; listeners.forEach((l) => l()); },
  subscribe(l: () => void) { listeners.add(l); return () => { listeners.delete(l); }; },
  get: () => page,
};

/** Home › section › (parents) › this page, derived from the URL; pages pass `crumbs` to PageHeader for parents in between. */
export function Breadcrumbs() {
  const ws = useContext(WorkspaceContext);
  const loc = useLocation();
  const p = useSyncExternalStore(pageStore.subscribe, pageStore.get);
  if (!ws) return null;
  const rel = loc.pathname.replace(/^\/w\/[^/]+\/?/, '').replace(/\/$/, '');
  if (!rel || rel === 'home') return null;
  const items: Crumb[] = [{ label: 'Home', to: 'home' }];
  const sec = sectionOf(rel);
  if (sec?.to.includes('/')) {
    const parent = sectionOf(sec.to.split('/')[0]!);
    if (parent) items.push({ label: parent.label, to: parent.to });
  }
  const current = p?.path === loc.pathname ? p : null;
  if (sec && sec.to !== rel) items.push({ label: sec.label, to: sec.to });
  items.push(...(current?.trail ?? []));
  const title = current?.title ?? (sec && sec.to === rel ? sec.label : '');
  const parent = [...items].reverse().find((c) => c.to);
  return (
    <nav aria-label="Breadcrumb" className="min-w-0 flex-1">
      {parent && <Link className="inline-flex items-center gap-1 text-sm text-ink-soft hover:text-pine sm:hidden" to={ws.path(parent.to!)}><span aria-hidden="true">‹</span>{parent.label}</Link>}
      <ol className="hidden min-w-0 items-center gap-1.5 text-sm text-muted sm:flex">
        {items.map((c, i) => (
          <li key={i} className="flex shrink-0 items-center gap-1.5">
            {c.to ? <Link className="whitespace-nowrap rounded px-1 py-0.5 hover:bg-sunken hover:text-pine" to={ws.path(c.to)}>{c.label}</Link> : <span className="whitespace-nowrap">{c.label}</span>}
            <span aria-hidden="true" className="text-line-strong">/</span>
          </li>
        ))}
        {title && <li aria-current="page" className="min-w-0 truncate px-1 font-medium text-ink">{title}</li>}
      </ol>
    </nav>
  );
}

/** Names the current page in the breadcrumb (PageHeader does this; pages with their own header call it directly). */
export function usePageTitle(title: string, crumbs?: Crumb[]) {
  const loc = useLocation();
  const trailKey = JSON.stringify(crumbs ?? []);
  useEffect(() => {
    pageStore.set({ title, trail: JSON.parse(trailKey) as Crumb[], path: loc.pathname });
    return () => pageStore.set(null);
  }, [title, trailKey, loc.pathname]);
}

export function PageHeader({ eyebrow, title, description, actions, crumbs, scope, leading }: { eyebrow?: string; title: string; description?: ReactNode; actions?: ReactNode; crumbs?: Crumb[]; scope?: ReactNode;
  /** A logo or mark shown before the title (e.g. the company behind an account). */
  leading?: ReactNode }) {
  usePageTitle(title, crumbs);
  return (
    <header className="mb-6 flex flex-col gap-4 sm:mb-8 sm:flex-row sm:items-end sm:justify-between">
      <div className="min-w-0 flex-1">
        <div className="flex items-start justify-between gap-3">
          <div className="flex min-w-0 items-center gap-3">
            {leading && <div className="shrink-0">{leading}</div>}
            <div className="min-w-0">
              {eyebrow && <p className="eyebrow mb-1">{eyebrow}</p>}
              <h1 className="text-2xl leading-tight sm:text-3xl">{title}</h1>
            </div>
          </div>
          {scope && <div className="flex shrink-0 flex-wrap items-center justify-end gap-2">{scope}</div>}
        </div>
        {description && <div className="mt-2 max-w-2xl text-sm text-muted">{description}</div>}
      </div>
      {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
    </header>
  );
}

/** Opens a formatted PDF report of a property, asset, business, job, insurance policy or claim in a new tab (print or save from there). */
export function PrintButton({ subject, id }: { subject: 'property' | 'asset' | 'business' | 'employment' | 'policy' | 'claim'; id: string }) {
  const ws = useContext(WorkspaceContext);
  if (!ws || !id) return null;
  return (
    <a className="btn-secondary btn-sm" href={`/api/v1/workspaces/${ws.id}/print/${subject}/${id}`} target="_blank" rel="noopener noreferrer"
      title="Open a printable PDF report of this record">Print to PDF</a>
  );
}

export interface StatItem { label: string; value: ReactNode; hint?: ReactNode; tone?: 'positive' | 'negative' | 'neutral' }

/** A tab's lead-in: one sentence (the tab itself is the visible heading) and its key figures in a quiet band. */
export function TabIntro({ title, description, facts = [], actions }: { title: string; description?: ReactNode; facts?: StatItem[]; actions?: ReactNode }) {
  const color = (t?: StatItem['tone']) => (t === 'positive' ? 'text-positive' : t === 'negative' ? 'text-negative' : 'text-ink');
  return (
    <div className="space-y-3">
      <h2 className="sr-only">{title}</h2>
      {(description || actions) && (
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
          {description && <p className="min-w-0 max-w-3xl text-sm text-ink-soft">{description}</p>}
          {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
        </div>
      )}
      {facts.length > 0 && (
        <dl className="flex flex-wrap gap-2">
          {facts.map((f) => (
            <div key={f.label} className="flex min-w-0 items-baseline gap-1.5 rounded-full border border-line bg-surface px-3 py-1 text-sm">
              <dt className="text-muted">{f.label}</dt>
              <dd className={`num font-semibold ${color(f.tone)}`}>{f.value}</dd>
              {f.hint && <dd className="truncate text-xs text-muted">· {f.hint}</dd>}
            </div>
          ))}
        </dl>
      )}
    </div>
  );
}

/** A row of key figures in one card: the first figure leads on phones, the rest sit two-up beneath it. */
export function StatPanel({ items }: { items: StatItem[] }) {
  const color = (t?: StatItem['tone']) => (t === 'positive' ? 'text-positive' : t === 'negative' ? 'text-negative' : 'text-ink');
  return (
    <section className="card grid grid-cols-2 lg:grid-flow-col lg:grid-cols-none lg:auto-cols-fr lg:divide-x lg:divide-line">
      {items.map((s, i) => (
        <div key={s.label} className={`min-w-0 px-4 py-3 sm:px-5 sm:py-4 ${i === 0 ? 'col-span-2 border-b border-line lg:col-span-1 lg:border-b-0' : 'border-line [&:nth-child(even)]:border-r lg:[&:nth-child(even)]:border-r-0'} ${i > 2 ? 'border-t lg:border-t-0' : ''}`}>
          <p className="eyebrow">{s.label}</p>
          <p className={`num mt-1 font-serif ${i === 0 ? 'text-3xl' : 'text-xl sm:text-2xl'} ${color(s.tone)}`}>{s.value}</p>
          {s.hint && <div className="mt-0.5 text-xs text-muted">{s.hint}</div>}
        </div>
      ))}
    </section>
  );
}

export function Card({ title, actions, children, className = '', pad = true, subtitle }: { title?: ReactNode; subtitle?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string; pad?: boolean }) {
  return (
    <section className={`card ${className}`}>
      {(title || actions) && (
        <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-5 py-4 sm:px-6">
          <div>
            {title && <h2 className="text-lg">{title}</h2>}
            {subtitle && <p className="mt-0.5 text-xs text-muted">{subtitle}</p>}
          </div>
          {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
        </div>
      )}
      <div className={pad ? 'card-pad' : ''}>{children}</div>
    </section>
  );
}

export function Stat({ label, value, hint, tone }: { label: string; value: ReactNode; hint?: ReactNode; tone?: 'positive' | 'negative' | 'neutral' }) {
  const color = tone === 'positive' ? 'text-positive' : tone === 'negative' ? 'text-negative' : 'text-ink';
  return (
    <div className="stat card card-pad min-w-0">
      <p className="eyebrow">{label}</p>
      <p className={`num mt-2 font-serif text-2xl sm:text-3xl ${typeof value === 'string' && /[a-z]{3}/i.test(value) ? 'whitespace-normal break-words' : ''} ${color}`}>{value}</p>
      {hint && <p className="mt-1 text-xs text-muted">{hint}</p>}
    </div>
  );
}

export function Money({ value, cents, compact, className = '', sign }: { value: string | number | null | undefined; cents?: boolean; compact?: boolean; className?: string; sign?: boolean }) {
  const neg = value !== null && value !== undefined && Number(value) < 0;
  return <span className={`num ${neg ? 'text-negative' : ''} ${className}`}>{money(value, { cents, compact, sign })}</span>;
}

const STATUS: Record<string, string> = {
  calculated: 'bg-positive/10 text-positive', reconciled: 'bg-positive/10 text-positive', cpa_reviewed: 'bg-pine text-white', succeeded: 'bg-positive/10 text-positive',
  completed: 'bg-positive/10 text-positive', approved: 'bg-positive/10 text-positive', committed: 'bg-positive/10 text-positive', ready: 'bg-positive/10 text-positive',
  clean: 'bg-positive/10 text-positive', active: 'bg-positive/10 text-positive', accepted: 'bg-positive/10 text-positive', resolved: 'bg-positive/10 text-positive', closed: 'bg-pine-tint text-pine',
  estimate: 'bg-gold-tint text-warning', draft: 'bg-sunken text-ink-soft', pending: 'bg-sunken text-ink-soft', queued: 'bg-sunken text-ink-soft', leased: 'bg-info/10 text-info',
  previewed: 'bg-info/10 text-info', needs_review: 'bg-gold-tint text-warning', open: 'bg-gold-tint text-warning', quarantined: 'bg-gold-tint text-warning', retryable: 'bg-gold-tint text-warning',
  unsupported: 'bg-negative/10 text-negative', failed: 'bg-negative/10 text-negative', rejected: 'bg-negative/10 text-negative', timed_out: 'bg-negative/10 text-negative',
  reversed: 'bg-sunken text-muted', superseded: 'bg-sunken text-muted', cancelled: 'bg-sunken text-muted', archived: 'bg-sunken text-muted', high: 'bg-negative/10 text-negative',
};

export function StatusBadge({ status, label }: { status: string | null | undefined; label?: string }) {
  if (!status) return null;
  return <span className={`badge ${STATUS[status] ?? 'bg-sunken text-ink-soft'}`}>{label ?? humanize(status)}</span>;
}

export function Empty({ title, children, action }: { title: string; children?: ReactNode; action?: ReactNode }) {
  return (
    <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-line-strong px-6 py-12 text-center">
      <p className="font-serif text-lg">{title}</p>
      {children && <div className="mt-2 max-w-md text-sm text-muted">{children}</div>}
      {action && <div className="mt-5">{action}</div>}
    </div>
  );
}

export function ErrorState({ error, retry }: { error: unknown; retry?: () => void }) {
  const e = error instanceof ApiError ? error : null;
  const denied = e?.status === 403 || e?.status === 404;
  return (
    <div role="alert" className="rounded-xl border border-negative/20 bg-negative/5 px-5 py-4 text-sm">
      <p className="font-medium text-negative">{denied ? 'Not available' : 'Something went wrong'}</p>
      <p className="mt-1 text-ink-soft">{denied ? 'This information is outside your access, or it no longer exists.' : (e?.message ?? 'The request could not be completed.')}</p>
      {e?.correlationId && <p className="mt-1 text-xs text-muted">Reference {e.correlationId}</p>}
      {retry && !denied && <button className="btn-secondary btn-sm mt-3" onClick={retry}>Try again</button>}
    </div>
  );
}

export function Loading({ rows = 3, label = 'Loading' }: { rows?: number; label?: string }) {
  return (
    <div role="status" aria-label={label} className="space-y-3">
      {Array.from({ length: rows }).map((_, i) => (
        <div key={i} className="h-5 animate-pulse rounded bg-sunken" style={{ width: `${90 - i * 12}%` }} />
      ))}
      <span className="sr-only">{label}…</span>
    </div>
  );
}

export function Query<T>({ q, children, empty }: { q: { isLoading: boolean; error: unknown; data: T | undefined; refetch: () => unknown }; children: (d: T) => ReactNode; empty?: ReactNode }) {
  if (q.isLoading) return <Loading />;
  if (q.error) return <ErrorState error={q.error} retry={() => q.refetch()} />;
  if (q.data === undefined || (Array.isArray(q.data) && q.data.length === 0 && empty)) return <>{empty ?? null}</>;
  return <>{children(q.data)}</>;
}

export function Dialog({ open, onClose, title, children, wide }: { open: boolean; onClose: () => void; title: string; children: ReactNode; wide?: boolean }) {
  const ref = useRef<HTMLDialogElement>(null);
  const id = useId();
  useEffect(() => {
    const d = ref.current;
    if (!d) return;
    if (open && !d.open) d.showModal();
    if (!open && d.open) d.close();
  }, [open]);
  return (
    <dialog
      ref={ref}
      aria-labelledby={id}
      onClose={onClose}
      onCancel={(e) => { e.preventDefault(); onClose(); }}
      className={`m-auto w-[calc(100%-2rem)] ${wide ? 'max-w-4xl' : 'max-w-lg'} rounded-2xl border border-line bg-surface p-0 text-ink shadow-xl backdrop:bg-ink/40`}
    >
      {open && (
        <div>
          <div className="flex items-center justify-between border-b border-line px-6 py-4">
            <h2 id={id} className="text-xl">{title}</h2>
            <button className="btn-ghost -mr-2 h-11 w-11 shrink-0 p-0 text-2xl leading-none" onClick={onClose} aria-label="Close">✕</button>
          </div>
          <div className="max-h-[75vh] overflow-y-auto px-6 py-5">{children}</div>
        </div>
      )}
    </dialog>
  );
}

/**
 * Tab strip that scrolls sideways when the tabs don't fit: a mouse wheel scrolls it horizontally, edge buttons and
 * fades show there is more, the selected tab is kept in view, and arrow / Home / End keys move between tabs.
 */
export function Tabs({ tabs, value, onChange }: { tabs: { id: string; label: string; count?: number }[]; value: string; onChange: (id: string) => void }) {
  const ref = useRef<HTMLDivElement>(null);
  const [edges, setEdges] = useState({ left: false, right: false });
  const measure = () => {
    const el = ref.current;
    if (!el) return;
    const left = el.scrollLeft > 1;
    const right = el.scrollLeft + el.clientWidth < el.scrollWidth - 1;
    setEdges((e) => (e.left === left && e.right === right ? e : { left, right }));
  };
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    measure();
    // A vertical wheel scrolls the strip sideways while it can move; at either end the page scrolls as usual.
    const wheel = (ev: WheelEvent) => {
      if (el.scrollWidth <= el.clientWidth || Math.abs(ev.deltaX) > Math.abs(ev.deltaY)) return;
      const max = el.scrollWidth - el.clientWidth;
      if ((ev.deltaY < 0 && el.scrollLeft <= 0) || (ev.deltaY > 0 && el.scrollLeft >= max - 1)) return;
      ev.preventDefault();
      el.scrollLeft += ev.deltaY;
    };
    const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(measure) : null;
    ro?.observe(el);
    el.addEventListener('wheel', wheel, { passive: false });
    el.addEventListener('scroll', measure, { passive: true });
    return () => { ro?.disconnect(); el.removeEventListener('wheel', wheel); el.removeEventListener('scroll', measure); };
  }, [tabs.length]);
  useEffect(() => {
    ref.current?.querySelector<HTMLElement>('[aria-selected="true"]')?.scrollIntoView?.({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
  }, [value]);
  const nudge = (dir: 1 | -1) => ref.current?.scrollBy({ left: dir * ref.current.clientWidth * 0.7, behavior: 'smooth' });
  const keys = (e: KeyboardEvent) => {
    const i = tabs.findIndex((t) => t.id === value);
    const next = e.key === 'ArrowRight' ? i + 1 : e.key === 'ArrowLeft' ? i - 1 : e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : null;
    if (next === null || !tabs.length) return;
    e.preventDefault();
    const t = tabs[(next + tabs.length) % tabs.length]!;
    onChange(t.id);
    requestAnimationFrame(() => ref.current?.querySelector<HTMLElement>(`[data-tab="${CSS.escape(t.id)}"]`)?.focus());
  };
  const edge = 'absolute inset-y-0 z-10 flex w-9 items-center text-ink-soft hover:text-ink';
  return (
    <div className="relative mb-5 border-b border-line">
      {edges.left && <button type="button" tabIndex={-1} aria-hidden onClick={() => nudge(-1)}
        className={`${edge} left-0 justify-start bg-gradient-to-r from-canvas via-canvas/90 to-transparent`}>‹</button>}
      <div ref={ref} role="tablist" onKeyDown={keys} className="no-scrollbar flex gap-1 overflow-x-auto overscroll-x-contain scroll-smooth">
        {tabs.map((t) => (
          <button
            key={t.id}
            data-tab={t.id}
            role="tab"
            aria-selected={value === t.id}
            tabIndex={value === t.id ? 0 : -1}
            onClick={() => onChange(t.id)}
            className={`-mb-px min-h-11 shrink-0 whitespace-nowrap border-b-2 px-3 text-sm ${value === t.id ? 'border-pine font-medium text-ink' : 'border-transparent text-muted hover:text-ink'}`}
          >
            {t.label}
            {t.count !== undefined && <span className="ml-1.5 rounded-full bg-sunken px-1.5 text-xs">{t.count}</span>}
          </button>
        ))}
      </div>
      {edges.right && <button type="button" tabIndex={-1} aria-hidden onClick={() => nudge(1)}
        className={`${edge} right-0 justify-end bg-gradient-to-l from-canvas via-canvas/90 to-transparent`}>›</button>}
    </div>
  );
}

export function FormError({ error }: { error: unknown }) {
  if (!error) return null;
  const e = error instanceof ApiError ? error : null;
  return (
    <div role="alert" className="rounded-lg bg-negative/5 px-3 py-2 text-sm text-negative">
      {e?.message ?? 'Could not save.'}
      {e?.code === 'conflict' && <span className="block text-xs">Someone else changed this record. Close and reopen to see the latest version.</span>}
    </div>
  );
}

export function Notice({ tone = 'info', children }: { tone?: 'info' | 'warning' | 'success' | 'danger'; children: ReactNode }) {
  const c = { info: 'border-info/20 bg-info/5 text-info', warning: 'border-gold/30 bg-gold-tint text-warning', success: 'border-positive/20 bg-positive/5 text-positive', danger: 'border-negative/20 bg-negative/5 text-negative' }[tone];
  return <div className={`rounded-lg border px-4 py-3 text-sm ${c}`}>{children}</div>;
}

/** Numeric text input that keeps what's typed ("12.", "0.0") while reporting the parsed number; resyncs when the value changes elsewhere. */
export function DecimalInput({ value, onChange, className, ...rest }: { value: number | null | undefined; onChange: (v: number | undefined) => void; className?: string; 'aria-label'?: string; placeholder?: string }) {
  const [text, setText] = useState(value == null ? '' : String(value));
  const last = useRef(value);
  if (last.current !== value && Number(text.replace(/[$,%\s]/g, '')) !== value) {
    last.current = value;
    setText(value == null ? '' : String(value));
  }
  return (
    <input inputMode="decimal" className={className} value={text} {...rest}
      onChange={(e) => {
        const t = e.target.value;
        if (!/^-?[\d,$\s]*\.?\d*%?$/.test(t)) return;
        setText(t);
        const clean = t.replace(/[$,%\s]/g, '');
        const n = clean === '' || clean === '-' || clean === '.' ? undefined : Number(clean);
        last.current = n;
        onChange(n);
      }} />
  );
}

export function KeyValue({ items }: { items: [string, ReactNode][] }) {
  return (
    <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
      {items.map(([k, v]) => (
        <div key={k} className="flex flex-col">
          <dt className="text-xs text-muted">{k}</dt>
          <dd className="mt-0.5">{v ?? '—'}</dd>
        </div>
      ))}
    </dl>
  );
}

export function useToggle(initial = false): [boolean, () => void, (v: boolean) => void] {
  const [v, set] = useState(initial);
  return [v, () => set((x) => !x), set];
}

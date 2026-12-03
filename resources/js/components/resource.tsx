import { ImageButton, Logo, Photo, type MediaImage } from './media';
import { useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { Link } from 'react-router';
import { ApiError, api, ws } from '../api/client';
import { useArchiveResource, useMeta, useResource, useResourceList, useSaveResource, useWsQuery } from '../api/hooks';
import type { AccessOverview, AnyRecord, FieldMeta, ResourceMeta } from '../api/types';
import { useWorkspace } from '../app/workspace';
import { date, humanize, money, num } from '../lib/format';
import { Dialog, Empty, ErrorState, FormError, Loading, StatusBadge } from './ui';
import { recordSources, SourceIcons } from './sources';
import { DocumentField } from './upload';
import { Segmented } from './trendChart';
import { useQuery } from '@tanstack/react-query';
import { RefPicker, useRefFilter } from './refPicker';

const MONEY = new Set(['m']);

/** Vault document type for a file attached from a record's form. */
function docTypeFor(type: string, vals: Record<string, unknown>): string {
  const kind = String(vals.kind ?? vals.form ?? '');
  if (type === 'person_documents') return /insurance|medicare/.test(kind) ? 'insurance_card' : 'id';
  if (type === 'estate_documents') return kind === 'will' || kind === 'codicil' ? 'will' : /trust/.test(kind) ? 'trust' : /poa/.test(kind) ? 'poa' : /healthcare/.test(kind) ? 'directive' : 'other';
  if (type === 'tax_documents') return /^W-2/.test(kind) ? 'w2' : /^1099/.test(kind) ? '1099' : /^K-1/.test(kind) ? 'k1' : 'tax_form';
  if (type === 'insurance_policies' || type === 'policy_coverages') return 'policy';
  if (type === 'equity_grants' || type === 'contracts') return 'contract';
  if (type === 'ownership_interests' || type === 'recorded_instruments') return 'deed';
  return 'other';
}
const DECIMAL = new Set(['q', 'p', 'r', 'f', 'pct']);

/** Label for a field given the record's kind, or null when that kind doesn't track it. */
export function variantLabel(meta: ResourceMeta, field: string, vals: Record<string, unknown>): string | null | undefined {
  const v = meta.variants;
  if (!v || !v.controls.includes(field)) return undefined;
  return v.kinds[String(vals[v.field] ?? '')]?.[field] ?? null;
}
// Rates are stored as fractions (0.065) but typed and shown as percentages (6.5).
const toPercent = (v: unknown) => String(Number((Number(v) * 100).toFixed(6)));
const fromPercent = (v: unknown) => String(Number((Number(v) / 100).toFixed(8)));

export function useScopes(domain?: string, action = 'write') {
  const q = useWsQuery<AccessOverview>(['access'], 'access', { staleTime: 60_000 });
  const scopes = (q.data?.scopes ?? []).filter((s) => !domain || (s.my_access[domain] ?? []).includes(action));
  return { ...q, scopes };
}

export function RefLabel({ type, id }: { type: string; id: string | null | undefined }) {
  const q = useResource(type, id ?? undefined);
  if (!id) return <span className="text-muted">—</span>;
  if (q.isLoading) return <span className="text-muted">…</span>;
  return <span title={q.data?._subtitle ?? undefined}>{q.data?._title ?? <span className="text-muted">Restricted</span>}</span>;
}

/** A link inside a clickable card or row: it stays clickable and doesn't open the record. */
export function CardLink({ to, children, className = '' }: { to: string; children: ReactNode; className?: string }) {
  const { path } = useWorkspace();
  return <Link to={path(to)} onClick={(e) => e.stopPropagation()} className={`link pointer-events-auto relative z-10 ${className}`}>{children}</Link>;
}

function DocumentLink({ id }: { id: string }) {
  const q = useResource('documents', id);
  return <CardLink to={`vault/${id}`}>{q.data?._title ?? (q.isLoading ? '…' : 'Open scan')}</CardLink>;
}

const POLY: Record<string, string> = {
  account: 'accounts', asset: 'assets', property: 'properties', liability: 'liabilities', policy: 'insurance_policies', entity: 'legal_entities',
  person: 'persons', trust: 'legal_entities', plan: 'plans', equity_grant: 'equity_grants', holding: 'holdings', document: 'documents', charity: 'contacts', employment: 'employments',
  improvement: 'property_improvements',
};

export function CellValue({ field, record }: { field: FieldMeta; record: AnyRecord }) {
  const v = record[field.name as keyof AnyRecord] as unknown;
  if ((record._redacted ?? []).includes(field.name)) return <span className="text-muted" title="Restricted">•••</span>;
  if (v === null || v === undefined || v === '') return <span className="text-muted">—</span>;
  if (field.type === 'ref' && field.ref === 'documents') return <DocumentLink id={String(v)} />;
  if (field.type === 'ref' && field.ref) return <RefLabel type={field.ref} id={String(v)} />;
  if (field.type === 'poly' && field.poly_type_field) {
    const t = POLY[String(record[field.poly_type_field as keyof AnyRecord] ?? '')];
    return t ? <RefLabel type={t} id={String(v)} /> : <span>{String(v)}</span>;
  }
  if (MONEY.has(field.type)) return <span className="num">{money(String(v), { cents: true })}</span>;
  if (field.type === 'f') return <span className="num">{(Number(v) * 100).toFixed(2)}%</span>;
  if (field.type === 'r') return <span className="num">{toPercent(v)}%</span>;
  if (DECIMAL.has(field.type)) return <span className="num">{num(String(v), 6)}</span>;
  if (field.type === 'd') return <span className="num">{date(String(v))}</span>;
  if (field.type === 'dt') return <span>{date(String(v))}</span>;
  if (field.type === 'b') return <span>{v ? 'Yes' : 'No'}</span>;
  if (field.name === 'status') return <StatusBadge status={String(v)} />;
  if (field.type === 'enum') return <span>{humanize(String(v))}</span>;
  if (field.type === 'j') return <code className="text-xs text-muted">{JSON.stringify(v).slice(0, 60)}</code>;
  return <span>{String(v)}</span>;
}

export function ResourceTable({ meta, rows, onSelect, columns }: { meta: ResourceMeta; rows: AnyRecord[]; onSelect?: (r: AnyRecord) => void; columns?: string[] }) {
  const cols = (columns ?? meta.list).map((c) => meta.fields.find((f) => f.name === c)).filter((f): f is FieldMeta => !!f);
  const withSources = rows.some((r) => recordSources(r) !== undefined);
  // Types that carry images (logo or photo) show a small mark beside the first column; initials when none was found.
  const withImages = rows.some((r) => '_image' in r);
  const mark = (r: AnyRecord) => {
    const img = (r as { _image?: MediaImage | null })._image;
    return img?.role === 'photo'
      ? <Photo image={img} alt="" credit={false} className="h-7 w-10 shrink-0 rounded" />
      : <Logo image={img} name={String(r._title ?? '')} size={24} />;
  };
  return (
    <div className="table-wrap">
      <table className="data-table">
        <thead>
          <tr>{withSources && <th scope="col" className="w-0">Source</th>}{cols.map((c) => <th key={c.name} scope="col">{humanize(c.name.replace(/_id$/, ''))}</th>)}</tr>
        </thead>
        <tbody>
          {rows.map((r) => (
            <tr key={r.id} className={onSelect ? 'cursor-pointer' : ''} onClick={() => onSelect?.(r)}>
              {withSources && <td><SourceIcons sources={recordSources(r)} size={18} /></td>}
              {cols.map((c, i) => (
                <td key={c.name} className={MONEY.has(c.type) || DECIMAL.has(c.type) ? 'text-right' : ''}>
                  {i === 0 && withImages ? <span className="inline-flex items-center gap-2">{mark(r)}{onSelect ? (
                    <button className="text-left underline-offset-4 hover:underline" onClick={(e) => { e.stopPropagation(); onSelect(r); }}>
                      <CellValue field={c} record={r} />
                    </button>
                  ) : <CellValue field={c} record={r} />}</span> : i === 0 && onSelect ? (
                    <button className="text-left underline-offset-4 hover:underline" onClick={(e) => { e.stopPropagation(); onSelect(r); }}>
                      <CellValue field={c} record={r} />
                    </button>
                  ) : <CellValue field={c} record={r} />}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function RefSelect({ field, value, onChange, typeOverride, fields, vals, recordId, recordType }: {
  field: FieldMeta; value: string; onChange: (v: string) => void; typeOverride?: string; fields: FieldMeta[]; vals: Record<string, unknown>; recordId?: string; recordType: string;
}) {
  const type = typeOverride ?? field.ref ?? '';
  const { filter, note } = useRefFilter(field, fields, vals);
  return <RefPicker type={type} value={value} onChange={onChange} required={field.required} filter={filter} filterNote={note}
    exclude={type === recordType ? recordId : undefined} label={humanize(field.name.replace(/_id$/, ''))} />;
}

export function ResourceForm({ meta, record, defaults = {}, hidden = [], onSaved, onCancel, suggestions = {} }: {
  meta: ResourceMeta; record?: AnyRecord; defaults?: Record<string, unknown>; hidden?: string[]; onSaved?: (r: AnyRecord) => void; onCancel?: () => void;
  /** Values offered (not enforced) for free-text fields, e.g. existing group names. */
  suggestions?: Record<string, string[]>;
}) {
  const save = useSaveResource(meta.type);
  const lists = useMeta().data?.options ?? {};
  const detailDefs = meta.variants?.details;
  const { scopes } = useScopes(meta.domain === 'dynamic' ? undefined : meta.domain);
  const editable = meta.fields.filter((f) => !f.readonly && !hidden.includes(f.name) && !(detailDefs && f.name === 'details'));
  const [vals, setVals] = useState<Record<string, unknown>>(() => {
    const init: Record<string, unknown> = { ...defaults };
    for (const f of meta.fields) {
      const v = record?.[f.name as keyof AnyRecord];
      if (v !== undefined) init[f.name] = detailDefs && f.name === 'details' ? (v ?? {}) : f.type === 'j' && v !== null ? JSON.stringify(v, null, 2) : f.type === 'r' && v !== null && v !== '' ? toPercent(v) : v;
    }
    if (!record && !meta.unscoped && scopes.length === 1) init.scope_id = scopes[0]?.id;
    return init;
  });
  const [jsonErr, setJsonErr] = useState<string | null>(null);
  const set = (k: string, v: unknown) => setVals((s) => ({ ...s, [k]: v }));
  const fieldErrors = save.error instanceof ApiError ? save.error.fieldErrors : {};

  const submit = (e: FormEvent) => {
    e.preventDefault();
    setJsonErr(null);
    const data: Record<string, unknown> = {};
    for (const f of editable) {
      if (f.derived_from && vals[f.derived_from]) continue;
      if (variantLabel(meta, f.name, vals) === null && !record) continue;
      let v = vals[f.name];
      if (v === undefined) continue;
      if (v === '' && !f.required) v = null;
      if ((MONEY.has(f.type) || DECIMAL.has(f.type)) && typeof v === 'string') v = v.replace(/\.$/, '').replace(/^(-?)\./, '$10.');
      if (f.type === 'j' && typeof v === 'string' && v.trim() !== '') {
        try { v = JSON.parse(v); } catch { setJsonErr(`${humanize(f.name)} must be valid JSON.`); return; }
      }
      if ((f.type === 'i' || f.type === 'y') && v !== null && v !== '') v = Number(v);
      if (f.type === 'r' && v !== null && v !== '') v = fromPercent(v);
      if (record && (JSON.stringify(v) === JSON.stringify(record[f.name as keyof AnyRecord]) || (f.type === 'r' && v !== null && Number(v) === Number(record[f.name as keyof AnyRecord])))) continue;
      data[f.name] = v;
    }
    for (const [k, v] of Object.entries(defaults)) if (!(k in data) && !record) data[k] = v;
    if (detailDefs) {
      const keys = Object.keys(detailDefs[String(vals[meta.variants!.field] ?? '')] ?? {});
      const cur = (vals.details ?? {}) as Record<string, unknown>;
      const next = Object.fromEntries(Object.entries(cur).filter(([k, v]) => (keys.includes(k) || !record) && v !== '' && v != null));
      // Details of other kinds are kept; only this kind's keys are edited here.
      const merged = { ...((record?.details ?? {}) as Record<string, unknown>), ...next };
      for (const k of keys) if (!(k in next)) delete merged[k];
      if (JSON.stringify(merged) !== JSON.stringify(record?.details ?? {})) data.details = Object.keys(merged).length ? merged : null;
    }
    if (!meta.unscoped && (vals.scope_id || !record)) data.scope_id = vals.scope_id ?? record?.scope_id;
    save.mutate({ id: record?.id, data, version: record?.edit_version }, { onSuccess: (r) => onSaved?.(r.data) });
  };

  return (
    <form onSubmit={submit} className="space-y-4" noValidate={false}>
      {!meta.unscoped && (
        <label className="field">
          <span>Privacy scope</span>
          <select value={String(vals.scope_id ?? record?.scope_id ?? '')} onChange={(e) => set('scope_id', e.target.value)} required={!record}>
            <option value="">— Select —</option>
            {scopes.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </label>
      )}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        {editable.map((f) => {
          const v = vals[f.name];
          const vl = variantLabel(meta, f.name, vals);
          if (vl === null) return null;
          const hint = meta.variants?.hints?.[String(vals[meta.variants.field] ?? '')]?.[f.name];
          const required = f.required || (!!f.required_without && !vals[f.required_without]) || !!meta.variants?.required?.[String(vals[meta.variants.field] ?? '')]?.includes(f.name);
          const label = `${vl ?? humanize(f.name.replace(/_id$/, ''))}${f.type === 'r' ? ' (%)' : ''}${required ? ' *' : ''}`;
          const err = fieldErrors[f.name]?.[0];
          const wide = f.type === 'j' || f.type === 't';
          if (f.derived_from && vals[f.derived_from]) {
            return (
              <div key={f.name} className="field">
                <span>{humanize(f.name)}</span>
                <p className="min-h-11 py-2 text-sm text-muted">{v ? `${String(v)} · ` : ''}From the linked {humanize(f.derived_from.replace(/_id$/, ''))}; updates with each sync.</p>
              </div>
            );
          }
          let input: ReactNode;
          const kind = String(vals[meta.variants?.field ?? ''] ?? '');
          const listName = meta.variants?.options?.[kind]?.[f.name] ?? f.options ?? null;
          const strict = !!meta.variants?.options?.[kind]?.[f.name] || !!f.strict;
          const list = listName ? lists[listName] ?? [] : null;
          if (list && strict) {
            const cur = String(v ?? '');
            input = (
              <select value={cur} onChange={(e) => set(f.name, e.target.value)} required={required}>
                <option value="">— Select —</option>
                {cur && !list.some(([c]) => c === cur) && <option value={cur}>{cur}</option>}
                {list.map(([c, l]) => <option key={c} value={c}>{listName === 'us_states' || listName === 'countries' ? `${l} (${c})` : l}</option>)}
              </select>
            );
          } else if (list) {
            input = (
              <>
                <input value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value)} required={required} maxLength={255} placeholder={hint} list={`dl-${meta.type}-${f.name}`} />
                <datalist id={`dl-${meta.type}-${f.name}`}>{list.map(([c, l]) => <option key={c} value={c}>{l !== c ? l : undefined}</option>)}</datalist>
              </>
            );
          } else if (f.type === 'enum') {
            input = (
              <select value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value)} required={f.required}>
                <option value="">— Select —</option>
                {(f.values ?? []).map((o) => <option key={o} value={o}>{humanize(o)}</option>)}
              </select>
            );
          } else if (f.type === 'ref' && f.ref === 'documents') {
            const title = [vals.label, vals.title, vals.name, vals.company_name, vals.payer].find((x) => typeof x === 'string' && x.trim()) as string | undefined;
            return (
              <div key={f.name} className="field sm:col-span-2">
                <span>{label}</span>
                <DocumentField value={String(v ?? '')} onChange={(x) => set(f.name, x)} scopeId={String(vals.scope_id ?? record?.scope_id ?? '')}
                  docType={docTypeFor(meta.type, vals)} title={title ? `${title}${f.name === 'document_id' ? '' : ` (${humanize(f.name.replace(/_id$/, ''))})`}` : undefined} />
                {err && <span className="text-xs text-negative">{err}</span>}
              </div>
            );
          } else if (f.type === 'ref') {
            input = <RefSelect field={f} value={String(v ?? '')} onChange={(x) => set(f.name, x)} fields={meta.fields} vals={vals} recordId={record?.id} recordType={meta.type} />;
          } else if (f.type === 'poly') {
            const t = POLY[String(vals[f.poly_type_field ?? ''] ?? '')];
            input = t ? <RefSelect field={f} typeOverride={t} value={String(v ?? '')} onChange={(x) => set(f.name, x)} fields={meta.fields} vals={vals} recordId={record?.id} recordType={meta.type} />
              : <input value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value)} placeholder="Record ID" />;
          } else if (f.type === 'b') {
            input = <input type="checkbox" className="h-5 w-5 min-h-0" checked={!!v} onChange={(e) => set(f.name, e.target.checked)} />;
          } else if (f.type === 'd') {
            input = <input type="date" value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value)} required={required} />;
          } else if (f.type === 'dt') {
            input = <input type="datetime-local" value={String(v ?? '').slice(0, 16)} onChange={(e) => set(f.name, e.target.value)} required={f.required} />;
          } else if (f.type === 'j' || f.type === 't') {
            input = <textarea value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value)} rows={f.type === 'j' ? 5 : 3} className={f.type === 'j' ? 'font-mono text-xs' : ''} />;
          } else if (MONEY.has(f.type) || DECIMAL.has(f.type) || f.type === 'i' || f.type === 'y') {
            input = <input inputMode="decimal" value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value.replace(/[$,\s]/g, ''))} required={required} placeholder={hint}
              pattern={f.type === 'i' || f.type === 'y' ? '-?\\d*' : '-?\\d*\\.?\\d*'} />;
          } else if (suggestions[f.name]?.length) {
            input = (
              <>
                <input value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value)} required={required} maxLength={255} placeholder={hint} list={`dl-${meta.type}-${f.name}`} />
                <datalist id={`dl-${meta.type}-${f.name}`}>{suggestions[f.name]!.map((s) => <option key={s} value={s} />)}</datalist>
              </>
            );
          } else {
            input = <input value={String(v ?? '')} onChange={(e) => set(f.name, e.target.value)} required={required} maxLength={f.type === 'cur' ? 3 : 255} placeholder={hint} />;
          }
          return (
            <label key={f.name} className={`field ${wide ? 'sm:col-span-2' : ''} ${f.type === 'b' ? 'flex-row items-center gap-3' : ''}`}>
              <span>{label}{f.sensitive && <span className="ml-1 text-xs text-muted">(restricted)</span>}</span>
              {input}
              {err && <span className="text-xs text-negative">{err}</span>}
            </label>
          );
        })}
        {detailDefs && Object.entries(detailDefs[String(vals[meta.variants!.field] ?? '')] ?? {}).map(([k, l]) => {
          const d = (vals.details ?? {}) as Record<string, unknown>;
          return (
            <label key={`details.${k}`} className="field">
              <span>{l}</span>
              <input value={String(d[k] ?? '')} maxLength={255} onChange={(e) => set('details', { ...d, [k]: e.target.value })} />
            </label>
          );
        })}
      </div>
      {jsonErr && <p className="text-sm text-negative">{jsonErr}</p>}
      <FormError error={save.error} />
      <div className="flex justify-end gap-2 border-t border-line pt-4">
        {onCancel && <button type="button" className="btn-secondary" onClick={onCancel}>Cancel</button>}
        <button className="btn-primary" disabled={save.isPending}>{save.isPending ? 'Saving…' : record ? 'Save changes' : 'Create'}</button>
      </div>
    </form>
  );
}

/** Title plus the first few list columns, for resources without a custom card. */
function DefaultCard({ meta, record }: { meta: ResourceMeta; record: AnyRecord }) {
  const fields = meta.list.map((c) => meta.fields.find((f) => f.name === c)).filter((f): f is FieldMeta => !!f);
  const [head, ...rest] = fields;
  return (
    <>
      <p className="font-medium">{record._title ?? (head ? <CellValue field={head} record={record} /> : record.id)}</p>
      <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">{rest.slice(0, 6).map((f) => (
        <div key={f.name} className="min-w-0"><dt className="text-xs text-muted">{humanize(f.name.replace(/_id$/, ''))}</dt><dd className="truncate"><CellValue field={f} record={record} /></dd></div>
      ))}</dl>
    </>
  );
}

export type View = 'cards' | 'table';

/** Cards-or-table choice, remembered per list key. */
export function useView(type: string, fallback: View): [View, (v: View) => void] {
  const key = `legacy.view.${type}`;
  const [view, setView] = useState<View>(() => { const s = localStorage.getItem(key); return s === 'cards' || s === 'table' ? s : fallback; });
  return [view, (v) => { localStorage.setItem(key, v); setView(v); }];
}

export function ViewToggle({ view, onChange, label }: { view: View; onChange: (v: View) => void; label: string }) {
  return <Segmented label={label} value={view} onChange={onChange} options={[['cards', 'Cards'], ['table', 'Table']]} />;
}

/** Standard list-section header: title and description on the left, controls kept together on the right. */
export function SectionHeader({ title, description, children }: { title: ReactNode; description?: ReactNode; children?: ReactNode }) {
  return (
    <div className="flex flex-col gap-3 border-b border-line px-5 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-6">
      <div className="min-w-0 flex-1">
        <h2 className="text-lg">{title}</h2>
        {description && <p className="mt-0.5 max-w-3xl text-xs text-muted">{description}</p>}
      </div>
      <div className="flex shrink-0 flex-wrap items-center gap-2 sm:justify-end">{children}</div>
    </div>
  );
}

/** Standard card grid: each card opens its item (links inside use `CardLink`), with an Add tile at the end. */
export function CardGrid<T extends { id: string }>({ items, card, onOpen, openLabel, onAdd, addLabel }: {
  items: T[]; card: (item: T) => ReactNode; onOpen: (item: T) => void; openLabel: (item: T) => string; onAdd?: () => void; addLabel?: string;
}) {
  return (
    <ul className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
      {items.map((r) => {
        // Records with a logo or photo show it: a photo across the top, a logo in the corner (initials when none).
        const img = (r as { _image?: MediaImage | null })._image;
        const named = (r as { _title?: string | null })._title;
        return (
          <li key={r.id} className="relative flex h-full flex-col overflow-hidden rounded-xl border border-line bg-surface transition hover:border-pine/50 hover:shadow-sm focus-within:border-pine">
            <button type="button" onClick={() => onOpen(r)} aria-label={openLabel(r)} className="absolute inset-0 rounded-xl focus:outline-none" />
            {img?.role === 'photo' && <Photo image={img} alt={named ?? ''} className="pointer-events-none aspect-[16/9] w-full border-b border-line" />}
            <div className="pointer-events-none relative p-5">
              {img?.role === 'logo' && <Logo image={img} name={named ?? ''} size={40} className="float-right mb-1 ml-3" />}
              {card(r)}
            </div>
          </li>
        );
      })}
      {onAdd && <li><button type="button" onClick={onAdd}
        className="flex h-full min-h-32 w-full flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-line-strong text-sm text-muted transition hover:border-pine/60 hover:text-pine">
        <span aria-hidden className="text-2xl">+</span>{addLabel ?? 'Add'}</button></li>}
    </ul>
  );
}

/** List + create/edit dialogs for any registry resource, optionally filtered by a parent. Switches between cards and a table; click a card or row to view or edit. */
export function ResourceSection({ type, filter = {}, defaults = {}, hidden = [], title, description, columns, emptyText, extraActions, onOpen, compact, card, view: initialView, noun: nounProp, groupBy, subtotal, ungrouped = 'Other', detail }: {
  type: string; filter?: Record<string, string>; defaults?: Record<string, unknown>; hidden?: string[]; title?: string; description?: ReactNode;
  columns?: string[]; emptyText?: ReactNode; extraActions?: ReactNode; onOpen?: (r: AnyRecord) => void; compact?: boolean;
  /** Card body for one record; the whole card opens the record, so use `CardLink` for any link inside. */
  card?: (r: AnyRecord) => ReactNode; view?: View; noun?: string;
  /** Group rows by this field (its values are offered in the form), with a count and a `subtotal` money sum per group. */
  groupBy?: string; subtotal?: string; ungrouped?: string;
  /** Extra content under the edit form of an existing record (e.g. its documents). */
  detail?: (r: AnyRecord) => ReactNode;
}) {
  const metaQ = useMeta();
  const meta = metaQ.data?.resources[type];
  const [cursor, setCursor] = useState<string | null>(null);
  const [q, setQ] = useState('');
  const [view, setView] = useView(type, initialView ?? (card ? 'cards' : 'table'));
  const cards = view === 'cards' && !compact;
  // List rows only carry the list columns; cards and the edit form need every field (scan, last 4, dates).
  const list = useResourceList(type, { filter, cursor, q: q || undefined, limit: compact ? 10 : groupBy ? 200 : 50, full: cards || groupBy ? 1 : undefined }, !!meta);
  const [editing, setEditing] = useState<AnyRecord | 'new' | null>(null);
  const fullRecord = useResource(type, editing && editing !== 'new' ? editing.id : undefined);
  const archive = useArchiveResource(type);
  if (!meta) return metaQ.isLoading ? <Loading /> : null;
  const rows = list.data?.data ?? [];
  const open = (r: AnyRecord) => (onOpen ? onOpen(r) : setEditing(r));
  const noun = nounProp ?? meta.label.replace(/s$/, '').toLowerCase();
  const groups = groupBy ? groupRows(rows, groupBy) : null;
  const sum = (rs: AnyRecord[]) => rs.reduce((t, r) => t + Number(r[subtotal as keyof AnyRecord] ?? 0), 0);
  const listBody = (rs: AnyRecord[], add: boolean) => cards ? (
    <CardGrid items={rs} onOpen={open} openLabel={(r) => `Open ${r._title ?? noun}`} card={(r) => (card ? card(r) : <DefaultCard meta={meta} record={r} />)}
      onAdd={add && meta.creatable ? () => setEditing('new') : undefined} addLabel={`Add ${noun}`} />
  ) : <ResourceTable meta={meta} rows={rs} columns={columns ?? meta.list.filter((c) => !(c in filter))} onSelect={open} />;
  const suggestions = groupBy ? { [groupBy]: (groups ?? []).map((g) => g.key).filter((k): k is string => !!k) } : undefined;
  return (
    <section className="card">
      <SectionHeader title={title ?? meta.label} description={description}>
        {meta.searchable && !compact && <input className="input max-w-48" placeholder="Search" aria-label={`Search ${meta.label}`} value={q} onChange={(e) => { setQ(e.target.value); setCursor(null); }} />}
        {!compact && <ViewToggle label={`${meta.label} view`} view={view} onChange={setView} />}
        {extraActions}
        {meta.creatable && <button className="btn-primary btn-sm" onClick={() => setEditing('new')}>Add</button>}
      </SectionHeader>
      <div className="card-pad">
        {list.isLoading ? <Loading /> : list.error ? <ErrorState error={list.error} retry={() => list.refetch()} /> : rows.length === 0 ? (
          <Empty title={`No ${meta.label.toLowerCase()} yet`} action={meta.creatable ? <button className="btn-primary" onClick={() => setEditing('new')}>Add {noun}</button> : undefined}>
            {emptyText ?? (meta.creatable ? 'Add the first record to get started.' : 'Records appear here when they are created by the application.')}</Empty>
        ) : (
          <>
            {groups ? (
              <div className="space-y-6">
                {groups.map((g, i) => (
                  <section key={g.key ?? ''} aria-label={g.key ?? ungrouped}>
                    <div className="mb-2 flex flex-wrap items-baseline justify-between gap-2 border-b border-line pb-1">
                      <h3 className="font-medium">{g.key ?? ungrouped} <span className="text-xs font-normal text-muted">{g.rows.length} {g.rows.length === 1 ? noun : `${noun}s`}</span></h3>
                      {subtotal && <span className="num text-sm font-medium">{money(sum(g.rows).toFixed(2), { cents: true })}</span>}
                    </div>
                    {listBody(g.rows, i === groups.length - 1)}
                  </section>
                ))}
                {subtotal && groups.length > 1 && (
                  <div className="flex items-baseline justify-between border-t-2 border-line-strong pt-2 text-sm font-medium">
                    <span>Total · {rows.length} {rows.length === 1 ? noun : `${noun}s`}</span><span className="num">{money(sum(rows).toFixed(2), { cents: true })}</span>
                  </div>
                )}
              </div>
            ) : listBody(rows, true)}
            {(list.data?.next_cursor || cursor) && (
              <div className="mt-4 flex justify-end gap-2">
                {cursor && <button className="btn-secondary btn-sm" onClick={() => setCursor(list.data?.prev_cursor ?? null)}>Previous</button>}
                {list.data?.next_cursor && <button className="btn-secondary btn-sm" onClick={() => setCursor(list.data?.next_cursor ?? null)}>Next</button>}
              </div>
            )}
          </>
        )}
      </div>
      <Dialog open={editing !== null} onClose={() => setEditing(null)} title={editing === 'new' ? `Add ${noun}` : (editing?._title ?? (editing?.kind ? humanize(String(editing.kind)) : meta.label))} wide>
        {editing === 'new' ? (
          <ResourceForm meta={meta} defaults={{ ...defaults, ...filter }} hidden={[...hidden, ...Object.keys(filter)]} suggestions={suggestions} onSaved={() => setEditing(null)} onCancel={() => setEditing(null)} />
        ) : editing && (fullRecord.isLoading ? <Loading /> : !fullRecord.data ? <ErrorState error={fullRecord.error} retry={() => fullRecord.refetch()} /> : (
          meta.readonly ? <RecordDetails meta={meta} record={fullRecord.data} /> : (
            <>
              {'_image' in fullRecord.data && (() => {
                const img = (fullRecord.data as { _image?: MediaImage | null })._image;
                const name = String(fullRecord.data._title ?? noun);
                const role = img?.role ?? (['properties', 'assets'].includes(type) ? 'photo' : 'logo');
                return (
                  <div className="mb-4 flex items-center gap-3 rounded-lg border border-line p-2">
                    {role === 'photo' ? <Photo image={img} alt={name} className="h-16 w-28 rounded" placeholder="No photo" credit={false} /> : <Logo image={img} name={name} size={48} />}
                    <span className="min-w-0 flex-1 text-xs text-muted">{img?.attribution ?? (role === 'photo' ? 'No photo yet' : 'No logo yet')}</span>
                    <ImageButton type={type} id={fullRecord.data.id} name={name} role={role} />
                  </div>
                );
              })()}
              {/* Keyed by id only: the refetch after saving bumps edit_version, and remounting would drop the close-on-save callback. */}
              <ResourceForm key={fullRecord.data.id} meta={meta} record={fullRecord.data} defaults={{ ...defaults, ...filter }} hidden={[...hidden, ...Object.keys(filter)]} suggestions={suggestions}
                onSaved={() => setEditing(null)} onCancel={() => setEditing(null)} />
              {detail && <div className="mt-6">{detail(fullRecord.data)}</div>}
              <div className="mt-6 flex items-center justify-between border-t border-line pt-4 text-xs text-muted">
                <span>Version {fullRecord.data.edit_version} · updated {date(fullRecord.data.updated_at)}</span>
                <button className="btn-danger btn-sm" disabled={archive.isPending}
                  onClick={() => { const r = fullRecord.data!; if (confirm('Archive this record? It stays in history and audit trails.')) archive.mutate({ id: r.id, version: r.edit_version }, { onSuccess: () => setEditing(null) }); }}>
                  Archive
                </button>
              </div>
            </>
          )
        ))}
      </Dialog>
    </section>
  );
}

/** Rows grouped by a field's value in first-seen order; rows without a value come last. */
function groupRows(rows: AnyRecord[], field: string): { key: string | null; rows: AnyRecord[] }[] {
  const map = new Map<string | null, AnyRecord[]>();
  for (const r of rows) {
    const k = String(r[field as keyof AnyRecord] ?? '').trim() || null;
    map.set(k, [...(map.get(k) ?? []), r]);
  }
  return [...map.entries()].sort(([a], [b]) => (a === null ? 1 : 0) - (b === null ? 1 : 0)).map(([key, rs]) => ({ key, rows: rs }));
}

export function RecordDetails({ meta, record }: { meta: ResourceMeta; record: AnyRecord }) {
  return (
    <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
      {meta.fields.map((f) => (
        <div key={f.name} className={f.type === 'j' ? 'sm:col-span-2' : ''}>
          <dt className="text-xs text-muted">{humanize(f.name)}</dt>
          <dd className="mt-0.5 break-words">
            {f.type === 'j' && record[f.name as keyof AnyRecord] ? (
              <pre className="max-h-64 overflow-auto rounded bg-sunken p-2 text-xs">{JSON.stringify(record[f.name as keyof AnyRecord], null, 2)}</pre>
            ) : <CellValue field={f} record={record} />}
          </dd>
        </div>
      ))}
    </dl>
  );
}

/** Lightweight picker for selecting a record of a type (used by command forms). */
export function RecordPicker({ type, value, onChange, label, filter }: { type: string; value: string; onChange: (v: string) => void; label: string; filter?: Record<string, string> }) {
  return (
    <label className="field">
      <span>{label}</span>
      <RefPicker type={type} value={value} onChange={onChange} filter={filter} label={label} />
    </label>
  );
}

export function useWorkspaceFetch<T>(key: unknown[], path: string, enabled = true) {
  const { id } = useWorkspace();
  return useQuery<T>({ queryKey: [id, ...key], queryFn: () => api<{ data: T }>(ws(id, path)).then((r) => r.data), enabled });
}

export function useMetaFor(type: string): ResourceMeta | undefined {
  const m = useMeta();
  return useMemo(() => m.data?.resources[type], [m.data, type]);
}

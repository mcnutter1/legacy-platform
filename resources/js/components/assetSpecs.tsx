import { useEffect, useMemo, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useCommand, useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { JobStatus } from './security';
import { Card, FormError, Notice, Query } from './ui';
import { date, money } from '../lib/format';

type Specs = Record<string, string | number | boolean | string[] | undefined> & { options?: string[] };
interface Field { key: string; label: string; type: 'text' | 'select' | 'number' | 'bool'; options: string[] | null }
interface Catalog { trims: { name: string; msrp: number | null }[]; option_groups: { group: string; options: string[] }[]; note: string | null }
interface SpecsData {
  asset_id: string; kind: 'vehicle' | 'boat'; edit_version: number;
  core: { make: string | null; model: string | null; model_year: number | null; length_ft: number | null; odometer: number | null; engine_hours: number | null };
  fields: Field[]; specs: Specs; catalog: Catalog | null; catalog_at: string | null;
  vin: { present: boolean; valid: boolean } | null; hin: { mic: string; serial: string; built: string | null; model_year: number } | null;
  ai: { enabled: boolean; pending: boolean };
}
interface Decoded { core: Partial<SpecsData['core']>; specs: Specs; equipment: string[]; warnings: string[]; source: string }
type Core = SpecsData['core'];

/** Fields that only apply to some configurations (shown once the deciding field allows them, or when already filled). */
const SHOW_WHEN: Record<string, (s: Specs) => boolean> = {
  cab_bed: (s) => s.body_style === 'Pickup',
  battery_kwh: (s) => s.fuel === 'Electric' || s.fuel === 'Plug-in hybrid',
  engine_count: (s) => s.drive !== 'Sail', engine_make: (s) => s.drive !== 'Sail', engine_model: (s) => s.drive !== 'Sail', horsepower: (s) => s.drive !== 'Sail',
};

/** Vehicle / boat specifics like a pricing guide asks for: VIN/HIN decode, trim, drivetrain, engine and options. */
export function AssetSpecsPanel({ id, title = 'Specs & options' }: { id: string; title?: string }) {
  const q = useWsQuery<SpecsData>(['asset-specs', id], `assets/${id}/specs`, { retry: false });
  return <Query q={q}>{(d) => <SpecsForm key={d.asset_id} d={d} title={title} />}</Query>;
}

function SpecsForm({ d, title }: { d: SpecsData; title: string }) {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const [core, setCore] = useState<Core>(d.core);
  const [specs, setSpecs] = useState<Specs>(d.specs ?? {});
  const [decoded, setDecoded] = useState<Decoded | null>(null);
  const [custom, setCustom] = useState('');
  const [job, setJob] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [saved, setSaved] = useState(false);
  const decode = useCommand<Record<string, never>, Decoded>(`assets/${d.asset_id}/decode-vin`);
  const catalog = useCommand<Record<string, never>, { job: { id: string } | null }>(`assets/${d.asset_id}/catalog`);
  const options = specs.options ?? [];
  const dirty = JSON.stringify(core) !== JSON.stringify(d.core) || JSON.stringify(specs) !== JSON.stringify(d.specs ?? {});
  useEffect(() => { if (saved && dirty) setSaved(false); }, [saved, dirty]);
  const known = useMemo(() => new Set((d.catalog?.option_groups ?? []).flatMap((g) => g.options)), [d.catalog]);
  const extra = options.filter((o) => !known.has(o));
  const toggle = (o: string) => setSpecs({ ...specs, options: options.includes(o) ? options.filter((x) => x !== o) : [...options, o] });
  const set = (k: string, v: string | number | boolean | undefined) => setSpecs({ ...specs, [k]: v === '' ? undefined : v });
  const trim = d.catalog?.trims.find((t) => t.name === specs.trim);

  const save = async () => {
    setSaving(true); setError(null);
    try {
      await api(ws(wsId, `assets/${d.asset_id}/specs`), { method: 'PUT', ifMatch: d.edit_version, body: { ...core, specs } });
      setSaved(true);
      await qc.invalidateQueries({ queryKey: [wsId] });
    } catch (e) { setError(e); } finally { setSaving(false); }
  };
  const applyDecoded = () => {
    if (!decoded) return;
    setCore({ ...core, ...decoded.core });
    setSpecs({ ...specs, ...decoded.specs, options: Array.from(new Set([...options, ...decoded.equipment])) });
    setDecoded(null);
  };

  return (
    <Card title={title} subtitle={d.kind === 'vehicle' ? 'What a pricing guide asks for: trim, drivetrain, engine and options. Used for the AI value estimate.' : 'Hull, power and equipment. Used for the AI value estimate.'}
      actions={<>
        {d.kind === 'vehicle' && <button className="btn-secondary btn-sm" disabled={!d.vin?.valid || decode.isPending} title={d.vin?.valid ? 'Look up the VIN with NHTSA' : 'Add the 17-character VIN first (Edit)'}
          onClick={() => decode.mutate({}, { onSuccess: setDecoded })}>{decode.isPending ? 'Decoding…' : 'Decode VIN'}</button>}
        {d.ai.enabled && <button className="btn-secondary btn-sm" disabled={!core.make || !core.model || catalog.isPending || d.ai.pending || !!job || dirty}
          title={dirty ? 'Save first' : !core.make || !core.model ? 'Add the make and model first' : undefined}
          onClick={() => catalog.mutate({}, { onSuccess: (r) => setJob(r.job?.id ?? null) })}>{d.ai.pending || job ? 'Finding…' : d.catalog ? 'Refresh trims & options' : 'Find trims & options'}</button>}
      </>}>
      <div className="space-y-5">
        <FormError error={decode.error ?? catalog.error} />
        {job && <JobStatus jobId={job} label="Finding trims and options" onDone={() => { setJob(null); void qc.invalidateQueries({ queryKey: [wsId, 'asset-specs', d.asset_id] }); }} />}
        {decoded && (
          <Notice tone={decoded.warnings.length ? 'warning' : 'info'}>
            <p className="font-medium">VIN decoded ({decoded.source})</p>
            <p className="mt-1 text-sm">{[decoded.core.model_year, decoded.core.make, decoded.core.model, decoded.specs.trim].filter(Boolean).join(' ')}
              {Object.entries(decoded.specs).filter(([k]) => k !== 'trim').map(([k, v]) => ` · ${d.fields.find((f) => f.key === k)?.label ?? k}: ${String(v)}`).join('')}</p>
            {decoded.equipment.length > 0 && <p className="mt-1 text-xs">Standard equipment: {decoded.equipment.join(', ')}</p>}
            {decoded.warnings.map((w) => <p key={w} className="mt-1 text-xs">{w}</p>)}
            <div className="mt-2 flex gap-2"><button className="btn-primary btn-sm" onClick={applyDecoded}>Use these details</button><button className="btn-ghost btn-sm" onClick={() => setDecoded(null)}>Dismiss</button></div>
          </Notice>
        )}
        {d.hin && <p className="text-sm text-ink-soft">HIN decoded: manufacturer code <span className="font-medium">{d.hin.mic}</span> · model year <span className="font-medium">{d.hin.model_year}</span>{d.hin.built ? ` · built ${date(`${d.hin.built}-01`).replace(/ \d+,/, '')}` : ''}
          {core.model_year && core.model_year !== d.hin.model_year && <span className="text-warning"> (the record says {core.model_year})</span>}</p>}

        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <label className="field"><span>{d.kind === 'boat' ? 'Manufacturer' : 'Make'}</span><input value={core.make ?? ''} onChange={(e) => setCore({ ...core, make: e.target.value || null })} /></label>
          <label className="field"><span>Model</span><input value={core.model ?? ''} onChange={(e) => setCore({ ...core, model: e.target.value || null })} /></label>
          <label className="field"><span>Year</span><input type="number" inputMode="numeric" value={core.model_year ?? ''} onChange={(e) => setCore({ ...core, model_year: e.target.value ? Number(e.target.value) : null })} /></label>
          {d.kind === 'vehicle'
            ? <label className="field"><span>Odometer (miles)</span><input type="number" inputMode="numeric" value={core.odometer ?? ''} onChange={(e) => setCore({ ...core, odometer: e.target.value ? Number(e.target.value) : null })} /></label>
            : <label className="field"><span>Length (ft)</span><input type="number" step="0.5" inputMode="decimal" value={core.length_ft ?? ''} onChange={(e) => setCore({ ...core, length_ft: e.target.value ? Number(e.target.value) : null })} /></label>}
          {d.kind === 'boat' && <label className="field"><span>Engine hours</span><input type="number" inputMode="numeric" value={core.engine_hours ?? ''} onChange={(e) => setCore({ ...core, engine_hours: e.target.value ? Number(e.target.value) : null })} /></label>}
          {d.fields.filter((f) => !SHOW_WHEN[f.key] || SHOW_WHEN[f.key]!(specs) || (specs[f.key] !== undefined && specs[f.key] !== '')).map((f) => (
            <label key={f.key} className={f.type === 'bool' ? 'flex items-center gap-2 self-end pb-2 text-sm' : 'field'}>
              {f.type === 'bool' ? <><input type="checkbox" checked={!!specs[f.key]} onChange={(e) => set(f.key, e.target.checked || undefined)} />{f.label}</> : <>
                <span>{f.label}</span>
                {f.key === 'trim' && d.catalog?.trims.length ? (
                  <select value={String(specs.trim ?? '')} onChange={(e) => set('trim', e.target.value)}>
                    <option value="">— Choose —</option>
                    {d.catalog.trims.map((t) => <option key={t.name} value={t.name}>{t.name}{t.msrp ? ` (${money(t.msrp, { compact: true })} new)` : ''}</option>)}
                    {specs.trim && !d.catalog.trims.some((t) => t.name === specs.trim) && <option value={String(specs.trim)}>{String(specs.trim)}</option>}
                  </select>
                ) : f.type === 'select' ? (
                  <select value={String(specs[f.key] ?? '')} onChange={(e) => set(f.key, e.target.value)}><option value="">—</option>{f.options!.map((o) => <option key={o}>{o}</option>)}</select>
                ) : (
                  <input type={f.type === 'number' ? 'number' : 'text'} inputMode={f.type === 'number' ? 'decimal' : undefined} value={String(specs[f.key] ?? '')}
                    onChange={(e) => set(f.key, f.type === 'number' ? (e.target.value === '' ? undefined : Number(e.target.value)) : e.target.value)} />
                )}
              </>}
            </label>
          ))}
        </div>
        {trim?.msrp && <p className="-mt-2 text-xs text-muted">{trim.name} listed at about {money(trim.msrp)} new (AI catalog).</p>}

        <div>
          <p className="text-sm font-medium">Options & packages {options.length > 0 && <span className="font-normal text-muted">· {options.length} selected</span>}</p>
          {d.catalog?.option_groups.length ? (
            <div className="mt-2 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
              {d.catalog.option_groups.map((g) => (
                <fieldset key={g.group} className="rounded-lg border border-line p-3">
                  <legend className="px-1 text-xs font-semibold uppercase tracking-wide text-muted">{g.group}</legend>
                  <ul className="space-y-1">{g.options.map((o) => (
                    <li key={o}><label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-0.5" checked={options.includes(o)} onChange={() => toggle(o)} />{o}</label></li>
                  ))}</ul>
                </fieldset>
              ))}
            </div>
          ) : <p className="mt-1 text-xs text-muted">{d.ai.enabled ? 'Use “Find trims & options” to list what was offered for this model, or add options below.' : 'Add options below.'}</p>}
          {d.catalog?.note && <p className="mt-2 text-xs text-muted">{d.catalog.note}</p>}
          <div className="mt-3 flex flex-wrap items-center gap-2">
            {extra.map((o) => <span key={o} className="badge bg-sunken text-ink-soft">{o} <button type="button" aria-label={`Remove ${o}`} className="ml-1" onClick={() => toggle(o)}>×</button></span>)}
            <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); const v = custom.trim(); if (v && !options.includes(v)) setSpecs({ ...specs, options: [...options, v] }); setCustom(''); }}>
              <input aria-label="Add an option" className="input h-8 w-56 text-sm" placeholder="Add an option…" maxLength={120} value={custom} onChange={(e) => setCustom(e.target.value)} />
              <button className="btn-ghost btn-sm" disabled={!custom.trim()}>Add</button>
            </form>
          </div>
          {d.catalog_at && <p className="mt-2 text-xs text-muted">Trims and options suggested by AI on {date(d.catalog_at)}; check them against the window sticker or build sheet.</p>}
        </div>

        <FormError error={error} />
        <div className="flex items-center justify-end gap-3">
          {saved && !dirty && <span className="text-sm text-positive">Saved · press Re-value on the Value card to update the estimate</span>}
          <button className="btn-primary" disabled={!dirty || saving} onClick={save}>{saving ? 'Saving…' : 'Save specs'}</button>
        </div>
      </div>
    </Card>
  );
}

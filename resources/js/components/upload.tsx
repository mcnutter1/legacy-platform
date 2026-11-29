import { useCallback, useEffect, useRef, useState, type KeyboardEvent as RKeyboardEvent, type PointerEvent as RPointerEvent } from 'react';
import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useResource, useResourceList } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Dialog, FormError } from './ui';

const IMAGE = /^image\/(jpeg|png|webp|gif|bmp)$/;
export const isEditableImage = (f: File) => IMAGE.test(f.type);

/** Upload one file to the Vault; resolves to the new document id. */
export function useVaultUpload() {
  const { id } = useWorkspace();
  const qc = useQueryClient();
  return useCallback(async (file: File, o: { scopeId: string; docType?: string; title?: string; taxYear?: string; documentId?: string }) => {
    const form = new FormData();
    form.set('file', file);
    form.set('scope_id', o.scopeId);
    form.set('doc_type', o.docType ?? 'other');
    if (o.title) form.set('title', o.title);
    if (o.taxYear) form.set('tax_year', o.taxYear);
    if (o.documentId) form.set('document_id', o.documentId);
    form.set('origin', /Mobi/.test(navigator.userAgent) ? 'mobile' : 'upload');
    const r = await api<{ data: { document_id: string } }>(ws(id, 'vault/documents'), { method: 'POST', form });
    void qc.invalidateQueries({ queryKey: [id] });
    return r.data.document_id;
  }, [id, qc]);
}

/** Drop files here, click to browse, paste a screenshot, or take a photo. */
export function Dropzone({ onFiles, multiple = false, accept = 'application/pdf,image/*,.doc,.docx,.xls,.xlsx,.csv,.txt', disabled, compact, label = 'Drop a file here' }: {
  onFiles: (files: File[]) => void; multiple?: boolean; accept?: string; disabled?: boolean; compact?: boolean; label?: string;
}) {
  const input = useRef<HTMLInputElement>(null);
  const camera = useRef<HTMLInputElement>(null);
  const [over, setOver] = useState(false);
  const take = (list: FileList | null) => { const fs = Array.from(list ?? []); if (fs.length) onFiles(multiple ? fs : fs.slice(0, 1)); };
  return (
    <div
      role="button" tabIndex={disabled ? -1 : 0} aria-disabled={disabled} aria-label={`${label}, or press Enter to browse`}
      onClick={() => !disabled && input.current?.click()}
      onKeyDown={(e) => { if (!disabled && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); input.current?.click(); } }}
      onPaste={(e) => { if (!disabled) take(e.clipboardData.files); }}
      onDragOver={(e) => { e.preventDefault(); if (!disabled) setOver(true); }} onDragLeave={() => setOver(false)}
      onDrop={(e) => { e.preventDefault(); setOver(false); if (!disabled) take(e.dataTransfer.files); }}
      className={`flex cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed text-center transition-colors focus:border-pine focus:outline-none
        ${compact ? 'px-4 py-4' : 'px-6 py-8'} ${over ? 'border-pine bg-pine-tint' : 'border-line-strong bg-sunken/40 hover:border-pine/60'} ${disabled ? 'cursor-not-allowed opacity-60' : ''}`}>
      <span aria-hidden className="text-2xl text-muted">⇪</span>
      <span className="text-sm font-medium">{over ? 'Release to add' : label}</span>
      <span className="text-xs text-muted">or <span className="link">browse</span>{' · '}paste a screenshot{' · '}
        <button type="button" className="link" onClick={(e) => { e.stopPropagation(); camera.current?.click(); }} disabled={disabled}>take a photo</button></span>
      <input ref={input} type="file" className="sr-only" tabIndex={-1} multiple={multiple} accept={accept} onChange={(e) => { take(e.target.files); e.target.value = ''; }} />
      <input ref={camera} type="file" className="sr-only" tabIndex={-1} accept="image/*" capture="environment" onChange={(e) => { take(e.target.files); e.target.value = ''; }} />
    </div>
  );
}

type Crop = { x: number; y: number; w: number; h: number };
const FILTERS = { original: 'Original', enhance: 'Enhance', gray: 'Grayscale', bw: 'Black & white' } as const;
type Filter = keyof typeof FILTERS;
const CSS_FILTER: Record<Filter, string> = { original: 'none', enhance: 'contrast(1.35) brightness(1.08) saturate(1.1)', gray: 'grayscale(1) contrast(1.2)', bw: 'grayscale(1) contrast(2.4) brightness(1.12)' };
const ASPECTS: [string, number | null][] = [['Free', null], ['ID card', 85.6 / 54], ['Letter', 8.5 / 11], ['Square', 1]];
const MAX_SIDE = 3000;

/** Pixel filters for export (canvas `filter` isn't available in every browser). */
function applyFilter(c: HTMLCanvasElement, f: Filter) {
  if (f === 'original') return;
  const ctx = c.getContext('2d')!;
  const img = ctx.getImageData(0, 0, c.width, c.height);
  const d = img.data;
  const [contrast, bright, gray] = f === 'enhance' ? [1.35, 1.08, false] : f === 'gray' ? [1.2, 1, true] : [2.4, 1.12, true];
  for (let i = 0; i < d.length; i += 4) {
    let r = d[i]!, g = d[i + 1]!, b = d[i + 2]!;
    if (gray) { const l = 0.2126 * r + 0.7152 * g + 0.0722 * b; r = g = b = l; }
    r = (r * bright - 128) * contrast + 128; g = (g * bright - 128) * contrast + 128; b = (b * bright - 128) * contrast + 128;
    d[i] = Math.max(0, Math.min(255, r)); d[i + 1] = Math.max(0, Math.min(255, g)); d[i + 2] = Math.max(0, Math.min(255, b));
  }
  ctx.putImageData(img, 0, 0);
}

/** Crop, rotate, flip and clean up a photo of a document before it's uploaded. */
export function ImageEditor({ file, onDone, onCancel }: { file: File; onDone: (f: File) => void; onCancel: () => void }) {
  const [bitmap, setBitmap] = useState<ImageBitmap | null>(null);
  const [failed, setFailed] = useState(false);
  const [rot, setRot] = useState(0);
  const [flip, setFlip] = useState(false);
  const [crop, setCrop] = useState<Crop>({ x: 0, y: 0, w: 1, h: 1 });
  const [aspect, setAspect] = useState<number | null>(null);
  const [filter, setFilter] = useState<Filter>('original');
  const [busy, setBusy] = useState(false);
  const canvas = useRef<HTMLCanvasElement>(null);
  const wrap = useRef<HTMLDivElement>(null);
  const drag = useRef<{ mode: string; sx: number; sy: number; c: Crop } | null>(null);

  useEffect(() => {
    let alive = true;
    createImageBitmap(file).then((b) => alive && setBitmap(b)).catch(() => alive && setFailed(true));
    return () => { alive = false; };
  }, [file]);

  const dims = bitmap ? (rot % 180 === 0 ? [bitmap.width, bitmap.height] : [bitmap.height, bitmap.width]) as [number, number] : [1, 1] as [number, number];
  const draw = useCallback((target: HTMLCanvasElement, scale = 1) => {
    if (!bitmap) return;
    const [W, H] = dims;
    target.width = Math.round(W * scale); target.height = Math.round(H * scale);
    const ctx = target.getContext('2d')!;
    ctx.save();
    ctx.translate(target.width / 2, target.height / 2);
    ctx.rotate((rot * Math.PI) / 180);
    if (flip) ctx.scale(-1, 1);
    ctx.drawImage(bitmap, (-bitmap.width * scale) / 2, (-bitmap.height * scale) / 2, bitmap.width * scale, bitmap.height * scale);
    ctx.restore();
  }, [bitmap, rot, flip, dims]);

  useEffect(() => {
    if (!canvas.current || !bitmap) return;
    const preview = Math.min(1, 1400 / Math.max(...dims));
    draw(canvas.current, preview);
  }, [draw, bitmap, dims]);

  const fit = (a: number | null) => {
    setAspect(a);
    if (a == null) return setCrop({ x: 0.05, y: 0.05, w: 0.9, h: 0.9 });
    const [W, H] = dims;
    let w = 0.9, h = (w * W) / (a * H);
    if (h > 0.9) { h = 0.9; w = (h * a * H) / W; }
    setCrop({ x: (1 - w) / 2, y: (1 - h) / 2, w, h });
  };
  // Rotating swaps width and height, so a fixed-shape crop is refitted.
  useEffect(() => { if (aspect != null) fit(aspect); }, [rot]); // eslint-disable-line react-hooks/exhaustive-deps

  const clamp = (c: Crop): Crop => {
    const w = Math.min(1, Math.max(0.04, c.w)), h = Math.min(1, Math.max(0.04, c.h));
    return { x: Math.min(1 - w, Math.max(0, c.x)), y: Math.min(1 - h, Math.max(0, c.y)), w, h };
  };
  const withAspect = (c: Crop, mode: string): Crop => {
    if (aspect == null) return c;
    const [W, H] = dims;
    const h = (c.w * W) / (aspect * H);
    return mode.includes('n') ? { ...c, y: c.y + c.h - h, h } : { ...c, h };
  };
  const onDown = (mode: string) => (e: RPointerEvent) => {
    e.preventDefault(); e.stopPropagation();
    (e.target as Element).setPointerCapture(e.pointerId);
    drag.current = { mode, sx: e.clientX, sy: e.clientY, c: crop };
  };
  const onMove = (e: RPointerEvent) => {
    const d = drag.current;
    const r = wrap.current?.getBoundingClientRect();
    if (!d || !r) return;
    const dx = (e.clientX - d.sx) / r.width, dy = (e.clientY - d.sy) / r.height;
    let c = { ...d.c };
    if (d.mode === 'move') c = { ...c, x: c.x + dx, y: c.y + dy };
    else {
      if (d.mode.includes('e')) c.w = d.c.w + dx;
      if (d.mode.includes('s')) c.h = d.c.h + dy;
      if (d.mode.includes('w')) { c.x = d.c.x + dx; c.w = d.c.w - dx; }
      if (d.mode.includes('n')) { c.y = d.c.y + dy; c.h = d.c.h - dy; }
      c = withAspect(c, d.mode);
    }
    setCrop(clamp(c));
  };
  const onKey = (e: RKeyboardEvent) => {
    const step = 0.01, k = e.key;
    const dx = k === 'ArrowLeft' ? -step : k === 'ArrowRight' ? step : 0, dy = k === 'ArrowUp' ? -step : k === 'ArrowDown' ? step : 0;
    if (!dx && !dy) return;
    e.preventDefault();
    setCrop((c) => clamp(e.shiftKey ? withAspect({ ...c, w: c.w + dx, h: c.h + dy }, 'se') : { ...c, x: c.x + dx, y: c.y + dy }));
  };

  const apply = async () => {
    if (!bitmap) return;
    setBusy(true);
    const full = document.createElement('canvas');
    draw(full);
    const [W, H] = dims;
    const sx = Math.round(crop.x * W), sy = Math.round(crop.y * H), sw = Math.max(1, Math.round(crop.w * W)), sh = Math.max(1, Math.round(crop.h * H));
    const scale = Math.min(1, MAX_SIDE / Math.max(sw, sh));
    const out = document.createElement('canvas');
    out.width = Math.round(sw * scale); out.height = Math.round(sh * scale);
    const ctx = out.getContext('2d')!;
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, out.width, out.height);
    ctx.drawImage(full, sx, sy, sw, sh, 0, 0, out.width, out.height);
    applyFilter(out, filter);
    out.toBlob((b) => {
      setBusy(false);
      if (b) onDone(new File([b], `${file.name.replace(/\.[^.]+$/, '') || 'scan'}.jpg`, { type: 'image/jpeg', lastModified: Date.now() }));
    }, 'image/jpeg', 0.9);
  };

  const H = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];
  const pos: Record<string, string> = { nw: 'left-0 top-0', n: 'left-1/2 top-0', ne: 'left-full top-0', e: 'left-full top-1/2', se: 'left-full top-full', s: 'left-1/2 top-full', sw: 'left-0 top-full', w: 'left-0 top-1/2' };
  const cursor: Record<string, string> = { nw: 'cursor-nwse-resize', se: 'cursor-nwse-resize', ne: 'cursor-nesw-resize', sw: 'cursor-nesw-resize', n: 'cursor-ns-resize', s: 'cursor-ns-resize', e: 'cursor-ew-resize', w: 'cursor-ew-resize' };
  const seg = (on: boolean) => `rounded-md px-2 py-1 text-xs ${on ? 'bg-pine text-white' : 'text-ink-soft hover:bg-sunken'}`;
  return (
    <Dialog open onClose={onCancel} title="Edit image" wide>
      {failed ? (
        <div className="space-y-4">
          <p className="text-sm text-muted">This image format can't be edited in the browser (for example HEIC). You can upload it as it is.</p>
          <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onCancel}>Cancel</button><button type="button" className="btn-primary" onClick={() => onDone(file)}>Upload as is</button></div>
        </div>
      ) : (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            <button type="button" className="btn-secondary btn-sm" onClick={() => setRot((r) => (r + 270) % 360)} aria-label="Rotate left">⟲ Rotate</button>
            <button type="button" className="btn-secondary btn-sm" onClick={() => setRot((r) => (r + 90) % 360)} aria-label="Rotate right">⟳ Rotate</button>
            <button type="button" className="btn-secondary btn-sm" aria-pressed={flip} onClick={() => setFlip((f) => !f)}>⇋ Flip</button>
            <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label="Crop shape">{ASPECTS.map(([l, a]) => <button key={l} type="button" className={seg(aspect === a)} aria-pressed={aspect === a} onClick={() => fit(a)}>{l}</button>)}</div>
            <div className="inline-flex rounded-lg border border-line p-0.5" role="group" aria-label="Look">{(Object.keys(FILTERS) as Filter[]).map((k) => <button key={k} type="button" className={seg(filter === k)} aria-pressed={filter === k} onClick={() => setFilter(k)}>{FILTERS[k]}</button>)}</div>
            <button type="button" className="btn-ghost btn-sm" onClick={() => { setRot(0); setFlip(false); setFilter('original'); setAspect(null); setCrop({ x: 0, y: 0, w: 1, h: 1 }); }}>Reset</button>
          </div>
          <div className="flex justify-center rounded-lg bg-ink/90 p-3">
            {!bitmap ? <p className="py-20 text-sm text-white/70">Loading image…</p> : (
              <div ref={wrap} className="relative inline-block touch-none select-none overflow-hidden" onPointerMove={onMove} onPointerUp={() => { drag.current = null; }}>
                <canvas ref={canvas} className="block max-h-[58vh] max-w-full" style={{ filter: CSS_FILTER[filter] }} />
                <div role="slider" tabIndex={0} aria-label="Crop area. Arrow keys move it; Shift plus arrow keys resize it." aria-valuetext={`${Math.round(crop.w * 100)}% by ${Math.round(crop.h * 100)}%`}
                  onKeyDown={onKey} onPointerDown={onDown('move')}
                  className="absolute cursor-move border-2 border-white outline-none focus-visible:border-gold"
                  style={{ left: `${crop.x * 100}%`, top: `${crop.y * 100}%`, width: `${crop.w * 100}%`, height: `${crop.h * 100}%`, boxShadow: '0 0 0 9999px rgba(0,0,0,0.55)' }}>
                  <div aria-hidden className="pointer-events-none absolute inset-0 grid grid-cols-3 grid-rows-3">{Array.from({ length: 9 }).map((_, i) => <div key={i} className="border border-white/25" />)}</div>
                  {H.map((h) => <span key={h} aria-hidden onPointerDown={onDown(h)} className={`absolute h-4 w-4 -translate-x-1/2 -translate-y-1/2 rounded-sm border-2 border-pine bg-white ${pos[h]} ${cursor[h]}`} />)}
                </div>
              </div>
            )}
          </div>
          <p className="text-xs text-muted">Drag the box or its handles to crop; arrow keys nudge it. Saved as a JPEG up to {MAX_SIDE}px on the long side.</p>
          <div className="flex flex-wrap justify-end gap-2 border-t border-line pt-4">
            <button type="button" className="btn-secondary" onClick={onCancel}>Cancel</button>
            <button type="button" className="btn-secondary" onClick={() => onDone(file)}>Use original</button>
            <button type="button" className="btn-primary" disabled={!bitmap || busy} onClick={() => void apply()}>{busy ? 'Saving…' : 'Apply & use'}</button>
          </div>
        </div>
      )}
    </Dialog>
  );
}

/** A form field that holds a Vault document: drop a file (images can be cropped first), pick an existing one, or remove it. */
export function DocumentField({ value, onChange, scopeId, docType, title }: { value: string; onChange: (id: string) => void; scopeId: string; docType: string; title?: string }) {
  const { path } = useWorkspace();
  const upload = useVaultUpload();
  const doc = useResource('documents', value || undefined);
  const [editing, setEditing] = useState<File | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [err, setErr] = useState<unknown>(null);
  const [mode, setMode] = useState<'drop' | 'pick'>('drop');
  const [replace, setReplace] = useState(false);
  const existing = useResourceList('documents', { limit: 200 }, mode === 'pick');
  const send = async (f: File) => {
    setEditing(null); setErr(null); setBusy(f.name);
    try { onChange(await upload(f, { scopeId, docType, title: title || f.name })); setReplace(false); } catch (x) { setErr(x); } finally { setBusy(null); }
  };
  const take = (fs: File[]) => { const f = fs[0]; if (!f) return; if (isEditableImage(f)) setEditing(f); else void send(f); };
  return (
    <div className="space-y-2">
      {value && !replace ? (
        <div className="flex flex-wrap items-center gap-3 rounded-lg border border-line bg-surface px-3 py-2">
          <span aria-hidden className="text-muted">▣</span>
          <span className="min-w-0 flex-1 truncate text-sm">{doc.data?._title ?? (doc.isLoading ? 'Loading…' : 'Linked document')}
            {doc.data?.status ? <span className="ml-2 text-xs text-muted">{doc.data.status === 'quarantined' ? 'being scanned' : String(doc.data.status).replace(/_/g, ' ')}</span> : null}</span>
          <Link className="link text-xs" to={path(`vault/${value}`)} target="_blank" rel="noopener">Open</Link>
          <button type="button" className="link text-xs" onClick={() => setReplace(true)}>Replace</button>
          <button type="button" className="link text-xs text-negative" onClick={() => onChange('')}>Remove</button>
        </div>
      ) : !scopeId ? <p className="rounded-lg bg-sunken/60 px-3 py-2 text-xs text-muted">Choose a privacy scope above to attach a document.</p> : (
        <>
          {mode === 'drop'
            ? (busy ? <p className="rounded-lg border border-line px-3 py-4 text-center text-sm" role="status">Uploading {busy}… it's encrypted and scanned before anyone can open it.</p>
              : <Dropzone onFiles={take} compact label="Drop a scan, photo or PDF" />)
            : <select aria-label="Choose a Vault document" value="" onChange={(e) => { if (e.target.value) { onChange(e.target.value); setReplace(false); setMode('drop'); } }}>
                <option value="">— Choose from the Vault —</option>{(existing.data?.data ?? []).map((d) => <option key={d.id} value={d.id}>{d._title}</option>)}</select>}
          <div className="flex gap-3 text-xs">
            <button type="button" className="link" onClick={() => setMode(mode === 'drop' ? 'pick' : 'drop')}>{mode === 'drop' ? 'Choose one already in the Vault' : 'Upload a new file instead'}</button>
            {replace && <button type="button" className="link" onClick={() => setReplace(false)}>Keep current</button>}
          </div>
        </>
      )}
      <FormError error={err} />
      {editing && <ImageEditor file={editing} onCancel={() => setEditing(null)} onDone={(f) => void send(f)} />}
    </div>
  );
}

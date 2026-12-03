import { useRef, useState, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useWorkspace } from '../app/workspace';
import { Dialog, FormError, Notice } from './ui';

/** A record's logo or photo as sent by the API (`_image` on resource rows, or from `media/map/{type}`). */
export interface MediaImage {
  id: string | null; url: string; role: 'logo' | 'photo'; source: string; attribution: string | null; license: string | null; page_url: string | null;
  width: number; height: number; pinned?: boolean;
  /** Set for studio shots (subject re-centred on a plain backdrop): shown whole, letterboxed in this colour. */
  backdrop?: string | null;
}

const SOURCE_LABEL: Record<string, string> = { logo_dev: 'Logo.dev', wikimedia: 'Wikimedia Commons', favicon: 'Website icon', streetview: 'Google Street View', link: 'Your link', upload: 'Your upload' };

export function useMediaSrc() {
  const { id } = useWorkspace();
  return (img: MediaImage | null | undefined) => (img ? `/api/v1/${ws(id, img.url)}` : null);
}

/** id → image for every visible record of a type (for pages not built from resource lists). */
export function useMediaMap(type: string, enabled = true) {
  const { id } = useWorkspace();
  return useQuery<Record<string, MediaImage>>({
    queryKey: [id, 'media-map', type], enabled, staleTime: 300_000,
    queryFn: () => api<{ data: Record<string, MediaImage> }>(ws(id, `media/map/${type}`)).then((r) => r.data ?? {}),
  });
}

const HUES = ['bg-[#e7efe9] text-[#2f5a46]', 'bg-[#e9eef5] text-[#2f4a6b]', 'bg-[#f3ece2] text-[#7a5a2e]', 'bg-[#efe9f3] text-[#5b3f73]', 'bg-[#f5e9e9] text-[#7a3434]', 'bg-[#e9f2f3] text-[#2e6a70]'];

function initials(name: string) {
  const words = name.replace(/\(.*?\)/g, '').replace(/[^A-Za-z0-9& ]/g, ' ').split(/\s+/).filter((w) => w && !/^(the|of|and|&|inc|llc|co|corp|na|fsb)$/i.test(w));
  return ((words[0]?.[0] ?? '') + (words[1]?.[0] ?? '')).toUpperCase() || '·';
}

/**
 * A brand mark: the record's logo on a white tile, or its initials when none is known. Sizes in px; `square` for
 * company marks, round for people.
 */
export function Logo({ image, name, size = 32, square = true, className = '' }: { image?: MediaImage | null; name: string; size?: number; square?: boolean; className?: string }) {
  const src = useMediaSrc()(image);
  const [broken, setBroken] = useState(false);
  const shape = square ? 'rounded-lg' : 'rounded-full';
  const style = { width: size, height: size, minWidth: size };
  if (src && !broken) {
    return (
      <span className={`inline-flex items-center justify-center overflow-hidden border border-line bg-white ${shape} ${className}`} style={style}>
        {/* Logo.dev tiles are designed edge to edge; other logos get a little room. */}
        <img src={src} alt="" loading="lazy" decoding="async" onError={() => setBroken(true)} className={`h-full w-full object-contain ${image?.source === 'logo_dev' ? '' : 'p-[8%]'}`} />
      </span>
    );
  }
  const hue = HUES[[...name].reduce((h, c) => (h * 31 + c.charCodeAt(0)) >>> 0, 7) % HUES.length];
  return (
    <span aria-hidden className={`inline-flex select-none items-center justify-center font-semibold ${shape} ${hue} ${className}`} style={{ ...style, fontSize: Math.max(10, size * 0.38) }}>
      {initials(name)}
    </span>
  );
}

/** Logo followed by a label, for list rows and headings. */
export function Branded({ image, name, size = 24, children }: { image?: MediaImage | null; name: string; size?: number; children?: ReactNode }) {
  return <span className="inline-flex min-w-0 items-center gap-2"><Logo image={image} name={name} size={size} /><span className="min-w-0 truncate">{children ?? name}</span></span>;
}

/** A record's photo (home, vehicle, boat), cropped to fill, with its credit. Renders nothing without one unless `placeholder`. */
export function Photo({ image, alt, className = '', placeholder, credit = true }: { image?: MediaImage | null; alt: string; className?: string; placeholder?: ReactNode; credit?: boolean }) {
  const src = useMediaSrc()(image);
  const [broken, setBroken] = useState(false);
  if (!src || broken) return placeholder ? <div className={`flex items-center justify-center bg-sunken text-sm text-muted ${className}`}>{placeholder}</div> : null;
  return (
    <figure className={`relative overflow-hidden bg-sunken ${className}`} style={image?.backdrop ? { backgroundColor: image.backdrop } : undefined}>
      <img src={src} alt={alt} loading="lazy" decoding="async" onError={() => setBroken(true)} className={`h-full w-full ${image?.backdrop ? 'object-contain' : 'object-cover'}`} />
      {credit && image?.attribution && (
        <figcaption className="pointer-events-auto absolute bottom-0 right-0 max-w-full truncate rounded-tl-md bg-black/45 px-1.5 py-0.5 text-[10px] leading-tight text-white/90">
          {image.page_url ? <a href={image.page_url} target="_blank" rel="noreferrer noopener" className="hover:underline">{image.attribution}</a> : image.attribution}
        </figcaption>
      )}
    </figure>
  );
}

interface Detail { role: 'logo' | 'photo'; status: 'auto' | 'pinned' | 'none'; current: MediaImage | null; candidates: MediaImage[]; query: string | null; domain: string | null; resolved_at: string | null; error: string | null }

/** "Change image" for one record: pick another found image, paste a link, upload, search again with other words, or hide it. */
export function ImageDialog({ type, id, name, open, onClose }: { type: string; id: string; name: string; open: boolean; onClose: () => void }) {
  const { id: wsId } = useWorkspace();
  const qc = useQueryClient();
  const src = useMediaSrc();
  const key = [wsId, 'media-detail', type, id];
  const q = useQuery<Detail>({ queryKey: key, enabled: open, queryFn: () => api<{ data: Detail }>(ws(wsId, `media/subjects/${type}/${id}`)).then((r) => r.data) });
  const [err, setErr] = useState<unknown>(null);
  const [busy, setBusy] = useState(false);
  const [url, setUrl] = useState('');
  const [query, setQuery] = useState<string | null>(null);
  const [domain, setDomain] = useState<string | null>(null);
  const [note, setNote] = useState<string | null>(null);
  const file = useRef<HTMLInputElement>(null);
  const d = q.data;
  const refresh = async () => {
    await qc.invalidateQueries({ queryKey: key });
    await qc.invalidateQueries({ queryKey: [wsId, 'media-map', type] });
    await qc.invalidateQueries({ queryKey: [wsId, 'r', type] });
  };
  const run = async (fn: () => Promise<unknown>, done?: string) => {
    setBusy(true); setErr(null); setNote(null);
    try { await fn(); await refresh(); if (done) setNote(done); } catch (e) { setErr(e); } finally { setBusy(false); }
  };
  const patch = (body: Record<string, unknown>, done?: string) => run(() => api(ws(wsId, `media/subjects/${type}/${id}`), { method: 'PATCH', body }), done);
  const upload = (f: File) => run(async () => {
    const fd = new FormData();
    fd.append('file', f);
    await api(ws(wsId, `media/subjects/${type}/${id}/upload`), { method: 'POST', form: fd });
  }, 'Saved.');
  const logo = d?.role !== 'photo';
  return (
    <Dialog open={open} onClose={onClose} title={`${logo ? 'Logo' : 'Photo'} for ${name}`} wide={!logo}>
      {!d ? <p className="text-sm text-muted">Loading…</p> : (
        <div className="space-y-5">
          <div className="flex flex-wrap items-start gap-4">
            {logo ? <Logo image={d.status === 'none' ? null : d.current} name={name} size={88} /> : <Photo image={d.status === 'none' ? null : d.current} alt={name} className="aspect-video w-72 rounded-lg" placeholder="No photo" />}
            <div className="min-w-0 flex-1 text-sm">
              <p className="font-medium">{d.status === 'none' ? 'Hidden' : d.current ? `From ${SOURCE_LABEL[d.current.source] ?? d.current.source}` : 'None found yet'}{d.status === 'pinned' && <span className="badge ml-2 bg-sunken text-ink-soft">Chosen</span>}</p>
              {d.current?.attribution && <p className="text-xs text-muted">{d.current.attribution}{d.current.license ? ` · ${d.current.license}` : ''}</p>}
              {d.error && d.status === 'auto' && !d.current && <p className="text-xs text-muted">{d.error}{d.resolved_at ? '' : ' — searching soon'}</p>}
              <div className="mt-2 flex flex-wrap gap-2">
                {d.status !== 'none' && <button className="btn-ghost btn-sm" disabled={busy} onClick={() => void patch({ status: 'none' }, 'Hidden.')}>Don’t show {logo ? 'a logo' : 'a photo'}</button>}
                {d.status !== 'auto' && <button className="btn-ghost btn-sm" disabled={busy} onClick={() => void patch({ status: 'auto', search: true }, 'Searching again in the background.')}>Find automatically</button>}
              </div>
            </div>
          </div>
          {d.candidates.length > 1 && (
            <section>
              <h3 className="text-sm font-medium">Other {logo ? 'logos' : 'photos'} found</h3>
              <ul className="mt-2 flex flex-wrap gap-2">{d.candidates.map((c) => (
                <li key={c.id}><button type="button" disabled={busy} onClick={() => void patch({ media_id: c.id }, 'Saved.')} aria-label={`Use ${SOURCE_LABEL[c.source] ?? c.source} ${logo ? 'logo' : 'photo'}`}
                  className={`rounded-lg border-2 ${c.id === d.current?.id ? 'border-pine' : 'border-transparent hover:border-line-strong'}`}>
                  {logo ? <span className="block p-1"><img src={src(c) ?? ''} alt="" className="h-14 w-14 rounded border border-line bg-white object-contain p-1.5" /></span>
                    : <img src={src(c) ?? ''} alt="" className="h-24 w-40 rounded object-cover" />}
                  <span className="block px-1 pb-1 text-[10px] text-muted">{SOURCE_LABEL[c.source] ?? c.source}</span>
                </button></li>
              ))}</ul>
            </section>
          )}
          <section className="grid gap-4 md:grid-cols-2">
            <form className="space-y-2" onSubmit={(e) => { e.preventDefault(); if (url) void run(() => api(ws(wsId, `media/subjects/${type}/${id}/link`), { method: 'POST', body: { url } }), 'Saved.').then(() => setUrl('')); }}>
              <label className="field"><span>Use an image link</span><input className="input" type="url" placeholder="https://…" value={url} onChange={(e) => setUrl(e.target.value)} /></label>
              <p className="text-xs text-muted">{logo ? 'A logo image from the company’s site.' : 'A photo you have the right to use (e.g. from your listing or your own album).'} It is downloaded once and stored here.</p>
              <button className="btn-secondary btn-sm" disabled={busy || !url}>Use link</button>
            </form>
            <div className="space-y-2">
              <span className="block text-sm font-medium">Upload {logo ? 'a logo' : 'your photo'}</span>
              <input ref={file} type="file" accept="image/jpeg,image/png,image/webp,image/gif" className="sr-only" onChange={(e) => { const f = e.target.files?.[0]; if (f) void upload(f); e.target.value = ''; }} />
              <button type="button" className="btn-secondary btn-sm" disabled={busy} onClick={() => file.current?.click()}>Choose file…</button>
              <p className="text-xs text-muted">JPEG, PNG, WebP or GIF. Your own photos are never replaced automatically.</p>
            </div>
          </section>
          <form className="grid gap-2 border-t border-line pt-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end" onSubmit={(e) => { e.preventDefault(); void patch({ query: query ?? d.query ?? '', domain: domain ?? d.domain ?? '', search: true }, 'Searching again in the background; this takes a minute.'); }}>
            <label className="field"><span>Search for</span><input className="input" value={query ?? d.query ?? ''} onChange={(e) => setQuery(e.target.value)} placeholder={logo ? 'Company or brand name' : 'Year make model'} /></label>
            {logo ? <label className="field"><span>Website</span><input className="input" value={domain ?? d.domain ?? ''} onChange={(e) => setDomain(e.target.value)} placeholder="example.com" /></label> : <span />}
            <button className="btn-secondary btn-sm" disabled={busy}>Search again</button>
          </form>
          {note && <Notice tone="success">{note}</Notice>}
          <FormError error={err} />
        </div>
      )}
    </Dialog>
  );
}

/** A small "Change logo/photo" button that opens the dialog. */
export function ImageButton({ type, id, name, role }: { type: string; id: string; name: string; role: 'logo' | 'photo' }) {
  const [open, setOpen] = useState(false);
  return (
    <>
      <button type="button" className="btn-ghost btn-sm" onClick={() => setOpen(true)}>{role === 'logo' ? 'Change logo' : 'Change photo'}</button>
      {open && <ImageDialog type={type} id={id} name={name} open={open} onClose={() => setOpen(false)} />}
    </>
  );
}

/** A record's logo looked up by type and id (header marks); click to change it. */
export function RecordMark({ type, id, name, size = 48 }: { type: string; id: string; name: string; size?: number }) {
  const map = useMediaMap(type);
  const [open, setOpen] = useState(false);
  return (
    <>
      <button type="button" onClick={() => setOpen(true)} title="Change logo" aria-label={`Change logo for ${name}`} className="rounded-lg focus-visible:outline-2">
        <Logo image={map.data?.[id]} name={name} size={size} />
      </button>
      {open && <ImageDialog type={type} id={id} name={name} open={open} onClose={() => setOpen(false)} />}
    </>
  );
}

/** A record's photo as a wide banner (homes, vehicles, boats) with a change button; a quiet prompt when there is none. */
export function RecordPhoto({ type, id, name, className = '' }: { type: string; id: string; name: string; className?: string }) {
  const map = useMediaMap(type);
  const [open, setOpen] = useState(false);
  const img = map.data?.[id];
  if (map.isLoading) return null;
  return (
    <div className={`relative overflow-hidden rounded-xl border border-line ${className}`}>
      {img ? <Photo image={img} alt={name} className="aspect-[21/8] w-full" /> : (
        <div className="flex aspect-[21/5] w-full items-center justify-center bg-sunken text-sm text-muted">No photo yet</div>
      )}
      <button type="button" className="btn-secondary btn-sm absolute right-3 top-3 shadow-sm" onClick={() => setOpen(true)}>{img ? 'Change photo' : 'Add photo'}</button>
      {open && <ImageDialog type={type} id={id} name={name} open={open} onClose={() => setOpen(false)} />}
    </div>
  );
}

/** A record's logo in a list or card (looked up by type and id; initials when none). */
export function MarkFor({ type, id, name, size = 32 }: { type: string; id: string; name: string; size?: number }) {
  const map = useMediaMap(type);
  return <Logo image={map.data?.[id]} name={name} size={size} />;
}

/** A record's photo across the top of a card (bleeds to the card's edges); nothing when there is none. */
export function CardPhoto({ type, id, name }: { type: string; id: string; name: string }) {
  const map = useMediaMap(type);
  const img = map.data?.[id];
  return img ? <Photo image={img} alt={name} credit={false} className="pointer-events-none -mx-5 -mt-5 mb-4 aspect-[16/9]" /> : null;
}

/** A security's logo by instrument id or ticker. */
export function TickerLogo({ symbol, id, size = 22 }: { symbol?: string | null; id?: string | null; size?: number }) {
  const map = useMediaMap('instruments');
  if (!symbol || symbol === 'CASH') return null;
  const img = (id ? map.data?.[id] : undefined) ?? map.data?.[`sym:${symbol.toUpperCase()}`];
  return <Logo image={img} name={symbol} size={size} className="align-middle" />;
}

/** A small photo thumbnail for table rows (homes, vehicles); a blank tile when none. */
export function Thumb({ type, id }: { type: string; id: string }) {
  const map = useMediaMap(type);
  return <Photo image={map.data?.[id]} alt="" credit={false} className="h-9 w-14 shrink-0 rounded-md" placeholder={<span aria-hidden />} />;
}

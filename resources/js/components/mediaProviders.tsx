import { useState, type FormEvent } from 'react';
import { useCommand, useWsQuery } from '../api/hooks';
import { JobStatus } from './security';
import { Card, Dialog, FormError, Query, StatusBadge } from './ui';
import { num } from '../lib/format';

interface MediaProvider { provider: string; label: string; url: string; fields: Record<string, string>; configured: boolean; enabled: boolean; hint: string | null; edit_version: number }
interface Coverage { type: string; label: string; role: 'logo' | 'photo'; searched: number; found: number; pinned: number }
interface MediaProviders { providers: MediaProvider[]; coverage: Coverage[]; free_sources: string[] }

/** Logos & photos: image-source keys, coverage and a "find now" action (Integrations page). */
export function MediaSourcesCard() {
  const q = useWsQuery<MediaProviders>(['media', 'providers'], 'media/providers');
  const refresh = useCommand<Record<string, never>, { job: string | null; queued: boolean }>('media/refresh');
  const [editing, setEditing] = useState<MediaProvider | null>(null);
  const [job, setJob] = useState<string | null>(null);
  return (
    <Card title="Logos & photos" subtitle="Brand logos for institutions, insurers, lenders, employers, vendors, programs and securities; photos for homes and vehicles"
      actions={<button className="btn-secondary btn-sm" disabled={refresh.isPending} onClick={() => refresh.mutate({}, { onSuccess: (r) => setJob(r.job) })}>Find logos & photos now</button>}>
      <Query q={q}>
        {(d) => (
          <div className="space-y-4">
            <p className="text-sm text-ink-soft">
              Images come only from public sources: {d.free_sources.join('; ')}, plus the optional services below. Nothing is generated.
              Each image is downloaded once by a background job, checked, converted to WebP and kept with its source and license. Change any image from the record's edit dialog.
            </p>
            {job && <JobStatus jobId={job} />}
            <ul className="divide-y divide-line rounded-lg border border-line">
              {d.providers.map((p) => (
                <li key={p.provider} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                  <div className="min-w-0">
                    <p className="font-medium"><a className="hover:underline" href={p.url} target="_blank" rel="noreferrer noopener">{p.label}</a></p>
                    <p className="text-xs text-muted">{p.configured ? `Keys saved (${p.hint ?? 'hidden'})` : 'Not set up'}{p.provider === 'google_maps' ? ' · street photos are shown live, never stored' : ''}</p>
                  </div>
                  <span className="flex items-center gap-2">
                    <StatusBadge status={p.configured ? (p.enabled ? 'active' : 'disabled') : 'not_configured'} />
                    <button className="btn-secondary btn-sm" onClick={() => setEditing(p)}>{p.configured ? 'Edit' : 'Set up'}</button>
                  </span>
                </li>
              ))}
            </ul>
            <div className="table-wrap">
              <table className="data-table">
                <caption className="sr-only">Image coverage by record type</caption>
                <thead><tr><th>Records</th><th>Image</th><th className="text-right">Searched</th><th className="text-right">Found</th><th className="text-right">Chosen by you</th></tr></thead>
                <tbody>
                  {d.coverage.map((c) => (
                    <tr key={c.type}><td>{c.label}</td><td>{c.role === 'logo' ? 'Logo' : 'Photo'}</td><td className="text-right">{num(c.searched)}</td><td className="text-right">{num(c.found)}</td><td className="text-right">{num(c.pinned)}</td></tr>
                  ))}
                </tbody>
              </table>
            </div>
            {d.providers.some((p) => p.provider === 'logo_dev' && p.configured) && (
              <p className="text-xs text-muted"><a className="hover:underline" href="https://logo.dev" target="_blank" rel="noreferrer noopener">Logos provided by Logo.dev</a></p>
            )}
          </div>
        )}
      </Query>
      {editing && <ProviderDialog p={editing} onClose={() => setEditing(null)} />}
    </Card>
  );
}

function ProviderDialog({ p, onClose }: { p: MediaProvider; onClose: () => void }) {
  const save = useCommand<Record<string, string | boolean>>(`media/providers/${p.provider}`, 'PUT');
  const [vals, setVals] = useState<Record<string, string>>({});
  const [enabled, setEnabled] = useState(p.configured ? p.enabled : true);
  const submit = (e: FormEvent) => {
    e.preventDefault();
    // Blank fields keep the saved key.
    const body: Record<string, string | boolean> = { enabled };
    for (const [k, v] of Object.entries(vals)) if (v.trim()) body[k] = v.trim();
    save.mutate(body, { onSuccess: onClose });
  };
  return (
    <Dialog open title={`${p.label} keys`} onClose={onClose}>
      <form className="space-y-4" onSubmit={submit}>
        <p className="text-sm text-ink-soft">Keys are encrypted on the server and never shown again.{p.configured ? ' Leave a field blank to keep the saved key.' : ''} Saving asks you to verify with your authenticator.</p>
        {Object.entries(p.fields).map(([k, label]) => (
          <label key={k} className="block">
            <span className="label">{label}</span>
            <input className="input" type="password" autoComplete="off" spellCheck={false} value={vals[k] ?? ''} placeholder={p.configured ? 'Saved — unchanged' : ''}
              onChange={(e) => setVals({ ...vals, [k]: e.target.value })} />
          </label>
        ))}
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={enabled} onChange={(e) => setEnabled(e.target.checked)} />Use this source</label>
        <FormError error={save.error} />
        <div className="flex justify-end gap-2">
          <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
          <button className="btn-primary" disabled={save.isPending}>Save</button>
        </div>
      </form>
    </Dialog>
  );
}

import { useState } from 'react';
import { Link, useParams } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, Notice, PageHeader, Query, StatusBadge } from '../components/ui';
import { RecordPicker, useMetaFor } from '../components/resource';
import { DocThumb } from '../components/documents';
import { InboxBadge, type InboxAttachment, type InboxMessage } from '../components/inbox';
import { date, humanize } from '../lib/format';

const LINK_TYPES: [string, string, string][] = [['property', 'properties', 'Property'], ['improvement', 'property_improvements', 'Property improvement'],
  ['home_system', 'home_systems', 'Home system or appliance'], ['asset', 'assets', 'Asset or vehicle'],
  ['account', 'accounts', 'Account'], ['liability', 'liabilities', 'Debt'], ['policy', 'insurance_policies', 'Insurance policy'], ['claim', 'insurance_claims', 'Insurance claim'], ['person', 'persons', 'Person'],
  ['entity', 'legal_entities', 'Entity or trust'], ['employment', 'employments', 'Job']];

interface Draft { selected: boolean; title: string; doc_type: string; tax_year: string; subject_type: string; subject_id: string }

const kb = (n: number) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
const verdictTone = (v?: string) => (v === 'PASS' ? 'clean' : v === 'FAIL' ? 'failed' : 'pending');

export default function InboxMessagePage() {
  const { message = '' } = useParams();
  const { id, path } = useWorkspace();
  const qc = useQueryClient();
  const q = useWsQuery<InboxMessage>(['inbox-message', message], `inbox/messages/${message}`, { refetchInterval: (x) => (x.state.data?.status === 'processing' ? 4000 : false) });
  const meta = useMetaFor('documents');
  const types = meta?.fields.find((f) => f.name === 'doc_type')?.values ?? [];
  const [drafts, setDrafts] = useState<Record<string, Draft>>({});
  const [saveBody, setSaveBody] = useState(false);
  const [allow, setAllow] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<unknown>(null);
  const [done, setDone] = useState<string | null>(null);

  const run = async (p: string, body: unknown, ok: string) => {
    setBusy(true); setErr(null); setDone(null);
    try {
      await api(ws(id, p), { method: 'POST', body });
      setDone(ok);
      void qc.invalidateQueries({ queryKey: [id] });
    } catch (x) { setErr(x); } finally { setBusy(false); }
  };

  return (
    <Query q={q}>
      {(m) => {
        const pending = m.attachments.filter((a) => a.status === 'pending' && a.document_id);
        const draft = (a: InboxAttachment): Draft => drafts[a.id] ?? { selected: true, title: a.filename.replace(/\.[^.]+$/, ''), doc_type: 'other', tax_year: '', subject_type: '', subject_id: '' };
        const set = (a: InboxAttachment, patch: Partial<Draft>) => setDrafts((d) => ({ ...d, [a.id]: { ...draft(a), ...patch } }));
        const chosen = pending.filter((a) => draft(a).selected);
        const open = ['new', 'held'].includes(m.status);
        return (
          <div className="space-y-6">
            <PageHeader eyebrow="Imports · Email" title={m.subject || '(no subject)'} crumbs={[{ label: 'Imports', to: 'imports' }]}
              description={<>From <strong>{m.from_name ? `${m.from_name} <${m.from_address}>` : m.from_address ?? 'unknown sender'}</strong> to {m.to} · {date(m.received_at)}</>}
              actions={<>
                <InboxBadge status={m.status} />
                {open && <button type="button" className="btn-secondary btn-sm" disabled={busy} onClick={() => void run(`inbox/messages/${m.id}/dismiss`, {}, 'Dismissed.')}>Dismiss</button>}
              </>} />
            {m.status === 'processing' && <Notice>Reading the message and scanning its attachments…</Notice>}
            {m.status === 'failed' && <Notice tone="danger">This message could not be read{m.error ? `: ${m.error}` : '.'}</Notice>}
            {m.status === 'held' && (
              <Notice tone="warning">
                <p>Held: {m.trusted ? '' : 'the sender is not on this address\u2019s allowed list or did not pass email authentication. '}Check it is genuine before filing anything; attachments are virus-scanned either way.</p>
                <div className="mt-2 flex flex-wrap items-center gap-3">
                  <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="h-4 w-4 min-h-0" checked={allow} onChange={(e) => setAllow(e.target.checked)} /> Always accept {m.from_address}</label>
                  <button type="button" className="btn-primary btn-sm" disabled={busy} onClick={() => void run(`inbox/messages/${m.id}/release`, { allow_sender: allow }, 'Released.')}>It's genuine</button>
                </div>
              </Notice>
            )}
            {done && <Notice tone="success">{done}</Notice>}
            <FormError error={err} />

            <Card title={`Attachments (${m.attachments.length})`} subtitle="Choose what to keep: each one gets a title, type and year in the vault, and can be attached to the record it belongs to.">
              {m.attachments.length === 0 ? <p className="text-sm text-muted">No attachments.</p> : (
                <ul className="space-y-4">
                  {m.attachments.map((a) => {
                    const d = draft(a);
                    const can = a.status === 'pending' && !!a.document_id && m.status !== 'dismissed';
                    const linkType = LINK_TYPES.find(([t]) => t === d.subject_type);
                    return (
                      <li key={a.id} className="grid grid-cols-1 gap-4 rounded-lg border border-line p-4 md:grid-cols-[9rem_1fr]">
                        {a.document_id ? <DocThumb d={{ id: a.document_id, title: a.filename, doc_type: null, status: a.document_status, created_at: '', role: null, mime: a.mime }} className="h-36" />
                          : <div className="flex h-36 items-center justify-center rounded-lg border border-line bg-sunken text-xs text-muted">Not stored</div>}
                        <div className="min-w-0 space-y-3">
                          <div className="flex flex-wrap items-start justify-between gap-2">
                            <div className="min-w-0">
                              <p className="truncate font-medium" title={a.filename}>{a.filename}</p>
                              <p className="text-xs text-muted">{[a.mime, kb(a.size_bytes), a.document_status === 'quarantined' ? 'scanning' : a.document_status].filter(Boolean).join(' · ')}</p>
                              {a.note && <p className="text-xs text-muted">{a.note}</p>}
                            </div>
                            <div className="flex items-center gap-2">
                              <StatusBadge status={a.status === 'filed' ? 'completed' : a.status === 'pending' ? 'pending' : a.status === 'discarded' ? 'cancelled' : 'unsupported'} label={humanize(a.status)} />
                              {a.document_id && a.status === 'filed' && <Link className="link text-sm" to={path(`vault/${a.document_id}`)}>Open</Link>}
                              {can && <button type="button" className="btn-secondary btn-sm" disabled={busy} onClick={() => void run(`inbox/attachments/${a.id}/discard`, {}, `Discarded ${a.filename}.`)}>Discard</button>}
                            </div>
                          </div>
                          {can && (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                              <label className="flex items-center gap-2 text-sm lg:col-span-4"><input type="checkbox" className="h-4 w-4 min-h-0" checked={d.selected} onChange={(e) => set(a, { selected: e.target.checked })} /> File this attachment</label>
                              <label className="field sm:col-span-2"><span>Title</span><input value={d.title} maxLength={255} onChange={(e) => set(a, { title: e.target.value })} /></label>
                              <label className="field"><span>Type</span><select value={d.doc_type} onChange={(e) => set(a, { doc_type: e.target.value })}>{types.map((t) => <option key={t} value={t}>{humanize(t)}</option>)}</select></label>
                              <label className="field"><span>Tax year <span className="text-muted">(optional)</span></span><input inputMode="numeric" value={d.tax_year} onChange={(e) => set(a, { tax_year: e.target.value.replace(/\D/g, '').slice(0, 4) })} /></label>
                              <label className="field"><span>Attach to <span className="text-muted">(optional)</span></span>
                                <select value={d.subject_type} onChange={(e) => set(a, { subject_type: e.target.value, subject_id: '' })}><option value="">Vault only</option>{LINK_TYPES.map(([t, , l]) => <option key={t} value={t}>{l}</option>)}</select></label>
                              {linkType && <div className="sm:col-span-2 lg:col-span-3"><RecordPicker type={linkType[1]} label={linkType[2]} value={d.subject_id} onChange={(v) => set(a, { subject_id: v })} /></div>}
                            </div>
                          )}
                        </div>
                      </li>
                    );
                  })}
                </ul>
              )}
              {open && (
                <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
                  <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="h-4 w-4 min-h-0" checked={saveBody} onChange={(e) => setSaveBody(e.target.checked)} /> Also save the email text as a document</label>
                  <button type="button" className="btn-primary" disabled={busy || (!chosen.length && !saveBody)}
                    onClick={() => void run(`inbox/messages/${m.id}/file`, { save_body: saveBody, items: chosen.map((a) => {
                      const d = draft(a);
                      return { attachment_id: a.id, title: d.title || a.filename, doc_type: d.doc_type, tax_year: d.tax_year ? Number(d.tax_year) : null,
                        subject_type: d.subject_type && d.subject_id ? d.subject_type : null, subject_id: d.subject_type && d.subject_id ? d.subject_id : null };
                    }) }, `Filed ${chosen.length + (saveBody ? 1 : 0)} document${chosen.length + (saveBody ? 1 : 0) === 1 ? '' : 's'} to the vault.`)}>
                    File {chosen.length ? `${chosen.length} attachment${chosen.length === 1 ? '' : 's'}` : 'email text'}</button>
                </div>
              )}
            </Card>

            <Card title="Message" subtitle="As received. Links and images in the email are not loaded.">
              <div className="mb-3 flex flex-wrap gap-2 text-xs">
                {(['spf', 'dkim', 'dmarc', 'spam', 'virus'] as const).map((k) => <StatusBadge key={k} status={verdictTone(m.verdicts[k])} label={`${k.toUpperCase()} ${m.verdicts[k] ?? '—'}`} />)}
              </div>
              <pre className="max-h-[32rem] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-sunken p-4 font-sans text-sm">{m.body_text || '(no text)'}</pre>
            </Card>
          </div>
        );
      }}
    </Query>
  );
}

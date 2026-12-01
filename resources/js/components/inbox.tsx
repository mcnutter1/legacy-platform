import { useState } from 'react';
import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { api, ws } from '../api/client';
import { useWsQuery } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, Empty, FormError, Notice, Query, StatusBadge } from './ui';
import { Segmented } from './trendChart';
import { date } from '../lib/format';

export interface InboxAddress { id: string; address: string; scope_id: string; scope: string | null; allowed_senders: string[]; active: boolean; last_received_at: string | null; edit_version: number }
export interface InboxSummary {
  id: string; scope_id: string; from_address: string | null; from_name: string | null; subject: string | null; received_at: string | null; status: string; trusted: boolean;
  attachment_count: number; pending_attachments: number; to: string; edit_version: number;
}
export interface InboxAttachment { id: string; filename: string; mime: string | null; size_bytes: number; status: string; note: string | null; document_id: string | null; document_status: string | null; document_title: string | null }
export interface InboxMessage extends InboxSummary {
  body_text: string | null; verdicts: Record<string, string>; recipients: string[]; message_id_header: string | null; size_bytes: number | null; error: string | null; attachments: InboxAttachment[];
}

const STATUS_LABEL: Record<string, string> = { processing: 'Reading', new: 'New', held: 'Held', filed: 'Filed', dismissed: 'Dismissed', failed: 'Failed' };
const STATUS_TONE: Record<string, string> = { processing: 'leased', new: 'needs_review', held: 'quarantined', filed: 'completed', dismissed: 'cancelled', failed: 'failed' };
export const inboxStatus = (s: string) => STATUS_LABEL[s] ?? s;
export function InboxBadge({ status }: { status: string }) {
  return <StatusBadge status={STATUS_TONE[status] ?? status} label={inboxStatus(status)} />;
}

/** The member's import addresses: copy, and who may send to each. */
export function InboxAddresses() {
  const q = useWsQuery<{ domain: string; enabled: boolean; addresses: InboxAddress[] }>(['inbox-addresses'], 'inbox/addresses');
  return (
    <Card title="Your import addresses" subtitle="Forward or send documents here: invoices, statements, policies, receipts. Each address files into one privacy scope. Mail from senders not on the list is held for you to check.">
      <Query q={q}>
        {(d) => (
          <div className="space-y-3">
            {!d.enabled && <Notice tone="warning">Email receiving is not switched on yet; addresses are ready and start working once the mail service is connected.</Notice>}
            {d.addresses.length === 0 ? <p className="text-sm text-muted">You can't add documents to any scope, so there is no address for you.</p>
              : d.addresses.map((a) => <AddressRow key={a.id} a={a} />)}
          </div>
        )}
      </Query>
    </Card>
  );
}

function AddressRow({ a }: { a: InboxAddress }) {
  const { id } = useWorkspace();
  const qc = useQueryClient();
  const [edit, setEdit] = useState(false);
  const [list, setList] = useState(a.allowed_senders.join('\n'));
  const [err, setErr] = useState<unknown>(null);
  const [copied, setCopied] = useState(false);
  const save = async () => {
    setErr(null);
    try {
      await api(ws(id, `inbox/addresses/${a.id}`), { method: 'PATCH', ifMatch: a.edit_version, body: { allowed_senders: list.split(/[\s,;]+/).filter(Boolean) } });
      setEdit(false);
      void qc.invalidateQueries({ queryKey: [id] });
    } catch (x) { setErr(x); }
  };
  return (
    <div className="rounded-lg border border-line p-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="min-w-0">
          <p className="eyebrow">{a.scope ?? 'Scope'}</p>
          <p className="truncate font-mono text-sm" title={a.address}>{a.address}</p>
        </div>
        <div className="flex gap-2">
          <button type="button" className="btn-secondary btn-sm" onClick={() => { void navigator.clipboard?.writeText(a.address); setCopied(true); setTimeout(() => setCopied(false), 1500); }}>
            {copied ? 'Copied' : 'Copy'}</button>
          <button type="button" className="btn-secondary btn-sm" onClick={() => setEdit((x) => !x)} aria-expanded={edit}>Allowed senders ({a.allowed_senders.length})</button>
        </div>
      </div>
      {edit && (
        <div className="mt-3 space-y-2">
          <label className="field"><span>Accepted from (one per line; <code>@example.com</code> allows a whole domain)</span>
            <textarea rows={3} value={list} onChange={(e) => setList(e.target.value)} /></label>
          <FormError error={err} />
          <div className="flex justify-end gap-2"><button type="button" className="btn-secondary btn-sm" onClick={() => setEdit(false)}>Cancel</button>
            <button type="button" className="btn-primary btn-sm" onClick={() => void save()}>Save</button></div>
        </div>
      )}
    </div>
  );
}

/** Messages received at the member's addresses. */
export function InboxList() {
  const { path } = useWorkspace();
  const [status, setStatus] = useState<'open' | 'filed' | 'dismissed'>('open');
  const q = useWsQuery<InboxSummary[]>(['inbox', status], 'inbox/messages', { query: { status }, refetchInterval: 20000 });
  return (
    <section className="card">
      <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-4 sm:px-6">
        <div><h2 className="text-lg">Inbox</h2><p className="text-xs text-muted">Open a message to file its attachments to the vault and to records, or dismiss it.</p></div>
        <Segmented label="Inbox view" value={status} onChange={setStatus} options={[['open', 'Open'], ['filed', 'Filed'], ['dismissed', 'Dismissed']]} />
      </div>
      <div className="card-pad">
        <Query q={q}>
          {(rows) => rows.length === 0 ? <Empty title={status === 'open' ? 'Nothing waiting' : 'Nothing here'}>Email sent to your import addresses shows up here within a minute or two.</Empty> : (
            <div className="table-wrap">
              <table className="data-table">
                <thead><tr><th scope="col">From</th><th scope="col">Subject</th><th scope="col">To</th><th scope="col" className="text-right">Attachments</th><th scope="col">Received</th><th scope="col">Status</th></tr></thead>
                <tbody>
                  {rows.map((m) => (
                    <tr key={m.id}>
                      <td className="max-w-48 truncate">{m.from_name ?? m.from_address ?? '—'}{m.from_name && <span className="block truncate text-xs text-muted">{m.from_address}</span>}</td>
                      <td><Link className="link" to={path(`imports/email/${m.id}`)}>{m.subject || '(no subject)'}</Link></td>
                      <td className="max-w-40 truncate text-xs text-muted">{m.to}</td>
                      <td className="text-right num">{m.attachment_count}{m.pending_attachments > 0 && <span className="block text-xs text-muted">{m.pending_attachments} to file</span>}</td>
                      <td className="num">{date(m.received_at)}</td>
                      <td><InboxBadge status={m.status} />{!m.trusted && m.status !== 'processing' && <span className="block text-xs text-muted">unverified sender</span>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Query>
      </div>
    </section>
  );
}

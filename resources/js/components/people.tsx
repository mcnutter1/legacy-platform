import { useState } from 'react';
import { Link } from 'react-router';
import { useSaveResource } from '../api/hooks';
import { useWorkspace } from '../app/workspace';
import { Card, FormError, StatusBadge } from './ui';
import { RecordPicker } from './resource';
import { date, humanize } from '../lib/format';

const TONES: Record<string, string> = { minor: 'bg-gold-tint text-warning', adult: 'bg-pine-tint text-pine', senior: 'bg-info/10 text-info', deceased: 'bg-sunken text-muted' };

export function Avatar({ name, stage, size = 'md' }: { name: string; stage?: string; size?: 'md' | 'lg' }) {
  const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]!.toUpperCase()).join('');
  return <span aria-hidden className={`inline-flex shrink-0 items-center justify-center rounded-full font-serif ${TONES[stage ?? 'adult']} ${size === 'lg' ? 'h-16 w-16 text-2xl' : 'h-11 w-11 text-base'}`}>{initials}</span>;
}

/** "Expired 3 days ago" / "In 45 days" chip for anything with a due or expiry date. */
export function DueChip({ date: d, status }: { date: string | null; status: string }) {
  if (!d) return <span className="badge bg-sunken text-muted">No expiry</span>;
  const days = Math.round((new Date(`${d}T12:00:00`).getTime() - Date.now()) / 86400000);
  const text = days < 0 ? `${-days}d overdue` : days === 0 ? 'Today' : days < 60 ? `In ${days}d` : days < 730 ? `In ${Math.round(days / 30.4)} mo` : `In ${Math.round(days / 365)} yrs`;
  const tone = status === 'expired' ? 'bg-negative/10 text-negative' : status === 'expiring' ? 'bg-gold-tint text-warning' : status === 'inactive' ? 'bg-sunken text-muted' : 'bg-positive/10 text-positive';
  return <span className={`badge min-w-20 justify-center ${tone}`}>{status === 'expired' && days < 0 ? 'Expired' : text}</span>;
}

export function Readiness({ score, className = '' }: { score: number; className?: string }) {
  const tone = score >= 80 ? 'bg-positive' : score >= 50 ? 'bg-gold' : 'bg-negative';
  return (
    <div className={className}>
      <div className="flex justify-between text-xs"><span className="text-ink-soft">Readiness</span><span className="num font-medium">{score}%</span></div>
      <div className="mt-1 h-1.5 rounded-full bg-sunken" role="img" aria-label={`Readiness ${score}%`}><div className={`h-1.5 rounded-full ${tone}`} style={{ width: `${score}%` }} /></div>
    </div>
  );
}

export interface VaultDoc { id: string; title: string; doc_type: string | null; status: string | null; created_at: string; role: string | null }

/** Vault documents for a person or entity, with a picker to link another one. */
export function LinkedDocuments({ subjectType, subjectId, scopeId, docs }: { subjectType: 'person' | 'entity'; subjectId: string; scopeId: string; docs: VaultDoc[] }) {
  const { path } = useWorkspace();
  const save = useSaveResource('document_links');
  const [doc, setDoc] = useState('');
  const [role, setRole] = useState('');
  return (
    <Card title="Vault documents" subtitle="Scans and originals linked to this record, from IDs, estate documents or linked directly" pad={false}
      actions={<Link className="btn-secondary btn-sm" to={path('vault')}>Upload to the Vault</Link>}>
      {docs.length ? (
        <ul className="divide-y divide-line">{docs.map((d) => (
          <li key={d.id}><Link to={path(`vault/${d.id}`)} className="flex items-center gap-3 px-5 py-3 hover:bg-sunken/40">
            <span aria-hidden className="text-muted">▣</span>
            <span className="min-w-0 flex-1"><span className="font-medium">{d.title}</span><span className="block text-xs text-muted">{[d.role, d.doc_type ? humanize(d.doc_type) : null, `added ${date(d.created_at)}`].filter(Boolean).join(' · ')}</span></span>
            <StatusBadge status={d.status} />
          </Link></li>
        ))}</ul>
      ) : <p className="px-5 py-4 text-sm text-muted">No documents linked yet.</p>}
      <form className="flex flex-wrap items-end gap-3 border-t border-line px-5 py-3" onSubmit={(e) => { e.preventDefault(); save.mutate({ data: { scope_id: scopeId, document_id: doc, subject_type: subjectType, subject_id: subjectId, role: role || null } }, { onSuccess: () => { setDoc(''); setRole(''); } }); }}>
        <div className="min-w-56 flex-1"><RecordPicker type="documents" value={doc} onChange={setDoc} label="Link a vault document" /></div>
        <label className="field"><span>What it is (optional)</span><input value={role} onChange={(e) => setRole(e.target.value)} placeholder="e.g. Passport scan" /></label>
        <button className="btn-secondary" disabled={!doc || save.isPending}>Link</button>
        <FormError error={save.error} />
      </form>
    </Card>
  );
}

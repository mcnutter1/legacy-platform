import type { AnyRecord } from '../api/types';
import { useNavigate } from 'react-router';
import { useWorkspace } from '../app/workspace';
import { useMeta } from '../api/hooks';
import { CardLink, RefLabel, ResourceSection } from './resource';
import { DocThumb } from './documents';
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

// Mirrors PeopleService::RENEW_DAYS (days before expiry to start renewing).
const RENEW_DAYS: Record<string, number> = { passport: 270, passport_card: 270, global_entry: 180, tsa_precheck: 180, nexus: 180, green_card: 180, visa: 180,
  professional_license: 90, firearm_license: 90, drivers_license: 60, real_id: 60, state_id: 60 };

/** Expiry status of an ID record, as the family overview computes it. */
export function idExpiry(r: AnyRecord) {
  const expires = r.expires_on ? String(r.expires_on) : null;
  const renew = Number(r.renew_reminder_days ?? RENEW_DAYS[String(r.kind)] ?? 60);
  const left = expires ? Math.round((new Date(`${expires}T12:00:00`).getTime() - Date.now()) / 86400000) : null;
  const status = ['lost', 'replaced'].includes(String(r.status)) ? 'inactive' : left === null ? 'none' : left < 0 ? 'expired' : left <= renew ? 'expiring' : 'ok';
  const renewFrom = expires ? new Date(new Date(`${expires}T12:00:00`).getTime() - renew * 86400000).toISOString().slice(0, 10) : null;
  return { status, left, renewFrom, travelWarning: ['passport', 'passport_card'].includes(String(r.kind)) && left !== null && left >= 0 && left < 183 };
}

function IdRecordCard({ r, showPerson }: { r: AnyRecord; showPerson: boolean }) {
  const e = idExpiry(r);
  const kind = humanize(String(r.kind));
  const label = String(r.label || kind);
  const last4 = (r._redacted ?? []).includes('number_last4') ? '•••' : r.number_last4 ? `••••${String(r.number_last4)}` : null;
  const variants = useMeta().data?.resources.person_documents?.variants;
  return (
    <>
      {r.document_id
        ? <DocThumb d={{ id: String(r.document_id), title: label, doc_type: 'id', status: null, created_at: '', role: null }} />
        : <div className="flex h-40 flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-line-strong bg-sunken/40 text-muted">
            <span aria-hidden className="text-2xl">▣</span><span className="text-xs">No scan yet — open to add one</span></div>}
      <div className="mt-3 flex items-start justify-between gap-2">
        <div className="min-w-0"><p className="eyebrow truncate">{showPerson ? <RefLabel type="persons" id={String(r.person_id)} /> : label.toLowerCase() === kind.toLowerCase() ? (r.expires_on ? 'Expires' : 'On file') : kind}</p>
          <p className="mt-1 truncate font-medium" title={label}>{label}</p></div>
        <DueChip date={r.expires_on ? String(r.expires_on) : null} status={e.status} />
      </div>
      <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
        {[...Object.entries(variants?.kinds[String(r.kind)] ?? { issuing_authority: 'Issued by', expires_on: 'Expires' }).filter(([f]) => f !== 'renew_reminder_days'), ['original_location', 'Original kept'] as [string, string]]
          .slice(0, 4).map(([f, l]) => (
            <div key={f} className="min-w-0"><dt className="truncate text-muted">{l.replace(/ \(last 4\)$/, '')}</dt>
              <dd className="truncate">{f === 'number_last4' ? (last4 ?? '—') : (f === 'issued_on' || f === 'expires_on') ? (r[f] ? date(String(r[f])) : f === 'expires_on' ? 'Never' : '—') : String(r[f as keyof AnyRecord] ?? '—')}</dd></div>
          ))}
      </dl>
      {e.travelWarning && <p className="mt-2 text-xs text-warning">Under 6 months left: many countries won't admit you on this passport.</p>}
      {e.status === 'expiring' && <p className="mt-2 text-xs text-warning">Renewal window opened {date(e.renewFrom)}.</p>}
      <div className="mt-2 flex items-center justify-between gap-2 text-xs text-muted">
        <span>{['lost', 'replaced', 'renewing'].includes(String(r.status)) ? humanize(String(r.status)) : r.issued_on ? `Issued ${date(String(r.issued_on))}` : ''}</span>
        {r.document_id ? <CardLink to={`vault/${String(r.document_id)}`} className="shrink-0">Open</CardLink> : null}
      </div>
    </>
  );
}

/** IDs & vital records as cards (or a table) for one person, or everyone when no person is given. Click a card to view or edit; Add creates one. */
export function IdDocumentsSection({ personId, scopeId, title = 'IDs & vital records' }: { personId?: string; scopeId?: string; title?: string }) {
  const { path } = useWorkspace();
  const nav = useNavigate();
  return (
    <ResourceSection type="person_documents" title={title} noun="ID or vital record" filter={personId ? { person_id: personId } : {}} defaults={{ status: 'current', ...(scopeId ? { scope_id: scopeId } : {}) }}
      onOpen={(r) => nav(path(`key-documents/person_documents/${r.id}`))}
      columns={personId ? ['kind', 'label', 'issuing_authority', 'expires_on', 'status'] : undefined} card={(r) => <IdRecordCard r={r} showPerson={!personId} />}
      description="Passports, licenses, Social Security and Medicare cards, certificates and trusted-traveler programs. Only the last 4 characters of a number are kept; attach the scan when adding." />
  );
}

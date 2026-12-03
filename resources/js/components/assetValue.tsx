import { useState, type FormEvent } from 'react';
import { useCommand } from '../api/hooks';
import { Dialog, FormError } from './ui';

export interface ValueRate { rate: number; source: 'owner' | 'ai' | 'default'; note: string | null }

export const RATE_SOURCE: Record<ValueRate['source'], string> = { owner: 'set by you', ai: 'from the AI estimate', default: 'typical for this kind' };
export const signedPct = (r: number) => `${r >= 0 ? '+' : '−'}${Math.abs(r * 100).toFixed(1)}%`;

/** Set or clear the expected yearly change used for projections, the forecast and the estate outlook. */
export function RateDialog({ endpoint, current, fallback, min, max, onClose }: {
  endpoint: string; current: ValueRate; fallback: string; min: number; max: number; onClose: () => void;
}) {
  const save = useCommand<{ rate: number | null; note?: string }>(endpoint, 'PUT');
  const [rate, setRate] = useState(current.source === 'owner' ? String(+(current.rate * 100).toFixed(2)) : '');
  const [note, setNote] = useState(current.source === 'owner' ? current.note ?? '' : '');
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate({ rate: rate.trim() === '' ? null : Number(rate) / 100, note: note || undefined }, { onSuccess: onClose }); };
  return (
    <Dialog open title="Expected yearly change" onClose={onClose}>
      <form className="space-y-4" onSubmit={submit}>
        <p className="text-sm text-ink-soft">Used for the value projection, the forecast and the estate outlook. Leave blank to use {fallback}.</p>
        <label className="block"><span className="label">Yearly change (%)</span>
          <input className="input" type="number" step="0.1" min={min * 100} max={max * 100} inputMode="decimal" value={rate}
            placeholder={(current.source === 'owner' ? 0 : current.rate * 100).toFixed(1)} onChange={(e) => setRate(e.target.value)} />
          <span className="mt-1 block text-xs text-muted">Negative for depreciation (e.g. −15 for a car), positive for appreciation (e.g. 3.5 for a home).</span></label>
        <label className="block"><span className="label">Why (optional)</span><input className="input" maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} /></label>
        <FormError error={save.error} />
        <div className="flex justify-end gap-2"><button type="button" className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={save.isPending}>Save</button></div>
      </form>
    </Dialog>
  );
}

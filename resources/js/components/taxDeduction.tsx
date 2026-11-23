import { useState } from 'react';
import { useCommand } from '../api/hooks';
import { Card, FormError, Money } from './ui';
import { money } from '../lib/format';

export interface DeductionChoice {
  election: 'auto' | 'standard' | 'itemized'; chosen: 'standard' | 'itemized'; recommended: 'standard' | 'itemized'; savings: string; cost_of_election: string;
  standard: { deduction: string; federal_tax: string; state_tax: string; total_tax: string };
  itemized: { deduction: string; schedule_a_total: string; federal_tax: string; state_tax: string; total_tax: string };
}

const LABEL = { auto: 'Automatic (recommended)', standard: 'Always take the standard deduction', itemized: 'Always itemize' } as const;

/** Standard vs itemized, computed both ways; the election is saved on the tax unit and the run is recalculated. */
export function DeductionChoiceCard({ choice, unitId, rerun, onChanged }: { choice: DeductionChoice; unitId: string; rerun: { kind: string; scenario: string }; onChanged: (r: { run_id: string; job: { id: string } }) => void }) {
  const save = useCommand<{ election: string }>(`tax/units/${unitId}/deduction-election`, 'PUT');
  const run = useCommand<{ kind: string; scenario: string }, { run_id: string; job: { id: string } }>(`tax/units/${unitId}/runs`);
  const [pending, setPending] = useState<string | null>(null);
  const better = choice.recommended;
  const savings = Number(choice.savings);
  const elect = (election: string) => {
    setPending(election);
    save.mutate({ election }, { onSuccess: () => run.mutate(rerun, { onSuccess: (r) => { setPending(null); onChanged(r); }, onError: () => setPending(null) }), onError: () => setPending(null) });
  };
  const row = (k: 'standard' | 'itemized') => (
    <tr className={choice.chosen === k ? 'bg-pine-tint/40' : undefined}>
      <th scope="row">{k === 'standard' ? 'Standard deduction' : 'Itemized (Schedule A)'}{choice.chosen === k && <span className="badge ml-2 bg-pine-tint text-pine">Used</span>}{better === k && savings >= 1 && <span className="badge ml-2 bg-gold-tint text-gold">Lower tax</span>}</th>
      <td className="text-right"><Money value={choice[k].deduction} /></td>
      <td className="text-right"><Money value={choice[k].federal_tax} /></td>
      <td className="text-right"><Money value={choice[k].state_tax} /></td>
      <td className="text-right font-semibold"><Money value={choice[k].total_tax} /></td>
    </tr>
  );
  return (
    <Card title="Standard or itemized deduction"
      subtitle={savings < 1 ? 'Both give the same tax.' : choice.election === 'auto'
        ? `The return uses the ${better === 'itemized' ? 'itemized' : 'standard'} deduction automatically; it saves ${money(savings)} over ${better === 'itemized' ? 'the standard deduction' : 'itemizing'}.`
        : choice.chosen === better ? `Your election (${choice.chosen}) is also the lower-tax option, by ${money(savings)}.`
          : `Recommendation: ${better === 'itemized' ? 'itemize' : 'take the standard deduction'}. Your election to ${choice.chosen === 'itemized' ? 'itemize' : 'take the standard deduction'} costs ${money(choice.cost_of_election)}.`}>
      <div className="table-wrap">
        <table className="data-table">
          <caption className="sr-only">Tax computed with each deduction method</caption>
          <thead><tr><th>Method</th><th className="text-right">Deduction</th><th className="text-right">Federal tax</th><th className="text-right">NJ tax</th><th className="text-right">Total tax</th></tr></thead>
          <tbody>{row('standard')}{row('itemized')}</tbody>
        </table>
      </div>
      {Number(choice.itemized.schedule_a_total) !== Number(choice.itemized.deduction) && <p className="mt-2 text-xs text-muted">Schedule A total {money(choice.itemized.schedule_a_total)} before the 2/37 limitation for the top bracket.</p>}
      <p className="mt-2 text-xs text-muted">Both columns are full calculations, including SALT cap phase-down, AMT and NJ. New Jersey's property-tax deduction is allowed either way.</p>
      <fieldset className="mt-4">
        <legend className="text-sm font-medium">Election</legend>
        <div className="mt-2 flex flex-wrap gap-4 text-sm">
          {(Object.keys(LABEL) as (keyof typeof LABEL)[]).map((k) => (
            <label key={k} className="flex items-center gap-2">
              <input type="radio" name={`election-${unitId}`} checked={choice.election === k} disabled={!!pending} onChange={() => elect(k)} /> {LABEL[k]}
            </label>
          ))}
          {pending && <span className="text-xs text-muted">Saving and recalculating…</span>}
        </div>
        <p className="mt-1 text-xs text-muted">Itemizing when it costs more can still make sense if a state or a later year depends on it; otherwise leave this on automatic.</p>
      </fieldset>
      <FormError error={save.error ?? run.error} />
    </Card>
  );
}

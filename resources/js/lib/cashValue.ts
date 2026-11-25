/**
 * Cash value projection for permanent (universal or whole) life insurance: a monthly roll-forward of the account value
 * from the latest statement — premiums less the premium charge, less monthly fees and cost of insurance, plus credited
 * interest — with surrender charges, return-of-premium windows and lapse protection. Planning estimate in floats, not
 * the carrier's illustration; the cost of insurance is scaled from the current statement by an assumed yearly increase.
 */

export interface PolicyTerms {
  account_value: number | null; as_of: string | null; issue_date: string | null; face: number | null;
  premium: number | null; premium_frequency: string | null; loan_balance: number; cost_basis: number | null;
  surrender_charge: number | null; surrender_charge_ends: string | null;
  credited_rate: number | null; guaranteed_rate: number | null; premium_load_pct: number | null;
  monthly_policy_fee: number | null; monthly_coi: number | null; coi_growth: number | null;
  rop_anniversaries: number[]; lapse_protection_to_age: number | null;
  insured_id: string | null; insured_birth_date: string | null;
}

export interface PolicyYear {
  year: number; policy_year: number | null; age: number | null; premiums: number; charges: number; interest: number;
  account_value: number; surrender_charge: number; surrender_value: number; rop_value: number | null; death_benefit: number;
  basis: number; in_force: boolean; protected: boolean;
}
export interface Projection {
  rows: PolicyYear[]; rate: number; lapse_year: number | null; protected_from: number | null;
  rop_windows: { anniversary: number; opens: string; value: number }[]; missing: string[]; assumptions: string[];
}
export interface ProjectionOptions { rate?: number; until?: number; stopPremiumsFrom?: number }

export const DEFAULT_COI_GROWTH = 0.1;
const PER_YEAR: Record<string, number> = { annual: 1, semiannual: 2, quarterly: 4, monthly: 12 };

const ym = (d: string) => ({ y: Number(d.slice(0, 4)), m: Number(d.slice(5, 7)) - 1, day: Number(d.slice(8, 10)) });
const iso = (y: number, m: number, day = 1) => `${y + Math.floor(m / 12)}-${String((((m % 12) + 12) % 12) + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
const monthsBetween = (a: { y: number; m: number }, b: { y: number; m: number }) => (b.y - a.y) * 12 + (b.m - a.m);

/** What's missing before a projection means anything. */
export function missingTerms(t: PolicyTerms): string[] {
  const out: string[] = [];
  if (t.account_value == null || !t.as_of) out.push('a current cash (account) value from a statement');
  if (!t.face) out.push('the death benefit (face amount)');
  if (t.credited_rate == null && t.guaranteed_rate == null) out.push('the credited interest rate');
  if (t.monthly_coi == null && t.monthly_policy_fee == null) out.push('the monthly charges (cost of insurance and fees) from a statement');
  return out;
}

export function projectPolicy(t: PolicyTerms, o: ProjectionOptions = {}): Projection {
  const missing = missingTerms(t);
  const assumptions: string[] = [];
  const rate = o.rate ?? t.credited_rate ?? t.guaranteed_rate ?? 0.03;
  if (o.rate == null && t.credited_rate == null) assumptions.push(`Credited rate ${t.guaranteed_rate != null ? 'is the guaranteed minimum' : 'assumed at 3%'}.`);
  const face = t.face ?? 0;
  const start = ym(t.as_of ?? new Date().toISOString().slice(0, 10));
  const issue = t.issue_date ? ym(t.issue_date) : null;
  const born = t.insured_birth_date ? Number(t.insured_birth_date.slice(0, 4)) : null;
  const until = o.until ?? (born != null ? born + 121 : start.y + 60);
  const perYear = PER_YEAR[t.premium_frequency ?? ''] ?? 0;
  const step = perYear ? 12 / perYear : 0;
  const premium = t.premium ?? 0;
  const load = t.premium_load_pct ?? 0;
  const fee = t.monthly_policy_fee ?? 0;
  const coiGrowth = t.coi_growth ?? DEFAULT_COI_GROWTH;
  if (t.coi_growth == null && t.monthly_coi) assumptions.push(`Cost of insurance per $1,000 at risk rises ${Math.round(DEFAULT_COI_GROWTH * 100)}% a year with age (typical mortality); enter the carrier's rate to refine.`);
  let av = t.account_value ?? 0;
  // Cost of insurance per $1,000 of net amount at risk, from the latest statement.
  const coiRate0 = t.monthly_coi ? t.monthly_coi / Math.max(1, (face - av) / 1000) : 0;
  const lapseAge = t.lapse_protection_to_age;
  // Investment in the contract: premiums paid. Estimated from the premium since issue when not recorded.
  let basis = t.cost_basis ?? (issue && perYear ? premium * perYear * Math.max(0, monthsBetween(issue, start) / 12) : 0);
  if (t.cost_basis == null && basis > 0) assumptions.push('Premiums paid to date (the tax basis) estimated from the current premium since issue.');
  const chargeEnds = t.surrender_charge_ends ? ym(t.surrender_charge_ends) : issue ? { y: issue.y + 10, m: issue.m, day: issue.day } : null;
  if (!t.surrender_charge_ends && t.surrender_charge) assumptions.push(chargeEnds ? `Surrender charge assumed to end ${chargeEnds.y} (10 years from issue).` : 'Surrender charge assumed to stay level.');
  const chargeAt = (at: { y: number; m: number }) => {
    const c = t.surrender_charge ?? 0;
    if (!c || !chargeEnds) return c;
    const left = monthsBetween(at, chargeEnds);
    return left <= 0 ? 0 : left >= 12 ? c : (c * left) / 12;
  };
  const windows = issue ? (t.rop_anniversaries ?? []).map((n) => ({ anniversary: n, opens: iso(issue.y + n, issue.m, issue.day), value: 0 })) : [];

  const rows: PolicyYear[] = [];
  let inForce = true, lapseYear: number | null = null, protectedFrom: number | null = null;
  let yr = { premiums: 0, charges: 0, interest: 0, prot: false };
  const monthlyRate = Math.pow(1 + rate, 1 / 12) - 1;
  // Ticks on the monthly deduction day after the statement date.
  for (let k = 1; ; k++) {
    const at = { y: start.y + Math.floor((start.m + k) / 12), m: (start.m + k) % 12 };
    if (at.y > until) break;
    const age = born != null ? at.y - born : null;
    if (inForce) {
      const sinceIssue = issue ? monthsBetween(issue, at) : k;
      const paying = step > 0 && sinceIssue % step === 0 && (o.stopPremiumsFrom == null || at.y < o.stopPremiumsFrom);
      if (paying) { av += premium * (1 - load); basis += premium; yr.premiums += premium; }
      const coi = coiRate0 * Math.pow(1 + coiGrowth, (k - 1) / 12) * Math.max(0, face - av) / 1000;
      av -= fee + coi;
      yr.charges += fee + coi;
      if (av > 0) { const i = av * monthlyRate; av += i; yr.interest += i; }
      for (const w of windows) if (issue && monthsBetween(issue, at) === w.anniversary * 12) w.value = Math.min(face, basis);
      if (av < 0) {
        // Lapse protection keeps the death benefit while premiums are paid as planned, through its age limit.
        if (lapseAge != null && age != null && age <= lapseAge && o.stopPremiumsFrom == null) { av = 0; yr.prot = true; protectedFrom ??= at.y; } else { inForce = false; lapseYear = at.y; av = 0; }
      }
    }
    if (at.m === 11) {
      const end = { y: at.y, m: 12 };
      const charge = inForce ? Math.min(av, chargeAt(end)) : 0;
      const rop = windows.find((w) => issue && issue.y + w.anniversary === at.y);
      rows.push({ year: at.y, policy_year: issue ? at.y - issue.y + (at.m >= issue.m ? 1 : 0) : null, age, premiums: yr.premiums, charges: yr.charges, interest: yr.interest,
        account_value: av, surrender_charge: charge, surrender_value: inForce ? Math.max(0, av - charge - t.loan_balance) : 0,
        rop_value: rop && inForce ? rop.value || Math.min(face, basis) : null, death_benefit: inForce ? Math.max(0, face - t.loan_balance) : 0, basis, in_force: inForce, protected: yr.prot });
      yr = { premiums: 0, charges: 0, interest: 0, prot: false };
      if (!inForce) break;
    }
  }
  if (t.loan_balance > 0) assumptions.push('The policy loan is held level; loan interest is not projected.');
  return { rows, rate, lapse_year: lapseYear, protected_from: protectedFrom, rop_windows: windows, missing, assumptions };
}

/**
 * The yearly cost-of-insurance increase that best reproduces an illustration: account values the carrier projected for
 * given calendar years at its illustrated rate. Bisection on the error in the last point, which the increase dominates.
 */
export function fitCoiGrowth(t: PolicyTerms, points: { year: number; account_value: number }[], rate: number): number | null {
  const pts = points.filter((p) => p.year > Number((t.as_of ?? '').slice(0, 4)) && p.account_value > 0).sort((a, b) => a.year - b.year);
  const last = pts[pts.length - 1];
  if (!last || !t.monthly_coi) return null;
  const at = (g: number) => projectPolicy({ ...t, coi_growth: g, lapse_protection_to_age: null }, { rate, until: last.year }).rows.find((r) => r.year === last.year)?.account_value ?? 0;
  let lo = 0, hi = 0.3;
  if (at(lo) < last.account_value || at(hi) > last.account_value) return null;
  for (let i = 0; i < 40; i++) { const mid = (lo + hi) / 2; if (at(mid) > last.account_value) lo = mid; else hi = mid; }
  return Math.round(((lo + hi) / 2) * 10000) / 10000;
}

/** Value and tax of surrendering at the end of `year` (inside a return-of-premium window when that year has one). */
export interface Surrender { year: number; age: number | null; value: number; rop: boolean; basis: number; gain: number; tax: number; after_tax: number; death_benefit: number; annual_premium: number }
export function surrenderIn(t: PolicyTerms, p: Projection, year: number, taxRate: number): Surrender | null {
  const r = p.rows.find((x) => x.year === year);
  if (!r || !r.in_force) return null;
  const rop = r.rop_value != null && r.rop_value > r.surrender_value;
  const value = rop ? r.rop_value! : r.surrender_value;
  // Gain over premiums paid is ordinary income (IRC 72(e)); a loss on surrender isn't deductible.
  const gain = Math.max(0, value + t.loan_balance - r.basis);
  const tax = gain * taxRate;
  return { year, age: r.age, value, rop, basis: r.basis, gain, tax, after_tax: value - tax, death_benefit: r.death_benefit, annual_premium: (t.premium ?? 0) * (PER_YEAR[t.premium_frequency ?? ''] ?? 0) };
}

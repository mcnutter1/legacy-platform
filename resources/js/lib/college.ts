/** College cost projection for one student (planning estimate; floats, not ledger values). */
export interface CollegeInputs {
  startYear: number; years: number; annualCost: number; inflation: number; aid: number;
  balance: number; monthly: number; returnRate: number; goal: number; currentYear: number;
}

export interface CollegeProjection {
  yearsToStart: number; rows: { year: number; cost: number; aid: number; net: number }[]; totalCost: number; totalNet: number;
  needAtStart: number; savingsAtStart: number; funded: number; gap: number; monthlyNeeded: number; extraMonthly: number;
}

const fv = (pv: number, monthly: number, r: number, months: number) => {
  const m = Math.pow(1 + r, 1 / 12) - 1;
  if (months <= 0) return pv;
  const g = Math.pow(1 + m, months);
  return pv * g + (m === 0 ? monthly * months : monthly * ((g - 1) / m));
};

export function projectCollege(i: CollegeInputs): CollegeProjection {
  const n = Math.max(0, i.startYear - i.currentYear);
  const rows = Array.from({ length: Math.max(1, i.years) }, (_, k) => {
    const f = Math.pow(1 + i.inflation, n + k);
    const cost = i.annualCost * f, aid = Math.min(cost, i.aid * f);
    return { year: i.startYear + k, cost, aid, net: cost - aid };
  });
  // What's needed on the first day of college to pay each year's net cost while the rest stays invested.
  const needAtStart = rows.reduce((t, r, k) => t + r.net / Math.pow(1 + i.returnRate, k), 0) * i.goal;
  const months = n * 12;
  const savingsAtStart = fv(i.balance, i.monthly, i.returnRate, months);
  const gap = Math.max(0, needAtStart - savingsAtStart);
  const m = Math.pow(1 + i.returnRate, 1 / 12) - 1;
  const extraMonthly = months > 0 ? (m === 0 ? gap / months : (gap * m) / (Math.pow(1 + m, months) - 1)) : gap;
  return {
    yearsToStart: n, rows, totalCost: rows.reduce((t, r) => t + r.cost, 0), totalNet: rows.reduce((t, r) => t + r.net, 0),
    needAtStart, savingsAtStart, funded: needAtStart ? Math.min(1, savingsAtStart / needAtStart) : 1, gap, extraMonthly, monthlyNeeded: i.monthly + extraMonthly,
  };
}

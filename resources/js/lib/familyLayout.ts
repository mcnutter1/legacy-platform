/** Generational layout for the family map. Parent-type edges point from the senior to the junior person. */
export interface MapPerson { id: string; name: string; birth_date: string | null }
export interface MapEdge { id: string; from: string; to: string; kind: string; current: boolean }

export const SAME_GEN = new Set(['spouse', 'domestic_partner', 'former_spouse', 'sibling', 'in_law']);
export const PARENT = new Set(['parent', 'stepparent', 'guardian']);
export const COUPLE = new Set(['spouse', 'domestic_partner']);

export interface Layout {
  rows: string[][]; loose: string[];
  units: { parents: string[]; children: string[] }[];
}

export function layoutFamily(people: MapPerson[], edges: MapEdge[]): Layout {
  const ids = new Set(people.map((p) => p.id));
  const es = edges.filter((e) => ids.has(e.from) && ids.has(e.to));
  const linked = new Set(es.flatMap((e) => [e.from, e.to]));
  const gen: Record<string, number> = Object.fromEntries([...linked].map((id) => [id, 0]));
  for (let pass = 0; pass < 30; pass++) {
    let changed = false;
    const lift = (id: string, v: number) => { if (gen[id]! < v) { gen[id] = v; changed = true; } };
    for (const e of es) {
      if (PARENT.has(e.kind)) lift(e.to, gen[e.from]! + 1);
      else if (e.kind === 'grandparent') lift(e.to, gen[e.from]! + 2);
      else if (SAME_GEN.has(e.kind)) { const m = Math.max(gen[e.from]!, gen[e.to]!); lift(e.from, m); lift(e.to, m); }
    }
    if (!changed) break;
  }
  const byId = Object.fromEntries(people.map((p) => [p.id, p]));
  const born = (id: string) => byId[id]?.birth_date ?? '9999';
  const maxGen = Math.max(0, ...Object.values(gen));
  const parentsOf = (id: string) => es.filter((e) => PARENT.has(e.kind) && e.to === id).map((e) => e.from);
  const partnerOf = (id: string) => es.filter((e) => COUPLE.has(e.kind) && e.current && (e.from === id || e.to === id)).map((e) => (e.from === id ? e.to : e.from));
  const rows: string[][] = [];
  const pos: Record<string, number> = {};
  for (let g = 0; g <= maxGen; g++) {
    const members = [...linked].filter((id) => gen[id] === g);
    const key = (id: string) => {
      const ps = parentsOf(id).filter((p) => pos[p] !== undefined);
      const anchor = ps.length ? ps.reduce((t, p) => t + pos[p]!, 0) / ps.length : partnerOf(id).map((p) => pos[p]).find((x) => x !== undefined) ?? 1e6;
      return [anchor, born(id)] as const;
    };
    members.sort((a, b) => { const [ka, ba] = key(a), [kb, bb] = key(b); return ka - kb || ba.localeCompare(bb); });
    // Keep partners side by side.
    const row: string[] = [];
    for (const id of members) {
      if (row.includes(id)) continue;
      row.push(id);
      for (const p of partnerOf(id)) if (gen[p] === g && !row.includes(p)) row.push(p);
    }
    row.forEach((id, i) => { pos[id] = i; });
    rows.push(row);
  }
  const units = new Map<string, { parents: string[]; children: string[] }>();
  for (const id of linked) {
    const ps = parentsOf(id).sort();
    if (!ps.length) continue;
    const k = ps.join('|');
    if (!units.has(k)) units.set(k, { parents: ps, children: [] });
    units.get(k)!.children.push(id);
  }
  return { rows: rows.filter((r) => r.length), loose: people.filter((p) => !linked.has(p.id)).sort((a, b) => born(a.id).localeCompare(born(b.id))).map((p) => p.id), units: [...units.values()] };
}

import { describe, expect, it } from 'vitest';
import { layoutFamily } from '../lib/familyLayout';

const p = (id: string, born: string) => ({ id, name: id, birth_date: born });

describe('family map layout', () => {
  it('puts parents above children and keeps spouses together', () => {
    const people = [p('kid1', '2014-01-01'), p('mom', '1982-01-01'), p('kid2', '2016-01-01'), p('dad', '1980-01-01'), p('grandma', '1950-01-01'), p('friend', '1990-01-01')];
    const L = layoutFamily(people, [
      { id: '1', from: 'dad', to: 'mom', kind: 'spouse', current: true },
      { id: '2', from: 'dad', to: 'kid1', kind: 'parent', current: true },
      { id: '3', from: 'mom', to: 'kid1', kind: 'parent', current: true },
      { id: '4', from: 'dad', to: 'kid2', kind: 'parent', current: true },
      { id: '5', from: 'mom', to: 'kid2', kind: 'parent', current: true },
      { id: '6', from: 'grandma', to: 'dad', kind: 'parent', current: true },
    ]);
    expect(L.rows).toEqual([['grandma'], ['dad', 'mom'], ['kid1', 'kid2']]);
    expect(L.loose).toEqual(['friend']);
    expect(L.units.find((u) => u.children.includes('kid1'))).toEqual({ parents: ['dad', 'mom'], children: ['kid1', 'kid2'] });
  });

  it('places a grandchild two generations down', () => {
    const L = layoutFamily([p('g', '1950-01-01'), p('c', '2015-01-01')], [{ id: '1', from: 'g', to: 'c', kind: 'grandparent', current: true }]);
    expect(L.rows).toEqual([['g'], ['c']]);
  });
});

import { QueryClient, QueryObserver } from '@tanstack/react-query';
import { describe, expect, it, vi } from 'vitest';
import { refreshAfterDelete } from '../api/hooks';

describe('refreshAfterDelete', () => {
  it('refetches workspace data but not the deleted record still on screen', async () => {
    const qc = new QueryClient();
    const detail = vi.fn(async () => ({ id: 'JOB1' }));
    const list = vi.fn(async () => [{ id: 'JOB2' }]);
    const watch = (queryKey: unknown[], queryFn: () => Promise<unknown>) => new QueryObserver(qc, { queryKey, queryFn }).subscribe(() => {});
    const stop = [watch(['WS', 'employment', 'JOB1'], detail), watch(['WS', 'r', 'employments', 'list'], list)];
    await vi.waitFor(() => expect(detail).toHaveBeenCalledTimes(1));
    await vi.waitFor(() => expect(list).toHaveBeenCalledTimes(1));

    await refreshAfterDelete(qc, 'WS', 'JOB1');

    expect(list).toHaveBeenCalledTimes(2);
    expect(detail).toHaveBeenCalledTimes(1);
    expect(qc.getQueryState(['WS', 'employment', 'JOB1'])?.isInvalidated).toBe(true);
    stop.forEach((s) => s());
  });
});

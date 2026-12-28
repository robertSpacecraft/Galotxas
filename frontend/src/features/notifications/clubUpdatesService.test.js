import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from '../../api/api';
import { clubUpdatesService } from './clubUpdatesService';

vi.mock('../../api/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

describe('clubUpdatesService', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('pide las novedades vigentes sin parámetros', async () => {
    const { signal } = new AbortController();
    api.get.mockResolvedValueOnce({ data: { message: null, data: [{ type: 'news.published' }] } });
    await expect(clubUpdatesService.getLatest({ signal })).resolves.toEqual([{ type: 'news.published' }]);
    expect(api.get).toHaveBeenCalledExactlyOnceWith('/updates', { signal });
  });

  it('confirma con la fecha intacta', async () => {
    const until = '2026-10-02T09:00:00.000000Z';
    api.post.mockResolvedValueOnce({ data: { data: { has_new_club_updates: false } } });
    await expect(clubUpdatesService.confirmSeen(until)).resolves.toBe(false);
    expect(api.post).toHaveBeenCalledExactlyOnceWith('/updates/seen', { until });
  });

  it('un 419 no se repite ni origina otra petición', async () => {
    api.post.mockRejectedValueOnce(Object.assign(new Error('fallo'), { response: { status: 419 } }));
    await expect(clubUpdatesService.confirmSeen('x')).rejects.toThrow('fallo');
    expect(api.post).toHaveBeenCalledOnce();
    expect(api.get).not.toHaveBeenCalled();
  });
});

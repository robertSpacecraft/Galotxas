import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from '../../api/api';
import { refreshSpaCsrfToken } from '../../api/client';
import { clubUpdatesService } from './clubUpdatesService';

vi.mock('../../api/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../api/client', () => ({ refreshSpaCsrfToken: vi.fn() }));

describe('clubUpdatesService', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    refreshSpaCsrfToken.mockResolvedValue('token');
  });

  it('pide las novedades vigentes sin parámetros', async () => {
    const { signal } = new AbortController();
    api.get.mockResolvedValueOnce({ data: { message: null, data: [{ type: 'news.published' }] } });
    await expect(clubUpdatesService.getLatest({ signal })).resolves.toEqual([{ type: 'news.published' }]);
    expect(api.get).toHaveBeenCalledExactlyOnceWith('/updates', { signal });
  });

  it('confirma con la fecha intacta y sin el reintento automático del cliente', async () => {
    const until = '2026-10-02T09:00:00.000000Z';
    api.post.mockResolvedValueOnce({ data: { data: { has_new_club_updates: false } } });
    await expect(clubUpdatesService.confirmSeen(until)).resolves.toBe(false);
    expect(api.post).toHaveBeenCalledExactlyOnceWith('/updates/seen', { until }, { skipCsrfRetry: true });
    expect(refreshSpaCsrfToken).not.toHaveBeenCalled();
  });

  it.each([[419, 1], [500, 0], [undefined, 0]])('un fallo %s no se repite; solo un 419 renueva el token', async (status, refreshes) => {
    api.post.mockRejectedValueOnce(Object.assign(new Error('fallo'), { response: status && { status } }));
    refreshSpaCsrfToken.mockRejectedValue(new Error('red'));
    await expect(clubUpdatesService.confirmSeen('x')).rejects.toThrow('fallo');
    expect(api.post).toHaveBeenCalledOnce();
    expect(refreshSpaCsrfToken).toHaveBeenCalledTimes(refreshes);
  });
});

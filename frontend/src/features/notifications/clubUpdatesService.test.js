import { expect, it, vi } from 'vitest';
import api from '../../api/api';
import { clubUpdatesService } from './clubUpdatesService';

vi.mock('../../api/api', () => ({ default: { get: vi.fn() } }));

it('pide las novedades vigentes sin parámetros', async () => {
  const { signal } = new AbortController();
  api.get.mockResolvedValueOnce({ data: { message: null, data: [{ type: 'news.published' }] } });
  await expect(clubUpdatesService.getLatest({ signal })).resolves.toEqual([{ type: 'news.published' }]);
  expect(api.get).toHaveBeenCalledExactlyOnceWith('/updates', { signal });
});

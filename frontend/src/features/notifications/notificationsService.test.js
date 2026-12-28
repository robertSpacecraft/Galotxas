import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from '../../api/api';
import { notificationsService } from './notificationsService';

vi.mock('../../api/api', () => ({
  default: { get: vi.fn(), patch: vi.fn(), post: vi.fn() },
}));

describe('notificationsService', () => {
  beforeEach(() => vi.clearAllMocks());

  it('consume los cuatro endpoints personales y conserva `until` sin modificar', async () => {
    const { signal } = new AbortController();
    api.get.mockResolvedValueOnce({ data: { data: [{ id: 'a' }], meta: { last_page: 2 } } });
    await expect(notificationsService.getPage(2, { signal })).resolves.toEqual({ items: [{ id: 'a' }], meta: { last_page: 2 } });
    expect(api.get).toHaveBeenLastCalledWith('/me/notifications', { params: { page: 2 }, signal });

    api.get.mockResolvedValueOnce({ data: { data: { unread_count: 4, has_new_club_updates: true } } });
    await expect(notificationsService.getIndicators()).resolves.toEqual({ unreadCount: 4, hasNewClubUpdates: true });
    expect(api.get).toHaveBeenLastCalledWith('/me/notifications/unread-count');

    api.patch.mockResolvedValueOnce({ data: { data: { id: 'a', read_at: 'x' } } });
    await expect(notificationsService.markAsRead('a')).resolves.toEqual({ id: 'a', read_at: 'x' });
    expect(api.patch).toHaveBeenCalledWith('/me/notifications/a/read');

    api.post.mockResolvedValueOnce({ data: { data: { unread_count: 0 } } });
    await expect(notificationsService.markAllAsRead('2026-12-27T10:00:00.123456Z')).resolves.toBe(0);
    expect(api.post).toHaveBeenCalledWith('/me/notifications/read-all', { until: '2026-12-27T10:00:00.123456Z' });
  });
});

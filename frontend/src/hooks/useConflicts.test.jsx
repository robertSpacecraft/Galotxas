import { act, renderHook, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from '../api/api';
import { useConflicts } from './useConflicts';

vi.mock('../api/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

describe('administrative conflict preconditions', () => {
  beforeEach(() => {
    vi.resetAllMocks();
    api.get.mockResolvedValue({ data: { data: [] } });
  });

  it('transports the exact token from the displayed detail snapshot', async () => {
    const token = `gmrs1.${'a'.repeat(64)}`;
    const { result } = renderHook(() => useConflicts());
    await waitFor(() => expect(result.current.loadingList).toBe(false));
    api.get.mockResolvedValueOnce({ data: { data: { match: { id: 7, write_precondition: token }, reports: [] } } });
    await act(() => result.current.fetchConflictDetail(7));
    api.post.mockResolvedValue({ data: {} });
    await act(() => result.current.resolveConflict(7, { home_score: 10, away_score: 0 }));
    expect(api.post).toHaveBeenCalledWith('/admin/matches/7/resolve-conflict', {
      home_score: 10, away_score: 0, write_precondition: token,
    });
    expect(result.current.selectedConflictData).toBeNull();
  });

  it('keeps a stale form for review and never refreshes and resends its intent', async () => {
    const token = `gmrs1.${'b'.repeat(64)}`;
    const { result } = renderHook(() => useConflicts());
    await waitFor(() => expect(result.current.loadingList).toBe(false));
    api.get.mockResolvedValueOnce({ data: { data: { match: { write_precondition: token }, reports: [] } } });
    await act(() => result.current.fetchConflictDetail(8));
    api.post.mockRejectedValue({ response: { status: 409, data: { message: 'El partido ha cambiado. Recarga el formulario.' } } });
    const reads = api.get.mock.calls.length;
    await act(() => result.current.resolveConflict(8, { home_score: 10, away_score: 1 }));
    expect(result.current.error).toContain('Recarga');
    expect(result.current.selectedConflictData.details.match.write_precondition).toBe(token);
    expect(api.post).toHaveBeenCalledTimes(1);
    expect(api.get).toHaveBeenCalledTimes(reads);
  });

  it('sends only the displayed match token after selecting a different conflict', async () => {
    const oldToken = `gmrs1.${'a'.repeat(64)}`;
    const currentToken = `gmrs1.${'c'.repeat(64)}`;
    const { result } = renderHook(() => useConflicts());
    await waitFor(() => expect(result.current.loadingList).toBe(false));
    api.get.mockResolvedValueOnce({ data: { data: { match: { id: 7, write_precondition: oldToken }, reports: [] } } });
    await act(() => result.current.fetchConflictDetail(7));
    api.get.mockResolvedValueOnce({ data: { data: { match: { id: 8, write_precondition: currentToken }, reports: [] } } });
    await act(() => result.current.fetchConflictDetail(8));
    api.post.mockResolvedValue({ data: {} });
    await act(() => result.current.resolveConflict(8, { home_score: 10, away_score: 0 }));
    expect(api.post).toHaveBeenCalledWith('/admin/matches/8/resolve-conflict', {
      home_score: 10, away_score: 0, write_precondition: currentToken,
    });
    expect(api.post).toHaveBeenCalledTimes(1);
  });
});

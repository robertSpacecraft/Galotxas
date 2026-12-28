import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  AUTH_SESSION_CHECK_EVENT,
  AUTH_SESSION_CLEARED_EVENT,
  INACTIVE_USER_AUTH_MESSAGE,
  SESSION_MISMATCH_MESSAGE,
  getCsrfToken,
  isSessionExpected,
  resetSessionState,
  setCsrfToken,
  setSessionExpected,
} from './authSession';
import api, { requestSpaCsrfToken } from './client';

const response = (config, data = { data: null }) => ({
  config,
  data,
  headers: {},
  status: 200,
  statusText: 'OK',
});

const rejected = (config, status, message = null) => Promise.reject({
  config,
  response: { status, data: message ? { message } : null },
});

const csrfBody = (token) => ({ data: { csrf_token: token } });

describe('SPA session API client', () => {
  const originalAdapter = api.defaults.adapter;
  let listener;

  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    resetSessionState();
    listener = vi.fn();
    window.addEventListener(AUTH_SESSION_CLEARED_EVENT, listener);
  });

  afterEach(() => {
    window.removeEventListener(AUTH_SESSION_CLEARED_EVENT, listener);
    api.defaults.adapter = originalAdapter;
  });

  describe('request shape', () => {
    it('always sends credentials and never an Authorization header', async () => {
      localStorage.setItem('token', 'legacy-token');
      setSessionExpected(true);
      const adapter = vi.fn((config) => Promise.resolve(response(config)));
      api.defaults.adapter = adapter;

      await api.get('/anything');

      const config = adapter.mock.calls[0][0];
      expect(config.withCredentials).toBe(true);
      expect(config.headers.get('Authorization')).toBeFalsy();
    });

    it('does not opt into session mode while no session is expected', async () => {
      setCsrfToken('csrf-1');
      const adapter = vi.fn((config) => Promise.resolve(response(config)));
      api.defaults.adapter = adapter;

      await api.post('/contact-requests', {});

      const headers = adapter.mock.calls[0][0].headers;
      expect(headers.get('X-Galotxas-Auth-Mode')).toBeFalsy();
      expect(headers.get('X-CSRF-TOKEN')).toBeFalsy();
    });

    it('adds the mode header when the session is expected or the request forces it', async () => {
      const adapter = vi.fn((config) => Promise.resolve(response(config)));
      api.defaults.adapter = adapter;

      await api.get('/me', { sessionMode: true });
      setSessionExpected(true);
      await api.get('/seasons');

      expect(adapter.mock.calls[0][0].headers.get('X-Galotxas-Auth-Mode')).toBe('session');
      expect(adapter.mock.calls[1][0].headers.get('X-Galotxas-Auth-Mode')).toBe('session');
    });

    it.each(['post', 'put', 'patch', 'delete'])('sends the CSRF header on %s only in session mode', async (method) => {
      setSessionExpected(true);
      setCsrfToken('csrf-1');
      const adapter = vi.fn((config) => Promise.resolve(response(config)));
      api.defaults.adapter = adapter;

      await api[method]('/mutate', ...(method === 'delete' ? [] : [{ a: 1 }]));

      expect(adapter.mock.calls[0][0].headers.get('X-CSRF-TOKEN')).toBe('csrf-1');
    });

    it.each(['get', 'head', 'options'])('does not send the CSRF header on %s nor in the query string', async (method) => {
      setSessionExpected(true);
      setCsrfToken('csrf-1');
      const adapter = vi.fn((config) => Promise.resolve(response(config)));
      api.defaults.adapter = adapter;

      await api[method]('/read');

      const config = adapter.mock.calls[0][0];
      expect(config.headers.get('X-CSRF-TOKEN')).toBeFalsy();
      expect(config.url).not.toContain('csrf-1');
      expect(config.params).toBeUndefined();
    });
  });

  describe('CSRF request', () => {
    it('hands the token over without storing it, forcing session mode', async () => {
      setCsrfToken('live');
      const adapter = vi.fn((config) => Promise.resolve(response(config, csrfBody('fresh'))));
      api.defaults.adapter = adapter;

      await expect(requestSpaCsrfToken()).resolves.toBe('fresh');

      const config = adapter.mock.calls[0][0];
      expect(config.url).toBe('/auth/csrf');
      expect(config.headers.get('X-Galotxas-Auth-Mode')).toBe('session');
      expect(getCsrfToken()).toBe('live');
      expect(localStorage).toHaveLength(0);
      expect(sessionStorage).toHaveLength(0);
    });

    it('fails closed without a usable token and releases the shared promise', async () => {
      api.defaults.adapter = vi.fn((config) => Promise.resolve(response(config, { data: {} })));

      await expect(requestSpaCsrfToken()).rejects.toThrow();
      expect(getCsrfToken()).toBeNull();

      api.defaults.adapter = vi.fn((config) => Promise.resolve(response(config, csrfBody('again'))));
      await expect(requestSpaCsrfToken()).resolves.toBe('again');
    });

    it('shares one request between simultaneous refreshes', async () => {
      const adapter = vi.fn((config) => Promise.resolve(response(config, csrfBody('shared'))));
      api.defaults.adapter = adapter;

      await Promise.all([requestSpaCsrfToken(), requestSpaCsrfToken(), requestSpaCsrfToken()]);

      expect(adapter).toHaveBeenCalledOnce();
    });
  });

  it('sends the token of a sign-in request instead of the live one, and its rejection ends nothing', async () => {
    setSessionExpected(true);
    setCsrfToken('live');
    const adapter = vi.fn((config) => rejected(config, 401, 'Credenciales incorrectas.'));
    api.defaults.adapter = adapter;

    await expect(api.post('/auth/session/login', {}, { sessionMode: true, csrfToken: 'own' })).rejects.toBeTruthy();

    expect(adapter.mock.calls[0][0].headers.get('X-CSRF-TOKEN')).toBe('own');
    expect(listener).not.toHaveBeenCalled();
    expect(getCsrfToken()).toBe('live');
    expect(isSessionExpected()).toBe(true);
  });

  describe('HTTP 419', () => {
    const checks = vi.fn();

    beforeEach(() => {
      checks.mockClear();
      window.addEventListener(AUTH_SESSION_CHECK_EVENT, checks);
    });

    afterEach(() => window.removeEventListener(AUTH_SESSION_CHECK_EVENT, checks));

    it.each(['post', 'put', 'patch', 'delete'])('never repeats a rejected %s: it asks for a session check', async (method) => {
      setSessionExpected(true);
      setCsrfToken('stale');
      const adapter = vi.fn((config) => rejected(config, 419, 'CSRF token mismatch.'));
      api.defaults.adapter = adapter;

      await expect(api[method]('/mutate')).rejects.toMatchObject({
        response: { status: 419, data: { message: SESSION_MISMATCH_MESSAGE } },
      });

      expect(adapter).toHaveBeenCalledOnce();
      expect(checks).toHaveBeenCalledOnce();
      expect(listener).not.toHaveBeenCalled();
      expect(isSessionExpected()).toBe(true);
    });

    it('does not treat a 419 outside session mode as a session problem', async () => {
      const adapter = vi.fn((config) => rejected(config, 419, 'Otro motivo.'));
      api.defaults.adapter = adapter;

      await expect(api.post('/contact-requests', {})).rejects.toMatchObject({ response: { data: { message: 'Otro motivo.' } } });

      expect(adapter).toHaveBeenCalledOnce();
      expect(checks).not.toHaveBeenCalled();
      expect(listener).not.toHaveBeenCalled();
    });
  });

  describe('responses of an earlier session', () => {
    const startNext = (csrf) => {
      resetSessionState();
      setCsrfToken(csrf);
      setSessionExpected(true);
    };

    it.each([
      [401, null], [403, INACTIVE_USER_AUTH_MESSAGE], [419, null],
    ])('a late %s changes nothing in the current one', async (status, message) => {
      const checks = vi.fn();
      window.addEventListener(AUTH_SESSION_CHECK_EVENT, checks);
      startNext('csrf-a');
      let answer;
      const adapter = vi.fn((config) => new Promise((resolve, reject) => {
        answer = () => rejected(config, status, message).catch(reject);
      }));
      api.defaults.adapter = adapter;
      const pending = expect(api.post('/mutate', {})).rejects.toMatchObject({ response: { status } });
      startNext('csrf-b');
      answer();
      await pending;

      expect(listener).not.toHaveBeenCalled();
      expect(checks).not.toHaveBeenCalled();
      expect(adapter).toHaveBeenCalledOnce();
      expect(getCsrfToken()).toBe('csrf-b');
      expect(isSessionExpected()).toBe(true);
      window.removeEventListener(AUTH_SESSION_CHECK_EVENT, checks);
    });

    it('binds the request to its session and token at the moment of the call', async () => {
      startNext('csrf-a');
      const adapter = vi.fn((config) => Promise.resolve(response(config)));
      api.defaults.adapter = adapter;
      const pending = api.post('/mutate', {});
      startNext('csrf-b');
      await pending;

      expect(adapter.mock.calls[0][0].headers.get('X-CSRF-TOKEN')).toBe('csrf-a');
    });

    it('never sends a request cancelled right after asking for it', async () => {
      const send = vi.spyOn(XMLHttpRequest.prototype, 'send').mockImplementation(() => {});
      const controller = new AbortController();
      const pending = api.post('/lookup', {}, { signal: controller.signal });
      controller.abort();

      await expect(pending).rejects.toMatchObject({ name: 'CanceledError' });
      expect(send).not.toHaveBeenCalled();
      send.mockRestore();
    });

    it('does not share a CSRF request between sessions, and the earlier one fails', async () => {
      const answers = [];
      const adapter = vi.fn((config) => new Promise((resolve) => {
        answers.push((token) => resolve(response(config, csrfBody(token))));
      }));
      api.defaults.adapter = adapter;
      const first = expect(requestSpaCsrfToken()).rejects.toThrow(SESSION_MISMATCH_MESSAGE);
      startNext('csrf-b');
      const second = requestSpaCsrfToken();
      expect(adapter).toHaveBeenCalledTimes(2);
      answers[1]('fresh-b');
      await expect(second).resolves.toBe('fresh-b');
      answers[0]('late-a');
      await first;

      expect(getCsrfToken()).toBe('csrf-b');
    });
  });

  describe('401 / 403 invalidation', () => {
    it('invalidates an expected session after HTTP 401', async () => {
      setSessionExpected(true);
      setCsrfToken('csrf-1');
      api.defaults.adapter = vi.fn((config) => rejected(config, 401));

      await expect(api.get('/protected')).rejects.toMatchObject({ response: { status: 401 } });

      expect(listener).toHaveBeenCalledOnce();
      expect(listener.mock.calls[0][0].detail).toEqual({ reason: 'http-401' });
      expect(isSessionExpected()).toBe(false);
      expect(getCsrfToken()).toBeNull();
    });

    it('does not announce an invalidation for anonymous 401 responses', async () => {
      api.defaults.adapter = vi.fn((config) => rejected(config, 401));

      await expect(api.get('/me', { sessionMode: true })).rejects.toMatchObject({ response: { status: 401 } });

      expect(listener).not.toHaveBeenCalled();
    });

    it('invalidates after the inactive-user 403', async () => {
      setSessionExpected(true);
      api.defaults.adapter = vi.fn((config) => rejected(config, 403, INACTIVE_USER_AUTH_MESSAGE));

      await expect(api.get('/me')).rejects.toMatchObject({ response: { status: 403 } });

      expect(listener).toHaveBeenCalledOnce();
      expect(isSessionExpected()).toBe(false);
    });

    it('preserves the session and the CSRF token after an ordinary 403', async () => {
      setSessionExpected(true);
      setCsrfToken('csrf-1');
      api.defaults.adapter = vi.fn((config) => rejected(config, 403, 'No tienes permiso para realizar esta acción.'));

      await expect(api.get('/forbidden')).rejects.toMatchObject({ response: { status: 403 } });

      expect(listener).not.toHaveBeenCalled();
      expect(isSessionExpected()).toBe(true);
      expect(getCsrfToken()).toBe('csrf-1');

      const next = vi.fn((config) => Promise.resolve(response(config)));
      api.defaults.adapter = next;
      await api.post('/still-authenticated', {});

      expect(next.mock.calls[0][0].headers.get('X-Galotxas-Auth-Mode')).toBe('session');
      expect(next.mock.calls[0][0].headers.get('X-CSRF-TOKEN')).toBe('csrf-1');
    });
  });
});

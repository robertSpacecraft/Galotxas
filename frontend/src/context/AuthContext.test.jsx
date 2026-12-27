import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect, useState } from 'react';
import axios from 'axios';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import api, { refreshSpaCsrfToken, requestSpaCsrfToken } from '../api/client';
import {
  AUTH_EVENT_SESSION_CHANGED,
  AUTH_EVENT_SESSION_ENDED,
  AUTH_SESSION_CLEARED_EVENT,
  getCsrfToken,
  isSessionExpected,
  resetSessionState,
  setCsrfToken,
} from '../api/authSession';
import { meService } from '../api/me';
import { useAuth } from '../hooks/useAuth';
import { AuthProvider } from './AuthContext';

// La comprobación de /me que acompaña a cada token CSRF repite la última respuesta, para que
// `getMe` describa solo las demás. El ciclo completo se prueba en sessionIsolation.test.jsx.
const { getMe, server } = vi.hoisted(() => ({
  getMe: vi.fn(),
  server: { lastMe: null, verifying: false },
}));

vi.mock('../api/client', () => ({
  default: {
    get: (...args) => {
      if (server.verifying) {
        server.verifying = false;

        return server.lastMe;
      }
      server.lastMe = getMe(...args);

      return server.lastMe;
    },
    post: vi.fn(),
  },
  refreshSpaCsrfToken: vi.fn(),
  requestSpaCsrfToken: vi.fn(),
}));

const primeCsrf = () => {
  server.verifying = false;
  requestSpaCsrfToken.mockReset();
  requestSpaCsrfToken.mockImplementation(async () => {
    server.verifying = true;

    return 'primed-csrf';
  });
};

const channels = [];

class FakeBroadcastChannel {
  constructor(name) {
    this.name = name;
    this.onmessage = null;
    this.closed = false;
    this.sent = [];
    channels.push(this);
  }

  postMessage(data) {
    this.sent.push(data);
    channels
      .filter((channel) => channel !== this && !channel.closed && channel.onmessage)
      .forEach((channel) => channel.onmessage({ data }));
  }

  close() {
    this.closed = true;
  }
}

const remoteTab = (type) => {
  const remote = new FakeBroadcastChannel('galotxas-auth');
  remote.postMessage({ type, source: 'remote-tab' });
  remote.close();
};

vi.mock('../api/me', () => ({
  meService: {
    updatePlayerProfile: vi.fn(),
  },
}));

let latestAuth;

const AuthProbe = () => {
  const [refreshOutcome, setRefreshOutcome] = useState('sin intento');
  const authContext = useAuth();
  const {
    user,
    isAuthenticated,
    login,
    register,
    createPlayerProfile,
    refreshUser,
    logout,
    updatePlayerProfile,
    updateProfilePhoto,
  } = authContext;

  useEffect(() => {
    latestAuth = authContext;
  });

  return (
    <>
      <p data-testid="auth-state">{isAuthenticated ? 'autenticada' : 'anónima'}</p>
      <p data-testid="auth-status">{authContext.authStatus}</p>
      <p data-testid="auth-name">{user?.name || 'sin perfil'}</p>
      <p data-testid="refresh-outcome">{refreshOutcome}</p>
      <p data-testid="exposed-keys">{Object.keys(authContext).sort().join(',')}</p>
      <p data-testid="restore-failed">{authContext.sessionRestoreFailed ? 'fallo' : 'ok'}</p>
      <button type="button" onClick={() => login('player@example.test', 'secret')}>Entrar</button>
      <button
        type="button"
        onClick={() => register({ name: 'Nueva', email: 'new@example.test', password: 'secret' })}
      >
        Registrar
      </button>
      <button type="button" onClick={() => authContext.resetPassword({ token: 't' })}>Restablecer</button>
      <button type="button" onClick={() => authContext.retrySessionRestore()}>Reintentar</button>
      <button
        type="button"
        onClick={() => refreshUser()
          .then(() => setRefreshOutcome('actualizada'))
          .catch((error) => setRefreshOutcome(`error-${error.response?.status || 'desconocido'}`))}
      >
        Refrescar
      </button>
      <button type="button" onClick={logout}>Cerrar sesión</button>
      <button type="button" onClick={() => updateProfilePhoto({ url: 'private-stable-url' })}>
        Actualizar foto
      </button>
      <button type="button" onClick={() => updatePlayerProfile({ nickname: 'Alias nuevo' })}>
        Actualizar perfil
      </button>
      <button
        type="button"
        onClick={() => createPlayerProfile({
          birth_date: '1990-01-01',
          birth_date_confirmed: true,
          profile_declaration_accepted: true,
          profile_notice_id: 'NOTICE-ACCOUNT-PROFILE',
          profile_notice_version: '1.0.0',
        })}
      >
        Crear perfil
      </button>
      <p data-testid="profile-photo">{user?.profile_photo?.url || 'sin foto'}</p>
      <p data-testid="player-nickname">{user?.player?.nickname || 'sin jugador'}</p>
      <p data-testid="profile-declaration-state">
        {user?.profile_declaration_required ? 'requerida' : 'reconocida'}
      </p>
    </>
  );
};

const renderAuthProvider = () => render(
  <AuthProvider>
    <AuthProbe />
  </AuthProvider>
);

const meResponse = (name = 'Player') => ({
  data: {
    data: {
      user: { id: 1, name, role: 'user', email: 'private@example.test' },
      player: { id: 7, nickname: 'Alias privado' },
    },
  },
});

const sessionPayload = (name, csrf = 'session-csrf') => ({
  data: {
    data: {
      user: { id: 2, name, email: 'login@example.test' },
      player: null,
      csrf_token: csrf,
    },
  },
});

const unauthenticated = () => ({ response: { status: 401, data: { message: 'Unauthenticated.' } } });

describe('AuthProvider cookie-session bootstrap', () => {
  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    channels.length = 0;
    vi.stubGlobal('BroadcastChannel', FakeBroadcastChannel);
    resetSessionState();
    getMe.mockReset();
    api.post.mockReset();
    primeCsrf();
    refreshSpaCsrfToken.mockReset();
    refreshSpaCsrfToken.mockResolvedValue('primed-csrf');
    meService.updatePlayerProfile.mockReset();
    vi.spyOn(axios, 'post').mockResolvedValue({});
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('starts anonymously when /me returns 401, without bootstrapping CSRF', async () => {
    getMe.mockRejectedValue(unauthenticated());

    renderAuthProvider();

    expect(await screen.findByTestId('auth-state')).toHaveTextContent('anónima');
    expect(getMe).toHaveBeenCalledWith('/me', { sessionMode: true });
    expect(requestSpaCsrfToken).not.toHaveBeenCalled();
    expect(isSessionExpected()).toBe(false);
  });

  it('restores the user from the cookie through /me and primes CSRF before leaving the loading state', async () => {
    getMe.mockResolvedValue(meResponse('Perfil restaurado'));

    renderAuthProvider();

    expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
    expect(screen.getByTestId('auth-name')).toHaveTextContent('Perfil restaurado');
    expect(requestSpaCsrfToken).toHaveBeenCalledOnce();
    await waitFor(() => expect(getCsrfToken()).toBe('primed-csrf'));
    expect(isSessionExpected()).toBe(true);
    expect(localStorage).toHaveLength(0);
    expect(sessionStorage).toHaveLength(0);
  });

  it('exposes no token and derives authentication from the user', async () => {
    getMe.mockResolvedValue(meResponse());

    renderAuthProvider();

    const keys = (await screen.findByTestId('exposed-keys')).textContent.split(',');
    expect(keys).not.toContain('token');
    expect(keys).toContain('user');
  });

  it('cleans legacy storage before the bootstrap and never sends or reuses the legacy token', async () => {
    localStorage.setItem('token', 'legacy-token');
    localStorage.setItem('user', JSON.stringify({ email: 'legacy@example.test' }));
    getMe.mockImplementation(() => {
      expect(localStorage).toHaveLength(0);

      return Promise.reject(unauthenticated());
    });

    renderAuthProvider();

    expect(await screen.findByTestId('auth-state')).toHaveTextContent('anónima');
    expect(axios.post).not.toHaveBeenCalled();
    expect(JSON.stringify(getMe.mock.calls)).not.toContain('legacy-token');
    expect(localStorage).toHaveLength(0);
  });

  it('stays anonymous after the inactive-user 403', async () => {
    getMe.mockRejectedValue({
      response: { status: 403, data: { message: 'El usuario está inactivo.' } },
    });

    renderAuthProvider();

    expect(await screen.findByTestId('auth-state')).toHaveTextContent('anónima');
    expect(requestSpaCsrfToken).not.toHaveBeenCalled();
    expect(isSessionExpected()).toBe(false);
  });

  it('reports a recoverable failure instead of pretending the server said anonymous on 5xx or network errors', async () => {
    const browserUser = userEvent.setup();
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
    getMe
      .mockRejectedValueOnce({ response: { status: 500, data: { email: 'private@example.test' } } })
      .mockResolvedValueOnce(meResponse('Recuperada'));

    renderAuthProvider();

    expect(await screen.findByTestId('restore-failed')).toHaveTextContent('fallo');
    expect(screen.getByTestId('auth-state')).toHaveTextContent('anónima');
    expect(consoleError).toHaveBeenCalledWith('No se ha podido restaurar la sesión autenticada.');
    expect(JSON.stringify(consoleError.mock.calls)).not.toContain('private@example.test');

    await browserUser.click(screen.getByRole('button', { name: 'Reintentar' }));

    expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
    expect(screen.getByTestId('restore-failed')).toHaveTextContent('ok');
  });

  it('logs in through CSRF bootstrap and the session endpoint, storing no credential', async () => {
    const browserUser = userEvent.setup();
    getMe.mockRejectedValue(unauthenticated());
    api.post.mockResolvedValue(sessionPayload('Login correcto', 'login-csrf'));

    renderAuthProvider();
    await browserUser.click(await screen.findByRole('button', { name: 'Entrar' }));

    expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
    expect(screen.getByTestId('auth-name')).toHaveTextContent('Login correcto');
    expect(refreshSpaCsrfToken).toHaveBeenCalledOnce();
    expect(api.post).toHaveBeenCalledWith(
      '/auth/session/login',
      { email: 'player@example.test', password: 'secret' },
      { sessionMode: true },
    );
    expect(getCsrfToken()).toBe('login-csrf');
    expect(isSessionExpected()).toBe(true);
    expect(localStorage).toHaveLength(0);
    expect(sessionStorage).toHaveLength(0);
    expect(JSON.stringify(channels.flatMap((channel) => channel.sent))).not.toContain('login-csrf');
  });

  it('registers through the session endpoint and keeps the new CSRF token in memory', async () => {
    const browserUser = userEvent.setup();
    getMe.mockRejectedValue(unauthenticated());
    api.post.mockResolvedValue(sessionPayload('Registrada', 'register-csrf'));

    renderAuthProvider();
    await browserUser.click(await screen.findByRole('button', { name: 'Registrar' }));

    expect(await screen.findByTestId('auth-name')).toHaveTextContent('Registrada');
    expect(api.post).toHaveBeenCalledWith(
      '/auth/session/register',
      { name: 'Nueva', email: 'new@example.test', password: 'secret' },
      { sessionMode: true },
    );
    expect(getCsrfToken()).toBe('register-csrf');
    expect(localStorage).toHaveLength(0);
    expect(sessionStorage).toHaveLength(0);
  });

  it('creates the player profile with the registered session', async () => {
    const browserUser = userEvent.setup();
    getMe.mockRejectedValue(unauthenticated());
    api.post
      .mockResolvedValueOnce(sessionPayload('Registrada'))
      .mockResolvedValueOnce({ data: { data: { id: 9, nickname: 'Alias creado' } } });

    renderAuthProvider();
    await browserUser.click(await screen.findByRole('button', { name: 'Registrar' }));
    await screen.findByTestId('auth-name');
    await browserUser.click(screen.getByRole('button', { name: 'Crear perfil' }));

    expect(await screen.findByTestId('player-nickname')).toHaveTextContent('Alias creado');
    expect(api.post.mock.calls[1][0]).toBe('/me/player-profile');
  });

  it('does not store a session when login is rejected', async () => {
    const browserUser = userEvent.setup();
    const failure = { response: { status: 401, data: { message: 'Credenciales incorrectas.' } } };
    getMe.mockRejectedValue(unauthenticated());
    api.post.mockRejectedValue(failure);
    const AttemptProbe = () => {
      const { login } = useAuth();

      return <button type="button" onClick={() => login('a@b.test', 'x').catch(() => {})}>Intentar</button>;
    };

    render(<AuthProvider><AttemptProbe /></AuthProvider>);
    await browserUser.click(await screen.findByRole('button', { name: 'Intentar' }));

    await waitFor(() => expect(api.post).toHaveBeenCalled());
    expect(isSessionExpected()).toBe(false);
    expect(getCsrfToken()).toBeNull();
  });

  it('logs out through the session endpoint, clears memory and notifies other tabs', async () => {
    const browserUser = userEvent.setup();
    getMe.mockResolvedValue(meResponse());
    api.post.mockResolvedValue({ data: { data: { csrf_token: 'after-logout' } } });

    renderAuthProvider();
    expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
    setCsrfToken('live-csrf');
    await browserUser.click(screen.getByRole('button', { name: 'Cerrar sesión' }));

    await waitFor(() => expect(screen.getByTestId('auth-state')).toHaveTextContent('anónima'));
    expect(api.post).toHaveBeenCalledWith('/auth/session/logout', null, { sessionMode: true });
    expect(getCsrfToken()).toBeNull();
    expect(isSessionExpected()).toBe(false);
    expect(channels.flatMap((channel) => channel.sent)).toEqual([
      expect.objectContaining({ type: AUTH_EVENT_SESSION_ENDED }),
    ]);
  });

  it('becomes anonymous when logout finds the session already expired', async () => {
    const browserUser = userEvent.setup();
    getMe.mockResolvedValue(meResponse());
    api.post.mockRejectedValue({ response: { status: 401 } });

    renderAuthProvider();
    await screen.findByTestId('auth-state');
    await browserUser.click(screen.getByRole('button', { name: 'Cerrar sesión' }));

    await waitFor(() => expect(screen.getByTestId('auth-state')).toHaveTextContent('anónima'));
  });

  it('does not claim a server logout after a connectivity failure', async () => {
    const browserUser = userEvent.setup();
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
    getMe.mockResolvedValue(meResponse());
    api.post.mockRejectedValue(new Error('Network Error'));

    renderAuthProvider();
    await screen.findByTestId('auth-state');
    await browserUser.click(screen.getByRole('button', { name: 'Cerrar sesión' }));

    await waitFor(() => expect(consoleError).toHaveBeenCalledWith('No se ha podido cerrar la sesión en el servidor.'));
    expect(screen.getByTestId('auth-state')).toHaveTextContent('autenticada');
    expect(isSessionExpected()).toBe(true);
    expect(channels.flatMap((channel) => channel.sent)).toHaveLength(0);
  });

  it('becomes anonymous when the API client announces an invalid session', async () => {
    getMe.mockResolvedValue(meResponse());

    renderAuthProvider();
    expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
    act(() => {
      window.dispatchEvent(new CustomEvent(AUTH_SESSION_CLEARED_EVENT, { detail: { reason: 'http-401' } }));
    });

    expect(screen.getByTestId('auth-state')).toHaveTextContent('anónima');
  });

  it('becomes anonymous and drops the session after a password reset', async () => {
    const browserUser = userEvent.setup();
    getMe.mockResolvedValue(meResponse());
    api.post.mockResolvedValue({ data: { message: 'ok' } });

    renderAuthProvider();
    await screen.findByTestId('auth-state');
    await browserUser.click(screen.getByRole('button', { name: 'Restablecer' }));

    await waitFor(() => expect(screen.getByTestId('auth-state')).toHaveTextContent('anónima'));
    expect(api.post).toHaveBeenCalledWith('/auth/reset-password', { token: 't' });
    expect(getCsrfToken()).toBeNull();
  });

  describe('cross-tab synchronization', () => {
    it('becomes anonymous when another tab ends the session, without rebroadcasting', async () => {
      getMe.mockResolvedValue(meResponse());

      renderAuthProvider();
      expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
      getMe.mockRejectedValue(unauthenticated());
      await act(async () => remoteTab(AUTH_EVENT_SESSION_ENDED));

      expect(screen.getByTestId('auth-status')).toHaveTextContent('anonymous');
      expect(isSessionExpected()).toBe(false);
      expect(channels.flatMap((channel) => channel.sent).filter((m) => m.source !== 'remote-tab')).toHaveLength(0);
    });

    it('re-bootstraps /me when another tab changes the session, reflecting the new account', async () => {
      getMe
        .mockRejectedValueOnce(unauthenticated())
        .mockResolvedValueOnce(meResponse('Otra cuenta'));

      renderAuthProvider();
      expect(await screen.findByTestId('auth-state')).toHaveTextContent('anónima');
      act(() => remoteTab(AUTH_EVENT_SESSION_CHANGED));

      expect(await screen.findByTestId('auth-name')).toHaveTextContent('Otra cuenta');
      expect(getMe).toHaveBeenCalledTimes(2);
      expect(channels.flatMap((channel) => channel.sent).filter((m) => m.source !== 'remote-tab')).toHaveLength(0);
    });

    describe('when the tab was showing another account', () => {
      const deferred = () => {
        let settle;
        const promise = new Promise((resolve, reject) => { settle = { resolve, reject }; });

        return { promise, ...settle };
      };
      const otherAccount = () => sessionPayload('Cuenta nueva');
      const renderFirstAccount = async () => {
        getMe.mockResolvedValueOnce(meResponse('Cuenta anterior'));
        renderAuthProvider();
        await waitFor(() => expect(screen.getByTestId('auth-status')).toHaveTextContent('authenticated'));
        expect(screen.getByTestId('auth-name')).toHaveTextContent('Cuenta anterior');
      };

      it('hides it at once, reports the check and then shows the new account', async () => {
        await renderFirstAccount();
        const me = deferred();
        getMe.mockReturnValueOnce(me.promise);
        act(() => remoteTab(AUTH_EVENT_SESSION_CHANGED));

        expect(screen.getByTestId('auth-name')).toHaveTextContent('sin perfil');
        expect(screen.getByTestId('auth-status')).toHaveTextContent('restoring');
        await act(async () => me.resolve(otherAccount()));
        expect(screen.getByTestId('auth-name')).toHaveTextContent('Cuenta nueva');
        expect(screen.getByTestId('player-nickname')).toHaveTextContent('sin jugador');
        expect(screen.getByTestId('auth-status')).toHaveTextContent('authenticated');
      });

      it('does not bring it back when the check fails, and offers a retry', async () => {
        const browserUser = userEvent.setup();
        vi.spyOn(console, 'error').mockImplementation(() => {});
        await renderFirstAccount();
        getMe.mockRejectedValueOnce(new Error('Network Error')).mockResolvedValueOnce(otherAccount());
        await act(async () => remoteTab(AUTH_EVENT_SESSION_CHANGED));

        expect(screen.getByTestId('auth-name')).toHaveTextContent('sin perfil');
        expect(screen.getByTestId('auth-status')).toHaveTextContent('failed');
        await browserUser.click(screen.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(screen.getByTestId('auth-name')).toHaveTextContent('Cuenta nueva'));
      });

      it.each([
        ['another account', AUTH_EVENT_SESSION_CHANGED, 'Cuenta nueva', 'sin jugador'],
        ['a closed session', AUTH_EVENT_SESSION_ENDED, 'sin perfil', 'sin jugador'],
      ])('ignores its late responses after %s', async (_, event, name, nickname) => {
        const browserUser = userEvent.setup();
        await renderFirstAccount();
        const [refresh, profile, creation] = [deferred(), deferred(), deferred()];
        getMe.mockReturnValueOnce(refresh.promise);
        if (event === AUTH_EVENT_SESSION_ENDED) getMe.mockRejectedValue(unauthenticated());
        else getMe.mockResolvedValue(otherAccount());
        meService.updatePlayerProfile.mockReturnValueOnce(profile.promise);
        api.post.mockReturnValueOnce(creation.promise);
        await browserUser.click(screen.getByRole('button', { name: 'Refrescar' }));
        await browserUser.click(screen.getByRole('button', { name: 'Actualizar perfil' }));
        await browserUser.click(screen.getByRole('button', { name: 'Crear perfil' }));

        await act(async () => remoteTab(event));
        const requests = getMe.mock.calls.length;
        await act(async () => {
          profile.resolve({ id: 7, nickname: 'Alias anterior' });
          creation.resolve({ data: { data: { id: 7, nickname: 'Alias anterior' } } });
          refresh.resolve(meResponse('Cuenta anterior'));
        });

        expect(screen.getByTestId('auth-name')).toHaveTextContent(name);
        expect(screen.getByTestId('player-nickname')).toHaveTextContent(nickname);
        expect(getMe).toHaveBeenCalledTimes(requests);
      });

      it('ignores a photo change that belonged to it', async () => {
        await renderFirstAccount();
        const changePhotoOfFirstAccount = latestAuth.updateProfilePhoto;
        getMe.mockResolvedValue(otherAccount());
        await act(async () => remoteTab(AUTH_EVENT_SESSION_CHANGED));
        act(() => changePhotoOfFirstAccount({ url: 'foto-anterior' }));

        expect(screen.getByTestId('auth-name')).toHaveTextContent('Cuenta nueva');
        expect(screen.getByTestId('profile-photo')).toHaveTextContent('sin foto');
      });

      it('keeps only the latest check when the session changes twice', async () => {
        await renderFirstAccount();
        const [first, second] = [deferred(), deferred()];
        getMe.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
        act(() => remoteTab(AUTH_EVENT_SESSION_CHANGED));
        act(() => remoteTab(AUTH_EVENT_SESSION_CHANGED));
        await act(async () => second.resolve(otherAccount()));
        await act(async () => first.resolve(meResponse('Cuenta anterior')));

        expect(screen.getByTestId('auth-name')).toHaveTextContent('Cuenta nueva');
        expect(screen.getByTestId('auth-status')).toHaveTextContent('authenticated');
      });

      it.each([
        ['the first check is pending', () => new Promise(() => {}), 'restoring'],
        ['the first check failed', () => Promise.reject(new Error('Network Error')), 'failed'],
      ])('does not claim an anonymous session when %s', async (_, firstCheck, status) => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        const me = deferred();
        getMe.mockImplementationOnce(firstCheck).mockReturnValueOnce(me.promise);
        renderAuthProvider();
        await waitFor(() => expect(screen.getByTestId('auth-status')).toHaveTextContent(status));

        act(() => remoteTab(AUTH_EVENT_SESSION_CHANGED));
        expect(screen.getByTestId('auth-status')).toHaveTextContent('restoring');
        await act(async () => me.resolve(otherAccount()));
        expect(screen.getByTestId('auth-status')).toHaveTextContent('authenticated');
      });

      it('leaves an anonymous tab as it is while it checks', async () => {
        const me = deferred();
        getMe.mockRejectedValueOnce(unauthenticated()).mockReturnValueOnce(me.promise);
        renderAuthProvider();
        await waitFor(() => expect(screen.getByTestId('auth-status')).toHaveTextContent('anonymous'));

        act(() => remoteTab(AUTH_EVENT_SESSION_CHANGED));
        expect(screen.getByTestId('auth-status')).toHaveTextContent('anonymous');
        await act(async () => me.resolve(otherAccount()));
        expect(screen.getByTestId('auth-status')).toHaveTextContent('authenticated');
      });

      it('is not restored by a check that was pending when the session ended', async () => {
        const me = deferred();
        getMe.mockReturnValueOnce(me.promise).mockRejectedValue(unauthenticated());
        renderAuthProvider();
        await act(async () => remoteTab(AUTH_EVENT_SESSION_ENDED));
        await act(async () => me.resolve(meResponse('Cuenta anterior')));

        expect(screen.getByTestId('auth-name')).toHaveTextContent('sin perfil');
        expect(screen.getByTestId('auth-status')).toHaveTextContent('anonymous');
        expect(isSessionExpected()).toBe(false);
      });
    });

    it('closes its channel on unmount', async () => {
      getMe.mockRejectedValue(unauthenticated());

      const { unmount } = renderAuthProvider();
      await screen.findByTestId('auth-state');
      const open = channels.filter((channel) => !channel.closed);
      expect(open.length).toBeGreaterThan(0);
      unmount();

      expect(channels.every((channel) => channel.closed)).toBe(true);
    });
  });

  it('refreshes the in-memory profile without adding browser storage', async () => {
    const browserUser = userEvent.setup();
    getMe
      .mockResolvedValueOnce(meResponse('Perfil inicial'))
      .mockResolvedValueOnce(meResponse('Perfil actualizado'));

    renderAuthProvider();
    expect(await screen.findByTestId('auth-name')).toHaveTextContent('Perfil inicial');
    await browserUser.click(screen.getByRole('button', { name: 'Refrescar' }));

    expect(await screen.findByTestId('auth-name')).toHaveTextContent('Perfil actualizado');
    expect(localStorage).toHaveLength(0);
  });

  it('updates only the in-memory profile photo projection', async () => {
    const browserUser = userEvent.setup();
    getMe.mockResolvedValue(meResponse('Perfil con foto'));

    renderAuthProvider();
    expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
    await browserUser.click(screen.getByRole('button', { name: 'Actualizar foto' }));

    expect(screen.getByTestId('profile-photo')).toHaveTextContent('private-stable-url');
    expect(localStorage).toHaveLength(0);
  });

  it('updates the player projection and refreshes the full private account context', async () => {
    const browserUser = userEvent.setup();
    getMe
      .mockResolvedValueOnce(meResponse('Perfil inicial'))
      .mockResolvedValueOnce(meResponse('Perfil refrescado'));
    meService.updatePlayerProfile.mockResolvedValue({ id: 7, nickname: 'Alias nuevo' });

    renderAuthProvider();
    expect(await screen.findByTestId('auth-name')).toHaveTextContent('Perfil inicial');
    await browserUser.click(screen.getByRole('button', { name: 'Actualizar perfil' }));

    await waitFor(() => expect(screen.getByTestId('auth-name')).toHaveTextContent('Perfil refrescado'));
    expect(meService.updatePlayerProfile).toHaveBeenCalledWith({ nickname: 'Alias nuevo' });
  });

  it('marks the general declaration as recognized after successful player creation', async () => {
    const browserUser = userEvent.setup();
    const creationPayload = {
      birth_date: '1990-01-01',
      birth_date_confirmed: true,
      profile_declaration_accepted: true,
      profile_notice_id: 'NOTICE-ACCOUNT-PROFILE',
      profile_notice_version: '1.0.0',
    };
    getMe.mockResolvedValue({
      data: {
        data: {
          user: {
            id: 1,
            name: 'Perfil heredado',
            role: 'user',
            profile_declaration_required: true,
          },
          player: null,
        },
      },
    });
    api.post.mockResolvedValue({
      data: {
        data: { id: 7, nickname: 'Alias creado' },
      },
    });

    renderAuthProvider();
    expect(await screen.findByTestId('profile-declaration-state')).toHaveTextContent('requerida');
    expect(screen.getByTestId('player-nickname')).toHaveTextContent('sin jugador');
    await browserUser.click(screen.getByRole('button', { name: 'Crear perfil' }));

    expect(await screen.findByTestId('player-nickname')).toHaveTextContent('Alias creado');
    expect(screen.getByTestId('profile-declaration-state')).toHaveTextContent('reconocida');
    expect(api.post).toHaveBeenCalledWith('/me/player-profile', creationPayload);
    expect(getMe).toHaveBeenCalledOnce();
  });

  it('preserves the account and propagates an ordinary 403 during refresh', async () => {
    const browserUser = userEvent.setup();
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
    getMe
      .mockResolvedValueOnce(meResponse('Perfil autorizado'))
      .mockRejectedValueOnce({
        response: {
          status: 403,
          data: { message: 'No tienes permiso.', email: 'private@example.test' },
        },
      });

    renderAuthProvider();
    expect(await screen.findByTestId('auth-state')).toHaveTextContent('autenticada');
    await browserUser.click(screen.getByRole('button', { name: 'Refrescar' }));

    await waitFor(() => expect(getMe).toHaveBeenCalledTimes(2));
    expect(screen.getByTestId('auth-state')).toHaveTextContent('autenticada');
    expect(screen.getByTestId('auth-name')).toHaveTextContent('Perfil autorizado');
    expect(await screen.findByTestId('refresh-outcome')).toHaveTextContent('error-403');
    expect(isSessionExpected()).toBe(true);
    expect(consoleError).toHaveBeenCalledWith('No se han podido actualizar los datos de la cuenta.');
    expect(JSON.stringify(consoleError.mock.calls)).not.toContain('private@example.test');
  });
});

describe('AuthProvider restoration state', () => {
  const StatusProbe = () => {
    const { authStatus, retrySessionRestore } = useAuth();

    return (
      <>
        <p data-testid="public-content">contenido público</p>
        <p data-testid="status">{authStatus}</p>
        <button type="button" onClick={() => retrySessionRestore()}>Reintentar</button>
      </>
    );
  };

  beforeEach(() => {
    localStorage.clear();
    resetSessionState();
    getMe.mockReset();
    primeCsrf();
    refreshSpaCsrfToken.mockReset();
    refreshSpaCsrfToken.mockResolvedValue('csrf');
    vi.stubGlobal('BroadcastChannel', undefined);
    vi.spyOn(axios, 'post').mockResolvedValue({});
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  const renderStatus = () => render(<AuthProvider><StatusProbe /></AuthProvider>);

  it('renders public content while /me is pending and settles to the confirmed result', async () => {
    let rejectMe;
    getMe.mockReturnValue(new Promise((_, reject) => { rejectMe = reject; }));

    renderStatus();

    expect(screen.getByTestId('public-content')).toBeInTheDocument();
    expect(screen.getByTestId('status')).toHaveTextContent('restoring');

    await act(async () => rejectMe({ response: { status: 401 } }));

    expect(screen.getByTestId('status')).toHaveTextContent('anonymous');
  });

  it('reports failed (not anonymous) on a 5xx and recovers to authenticated on retry', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const browserUser = userEvent.setup();
    getMe
      .mockRejectedValueOnce({ response: { status: 503 } })
      .mockResolvedValueOnce(meResponse('Recuperada'));

    renderStatus();

    await waitFor(() => expect(screen.getByTestId('status')).toHaveTextContent('failed'));
    await browserUser.click(screen.getByRole('button', { name: 'Reintentar' }));

    await waitFor(() => expect(screen.getByTestId('status')).toHaveTextContent('authenticated'));
  });

  it('recovers from a network failure to confirmed anonymous on retry', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const browserUser = userEvent.setup();
    getMe
      .mockRejectedValueOnce(new Error('Network Error'))
      .mockRejectedValueOnce({ response: { status: 401 } });

    renderStatus();

    await waitFor(() => expect(screen.getByTestId('status')).toHaveTextContent('failed'));
    await browserUser.click(screen.getByRole('button', { name: 'Reintentar' }));

    await waitFor(() => expect(screen.getByTestId('status')).toHaveTextContent('anonymous'));
  });
});

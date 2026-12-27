import { act, render, screen } from '@testing-library/react';
import { useEffect } from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  AUTH_EVENT_SESSION_CHANGED,
  AUTH_EVENT_SESSION_ENDED,
  INACTIVE_USER_AUTH_MESSAGE,
  SESSION_MISMATCH_MESSAGE,
  clearAuthSession,
  getCsrfToken,
  requestSessionCheck,
  resetSessionState,
  setCsrfToken,
} from '../api/authSession';
import api, { refreshSpaCsrfToken, requestSpaCsrfToken } from '../api/client';
import { clubUpdatesService } from '../features/notifications/clubUpdatesService';
import { useAuth } from '../hooks/useAuth';
import { TournamentDetail } from '../pages/Torneos/TournamentDetail';
import { SeoProvider } from '../seo/SeoProvider';
import { AuthProvider } from './AuthContext';

/**
 * Cliente HTTP y AuthProvider reales contra un servidor simulado con lo que garantiza el
 * backend: la identidad la dan las cookies, el token CSRF es de una sola sesión, y entrar o
 * salir lo renueva.
 */
const channels = [];

class FakeBroadcastChannel {
  constructor() {
    this.sent = [];
    channels.push(this);
  }

  postMessage(data) {
    this.sent.push(data.type);
  }

  close() {}
}

const fromOtherTab = (type) => act(async () => {
  channels.filter((channel) => channel.onmessage)
    .forEach((channel) => channel.onmessage({ data: { type, source: 'otra' } }));
});
const sentToOtherTabs = () => channels.flatMap((channel) => channel.sent);

let server;
let held;
let auth;

const answer = (config, status, data, message = null) => {
  const response = { config, status, data: { message, data }, headers: {} };

  return status < 400 ? response : Promise.reject({ config, response });
};

const registration = { id: 5, status: 'pending' };

const handle = async (config) => {
  const { url, method } = config;
  const call = { url, method, account: server.account, csrf: config.headers.get('X-CSRF-TOKEN') };
  server.calls.push(call);

  // La respuesta es la del momento de la petición; solo se retrasa su llegada.
  const reply = () => {
    if (method !== 'get' && call.csrf !== server.csrf) return () => answer(config, 419, null, 'CSRF token mismatch.');
    if (url === '/auth/csrf') {
      const { csrf } = server;

      return () => answer(config, 200, { csrf_token: csrf });
    }
    if (url === '/auth/session/login') {
      server.enter(JSON.parse(config.data).email);
      const { account, csrf } = server;

      return () => answer(config, 200, { user: { id: account, name: account }, player: { id: 1 }, csrf_token: csrf });
    }
    if (url === '/championships/3') return () => answer(config, 200, { id: 3, name: 'Liga', categories: [], registration_is_open: true });
    if (url === '/championships/3/ranking') return () => answer(config, 200, []);
    if (server.account === null) return () => answer(config, 401, null, 'Unauthenticated.');
    if (url === '/me') {
      const { account } = server;

      return () => answer(config, 200, { user: { id: account, name: account }, player: { id: 1 } });
    }
    if (url === '/auth/session/logout') server.enter(null);
    if (method !== 'get') call.accepted = true;

    return () => answer(config, 200, null);
  };
  const respond = reply();

  if (held[url]) {
    const wait = held[url];
    delete held[url];
    const forced = await wait.promise;
    if (forced) return answer(config, forced.status, null, forced.message);
  }

  return respond();
};

/** Retiene la siguiente respuesta de esa ruta. Al soltarla puede sustituirse por un error. */
const hold = (url) => {
  let resolve;
  const promise = new Promise((settle) => { resolve = settle; });
  held[url] = { promise };

  return { release: (forced) => act(async () => resolve(forced)) };
};

const Probe = () => {
  const value = useAuth();
  useEffect(() => {
    auth = value;
  });

  return <p data-testid="cuenta">{`${value.user?.name ?? 'nadie'} ${value.authStatus}`}</p>;
};

const start = async (path = '/') => {
  render(
    <MemoryRouter initialEntries={[path]}>
      <SeoProvider>
        <AuthProvider>
          <Probe />
          <Routes>
            <Route path="/campeonatos/:championshipId" element={<TournamentDetail />} />
            <Route path="*" element={null} />
          </Routes>
        </AuthProvider>
      </SeoProvider>
    </MemoryRouter>,
  );
  await act(async () => {});
};

const shown = () => screen.getByTestId('cuenta').textContent;
const calls = (url) => server.calls.filter((call) => call.url === url);
const enterAs = (account) => act(async () => { await auth.login(account, 'x'); });
const attempt = (request) => {
  const result = {};
  request().then((value) => { result.value = value; }, (error) => { result.error = error; });

  return result;
};

describe('aislamiento de las peticiones por sesión', () => {
  beforeEach(() => {
    channels.length = 0;
    held = {};
    server = {
      account: 'A',
      sessions: 0,
      csrf: 'csrf-0',
      calls: [],
      enter(account) {
        this.sessions += 1;
        this.account = account;
        this.csrf = `csrf-${this.sessions}`;
      },
    };
    vi.stubGlobal('BroadcastChannel', FakeBroadcastChannel);
    vi.spyOn(console, 'error').mockImplementation(() => {});
    resetSessionState();
    api.defaults.adapter = handle;
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it.each([
    [401, null], [403, INACTIVE_USER_AUTH_MESSAGE], [419, null],
  ])('un %s tardío de A no toca la sesión de B ni la posterior de A', async (status, message) => {
    await start();
    for (const next of ['B', 'A']) {
      const late = hold('/lenta');
      const result = attempt(() => api.post('/lenta', {}));
      await enterAs(next);
      const token = getCsrfToken();
      const sent = sentToOtherTabs().length;
      const total = server.calls.length;
      await late.release({ status, message });

      expect(result.error.response.status).toBe(status);
      expect(shown()).toBe(`${next} authenticated`);
      expect(getCsrfToken()).toBe(token);
      expect(sentToOtherTabs()).toHaveLength(sent);
      expect(server.calls).toHaveLength(total);
    }
  });

  it('cookies de otra cuenta sin aviso: la escritura no se repite y la pestaña pasa a mostrarla', async () => {
    await start();
    server.enter('B');
    const result = attempt(() => api.post('/escritura', {}));
    await act(async () => {});

    expect(result.error.response.data.message).toBe(SESSION_MISMATCH_MESSAGE);
    expect(calls('/escritura')).toHaveLength(1);
    expect(shown()).toBe('B authenticated');
    // Lo que se haga ahora es de la cuenta que se ve.
    await act(async () => { await api.post('/escritura', {}); });
    expect(calls('/escritura')[1]).toMatchObject({ account: 'B', accepted: true });
  });

  it('la misma cuenta con otra sesión: conserva la vista y basta con repetir la acción', async () => {
    await start();
    server.enter('A');
    const results = [attempt(() => api.post('/uno', {})), attempt(() => api.post('/dos', {}))];
    await act(async () => {});

    expect(results.every(({ error }) => error.response.status === 419)).toBe(true);
    expect(shown()).toBe('A authenticated');
    // Una sola renovación para los dos rechazos, además de la inicial.
    expect(calls('/auth/csrf')).toHaveLength(2);
    await act(async () => { await api.post('/uno', {}); });
    expect(calls('/uno').at(-1).accepted).toBe(true);
  });

  it('una sesión realmente caducada termina tras el 419 y pide a las demás pestañas que comprueben la suya', async () => {
    await start();
    server.enter(null);
    attempt(() => api.post('/escritura', {}));
    await act(async () => {});

    expect(shown()).toBe('nadie anonymous');
    expect(calls('/escritura')).toHaveLength(1);
    expect(sentToOtherTabs()).toEqual([AUTH_EVENT_SESSION_CHANGED]);
  });

  it.each([['/auth/csrf'], ['/me']])('no adopta el token si la cuenta cambia mientras espera %s', async (url) => {
    await start();
    server.enter('A');
    const late = hold(url);
    attempt(() => api.post('/escritura', {}));
    await act(async () => {});
    server.enter('B');
    await late.release();
    attempt(() => api.post('/escritura', {}));
    await act(async () => {});

    expect(server.calls.filter(({ accepted }) => accepted)).toEqual([]);
    expect(shown()).toBe('B authenticated');
  });

  it('una renovación de A que termina tras entrar B no cambia el token de B', async () => {
    await start();
    server.enter('A');
    const late = hold('/auth/csrf');
    attempt(() => api.post('/escritura', {}));
    await act(async () => {});
    server.enter('B');
    await fromOtherTab(AUTH_EVENT_SESSION_CHANGED);
    await late.release();

    expect(getCsrfToken()).toBe(server.csrf);
    expect(shown()).toBe('B authenticated');
  });

  // La sesión puede cambiar cuando la renovación ya se ha dado por buena, justo antes de usarla.
  it('un token ya recibido no sustituye al de la sesión que empieza en ese instante', async () => {
    await start();
    requestSpaCsrfToken().then(() => {
      resetSessionState();
      setCsrfToken('csrf-B');
    });

    await act(async () => {
      await expect(refreshSpaCsrfToken()).rejects.toThrow('La sesión ha cambiado');
    });

    expect(getCsrfToken()).toBe('csrf-B');
  });

  it('una renovación ya recibida no pregunta por la cuenta si la sesión termina en ese instante', async () => {
    await start();
    const before = calls('/me').length;
    requestSpaCsrfToken().then(() => clearAuthSession('prueba'));

    await act(async () => requestSessionCheck());

    expect(shown()).toBe('nadie anonymous');
    expect(calls('/me')).toHaveLength(before);
    expect(getCsrfToken()).toBeNull();
  });

  it('al restaurar, un token de otra cuenta que acaba de entrar no se usa para la que se muestra', async () => {
    const late = hold('/me');
    await start();
    server.enter('B');
    await late.release();

    expect(shown()).toBe('B authenticated');
    expect(getCsrfToken()).toBe(server.csrf);
  });

  it('si la renovación falla no cierra nada, y la siguiente escritura la vuelve a intentar', async () => {
    await start();
    server.enter('A');
    const failing = hold('/auth/csrf');
    attempt(() => api.post('/escritura', {}));
    await failing.release({ status: 500 });
    expect(shown()).toBe('A authenticated');

    attempt(() => api.post('/escritura', {}));
    await act(async () => {});
    await act(async () => { await api.post('/escritura', {}); });
    expect(calls('/escritura').at(-1).accepted).toBe(true);
  });

  it('un 403 ordinario conserva la sesión y un 401 vigente la cierra', async () => {
    await start();
    const forbidden = hold('/recurso');
    attempt(() => api.get('/recurso'));
    await forbidden.release({ status: 403, message: 'No tienes permiso.' });
    expect(shown()).toBe('A authenticated');

    server.enter(null);
    attempt(() => api.get('/recurso'));
    await act(async () => {});
    expect(shown()).toBe('nadie anonymous');
  });

  describe('cierre de sesión', () => {
    const leave = async () => {
      let result;
      await act(async () => { result = await auth.logout(); });

      return result;
    };

    it('con las cookies de B no cierra B, y la pestaña pasa a mostrarla', async () => {
      await start();
      server.enter('B');

      await expect(leave()).resolves.toBe(true);
      expect(calls('/auth/session/logout')).toHaveLength(1);
      expect(server.account).toBe('B');
      expect(shown()).toBe('B authenticated');
    });

    it('con otra sesión de la misma cuenta avisa del fallo y el segundo intento la cierra', async () => {
      await start();
      server.enter('A');

      await expect(leave()).resolves.toBe(false);
      expect(shown()).toBe('A authenticated');
      await expect(leave()).resolves.toBe(true);
      expect(shown()).toBe('nadie anonymous');
      expect(server.account).toBeNull();
    });

    it('de una sesión caducada queda anónima', async () => {
      await start();
      server.enter(null);

      await expect(leave()).resolves.toBe(true);
      expect(shown()).toBe('nadie anonymous');
    });

    it('cuya respuesta llega cuando ya ha entrado B no retira a B', async () => {
      await start();
      const late = hold('/auth/session/logout');
      const result = attempt(() => auth.logout());
      await act(async () => {});
      await enterAs('B');
      const sent = sentToOtherTabs();
      await late.release();

      expect(result.value).toBe(true);
      expect(shown()).toBe('B authenticated');
      expect(sentToOtherTabs()).toEqual(sent);
    });

    it('avisado tarde por otra pestaña no retira una sesión posterior', async () => {
      await start();
      await enterAs('B');
      await fromOtherTab(AUTH_EVENT_SESSION_ENDED);

      expect(shown()).toBe('B authenticated');
    });

    it('con una escritura pendiente descarta su respuesta', async () => {
      await start();
      const late = hold('/me/player-profile');
      attempt(() => auth.updatePlayerProfile({ nickname: 'x' }));
      await leave();
      const total = server.calls.length;
      await late.release();

      expect(shown()).toBe('nadie anonymous');
      expect(server.calls).toHaveLength(total);
    });
  });

  it('la confirmación de novedades rechazada no se repite, y tardía tampoco renueva el token', async () => {
    await start();
    const late = hold('/updates/seen');
    const result = attempt(() => clubUpdatesService.confirmSeen('x'));
    await enterAs('B');
    const total = server.calls.length;
    await late.release({ status: 419 });

    expect(result.error.response.status).toBe(419);
    expect(server.calls).toHaveLength(total);
    expect(calls('/updates/seen')).toHaveLength(1);
  });

  describe('inscripción en un campeonato', () => {
    const register = '/championships/3/register';
    const status = '/championships/3/registration';
    const click = () => act(async () => { screen.getByRole('button', { name: 'Inscribirme' }).click(); });

    beforeEach(() => vi.stubGlobal('confirm', () => true));

    it.each([['aceptada', undefined], ['rechazada', { status: 422, message: 'Error de la primera sesión' }]])(
      'A → B → A: una solicitud %s de la primera sesión no altera la última ni consulta nada',
      async (_, forced) => {
        await start('/campeonatos/3');
        const late = hold(register);
        await click();
        await enterAs('B');
        await enterAs('A');
        const total = server.calls.length;
        await late.release(forced);

        expect(server.calls).toHaveLength(total);
        expect(screen.getByRole('button', { name: 'Inscribirme' })).toBeEnabled();
        expect(screen.queryByText('Solicitud enviada correctamente.')).not.toBeInTheDocument();
        expect(screen.queryByText('Error de la primera sesión')).not.toBeInTheDocument();
      },
    );

    it('A → B → A: el estado consultado en la primera sesión no se muestra en la última', async () => {
      let resolveFirst;
      let queries = 0;
      api.defaults.adapter = async (config) => {
        if (config.url !== status) return handle(config);
        queries += 1;
        if (queries > 1) return answer(config, 200, { request: null });
        await new Promise((resolve) => { resolveFirst = resolve; });

        return answer(config, 200, { request: registration });
      };
      await start('/campeonatos/3');
      await enterAs('B');
      await enterAs('A');
      await act(async () => resolveFirst());

      expect(queries).toBe(3);
      expect(screen.queryByText('Tu inscripción')).not.toBeInTheDocument();
    });

    it('con las cookies de B no inscribe a B', async () => {
      await start('/campeonatos/3');
      server.enter('B');
      await click();
      await act(async () => {});

      expect(calls(register)).toHaveLength(1);
      expect(calls(register)[0].accepted).toBeUndefined();
      expect(shown()).toBe('B authenticated');
    });

    it('con otra sesión de la misma cuenta explica el rechazo y permite repetir', async () => {
      await start('/campeonatos/3');
      server.enter('A');
      await click();
      expect(await screen.findByText(SESSION_MISMATCH_MESSAGE)).toBeInTheDocument();
      await click();

      expect(calls(register)[1].accepted).toBe(true);
      expect(screen.getByText('Solicitud enviada correctamente.')).toBeInTheDocument();
    });
  });
});

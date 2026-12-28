import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Link, MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Navbar } from '../../components/Navbar/Navbar';
import { AuthContext } from '../../context/authContext';
import NotificationsPage from './NotificationsPage';
import { clubUpdatesService } from './clubUpdatesService';
import { NotificationsProvider } from './NotificationsProvider';
import { notificationsService } from './notificationsService';

vi.mock('../cmsNavigation/useCmsNavigation', () => ({ useCmsNavigation: () => [] }));
vi.mock('./notificationsService', () => ({
  notificationsService: { getPage: vi.fn(), getIndicators: vi.fn(), markAsRead: vi.fn(), markAllAsRead: vi.fn() },
}));
vi.mock('./clubUpdatesService', () => ({ clubUpdatesService: { getLatest: vi.fn(), confirmSeen: vi.fn() } }));

const indicators = (unreadCount, hasNewClubUpdates = false) => ({ unreadCount, hasNewClubUpdates });
const notification = (id, overrides = {}) => ({
  id,
  type: 'match.postponed',
  created_at: `2026-12-27T10:00:0${id}.123456Z`,
  read_at: null,
  context: { match: { home_name: 'Ada L.', away_name: `Rival ${id}`, category_name: 'Primera', championship_name: 'Liga' } },
  target: { type: 'match', id: Number(id) },
  ...overrides,
});
const pageOf = (items, meta = {}) => ({ items, meta: { current_page: 1, last_page: 1, per_page: 20, total: items.length, ...meta } });
const signedIn = (id, player = { id }) => ({ user: { id, name: `Usuario ${id}`, player }, isAuthenticated: true, authStatus: 'authenticated', logout: vi.fn() });
const anonymous = { user: null, isAuthenticated: false, authStatus: 'anonymous', logout: vi.fn() };
const deferred = () => {
  let settle;
  const promise = new Promise((resolve, reject) => { settle = { resolve, reject }; });

  return { promise, ...settle };
};
const Location = () => {
  const { pathname, search } = useLocation();

  return <output aria-label="ruta">{pathname + search}</output>;
};
const tree = (auth, route) => (
  <AuthContext.Provider value={auth}>
    <MemoryRouter initialEntries={[route]}>
      <NotificationsProvider>
        <Navbar />
        <Location />
        <main id="main-content" tabIndex="-1">
          <Link to="/otra">Otra ruta</Link>
          <Routes>
            <Route path="/player/notificaciones" element={<NotificationsPage />} />
            <Route path="*" element={<p>Contenido</p>} />
          </Routes>
        </main>
      </NotificationsProvider>
    </MemoryRouter>
  </AuthContext.Provider>
);
const renderApp = (auth, route = '/') => {
  const view = render(tree(auth, route));

  return { ...view, signAs: (next) => view.rerender(tree(next, route)) };
};
const bell = () => screen.getByRole('button', { name: /^Notificaciones/ });
const openPanel = async (user) => {
  await user.click(bell());

  return screen.getByRole('region', { name: 'Notificaciones' });
};

describe('notificaciones personales', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    notificationsService.getIndicators.mockResolvedValue(indicators(2));
    notificationsService.getPage.mockResolvedValue(pageOf([notification('3'), notification('2'), notification('1', { read_at: '2026-12-27T11:00:00.000000Z' })]));
    notificationsService.markAsRead.mockImplementation((id) => Promise.resolve({ id, read_at: '2026-12-27T12:00:00.000000Z' }));
    notificationsService.markAllAsRead.mockResolvedValue(0);
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('no consulta nada sin una sesión confirmada', async () => {
    const { signAs } = renderApp(anonymous);
    signAs({ ...anonymous, authStatus: 'restoring' });
    signAs({ ...anonymous, authStatus: 'failed' });
    await act(async () => { window.dispatchEvent(new Event('focus')); });
    expect(notificationsService.getIndicators).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: /^Notificaciones/ })).not.toBeInTheDocument();

    signAs(signedIn(1));
    expect(await screen.findByRole('button', { name: 'Notificaciones, 2 sin leer' })).toBeInTheDocument();
    expect(notificationsService.getIndicators).toHaveBeenCalledOnce();
    expect(notificationsService.getPage).not.toHaveBeenCalled();
    expect(clubUpdatesService.getLatest).not.toHaveBeenCalled();
  });

  it('no muestra indicador con cero avisos ni si falla el contador', async () => {
    notificationsService.getIndicators.mockResolvedValueOnce(indicators(0));
    const first = renderApp(signedIn(1));
    await waitFor(() => expect(notificationsService.getIndicators).toHaveBeenCalled());
    expect(bell()).toHaveAccessibleName('Notificaciones');
    expect(bell()).toHaveTextContent('');
    first.unmount();

    notificationsService.getIndicators.mockRejectedValueOnce(new Error('red'));
    renderApp(signedIn(1));
    await act(async () => {});
    expect(bell()).toHaveAccessibleName('Notificaciones');
  });

  it('muestra carga, error con reintento, vacío y contenido', async () => {
    const user = userEvent.setup();
    const first = deferred();
    notificationsService.getPage.mockReturnValueOnce(first.promise).mockResolvedValueOnce(pageOf([]));
    renderApp(signedIn(1));
    const panel = await openPanel(user);
    expect(within(panel).getByRole('status')).toHaveTextContent('Cargando notificaciones');
    await act(async () => first.reject(new Error('red')));
    expect(within(panel).getByRole('alert')).toHaveTextContent('No se han podido cargar');
    await user.click(within(panel).getByRole('button', { name: 'Reintentar' }));
    expect(await within(panel).findByText('No tienes notificaciones.')).toBeInTheDocument();
    expect(within(panel).queryByRole('button', { name: 'Marcar todas como leídas' })).not.toBeInTheDocument();

    await user.click(bell());
    const reopened = await openPanel(user);
    expect(await within(reopened).findAllByRole('listitem')).toHaveLength(3);
    expect(within(reopened).getAllByText('Sin leer')).toHaveLength(2);
    expect(within(reopened).getByText('Ada L. contra Rival 3')).toBeInTheDocument();
    expect(within(reopened).getByRole('link', { name: 'Ver todas las notificaciones' })).toHaveAttribute('href', '/player/notificaciones');
  });

  it('marca un aviso, evita repeticiones y sincroniza campana, panel e historial', async () => {
    const user = userEvent.setup();
    renderApp(signedIn(1), '/player/notificaciones');
    const main = screen.getByRole('main');
    await within(main).findAllByRole('listitem');
    expect(within(main).getByRole('status')).toHaveTextContent('Tienes 2 notificaciones sin leer.');
    const panel = await openPanel(user);
    const [first] = await within(panel).findAllByRole('listitem');

    const pending = deferred();
    notificationsService.markAsRead.mockReturnValueOnce(pending.promise);
    notificationsService.getIndicators.mockResolvedValue(indicators(1));
    const button = within(first).getByRole('button', { name: /Marcar como leída/ });
    button.focus();
    fireEvent.click(button);
    fireEvent.click(button);
    expect(button).toBeDisabled();
    await act(async () => pending.resolve({ id: '3', read_at: '2026-12-27T12:00:00.000000Z' }));

    expect(notificationsService.markAsRead).toHaveBeenCalledExactlyOnceWith('3');
    expect(await screen.findByRole('button', { name: 'Notificaciones, 1 sin leer' })).toBeInTheDocument();
    expect(within(panel).getAllByText('Sin leer')).toHaveLength(1);
    expect(within(main).getAllByText('Sin leer')).toHaveLength(1);
    expect(within(main).getByRole('status')).toHaveTextContent('Tienes 1 notificación sin leer.');
    expect(first).toHaveFocus();
  });

  it('un fallo al marcar conserva el estado y permite repetir', async () => {
    const user = userEvent.setup();
    notificationsService.markAsRead.mockRejectedValueOnce(new Error('red'));
    notificationsService.markAllAsRead.mockRejectedValueOnce(new Error('red'));
    renderApp(signedIn(1));
    const panel = await openPanel(user);
    const [first] = await within(panel).findAllByRole('listitem');
    await user.click(within(first).getByRole('button'));
    expect(await within(first).findByRole('alert')).toHaveTextContent('Inténtalo de nuevo');
    await user.click(within(panel).getByRole('button', { name: 'Marcar todas como leídas' }));
    expect(await within(panel).findByText(/No se han podido marcar/)).toBeInTheDocument();
    expect(within(panel).getAllByText('Sin leer')).toHaveLength(2);
    expect(bell()).toHaveAccessibleName('Notificaciones, 2 sin leer');
    await user.click(within(first).getByRole('button'));
    await waitFor(() => expect(within(panel).getAllByText('Sin leer')).toHaveLength(1));
    expect(within(first).queryByRole('alert')).not.toBeInTheDocument();
  });

  it('marca todas hasta la más reciente mostrada, con sus microsegundos, y no las posteriores', async () => {
    const user = userEvent.setup();
    renderApp(signedIn(1), '/player/notificaciones');
    const main = screen.getByRole('main');
    await within(main).findAllByRole('listitem');
    notificationsService.markAllAsRead.mockResolvedValueOnce(1);
    notificationsService.getIndicators.mockResolvedValue(indicators(1));
    await user.click(within(main).getByRole('button', { name: 'Marcar todas como leídas' }));
    expect(notificationsService.markAllAsRead).toHaveBeenCalledExactlyOnceWith('2026-12-27T10:00:03.123456Z');
    expect(within(main).queryByText('Sin leer')).not.toBeInTheDocument();
    // El servidor informa de un aviso posterior al límite: sigue contando y apareciendo sin leer.
    expect(bell()).toHaveAccessibleName('Notificaciones, 1 sin leer');
    notificationsService.getPage.mockResolvedValueOnce(pageOf([
      notification('4', { created_at: '2026-12-27T10:00:03.123457Z' }), notification('3'), notification('2'),
    ]));
    const panel = await openPanel(user);
    const [newest] = await within(panel).findAllByRole('listitem');
    expect(within(panel).getAllByText('Sin leer')).toHaveLength(1);
    expect(within(newest).getByText('Sin leer')).toBeInTheDocument();
  });

  it('pagina el historial y mantiene como límite el aviso más reciente mostrado', async () => {
    const user = userEvent.setup();
    notificationsService.getPage.mockImplementation((page) => Promise.resolve(
      page === 1 ? pageOf([notification('9')], { last_page: 2 }) : pageOf(page === 2 ? [notification('1')] : [], { last_page: 2 }),
    ));
    renderApp(signedIn(1), '/player/notificaciones?page=no');
    const main = screen.getByRole('main');
    expect(await within(main).findByText('Página 1 de 2')).toBeInTheDocument();
    expect(within(main).queryByRole('link', { name: 'Más recientes' })).not.toBeInTheDocument();
    await user.click(within(main).getByRole('link', { name: 'Más antiguas' }));
    expect(await within(main).findByText('Página 2 de 2')).toBeInTheDocument();
    expect(within(main).getByRole('heading', { level: 1 })).toHaveFocus();
    expect(within(main).getByRole('link', { name: '← Volver a Mi Panel' })).toHaveAttribute('href', '/player');
    await user.click(within(main).getByRole('button', { name: 'Marcar todas como leídas' }));
    expect(notificationsService.markAllAsRead).toHaveBeenCalledWith('2026-12-27T10:00:09.123456Z');
  });

  it('abre el destino, cierra el panel y no depende de que la lectura funcione', async () => {
    const user = userEvent.setup();
    notificationsService.markAsRead.mockRejectedValueOnce(new Error('red'));
    notificationsService.getPage.mockResolvedValue(pageOf([
      notification('3'),
      notification('2', { type: 'league.entry_withdrawn', target: null, context: { withdrawal: { own: false, participant_name: null } } }),
    ]));
    renderApp(signedIn(1));
    const panel = await openPanel(user);
    const [linked, informative] = await within(panel).findAllByRole('listitem');
    expect(within(informative).queryByRole('link')).not.toBeInTheDocument();
    await user.click(within(linked).getByRole('link', { name: 'Partido aplazado' }));
    expect(screen.getByRole('status', { name: 'ruta' })).toHaveTextContent('/matches/3');
    expect(bell()).toHaveAttribute('aria-expanded', 'false');
    expect(notificationsService.markAsRead).toHaveBeenCalledExactlyOnceWith('3');
  });

  it('cierra el panel y mueve el foco al contenido si el destino está en la misma página', async () => {
    const user = userEvent.setup();
    notificationsService.getPage.mockResolvedValue(pageOf([
      notification('3', { type: 'league.calendar_available', context: { calendar: {} }, target: { type: 'category_calendar', id: 4 } }),
    ]));
    renderApp(signedIn(1), '/player');
    const panel = await openPanel(user);
    await user.click(await within(panel).findByRole('link', { name: 'Calendario disponible' }));
    expect(screen.getByRole('status', { name: 'ruta' })).toHaveTextContent('/player?tab=calendario');
    expect(bell()).toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByRole('main')).toHaveFocus();
  });

  it('actualiza al navegar o volver, como mucho una vez por minuto, y nunca por sí solo', async () => {
    vi.useFakeTimers();
    renderApp(signedIn(1));
    await act(async () => {});
    const { getIndicators } = notificationsService;
    const comeBack = () => act(async () => {
      window.dispatchEvent(new Event('focus'));
      document.dispatchEvent(new Event('visibilitychange'));
    });
    await comeBack();
    await act(async () => { vi.advanceTimersByTime(59_000); });
    await comeBack();
    expect(getIndicators).toHaveBeenCalledTimes(1);
    await act(async () => { vi.advanceTimersByTime(3_600_000); });
    expect(getIndicators).toHaveBeenCalledTimes(1);
    await comeBack();
    expect(getIndicators).toHaveBeenCalledTimes(2);
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    await act(async () => { vi.advanceTimersByTime(60_000); });
    await comeBack();
    expect(getIndicators).toHaveBeenCalledTimes(2);
    await act(async () => { fireEvent.click(screen.getByRole('link', { name: 'Otra ruta' })); });
    expect(getIndicators).toHaveBeenCalledTimes(3);
    await act(async () => { fireEvent.click(bell()); });
    expect(getIndicators).toHaveBeenCalledTimes(4);
  });

  it('una lectura del contador anterior a «marcar todas» no lo devuelve a su valor antiguo', async () => {
    const user = userEvent.setup();
    renderApp(signedIn(1));
    await screen.findByRole('button', { name: 'Notificaciones, 2 sin leer' });
    const slow = deferred();
    notificationsService.getIndicators.mockReturnValueOnce(slow.promise);
    const panel = await openPanel(user);
    await user.click(await within(panel).findByRole('button', { name: 'Marcar todas como leídas' }));
    await act(async () => slow.resolve(indicators(2)));
    expect(bell()).toHaveAccessibleName('Notificaciones');
    expect(within(panel).getByRole('heading', { name: 'Notificaciones' })).toHaveFocus();
  });

  it('las escrituras de una cuenta no bloquean ni alteran las de la siguiente', async () => {
    const user = userEvent.setup();
    const { signAs } = renderApp(signedIn(1), '/player/notificaciones');
    const main = screen.getByRole('main');
    const markAll = async () => user.click(await within(main).findByRole('button', { name: 'Marcar todas como leídas' }));
    const [allOfA, allOfB] = [deferred(), deferred()];
    notificationsService.markAllAsRead.mockReturnValueOnce(allOfA.promise).mockReturnValueOnce(allOfB.promise);
    await markAll();
    expect(notificationsService.markAllAsRead).toHaveBeenCalledOnce();

    notificationsService.getIndicators.mockResolvedValue(indicators(5));
    await act(async () => signAs(signedIn(2)));
    await markAll();
    expect(notificationsService.markAllAsRead).toHaveBeenCalledTimes(2);

    // La respuesta de A no libera la escritura de B, ni cambia su contador o sus avisos.
    await act(async () => allOfA.resolve(0));
    await markAll();
    expect(notificationsService.markAllAsRead).toHaveBeenCalledTimes(2);
    expect(bell()).toHaveAccessibleName('Notificaciones, 5 sin leer');
    expect(within(main).getAllByText('Sin leer')).toHaveLength(2);

    await act(async () => allOfB.resolve(1));
    expect(bell()).toHaveAccessibleName('Notificaciones, 1 sin leer');
    expect(within(main).queryByText('Sin leer')).not.toBeInTheDocument();
  });

  it('una respuesta tardía de otra cuenta no descarta el contador pendiente de la nueva', async () => {
    const user = userEvent.setup();
    const { signAs } = renderApp(signedIn(1), '/player/notificaciones');
    const allOfA = deferred();
    notificationsService.markAllAsRead.mockReturnValueOnce(allOfA.promise);
    await user.click(await within(screen.getByRole('main')).findByRole('button', { name: 'Marcar todas como leídas' }));

    const countOfB = deferred();
    notificationsService.getIndicators.mockReturnValue(countOfB.promise);
    await act(async () => signAs(signedIn(2)));
    await act(async () => allOfA.resolve(0));
    expect(bell()).toHaveAccessibleName('Notificaciones');
    await act(async () => countOfB.resolve(indicators(4)));
    expect(bell()).toHaveAccessibleName('Notificaciones, 4 sin leer');
  });

  it.each([['cerrar sesión', anonymous], ['cambiar de cuenta', signedIn(2)], ['volver a la misma cuenta', signedIn(1)]])(
    'tras %s, una lectura individual pendiente no origina más peticiones', async (_, next) => {
      const user = userEvent.setup();
      const { signAs } = renderApp(signedIn(1), '/player/notificaciones');
      const markOfA = deferred();
      notificationsService.markAsRead.mockReturnValueOnce(markOfA.promise);
      await user.click((await within(screen.getByRole('main')).findAllByRole('button', { name: /Marcar como leída/ }))[0]);

      await act(async () => signAs(anonymous));
      await act(async () => signAs(next));
      const requests = notificationsService.getIndicators.mock.calls.length;
      await act(async () => markOfA.resolve({ id: '3', read_at: '2026-12-27T12:00:00.000000Z' }));
      expect(notificationsService.getIndicators).toHaveBeenCalledTimes(requests);
    },
  );

  it.each([['cerrar sesión', anonymous], ['cambiar de cuenta', signedIn(2)]])(
    'al %s descarta avisos, contador y respuestas tardías', async (_, next) => {
      const user = userEvent.setup();
      const { signAs } = renderApp(signedIn(1), '/player/notificaciones');
      const main = screen.getByRole('main');
      expect(await within(main).findByText('Ada L. contra Rival 3')).toBeInTheDocument();
      const [lateCount, latePage, lateMark] = [deferred(), deferred(), deferred()];
      notificationsService.getIndicators.mockReturnValueOnce(lateCount.promise);
      notificationsService.getPage.mockReturnValueOnce(latePage.promise);
      notificationsService.markAsRead.mockReturnValueOnce(lateMark.promise);
      await openPanel(user);
      await user.click(within(main).getAllByRole('button', { name: /Marcar como leída/ })[0]);

      notificationsService.getIndicators.mockResolvedValue(indicators(0));
      notificationsService.getPage.mockResolvedValue(pageOf([notification('3', { context: null, target: null })]));
      await act(async () => signAs(next));
      const { signal } = notificationsService.getPage.mock.calls[1][1];
      expect(signal.aborted).toBe(true);
      await act(async () => {
        lateCount.resolve(indicators(9));
        latePage.resolve(pageOf([notification('8')]));
        lateMark.resolve({ id: '3', read_at: '2026-12-27T12:00:00.000000Z' });
      });
      expect(screen.queryByText(/Ada L\./)).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /9 sin leer/ })).not.toBeInTheDocument();
      if (next === anonymous) {
        expect(screen.queryByRole('button', { name: /^Notificaciones/ })).not.toBeInTheDocument();
      } else {
        expect(bell()).toHaveAttribute('aria-expanded', 'false');
        expect(within(main).getAllByText('Sin leer')).toHaveLength(1);
      }
      expect({ ...localStorage, ...sessionStorage }).toEqual({});
    },
  );
});

describe('novedades del club en la campana', () => {
  const update = (id, overrides = {}) => ({
    type: 'category.published',
    occurred_at: '2026-10-02T09:00:00.000000Z',
    context: { category_name: `Categoría ${id}`, championship_name: 'Liga' },
    target: { type: 'category', id },
    ...overrides,
  });
  const clubTab = () => screen.getByRole('tab', { name: 'Novedades del club' });
  const personalTab = () => screen.getByRole('tab', { name: 'Personales' });

  beforeEach(() => {
    vi.clearAllMocks();
    notificationsService.getIndicators.mockResolvedValue(indicators(0));
    notificationsService.getPage.mockResolvedValue(pageOf([]));
    clubUpdatesService.getLatest.mockResolvedValue([update(1)]);
    clubUpdatesService.confirmSeen.mockResolvedValue(false);
  });

  it.each([
    ['sin perfil de jugador', null, 0, 'club'],
    ['con perfil de jugador', { id: 1 }, 0, 'personal'],
    ['sin perfil y con avisos personales sin leer', null, 2, 'personal'],
  ])('%s abre la sección que le interesa y consulta solo esa', async (_, player, unread, expected) => {
    const user = userEvent.setup();
    notificationsService.getIndicators.mockResolvedValue(indicators(unread));
    renderApp(signedIn(1, player));
    await act(async () => {});
    await openPanel(user);
    const [selected, other] = expected === 'club' ? [clubTab(), personalTab()] : [personalTab(), clubTab()];
    expect(selected).toHaveAttribute('aria-selected', 'true');
    expect(other).toHaveAttribute('aria-selected', 'false');
    expect(clubUpdatesService.getLatest).toHaveBeenCalledTimes(expected === 'club' ? 1 : 0);
    expect(notificationsService.getPage).toHaveBeenCalledTimes(expected === 'club' ? 0 : 1);
    // Abrir la campana actualiza el contador una vez en los dos casos.
    expect(notificationsService.getIndicators).toHaveBeenCalledTimes(2);

    await user.click(other);
    expect(other).toHaveAttribute('aria-selected', 'true');
    expect(clubUpdatesService.getLatest).toHaveBeenCalledOnce();
    expect(notificationsService.getPage).toHaveBeenCalledOnce();
  });

  it('un contador que llega con el panel abierto no cambia de sección', async () => {
    const user = userEvent.setup();
    const count = deferred();
    notificationsService.getIndicators.mockReturnValue(count.promise);
    renderApp(signedIn(1, null));
    const panel = await openPanel(user);
    await act(async () => count.resolve(indicators(3)));
    expect(bell()).toHaveAccessibleName('Notificaciones, 3 sin leer');
    expect(clubTab()).toHaveAttribute('aria-selected', 'true');
    expect(within(panel).getByText('Liga · Categoría 1')).toBeInTheDocument();
  });

  it('las novedades no se cuentan ni se marcan, y muestran las veinte recibidas', async () => {
    const user = userEvent.setup();
    clubUpdatesService.getLatest.mockResolvedValue(Array.from({ length: 20 }, (_, index) => update(index + 1)));
    renderApp(signedIn(1, null));
    const panel = await openPanel(user);
    expect(await within(panel).findAllByRole('listitem')).toHaveLength(20);
    expect(bell()).toHaveAccessibleName('Notificaciones');
    expect(within(panel).queryByText('Sin leer')).not.toBeInTheDocument();
    expect(within(panel).queryByRole('button', { name: /[Mm]arcar/ })).not.toBeInTheDocument();
    expect(within(panel).queryByRole('link', { name: 'Ver todas las notificaciones' })).not.toBeInTheDocument();

    const [link] = within(panel).getAllByRole('link', { name: 'Nueva categoría' });
    expect(link).toHaveAccessibleDescription('Liga · Categoría 1');
    await user.click(link);
    expect(screen.getByRole('status', { name: 'ruta' })).toHaveTextContent('/categories/1');
    expect(bell()).toHaveAttribute('aria-expanded', 'false');
    expect(notificationsService.markAsRead).not.toHaveBeenCalled();
    expect(notificationsService.markAllAsRead).not.toHaveBeenCalled();
  });

  it('cada sección falla, reintenta y queda vacía sin afectar a la otra', async () => {
    const user = userEvent.setup();
    const slow = deferred();
    notificationsService.getPage.mockRejectedValue(new Error('red'));
    clubUpdatesService.getLatest.mockReturnValueOnce(slow.promise).mockResolvedValueOnce([]);
    renderApp(signedIn(1));
    const panel = await openPanel(user);
    expect(await within(panel).findByRole('alert')).toHaveTextContent('No se han podido cargar tus notificaciones.');
    await user.click(clubTab());
    expect(within(panel).queryByRole('alert')).not.toBeInTheDocument();
    expect(within(panel).getByRole('status')).toHaveTextContent('Cargando novedades');
    await act(async () => slow.reject(new Error('red')));
    expect(within(panel).getByRole('alert')).toHaveTextContent('No se han podido cargar las novedades del club.');
    await user.click(within(panel).getByRole('button', { name: 'Reintentar' }));
    expect(await within(panel).findByText('No hay novedades del club.')).toBeInTheDocument();
  });

  it('reabrir consulta de nuevo y lo retirado desaparece; navegar no consulta', async () => {
    const user = userEvent.setup();
    clubUpdatesService.getLatest.mockResolvedValueOnce([update(1), update(2)]).mockResolvedValueOnce([update(2)]);
    renderApp(signedIn(1, null));
    const panel = await openPanel(user);
    expect(await within(panel).findAllByRole('listitem')).toHaveLength(2);
    await user.click(bell());
    await user.click(screen.getByRole('link', { name: 'Otra ruta' }));
    expect(clubUpdatesService.getLatest).toHaveBeenCalledOnce();
    await openPanel(user);
    expect(await screen.findByText('Liga · Categoría 2')).toBeInTheDocument();
    expect(screen.queryByText('Liga · Categoría 1')).not.toBeInTheDocument();
  });

  it('el selector se maneja con flechas, Inicio y Fin, y Escape devuelve el foco', async () => {
    const user = userEvent.setup();
    renderApp(signedIn(1));
    await openPanel(user);
    await user.tab();
    expect(personalTab()).toHaveFocus();
    for (const [key, tab] of [['{ArrowRight}', clubTab], ['{ArrowRight}', personalTab], ['{ArrowLeft}', clubTab], ['{Home}', personalTab], ['{End}', clubTab]]) {
      await user.keyboard(key);
      expect(tab()).toHaveFocus();
      expect(tab()).toHaveAttribute('aria-selected', 'true');
      expect(screen.getByRole('tabpanel')).toHaveAccessibleName(tab().textContent);
    }
    await user.tab();
    expect(screen.getByRole('tabpanel')).toHaveFocus();
    await user.keyboard('{Escape}');
    expect(bell()).toHaveFocus();
    expect(screen.queryByRole('tab')).not.toBeInTheDocument();
  });

  it.each([['cerrar sesión', anonymous], ['cambiar de cuenta', signedIn(2, null)]])(
    'al %s con el panel abierto descarta la consulta pendiente', async (_, next) => {
      const user = userEvent.setup();
      const late = deferred();
      clubUpdatesService.getLatest.mockReturnValueOnce(late.promise).mockResolvedValue([update(2)]);
      const { signAs } = renderApp(signedIn(1, null));
      await openPanel(user);
      const [{ signal }] = clubUpdatesService.getLatest.mock.calls[0];
      await act(async () => signAs({ ...anonymous, authStatus: 'restoring' }));
      await act(async () => signAs(next));
      expect(signal.aborted).toBe(true);
      await act(async () => late.resolve([update(1)]));
      expect(screen.queryByText('Liga · Categoría 1')).not.toBeInTheDocument();
      expect(clubUpdatesService.getLatest).toHaveBeenCalledOnce();

      if (next === anonymous) {
        expect(screen.queryByRole('button', { name: /^Notificaciones/ })).not.toBeInTheDocument();
      } else {
        expect(bell()).toHaveAttribute('aria-expanded', 'false');
        await user.click(bell());
        expect(await screen.findByText('Liga · Categoría 2')).toBeInTheDocument();
      }
      expect({ ...localStorage, ...sessionStorage }).toEqual({});
    },
  );

  it('al restaurar la misma cuenta, el panel queda cerrado y descarta lo pendiente', async () => {
    const user = userEvent.setup();
    const late = deferred();
    clubUpdatesService.getLatest.mockReturnValueOnce(late.promise).mockResolvedValue([update(2)]);
    const { signAs } = renderApp(signedIn(1, null));
    await openPanel(user);
    await act(async () => signAs({ ...anonymous, authStatus: 'restoring' }));
    await act(async () => signAs(signedIn(1, null)));
    await act(async () => late.resolve([update(1)]));
    expect(bell()).toHaveAttribute('aria-expanded', 'false');
    expect(clubUpdatesService.getLatest).toHaveBeenCalledOnce();
    await openPanel(user);
    expect(await screen.findByText('Liga · Categoría 2')).toBeInTheDocument();
    expect(screen.queryByText('Liga · Categoría 1')).not.toBeInTheDocument();
  });
});

describe('indicador de novedades generales', () => {
  const update = (id, second = id) => ({
    type: 'news.published',
    occurred_at: `2026-10-02T09:00:0${second}.000000Z`,
    context: { title: `Noticia ${id}` },
    target: { type: 'news', slug: `noticia-${id}` },
  });
  const dot = () => bell().querySelector('[class*="dot"]');
  const count = () => bell().querySelector('[class*="count"]');
  const tab = (name) => screen.getByRole('tab', { name });
  const isSelected = (name) => tab(name).getAttribute('aria-selected') === 'true';
  const pending = 'Novedades del club, sin consultar';

  beforeEach(() => {
    vi.resetAllMocks();
    notificationsService.getIndicators.mockResolvedValue(indicators(0, true));
    notificationsService.getPage.mockResolvedValue(pageOf([notification('1')]));
    notificationsService.markAllAsRead.mockResolvedValue(0);
    clubUpdatesService.getLatest.mockResolvedValue([update(2), update(1)]);
    clubUpdatesService.confirmSeen.mockResolvedValue(false);
  });

  it.each([
    [0, false, 'Notificaciones'],
    [0, true, 'Notificaciones, hay novedades del club'],
    [3, false, 'Notificaciones, 3 sin leer'],
    [3, true, 'Notificaciones, 3 sin leer, hay novedades del club'],
  ])('con %i personales y novedades %s muestra «%s»', async (unread, hasNew, label) => {
    notificationsService.getIndicators.mockResolvedValue(indicators(unread, hasNew));
    renderApp(signedIn(1));
    expect(await screen.findByRole('button', { name: label })).toBeInTheDocument();
    expect(count()?.textContent ?? null).toBe(unread > 0 ? '3' : null);
    expect(dot() !== null).toBe(hasNew);
    expect(dot()?.textContent ?? '').toBe('');
  });

  it.each([
    [2, false, null, 'Personales'], [0, true, { id: 1 }, pending], [2, true, null, 'Personales'],
    [0, false, { id: 1 }, 'Personales'], [0, false, null, 'Novedades del club'],
  ])('con %i personales, novedades %s y perfil %j empieza en %s', async (unread, hasNew, player, expected) => {
    const user = userEvent.setup();
    notificationsService.getIndicators.mockResolvedValue(indicators(unread, hasNew));
    clubUpdatesService.getLatest.mockReturnValue(new Promise(() => {}));
    renderApp(signedIn(1, player));
    await act(async () => {});
    await openPanel(user);
    expect(isSelected(expected)).toBe(true);
  });

  it('las personales no lo apagan; la carga correcta de las novedades confirma la más reciente', async () => {
    const user = userEvent.setup();
    notificationsService.getIndicators.mockResolvedValue(indicators(1, true));
    renderApp(signedIn(1));
    await act(async () => {});
    const panel = await openPanel(user);
    await user.click(await within(panel).findByRole('button', { name: 'Marcar todas como leídas' }));
    expect(bell()).toHaveAccessibleName('Notificaciones, hay novedades del club');
    expect(clubUpdatesService.confirmSeen).not.toHaveBeenCalled();

    const list = deferred();
    const confirmation = deferred();
    clubUpdatesService.getLatest.mockReturnValueOnce(list.promise);
    clubUpdatesService.confirmSeen.mockReturnValueOnce(confirmation.promise);
    await user.click(tab(pending));
    expect(clubUpdatesService.confirmSeen).not.toHaveBeenCalled();
    await act(async () => list.resolve([update(2), update(1)]));
    expect(clubUpdatesService.confirmSeen).toHaveBeenCalledExactlyOnceWith('2026-10-02T09:00:02.000000Z');
    // Encendido hasta que el servidor responde.
    expect(dot()).not.toBeNull();
    await act(async () => confirmation.resolve(false));
    expect(dot()).toBeNull();
    expect(isSelected('Novedades del club')).toBe(true);
    expect(notificationsService.markAllAsRead).toHaveBeenCalledOnce();
  });

  it('sigue encendido si falla la carga o la confirmación, y reabrir lo reintenta', async () => {
    const user = userEvent.setup();
    clubUpdatesService.getLatest.mockRejectedValueOnce(new Error('red'));
    clubUpdatesService.confirmSeen.mockRejectedValueOnce(new Error('red'));
    renderApp(signedIn(1));
    await act(async () => {});
    const panel = await openPanel(user);
    expect(await within(panel).findByRole('alert')).toBeInTheDocument();
    expect(clubUpdatesService.confirmSeen).not.toHaveBeenCalled();
    await user.click(within(panel).getByRole('button', { name: 'Reintentar' }));
    expect(await within(panel).findByText('Noticia 2')).toBeInTheDocument();
    expect(clubUpdatesService.confirmSeen).toHaveBeenCalledOnce();
    expect(dot()).not.toBeNull();
    expect(within(panel).queryByRole('alert')).not.toBeInTheDocument();

    await user.click(bell());
    await openPanel(user);
    await waitFor(() => expect(dot()).toBeNull());
    expect(clubUpdatesService.confirmSeen).toHaveBeenCalledTimes(2);
  });

  it('una novedad publicada tras la carga lo deja encendido', async () => {
    const user = userEvent.setup();
    clubUpdatesService.confirmSeen.mockResolvedValueOnce(true);
    renderApp(signedIn(1));
    await act(async () => {});
    await openPanel(user);
    await waitFor(() => expect(clubUpdatesService.confirmSeen).toHaveBeenCalledOnce());
    await act(async () => {});
    expect(dot()).not.toBeNull();
  });

  it('una lectura de indicadores anterior a la confirmación no lo enciende, pero sí actualiza el contador', async () => {
    const user = userEvent.setup();
    renderApp(signedIn(1));
    await act(async () => {});
    const slow = deferred();
    notificationsService.getIndicators.mockReturnValueOnce(slow.promise);
    await openPanel(user);
    await waitFor(() => expect(dot()).toBeNull());
    await act(async () => slow.resolve(indicators(4, true)));
    expect(bell()).toHaveAccessibleName('Notificaciones, 4 sin leer');
  });

  it('una lectura anterior a «marcar todas» conserva su dato de novedades', async () => {
    const user = userEvent.setup();
    notificationsService.getIndicators.mockResolvedValueOnce(indicators(1, false));
    renderApp(signedIn(1));
    await act(async () => {});
    const slow = deferred();
    notificationsService.getIndicators.mockReturnValueOnce(slow.promise);
    const panel = await openPanel(user);
    await user.click(await within(panel).findByRole('button', { name: 'Marcar todas como leídas' }));
    await act(async () => slow.resolve(indicators(1, true)));
    expect(bell()).toHaveAccessibleName('Notificaciones, hay novedades del club');
    expect(isSelected('Personales')).toBe(true);
  });

  it('dos confirmaciones que responden en orden inverso conservan la última', async () => {
    const user = userEvent.setup();
    const [first, second] = [deferred(), deferred()];
    clubUpdatesService.confirmSeen.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    renderApp(signedIn(1));
    await act(async () => {});
    await openPanel(user);
    await user.click(bell());
    await openPanel(user);
    await waitFor(() => expect(clubUpdatesService.confirmSeen).toHaveBeenCalledTimes(2));
    // El servidor ya no tiene nada pendiente: es lo que respondería a cualquier consulta posterior.
    notificationsService.getIndicators.mockResolvedValue(indicators(0, false));
    await act(async () => second.resolve(false));
    await act(async () => first.resolve(true));
    expect(dot()).toBeNull();
  });

  // G2-N4: el servidor calculó «nada pendiente», y después se publicó otra novedad.
  it.each([
    ['la lectura posterior se aplica antes', ['read', 'confirmation']],
    ['la confirmación llega antes que la lectura', ['confirmation', 'read']],
  ])('una confirmación solapada no apaga una novedad posterior: %s', async (_, order) => {
    const user = userEvent.setup();
    const late = { read: deferred(), confirmation: deferred() };
    clubUpdatesService.confirmSeen.mockReturnValueOnce(late.confirmation.promise);
    renderApp(signedIn(1));
    await act(async () => {});
    await openPanel(user);
    await waitFor(() => expect(clubUpdatesService.confirmSeen).toHaveBeenCalledOnce());
    await user.click(bell());
    notificationsService.getIndicators.mockReturnValueOnce(late.read.promise);
    clubUpdatesService.getLatest.mockReturnValueOnce(new Promise(() => {}));
    await openPanel(user);

    for (const response of order) {
      await act(async () => late[response].resolve(response === 'read' ? indicators(4, true) : false));
    }
    expect(dot()).not.toBeNull();
    expect(clubUpdatesService.confirmSeen).toHaveBeenCalledOnce();
  });

  it('una confirmación solapada pregunta una vez más, y la respuesta decide', async () => {
    const user = userEvent.setup();
    const late = deferred();
    clubUpdatesService.confirmSeen.mockReturnValueOnce(late.promise);
    renderApp(signedIn(1));
    await act(async () => {});
    await openPanel(user);
    await user.click(bell());
    clubUpdatesService.getLatest.mockReturnValueOnce(new Promise(() => {}));
    await openPanel(user);
    const reads = notificationsService.getIndicators.mock.calls.length;
    notificationsService.getIndicators.mockResolvedValue(indicators(0, false));
    await act(async () => late.resolve(false));
    expect(dot()).toBeNull();
    expect(notificationsService.getIndicators).toHaveBeenCalledTimes(reads + 1);
  });

  it('sin solapamiento, confirmar no añade ninguna consulta', async () => {
    const user = userEvent.setup();
    const confirmation = deferred();
    clubUpdatesService.confirmSeen.mockReturnValueOnce(confirmation.promise);
    renderApp(signedIn(1));
    await act(async () => {});
    await openPanel(user);
    await waitFor(() => expect(clubUpdatesService.confirmSeen).toHaveBeenCalledOnce());
    const reads = notificationsService.getIndicators.mock.calls.length;
    await act(async () => confirmation.resolve(false));
    expect(dot()).toBeNull();
    expect(notificationsService.getIndicators).toHaveBeenCalledTimes(reads);
  });

  it('de dos confirmaciones simultáneas, la primera puede ser la que conoce la última novedad', async () => {
    const user = userEvent.setup();
    const [first, second] = [deferred(), deferred()];
    clubUpdatesService.confirmSeen.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    renderApp(signedIn(1));
    await act(async () => {});
    await openPanel(user);
    await user.click(bell());
    await openPanel(user);
    await waitFor(() => expect(clubUpdatesService.confirmSeen).toHaveBeenCalledTimes(2));
    await act(async () => second.resolve(false));
    expect(dot()).toBeNull();
    await act(async () => first.resolve(true));
    expect(dot()).not.toBeNull();
  });

  it('si lo que lo encendió ya no está, no confirma nada y vuelve a preguntar', async () => {
    const user = userEvent.setup();
    clubUpdatesService.getLatest.mockResolvedValue([]);
    renderApp(signedIn(1));
    await act(async () => {});
    notificationsService.getIndicators.mockResolvedValue(indicators(0, false));
    const panel = await openPanel(user);
    expect(await within(panel).findByText('No hay novedades del club.')).toBeInTheDocument();
    await waitFor(() => expect(dot()).toBeNull());
    expect(clubUpdatesService.confirmSeen).not.toHaveBeenCalled();
  });

  it.each([['lista', 'getLatest'], ['confirmación', 'confirmSeen']])(
    'una %s tardía de A no escribe ni altera nada en B, ni al volver a A', async (_, method) => {
      const user = userEvent.setup();
      const late = deferred();
      clubUpdatesService[method].mockReturnValueOnce(late.promise);
      const { signAs } = renderApp(signedIn(1));
      await act(async () => {});
      await openPanel(user);
      await act(async () => {});
      const writes = clubUpdatesService.confirmSeen.mock.calls.length;

      for (const id of [2, 1]) {
        await act(async () => signAs(anonymous));
        await act(async () => signAs(signedIn(id)));
        expect(bell()).toHaveAttribute('aria-expanded', 'false');
        expect(bell()).toHaveAccessibleName('Notificaciones, hay novedades del club');
      }
      await act(async () => late.resolve(method === 'getLatest' ? [update(1)] : false));
      expect(clubUpdatesService.confirmSeen).toHaveBeenCalledTimes(writes);
      expect(dot()).not.toBeNull();
    },
  );

  it('A → B → A sin pasar por anónimo no reabre el panel', async () => {
    const user = userEvent.setup();
    const { signAs } = renderApp(signedIn(1));
    await act(async () => {});
    await openPanel(user);
    for (const id of [2, 1]) {
      await act(async () => signAs(signedIn(id)));
      expect(bell()).toHaveAttribute('aria-expanded', 'false');
    }
    expect(clubUpdatesService.getLatest).toHaveBeenCalledOnce();
  });
});

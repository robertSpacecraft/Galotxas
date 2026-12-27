import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useNavigate } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useCmsNavigation } from '../../features/cmsNavigation/useCmsNavigation';
import { renderWithProviders } from '../../test/renderWithProviders';
import styles from './Navbar.module.css';
import { Navbar } from './Navbar';

vi.mock('../../features/cmsNavigation/useCmsNavigation', () => ({
  useCmsNavigation: vi.fn(() => []),
}));

vi.mock('../../features/notifications/useNotifications', () => ({
  useNotifications: () => ({ unreadCount: 3, isRead: () => true, refreshUnreadCount: vi.fn() }),
}));

vi.mock('../../features/notifications/notificationsService', () => ({
  notificationsService: { getPage: () => Promise.resolve({ items: [], meta: { last_page: 1 } }) },
}));

const anonymousAuth = {
  user: null,
  isAuthenticated: false,
  logout: vi.fn(),
};

const LocationChangeControl = () => {
  const navigate = useNavigate();

  return (
    <button type="button" onClick={() => navigate('/contenidos/nosotros')}>
      Cambiar ubicación
    </button>
  );
};

const openMainMenu = async (user) => {
  await user.click(screen.getByRole('button', { name: 'Abrir menú de navegación' }));
};

describe('Navbar', () => {
  beforeEach(() => {
    useCmsNavigation.mockReset();
    useCmsNavigation.mockReturnValue([]);
  });

  it('renders the grouped editorial tree, a skip link and a separate anonymous account area', () => {
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });

    const navigation = screen.getByRole('navigation', { name: 'Navegación principal' });
    const editorialNavigation = screen.getByRole('list', { name: 'Navegación editorial' });
    const accountArea = screen.getByRole('group', { name: 'Cuenta' });

    expect(screen.getByRole('banner')).toContainElement(navigation);
    expect(screen.getByRole('link', { name: 'Saltar al contenido principal' }))
      .toHaveAttribute('href', '#main-content');
    expect(screen.getByRole('link', { name: 'Galotxas' })).toHaveAttribute('href', '/');
    expect(within(editorialNavigation).getAllByRole('listitem', { hidden: true })).toHaveLength(15);
    expect(within(editorialNavigation).getByRole('link', { name: 'Inicio' }))
      .toHaveAttribute('href', '/');
    expect(within(editorialNavigation).getByRole('button', { name: 'Competición' }))
      .toHaveAttribute('aria-controls', 'public-navigation-competition-panel');
    expect(within(editorialNavigation).getByRole('link', { name: 'Noticias' }))
      .toHaveAttribute('href', '/noticias');
    expect(within(editorialNavigation).getByRole('button', { name: 'Aprende' }))
      .toHaveAttribute('aria-controls', 'public-navigation-learn-panel');
    expect(within(editorialNavigation).getByRole('button', { name: 'Club' }))
      .toHaveAttribute('aria-controls', 'public-navigation-club-panel');
    expect(within(accountArea).getByRole('link', { name: 'Iniciar sesión' }))
      .toHaveAttribute('href', '/login');
    expect(within(editorialNavigation).queryByRole('link', { name: 'Club' })).not.toBeInTheDocument();
    expect(within(editorialNavigation).queryByRole('link', { name: 'Aprende' })).not.toBeInTheDocument();
    expect(within(editorialNavigation).queryByText(/Aviso legal|Privacidad|Cookies/))
      .not.toBeInTheDocument();
  });

  it('keeps the bell outside the main menu, only for signed-in users, and one disclosure open', async () => {
    const user = userEvent.setup();
    const { unmount } = renderWithProviders(<Navbar />, { authValue: anonymousAuth });
    expect(screen.queryByRole('button', { name: /Notificaciones/ })).not.toBeInTheDocument();
    unmount();

    renderWithProviders(<><Navbar /><p>Contenido</p></>, {
      authValue: { user: { id: 7, name: 'Vera' }, isAuthenticated: true, logout: vi.fn() },
    });
    const bell = within(screen.getByRole('group', { name: 'Cuenta' }))
      .getByRole('button', { name: 'Notificaciones, 3 sin leer' });
    expect(bell).toHaveAttribute('aria-expanded', 'false');
    expect(bell).not.toHaveAttribute('aria-haspopup');

    // Teclado: abrir, y Escape cierra y devuelve el foco.
    bell.focus();
    await user.keyboard('{Enter}');
    expect(bell).toHaveAttribute('aria-expanded', 'true');
    expect(await screen.findByRole('region', { name: 'Notificaciones' })).toBeVisible();
    expect(await screen.findByText('No tienes notificaciones.')).toBeInTheDocument();
    await user.tab();
    expect(screen.getByRole('link', { name: 'Ver todas las notificaciones' })).toHaveFocus();
    await user.keyboard('{Escape}');
    expect(bell).toHaveAttribute('aria-expanded', 'false');
    expect(bell).toHaveFocus();

    // Pulsar fuera, también en la propia cabecera, u otro desplegable.
    await user.click(bell);
    await user.click(screen.getByText('Contenido'));
    expect(bell).toHaveAttribute('aria-expanded', 'false');
    await user.click(bell);
    await openMainMenu(user);
    expect(bell).toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByRole('button', { name: 'Cerrar menú de navegación' })).toBeInTheDocument();
    await user.click(bell);
    expect(screen.getByRole('button', { name: 'Abrir menú de navegación' })).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Competición' }));
    expect(bell).toHaveAttribute('aria-expanded', 'false');
  });

  it('opens each disclosure with its canonical children and keeps only one open', async () => {
    const user = userEvent.setup();
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });

    const competitionButton = screen.getByRole('button', { name: 'Competición' });
    const learnButton = screen.getByRole('button', { name: 'Aprende' });
    const clubButton = screen.getByRole('button', { name: 'Club' });

    await user.click(competitionButton);
    expect(competitionButton).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('link', { name: 'Vista general' }))
      .toHaveAttribute('href', '/competicion');
    expect(screen.getByRole('link', { name: 'Campeonatos' }))
      .toHaveAttribute('href', '/torneos');
    expect(screen.getByRole('link', { name: 'Rankings' }))
      .toHaveAttribute('href', '/rankings');

    await user.click(learnButton);
    expect(competitionButton).toHaveAttribute('aria-expanded', 'false');
    expect(learnButton).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('link', { name: 'Aprende a jugar' }))
      .toHaveAttribute('href', '/aprende-a-jugar');
    expect(screen.getByRole('link', { name: 'Manual y reglas' }))
      .toHaveAttribute('href', '/aprende-a-jugar/manual');
    expect(screen.getByRole('link', { name: 'Escuela de Galotxas' }))
      .toHaveAttribute('href', '/escuela');

    await user.click(clubButton);
    expect(learnButton).toHaveAttribute('aria-expanded', 'false');
    expect(clubButton).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('link', { name: 'Quiénes somos' }))
      .toHaveAttribute('href', '/club/quienes-somos');
    expect(screen.getByRole('link', { name: 'Contacto' }))
      .toHaveAttribute('href', '/club/contacto');
    expect(screen.getByRole('link', { name: 'Federarse' }))
      .toHaveAttribute('href', '/club/federarse');
    expect(screen.getByRole('link', { name: 'Documentos' }))
      .toHaveAttribute('href', '/club/documentos');
  });

  it('supports native keyboard activation for disclosure buttons', async () => {
    const user = userEvent.setup();
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });
    const learnButton = screen.getByRole('button', { name: 'Aprende' });

    learnButton.focus();
    await user.keyboard('{Enter}');
    expect(learnButton).toHaveAttribute('aria-expanded', 'true');
    await user.keyboard(' ');
    expect(learnButton).toHaveAttribute('aria-expanded', 'false');
  });

  it('closes a disclosure with Escape and restores focus to its trigger', async () => {
    const user = userEvent.setup();
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });
    const learnButton = screen.getByRole('button', { name: 'Aprende' });

    await user.click(learnButton);
    screen.getByRole('link', { name: 'Manual y reglas' }).focus();
    await user.keyboard('{Escape}');

    expect(learnButton).toHaveAttribute('aria-expanded', 'false');
    expect(learnButton).toHaveFocus();
  });

  it('closes disclosures when clicking outside the header', async () => {
    const user = userEvent.setup();
    renderWithProviders(
      <>
        <Navbar />
        <button type="button">Fuera</button>
      </>,
      { authValue: anonymousAuth },
    );

    await user.click(screen.getByRole('button', { name: 'Club' }));
    await user.click(screen.getByRole('button', { name: 'Fuera' }));

    expect(screen.getByRole('button', { name: 'Club' })).toHaveAttribute('aria-expanded', 'false');
  });

  it('closes every menu after selecting a nested destination', async () => {
    const user = userEvent.setup();
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });

    await openMainMenu(user);
    await user.click(screen.getByRole('button', { name: 'Aprende' }));
    await user.click(screen.getByRole('link', { name: 'Escuela de Galotxas' }));

    expect(screen.getByRole('button', { name: 'Abrir menú de navegación' }))
      .toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByRole('button', { name: 'Aprende' }))
      .toHaveAttribute('aria-expanded', 'false');
  });

  it('closing the main menu also closes its open disclosure', async () => {
    const user = userEvent.setup();
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });

    await openMainMenu(user);
    await user.click(screen.getByRole('button', { name: 'Club' }));
    await user.click(screen.getByRole('button', { name: 'Cerrar menú de navegación' }));
    await openMainMenu(user);

    expect(screen.getByRole('button', { name: 'Club' })).toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByRole('link', { name: 'Quiénes somos', hidden: true })).not.toBeVisible();
  });

  it('Escape closes a disclosure before the main menu and restores each trigger focus', async () => {
    const user = userEvent.setup();
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });

    await openMainMenu(user);
    const learnButton = screen.getByRole('button', { name: 'Aprende' });
    await user.click(learnButton);
    await user.keyboard('{Escape}');
    expect(learnButton).toHaveFocus();
    expect(screen.getByRole('button', { name: 'Cerrar menú de navegación' }))
      .toHaveAttribute('aria-expanded', 'true');

    await user.keyboard('{Escape}');
    expect(screen.getByRole('button', { name: 'Abrir menú de navegación' })).toHaveFocus();
  });

  it('closes the menu when the location changes programmatically', async () => {
    const user = userEvent.setup();
    renderWithProviders(
      <>
        <Navbar />
        <LocationChangeControl />
      </>,
      { authValue: anonymousAuth },
    );

    await openMainMenu(user);
    await user.click(screen.getByRole('button', { name: 'Aprende' }));
    await user.click(screen.getByRole('button', { name: 'Cambiar ubicación' }));

    expect(screen.getByRole('button', { name: 'Abrir menú de navegación' }))
      .toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByRole('button', { name: 'Aprende' })).toHaveAttribute('aria-expanded', 'false');
  });

  it('keeps identity, Mi Panel and logout in the authenticated account area', async () => {
    const user = userEvent.setup();
    const logout = vi.fn();

    renderWithProviders(<Navbar />, {
      authValue: {
        user: { name: 'Robert' },
        isAuthenticated: true,
        logout,
      },
    });

    const editorialNavigation = screen.getByRole('list', { name: 'Navegación editorial' });
    const accountArea = screen.getByRole('group', { name: 'Cuenta' });

    expect(within(editorialNavigation).queryByRole('link', { name: 'Mi Panel' }))
      .not.toBeInTheDocument();
    expect(within(accountArea).getByText(/Hola,/)).toHaveTextContent('Robert');
    expect(within(accountArea).getByRole('link', { name: 'Mi Panel' }))
      .toHaveAttribute('href', '/player');
    expect(within(accountArea).queryByRole('link', { name: 'Iniciar sesión' }))
      .not.toBeInTheDocument();

    await user.click(within(accountArea).getByRole('button', { name: 'Salir' }));
    expect(logout).toHaveBeenCalledOnce();
  });

  it.each([
    ['/', 'Inicio', 'link', 'page'],
    ['/competicion', 'Competición', 'button', null],
    ['/torneos/12', 'Competición', 'button', null],
    ['/categories/8/standings', 'Competición', 'button', null],
    ['/matches/3', 'Competición', 'button', null],
    ['/rankings', 'Competición', 'button', null],
    ['/noticias', 'Noticias', 'link', 'page'],
    ['/noticias/cronica-final', 'Noticias', 'link', null],
    ['/aprende-a-jugar', 'Aprende', 'button', null],
    ['/aprende-a-jugar/manual/reglamento/el-saque', 'Aprende', 'button', null],
    ['/escuela', 'Aprende', 'button', null],
    ['/club/quienes-somos', 'Club', 'button', null],
    ['/club/contacto', 'Club', 'button', null],
  ])('marks the correct first-level branch at %s', (route, name, role, current) => {
    renderWithProviders(<Navbar />, { route, authValue: anonymousAuth });
    const activeControl = screen.getByRole(role, { name });

    expect(activeControl).toHaveClass(styles.navItemActive);
    if (current) {
      expect(activeControl).toHaveAttribute('aria-current', current);
    } else {
      expect(activeControl).not.toHaveAttribute('aria-current');
    }
  });

  it('sets aria-current page only on an exact child destination', () => {
    renderWithProviders(<Navbar />, {
      route: '/aprende-a-jugar/manual',
      authValue: anonymousAuth,
    });

    expect(screen.getByRole('link', { name: 'Manual y reglas', hidden: true }))
      .toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('button', { name: 'Aprende' })).not.toHaveAttribute('aria-current');
  });

  it('sets current only on exact Competition children and not on detail routes', () => {
    const { unmount } = renderWithProviders(<Navbar />, {
      route: '/rankings',
      authValue: anonymousAuth,
    });

    expect(screen.getByRole('link', { name: 'Rankings', hidden: true }))
      .toHaveAttribute('aria-current', 'page');
    unmount();

    renderWithProviders(<Navbar />, {
      route: '/torneos/12',
      authValue: anonymousAuth,
    });
    expect(screen.getByRole('button', { name: 'Competición' })).toHaveClass(styles.navItemActive);
    expect(screen.getByRole('link', { name: 'Campeonatos', hidden: true }))
      .not.toHaveAttribute('aria-current');
    expect(screen.getByRole('link', { name: 'Campeonatos', hidden: true }))
      .not.toHaveClass(styles.disclosureLinkActive);
  });

  it('does not activate public navigation on CMS legacy or account routes', () => {
    const { rerender } = renderWithProviders(<Navbar />, {
      route: '/contenidos/nosotros',
      authValue: anonymousAuth,
    });
    const editorialNavigation = screen.getByRole('list', { name: 'Navegación editorial' });

    expect(within(editorialNavigation).queryAllByRole('link', { current: true, hidden: true }))
      .toHaveLength(0);
    expect(within(editorialNavigation).getAllByRole('link', { hidden: true }).every(
      (link) => !link.classList.contains(styles.navItemActive),
    )).toBe(true);

    rerender(<div />);
  });

  it('renders an assigned CMS link after structural Club links and closes menus on navigation', async () => {
    useCmsNavigation.mockReturnValue([
      { slot: 'club', label: 'Historia', url: '/contenidos/historia', sort_order: 10 },
    ]);
    const user = userEvent.setup();
    renderWithProviders(<Navbar />, { authValue: anonymousAuth });

    await openMainMenu(user);
    await user.click(screen.getByRole('button', { name: 'Club' }));
    const clubPanel = screen.getByRole('button', { name: 'Club' })
      .getAttribute('aria-controls');
    const clubLinks = within(document.getElementById(clubPanel)).getAllByRole('link');

    expect(clubLinks.map((link) => link.textContent)).toEqual([
      'Quiénes somos',
      'Contacto',
      'Federarse',
      'Documentos',
      'Historia',
    ]);
    expect(clubLinks[4]).toHaveAttribute('href', '/contenidos/historia');

    await user.click(clubLinks[4]);
    expect(screen.getByRole('button', { name: 'Abrir menú de navegación' }))
      .toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByRole('button', { name: 'Club' })).toHaveAttribute('aria-expanded', 'false');
  });

  it('marks Club and the exact CMS destination active but ignores unassigned CMS routes', () => {
    useCmsNavigation.mockReturnValue([
      { slot: 'club', label: 'Historia', url: '/contenidos/historia', sort_order: 10 },
    ]);

    const assigned = renderWithProviders(<Navbar />, {
      route: '/contenidos/historia',
      authValue: anonymousAuth,
    });

    expect(screen.getByRole('button', { name: 'Club' })).toHaveClass(styles.navItemActive);
    expect(screen.getByRole('link', { name: 'Historia', hidden: true }))
      .toHaveAttribute('aria-current', 'page');
    assigned.unmount();

    renderWithProviders(<Navbar />, {
      route: '/contenidos/no-asignada',
      authValue: anonymousAuth,
    });

    expect(screen.getByRole('button', { name: 'Club' })).not.toHaveClass(styles.navItemActive);
    expect(screen.queryByRole('link', { name: 'Historia', hidden: true })).toBeInTheDocument();
  });
  describe('account area and session restoration', () => {
    const accountArea = () => screen.getByRole('group', { name: 'Cuenta' });
    const player = { id: 3, name: 'Jugadora' };

    it('renders public navigation at once and a neutral account placeholder while restoring', () => {
      renderWithProviders(<Navbar />, {
        authValue: { ...anonymousAuth, authStatus: 'restoring' },
      });

      expect(screen.getByRole('list', { name: 'Navegación editorial' })).toBeInTheDocument();
      expect(within(accountArea()).queryByRole('link', { name: 'Iniciar sesión' })).not.toBeInTheDocument();
      expect(within(accountArea()).queryByRole('button')).not.toBeInTheDocument();
    });

    it('offers a retry instead of the anonymous link when the restore failed', async () => {
      const retrySessionRestore = vi.fn();
      renderWithProviders(<Navbar />, {
        authValue: { ...anonymousAuth, authStatus: 'failed', retrySessionRestore },
      });

      expect(within(accountArea()).queryByRole('link', { name: 'Iniciar sesión' })).not.toBeInTheDocument();
      await userEvent.click(within(accountArea()).getByRole('button', { name: 'Reintentar sesión' }));

      expect(retrySessionRestore).toHaveBeenCalledOnce();
    });

    it('keeps the account UI authenticated and shows an accessible error when logout is not confirmed', async () => {
      const logout = vi.fn().mockResolvedValueOnce(false).mockResolvedValueOnce(true);
      renderWithProviders(<Navbar />, {
        authValue: { user: player, isAuthenticated: true, authStatus: 'authenticated', logout },
      });

      await userEvent.click(within(accountArea()).getByRole('button', { name: 'Salir' }));

      expect(await screen.findByRole('alert'))
        .toHaveTextContent('No se ha podido cerrar la sesión. Inténtalo de nuevo.');
      expect(within(accountArea()).getByRole('link', { name: 'Mi Panel' })).toBeInTheDocument();

      await userEvent.click(within(accountArea()).getByRole('button', { name: 'Salir' }));

      expect(logout).toHaveBeenCalledTimes(2);
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
  });
});

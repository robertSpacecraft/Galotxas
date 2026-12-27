import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Link, MemoryRouter, useLocation } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { meService } from '../api/me';
import { matchesService } from '../api/matches';
import { accountProfileNotice } from '../features/legal/formNoticeRepository';
import { useAuth } from '../hooks/useAuth';
import ProtectedRoute from '../components/ProtectedRoute';
import Dashboard from './Dashboard';

vi.mock('../hooks/useAuth', () => ({
  useAuth: vi.fn(),
}));

vi.mock('../api/me', () => ({
  meService: {
    getRegistrations: vi.fn(),
    getMatches: vi.fn(),
    getCalendar: vi.fn(),
    getRankings: vi.fn(),
  },
}));

vi.mock('../api/matches', () => ({
  matchesService: {
    getPendingActions: vi.fn(),
  },
}));

const playerUser = {
  name: 'Player',
  lastname: 'E2E',
  email: 'player@example.test',
  role: 'user',
  profile_photo: null,
  profile_declaration_required: false,
  player: {
    nickname: 'Pilotari',
    dni: null,
    gender: 'other',
    level: 3,
    dominant_hand: 'right',
    license_number: 'E2E-1',
    birth_date: '1990-01-01',
    notes: null,
    public_identity: {
      display_name: 'Pilotari',
      status: 'adult_alias',
    },
  },
};

const Location = () => <output aria-label="ruta">{useLocation().search}</output>;

const renderPlayerDashboard = (route = '/player') => {
  const refreshUser = vi.fn().mockResolvedValue(playerUser);
  const updatePlayerProfile = vi.fn().mockResolvedValue(playerUser.player);

  useAuth.mockReturnValue({
    user: playerUser,
    createPlayerProfile: vi.fn(),
    updatePlayerProfile,
    refreshUser,
    updateProfilePhoto: vi.fn(),
  });

  render(
    <MemoryRouter initialEntries={[route]}>
      <Dashboard />
      <Location />
      <Link to="/player?tab=inscripciones&inscripcion=8" state={{ fromNotification: true }}>Aviso</Link>
    </MemoryRouter>,
  );

  return { refreshUser, updatePlayerProfile };
};

describe('Dashboard', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    meService.getRegistrations.mockResolvedValue([]);
    meService.getMatches.mockResolvedValue([]);
    meService.getCalendar.mockResolvedValue([]);
    meService.getRankings.mockResolvedValue([]);
    matchesService.getPendingActions.mockResolvedValue([]);
  });

  it.each([
    ['2026-10-23T17:00:00+02:00', '23 oct 2026, 17:00', 'viernes, 23 de octubre de 2026'],
    ['2026-10-30T17:00:00+01:00', '30 oct 2026, 17:00', 'viernes, 30 de octubre de 2026'],
    ['2026-11-06T18:00:00+01:00', '6 nov 2026, 18:00', 'viernes, 6 de noviembre de 2026'],
  ])('shows Madrid time in Mis Partidos and Calendario: %s', async (scheduledDate, label, heading) => {
    const user = userEvent.setup();
    const match = { id: 42, scheduled_date: scheduledDate, status: 'scheduled' };
    meService.getMatches.mockResolvedValue([match]);
    meService.getCalendar.mockResolvedValue([{ date: scheduledDate.slice(0, 10), matches: [match] }]);
    renderPlayerDashboard();

    await user.click(screen.getByRole('tab', { name: 'Mis Partidos' }));
    expect(await screen.findByText(label)).toBeInTheDocument();
    expect(screen.getByText('Programado')).toBeInTheDocument();
    await user.click(screen.getByRole('tab', { name: 'Calendario' }));
    expect(await screen.findByText(label)).toBeInTheDocument();
    expect(screen.getByText('Programado')).toBeInTheDocument();
    expect(screen.getByText(heading)).toBeInTheDocument();
  });

  it('does not log again when AuthContext has already handled a failed initial refresh', async () => {
    const refreshUser = vi.fn().mockRejectedValue({ response: { status: 401 } });
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
    useAuth.mockReturnValue({
      user: {
        name: 'Player',
        lastname: 'E2E',
        email: 'player@example.test',
        role: 'user',
      },
      createPlayerProfile: vi.fn(),
      updatePlayerProfile: vi.fn(),
      refreshUser,
      updateProfilePhoto: vi.fn(),
    });

    render(
      <MemoryRouter>
        <Dashboard />
      </MemoryRouter>,
    );

    expect(screen.getByRole('heading', { name: 'Panel de Control', level: 1 })).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Foto de perfil', level: 3 })).toBeInTheDocument();
    await waitFor(() => expect(refreshUser).toHaveBeenCalledOnce());
    expect(consoleError).not.toHaveBeenCalled();
    consoleError.mockRestore();
  });

  it('requires DOB and keeps level optional when creating a player from an existing account', async () => {
    const user = userEvent.setup();
    const createPlayerProfile = vi.fn().mockResolvedValue({});
    useAuth.mockReturnValue({
      user: {
        name: 'Cuenta',
        lastname: 'Sin jugador',
        email: 'cuenta@example.test',
        role: 'user',
        profile_declaration_required: false,
        player: null,
      },
      createPlayerProfile,
      updatePlayerProfile: vi.fn(),
      refreshUser: vi.fn().mockResolvedValue({}),
      updateProfilePhoto: vi.fn(),
    });

    render(
      <MemoryRouter>
        <Dashboard />
      </MemoryRouter>,
    );

    await user.click(screen.getByRole('button', { name: 'Quiero ser jugador' }));
    const birthDate = screen.getByLabelText('Fecha de Nacimiento *');
    const level = screen.getByLabelText('Nivel de juego (1-10)');
    expect(birthDate).toBeRequired();
    expect(level).not.toBeRequired();

    await user.click(screen.getByRole('button', { name: 'Convertirme en Jugador' }));
    expect(createPlayerProfile).not.toHaveBeenCalled();

    await user.type(birthDate, '1990-01-01');
    const confirmation = screen.getByRole('checkbox', { name: /fecha de nacimiento indicada/i });
    expect(confirmation).toBeRequired();
    await user.click(confirmation);
    await user.click(screen.getByRole('button', { name: 'Convertirme en Jugador' }));

    await waitFor(() => expect(createPlayerProfile).toHaveBeenCalledWith({
      birth_date: '1990-01-01',
      birth_date_confirmed: true,
      profile_notice_id: accountProfileNotice.id,
      profile_notice_version: accountProfileNotice.version,
    }));
  });

  it('exposes five related tabs and selects Resumen initially', async () => {
    renderPlayerDashboard();

    expect(screen.getByRole('tablist', { name: 'Secciones de Mi Panel' }))
      .toBeInTheDocument();

    const tabs = screen.getAllByRole('tab');
    expect(tabs.map((tab) => tab.textContent)).toEqual([
      'Resumen',
      'Mis Inscripciones',
      'Mis Partidos',
      'Calendario',
      'Rankings',
    ]);

    const summaryTab = screen.getByRole('tab', { name: 'Resumen' });
    expect(summaryTab).toHaveAttribute('aria-selected', 'true');
    expect(summaryTab).toHaveAttribute('tabindex', '0');

    for (const tab of tabs.slice(1)) {
      expect(tab).toHaveAttribute('aria-selected', 'false');
      expect(tab).toHaveAttribute('tabindex', '-1');
    }

    const visiblePanel = screen.getByRole('tabpanel');
    expect(visiblePanel).toHaveAttribute('id', summaryTab.getAttribute('aria-controls'));
    expect(visiblePanel).toHaveAttribute('aria-labelledby', summaryTab.id);

    for (const tab of tabs) {
      expect(document.getElementById(tab.getAttribute('aria-controls'))).toBeInTheDocument();
    }

    expect(screen.getByRole('heading', { name: 'Datos de Usuario' })).toBeInTheDocument();
    await waitFor(() => expect(matchesService.getPendingActions).toHaveBeenCalledOnce());
  });

  it('moves focus with arrows and Home/End without activating or loading panels', async () => {
    const user = userEvent.setup();
    renderPlayerDashboard();

    const summaryTab = screen.getByRole('tab', { name: 'Resumen' });
    const registrationsTab = screen.getByRole('tab', { name: 'Mis Inscripciones' });
    const rankingsTab = screen.getByRole('tab', { name: 'Rankings' });

    summaryTab.focus();
    await user.keyboard('{ArrowRight}');
    expect(registrationsTab).toHaveFocus();
    expect(registrationsTab).toHaveAttribute('tabindex', '0');
    expect(summaryTab).toHaveAttribute('aria-selected', 'true');
    expect(meService.getRegistrations).not.toHaveBeenCalled();

    await user.keyboard('{ArrowLeft}');
    expect(summaryTab).toHaveFocus();
    await user.keyboard('{ArrowLeft}');
    expect(rankingsTab).toHaveFocus();
    expect(summaryTab).toHaveAttribute('aria-selected', 'true');
    expect(meService.getRankings).not.toHaveBeenCalled();

    await user.keyboard('{Home}');
    expect(summaryTab).toHaveFocus();
    await user.keyboard('{End}');
    expect(rankingsTab).toHaveFocus();
    expect(summaryTab).toHaveAttribute('aria-selected', 'true');
    expect(meService.getRankings).not.toHaveBeenCalled();
  });

  it('activates tabs with click, Enter and Space while preserving lazy loading', async () => {
    const user = userEvent.setup();
    renderPlayerDashboard();

    const registrationsTab = screen.getByRole('tab', { name: 'Mis Inscripciones' });
    await user.click(registrationsTab);
    expect(registrationsTab).toHaveAttribute('aria-selected', 'true');
    await waitFor(() => expect(meService.getRegistrations).toHaveBeenCalledOnce());
    expect(await screen.findByText('Aún no te has inscrito a ningún torneo.')).toBeInTheDocument();

    const matchesTab = screen.getByRole('tab', { name: 'Mis Partidos' });
    matchesTab.focus();
    await user.keyboard('{Enter}');
    expect(matchesTab).toHaveAttribute('aria-selected', 'true');
    await waitFor(() => expect(meService.getMatches).toHaveBeenCalledOnce());
    expect(await screen.findByText('No tienes partidos registrados todavía.')).toBeInTheDocument();

    const calendarTab = screen.getByRole('tab', { name: 'Calendario' });
    calendarTab.focus();
    await user.keyboard(' ');
    expect(calendarTab).toHaveAttribute('aria-selected', 'true');
    await waitFor(() => expect(meService.getCalendar).toHaveBeenCalledOnce());
    expect(await screen.findByText('No tienes eventos próximos en el calendario.')).toBeInTheDocument();

    const rankingsTab = screen.getByRole('tab', { name: 'Rankings' });
    await user.click(rankingsTab);
    expect(rankingsTab).toHaveAttribute('aria-selected', 'true');
    await waitFor(() => expect(meService.getRankings).toHaveBeenCalledOnce());
    expect(await screen.findByText(/No tienes datos de ranking registrados/)).toBeInTheDocument();
  });

  it('opens the tab requested in the URL and ignores unknown ones', async () => {
    renderPlayerDashboard('/player?tab=calendario');
    expect(screen.getByRole('tab', { name: 'Calendario' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByRole('tab', { name: 'Calendario' })).toHaveAttribute('tabindex', '0');
    await waitFor(() => expect(meService.getCalendar).toHaveBeenCalledOnce());
    cleanup();

    renderPlayerDashboard('/player?tab=admin');
    expect(screen.getByRole('tab', { name: 'Resumen' })).toHaveAttribute('aria-selected', 'true');
  });

  it('reloads and highlights the registration of a notification even if it was already shown', async () => {
    const user = userEvent.setup();
    const registration = (status) => [
      { id: 8, championship_id: 3, status, championship: { name: 'Liga' } },
      { id: 9, championship_id: 4, status: 'pending', championship: { name: 'Copa' } },
    ];
    meService.getRegistrations.mockResolvedValueOnce(registration('pending')).mockResolvedValueOnce(registration('approved'));
    renderPlayerDashboard();
    await user.click(screen.getByRole('tab', { name: 'Mis Inscripciones' }));
    expect(await screen.findAllByText('Pendiente')).toHaveLength(2);
    expect(screen.getByRole('status', { name: 'ruta' })).toHaveTextContent('?tab=inscripciones');

    await user.click(screen.getByRole('link', { name: 'Aviso' }));
    const badge = await screen.findByText('Aprobada');
    expect(badge.closest('[aria-current="true"]')).toHaveTextContent('Liga');
    expect(document.querySelectorAll('[role="tabpanel"] [aria-current="true"]')).toHaveLength(1);
    expect(meService.getRegistrations).toHaveBeenCalledTimes(2);
  });

  it('keeps loading, empty and error states available inside the active panel', async () => {
    const user = userEvent.setup();
    let resolveRegistrations;
    meService.getRegistrations.mockImplementation(() => new Promise((resolve) => {
      resolveRegistrations = resolve;
    }));
    meService.getMatches.mockRejectedValue(new Error('Unavailable'));

    renderPlayerDashboard();

    await user.click(screen.getByRole('tab', { name: 'Mis Inscripciones' }));
    expect(await screen.findByText('Cargando inscripciones...')).toBeInTheDocument();
    resolveRegistrations([]);
    expect(await screen.findByText('Aún no te has inscrito a ningún torneo.')).toBeInTheDocument();

    await user.click(screen.getByRole('tab', { name: 'Mis Partidos' }));
    expect(await screen.findByText('No se pudieron cargar tus partidos en este momento.'))
      .toBeInTheDocument();
  });

  it('wires accessible profile editing to AuthContext without exposing read-only account fields', async () => {
    const user = userEvent.setup();
    const { updatePlayerProfile } = renderPlayerDashboard();

    expect(screen.getByText(/Se muestra tu apodo deportivo/).closest('div')).toHaveTextContent('Pilotari');
    await user.click(screen.getByRole('button', { name: 'Editar perfil' }));
    await user.clear(screen.getByLabelText('Número de licencia'));
    await user.type(screen.getByLabelText('Número de licencia'), 'LIC-NEW');
    expect(screen.queryByLabelText('Correo Electrónico')).not.toBeInTheDocument();
    expect(screen.queryByLabelText('DNI / NIE')).not.toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: /declaro que los datos facilitados son exactos y veraces/i }))
      .not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Guardar' }));

    await waitFor(() => expect(updatePlayerProfile).toHaveBeenCalledWith({
      nickname: 'Pilotari',
      dominant_hand: 'right',
      license_number: 'LIC-NEW',
      birth_date: '1990-01-01',
    }));
  });

  it('does not carry data or forms from one account to another', async () => {
    const user = userEvent.setup();
    const signAs = (id, nickname) => useAuth.mockReturnValue({
      user: { ...playerUser, id, player: { ...playerUser.player, nickname } },
      isAuthenticated: true,
      authStatus: 'authenticated',
      refreshUser: vi.fn().mockResolvedValue(null),
      updatePlayerProfile: vi.fn(),
      updateProfilePhoto: vi.fn(),
      createPlayerProfile: vi.fn(),
    });
    const tree = () => <MemoryRouter initialEntries={['/player?tab=inscripciones']}><ProtectedRoute><Dashboard /></ProtectedRoute></MemoryRouter>;
    const registration = (id, name) => [{ id, championship_id: id, status: 'pending', championship: { name } }];
    let resolveLate;
    meService.getRegistrations.mockResolvedValueOnce(registration(1, 'Liga de la primera'));
    meService.getMatches.mockReturnValueOnce(new Promise((resolve) => { resolveLate = resolve; }));
    signAs(1, 'Primera');
    const { rerender } = render(tree());
    expect(await screen.findByText('Liga de la primera')).toBeInTheDocument();
    await user.click(screen.getByRole('tab', { name: 'Mis Partidos' }));

    meService.getRegistrations.mockResolvedValueOnce(registration(2, 'Liga de la segunda'));
    meService.getMatches.mockResolvedValue([]);
    signAs(2, 'Segunda');
    rerender(tree());
    await act(async () => resolveLate([{ id: 5, status: 'scheduled', round: { category: { name: 'Categoría de la primera' } } }]));
    expect(await screen.findByRole('tab', { name: 'Mis Partidos', selected: true })).toBeInTheDocument();
    expect(meService.getMatches).toHaveBeenCalledTimes(2);
    expect(screen.queryByText(/de la primera/)).not.toBeInTheDocument();

    await user.click(screen.getByRole('tab', { name: 'Mis Inscripciones' }));
    expect(await screen.findByText('Liga de la segunda')).toBeInTheDocument();
    expect(screen.queryByText(/de la primera/)).not.toBeInTheDocument();
  });
});

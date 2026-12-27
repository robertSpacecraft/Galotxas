import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { matchesService } from '../api/matches';
import { AuthContext } from '../context/authContext';
import { SeoProvider } from '../seo/SeoProvider';
import { installDialogPolyfill } from '../test/dialog';
import { renderWithProviders } from '../test/renderWithProviders';
import MatchDetails from './MatchDetails';

vi.mock('../api/matches', () => ({
  matchesService: {
    getMatch: vi.fn(),
    getWorkflow: vi.fn(),
    submitResult: vi.fn(),
  },
}));

installDialogPolyfill();

describe('MatchDetails', () => {
  beforeEach(() => {
    Object.values(matchesService).forEach((method) => method.mockReset());
  });

  it('exposes exactly one coherent main heading', async () => {
    matchesService.getMatch.mockResolvedValue({
      id: 18,
      status: 'scheduled',
      scheduled_date: '2026-07-14T18:00:00Z',
      home_score: null,
      away_score: null,
      home_entry: { entry_type: 'player', public_display_name: 'Local RC' },
      away_entry: { entry_type: 'player', public_display_name: 'Visitante RC' },
      venue: { name: 'Pista RC' },
      round: {
        name: 'Jornada RC',
        category: {
          id: 4,
          name: 'Categoría RC',
          championship: { name: 'Campeonato RC' },
        },
      },
    });

    renderWithProviders(<MatchDetails />, {
      route: '/matches/18',
      routePath: '/matches/:matchId',
      authValue: { isAuthenticated: false },
    });

    expect(await screen.findByRole('heading', {
      name: 'Partido: Local RC contra Visitante RC',
      level: 1,
    })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(screen.getByRole('link', { name: '← Volver al calendario de la categoría' }))
      .toHaveAttribute('href', '/categories/4/schedule');
  });

  it('keeps an archived match available without prompting for result actions', async () => {
    matchesService.getMatch.mockResolvedValue({
      id: 18,
      status: 'postponed',
      home_entry: { entry_type: 'player', public_display_name: 'Local RC' },
      away_entry: { entry_type: 'player', public_display_name: 'Visitante RC' },
      round: { name: 'Jornada RC', category: { id: 4, name: 'Histórica', archived_at: '2026-12-15T08:00:00Z' } },
    });

    renderWithProviders(<MatchDetails />, {
      route: '/matches/18',
      routePath: '/matches/:matchId',
      authValue: { isAuthenticated: false },
    });

    expect(await screen.findByText(/Archivada/)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Iniciar sesión' })).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: '← Volver al calendario de la categoría' }))
      .toHaveAttribute('href', '/categories/4/schedule');
  });

  it('shows a League withdrawal closure with both rivals, no score and no result prompt', async () => {
    matchesService.getMatch.mockResolvedValue({
      id: 19,
      status: 'cancelled',
      home_score: null,
      away_score: null,
      scheduled_date: '2027-05-15T10:00:00+02:00',
      league_withdrawal: { outcome: 'not_played', withdrawn_side: 'away', upcoming: true },
      home_entry: { entry_type: 'team', public_display_name: 'Pareja Roja' },
      away_entry: { entry_type: 'team', public_display_name: 'Pareja Blava', withdrawn: true },
      round: { name: 'Jornada 4', category: { id: 4, name: 'Primera', archived_at: null } },
    });

    renderWithProviders(<MatchDetails />, {
      route: '/matches/19',
      routePath: '/matches/:matchId',
      authValue: { isAuthenticated: false },
    });

    expect(await screen.findByText('No se disputará · Retirada de Pareja Blava')).toBeInTheDocument();
    expect(screen.getByText('Fecha prevista')).toBeInTheDocument();
    expect(screen.queryByText('Fecha reservada')).not.toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 1, name: 'Partido: Pareja Roja contra Pareja Blava · Retirado' })).toBeInTheDocument();
    expect(screen.queryByText('vs')).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Iniciar sesión' })).not.toBeInTheDocument();
  });

  it.each([
    ['scheduled', true, 'Fecha reservada'],
    ['postponed', false, 'Fecha'],
    ['cancelled', false, 'Fecha'],
  ])('labels the kept date of a resolved %s Cup fixture from the accredited reservation', async (status, reserved, label) => {
    matchesService.getMatch.mockResolvedValue({
      id: 21,
      status,
      home_score: null,
      away_score: null,
      scheduled_date: '2027-01-01T10:00:00+01:00',
      cup_sporting_state: { outcome: 'walkover', playable: false, winning_side: 'home', venue_reserved: reserved },
      home_entry: { entry_type: 'player', public_display_name: 'Local Copa' },
      away_entry: { entry_type: 'player', public_display_name: 'Visitante Copa' },
      round: { name: 'Semifinal', category: { id: 4, name: 'Primera', archived_at: null } },
    });

    renderWithProviders(<MatchDetails />, {
      route: '/matches/21',
      routePath: '/matches/:matchId',
      authValue: { isAuthenticated: false },
    });

    expect(await screen.findByText(/Resuelto por retirada/)).toBeInTheDocument();
    expect(screen.getByText(label)).toBeInTheDocument();
    if (!reserved) {
      expect(screen.queryByText('Fecha reservada')).not.toBeInTheDocument();
    }
  });

  it('allows a failed direct access to retry or return to Campeonatos', async () => {
    const user = userEvent.setup();
    matchesService.getMatch
      .mockRejectedValueOnce(new Error('Unavailable'))
      .mockResolvedValueOnce({
        id: 18,
        status: 'scheduled',
        home_entry: { entry_type: 'player', public_display_name: 'Local RC' },
        away_entry: { entry_type: 'player', public_display_name: 'Visitante RC' },
      });

    renderWithProviders(<MatchDetails />, {
      route: '/matches/18',
      routePath: '/matches/:matchId',
      authValue: { isAuthenticated: false },
    });

    expect(await screen.findByRole('alert')).toHaveTextContent('No se ha podido cargar el partido.');
    expect(screen.getByRole('link', { name: '← Volver a Campeonatos' }))
      .toHaveAttribute('href', '/torneos');
    await user.click(screen.getByRole('button', { name: 'Reintentar' }));
    expect(await screen.findByRole('heading', { name: 'Partido: Local RC contra Visitante RC' }))
      .toBeInTheDocument();
  });

  describe('partidos de categorías no públicas (A4)', () => {
    const notFound = { response: { status: 404, data: { message: 'Recurso no encontrado.' } } };
    const matchData = {
      id: 18,
      status: 'scheduled',
      home_score: null,
      away_score: null,
      home_entry: { entry_type: 'player', public_display_name: 'Local Privado', player: { id: 1, nickname: 'Local Privado' } },
      away_entry: { entry_type: 'player', public_display_name: 'Visitante Privado', player: { id: 2, nickname: 'Visitante Privado' } },
      round: { name: 'Jornada', category: { id: 4, name: 'Categoría Privada', archived_at: null, championship: { name: 'Liga Privada' } } },
    };
    const workflow = { match_status: 'scheduled', participates: true, can_report: true, can_dispute: false, blocked_reason: null };
    const participant = { user: { id: 1 }, isAuthenticated: true, authStatus: 'authenticated' };
    const anonymous = { user: null, isAuthenticated: false, authStatus: 'anonymous' };
    const heading = { name: 'Partido: Local Privado contra Visitante Privado', level: 1 };
    const tree = (auth) => (
      <AuthContext.Provider value={auth}>
        <MemoryRouter initialEntries={['/matches/18']}>
          <SeoProvider>
            <Routes><Route path="/matches/:matchId" element={<MatchDetails />} /></Routes>
          </SeoProvider>
        </MemoryRouter>
      </AuthContext.Provider>
    );

    it('espera a la sesión y muestra al participante su partido con las acciones autorizadas', async () => {
      const user = userEvent.setup();
      matchesService.getMatch.mockRejectedValue(notFound);
      matchesService.getWorkflow.mockResolvedValue({ match: matchData, workflow });
      matchesService.submitResult.mockResolvedValue({ message: 'ok' });
      const { rerender } = render(tree({ ...anonymous, authStatus: 'restoring' }));
      expect(screen.getByRole('status')).toHaveTextContent('Cargando partido');
      expect(matchesService.getMatch).not.toHaveBeenCalled();

      rerender(tree(participant));
      expect(await screen.findByRole('heading', heading)).toBeInTheDocument();
      expect(screen.getByRole('link', { name: '← Volver a Mis Partidos' })).toHaveAttribute('href', '/player?tab=partidos');
      // Nada del partido llega a los metadatos.
      const { head } = document;
      expect(document.title).not.toMatch(/Privad/);
      expect([...head.querySelectorAll('meta, script[type="application/ld+json"]')].map((node) => node.outerHTML).join('')).not.toMatch(/Privad/);

      await user.type(await screen.findByRole('spinbutton', { name: 'Local Privado' }), '10');
      await user.type(screen.getByRole('spinbutton', { name: 'Visitante Privado' }), '7');
      await user.click(screen.getByRole('button', { name: 'Enviar resultado' }));
      await user.click(screen.getByRole('button', { name: 'Confirmar resultado' }));
      expect(matchesService.submitResult).toHaveBeenCalledWith('18', { home_score: 10, away_score: 7, comment: null, confirmed: true });
    });

    it('mantiene el 404 para quien no participa y no consulta el workflow sin sesión', async () => {
      matchesService.getMatch.mockRejectedValue(notFound);
      matchesService.getWorkflow.mockRejectedValue(notFound);
      const { rerender } = render(tree(participant));
      expect(await screen.findByRole('alert')).toHaveTextContent('Recurso no encontrado.');
      expect(screen.getByRole('link', { name: '← Volver a Campeonatos' })).toHaveAttribute('href', '/torneos');
      expect(matchesService.getWorkflow).toHaveBeenCalledOnce();

      rerender(tree(anonymous));
      expect(await screen.findByRole('alert')).toHaveTextContent('Recurso no encontrado.');
      expect(matchesService.getWorkflow).toHaveBeenCalledOnce();
    });

    it('no recurre al acceso privado si el detalle público falla por otro motivo', async () => {
      matchesService.getMatch.mockRejectedValue({ response: { status: 500 } });
      render(tree(participant));
      expect(await screen.findByRole('alert')).toBeInTheDocument();
      expect(matchesService.getWorkflow).not.toHaveBeenCalled();
    });

    it('un participante conserva el recorrido público en un partido público', async () => {
      matchesService.getMatch.mockResolvedValue(matchData);
      matchesService.getWorkflow.mockResolvedValue({ match: matchData, workflow });
      render(tree(participant));
      expect(await screen.findByRole('button', { name: 'Enviar resultado' })).toBeInTheDocument();
      expect(screen.getByRole('link', { name: '← Volver al calendario de la categoría' })).toHaveAttribute('href', '/categories/4/schedule');
      expect(matchesService.getWorkflow).toHaveBeenCalledOnce();
    });

    it.each([['cerrar sesión', anonymous], ['cambiar de cuenta', { ...participant, user: { id: 2 } }]])(
      'al %s descarta el partido y las respuestas tardías', async (_, next) => {
        matchesService.getMatch.mockRejectedValue(notFound);
        matchesService.getWorkflow.mockResolvedValue({ match: matchData, workflow });
        const shown = render(tree(participant));
        expect(await screen.findByRole('heading', heading)).toBeInTheDocument();
        await screen.findByRole('button', { name: 'Enviar resultado' });
        matchesService.getWorkflow.mockRejectedValue(notFound);
        shown.rerender(tree(next));
        expect(screen.queryByText(/Privad/)).not.toBeInTheDocument();
        expect(await screen.findByRole('alert')).toBeInTheDocument();
        shown.unmount();

        let resolveLate;
        matchesService.getWorkflow.mockReturnValueOnce(new Promise((resolve) => { resolveLate = resolve; }));
        matchesService.getWorkflow.mockClear();
        const { rerender } = render(tree(participant));
        await vi.waitFor(() => expect(matchesService.getWorkflow).toHaveBeenCalledOnce());
        rerender(tree(next));
        await act(async () => resolveLate({ match: matchData, workflow }));
        expect(screen.queryByText(/Privad/)).not.toBeInTheDocument();
      },
    );
  });
});

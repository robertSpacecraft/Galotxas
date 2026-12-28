import { act, render, screen, within } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { championshipsService } from '../../api/championships';
import { AuthContext } from '../../context/authContext';
import { SeoProvider } from '../../seo/SeoProvider';
import { renderWithProviders } from '../../test/renderWithProviders';
import { TournamentDetail } from './TournamentDetail';

vi.mock('../../api/championships', () => ({
  championshipsService: {
    getChampionship: vi.fn(),
    getChampionshipRanking: vi.fn(),
    getRegistrationStatus: vi.fn(),
    registerChampionship: vi.fn(),
  },
}));

const anonymousAuth = {
  user: null,
  isAuthenticated: false,
};

describe('TournamentDetail', () => {
  beforeEach(() => {
    championshipsService.getChampionship.mockReset();
    championshipsService.getChampionshipRanking.mockReset();
    championshipsService.getRegistrationStatus.mockReset();
  });

  it('renders valid dates and safe fallbacks without Unix epoch dates', async () => {
    championshipsService.getChampionship.mockResolvedValue({
      id: 9,
      name: 'Torneo RC',
      description: 'Torneo de endurecimiento.',
      type: 'singles',
      status: 'active',
      start_date: '2026-07-14',
      end_date: null,
      registration_status: 'closed',
      registration_starts_at: undefined,
      registration_ends_at: 'invalid-date',
      registration_is_open: false,
      season: { name: 'Temporada 2026' },
      categories: [],
    });
    championshipsService.getChampionshipRanking.mockResolvedValue([]);

    renderWithProviders(<TournamentDetail />, {
      route: '/torneos/9',
      routePath: '/torneos/:championshipId',
      authValue: anonymousAuth,
    });

    expect(await screen.findByRole('heading', { name: 'Torneo RC', level: 1 })).toBeInTheDocument();
    expect(screen.getByText('Desde 14/7/2026')).toBeInTheDocument();
    expect(screen.getByText('Sin fechas definidas')).toBeInTheDocument();
    expect(screen.getAllByText(/Sin fecha/)).toHaveLength(1);
    expect(screen.queryByText(/1970/)).not.toBeInTheDocument();
  });

  it('offers the existing detail, standings and schedule routes for each category', async () => {
    championshipsService.getChampionship.mockResolvedValue({
      id: 9,
      name: 'Torneo RC',
      description: 'Torneo de endurecimiento.',
      type: 'singles',
      status: 'active',
      start_date: '2026-07-14',
      end_date: '2026-07-20',
      registration_status: 'closed',
      registration_starts_at: null,
      registration_ends_at: null,
      registration_is_open: false,
      season: { name: 'Temporada 2026' },
      categories: [{
        id: 12,
        name: 'Individual absoluta',
        status: 'active',
        gender: 'mixed',
        level: 5,
      }],
    });
    championshipsService.getChampionshipRanking.mockResolvedValue([]);

    renderWithProviders(<TournamentDetail />, {
      route: '/torneos/9',
      routePath: '/torneos/:championshipId',
      authValue: anonymousAuth,
    });

    const actions = await screen.findByRole('navigation', { name: 'Opciones de Individual absoluta' });
    expect(actions).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Ver categoría' }))
      .toHaveAttribute('href', '/categories/12');
    expect(screen.getByRole('link', { name: 'Clasificación' }))
      .toHaveAttribute('href', '/categories/12/standings');
    expect(screen.getByRole('link', { name: 'Calendario y resultados' }))
      .toHaveAttribute('href', '/categories/12/schedule');
    expect(screen.getByText('Activa')).toBeInTheDocument();
    expect(screen.getByText('Mixta')).toBeInTheDocument();
    expect(screen.getByText('Nivel 5')).toBeInTheDocument();
  });

  it('renders the championship cover and only each nested category own cover', async () => {
    championshipsService.getChampionship.mockResolvedValue({
      id: 9,
      image: { url: 'https://api.example.test/api/v1/championships/9/image' },
      name: 'Torneo RC',
      type: 'singles',
      status: 'active',
      registration_status: 'closed',
      registration_is_open: false,
      season: { name: 'Temporada 2026' },
      categories: [
        {
          id: 12,
          image: { url: 'https://api.example.test/api/v1/categories/12/image' },
          name: 'Con portada',
          status: 'active',
          gender: 'mixed',
          level: 5,
        },
        {
          id: 13,
          image: null,
          name: 'Sin portada',
          status: 'active',
          gender: 'mixed',
          level: 6,
        },
      ],
    });
    championshipsService.getChampionshipRanking.mockResolvedValue([]);

    renderWithProviders(<TournamentDetail />, {
      route: '/torneos/9',
      routePath: '/torneos/:championshipId',
      authValue: anonymousAuth,
    });

    await screen.findByRole('heading', { name: 'Torneo RC', level: 1 });
    const categoryWithCover = screen.getByRole('heading', { name: 'Con portada' })
      .closest('article');
    const categoryWithoutCover = screen.getByRole('heading', { name: 'Sin portada' })
      .closest('article');
    expect(screen.getAllByRole('presentation').map((image) => image.src)).toEqual([
      'https://api.example.test/api/v1/championships/9/image',
      'https://api.example.test/api/v1/categories/12/image',
    ]);
    expect(within(categoryWithCover).getByRole('presentation'))
      .toHaveAttribute('src', 'https://api.example.test/api/v1/categories/12/image');
    expect(within(categoryWithoutCover).queryByRole('presentation')).not.toBeInTheDocument();
    expect(within(categoryWithoutCover).getByRole('link', { name: 'Ver categoría' }))
      .toHaveAttribute('href', '/categories/13');
  });

  it('keeps the championship usable when its independent ranking fails', async () => {
    championshipsService.getChampionship.mockResolvedValue({
      id: 9,
      name: 'Torneo RC',
      description: null,
      type: 'singles',
      status: 'active',
      registration_status: 'closed',
      registration_is_open: false,
      season: { name: 'Temporada 2026' },
      categories: [],
    });
    championshipsService.getChampionshipRanking.mockRejectedValue(new Error('Unavailable'));

    renderWithProviders(<TournamentDetail />, {
      route: '/torneos/9',
      routePath: '/torneos/:championshipId',
      authValue: anonymousAuth,
    });

    expect(await screen.findByRole('heading', { name: 'Torneo RC', level: 1 })).toBeInTheDocument();
    expect(screen.getByRole('alert')).toHaveTextContent(
      'No se ha podido cargar el ranking del campeonato.',
    );
    expect(screen.getByRole('heading', { name: 'Categorías' })).toBeInTheDocument();
  });

  it.each([
    ['cerrar sesión', { ...anonymousAuth }],
    ['cambiar de cuenta', { user: { id: 2, player: null }, isAuthenticated: true }],
  ])('al %s descarta la inscripción de la cuenta anterior y sus respuestas tardías', async (_, next) => {
    championshipsService.getChampionship.mockResolvedValue({
      id: 9, name: 'Torneo RC', type: 'singles', status: 'active', registration_status: 'open', registration_is_open: true, categories: [],
    });
    championshipsService.getChampionshipRanking.mockResolvedValue([]);
    const status = { request: { status: 'approved' } };
    let resolveLate;
    championshipsService.getRegistrationStatus
      .mockResolvedValueOnce(status)
      .mockReturnValueOnce(new Promise((resolve) => { resolveLate = resolve; }));
    const tree = (auth) => (
      <MemoryRouter initialEntries={['/torneos/9']}>
        <SeoProvider>
          <AuthContext.Provider value={auth}>
            <Routes><Route path="/torneos/:championshipId" element={<TournamentDetail />} /></Routes>
          </AuthContext.Provider>
        </SeoProvider>
      </MemoryRouter>
    );
    const first = (player) => ({ user: { id: 1, player }, isAuthenticated: true });
    const { rerender } = render(tree(first({ id: 7 })));
    expect(await screen.findByRole('heading', { name: 'Tu inscripción' })).toBeInTheDocument();
    rerender(tree(first({ id: 7, nickname: 'Nuevo' })));
    expect(championshipsService.getRegistrationStatus).toHaveBeenCalledTimes(2);

    rerender(tree(next));
    expect(screen.queryByRole('heading', { name: 'Tu inscripción' })).not.toBeInTheDocument();
    await act(async () => resolveLate(status));
    expect(screen.queryByRole('heading', { name: 'Tu inscripción' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Inscribirme' })).toBeEnabled();
    expect(championshipsService.getChampionship).toHaveBeenCalledOnce();
  });
});

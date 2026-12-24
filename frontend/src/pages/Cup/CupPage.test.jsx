import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { championshipsService } from '../../api/championships';
import { renderWithProviders } from '../../test/renderWithProviders';
import CupPage from './CupPage';

vi.mock('../../api/championships', () => ({
  championshipsService: {
    getCategory: vi.fn(),
    getCategorySchedule: vi.fn(),
    getCategoryOfficialResults: vi.fn(),
  },
}));

const category = {
  id: 12,
  image: { url: 'https://api.example.test/api/v1/categories/12/image' },
  name: 'Primera E2E',
  championship: { name: 'Trofeo E2E', season: { name: 'Temporada E2E' } },
};

const entry = (name) => ({ entry_type: 'player', public_display_name: name });

const cupMatch = (id, overrides = {}) => ({
  id,
  scheduled_date: null,
  status: 'scheduled',
  home_score: null,
  away_score: null,
  home_entry: entry(`Local ${id}`),
  away_entry: entry(`Visitante ${id}`),
  winner_entry: null,
  venue: null,
  ...overrides,
});

const cupRound = (id, stage, matches) => ({
  id,
  name: stage,
  type: 'cup',
  phase: 'cup',
  stage,
  matches,
});

const semifinalRound = (matches = [cupMatch(51), cupMatch(52)]) => (
  cupRound(31, 'semifinal', matches)
);

const renderCup = () => renderWithProviders(<CupPage />, {
  route: '/categories/12/cup',
  routePath: '/categories/:categoryId/cup',
});

describe('CupPage', () => {
  beforeEach(() => {
    championshipsService.getCategory.mockReset();
    championshipsService.getCategorySchedule.mockReset();
    championshipsService.getCategoryOfficialResults.mockReset();
    championshipsService.getCategoryOfficialResults.mockResolvedValue({
      league: null,
      cup: null,
    });
  });

  it('highlights the v2 champion with the four positions and the decisive withdrawal from the official projection', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([
      semifinalRound(),
      cupRound(32, 'final', [cupMatch(60, {
        status: 'validated',
        home_score: 10,
        away_score: 6,
        winner_entry: entry('Ganadora viva'),
      })]),
    ]);
    championshipsService.getCategoryOfficialResults.mockResolvedValue({
      league: null,
      cup: {
        version: 1,
        source_schema: 'cup-source-v2',
        champion: { entry_type: 'player', public_display_name: 'Primer clasificado' },
        positions: [
          { position: 1, public_display_name: 'Primer clasificado', source: 'played' },
          { position: 2, public_display_name: 'Segundo clasificado', source: 'played' },
          { position: 3, public_display_name: 'Tercer clasificado', source: 'walkover' },
          { position: 4, public_display_name: 'Cuarto clasificado', source: 'walkover' },
        ],
      },
    });

    renderCup();

    const highlight = within(await screen.findByRole('region', { name: 'Campeón de Copa' }));
    expect(highlight.getByText('Resultado oficial')).toBeInTheDocument();
    expect(highlight.getByText('Primer clasificado', { exact: true, selector: 'p' })).toBeInTheDocument();
    expect(highlight.queryByText('Ganadora viva')).not.toBeInTheDocument();
    const positions = within(highlight.getByRole('region', { name: 'Clasificación oficial de Copa' }));
    expect(positions.getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      'Campeón · Primer clasificado',
      'Subcampeón · Segundo clasificado',
      'Tercero · Tercer clasificado · Por retirada',
      'Cuarto · Cuarto clasificado · Por retirada',
    ]);
  });

  it('highlights a v2 champion decided by withdrawal without inventing a score', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([]);
    championshipsService.getCategoryOfficialResults.mockResolvedValue({
      league: null,
      cup: {
        version: 1,
        source_schema: 'cup-source-v2',
        champion: { entry_type: 'player', public_display_name: 'Campeona por retirada' },
        positions: [
          { position: 1, public_display_name: 'Campeona por retirada', source: 'walkover' },
          { position: 2, public_display_name: 'Finalista retirada', source: 'walkover' },
          { position: 3, public_display_name: 'Tercera', source: 'played' },
          { position: 4, public_display_name: 'Cuarta', source: 'played' },
        ],
      },
    });

    renderCup();

    const highlight = await screen.findByRole('region', { name: 'Campeón de Copa' });
    expect(within(highlight).getAllByRole('listitem')[0])
      .toHaveTextContent('Campeón · Campeona por retirada · Por retirada');
    expect(highlight).not.toHaveTextContent(/\d+\s*[-–]\s*\d+/);
  });

  it('removes the v2 highlight when the reopened Cup has no current official result', async () => {
    const finalRound = cupRound(32, 'final', [cupMatch(60, {
      status: 'validated', home_score: 10, away_score: 6, winner_entry: entry('Ganadora viva'),
    })]);
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([semifinalRound(), finalRound]);
    championshipsService.getCategoryOfficialResults.mockResolvedValueOnce({
      league: null,
      cup: {
        version: 1,
        source_schema: 'cup-source-v2',
        champion: { entry_type: 'player', public_display_name: 'Campeona oficial' },
        positions: [{ position: 1, public_display_name: 'Campeona oficial', source: 'played' }],
      },
    });

    const official = renderCup();
    expect(await screen.findByRole('region', { name: 'Campeón de Copa' })).toBeInTheDocument();
    official.unmount();

    renderCup();
    expect(await screen.findByText(/Ganador:/)).toHaveTextContent('Ganadora viva');
    expect(screen.queryByText('Campeón de Copa')).not.toBeInTheDocument();
    expect(screen.queryByText('Resultado oficial')).not.toBeInTheDocument();
    expect(screen.queryByText('Clasificación oficial de Copa')).not.toBeInTheDocument();
  });

  it('shows an accessible loading state while category and schedule are pending', () => {
    championshipsService.getCategory.mockReturnValue(new Promise(() => {}));
    championshipsService.getCategorySchedule.mockReturnValue(new Promise(() => {}));

    renderCup();

    expect(screen.getByRole('status')).toHaveTextContent('Cargando Copa…');
  });

  it('shows a controlled error and retries the same public schedule source', async () => {
    const user = userEvent.setup();
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule
      .mockRejectedValueOnce(new Error('Network error'))
      .mockResolvedValueOnce([]);

    renderCup();

    expect(await screen.findByRole('alert')).toHaveTextContent('No se ha podido cargar la Copa.');
    await user.click(screen.getByRole('button', { name: 'Reintentar' }));

    expect(await screen.findByText('Todavía no hay una Copa generada para esta categoría.'))
      .toBeInTheDocument();
    expect(championshipsService.getCategorySchedule).toHaveBeenCalledTimes(2);
  });

  it('shows the neutral empty state without suggesting an error or a future date', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([]);

    renderCup();

    expect(await screen.findByRole('heading', { name: 'Copa de Primera E2E', level: 1 }))
      .toBeInTheDocument();
    expect(screen.getByText('Temporada E2E · Trofeo E2E')).toBeInTheDocument();
    expect(screen.getByText('Todavía no hay una Copa generada para esta categoría.'))
      .toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(screen.queryByRole('presentation')).not.toBeInTheDocument();
  });

  it('renders both generated semifinals and marks Copa as the current category view', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([semifinalRound()]);

    renderCup();

    expect(await screen.findByRole('heading', { name: 'Semifinal 1', level: 4 }))
      .toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Semifinal 2', level: 4 })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Copa' })).toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('link', { name: 'Calendario y resultados' }))
      .not.toHaveAttribute('aria-current');
  });

  it('shows one official semifinal result without inventing the pending final', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([semifinalRound([
      cupMatch(51, {
        status: 'validated',
        home_score: 10,
        away_score: 7,
        winner_entry: entry('Ganador primera semifinal'),
      }),
      cupMatch(52),
    ])]);

    renderCup();

    expect(await screen.findByText(/Ganador:/)).toHaveTextContent('Ganador primera semifinal');
    expect(screen.getByText('Final pendiente de generación')).toBeInTheDocument();
    expect(screen.queryByText('Campeón de Copa')).not.toBeInTheDocument();
  });

  it('keeps the final pending after both semifinals are validated but not generated', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([semifinalRound([
      cupMatch(51, {
        status: 'validated',
        home_score: 10,
        away_score: 7,
        winner_entry: entry('Finalista uno'),
      }),
      cupMatch(52, {
        status: 'validated',
        home_score: 8,
        away_score: 10,
        winner_entry: entry('Finalista dos'),
      }),
    ])]);

    renderCup();

    expect(await screen.findAllByText(/Ganador:/)).toHaveLength(2);
    expect(screen.getByText('Final pendiente de generación')).toBeInTheDocument();
    expect(screen.queryByText('Campeón de Copa')).not.toBeInTheDocument();
  });

  it('renders generated final and third-place stages after the semifinals', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([
      semifinalRound(),
      cupRound(32, 'final', [cupMatch(60)]),
      cupRound(33, 'third_place', [cupMatch(61)]),
    ]);

    renderCup();

    expect(await screen.findByRole('heading', { name: 'Final', level: 3 })).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Tercer y cuarto puesto', level: 3 }))
      .toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Ver detalle de Final' }))
      .toHaveAttribute('href', '/matches/60');
  });

  it('does not proclaim a Cup champion from a validated live Final', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([
      semifinalRound(),
      cupRound(32, 'final', [cupMatch(60, {
        status: 'validated',
        home_score: 5,
        away_score: 10,
        winner_entry: entry('Ganadora de la Final'),
      })]),
      cupRound(33, 'third_place', [cupMatch(61)]),
    ]);

    renderCup();

    expect(await screen.findByText(/Ganador:/)).toHaveTextContent('Ganadora de la Final');
    expect(screen.queryByText('Campeón de Copa')).not.toBeInTheDocument();
  });

  it('keeps live Final winner A and presents only snapshot champion B as official', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([
      semifinalRound(),
      cupRound(32, 'final', [cupMatch(60, {
        status: 'validated',
        home_score: 10,
        away_score: 6,
        winner_entry: entry('Jugador A'),
      })]),
    ]);
    championshipsService.getCategoryOfficialResults.mockResolvedValue({
      league: null,
      cup: {
        version: 4,
        officialized_at: '2026-09-06T11:21:31.000000Z',
        champion: { entry_type: 'player', public_display_name: 'Jugador B' },
      },
    });

    renderCup();

    expect(await screen.findByText(/Ganador:/)).toHaveTextContent('Jugador A');
    const officialChampion = screen.getByRole('region', { name: 'Campeón de Copa' });
    expect(within(officialChampion).getByText('Jugador B')).toBeInTheDocument();
    expect(within(officialChampion).queryByText('Jugador A')).not.toBeInTheDocument();
    expect(screen.queryByText('Clasificación oficial de Copa')).not.toBeInTheDocument();
    expect(screen.queryByText(/versión 4/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/2026-09-06/)).not.toBeInTheDocument();
  });

  it('keeps the live bracket without an inferred champion when official-results fails', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([
      semifinalRound(),
      cupRound(32, 'final', [cupMatch(60, {
        status: 'validated',
        home_score: 10,
        away_score: 6,
        winner_entry: entry('Ganadora viva'),
      })]),
    ]);
    championshipsService.getCategoryOfficialResults.mockRejectedValue(new Error('Unavailable'));

    renderCup();

    expect(await screen.findByText(/Ganador:/)).toHaveTextContent('Ganadora viva');
    expect(screen.getByText(
      'No se ha podido comprobar el resultado oficial. El cuadro muestra los partidos disponibles.',
    )).toHaveAttribute('role', 'status');
    expect(screen.queryByText('Campeón de Copa')).not.toBeInTheDocument();
  });

  it('does not infer legacy cup rounds from their name or order', async () => {
    championshipsService.getCategory.mockResolvedValue(category);
    championshipsService.getCategorySchedule.mockResolvedValue([{
      id: 90,
      name: 'Final Copa histórica',
      type: 'cup',
      phase: null,
      stage: null,
      order: 99,
      matches: [cupMatch(90, { home_entry: entry('Participante legado') })],
    }]);

    renderCup();

    expect(await screen.findByText('Todavía no hay una Copa generada para esta categoría.'))
      .toBeInTheDocument();
    expect(screen.queryByText('Participante legado')).not.toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'Final Copa histórica' })).not.toBeInTheDocument();
  });
});

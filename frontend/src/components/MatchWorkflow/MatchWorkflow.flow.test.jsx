import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import api from '../../api/api';
import { installDialogPolyfill, pressEscape } from '../../test/dialog';
import { renderWithProviders } from '../../test/renderWithProviders';
import { MatchWorkflow } from './MatchWorkflow';

vi.mock('../../api/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const createMatch = (overrides = {}) => ({
  id: 25,
  status: 'scheduled',
  home_score: null,
  away_score: null,
  home_entry: { player: { id: 1, nickname: 'Local' } },
  away_entry: { player: { id: 2, nickname: 'Visitante' } },
  ...overrides,
});

const createReport = (overrides = {}) => ({
  side: 'home', home_score: 10, away_score: 7, status: 'validated', comment: null, ...overrides,
});

const createState = ({ match = {}, ...workflow } = {}) => ({
  match: createMatch({ status: workflow.match_status ?? 'scheduled', ...match }),
  workflow: {
    participates: true,
    user_side: 'home',
    can_report: false,
    can_dispute: false,
    blocked_reason: null,
    match_status: 'scheduled',
    my_report: null,
    same_side_report_by_teammate: null,
    opposite_report: null,
    ...workflow,
  },
});

const withoutDispute = (state) => {
  const workflow = { ...state.workflow };
  delete workflow.can_dispute;

  return { ...state, workflow };
};

const establish = createState({ can_report: true });
const validatedOwn = createState({
  match_status: 'validated',
  blocked_reason: 'match_closed',
  my_report: createReport(),
  match: { home_score: 10, away_score: 7 },
});
const disputable = createState({
  user_side: 'away',
  match_status: 'validated',
  blocked_reason: 'match_closed',
  can_dispute: true,
  opposite_report: createReport(),
  match: { home_score: 10, away_score: 7 },
});
const underReview = createState({
  user_side: 'away',
  match_status: 'under_review',
  blocked_reason: 'under_review',
  my_report: createReport({ side: 'away', home_score: 7, away_score: 10, status: 'conflict' }),
  opposite_report: createReport({ status: 'conflict' }),
});
const legacyPending = createState({
  user_side: 'away',
  match_status: 'submitted',
  can_report: true,
  opposite_report: createReport({ status: 'submitted' }),
});

const workflowReturns = (...states) => states.forEach((state) => {
  api.get.mockImplementationOnce(() => (
    state instanceof Error ? Promise.reject(state) : Promise.resolve({ data: { data: state } })
  ));
});
const accepted = (message, state) => ({
  data: { message, data: { match: state.match, report: null, opposite_report: null } },
});
const rejected = (status, message) => Object.assign(new Error(`HTTP ${status}`), {
  response: { status, data: { message } },
});

const renderWorkflow = async (props = {}) => {
  renderWithProviders(<MatchWorkflow matchId="25" {...props} />);
  await screen.findByRole('heading', { name: 'Gestión del resultado' });

  return userEvent.setup();
};
const fill = async (user, home, away, comment) => {
  await user.type(screen.getByRole('spinbutton', { name: 'Local' }), String(home));
  await user.type(screen.getByRole('spinbutton', { name: 'Visitante' }), String(away));
  if (comment) await user.type(screen.getByRole('textbox', { name: 'Comentario opcional' }), comment);
};
const openConfirmation = async (user, ...values) => {
  await fill(user, ...values);
  await user.click(screen.getByRole('button', { name: 'Enviar resultado' }));

  return screen.getByRole('dialog', { name: 'Confirma el resultado' });
};
const click = (user, name) => user.click(screen.getByRole('button', { name }));

describe('MatchWorkflow: flujo de resultados', () => {
  beforeAll(installDialogPolyfill);

  beforeEach(() => {
    api.get.mockReset();
    api.post.mockReset();
  });

  describe('establecer el resultado', () => {
    it('shows participants and scores in the confirmation without writing', async () => {
      workflowReturns(establish);
      const user = await renderWorkflow();
      const dialog = await openConfirmation(user, 10, 7);

      expect(within(dialog).getByText('Local').parentElement).toHaveTextContent('Local10');
      expect(within(dialog).getByText('Visitante').parentElement).toHaveTextContent('Visitante7');
      expect(dialog).toHaveAccessibleDescription(/quedará validado al confirmarlo.*podrá comunicar una discrepancia/);
      expect(api.post).not.toHaveBeenCalled();
    });

    it.each([
      ['the cancel button', (user) => click(user, 'Cancelar')],
      ['Escape', () => act(() => pressEscape(screen.getByRole('dialog')))],
    ])('keeps the values and returns the focus after %s', async (_, cancel) => {
      workflowReturns(establish);
      const user = await renderWorkflow();
      await openConfirmation(user, 10, 7, 'Buen partido');
      await cancel(user);

      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      expect(screen.getByRole('spinbutton', { name: 'Local' })).toHaveValue(10);
      expect(screen.getByRole('spinbutton', { name: 'Visitante' })).toHaveValue(7);
      expect(screen.getByRole('textbox')).toHaveValue('Buen partido');
      expect(screen.getByRole('button', { name: 'Enviar resultado' })).toHaveFocus();
      expect(api.post).not.toHaveBeenCalled();
    });

    it('writes once with confirmed and shows the validated score', async () => {
      workflowReturns(establish, validatedOwn);
      let respond;
      api.post.mockReturnValue(new Promise((resolve) => { respond = resolve; }));
      const onMatchChange = vi.fn();
      const user = await renderWorkflow({ onMatchChange });
      const dialog = await openConfirmation(user, 10, 7, ' Buen partido ');

      const confirm = within(dialog).getByRole('button', { name: 'Confirmar resultado' });
      await user.dblClick(confirm);
      expect(confirm).toHaveAttribute('aria-disabled', 'true');
      await user.click(confirm);
      act(() => pressEscape(dialog));
      expect(dialog).toBeInTheDocument();

      await act(async () => respond(accepted('Resultado validado correctamente.', validatedOwn)));

      expect(api.post).toHaveBeenCalledTimes(1);
      expect(api.post).toHaveBeenCalledWith('/matches/25/submit-result', {
        home_score: 10, away_score: 7, comment: 'Buen partido', confirmed: true,
      });
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      expect(screen.getByRole('status')).toHaveTextContent(/^Resultado validado\.$/);
      expect(screen.queryByText('Resultado validado correctamente.')).not.toBeInTheDocument();
      const registered = screen.getByRole('heading', { name: 'Resultado registrado' }).parentElement;
      expect(registered).toHaveTextContent('Local10Visitante7');
      expect(onMatchChange).toHaveBeenLastCalledWith(validatedOwn.match);
      expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Comunicar discrepancia' })).not.toBeInTheDocument();
      expect(screen.getByRole('heading', { name: 'Gestión del resultado' })).toHaveFocus();
    });

    it('keeps the server message and the values when the score is rejected', async () => {
      workflowReturns(establish, establish);
      api.post.mockRejectedValue(rejected(422, 'El ganador debe alcanzar 10 juegos.'));
      const user = await renderWorkflow();
      await openConfirmation(user, 9, 7);
      await click(user, 'Confirmar resultado');

      expect(await screen.findByRole('alert')).toHaveTextContent('El ganador debe alcanzar 10 juegos.');
      expect(api.get).toHaveBeenCalledTimes(2);
      expect(screen.getByRole('spinbutton', { name: 'Local' })).toHaveValue(9);
      expect(screen.getByRole('button', { name: 'Enviar resultado' })).toBeEnabled();
    });

    it('never turns a result that lost the race into a dispute', async () => {
      workflowReturns(establish, disputable);
      api.post.mockRejectedValue(rejected(422, 'Este partido ya no admite el envío de resultados.'));
      const user = await renderWorkflow();
      await openConfirmation(user, 7, 10);
      await click(user, 'Confirmar resultado');

      expect(await screen.findByRole('alert')).toHaveTextContent('ya no admite el envío');
      expect(api.post).toHaveBeenCalledTimes(1);
      expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
      await click(user, 'Comunicar discrepancia');
      expect(screen.getByRole('spinbutton', { name: 'Local' })).toHaveValue(null);
    });

    it('does not carry the rejected score over to a pending rival report', async () => {
      workflowReturns(establish, legacyPending);
      api.post.mockRejectedValue(rejected(422, 'El rival ya ha comunicado un resultado.'));
      const user = await renderWorkflow();
      await openConfirmation(user, 7, 10);
      await click(user, 'Confirmar resultado');

      expect(await screen.findByRole('heading', { name: 'Reportar una discrepancia' })).toBeInTheDocument();
      expect(screen.getByRole('spinbutton', { name: 'Local' })).toHaveValue(null);
      expect(api.post).toHaveBeenCalledTimes(1);
    });

    it('does not present an accepted write as failed when the reload fails', async () => {
      workflowReturns(establish, new Error('Network Error'), validatedOwn);
      api.post.mockResolvedValue(accepted('Resultado validado correctamente.', validatedOwn));
      const onMatchChange = vi.fn();
      const user = await renderWorkflow({ onMatchChange });
      await openConfirmation(user, 10, 7);
      await click(user, 'Confirmar resultado');

      expect(await screen.findByText(/La operación se ha registrado.*No hace falta que la repitas/)).toBeInTheDocument();
      expect(screen.getByText('Resultado validado correctamente.')).toBeInTheDocument();
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
      expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
      expect(onMatchChange).toHaveBeenLastCalledWith(validatedOwn.match);

      await click(user, 'Actualizar estado');
      expect(await screen.findByRole('heading', { name: 'Resultado registrado' })).toBeInTheDocument();
      expect(api.post).toHaveBeenCalledTimes(1);
    });

    it('hides the outdated actions when a rejected write cannot be refreshed', async () => {
      workflowReturns(establish, new Error('Network Error'));
      api.post.mockRejectedValue(rejected(409, 'El resultado oficial protege este partido.'));
      const user = await renderWorkflow();
      await openConfirmation(user, 10, 7);
      await click(user, 'Confirmar resultado');

      expect(await screen.findByRole('alert')).toHaveTextContent('El resultado oficial protege este partido.');
      expect(screen.getByText('No se ha podido actualizar el estado del partido.')).toBeInTheDocument();
      expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
    });

    it('does not claim that a write without response failed', async () => {
      workflowReturns(establish, validatedOwn);
      api.post.mockRejectedValue(new Error('Network Error'));
      const user = await renderWorkflow();
      await openConfirmation(user, 10, 7);
      await click(user, 'Confirmar resultado');

      expect(await screen.findByRole('alert')).toHaveTextContent(/No se ha podido comprobar si la operación se ha registrado/);
      expect(screen.getByRole('heading', { name: 'Resultado registrado' })).toBeInTheDocument();
      expect(api.post).toHaveBeenCalledTimes(1);
    });
  });

  describe('discrepar', () => {
    it('shows the result to the rival without asking for a confirmation', async () => {
      workflowReturns(disputable);
      await renderWorkflow();

      expect(screen.getByRole('heading', { name: 'Resultado registrado' })).toBeInTheDocument();
      expect(screen.getByText(/No tienes que confirmar nada/)).toBeInTheDocument();
      expect(screen.getAllByRole('button')).toEqual([screen.getByRole('button', { name: 'Comunicar discrepancia' })]);
      expect(screen.queryByText(/ya está cerrado/)).not.toBeInTheDocument();
    });

    it('writes to dispute-result without confirmed and shows the review without a form', async () => {
      workflowReturns(disputable, underReview);
      api.post.mockResolvedValue(accepted('El partido queda en revisión.', underReview));
      const user = await renderWorkflow();
      await click(user, 'Comunicar discrepancia');

      expect(screen.getByRole('spinbutton', { name: 'Local' })).toHaveFocus();
      expect(screen.getByText(/quedará en revisión.*hasta que la administración gestione/)).toBeInTheDocument();
      await fill(user, 7, 10, 'Ganamos nosotros');
      await click(user, 'Enviar discrepancia');

      expect(await screen.findByText(/Hay una discrepancia entre reportes/)).toBeInTheDocument();
      expect(api.post.mock.calls).toEqual([
        ['/matches/25/dispute-result', { home_score: 7, away_score: 10, comment: 'Ganamos nosotros' }],
      ]);
      expect(screen.getAllByText('Estado: En discrepancia')).toHaveLength(2);
      expect(screen.queryByRole('heading', { name: 'Resultado registrado' })).not.toBeInTheDocument();
      expect(screen.queryByRole('button')).not.toBeInTheDocument();
      expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
    });

    it('never shows a green notice while a dispute is sent and leaves only the review one', async () => {
      workflowReturns(disputable);
      let respond;
      let reload;
      api.post.mockReturnValue(new Promise((resolve) => { respond = resolve; }));
      const user = await renderWorkflow();
      const status = screen.getByRole('status');
      expect(status).toHaveTextContent(/^Resultado validado\.$/);
      await click(user, 'Comunicar discrepancia');
      await fill(user, 7, 10);
      await click(user, 'Enviar discrepancia');
      expect(status).toBeEmptyDOMElement();

      api.get.mockReturnValueOnce(new Promise((resolve) => { reload = resolve; }));
      await act(async () => respond(accepted('Se ha detectado una discrepancia. El partido queda en revisión.', underReview)));
      expect(api.get).toHaveBeenCalledTimes(2);
      expect(status).toBeEmptyDOMElement();

      await act(async () => reload({ data: { data: underReview } }));
      expect(status).toHaveTextContent(
        /^Hay una discrepancia entre reportes\. El partido queda pendiente de resolución administrativa\.$/,
      );
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('announces the kept result again when the dispute is rejected', async () => {
      workflowReturns(disputable, disputable);
      api.post.mockRejectedValue(rejected(422, 'El tanteo debe ser distinto.'));
      const user = await renderWorkflow();
      await click(user, 'Comunicar discrepancia');
      await fill(user, 10, 7);
      await click(user, 'Enviar discrepancia');

      expect(await screen.findByRole('alert')).toHaveTextContent('El tanteo debe ser distinto.');
      expect(screen.getByRole('status')).toHaveTextContent(/^Resultado validado\.$/);
    });

    it('discards the dispute form on cancel and returns the focus', async () => {
      workflowReturns(disputable);
      const user = await renderWorkflow();
      await click(user, 'Comunicar discrepancia');
      await fill(user, 7, 10);
      await click(user, 'Cancelar');

      expect(screen.queryByRole('spinbutton')).not.toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Comunicar discrepancia' })).toHaveFocus();
      expect(api.post).not.toHaveBeenCalled();
    });

    it.each([
      ['the reporting side', validatedOwn],
      ['a third party', createState({ participates: false, match_status: 'validated', match: { home_score: 10, away_score: 7 } })],
      ['a rival without the backend authorization', createState({ ...disputable.workflow, can_dispute: false, match: disputable.match })],
      ['a backend without the capability', withoutDispute(disputable)],
    ])('offers no dispute to %s', async (_, state) => {
      workflowReturns(state);
      await renderWorkflow();

      expect(screen.getByText('Resultado validado.')).toBeInTheDocument();
      expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('withdraws the option when an official result protects the match', async () => {
      workflowReturns(disputable, createState({ ...disputable.workflow, can_dispute: false, match: disputable.match }));
      api.post.mockRejectedValue(rejected(409, 'Existe un resultado oficial.'));
      const user = await renderWorkflow();
      await click(user, 'Comunicar discrepancia');
      await fill(user, 7, 10);
      await click(user, 'Enviar discrepancia');

      expect(await screen.findByRole('alert')).toHaveTextContent('Existe un resultado oficial.');
      expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('separates the resolved result from the original declarations', async () => {
      workflowReturns(createState({
        ...underReview.workflow, match_status: 'validated', blocked_reason: 'match_closed',
        match: { home_score: 10, away_score: 8 },
      }));
      await renderWorkflow();

      expect(screen.getByRole('heading', { name: 'Resultado registrado' }).parentElement)
        .toHaveTextContent('Local10Visitante8');
      expect(screen.getByText('Declaración original: Local 7 - 10 Visitante')).toBeInTheDocument();
      expect(screen.getByText('Declaración original: Local 10 - 7 Visitante')).toBeInTheDocument();
      expect(screen.queryByText(/^Estado: /)).not.toBeInTheDocument();
    });
  });

  describe('compatibilidad', () => {
    it('confirms a legacy pending report through confirm-result', async () => {
      workflowReturns(legacyPending, validatedOwn);
      api.post.mockResolvedValue(accepted('Resultado validado correctamente.', validatedOwn));
      const user = await renderWorkflow();
      await click(user, 'Confirmar este resultado');

      await waitFor(() => expect(screen.getByText('Resultado validado.')).toBeInTheDocument());
      expect(api.post.mock.calls).toEqual([['/matches/25/confirm-result', {}]]);
    });

    it.each([['the current contract', legacyPending], ['the previous contract', withoutDispute(legacyPending)]])(
      'answers a legacy pending report without confirmed under %s', async (_, state) => {
        workflowReturns(state, underReview);
        api.post.mockResolvedValue(accepted('En revisión.', underReview));
        const user = await renderWorkflow();
        await fill(user, 7, 10);
        await click(user, 'Enviar discrepancia');

        expect(await screen.findByText(/Hay una discrepancia/)).toBeInTheDocument();
        expect(api.post.mock.calls).toEqual([
          ['/matches/25/submit-result', { home_score: 7, away_score: 10, comment: null }],
        ]);
      },
    );

    it('keeps the confirmation and the pending state against the previous backend', async () => {
      const submitted = withoutDispute(createState({
        match_status: 'submitted', blocked_reason: 'already_reported_by_you',
        my_report: createReport({ status: 'submitted' }),
      }));
      workflowReturns(withoutDispute(establish), submitted);
      api.post.mockResolvedValue(accepted('Resultado enviado correctamente. Pendiente de validación por el rival.', submitted));
      const user = await renderWorkflow();
      const dialog = await openConfirmation(user, 10, 7);

      expect(dialog).toHaveAccessibleDescription(/quedará pendiente hasta que el lado contrario/);
      expect(dialog).not.toHaveTextContent(/validado/);
      await click(user, 'Confirmar resultado');

      expect(await screen.findByText('Pendiente de confirmación')).toBeInTheDocument();
      expect(screen.getByRole('status')).toHaveTextContent(/^Resultado enviado correctamente\. Pendiente de validación por el rival\.$/);
      expect(screen.queryByText('Resultado validado.')).not.toBeInTheDocument();
      expect(screen.queryByRole('heading', { name: 'Resultado registrado' })).not.toBeInTheDocument();
      expect(screen.getByText('Ya has enviado tu resultado para este partido.')).toBeInTheDocument();
    });

    it('explains when only the organization can set the result', async () => {
      workflowReturns(createState({ blocked_reason: 'organization_required' }));
      await renderWorkflow();

      expect(screen.getByText(/lo debe establecer la organización/)).toBeInTheDocument();
      expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });
  });

  it('renders only the allowed report fields', async () => {
    workflowReturns(createState({
      ...disputable.workflow, match: disputable.match,
      opposite_report: { ...createReport(), user: { email: 'privado@example.test' }, player_id: 987 },
    }));
    await renderWorkflow();

    expect(document.body).not.toHaveTextContent(/privado@example\.test|987/);
  });
});

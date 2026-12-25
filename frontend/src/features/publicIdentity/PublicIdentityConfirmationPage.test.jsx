import { StrictMode, Suspense } from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { PublicIdentityConfirmationPage } from './PublicIdentityConfirmationPage';
import { publicIdentityService } from './publicIdentityService';
import { renderWithProviders } from '../../test/renderWithProviders';
import { SeoProvider } from '../../seo/SeoProvider';

vi.mock('./publicIdentityService', () => ({
  publicIdentityService: {
    lookup: vi.fn(),
    confirm: vi.fn(),
    deny: vi.fn(),
  },
}));

const validToken = 'a'.repeat(64);
const renderPage = () => renderWithProviders(
  <PublicIdentityConfirmationPage />,
  { route: '/public-identity/confirm' },
);

describe('PublicIdentityConfirmationPage', () => {
  beforeEach(() => {
    publicIdentityService.lookup.mockReset();
    publicIdentityService.confirm.mockReset();
    publicIdentityService.deny.mockReset();
    localStorage.clear();
    sessionStorage.clear();
    window.history.replaceState(null, '', `/public-identity/confirm#token=${validToken}`);
  });

  it('loads only safe context, removes the fragment and confirms once', async () => {
    const user = userEvent.setup();
    const logSpies = ['log', 'warn', 'error'].map((method) => (
      vi.spyOn(console, method).mockImplementation(() => {})
    ));
    publicIdentityService.lookup.mockImplementation(() => {
      expect(window.location.hash).toBe('');

      return Promise.resolve({
        mode: 'alias',
        scope: 'public_competition_identity',
        notice_version: '1.1.0',
        expires_at: '2026-08-08T10:00:00+02:00',
      });
    });
    publicIdentityService.confirm.mockResolvedValue({
      message: 'Registrada',
      data: { received: true },
    });

    renderPage();

    expect(window.location.hash).toBe('');
    expect(await screen.findByText(/Se ha solicitado el modo/)).toHaveTextContent('Alias deportivo');
    expect(screen.getByRole('heading', { name: 'Autorización de identidad pública de menores' }))
      .toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Responsable y finalidad' }))
      .toBeInTheDocument();
    expect(screen.getByText(/Aviso NOTICE-PUBLIC-IDENTITY-MINORS, versión/))
      .toHaveTextContent('1.1.0');
    expect(screen.getByText(/Confirmar no publica automáticamente/))
      .toHaveTextContent('el club debe completar su revisión antes de publicarla');
    expect(document.body).not.toHaveTextContent('vincularla al jugador');
    expect(publicIdentityService.lookup).toHaveBeenCalledWith(
      validToken,
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(window.location.hash).toBe('');
    expect(document.querySelector('meta[name="robots"]')).toHaveAttribute(
      'content',
      'noindex, nofollow, noarchive',
    );

    await user.click(screen.getByRole('button', { name: 'Confirmar autorización' }));
    expect(await screen.findByRole('heading', { name: 'Confirmación registrada' }))
      .toBeInTheDocument();
    expect(publicIdentityService.confirm).toHaveBeenCalledOnce();
    expect(screen.getByText(/seguirá como “Participante”/)).toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveFocus();
    expect(localStorage).toHaveLength(0);
    expect(sessionStorage).toHaveLength(0);
    logSpies.forEach((spy) => {
      expect(JSON.stringify(spy.mock.calls)).not.toContain(validToken);
      spy.mockRestore();
    });
  });

  it('offers an explicit rejection without exposing a minor or guardian', async () => {
    const user = userEvent.setup();
    publicIdentityService.lookup.mockResolvedValue({
      mode: 'name_initial',
      scope: 'public_competition_identity',
      notice_version: '1.1.0',
    });
    publicIdentityService.deny.mockResolvedValue({ data: { received: true } });

    renderPage();
    await screen.findByText(/Nombres de pila e inicial/);
    await user.click(screen.getByRole('button', { name: /Rechazar/ }));

    expect(await screen.findByRole('heading', { name: 'Rechazo registrado' }))
      .toBeInTheDocument();
    expect(document.body).not.toHaveTextContent('correo');
    expect(document.body).not.toHaveTextContent('fecha de nacimiento');
  });

  it('fails closed when lookup and compiled notice versions do not match', async () => {
    publicIdentityService.lookup.mockResolvedValue({
      mode: 'alias',
      scope: 'public_competition_identity',
      notice_version: '0.9.0',
    });

    renderPage();

    expect(await screen.findByRole('heading', { name: 'Enlace no disponible' }))
      .toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Confirmar autorización' }))
      .not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Rechazar/ })).not.toBeInTheDocument();
    expect(screen.queryByText('Autorización de identidad pública de menores'))
      .not.toBeInTheDocument();
    expect(publicIdentityService.confirm).not.toHaveBeenCalled();
    expect(publicIdentityService.deny).not.toHaveBeenCalled();
  });

  it.each(['invalid', 'used', 'expired'])(
    'uses the same neutral state for an %s token',
    async () => {
    publicIdentityService.lookup.mockRejectedValue({ response: { status: 404 } });

    renderPage();

    expect(await screen.findByRole('heading', { name: 'Enlace no disponible' }))
      .toBeInTheDocument();
    expect(screen.getByText('El enlace no es válido, ha caducado o ya fue utilizado.'))
      .toBeInTheDocument();
    await waitFor(() => expect(window.location.hash).toBe(''));
    expect(screen.getByRole('alert')).toHaveFocus();
    },
  );

  it('does not restore the token when navigating back and does not retry after reload', async () => {
    publicIdentityService.lookup.mockResolvedValue({
      mode: 'alias',
      scope: 'public_competition_identity',
      notice_version: '1.1.0',
    });
    window.history.replaceState(null, '', '/previous-page');
    window.history.pushState(null, '', `/public-identity/confirm#token=${validToken}`);

    const firstRender = renderPage();
    expect(window.location.hash).toBe('');
    await screen.findByText(/Se ha solicitado el modo/);
    expect(publicIdentityService.lookup).toHaveBeenCalledOnce();

    window.history.back();
    await waitFor(() => expect(window.location.pathname).toBe('/previous-page'));
    expect(window.location.hash).toBe('');

    firstRender.unmount();
    window.history.pushState(null, '', '/public-identity/confirm');
    renderPage();
    expect(await screen.findByRole('heading', { name: 'Enlace no disponible' }))
      .toBeInTheDocument();
    expect(publicIdentityService.lookup).toHaveBeenCalledOnce();
    expect(localStorage).toHaveLength(0);
    expect(sessionStorage).toHaveLength(0);
  });

  // G0.5b-FIX2: deterministic reproduction of G0.5b-R. A sibling suspends the
  // first render, so React discards it before commit. The link must still work.
  it('keeps the link usable after a discarded mount and removes the fragment only once committed', async () => {
    const user = userEvent.setup();
    let release;
    let suspended = true;
    const pending = new Promise((resolve) => {
      release = () => {
        suspended = false;
        resolve();
      };
    });
    const PendingSibling = () => {
      if (suspended) throw pending;
      return null;
    };
    publicIdentityService.lookup.mockResolvedValue({
      mode: 'alias',
      scope: 'public_competition_identity',
      notice_version: '1.1.0',
    });
    publicIdentityService.confirm.mockResolvedValue({ data: { received: true } });

    renderWithProviders(
      <Suspense fallback={<p>Esperando render</p>}>
        <PublicIdentityConfirmationPage />
        <PendingSibling />
      </Suspense>,
      { route: `/public-identity/confirm#token=${validToken}` },
    );

    expect(screen.getByText('Esperando render')).toBeInTheDocument();
    expect(window.location.hash).toBe(`#token=${validToken}`);
    expect(publicIdentityService.lookup).not.toHaveBeenCalled();

    await act(async () => {
      release();
      await pending;
    });

    expect(await screen.findByText(/Se ha solicitado el modo/)).toHaveTextContent('Alias deportivo');
    expect(window.location.hash).toBe('');
    expect(publicIdentityService.lookup).toHaveBeenCalledOnce();
    expect(publicIdentityService.lookup).toHaveBeenCalledWith(validToken, expect.anything());
    await user.click(screen.getByRole('button', { name: 'Confirmar autorización' }));
    expect(await screen.findByRole('heading', { name: 'Confirmación registrada' })).toBeInTheDocument();
    expect(publicIdentityService.confirm).toHaveBeenCalledOnce();
    expect(publicIdentityService.confirm).toHaveBeenCalledWith(validToken);
    expect(localStorage).toHaveLength(0);
    expect(sessionStorage).toHaveLength(0);
    expect(document.cookie).not.toContain(validToken);
  });

  it('ignores a stale lookup from a repeated effect and keeps the token out of the URL', async () => {
    const resolvers = [];
    publicIdentityService.lookup.mockImplementation((token, { signal }) => {
      expect(token).toBe(validToken);
      expect(window.location.hash).toBe('');
      expect(window.location.search).not.toContain(validToken);

      return new Promise((resolve) => {
        resolvers.push({ resolve, signal });
      });
    });

    // As in src/main.jsx: React 19 only repeats effects under a root StrictMode.
    render(
      <StrictMode>
        <MemoryRouter initialEntries={['/public-identity/confirm']}>
          <SeoProvider>
            <PublicIdentityConfirmationPage />
          </SeoProvider>
        </MemoryRouter>
      </StrictMode>,
    );

    expect(window.location.hash).toBe('');
    expect(resolvers).toHaveLength(2);
    expect(resolvers[0].signal.aborted).toBe(true);
    expect(resolvers[1].signal.aborted).toBe(false);
    await act(async () => {
      resolvers[1].resolve({ mode: 'alias', scope: 'public_competition_identity', notice_version: '1.1.0' });
    });
    expect(await screen.findByText(/Se ha solicitado el modo/)).toBeInTheDocument();

    // The aborted first lookup answers late with a mismatching notice: ignored.
    await act(async () => {
      resolvers[0].resolve({ mode: 'alias', scope: 'public_competition_identity', notice_version: '0.9.0' });
    });
    expect(screen.getByRole('button', { name: 'Confirmar autorización' })).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'Enlace no disponible' })).not.toBeInTheDocument();
  });

  it('does not update the page after unmount when the lookup answers late', async () => {
    let resolveLookup;
    const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
    publicIdentityService.lookup.mockReturnValue(new Promise((resolve) => {
      resolveLookup = resolve;
    }));

    const view = renderPage();
    const [, { signal }] = publicIdentityService.lookup.mock.calls[0];
    view.unmount();
    expect(signal.aborted).toBe(true);
    await act(async () => {
      resolveLookup({ mode: 'alias', scope: 'public_competition_identity', notice_version: '1.1.0' });
    });
    expect(errorSpy).not.toHaveBeenCalled();
    errorSpy.mockRestore();
  });

  it('prevents a double confirmation while the first decision is pending', async () => {
    const user = userEvent.setup();
    let resolveConfirmation;
    publicIdentityService.lookup.mockResolvedValue({
      mode: 'alias',
      scope: 'public_competition_identity',
      notice_version: '1.1.0',
    });
    publicIdentityService.confirm.mockReturnValue(new Promise((resolve) => {
      resolveConfirmation = resolve;
    }));

    renderPage();
    const button = await screen.findByRole('button', { name: 'Confirmar autorización' });
    await user.dblClick(button);

    expect(publicIdentityService.confirm).toHaveBeenCalledOnce();
    resolveConfirmation({ data: { received: true } });
    expect(await screen.findByRole('heading', { name: 'Confirmación registrada' }))
      .toBeInTheDocument();
  });
});

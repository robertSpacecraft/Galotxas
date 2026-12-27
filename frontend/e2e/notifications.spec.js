import { expect, test } from '@playwright/test';
import { createSessionApiClient, expectNoStoredAuth } from './support/sessionAuth.js';

const backendBaseURL = process.env.E2E_BACKEND_URL || 'http://127.0.0.1:8081';
const apiBaseURL = `${backendBaseURL}/api/v1`;
const password = 'E2E-password-123!';
// Categoría no pública cuyo calendario genera el seeder. `league-withdrawal` retira a E2E 1.
const categoryName = 'Liga retirada E2E';
const actor = { email: 'cup-player2.e2e@example.test', name: 'Pilotari Copa E2E 2' };
const outsider = { email: 'player1.e2e@example.test' };

// El rival depende de los partidos que otras especificaciones ya hayan cerrado.
let recipient;
let matchPath;

const login = async (page, { email }) => {
  await page.goto('/login');
  await page.getByLabel('Correo Electrónico').fill(email);
  await page.getByLabel('Contraseña').fill(password);
  await page.getByRole('button', { name: 'Iniciar Sesión' }).click();
  await expect(page.getByRole('heading', { name: 'Panel de Control' })).toBeVisible();
};
const bell = (page) => page.getByRole('button', { name: /^Notificaciones/ });
const unreadCount = async (page) => {
  await expect(bell(page)).toHaveAccessibleName(/sin leer/);

  return Number((await bell(page).getAttribute('aria-label')).match(/(\d+) sin leer/)[1]);
};
const expectNoOverflow = (page) => expect.poll(() => page.evaluate(
  () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
)).toBe(true);

test.describe.serial('Notificaciones privadas y partidos propios no públicos', () => {
  test('un participante registra el resultado de su partido no público desde el detalle', async ({ page, request, baseURL }) => {
    const session = await createSessionApiClient(request, { apiBaseURL, origin: baseURL, email: actor.email, password });
    const response = await request.get(`${apiBaseURL}/me/matches`, { headers: session.headers() });
    const rivalOf = ({ home_entry: home, away_entry: away }) => (
      [home, away].map(({ player }) => player.nickname).find((name) => name !== actor.name)
    );
    const match = (await response.json()).data.find((candidate) => (
      candidate.status === 'scheduled' && candidate.round.category.name === categoryName
      && !rivalOf(candidate).endsWith(' 1')
    ));
    expect(match).toBeTruthy();
    const name = rivalOf(match);
    recipient = { name, email: `cup-player${name.slice(-1)}.e2e@example.test` };
    matchPath = `/matches/${match.id}`;
    expect((await page.request.get(`${apiBaseURL}${matchPath}`)).status()).toBe(404);

    await login(page, actor);
    await page.getByRole('tab', { name: 'Mis Partidos' }).click();
    await page.locator(`a[href="${matchPath}"]`).click();
    await expect(page.getByRole('link', { name: '← Volver a Mis Partidos' })).toBeVisible();
    await page.getByRole('spinbutton', { name: actor.name }).fill('10');
    await page.getByRole('spinbutton', { name: recipient.name }).fill('6');
    await page.getByRole('button', { name: 'Enviar resultado' }).click();
    await page.getByRole('button', { name: 'Confirmar resultado' }).click();
    await expect(page.getByText('Resultado validado.', { exact: true })).toBeVisible();

    // Cerrar sesión con el partido abierto retira sus datos.
    await page.getByRole('button', { name: 'Salir' }).click();
    await expect(page.getByRole('main').getByRole('alert')).toBeVisible();
    await expect(page.getByText(recipient.name)).toHaveCount(0);
    await expect(bell(page)).toHaveCount(0);
  });

  test('el rival recibe el aviso, abre el partido y el contador se actualiza', async ({ page }) => {
    await login(page, recipient);
    const before = await unreadCount(page);
    await bell(page).click();
    const panel = page.getByRole('region', { name: 'Notificaciones' });
    const notice = panel.getByRole('listitem').first();
    await expect(notice).toContainText('Resultado registrado');
    await expect(notice).toContainText(categoryName);
    await expect(notice).toContainText('Sin leer');
    await notice.getByRole('link', { name: 'Resultado registrado' }).click();

    await expect(page).toHaveURL(new RegExp(`${matchPath}$`));
    await expect(panel).toBeHidden();
    await expect(page.getByRole('heading', { name: 'Resultado registrado' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Comunicar discrepancia' })).toBeVisible();
    await expect(page).toHaveTitle('Partido | Club Galotxes Monòver');
    await expect(bell(page)).toHaveAccessibleName(before > 1 ? `Notificaciones, ${before - 1} sin leer` : 'Notificaciones');
    await page.getByRole('link', { name: '← Volver a Mis Partidos' }).click();
    await expect(page.getByRole('tab', { name: 'Mis Partidos' })).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator(`a[href="${matchPath}"]`)).toBeVisible();
    await expectNoStoredAuth(page);
  });

  test('cabecera, panel e historial se adaptan y se manejan con teclado', async ({ page }, testInfo) => {
    await login(page, recipient);

    for (const [width, height] of [[320, 640], [360, 740], [768, 1024], [1440, 900]]) {
      await page.setViewportSize({ width, height });
      await page.goto('/player/notificaciones');
      const history = page.getByRole('main');
      await expect(history.getByRole('listitem').first()).toBeVisible();
      await expect(bell(page)).toBeInViewport({ ratio: 1 });
      await expectNoOverflow(page);
      // La campana no parte la cabecera en dos filas.
      const [bellBox, logoutBox] = await Promise.all([bell(page), page.getByRole('button', { name: 'Salir' })]
        .map((control) => control.boundingBox()));
      expect(Math.abs(bellBox.y - logoutBox.y)).toBeLessThan(10);
      if (width < 1024) {
        const menu = await page.getByRole('button', { name: 'Abrir menú de navegación' }).boundingBox();
        expect(Math.abs(bellBox.y - menu.y)).toBeLessThan(10);
      }
      await page.screenshot({ path: testInfo.outputPath(`historial-${width}.png`) });

      await bell(page).focus();
      await page.keyboard.press('Enter');
      const panel = page.getByRole('region', { name: 'Notificaciones' });
      await expect(panel.getByRole('listitem').first()).toBeVisible();
      await expect(panel).toBeInViewport({ ratio: 1 });
      await expect(panel.getByRole('link', { name: 'Ver todas las notificaciones' })).toBeInViewport({ ratio: 1 });
      await expectNoOverflow(page);
      const smallTargets = await panel.locator('a, button').evaluateAll((controls) => (
        controls.filter((control) => control.getBoundingClientRect().height < 44).map(({ textContent }) => textContent)
      ));
      expect(smallTargets).toEqual([]);
      await page.screenshot({ path: testInfo.outputPath(`panel-${width}.png`) });
      await page.keyboard.press('Escape');
      await expect(panel).toBeHidden();
      await expect(bell(page)).toBeFocused();

      if (width < 1024) {
        await bell(page).click();
        await page.getByRole('button', { name: 'Abrir menú de navegación' }).click();
        await expect(panel).toBeHidden();
        await page.screenshot({ path: testInfo.outputPath(`menu-${width}.png`) });
        await bell(page).click();
        await expect(page.getByRole('list', { name: 'Navegación editorial' })).toBeHidden();
      }
    }
  });

  test('el calendario se abre en Mi Panel y el historial marca todo como leído', async ({ page }) => {
    await login(page, recipient);
    await bell(page).click();
    const panel = page.getByRole('region', { name: 'Notificaciones' });
    await panel.getByRole('link', { name: 'Calendario disponible' }).first().click();
    await expect(page).toHaveURL(/\/player\?tab=calendario$/);
    await expect(page.getByRole('heading', { name: 'Mi Calendario' })).toBeVisible();
    await expect(page.getByRole('main')).toBeFocused();

    await bell(page).click();
    await panel.getByRole('link', { name: 'Ver todas las notificaciones' }).click();
    await expect(page.getByRole('heading', { name: 'Notificaciones', level: 1 })).toBeVisible();
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');
    const written = page.waitForRequest((request) => request.url().endsWith('/me/notifications/read-all'));
    await page.getByRole('main').getByRole('button', { name: 'Marcar todas como leídas' }).click();
    expect((await written).postDataJSON().until).toMatch(/\.\d{6}Z$/);
    await expect(page.getByText('No tienes notificaciones sin leer.')).toBeVisible();
    await expect(bell(page)).toHaveAccessibleName('Notificaciones');
    await page.reload();
    await expect(page.getByText('No tienes notificaciones sin leer.')).toBeVisible();
    await expect(page.getByRole('main').getByText('Sin leer', { exact: true })).toHaveCount(0);
  });

  test('ni un visitante ni otra cuenta acceden al partido no público', async ({ page }) => {
    for (const user of [null, outsider]) {
      if (user) await login(page, user);
      await page.goto(matchPath);
      await expect(page.getByRole('main').getByRole('alert')).toBeVisible();
      await expect(page.getByText(recipient.name)).toHaveCount(0);
    }
  });
});

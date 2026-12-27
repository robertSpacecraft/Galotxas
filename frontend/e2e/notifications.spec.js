import { expect, test } from '@playwright/test';
import { createSessionApiClient, expectNoStoredAuth } from './support/sessionAuth.js';

const backendBaseURL = process.env.E2E_BACKEND_URL || 'http://127.0.0.1:8081';
const apiBaseURL = `${backendBaseURL}/api/v1`;
const password = 'E2E-password-123!';
// Categoría no pública cuyo calendario genera el seeder. `league-withdrawal` retira a E2E 1.
const categoryName = 'Liga retirada E2E';
const actor = { email: 'cup-player2.e2e@example.test', name: 'Pilotari Copa E2E 2' };
const outsider = { email: 'player1.e2e@example.test' };
// Cuenta activa sin perfil de jugador.
const admin = { email: 'admin.e2e@example.test' };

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
    await expect(bell(page)).toHaveAccessibleName(
      before > 1 ? new RegExp(`^Notificaciones, ${before - 1} sin leer`) : /^Notificaciones(?!.*sin leer)/,
    );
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
    // El panel solo enseña los avisos recientes, y otras especificaciones pueden haber creado más.
    await panel.getByRole('link', { name: 'Ver todas las notificaciones' }).click();
    await page.getByRole('main').getByRole('link', { name: 'Calendario disponible' }).first().click();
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
    await expect(bell(page)).toHaveAccessibleName(/^Notificaciones(?!.*sin leer)/);
    await page.reload();
    await expect(page.getByText('No tienes notificaciones sin leer.')).toBeVisible();
    await expect(page.getByRole('main').getByText('Sin leer', { exact: true })).toHaveCount(0);
  });

  test('un visitante no ve la campana ni consulta avisos, pero sí el contenido público', async ({ page }) => {
    const requests = [];
    page.on('request', (request) => {
      if (/\/api\/v1\/(updates|me\/notifications)/.test(request.url())) requests.push(request.url());
    });
    for (const path of ['/', '/noticias', '/torneos']) {
      await page.goto(path);
      await expect(page.getByRole('link', { name: 'Iniciar sesión' })).toBeVisible();
      await expect(bell(page)).toHaveCount(0);
      await page.waitForLoadState('networkidle');
    }
    expect(requests).toEqual([]);
    expect((await page.request.get(`${apiBaseURL}/updates`, { headers: { Accept: 'application/json' } })).status()).toBe(401);
    expect((await page.request.get(`${apiBaseURL}/news`)).status()).toBe(200);
  });

  test('una publicación real llega a una cuenta sin perfil de jugador y desaparece al ocultarla', async ({ page, playwright, browser, baseURL }) => {
    const request = await playwright.request.newContext();
    const session = await createSessionApiClient(request, { apiBaseURL, origin: baseURL, email: admin.email, password });
    const write = async (method, path, data) => {
      const response = await request.fetch(`${apiBaseURL}/admin/${path}`, { method, headers: session.headers(method), data });
      expect(response.ok()).toBe(true);

      return (await response.json()).data;
    };
    const suffix = Date.now();
    const season = await write('POST', 'seasons', { name: `Temporada ${suffix}`, status: 'planned', is_public: true });
    const championshipData = {
      season_id: season.id, name: `Trofeo ${suffix}`, type: 'singles', status: 'pending', registration_status: 'closed', is_public: true,
    };
    const championship = await write('POST', 'championships', championshipData);

    await login(page, admin);
    await expect(bell(page)).toHaveAccessibleName('Notificaciones, hay novedades del club');
    const panel = page.getByRole('region', { name: 'Notificaciones' });
    // Un fallo al confirmar no impide leer ni apaga el punto.
    await page.route('**/api/v1/updates/seen', (route) => route.abort(), { times: 1 });
    await bell(page).click();
    await expect(panel.getByRole('listitem').first()).toBeVisible();
    await page.waitForLoadState('networkidle');
    await expect(bell(page)).toHaveAccessibleName('Notificaciones, hay novedades del club');
    // Consultar solo las personales tampoco.
    await panel.getByRole('tab', { name: 'Personales' }).click();
    await page.waitForLoadState('networkidle');
    await expect(bell(page)).toHaveAccessibleName('Notificaciones, hay novedades del club');
    await panel.getByRole('tab', { name: 'Novedades del club' }).click();
    await expect(bell(page)).toHaveAccessibleName('Notificaciones');
    await expect(panel.getByRole('tab', { name: 'Novedades del club' })).toHaveAttribute('aria-selected', 'true');
    const notice = panel.getByRole('listitem').filter({ hasText: championship.name });
    await expect(notice).toContainText('Fecha de publicación');
    await notice.getByRole('link', { name: 'Nuevo campeonato' }).click();
    await expect(page).toHaveURL(new RegExp(`/torneos/${championship.id}$`));
    await expect(panel).toBeHidden();
    await expect(page.getByRole('heading', { name: championship.name })).toBeVisible();

    await write('PUT', `championships/${championship.id}`, { ...championshipData, is_public: false });
    const reloaded = page.waitForResponse((response) => response.url().endsWith('/api/v1/updates'));
    await bell(page).click();
    expect((await reloaded).status()).toBe(200);
    await expect(panel.getByRole('status')).toHaveCount(0);
    await expect(notice).toHaveCount(0);
    // La consulta vale en otro dispositivo, y una publicación posterior vuelve a avisar.
    const device = await browser.newContext({ baseURL });
    const other = await device.newPage();
    const indicators = () => other.waitForResponse((response) => response.url().endsWith('/unread-count'));
    const [first] = await Promise.all([indicators(), login(other, admin)]);
    expect((await first.json()).data.has_new_club_updates).toBe(false);
    await write('POST', 'championships', { ...championshipData, name: `Segundo ${suffix}` });
    await Promise.all([indicators(), other.reload()]);
    await expect(bell(other)).toHaveAccessibleName('Notificaciones, hay novedades del club');
    await device.close();
    // El panel no guarda nada y las personales siguen a un paso.
    await panel.getByRole('tab', { name: 'Personales' }).click();
    await expect(panel.getByRole('link', { name: 'Ver todas las notificaciones' })).toBeVisible();
    await expectNoStoredAuth(page);
    await request.dispose();
  });

  test('las veinte novedades de los cinco tipos se adaptan, se recorren con teclado y enlazan', async ({ page }, testInfo) => {
    const long = 'Campeonato autonómico de galotxas por parejas mixtas, edición conmemorativa';
    const context = { category_name: 'Primera', championship_name: long };
    const target = { type: 'category', id: 1 };
    const kinds = [
      ['news.published', { title: 'Comunicado: horarios de la cancha en agosto' }, { type: 'news', slug: 'comunicado' }, '/noticias/comunicado'],
      ['championship.published', { championship_name: long }, { type: 'championship', id: 1 }, '/torneos/1'],
      ['category.published', context, target, '/categories/1'],
      ['league.result_officialized', context, target, '/categories/1/standings'],
      ['cup.result_officialized', context, target, '/categories/1/cup'],
    ];
    const data = Array.from({ length: 20 }, (_, index) => {
      const [type, itemContext, itemTarget] = kinds[index % kinds.length];

      return { type, occurred_at: '2026-10-02T09:00:00.000000Z', context: itemContext, target: itemTarget };
    });
    await page.route('**/api/v1/updates', async (route) => {
      const response = await route.fetch();
      await route.fulfill({ response, json: { message: null, data } });
    });
    let indicators;
    await page.route('**/api/v1/me/notifications/unread-count', async (route) => {
      const response = await route.fetch();
      await route.fulfill({ response, json: { message: null, data: indicators } });
    });
    await page.route('**/api/v1/updates/seen', (route) => route.abort());
    indicators = { unread_count: 0, has_new_club_updates: false };
    await login(page, recipient);
    const panel = page.getByRole('region', { name: 'Notificaciones' });

    for (const [width, height] of [[320, 640], [360, 740], [768, 1024], [1440, 900]]) {
      await page.setViewportSize({ width, height });
      let bellBox;
      for (const [unread, hasNew, label] of [
        [0, false, 'Notificaciones'], [0, true, 'Notificaciones, hay novedades del club'],
        [3, false, 'Notificaciones, 3 sin leer'], [120, true, 'Notificaciones, 120 sin leer, hay novedades del club'],
      ]) {
        indicators = { unread_count: unread, has_new_club_updates: hasNew };
        await page.reload();
        await expect(bell(page)).toHaveAccessibleName(label);
        const box = await bell(page).boundingBox();
        bellBox ??= box;
        expect(box).toEqual(bellBox);
        const marks = await bell(page).locator('span').evaluateAll((spans) => spans.map((span) => span.getBoundingClientRect().toJSON()));
        expect(marks).toHaveLength(Number(unread > 0) + Number(hasNew));
        if (marks.length === 2) expect(marks[1].top >= marks[0].bottom || marks[1].right <= marks[0].left).toBe(true);
        await page.screenshot({ path: testInfo.outputPath(`indicador-${unread}-${hasNew}-${width}.png`), clip: { x: 0, y: 0, width, height: 170 } });
        await expectNoOverflow(page);
      }
      await bell(page).focus();
      await page.keyboard.press('Enter');
      await expect(panel.getByRole('tab', { name: 'Personales' })).toHaveAttribute('aria-selected', 'true');
      await page.screenshot({ path: testInfo.outputPath(`personales-${width}.png`) });
      await page.keyboard.press('Tab');
      await page.keyboard.press('ArrowRight');
      await expect(panel.getByRole('tab', { name: 'Novedades del club' })).toBeFocused();
      await expect(panel.getByRole('listitem')).toHaveCount(20);
      await expect(panel).toBeInViewport({ ratio: 1 });
      await expectNoOverflow(page);
      expect(await panel.locator('a, button').evaluateAll((controls) => (
        controls.filter((control) => control.getBoundingClientRect().height < 44).map(({ textContent }) => textContent)
      ))).toEqual([]);
      await page.screenshot({ path: testInfo.outputPath(`novedades-${width}.png`) });
      await panel.getByRole('link').last().focus();
      await expect(panel.getByRole('link').last()).toBeInViewport();
      await page.keyboard.press('Escape');
      await expect(panel).toBeHidden();
      await expect(bell(page)).toBeFocused();
    }

    for (const [index, [, , , path]] of kinds.entries()) {
      await bell(page).click();
      await panel.getByRole('tab', { name: 'Novedades del club' }).click();
      await panel.getByRole('listitem').nth(index).getByRole('link').click();
      await expect(page).toHaveURL(new RegExp(`${path}$`));
      await expect(panel).toBeHidden();
    }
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

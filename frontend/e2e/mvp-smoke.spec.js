import { expect, test } from '@playwright/test';
import {
  collectConsoleErrors,
  expectHttpOnlySessionCookie,
  expectNoStoredAuth,
  spaSessionCookie,
} from './support/sessionAuth.js';

const adminBaseURL = process.env.E2E_BACKEND_URL || 'http://127.0.0.1:8081';

const credentials = {
  admin: {
    email: 'admin.e2e@example.test',
    password: 'E2E-password-123!',
  },
  player1: {
    email: 'player1.e2e@example.test',
    password: 'E2E-password-123!',
  },
  player2: {
    email: 'player2.e2e@example.test',
    password: 'E2E-password-123!',
  },
};

const watchCriticalConsoleErrors = (page) => {
  const errors = [];

  collectConsoleErrors(page, errors);

  return () => expect(errors, `Errores críticos de consola: ${errors.join('\n')}`).toEqual([]);
};

const login = async (page, user) => {
  await page.goto('/login');
  await page.getByLabel('Correo Electrónico').fill(user.email);
  await page.getByLabel('Contraseña').fill(user.password);
  await page.getByRole('button', { name: 'Iniciar Sesión' }).click();

  await expect(page).toHaveURL(/\/player$/);
  await expect(page.getByRole('heading', { name: 'Panel de Control' })).toBeVisible();
  await expectNoStoredAuth(page);
  await expectHttpOnlySessionCookie(page);
};

const logout = async (page) => {
  await page.getByRole('button', { name: 'Salir' }).click();
  await expect(
    page.getByRole('group', { name: 'Cuenta' }).getByRole('link', { name: 'Iniciar sesión' }),
  ).toBeVisible();
  await expectNoStoredAuth(page);
};

const fillScore = async (page, homeScore, awayScore) => {
  await page.getByRole('spinbutton', { name: 'Pilotari E2E 1' }).fill(String(homeScore));
  await page.getByRole('spinbutton', { name: 'Pilotari E2E 2' }).fill(String(awayScore));
};

const watchResultWrites = (page) => {
  const writes = [];
  page.on('request', (request) => {
    const operation = request.url().match(/\/matches\/\d+\/((?:submit|confirm|dispute)-result)$/)?.[1];
    if (request.method() === 'POST' && operation) {
      writes.push({ operation, body: request.postDataJSON() });
    }
  });

  return writes;
};

const expectStandings = async (page, categoryPath, expected) => {
  const response = await page.request.get(`${adminBaseURL}/api/v1${categoryPath}/standings`);
  expect(response.ok()).toBe(true);
  const row = (await response.json()).data.find((item) => item.public_display_name === 'Pilotari E2E 1');
  expect(row).toMatchObject(expected);
};

test.describe.serial('smoke narrativo del MVP', () => {
  let confirmationMatchPath;
  let reviewMatchPath;
  let publicChampionshipPath;
  let publicCategoryPath;
  let publicStandingsPath;
  let publicSchedulePath;
  let publicMatchPath;

  test('la navegación pública de escritorio conecta Inicio, Competición y sus destinos', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await page.goto('/');
    await expect(page.getByRole('heading', { name: 'Galotxes en Monóvar' })).toBeVisible();
    const editorialNavigation = page.getByRole('list', { name: 'Navegación editorial' });
    const accountArea = page.getByRole('group', { name: 'Cuenta' });

    await expect(editorialNavigation.getByRole('link')).toHaveCount(2);
    await expect(editorialNavigation.getByRole('link', { name: 'Inicio' })).toBeVisible();
    await expect(editorialNavigation.getByRole('link', { name: 'Noticias' }))
      .toHaveAttribute('href', '/noticias');
    const competitionButton = editorialNavigation.getByRole('button', { name: 'Competición' });
    await expect(competitionButton).toBeVisible();
    await expect(editorialNavigation.getByRole('button', { name: 'Aprende' })).toBeVisible();
    await expect(editorialNavigation.getByRole('button', { name: 'Club' })).toBeVisible();
    await expect(editorialNavigation.getByRole('link', { name: 'Torneos' })).toHaveCount(0);
    await expect(editorialNavigation.getByRole('link', { name: 'Rankings' })).toHaveCount(0);
    await expect(accountArea.getByRole('link', { name: 'Iniciar sesión' })).toBeVisible();

    await competitionButton.click();
    await expect(editorialNavigation.getByRole('link', { name: 'Vista general' }))
      .toHaveAttribute('href', '/competicion');
    await expect(editorialNavigation.getByRole('link', { name: 'Campeonatos' }))
      .toHaveAttribute('href', '/torneos');
    await expect(editorialNavigation.getByRole('link', { name: 'Rankings' }))
      .toHaveAttribute('href', '/rankings');
    await editorialNavigation.getByRole('link', { name: 'Vista general' }).click();
    await expect(page).toHaveURL(/\/competicion$/);
    await expect(page.getByRole('heading', { name: 'Competición', level: 1 })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Temporada en curso', level: 2 }))
      .toBeVisible();
    await expect(page.getByRole('heading', { name: 'Temporada E2E 2026', level: 3 }))
      .toBeVisible();
    await expect(page.getByRole('heading', { name: 'Campeonato Individual E2E', level: 4 }))
      .toBeVisible();
    await expect(page.getByText('Activa', { exact: true })).toBeVisible();
    await expect(page.getByText('Activo', { exact: true })).toBeVisible();
    await expect(page.getByText('1/1/2026', { exact: true })).toBeVisible();
    await expect(page.getByText('31/12/2026', { exact: true })).toBeVisible();
    await expect(page.getByText('is_public', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Ranking histórico', level: 2 })).toBeVisible();
    await expect(page.getByText('Todavía no hay datos disponibles en el ranking histórico.'))
      .toBeVisible();
    await expect(page.getByRole('link', { name: 'Ver ranking completo' }))
      .toHaveAttribute('href', '/rankings');
    await expect(page.getByRole('heading', { name: 'Explora los campeonatos', level: 2 }))
      .toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Ver todos los campeonatos' }))
      .toHaveAttribute('href', '/torneos');
    await expect(page).toHaveTitle('Competición | Club Galotxes Monòver');
    await expect(page.locator('meta[name="description"]')).toHaveAttribute(
      'content',
      'Consulta temporadas y campeonatos públicos, calendarios, resultados y clasificaciones de Galotxas.',
    );

    await page.getByRole('link', { name: 'Ver campeonato: Campeonato Individual E2E' }).click();
    await expect(page).toHaveURL(/\/torneos\/\d+$/);
    await expect(page.getByRole('heading', { name: 'Campeonato Individual E2E', level: 1 }))
      .toBeVisible();

    await competitionButton.click();
    await editorialNavigation.getByRole('link', { name: 'Campeonatos' }).click();
    await expect(page).toHaveURL(/\/torneos$/);
    await expect(page.getByRole('heading', { name: 'Campeonatos', level: 1 })).toBeVisible();

    await competitionButton.click();
    await editorialNavigation.getByRole('link', { name: 'Rankings' }).click();
    await expect(page).toHaveURL(/\/rankings$/);
    await expect(page.getByRole('heading', { name: 'Rankings de Galotxas', level: 1 })).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Histórico' }))
      .toHaveAttribute('aria-selected', 'true');
    await page.getByRole('tab', { name: 'Temporada' }).click();
    await expect(page.getByRole('combobox', { name: 'Temporada', exact: true }))
      .toHaveValue(/\d+/);
    await page.getByRole('tab', { name: 'Campeonato' }).click();
    await expect(page.getByRole('combobox', { name: 'Temporada del campeonato' }))
      .toHaveValue(/\d+/);
    await expect(page.getByRole('combobox', { name: 'Campeonato', exact: true }))
      .toHaveValue(/\d+/);
    await page.getByRole('tab', { name: 'Categoría' }).click();
    await expect(page.getByRole('combobox', { name: 'Temporada de la categoría' }))
      .toHaveValue(/\d+/);
    await expect(page.getByRole('combobox', { name: 'Campeonato de la categoría' }))
      .toHaveValue(/\d+/);
    await expect(page.getByRole('combobox', { name: 'Categoría', exact: true }))
      .toHaveValue(/\d+/);

    assertNoConsoleErrors();
  });

  test('las rutas de cuenta y la página CMS publicada siguen accesibles', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await page.goto('/register');
    const playerToggle = page.getByRole('checkbox', { name: 'Soy jugador' });
    await expect(playerToggle).not.toBeChecked();
    await playerToggle.check();
    await expect(page.getByLabel('Apodo (Nickname)')).toBeVisible();
    await expect(page.getByRole('spinbutton', { name: 'Nivel de juego (1-10)', exact: true })).toBeVisible();

    await page.goto('/forgot-password');
    await expect(page.getByLabel('Correo Electrónico')).toBeVisible();

    await page.goto('/torneos');
    await expect(page.getByRole('heading', { name: 'Campeonatos', level: 1 })).toBeVisible();
    await expect(page.getByText(/En construcción/)).toHaveCount(0);

    await page.goto('/contenidos');
    await expect(page).toHaveURL(/\/contenidos$/);
    await expect(page.getByRole('heading', { name: 'Contenidos' })).toBeVisible();

    const publishedPage = page.getByRole('article').filter({ hasText: 'Contenido E2E publicado' });
    await expect(publishedPage).toBeVisible();
    await publishedPage.getByRole('link', { name: 'Ver contenido' }).click();

    await expect(page).toHaveURL(/\/contenidos\/e2e-publicada$/);
    await expect(page.getByRole('heading', { name: 'Contenido E2E publicado' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Escenario público E2E' })).toBeVisible();
    await expect(page.getByText('Este contenido procede exclusivamente de la base temporal E2E.')).toBeVisible();
    await expect(page.getByRole('alert')).toHaveCount(0);

    assertNoConsoleErrors();
  });

  test('Competición permanece activa en la landing y sus destinos secundarios', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    for (const [pathname, currentValue] of [
      ['/competicion', 'page'],
      ['/torneos', null],
      ['/rankings', null],
    ]) {
      await page.goto(pathname);
      const editorialNavigation = page.getByRole('list', { name: 'Navegación editorial' });
      const competitionButton = editorialNavigation.getByRole('button', { name: 'Competición' });

      await expect(competitionButton).toHaveClass(/navItemActive/);
      await expect(competitionButton).not.toHaveAttribute('aria-current');
      await competitionButton.click();

      const currentChildName = {
        '/competicion': 'Vista general',
        '/torneos': 'Campeonatos',
        '/rankings': 'Rankings',
      }[pathname];
      await expect(editorialNavigation.getByRole('link', { name: currentChildName }))
        .toHaveAttribute('aria-current', currentValue || 'page');
    }

    assertNoConsoleErrors();
  });

  test('Aprende conecta landing, Manual, documentos, referencias y 404 segura', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);
    let releaseLearnModule;
    const learnModuleGate = new Promise((resolve) => {
      releaseLearnModule = resolve;
    });

    await page.route('**/src/pages/Learn/LearnPage.jsx*', async (route) => {
      await learnModuleGate;
      await route.continue();
    });

    await page.goto('/');
    const editorialNavigation = page.getByRole('list', { name: 'Navegación editorial' });
    const learnNavigationButton = editorialNavigation.getByRole('button', { name: 'Aprende' });

    await learnNavigationButton.click();
    const learnNavigationLink = editorialNavigation.getByRole('link', { name: 'Aprende a jugar' });
    await learnNavigationLink.click();
    const routeLoading = page.getByRole('status');
    await expect(routeLoading).toContainText('Cargando Aprende a jugar');
    await expect(page.locator('main')).toHaveCount(1);
    await expect(page.locator('main h1')).toHaveCount(0);
    await expect(page.getByText('Página no encontrada')).toHaveCount(0);
    releaseLearnModule();

    await expect(page).toHaveURL(/\/aprende-a-jugar$/);
    await expect(page.getByRole('heading', { name: 'Aprende a jugar', level: 1 })).toBeVisible();
    await expect(page.locator('h1')).toHaveCount(1);
    await expect(learnNavigationButton).toHaveClass(/navItemActive/);
    await expect(editorialNavigation.getByRole('link', {
      name: 'Aprende a jugar',
      includeHidden: true,
    })).toHaveAttribute('aria-current', 'page');
    await expect(editorialNavigation.getByRole('button', { name: 'Competición' }))
      .not.toHaveAttribute('aria-current');
    await expect(page).toHaveTitle('Aprende a jugar | Club Galotxes Monòver');
    await expect(page.getByText(/40 documentos organizados en 4 colecciones/)).toBeVisible();

    const manualAccess = page.getByRole('link', { name: 'Consultar el Manual' });
    await manualAccess.focus();
    await expect(manualAccess).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual$/);
    await expect(page.getByRole('heading', { name: 'Manual', level: 1 })).toBeVisible();
    await expect(page.locator('main ol a[href^="/aprende-a-jugar/manual/"]')).toHaveCount(40);
    await expect(page.getByRole('navigation', { name: 'Colecciones del Manual' }).getByRole('link'))
      .toHaveCount(4);
    await expect(learnNavigationButton).toHaveClass(/navItemActive/);
    await expect(editorialNavigation.getByRole('link', {
      name: 'Manual y reglas',
      includeHidden: true,
    })).toHaveAttribute('aria-current', 'page');

    await page.getByRole('link', { name: 'Modelo de la cancha', exact: true }).click();
    await expect(page.getByText('Documento 1 de 8 en Reglamento')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Siguiente: Reglamento' })).toBeVisible();
    await expect(page.getByText('Anterior', { exact: true })).toHaveCount(0);
    await page.getByRole('navigation', { name: 'Contexto del Manual' })
      .getByRole('link', { name: 'Reglamento', exact: true }).click();
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual#manual-reglamento$/);
    await expect(page.getByRole('heading', { name: 'Reglamento', level: 2 })).toBeVisible();

    const regulationLink = page.getByRole('link', { name: 'El saque', exact: true });
    await regulationLink.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual\/reglamento\/saque$/);
    await expect(page.getByRole('heading', { name: 'El saque', level: 1 })).toBeVisible();
    await expect(page.locator('h1')).toHaveCount(1);
    await expect(page.getByText('REG-003', { exact: true })).toBeVisible();
    await expect(page.getByText('Documento 3 de 8 en Reglamento')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Anterior: Reglamento' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Siguiente: Desarrollo de una jugada' })).toBeVisible();

    const contentsNavigation = page.getByRole('navigation', { name: 'En este documento' });
    const objectiveHeading = page.getByRole('heading', { name: '2. Objetivo del saque', level: 2 });
    await contentsNavigation.getByRole('link', { name: '2. Objetivo del saque' }).click();
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual\/reglamento\/saque#2-objetivo-del-saque$/);
    await expect(objectiveHeading).toBeFocused();

    await page.goto('/aprende-a-jugar/manual/reglamento/saque#3-saque-en-modalidad-individual');
    const directFragmentHeading = page.getByRole('heading', {
      name: '3. Saque en modalidad individual',
      level: 2,
    });
    await expect(directFragmentHeading).toBeVisible();
    await page.reload();
    await expect(page).toHaveURL(
      /\/aprende-a-jugar\/manual\/reglamento\/saque#3-saque-en-modalidad-individual$/,
    );
    await expect(directFragmentHeading).toBeVisible();

    const realReference = page.getByRole('link', { name: 'REG-002 – Reglamento' }).first();
    await realReference.focus();
    await expect(realReference).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual\/reglamento\/reglamento$/);
    await expect(page.getByRole('heading', { name: 'Reglamento', level: 1 })).toBeVisible();

    await page.getByRole('navigation', { name: 'Contexto del Manual' })
      .getByRole('link', { name: 'Reglamento', exact: true }).click();
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual#manual-reglamento$/);
    await page.getByRole('link', { name: 'Pilota', exact: true }).click();
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual\/conceptos\/elementos\/pilota$/);
    await expect(page.getByRole('heading', { name: 'Pilota', level: 1 })).toBeVisible();
    await expect(page.getByText(/pilota/).first()).toBeVisible();

    await expect(page.getByText('Documento 1 de 12 en Conceptos — Elementos')).toBeVisible();
    await expect(page.getByText('Anterior', { exact: true })).toHaveCount(0);
    await page.getByRole('navigation', { name: 'Contexto del Manual' })
      .getByRole('link', { name: 'Conceptos — Elementos', exact: true }).click();
    await expect(page).toHaveURL(/\/aprende-a-jugar\/manual#manual-conceptos-elementos$/);
    await page.getByRole('link', { name: 'Sistema de puntuación', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Sistema de puntuación', level: 1 })).toBeVisible();
    const scoreTable = page.getByRole('table');
    const tableRegion = page.getByRole('region', { name: 'Tabla con desplazamiento horizontal' });
    await expect(scoreTable.getByRole('columnheader', { name: 'Puntuación' })).toBeVisible();
    await expect(scoreTable.getByRole('cell', { name: 'Quinse' })).toBeVisible();

    for (const width of [320, 375, 768, 1024, 1280, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect.poll(() => page.evaluate(
        () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
      )).toBe(true);
      await expect(tableRegion).toBeVisible();
      expect(await tableRegion.evaluate((element) => {
        const rect = element.getBoundingClientRect();
        return rect.left >= 0 && rect.right <= document.documentElement.clientWidth + 0.5;
      })).toBe(true);
    }

    await page.setViewportSize({ width: 1280, height: 900 });
    await page.evaluate(() => {
      document.body.style.zoom = '200%';
    });
    await expect.poll(() => page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    )).toBe(true);
    await page.evaluate(() => {
      document.body.style.zoom = '';
    });

    await page.getByRole('link', { name: 'Siguiente: Modalidad por parejas' }).click();
    await page.getByRole('link', { name: 'Siguiente: Casos especiales' }).click();
    await expect(page.getByText('Documento 8 de 8 en Reglamento')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Anterior: Modalidad por parejas' })).toBeVisible();
    await expect(page.getByText('Siguiente', { exact: true })).toHaveCount(0);

    for (const pathname of [
      '/aprende-a-jugar/manual/reglamento/inexistente',
      '/aprende-a-jugar/manual/conceptos/instalaciones/cancha',
    ]) {
      await page.goto(pathname);
      await expect(page).toHaveURL(new RegExp(`${pathname}$`));
      await expect(page.getByRole('heading', { name: 'Página no encontrada', level: 1 })).toBeVisible();
      await expect(page.locator('meta[name="robots"]'))
        .toHaveAttribute('content', 'noindex, nofollow');
      await expect(page.getByText(/Borrador|sourcePath/)).toHaveCount(0);
    }

    assertNoConsoleErrors();
  });

  test('la landing común de Competición es responsive y navegable por teclado', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await page.goto('/competicion');
    const season = page.getByRole('region', { name: 'Temporada E2E 2026' });
    const championship = page.getByRole('article', { name: 'Campeonato Individual E2E' });

    await expect(season).toBeVisible();
    await expect(championship).toBeVisible();

    for (const width of [320, 390, 768, 1024, 1440]) {
      await page.setViewportSize({ width, height: 900 });

      const globalTournamentLink = page.getByRole('link', { name: 'Ver todos los campeonatos' });
      await expect(globalTournamentLink).toBeVisible();

      const layoutState = await globalTournamentLink.evaluate((link) => {
        const rect = link.getBoundingClientRect();

        return {
          actionIsLegible: rect.width > 0
            && rect.height >= 44
            && rect.left >= 0
            && rect.right <= document.documentElement.clientWidth + 0.5
            && link.scrollWidth <= link.clientWidth,
          hasHorizontalOverflow:
            document.documentElement.scrollWidth > document.documentElement.clientWidth,
        };
      });

      expect(layoutState, `Landing de Competición a ${width}px`).toEqual({
        actionIsLegible: true,
        hasHorizontalOverflow: false,
      });

      const dynamicBlocksAreLegible = await Promise.all(
        [season, championship].map((block) => block.evaluate((element) => {
          const rect = element.getBoundingClientRect();

          return rect.width > 0
            && rect.left >= 0
            && rect.right <= document.documentElement.clientWidth + 0.5
            && element.scrollWidth <= element.clientWidth;
        })),
      );

      expect(dynamicBlocksAreLegible, `Jerarquía dinámica a ${width}px`).toEqual([true, true]);
    }

    await page.setViewportSize({ width: 1280, height: 900 });
    const accountLink = page
      .getByRole('group', { name: 'Cuenta' })
      .getByRole('link', { name: 'Iniciar sesión' });
    const championshipLink = page
      .getByRole('link', { name: 'Ver campeonato: Campeonato Individual E2E' });
    const globalTournamentLink = page
      .getByRole('link', { name: 'Ver todos los campeonatos' });

    await accountLink.focus();
    await page.keyboard.press('Tab');
    await expect(championshipLink).toBeFocused();
    await expect(championshipLink.locator('a, button, input, select, textarea')).toHaveCount(0);

    const focusStyle = await championshipLink.evaluate((link) => {
      const style = getComputedStyle(link);

      return { outlineStyle: style.outlineStyle, outlineWidth: style.outlineWidth };
    });

    expect(focusStyle).toEqual({ outlineStyle: 'solid', outlineWidth: '3px' });
    await page.keyboard.press('Tab');
    await expect(globalTournamentLink).toBeFocused();
    await championshipLink.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/torneos\/\d+$/);

    assertNoConsoleErrors();
  });

  test('los CTA principales de Home abren Competición y Aprende', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await page.goto('/');
    await page.getByRole('link', { name: 'Ver competición' }).first().click();

    await expect(page).toHaveURL(/\/competicion$/);
    await expect(page.getByRole('heading', { name: 'Competición' })).toBeVisible();

    await page.goto('/');
    await page.getByRole('link', { name: 'Aprender a jugar' }).click();
    await expect(page).toHaveURL(/\/aprende-a-jugar$/);
    await expect(page.getByRole('heading', { name: 'Aprende a jugar', level: 1 })).toBeVisible();

    assertNoConsoleErrors();
  });

  test('el recorrido público conecta Inicio, campeonato, categoría, clasificación, calendario y partido', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await page.goto('/');
    const competitionNavigation = page.getByRole('list', { name: 'Navegación editorial' });
    await competitionNavigation.getByRole('button', { name: 'Competición' }).click();
    await competitionNavigation.getByRole('link', { name: 'Vista general' }).click();
    await page.getByRole('link', { name: 'Ver campeonato: Campeonato Individual E2E' }).click();
    await expect(page.getByRole('heading', { name: 'Campeonato Individual E2E' })).toBeVisible();
    publicChampionshipPath = new URL(page.url()).pathname;
    await expect(page.getByRole('link', { name: 'Clasificación' }))
      .toHaveAttribute('href', /\/categories\/\d+\/standings$/);
    await expect(page.getByRole('link', { name: 'Calendario y resultados' }))
      .toHaveAttribute('href', /\/categories\/\d+\/schedule$/);
    await page.getByRole('link', { name: 'Ver categoría' }).click();
    await expect(page.getByRole('heading', { name: 'Individual E2E', exact: true })).toBeVisible();
    publicCategoryPath = new URL(page.url()).pathname;
    await expect(page.getByRole('link', { name: 'Resumen' })).toHaveAttribute('aria-current', 'page');

    const standingsResponsePromise = page.waitForResponse(
      (response) => /\/api\/v1\/categories\/\d+\/standings$/.test(response.url()),
    );
    await page.getByRole('link', { name: 'Clasificación' }).click();
    const standingsPayload = await (await standingsResponsePromise).json();
    await expect(page).toHaveURL(/\/categories\/\d+\/standings$/);
    publicStandingsPath = new URL(page.url()).pathname;
    await expect(page.getByRole('heading', { name: 'Clasificación de Individual E2E' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Clasificación' })).toHaveAttribute('aria-current', 'page');
    expect(standingsPayload.data[0]).toHaveProperty('public_display_name', 'Pilotari E2E 1');
    expect(standingsPayload.data[0]).not.toHaveProperty('entry_id');
    expect(standingsPayload.data[0]).not.toHaveProperty('name');
    expect(standingsPayload.data[0]).not.toHaveProperty('player');

    const scheduleResponsePromise = page.waitForResponse(
      (response) => /\/api\/v1\/categories\/\d+\/schedule$/.test(response.url()),
    );
    await page.getByRole('link', { name: 'Calendario y resultados' }).click();
    const schedulePayload = await (await scheduleResponsePromise).json();

    await expect(page).toHaveURL(/\/categories\/\d+\/schedule$/);
    publicSchedulePath = new URL(page.url()).pathname;
    await expect(page.getByRole('heading', { name: 'Calendario y resultados de Individual E2E' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Calendario y resultados' })).toHaveAttribute('aria-current', 'page');
    await expect(page.getByRole('heading', { name: 'Jornada E2E Confirmación' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Jornada E2E Discrepancia' })).toBeVisible();
    await expect(page.getByText('Pilotari E2E 1')).toHaveCount(2);
    await expect(page.getByText('Pilotari E2E 2')).toHaveCount(2);
    await expect(page.getByText('Pista: Pista E2E')).toHaveCount(2);
    await expect(page.getByText('No hay jornadas configuradas todavía.')).toHaveCount(0);
    expect(schedulePayload.data[0].matches[0].home_entry).toEqual({
      entry_type: 'player',
      public_display_name: 'Pilotari E2E 1',
    });
    expect(schedulePayload.data[0].matches[0].away_entry).toEqual({
      entry_type: 'player',
      public_display_name: 'Pilotari E2E 2',
    });

    const matchResponsePromise = page.waitForResponse(
      (response) => /\/api\/v1\/matches\/\d+$/.test(response.url()),
    );
    await page.getByRole('link', { name: 'Ver partido: Pilotari E2E 1 contra Pilotari E2E 2' }).first().click();
    const matchPayload = await (await matchResponsePromise).json();
    await expect(page).toHaveURL(/\/matches\/\d+$/);
    publicMatchPath = new URL(page.url()).pathname;
    await expect(page.getByRole('heading', { name: 'Detalles de la partida' })).toBeVisible();
    await expect(page.getByLabel('Pilotari E2E 1 contra Pilotari E2E 2')).toBeVisible();
    await expect(page.getByRole('link', { name: '← Volver al calendario de la categoría' }))
      .toHaveAttribute('href', publicSchedulePath);
    expect(matchPayload.data.home_entry).toEqual({
      entry_type: 'player',
      public_display_name: 'Pilotari E2E 1',
    });
    expect(matchPayload.data).not.toHaveProperty('home_entry_id');
    expect(matchPayload.data).not.toHaveProperty('winner_entry_id');
    expect(JSON.stringify(matchPayload)).not.toContain('player1.e2e@example.test');

    assertNoConsoleErrors();
  });

  test('el calendario público consume también la proyección cerrada de equipos', async ({ page }) => {
    await page.route('**/api/v1/categories/*/schedule', (route) => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        message: null,
        data: [{
          id: 9901,
          category_id: 1,
          name: 'Jornada de dobles',
          slug: 'jornada-dobles',
          type: 'league',
          order: 1,
          status: null,
          matches: [{
            id: 9902,
            scheduled_date: null,
            status: 'scheduled',
            home_score: null,
            away_score: null,
            home_entry: { entry_type: 'team', public_display_name: 'Equip Blau' },
            away_entry: { entry_type: 'team', public_display_name: 'Equip Roig' },
            venue: null,
          }],
        }],
      }),
    }));

    await page.goto(publicSchedulePath);

    await expect(page.getByText('Equip Blau')).toBeVisible();
    await expect(page.getByText('Equip Roig')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Ver partido: Equip Blau contra Equip Roig' }))
      .toBeVisible();
  });

  test('la rama deportiva completa evita overflow documental y conserva foco visible', async ({ page }) => {
    const paths = [
      '/competicion',
      '/torneos',
      publicChampionshipPath,
      publicCategoryPath,
      publicStandingsPath,
      publicSchedulePath,
      publicMatchPath,
      '/rankings',
    ];

    for (const pathname of paths) {
      for (const width of [320, 375, 768, 1024, 1280, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(pathname);
        await expect(page.locator('h1')).toHaveCount(1);
        await expect.poll(() => page.evaluate(
          () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
        )).toBe(true);
      }
    }

    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(publicCategoryPath);
    const standingsLink = page.getByRole('link', { name: 'Clasificación' });
    await standingsLink.focus();
    await expect(standingsLink).toBeFocused();
    const focusStyle = await standingsLink.evaluate((link) => getComputedStyle(link).outlineStyle);
    expect(focusStyle).toBe('solid');

    await page.evaluate(() => {
      document.body.style.zoom = '200%';
    });
    await expect.poll(() => page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    )).toBe(true);
  });

  test('la navegación móvil permite recorrer enlaces públicos sin desbordamiento', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);
    await page.setViewportSize({ width: 390, height: 844 });

    await page.goto('/');
    const openMenu = page.getByRole('button', { name: 'Abrir menú de navegación' });
    await expect(openMenu).toBeVisible();
    await expect(openMenu).toHaveAttribute('aria-expanded', 'false');
    await expect(page.getByRole('button', { name: 'Competición', exact: true })).toBeHidden();

    await openMenu.click();
    const closeMenu = page.getByRole('button', { name: 'Cerrar menú de navegación' });
    await expect(closeMenu).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByRole('link', { name: 'Inicio', exact: true })).toBeVisible();
    const competitionButton = page.getByRole('button', { name: 'Competición', exact: true });
    await expect(competitionButton).toBeVisible();
    await expect(page.getByRole('button', { name: 'Aprende', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Club', exact: true })).toBeVisible();

    await competitionButton.click();
    await page.getByRole('link', { name: 'Vista general', exact: true }).click();
    await expect(page).toHaveURL(/\/competicion$/);
    await expect(page.getByRole('button', { name: 'Abrir menú de navegación' }))
      .toHaveAttribute('aria-expanded', 'false');
    await expect(page.getByRole('button', { name: 'Competición', exact: true })).toBeHidden();

    await page.getByRole('button', { name: 'Abrir menú de navegación' }).click();
    await page.getByRole('button', { name: 'Competición', exact: true }).focus();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Abrir menú de navegación' })).toBeFocused();
    await expect(page.getByRole('button', { name: 'Competición', exact: true })).toBeHidden();
    await page.keyboard.press('Tab');
    await expect(
      page.getByRole('group', { name: 'Cuenta' }).getByRole('link', { name: 'Iniciar sesión' }),
    ).toBeFocused();

    const hasNoHorizontalOverflow = await page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    );
    expect(hasNoHorizontalOverflow).toBe(true);

    assertNoConsoleErrors();
  });

  test('el Navbar evita overflow y solapamientos en la matriz responsive', async ({ page }) => {
    await login(page, credentials.player1);
    await page.goto('/');

    for (const width of [320, 375, 768, 1024, 1280, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expect(page.getByRole('navigation', { name: 'Navegación principal' })).toBeVisible();

      const layoutState = await page.evaluate(() => {
        const navbar = document.querySelector('nav[aria-label="Navegación principal"]');
        const visibleChildren = Array.from(navbar.children)
          .map((element) => ({
            display: getComputedStyle(element).display,
            rect: element.getBoundingClientRect(),
          }))
          .filter(({ display, rect }) => display !== 'none' && rect.width > 0 && rect.height > 0);

        const childrenOverlap = visibleChildren.some((child, index) => (
          visibleChildren.slice(index + 1).some((otherChild) => (
            child.rect.left < otherChild.rect.right
            && child.rect.right > otherChild.rect.left
            && child.rect.top < otherChild.rect.bottom
            && child.rect.bottom > otherChild.rect.top
          ))
        ));

        return {
          hasHorizontalOverflow:
            document.documentElement.scrollWidth > document.documentElement.clientWidth,
          childrenOverlap,
        };
      });

      expect(layoutState, `Estado responsive a ${width}px`).toEqual({
        hasHorizontalOverflow: false,
        childrenOverlap: false,
      });
    }
  });

  test('un token Bearer heredado se retira del navegador sin transmitirse', async ({ page }) => {
    const apiRequests = [];
    await page.route('**/api/v1/**', async (route) => {
      const request = route.request();
      apiRequests.push({ pathname: new URL(request.url()).pathname, headers: request.headers() });
      await route.continue();
    });
    await page.goto('/');
    await page.evaluate(() => {
      localStorage.setItem('token', 'e2e-legacy-token');
      localStorage.setItem('user', JSON.stringify({ email: 'legacy@example.test' }));
    });
    apiRequests.length = 0;

    await page.reload();

    await expect(
      page.getByRole('group', { name: 'Cuenta' }).getByRole('link', { name: 'Iniciar sesión' }),
    ).toBeVisible();
    await expectNoStoredAuth(page);
    expect(apiRequests.some(({ pathname }) => pathname === '/api/v1/auth/logout')).toBe(false);
    expect(apiRequests.filter(({ headers }) => headers.authorization)).toEqual([]);
    expect(JSON.stringify(apiRequests)).not.toContain('e2e-legacy-token');
  });

  test('un 403 ordinario conserva Cuenta y la sesión para peticiones posteriores', async ({ page }) => {
    const consoleErrors = [];
    collectConsoleErrors(page, consoleErrors);

    await login(page, credentials.player1);

    let forbiddenHeaders = null;
    await page.route('**/api/v1/me/rankings', async (route) => {
      forbiddenHeaders = route.request().headers();
      await route.fulfill({
        status: 403,
        contentType: 'application/json',
        body: JSON.stringify({
          message: 'No tienes permiso para consultar este recurso.',
          data: null,
        }),
      });
    });

    await page.getByRole('tab', { name: 'Rankings' }).click();

    await expect(page.getByText('No se pudieron cargar tus rankings en este momento.')).toBeVisible();
    await expect(
      page.getByRole('group', { name: 'Cuenta' }).getByRole('link', { name: 'Mi Panel' }),
    ).toBeVisible();
    await expectNoStoredAuth(page);
    expect(await spaSessionCookie(page)).toBeTruthy();
    expect(forbiddenHeaders.authorization).toBeUndefined();
    expect(forbiddenHeaders['x-galotxas-auth-mode']).toBe('session');

    await page.unroute('**/api/v1/me/rankings');
    const nextAuthenticatedRequest = page.waitForRequest('**/api/v1/me/rankings');
    await page.getByRole('tab', { name: 'Resumen' }).click();
    await page.getByRole('tab', { name: 'Rankings' }).click();

    const request = await nextAuthenticatedRequest;
    expect(request.headers().authorization).toBeUndefined();
    expect(request.headers()['x-galotxas-auth-mode']).toBe('session');
    await expect(
      page.getByRole('group', { name: 'Cuenta' }).getByRole('link', { name: 'Mi Panel' }),
    ).toBeVisible();

    expect(consoleErrors).toEqual([
      'Failed to load resource: the server responded with a status of 403 (Forbidden)',
    ]);
    expect(JSON.stringify(consoleErrors)).not.toMatch(/Bearer|csrf|@example\.test|Pilotari E2E/);
  });

  test('una URL desconocida muestra la 404 y permite volver a Inicio', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await page.goto('/cuenta/ruta-inexistente');
    await expect(page).toHaveURL(/\/cuenta\/ruta-inexistente$/);
    await expect(page.getByRole('heading', { name: 'Página no encontrada', level: 1 })).toBeVisible();
    await expect(page).toHaveTitle('Página no encontrada | Club Galotxes Monòver');
    await expect(page.locator('meta[name="robots"]'))
      .toHaveAttribute('content', 'noindex, nofollow');

    await page.getByRole('link', { name: 'Volver a Inicio' }).click();
    await expect(page).toHaveURL(/\/$/);
    await expect(page.getByRole('heading', { name: 'Galotxes en Monóvar' })).toBeVisible();
    await expect(page.locator('meta[name="robots"]')).toHaveCount(1);
    await expect(page.locator('meta[name="robots"]'))
      .toHaveAttribute('content', 'index, follow');

    assertNoConsoleErrors();
  });

  test('login real, Mi Panel y acceso a una acción pendiente', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await login(page, credentials.player1);
    await expect(page.getByRole('heading', { name: 'Datos de Usuario' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Perfil de Jugador' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Acciones pendientes' })).toBeVisible();
    await expect(page.getByLabel('2 acciones pendientes')).toBeVisible();

    await page.reload();
    await expect(page.getByRole('heading', { name: 'Panel de Control' })).toBeVisible();
    await expect(page.getByRole('group', { name: 'Cuenta' }).getByRole('link', { name: 'Mi Panel' }))
      .toBeVisible();
    await expect.poll(() => page.evaluate(() => localStorage.getItem('user'))).toBeNull();

    await page.getByRole('link', { name: 'Enviar resultado' }).first().click();
    await expect(page).toHaveURL(/\/matches\/\d+$/);
    confirmationMatchPath = new URL(page.url()).pathname;
    await expect(page.getByRole('heading', { name: 'Gestión del resultado' })).toBeVisible();

    assertNoConsoleErrors();
  });

  test('un participante valida directamente el resultado tras confirmarlo', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);
    const writes = watchResultWrites(page);

    await login(page, credentials.player1);
    await page.goto(confirmationMatchPath);
    await expect(page.getByRole('heading', { name: 'Enviar resultado' })).toBeVisible();
    await fillScore(page, 10, 7);
    const submit = page.getByRole('button', { name: 'Enviar resultado' });
    const dialog = page.getByRole('dialog', { name: 'Confirma el resultado' });

    // Recorrido con teclado: el foco queda en la ventana y vuelve a su origen.
    await submit.press('Enter');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByText('Pilotari E2E 1').locator('..')).toContainText('10');
    await expect(dialog.getByText('Pilotari E2E 2').locator('..')).toContainText('7');
    await expect(dialog).toContainText('El resultado quedará validado al confirmarlo');
    await expect(dialog.getByRole('button', { name: 'Cancelar' })).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(dialog.getByRole('button', { name: 'Confirmar resultado' })).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(submit).not.toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(submit).toBeFocused();

    await submit.click();
    await dialog.getByRole('button', { name: 'Cancelar' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('spinbutton', { name: 'Pilotari E2E 1' })).toHaveValue('10');
    await expect(page.getByRole('spinbutton', { name: 'Pilotari E2E 2' })).toHaveValue('7');
    expect(writes).toEqual([]);

    await page.setViewportSize({ width: 320, height: 640 });
    await submit.click();
    const box = await dialog.boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(320);
    await dialog.getByRole('button', { name: 'Confirmar resultado' }).click();

    await expect(page.getByText('Resultado validado.', { exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Gestión del resultado' })).toBeFocused();
    const score = page.getByLabel('Pilotari E2E 1 contra Pilotari E2E 2');
    await expect(score).toContainText('10');
    await expect(score).toContainText('7');
    await expect(page.getByRole('button', { name: 'Comunicar discrepancia' })).toHaveCount(0);
    expect(writes).toEqual([{
      operation: 'submit-result',
      body: { home_score: 10, away_score: 7, comment: null, confirmed: true },
    }]);
    await expectStandings(page, publicCategoryPath, { played: 1, wins: 1, games_diff: 3 });

    assertNoConsoleErrors();
  });

  test('el rival consulta el resultado validado sin confirmaciones pendientes', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);
    const writes = watchResultWrites(page);

    await login(page, credentials.player2);
    await expect(page.getByLabel('1 acciones pendientes')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Confirmar resultado' })).toHaveCount(0);

    await page.goto(confirmationMatchPath);
    await expect(page.getByRole('heading', { name: 'Resultado registrado' }).locator('..')).toContainText('10');
    await expect(page.getByRole('button', { name: /Confirmar/ })).toHaveCount(0);
    await expect(page.getByRole('spinbutton')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Comunicar discrepancia' })).toBeVisible();
    expect(writes).toEqual([]);

    assertNoConsoleErrors();
  });

  test('la discrepancia explícita deja el partido en revisión sin formulario editable', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);
    const writes = watchResultWrites(page);

    await login(page, credentials.player1);
    await expect(page.getByLabel('1 acciones pendientes')).toBeVisible();
    await page.getByRole('link', { name: 'Enviar resultado' }).click();
    await expect(page).toHaveURL(/\/matches\/\d+$/);
    reviewMatchPath = new URL(page.url()).pathname;
    await fillScore(page, 10, 6);
    await page.getByRole('button', { name: 'Enviar resultado' }).click();
    await page.getByRole('button', { name: 'Confirmar resultado' }).click();
    await expect(page.getByText('Resultado validado.', { exact: true })).toBeVisible();
    await expectStandings(page, publicCategoryPath, { played: 2, wins: 2, games_diff: 7 });

    await logout(page);
    await login(page, credentials.player2);
    await expect(page.getByLabel('0 acciones pendientes')).toBeVisible();
    await page.goto(reviewMatchPath);
    await page.getByRole('button', { name: 'Comunicar discrepancia' }).click();
    await expect(page.getByRole('spinbutton', { name: 'Pilotari E2E 1' })).toBeFocused();
    await fillScore(page, 7, 10);
    await page.getByRole('button', { name: 'Enviar discrepancia' }).click();

    await expect(page.getByText('Estado del flujo: En revisión')).toBeVisible();
    await expect(page.getByText(/Hay una discrepancia entre reportes/)).toBeVisible();
    expect(writes.map(({ operation }) => operation)).toEqual(['submit-result', 'dispute-result']);
    expect(writes[1].body).toEqual({ home_score: 7, away_score: 10, comment: null });
    await expectStandings(page, publicCategoryPath, { played: 1, wins: 1, games_diff: 3 });

    await page.goto('/player');
    await expect(page.getByLabel('1 acciones pendientes')).toBeVisible();
    await expect(page.getByText('Resultado en revisión')).toBeVisible();
    await page.getByRole('link', { name: 'Ver revisión' }).click();
    await expect(page.getByText(/Hay una discrepancia entre reportes/)).toBeVisible();
    await expect(page.getByRole('spinbutton')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /Enviar resultado|Enviar discrepancia|Confirmar|Comunicar discrepancia/ })).toHaveCount(0);

    assertNoConsoleErrors();
  });

  test('el administrador resuelve la discrepancia desde el panel Blade', async ({ page }) => {
    const remoteRequests = [];
    page.on('request', (request) => {
      if (/fonts\.(googleapis|gstatic)|fonts\.bunny|cdn\.jsdelivr/.test(request.url())) {
        remoteRequests.push(request.url());
      }
    });

    await page.goto(`${adminBaseURL}/admin/login`);
    await page.getByLabel('Email').fill(credentials.admin.email);
    await page.getByLabel('Contraseña').fill(credentials.admin.password);
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expect(page).toHaveURL(/\/admin$/);
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    const adminMenuToggle = page.locator('[data-admin-menu-toggle]');
    await expect(adminMenuToggle).toHaveAttribute('aria-label', 'Abrir menú de administración');
    await expect(adminMenuToggle).toHaveAttribute('aria-expanded', 'false');
    await adminMenuToggle.click();
    await expect(adminMenuToggle).toHaveAttribute('aria-label', 'Cerrar menú de administración');
    await expect(adminMenuToggle).toHaveAttribute('aria-expanded', 'true');
    await page.getByRole('link', { name: 'Conflictos', exact: true }).click();

    await expect(page.getByRole('heading', { name: 'Conflictos de resultados' })).toBeVisible();
    await expect(page.getByRole('cell', { name: '10 - 6' })).toBeVisible();
    await expect(page.getByRole('cell', { name: '7 - 10' })).toBeVisible();
    await page.getByRole('link', { name: 'Revisar y resolver' }).click();

    await expect(page.getByRole('heading', { name: 'Resolver conflicto de resultado' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Reporte local' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Reporte visitante' })).toBeVisible();
    await page.getByLabel('Tanteo oficial local').fill('10');
    await page.getByLabel('Tanteo oficial visitante').fill('8');

    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Confirmar resolución' }).click();

    await expect(page).toHaveURL(/\/admin\/match-conflicts$/);
    await expect(page.getByRole('alert')).toContainText('Conflicto resuelto y resultado validado correctamente.');
    await expect(page.getByText('No hay conflictos de resultados pendientes de resolución.')).toBeVisible();

    await page.goto(reviewMatchPath);
    await expect(page.getByText('Finalizado', { exact: true })).toBeVisible();
    const officialScore = page.getByLabel('Pilotari E2E 1 contra Pilotari E2E 2');
    await expect(officialScore).toContainText('10');
    await expect(officialScore).toContainText('8');
    await expectStandings(page, publicCategoryPath, { played: 2, wins: 2, games_diff: 5 });
    expect(remoteRequests).toEqual([]);
  });

  test('el resultado resuelto se distingue de las declaraciones originales', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await login(page, credentials.player2);
    await page.goto(reviewMatchPath);
    const registered = page.getByRole('heading', { name: 'Resultado registrado' }).locator('..');
    await expect(registered).toContainText('10');
    await expect(registered).toContainText('8');
    await expect(page.getByText('Declaración original: Pilotari E2E 1 10 - 6 Pilotari E2E 2')).toBeVisible();
    await expect(page.getByText('Declaración original: Pilotari E2E 1 7 - 10 Pilotari E2E 2')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Comunicar discrepancia' })).toHaveCount(0);

    assertNoConsoleErrors();
  });

  test('el ranking refleja el resultado validado sin escala incorrecta ni NaN', async ({ page }) => {
    const assertNoConsoleErrors = watchCriticalConsoleErrors(page);

    await page.goto('/competicion');
    await expect(page.getByRole('heading', { name: 'Ranking histórico', level: 2 })).toBeVisible();
    const preview = page.getByRole('list', { name: 'Primeras posiciones del ranking histórico' });
    await expect(preview.getByText('Pilotari E2E 1')).toBeVisible();
    await expect(preview.getByRole('listitem')).toHaveCount(2);
    const fullRankingLink = page.getByRole('link', { name: 'Ver ranking completo' });

    for (const width of [320, 375, 768, 1024, 1280, 1440]) {
      await page.setViewportSize({ width, height: 900 });

      const layoutState = await preview.evaluate((list) => ({
        entriesAreLegible: Array.from(list.children).every((entry) => {
          const rect = entry.getBoundingClientRect();

          return rect.width > 0
            && rect.left >= 0
            && rect.right <= document.documentElement.clientWidth + 0.5
            && entry.scrollWidth <= entry.clientWidth;
        }),
        hasHorizontalOverflow:
          document.documentElement.scrollWidth > document.documentElement.clientWidth,
      }));

      expect(layoutState, `Preview histórico a ${width}px`).toEqual({
        entriesAreLegible: true,
        hasHorizontalOverflow: false,
      });
      await expect(fullRankingLink).toBeVisible();
    }

    await page.setViewportSize({ width: 1280, height: 900 });
    await fullRankingLink.focus();
    await expect(fullRankingLink).toBeFocused();
    await fullRankingLink.click();

    await expect(page).toHaveURL(/\/rankings$/);
    await expect(page.getByRole('heading', { name: 'Rankings de Galotxas' })).toBeVisible();

    const winnerRow = page.getByRole('row').filter({ hasText: 'Pilotari E2E 1' });
    await expect(winnerRow).toBeVisible();
    await expect(winnerRow).toContainText('100,0%');
    await expect(page.getByText('NaN', { exact: true })).toHaveCount(0);

    assertNoConsoleErrors();
  });
});

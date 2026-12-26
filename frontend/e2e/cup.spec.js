import { expect, test } from '@playwright/test';
import { createSessionApiClient } from './support/sessionAuth.js';

const backendBaseURL = process.env.E2E_BACKEND_URL || 'http://127.0.0.1:8081';
const password = 'E2E-password-123!';

const users = {
  admin: 'admin.e2e@example.test',
  first: 'cup-player1.e2e@example.test',
  second: 'cup-player2.e2e@example.test',
  third: 'cup-player3.e2e@example.test',
  fourth: 'cup-player4.e2e@example.test',
};

const names = {
  first: 'Pilotari Copa E2E 1',
  second: 'Pilotari Copa E2E 2',
  third: 'Pilotari Copa E2E 3',
  fourth: 'Pilotari Copa E2E 4',
};

const loginPlayer = async (page, email) => {
  await page.goto('/login');
  await page.getByLabel('Correo Electrónico').fill(email);
  await page.getByLabel('Contraseña').fill(password);
  await page.getByRole('button', { name: 'Iniciar Sesión' }).click();
  await expect(page).toHaveURL(/\/player$/);
};

const logoutPlayer = async (page) => {
  await page.getByRole('button', { name: 'Salir' }).click();
  await expect(
    page.getByRole('group', { name: 'Cuenta' }).getByRole('link', { name: 'Iniciar sesión' }),
  ).toBeVisible();
};

const loginAdmin = async (page) => {
  await page.goto(`${backendBaseURL}/admin`);

  if (/\/admin$/.test(page.url())) {
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();
    return;
  }

  await expect(page).toHaveURL(/\/admin\/login$/);
  await page.getByLabel('Email').fill(users.admin);
  await page.getByLabel('Contraseña').fill(password);
  await page.getByRole('button', { name: 'Entrar' }).click();
  await expect(page).toHaveURL(/\/admin$/);
};

const matchRow = (page, roundName, rowIndex = 0) => page
  .getByRole('heading', { name: roundName, exact: true })
  .locator('..')
  .locator('tbody tr')
  .nth(rowIndex);

const cupOfficialResultPanel = (page) => page
  .getByRole('heading', { name: 'Resultados oficiales', exact: true })
  .locator('xpath=../..')
  .getByRole('heading', { name: 'Copa', exact: true, level: 3 })
  .locator('xpath=../..');

const saveAdminMatch = async (page, categoryId, roundName, {
  status,
  homeScore = null,
  awayScore = null,
  date,
  time,
  rowIndex = 0,
} = {}) => {
  await page.goto(`${backendBaseURL}/admin/categories/${categoryId}`);
  const row = matchRow(page, roundName, rowIndex);

  await expect(row).toBeVisible();
  if (date) await row.locator('input[name="scheduled_date"]').fill(date);
  if (time) await row.locator('input[name="scheduled_time"]').fill(time);
  await row.locator('select[name="venue_id"]').selectOption({ label: 'Pista E2E' });
  await row.locator('select[name="status"]').selectOption(status);
  await row.locator('input[name="home_score"]').fill(homeScore === null ? '' : String(homeScore));
  await row.locator('input[name="away_score"]').fill(awayScore === null ? '' : String(awayScore));
  await row.getByRole('button', { name: 'Guardar' }).click();
  await expect(page.locator('.alert-success')).toContainText('Partido actualizado correctamente.');
};

const getCupFixture = async (request, origin, name = 'Copa E2E') => {
  const session = await createSessionApiClient(request, {
    apiBaseURL: `${backendBaseURL}/api/v1`,
    origin,
    email: users.admin,
    password,
  });

  const championshipsResponse = await request.get(`${backendBaseURL}/api/v1/admin/championships`, {
    headers: session.headers('GET'),
  });
  expect(championshipsResponse.ok()).toBe(true);
  const championships = (await championshipsResponse.json()).data;
  const championship = championships.find((item) => item.name === (name === 'Copa E2E' ? 'Campeonato Copa E2E' : name));
  expect(championship).toBeTruthy();

  const categoriesResponse = await request.get(`${backendBaseURL}/api/v1/admin/categories`, {
    headers: session.headers('GET'),
  });
  expect(categoriesResponse.ok()).toBe(true);
  const category = (await categoriesResponse.json()).data
    .find((item) => item.name === name);
  expect(category).toBeTruthy();

  return { championship, category, session };
};

const setCupVisibility = async (request, fixture, isPublic) => {
  const championshipPayload = {
    season_id: fixture.championship.season_id,
    name: fixture.championship.name,
    description: fixture.championship.description,
    type: fixture.championship.type,
    status: fixture.championship.status,
    is_public: isPublic,
    start_date: fixture.championship.start_date,
    end_date: fixture.championship.end_date,
    registration_status: fixture.championship.registration_status,
    registration_starts_at: fixture.championship.registration_starts_at,
    registration_ends_at: fixture.championship.registration_ends_at,
  };
  const categoryPayload = {
    name: fixture.category.name,
    description: fixture.category.description,
    level: fixture.category.level,
    gender: fixture.category.gender,
    age_group: fixture.category.age_group,
    status: fixture.category.status,
    is_public: isPublic,
  };

  if (isPublic) {
    expect((await request.patch(
      `${backendBaseURL}/api/v1/admin/championships/${fixture.championship.id}`,
      { headers: fixture.session.headers('PATCH'), data: championshipPayload },
    )).ok()).toBe(true);
    expect((await request.patch(
      `${backendBaseURL}/api/v1/admin/categories/${fixture.category.id}`,
      { headers: fixture.session.headers('PATCH'), data: categoryPayload },
    )).ok()).toBe(true);
    return;
  }

  expect((await request.patch(
    `${backendBaseURL}/api/v1/admin/categories/${fixture.category.id}`,
    { headers: fixture.session.headers('PATCH'), data: categoryPayload },
  )).ok()).toBe(true);
  expect((await request.patch(
    `${backendBaseURL}/api/v1/admin/championships/${fixture.championship.id}`,
    { headers: fixture.session.headers('PATCH'), data: championshipPayload },
  )).ok()).toBe(true);
};

const getSchedule = async (request, categoryId) => {
  const response = await request.get(
    `${backendBaseURL}/api/v1/categories/${categoryId}/schedule`,
  );
  expect(response.ok()).toBe(true);

  return (await response.json()).data;
};

const getOfficialResults = async (request, categoryId) => {
  const response = await request.get(
    `${backendBaseURL}/api/v1/categories/${categoryId}/official-results`,
  );
  expect(response.ok()).toBe(true);

  return (await response.json()).data;
};

const fillResult = async (page, homeName, awayName, homeScore, awayScore) => {
  await page.getByRole('spinbutton', { name: homeName }).fill(String(homeScore));
  await page.getByRole('spinbutton', { name: awayName }).fill(String(awayScore));
};

const confirmResult = async (page) => {
  await page.getByRole('button', { name: 'Enviar resultado' }).click();
  await page.getByRole('button', { name: 'Confirmar resultado' }).click();
  await expect(page.getByText('Resultado validado.', { exact: true })).toBeVisible();
};

test('conserva el cuadro histórico de Copa v1 y publica su campeón', async ({ page, request, baseURL }) => {
  test.setTimeout(180_000);

  const fixture = await getCupFixture(request, new URL(baseURL).origin);
  const { category } = fixture;
  const categoryAdminURL = `${backendBaseURL}/admin/categories/${category.id}`;
  const leagueRounds = Array.from({ length: 6 }, (_, index) => `Liga Copa E2E ${index + 1}`);

  await setCupVisibility(request, fixture, true);
  await loginAdmin(page);

  try {
    for (const roundName of leagueRounds) {
      await saveAdminMatch(page, category.id, roundName, {
        status: 'validated',
        homeScore: 10,
        awayScore: 0,
      });
    }

    let schedule = await getSchedule(request, category.id);
    let semifinalRound = schedule.find(({ stage }) => stage === 'semifinal');
    expect(semifinalRound.phase).toBe('cup');
    expect(semifinalRound.matches).toHaveLength(2);
    expect(semifinalRound.matches.map((match) => [
      match.home_entry.public_display_name,
      match.away_entry.public_display_name,
    ])).toEqual([
      [names.first, names.fourth],
      [names.second, names.third],
    ]);

    for (let index = 0; index < 2; index += 1) {
      await saveAdminMatch(page, category.id, 'Semifinales', {
        status: 'scheduled',
        date: `2026-09-${12 + index}`,
        time: index === 0 ? '18:00' : '20:00',
        rowIndex: index,
      });
    }

    schedule = await getSchedule(request, category.id);
    semifinalRound = schedule.find(({ stage }) => stage === 'semifinal');
    const [matchingSemifinal, conflictingSemifinal] = semifinalRound.matches;

    await loginPlayer(page, users.first);
    await page.goto(`/matches/${matchingSemifinal.id}`);
    await fillResult(page, names.first, names.fourth, 10, 7);
    await confirmResult(page);
    await logoutPlayer(page);

    await loginPlayer(page, users.fourth);
    await page.goto(`/matches/${matchingSemifinal.id}`);
    await expect(page.getByText('Resultado validado.', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: /Confirmar/ })).toHaveCount(0);
    await logoutPlayer(page);

    await loginPlayer(page, users.second);
    await page.goto(`/matches/${conflictingSemifinal.id}`);
    await fillResult(page, names.second, names.third, 10, 6);
    await confirmResult(page);
    await logoutPlayer(page);

    await loginPlayer(page, users.third);
    await page.goto(`/matches/${conflictingSemifinal.id}`);
    await page.getByRole('button', { name: 'Comunicar discrepancia' }).click();
    await fillResult(page, names.second, names.third, 7, 10);
    await page.getByRole('button', { name: 'Enviar discrepancia' }).click();
    await expect(page.getByText('Estado del flujo: En revisión')).toBeVisible();

    await loginAdmin(page);
    await page.goto(`${backendBaseURL}/admin/match-conflicts`);
    const conflictRow = page.getByRole('row').filter({ hasText: 'Copa E2E' });
    await conflictRow.getByRole('link', { name: 'Revisar y resolver' }).click();
    await page.getByLabel('Tanteo oficial local').fill('10');
    await page.getByLabel('Tanteo oficial visitante').fill('8');
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Confirmar resolución' }).click();
    await expect(page.getByRole('alert')).toContainText('Conflicto resuelto y resultado validado correctamente.');

    await page.goto(categoryAdminURL);
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Generar finales' }).click();
    await expect(page.locator('.alert-success')).toContainText('Final y 3º/4º generados correctamente.');

    schedule = await getSchedule(request, category.id);
    const finalRound = schedule.find(({ stage }) => stage === 'final');
    const thirdPlaceRound = schedule.find(({ stage }) => stage === 'third_place');
    expect(finalRound.matches).toHaveLength(1);
    expect(thirdPlaceRound.matches).toHaveLength(1);
    expect([
      finalRound.matches[0].home_entry.public_display_name,
      finalRound.matches[0].away_entry.public_display_name,
    ]).toEqual([names.first, names.second]);
    expect([
      thirdPlaceRound.matches[0].home_entry.public_display_name,
      thirdPlaceRound.matches[0].away_entry.public_display_name,
    ]).toEqual([names.fourth, names.third]);

    await saveAdminMatch(page, category.id, 'Final', {
      status: 'validated',
      date: '2026-09-20',
      time: '19:00',
      homeScore: 10,
      awayScore: 6,
    });
    await saveAdminMatch(page, category.id, '3º y 4º', {
      status: 'validated',
      date: '2026-09-20',
      time: '17:00',
      homeScore: 10,
      awayScore: 8,
    });

    schedule = await getSchedule(request, category.id);
    const publicFinal = schedule.find(({ stage }) => stage === 'final').matches[0];
    expect(publicFinal.winner_entry).toEqual({
      entry_type: 'player',
      public_display_name: names.first,
    });
    expect(publicFinal).not.toHaveProperty('winner_entry_id');
    expect(publicFinal).not.toHaveProperty('validated_by');

    await page.goto(categoryAdminURL);
    page.once('dialog', (dialog) => dialog.accept());
    await cupOfficialResultPanel(page)
      .getByRole('button', { name: 'Oficializar Copa', exact: true })
      .click();
    await expect(page.locator('.alert-success'))
      .toContainText('Copa oficializada correctamente como v1.');

    const officialResults = await getOfficialResults(request, category.id);
    expect(officialResults.cup.champion).toEqual({
      entry_type: 'player',
      public_display_name: names.first,
    });

    await page.goto(`/categories/${category.id}/schedule`);
    await expect(page.getByRole('heading', {
      name: `Calendario y resultados de ${category.name}`,
      level: 1,
    })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Copa', exact: true, level: 2 })).toHaveCount(0);
    await expect(page.getByText(names.first).first()).toBeVisible();

    const cupNavigationLink = page.getByRole('link', { name: 'Copa', exact: true });
    await cupNavigationLink.focus();
    await expect(cupNavigationLink).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(new RegExp(`/categories/${category.id}/cup$`));
    await expect(page.getByRole('heading', { name: `Copa de ${category.name}`, level: 1 }))
      .toBeVisible();
    await expect(page.getByRole('link', { name: 'Copa', exact: true }))
      .toHaveAttribute('aria-current', 'page');
    await expect(page.getByRole('heading', { name: 'Semifinales', exact: true, level: 3 })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Final', exact: true, level: 3 })).toBeVisible();
    await expect(page.getByRole('heading', {
      name: 'Tercer y cuarto puesto',
      exact: true,
      level: 3,
    })).toBeVisible();
    await expect(page.getByText('Campeón de Copa').locator('..')).toContainText(names.first);

    await page.getByRole('link', { name: 'Ver detalle de Final' }).click();
    await expect(page).toHaveURL(new RegExp(`/matches/${publicFinal.id}$`));
    await expect(page.getByRole('heading', {
      name: `Partido: ${names.first} contra ${names.second}`,
      level: 1,
    })).toBeAttached();

    await page.goto(`/categories/${category.id}/cup`);
    await expect(page.getByRole('heading', { name: `Copa de ${category.name}`, level: 1 }))
      .toBeVisible();

    await page.setViewportSize({ width: 320, height: 900 });
    await expect.poll(() => page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    )).toBe(true);
  } finally {
    await loginAdmin(page);
    await page.goto(categoryAdminURL);

    const reopenCupLink = cupOfficialResultPanel(page).getByRole('link', { name: 'Reabrir' });
    if (await reopenCupLink.count()) {
      await reopenCupLink.click();
      await page.getByLabel('Motivo de la reapertura')
        .fill('Limpieza del escenario E2E de Copa');
      page.once('dialog', (dialog) => dialog.accept());
      await page.getByRole('button', { name: 'Confirmar reapertura' }).click();
      await expect(page.locator('.alert-success')).toContainText('Copa reabierta correctamente');
    }

    // Con historial oficial de Copa la eliminación está protegida: la Copa reabierta se conserva.
    const deleteCupButton = page.getByRole('button', { name: 'Eliminar copa' });

    if (await deleteCupButton.count()) {
      page.once('dialog', (dialog) => dialog.accept());
      await deleteCupButton.click();
      await expect(page.locator('.alert-danger')).toContainText(
        'No se puede regenerar o eliminar la Copa: existe historial de resultados oficiales de Copa.',
      );
    }

    for (const roundName of leagueRounds) {
      await saveAdminMatch(page, category.id, roundName, { status: 'scheduled' });
    }
    await setCupVisibility(request, fixture, false);
  }
});

for (const withdrawal of [false, true]) {
  const name = withdrawal ? 'Copa v2 retirada E2E' : 'Copa v2 disputada E2E';
  test(name, async ({ page, request, baseURL }) => {
    test.setTimeout(180_000);
    const fixture = await getCupFixture(request, new URL(baseURL).origin, name);
    const { category } = fixture;
    const adminUrl = `${backendBaseURL}/admin/categories/${category.id}`;
    await setCupVisibility(request, fixture, true);
    await loginAdmin(page);

    const league = (await getSchedule(request, category.id)).filter((round) => round.type === 'league');
    expect(league).toHaveLength(3);
    for (const round of league) {
      for (let rowIndex = 0; rowIndex < round.matches.length; rowIndex += 1) {
        const match = round.matches[rowIndex];
        const orderedNames = Object.values(names);
        const homeWins = orderedNames.indexOf(match.home_entry.public_display_name)
          < orderedNames.indexOf(match.away_entry.public_display_name);
        await saveAdminMatch(page, category.id, round.name, {
          rowIndex, status: 'validated', homeScore: homeWins ? 10 : 4, awayScore: homeWins ? 4 : 10,
        });
      }
    }

    await page.goto(adminUrl);
    const officializeLeague = page.getByRole('button', { name: 'Oficializar Liga', exact: true });
    await expect(officializeLeague).toBeEnabled();
    page.once('dialog', (dialog) => dialog.accept());
    await officializeLeague.click();
    await expect(page.locator('.alert-success')).toContainText('Liga oficializada');
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Generar copa', exact: true }).click();
    await expect(page.locator('.alert-success')).toContainText('Semifinales de copa generadas');

    const [first] = (await getSchedule(request, category.id)).find(({ stage }) => stage === 'semifinal').matches;
    if (withdrawal) {
      const missingCsrf = await page.request.post(`${adminUrl}/cup-participation/preview`, { form: { operation: 'withdrawal' } });
      expect(missingCsrf.status()).toBe(419);
      await page.getByRole('link', { name: 'Participación en Copa' }).click();
      const participant = page.getByRole('heading', { name: first.home_entry.public_display_name, exact: true }).locator('..');
      await participant.getByLabel('Motivo').fill('Motivo privado E2E');
      await participant.getByRole('button', { name: 'Previsualizar retirada' }).click();
      await expect(page.getByText('Resolución por retirada', { exact: false }).first()).toBeVisible();
      await page.getByRole('button', { name: 'Confirmar retirada' }).click();
      await expect(page.getByRole('status').filter({ hasText: 'Retirada registrada.' })).toBeVisible();
    } else {
      await saveAdminMatch(page, category.id, 'Semifinales', { status: 'validated', homeScore: 10, awayScore: 5 });
    }
    await saveAdminMatch(page, category.id, 'Semifinales', { rowIndex: 1, status: 'validated', homeScore: 10, awayScore: 6 });
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Generar finales', exact: true }).click();
    await expect(page.locator('.alert-success')).toContainText('Final y 3º/4º generados');
    await saveAdminMatch(page, category.id, 'Final', { status: 'validated', homeScore: 10, awayScore: 4 });
    if (!withdrawal) {
      await saveAdminMatch(page, category.id, '3º y 4º', { status: 'validated', homeScore: 10, awayScore: 7 });
    }
    page.once('dialog', (dialog) => dialog.accept());
    await cupOfficialResultPanel(page).getByRole('button', { name: 'Oficializar Copa', exact: true }).click();
    await expect(page.locator('.alert-success')).toContainText('Copa oficializada correctamente como v1.');

    const { cup } = await getOfficialResults(request, category.id);
    expect(cup.source_schema).toBe('cup-source-v2');
    expect(cup.positions.map(({ position }) => position)).toEqual([1, 2, 3, 4]);
    await page.goto(`/categories/${category.id}/cup`);
    const champion = page.getByRole('region', { name: 'Campeón de Copa' });
    await expect(champion.getByText('Resultado oficial')).toBeVisible();
    await expect(champion.getByText(cup.champion.public_display_name, { exact: true })).toBeVisible();
    const positions = champion.getByRole('region', { name: 'Clasificación oficial de Copa' });
    await expect(positions.getByRole('listitem')).toHaveCount(4);
    await expect(positions.getByText('Cuarto')).toBeVisible();
    if (withdrawal) {
      const semi = page.getByRole('article', { name: 'Semifinal 1', exact: true });
      await expect(semi.getByText('Resuelto por retirada · No disputado')).toBeVisible();
      await expect(semi.getByLabel(/Tanteo de/)).toHaveCount(0);
      await expect(page.getByText('Motivo privado E2E')).toHaveCount(0);
      const opponent = Object.keys(names).find((key) => names[key] === first.away_entry.public_display_name);
      expect(opponent).toBeTruthy();
      await loginPlayer(page, users[opponent]);
      await page.goto(`/matches/${first.id}`);
      await expect(page.getByText('La resolución de Copa impide enviar o confirmar un resultado.')).toBeVisible();
      await expect(page.getByRole('button', { name: /Enviar resultado|Confirmar este resultado/ })).toHaveCount(0);
    }
    await setCupVisibility(request, fixture, false);
  });
}

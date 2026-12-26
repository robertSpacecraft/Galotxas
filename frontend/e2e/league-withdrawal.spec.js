import { expect, test } from '@playwright/test';
import { createSessionApiClient } from './support/sessionAuth.js';

const backendBaseURL = process.env.E2E_BACKEND_URL || 'http://127.0.0.1:8081';
const password = 'E2E-password-123!';
const adminEmail = 'admin.e2e@example.test';
const categoryName = 'Liga retirada E2E';
const retiredName = 'Pilotari Copa E2E 1';
const privateReason = 'Motivo privado de retirada E2E';

const loginAdmin = async (page) => {
  await page.goto(`${backendBaseURL}/admin`);

  if (/\/admin$/.test(page.url())) {
    return;
  }

  await page.getByLabel('Email').fill(adminEmail);
  await page.getByLabel('Contraseña').fill(password);
  await page.getByRole('button', { name: 'Entrar' }).click();
  await expect(page).toHaveURL(/\/admin$/);
};

const getFixture = async (request, origin) => {
  const session = await createSessionApiClient(request, {
    apiBaseURL: `${backendBaseURL}/api/v1`,
    origin,
    email: adminEmail,
    password,
  });
  const read = async (path) => {
    const response = await request.get(`${backendBaseURL}/api/v1/admin/${path}`, { headers: session.headers('GET') });
    expect(response.ok()).toBe(true);

    return (await response.json()).data;
  };
  const championship = (await read('championships')).find((item) => item.name === categoryName);
  const category = (await read('categories')).find((item) => item.name === categoryName);
  expect(championship).toBeTruthy();
  expect(category).toBeTruthy();

  return { championship, category, session };
};

const setVisibility = async (request, { championship, category, session }, isPublic) => {
  const patch = async (path, data) => {
    const response = await request.patch(`${backendBaseURL}/api/v1/admin/${path}`, { headers: session.headers('PATCH'), data });
    expect(response.ok()).toBe(true);
  };
  const updateChampionship = () => patch(`championships/${championship.id}`, {
    season_id: championship.season_id,
    name: championship.name,
    description: championship.description,
    type: championship.type,
    status: championship.status,
    is_public: isPublic,
    start_date: championship.start_date,
    end_date: championship.end_date,
    registration_status: championship.registration_status,
    registration_starts_at: championship.registration_starts_at,
    registration_ends_at: championship.registration_ends_at,
  });
  const updateCategory = () => patch(`categories/${category.id}`, {
    name: category.name,
    description: category.description,
    level: category.level,
    gender: category.gender,
    age_group: category.age_group,
    status: category.status,
    is_public: isPublic,
  });

  // La categoría solo puede ser pública dentro de un campeonato público.
  for (const update of isPublic ? [updateChampionship, updateCategory] : [updateCategory, updateChampionship]) {
    await update();
  }
};

const leagueSchedule = async (request, categoryId) => {
  const response = await request.get(`${backendBaseURL}/api/v1/categories/${categoryId}/schedule`);
  expect(response.ok()).toBe(true);

  return (await response.json()).data.filter((round) => round.type === 'league');
};

test('registra una retirada de Liga desde Blade y React la presenta sin datos internos', async ({ page, request, baseURL }) => {
  test.setTimeout(180_000);
  const fixture = await getFixture(request, new URL(baseURL).origin);
  const { category } = fixture;
  const adminUrl = `${backendBaseURL}/admin/categories/${category.id}`;
  await setVisibility(request, fixture, true);
  await loginAdmin(page);

  // A genuine result is preserved: the first round is validated before the withdrawal.
  const [firstRound] = await leagueSchedule(request, category.id);
  for (let rowIndex = 0; rowIndex < firstRound.matches.length; rowIndex += 1) {
    await page.goto(adminUrl);
    const row = page.getByRole('heading', { name: firstRound.name, exact: true }).locator('..').locator('tbody tr').nth(rowIndex);
    await row.locator('select[name="status"]').selectOption('validated');
    await row.locator('input[name="home_score"]').fill('10');
    await row.locator('input[name="away_score"]').fill('4');
    await row.getByRole('button', { name: 'Guardar' }).click();
    await expect(page.locator('.alert-success')).toContainText('Partido actualizado correctamente.');
  }

  const missingCsrf = await page.request.post(`${adminUrl}/league-withdrawals/preview`, { form: { entry_id: '1', reason: 'x' } });
  expect(missingCsrf.status()).toBe(419);

  await page.goto(adminUrl);
  await page.getByRole('link', { name: 'Retiradas de Liga' }).click();
  const participant = page.getByRole('heading', { name: retiredName, exact: true }).locator('..');
  await participant.getByLabel('Motivo').fill(privateReason);
  await participant.getByRole('button', { name: 'Previsualizar retirada' }).click();

  await expect(page.getByRole('heading', { name: /Partidos propuestos como no disputados por retirada \(2\)/ })).toBeVisible();
  await expect(page.getByRole('checkbox', { name: /· Se conserva$/ })).not.toBeChecked();
  await page.getByLabel(/Declaro que ninguno de los 2 partidos propuestos se disputó/).check();
  await page.getByLabel(/Acredito, tras su verificación administrativa especial/).check();
  await page.getByRole('button', { name: 'Confirmar retirada' }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Retirada registrada.' })).toBeVisible();
  await expect(page.getByRole('heading', { name: new RegExp(`${retiredName}\\s+Retirado`) })).toBeVisible();

  await page.goto(`/categories/${category.id}/schedule`);
  await expect(page.getByText('No disputado por retirada')).toHaveCount(2);
  await expect(page.getByText(`${retiredName} · Retirado`).first()).toBeVisible();
  await expect(page.getByText(privateReason)).toHaveCount(0);

  const schedule = await leagueSchedule(request, category.id);
  const closed = schedule.flatMap((round) => round.matches).filter((match) => match.league_withdrawal);
  expect(closed).toHaveLength(2);
  for (const match of closed) {
    expect(match.home_score).toBeNull();
    expect(match.league_withdrawal.outcome).toBe('not_played');
  }
  expect(JSON.stringify(schedule)).not.toContain(privateReason);

  // Las especificaciones posteriores parten de un ranking histórico vacío.
  await setVisibility(request, fixture, false);
});

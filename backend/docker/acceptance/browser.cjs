// Ensayo de navegador de G0.5c.4, solo con datos sintéticos. Lo lanza
// test-acceptance-db.py. Usa los mismos parámetros que el procedimiento manual.
const path = require('node:path');
const { createRequire } = require('node:module');

const { chromium } = createRequire(path.resolve(__dirname, '../../../frontend/package.json'))('@playwright/test');
const [email, password] = process.argv.slice(2);
const front = 'http://127.0.0.1:5184';
const back = 'http://127.0.0.1:8091';

(async () => {
  const browser = await chromium.launch({
    args: ['--proxy-server=http://127.0.0.1:9', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1'],
  });
  const context = await browser.newContext();
  const page = await context.newPage();
  const hosts = new Set();
  const failures = [];
  const violations = [];
  page.on('request', (request) => {
    const { protocol, host } = new URL(request.url());
    if (protocol.startsWith('http')) hosts.add(host);
  });
  page.on('response', (response) => response.status() >= 500 && failures.push(response.status()));
  page.on('console', (message) => /Content Security Policy/.test(message.text()) && violations.push(message.text()));

  // Recorrido público y sesión SPA.
  await page.goto(`${front}/`, { waitUntil: 'networkidle' });
  const home = await page.locator('#root').innerText();
  await page.goto(`${front}/login`, { waitUntil: 'networkidle' });
  await page.locator('input[type=email]').fill(email);
  await page.locator('input[type=password]').fill(password);
  const [login] = await Promise.all([
    page.waitForResponse((response) => response.url().endsWith('/auth/session/login')),
    page.locator('form button[type=submit]').click(),
  ]);
  await page.waitForLoadState('networkidle');
  const me = await page.evaluate(async (url) => {
    const response = await fetch(url, { credentials: 'include', headers: { Accept: 'application/json', 'X-Galotxas-Auth-Mode': 'session' } });
    return response.status;
  }, `${back}/api/v1/me`);

  // Panel administrativo.
  await page.goto(`${back}/admin`, { waitUntil: 'networkidle' });
  const redirected = new URL(page.url()).pathname;
  await page.locator('input[name=email]').fill(email);
  await page.locator('input[name=password]').fill(password);
  await page.locator('form button[type=submit]').first().click();
  await page.waitForLoadState('networkidle');
  const dashboard = new URL(page.url()).pathname;
  await page.goto(`${back}/admin/championships`, { waitUntil: 'networkidle' });
  const own = { hosts: [...hosts].sort(), violations: violations.length };

  // Controles negativos: destino externo desde la página y por navegación.
  const external = await page.evaluate(() => fetch('https://example.com/').then(() => 'open', () => 'blocked'));
  const navigation = await page.goto('https://example.com/').then(() => 'open', () => 'blocked');
  const cookies = (await context.cookies([front, back]))
    .map(({ name, httpOnly, sameSite, domain }) => [name, httpOnly, sameSite, domain]).sort();
  await browser.close();
  console.log(JSON.stringify({ home: home.length > 100, login: login.status(), me, redirected, dashboard, ...own, failures, external, navigation, cookies }));
})().catch((error) => { console.error(error.message); process.exit(1); });

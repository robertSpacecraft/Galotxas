import { deflateSync } from 'node:zlib';
import { collectConsoleErrors } from './support/sessionAuth.js';
import { expect, test } from '@playwright/test';

const backendBaseURL = process.env.E2E_BACKEND_URL || 'http://127.0.0.1:8081';
const adminCredentials = {
  email: 'admin.e2e@example.test',
  password: 'E2E-password-123!',
};

const crcTable = Array.from({ length: 256 }, (_, value) => {
  let crc = value;
  for (let bit = 0; bit < 8; bit += 1) {
    crc = (crc & 1) === 1 ? 0xedb88320 ^ (crc >>> 1) : crc >>> 1;
  }
  return crc >>> 0;
});

const crc32 = (buffer) => {
  let crc = 0xffffffff;
  for (const byte of buffer) {
    crc = crcTable[(crc ^ byte) & 0xff] ^ (crc >>> 8);
  }
  return (crc ^ 0xffffffff) >>> 0;
};

const chunk = (type, data) => {
  const typeBytes = Buffer.from(type, 'ascii');
  const length = Buffer.alloc(4);
  length.writeUInt32BE(data.length);
  const checksum = Buffer.alloc(4);
  checksum.writeUInt32BE(crc32(Buffer.concat([typeBytes, data])));
  return Buffer.concat([length, typeBytes, data, checksum]);
};

const png = (width, height, color) => {
  const signature = Buffer.from('89504e470d0a1a0a', 'hex');
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0);
  header.writeUInt32BE(height, 4);
  header[8] = 8;
  header[9] = 6;
  const scanlines = Buffer.alloc((width * 4 + 1) * height);

  for (let row = 0; row < height; row += 1) {
    const start = row * (width * 4 + 1);
    scanlines[start] = 0;
    for (let column = 0; column < width; column += 1) {
      scanlines.set(color, start + 1 + column * 4);
    }
  }

  return Buffer.concat([
    signature,
    chunk('IHDR', header),
    chunk('IDAT', deflateSync(scanlines)),
    chunk('IEND', Buffer.alloc(0)),
  ]);
};

const upload = (name, width, height, color) => ({
  name,
  mimeType: 'image/png',
  buffer: png(width, height, color),
});

const loginAdmin = async (page) => {
  await page.goto(`${backendBaseURL}/admin/login`);
  await page.getByLabel('Email').fill(adminCredentials.email);
  await page.getByLabel('Contraseña').fill(adminCredentials.password);
  await page.getByRole('button', { name: 'Entrar' }).click();
  await expect(page).toHaveURL(/\/admin$/);
};

/** The editor reloads the page after saving; an earlier success message may still be visible. */
const saveArticle = async (page) => {
  await Promise.all([
    page.waitForEvent('load'),
    page.getByRole('button', { name: 'Guardar noticia' }).click(),
  ]);
  await expect(page.getByText('Noticia actualizada correctamente.')).toBeVisible();
};

const createDraft = async (page, {
  title,
  slug,
  excerpt,
  body,
  image,
  alt,
  source,
  seoTitle = '',
  seoDescription = '',
}) => {
  await page.goto(`${backendBaseURL}/admin/news-articles/create`);
  await page.getByLabel('Título', { exact: true }).fill(title);
  await page.getByLabel('Resumen').fill(excerpt);
  await page.getByRole('button', { name: 'Crear borrador' }).click();
  await expect(page).toHaveURL(/\/admin\/news-articles\/\d+\/edit$/);
  await expect(page.getByText('Noticia creada como borrador.')).toBeVisible();

  await page.getByRole('button', { name: '+ Añadir bloque' }).click();
  await page.getByRole('button', { name: 'Texto', exact: true }).click();
  const paragraphs = body.split('\n\n');
  for (const [index, paragraph] of paragraphs.entries()) {
    if (index > 0) await page.keyboard.press('Enter');
    await page.keyboard.type(paragraph);
  }
  await page.getByLabel('Slug').fill(slug);
  await page.getByLabel(/Imagen principal/).setInputFiles(image);
  await page.getByLabel('Texto alternativo de la portada').fill(alt);
  await page.getByLabel('Procedencia privada de la portada').fill(source);
  await page.getByLabel(/Confirmo que ya he verificado/).check();
  await page.getByLabel('Título SEO (opcional)').fill(seoTitle);
  await page.getByLabel('Descripción SEO (opcional)').fill(seoDescription);
  await saveArticle(page);
};

const publishOpenArticle = async (page, publishedAt = '') => {
  await page.getByLabel('Estado editorial').selectOption('published');
  await page.getByLabel('Fecha de publicación').fill(publishedAt);
  await page.getByLabel(/Confirmo que ya he verificado/).check();
  await saveArticle(page);
};

const openAdminArticle = async (page, title) => {
  await page.goto(`${backendBaseURL}/admin/news-articles`);
  const row = page.getByRole('row').filter({ hasText: title });
  await row.getByRole('link', { name: 'Editar' }).click();
  await expect(page.getByRole('heading', { name: 'Editar noticia' })).toBeVisible();
  await expect(page.getByRole('paragraph').filter({ hasText: title }).first()).toBeVisible();
};

const deleteIfPresent = async (page, title) => {
  await page.goto(`${backendBaseURL}/admin/news-articles`);
  const row = page.getByRole('row').filter({ hasText: title });
  if (await row.count() === 0) return;

  page.once('dialog', (dialog) => dialog.accept());
  await row.getByRole('button', { name: 'Eliminar' }).click();
  await expect(page.getByRole('row').filter({ hasText: title })).toHaveCount(0);
};

test('publica Noticias desde Blade con orden, privacidad, SEO y lifecycle multimedia', async ({ page }) => {
  const titles = {
    first: 'Noticia E2E Primera',
    second: 'Noticia E2E Segunda',
    future: 'Noticia E2E Futura',
  };
  const consoleErrors = [];
  collectConsoleErrors(page, consoleErrors);

  await loginAdmin(page);

  try {
    await createDraft(page, {
      title: titles.first,
      slug: 'noticia-e2e-primera',
      excerpt: 'Resumen público de la primera noticia E2E.',
      body: 'Primer párrafo de la primera noticia.\n\nSegundo párrafo de la primera noticia.',
      image: upload('news-first.png', 96, 54, [15, 95, 180, 255]),
      alt: 'Ilustración azul sin personas para la primera noticia.',
      source: 'Fixture E2E generada sin personas identificables.',
    });

    const draftResponse = await page.request.get(
      `${backendBaseURL}/api/v1/news/noticia-e2e-primera`,
    );
    expect(draftResponse.status()).toBe(404);
    await page.goto('/noticias');
    await expect(page.getByText(titles.first)).toHaveCount(0);

    await openAdminArticle(page, titles.first);
    await publishOpenArticle(page);

    await createDraft(page, {
      title: titles.second,
      slug: 'noticia-e2e-segunda',
      excerpt: 'Resumen público de la segunda noticia E2E.',
      body: 'Contenido público de la segunda noticia.',
      image: upload('news-second.png', 80, 50, [20, 150, 75, 255]),
      alt: 'Ilustración verde sin personas para la segunda noticia.',
      source: 'Fixture E2E generada sin personas identificables.',
      seoTitle: 'Segunda noticia E2E SEO',
      seoDescription: 'Descripción SEO de la segunda noticia E2E.',
    });
    await publishOpenArticle(page);

    await createDraft(page, {
      title: titles.future,
      slug: 'noticia-e2e-futura',
      excerpt: 'Resumen de una noticia futura E2E.',
      body: 'Esta noticia permanece programada y oculta.',
      image: upload('news-future.png', 64, 36, [170, 75, 25, 255]),
      alt: 'Ilustración naranja sin personas para una noticia futura.',
      source: 'Fixture E2E generada sin personas identificables.',
    });
    await publishOpenArticle(page, '2099-12-31T23:59');

    const listResponse = await page.request.get(`${backendBaseURL}/api/v1/news`);
    expect(listResponse.status()).toBe(200);
    const listPayload = await listResponse.json();
    expect(listPayload.data.map(({ slug }) => slug)).toEqual([
      'noticia-e2e-segunda',
      'noticia-e2e-primera',
    ]);
    expect(listPayload.meta.per_page).toBe(12);
    const serializedList = JSON.stringify(listPayload);
    for (const privateField of [
      'image_key',
      'image_source',
      'image_rights_confirmed',
      'status',
    ]) {
      expect(serializedList).not.toContain(privateField);
    }
    for (const articleSummary of listPayload.data) {
      expect(new URL(articleSummary.image.url).pathname)
        .toBe(`/api/v1/news/${articleSummary.slug}/image`);
      expect(new URL(articleSummary.image.url).search).toBe('');
    }

    await page.goto('/noticias');
    await expect(page.getByRole('heading', { name: 'Noticias', level: 1 })).toBeVisible();
    const featured = page.getByRole('article').filter({ hasText: 'Última noticia' });
    await expect(featured).toContainText(titles.second);
    await expect(page.getByRole('article').filter({ hasText: titles.first })).toBeVisible();
    await expect(page.getByText(titles.future)).toHaveCount(0);
    const newsNavigation = page.getByRole('navigation', { name: 'Navegación principal' })
      .getByRole('link', { name: 'Noticias' });
    await expect(newsNavigation).toHaveAttribute('aria-current', 'page');

    await featured.getByRole('link', { name: `Leer noticia: ${titles.second}` }).click();
    await expect(page).toHaveURL(/\/noticias\/noticia-e2e-segunda$/);
    await expect(page.getByRole('heading', { name: titles.second, level: 1 })).toBeVisible();
    await expect(page.getByRole('img', { name: /Ilustración verde/ })).toBeVisible();
    await expect(page.getByRole('time')).toBeVisible();
    await expect(page.getByText('Contenido público de la segunda noticia.')).toBeVisible();
    await expect(page.locator('link[rel="canonical"]')).toHaveAttribute(
      'href',
      'https://example.test/noticias/noticia-e2e-segunda',
    );
    await expect(page.locator('meta[property="og:type"]')).toHaveAttribute('content', 'article');
    await expect(page.locator('meta[property="og:image"]'))
      .toHaveAttribute('content', /\/api\/v1\/news\/noticia-e2e-segunda\/social\/[0-9a-f]{16}$/);
    const jsonLd = JSON.parse(
      await page.locator('script[data-public-seo-jsonld]').textContent(),
    );
    expect(jsonLd).toMatchObject({
      '@type': 'NewsArticle',
      headline: titles.second,
      author: { '@type': 'Organization', name: 'Club Galotxes Monòver' },
      publisher: { '@type': 'Organization', name: 'Club Galotxes Monòver' },
    });
    expect(JSON.stringify(await page.locator('main').textContent())).not.toContain('news/');

    const navbarNews = page.getByRole('navigation', { name: 'Navegación principal' })
      .getByRole('link', { name: 'Noticias' });
    await navbarNews.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/noticias$/);

    await page.setViewportSize({ width: 320, height: 800 });
    await expect.poll(() => page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    )).toBe(true);

    const firstImageUrl = listPayload.data.find(
      ({ slug }) => slug === 'noticia-e2e-primera',
    ).image.url;
    const originalImage = await page.request.get(firstImageUrl);
    expect(originalImage.status()).toBe(200);
    const originalBytes = await originalImage.body();

    await openAdminArticle(page, titles.first);
    await page.getByLabel(/Imagen principal nueva/).setInputFiles(
      upload('news-first-replacement.png', 54, 96, [130, 35, 175, 255]),
    );
    await page.getByLabel('Texto alternativo de la portada').fill('Ilustración violeta de reemplazo sin personas.');
    await page.getByLabel('Procedencia privada de la portada')
      .fill('Segunda fixture E2E generada sin personas identificables.');
    await page.getByLabel(/Confirmo que ya he verificado/).check();
    await saveArticle(page);

    const replacementImage = await page.request.get(firstImageUrl);
    expect(replacementImage.status()).toBe(200);
    expect((await replacementImage.body()).equals(originalBytes)).toBe(false);
    await page.goto('/noticias');
    await expect(page.getByRole('img', { name: 'Ilustración violeta de reemplazo sin personas.' }))
      .toBeVisible();

    await deleteIfPresent(page, titles.first);
    expect((await page.request.get(`${backendBaseURL}/api/v1/news/noticia-e2e-primera`)).status())
      .toBe(404);
    expect((await page.request.get(firstImageUrl)).status()).toBe(404);

    expect(consoleErrors, `Errores de consola previos: ${consoleErrors.join('\n')}`).toEqual([]);
    await page.goto('/noticias/noticia-e2e-primera');
    await expect(page.getByRole('heading', { name: 'Página no encontrada' })).toBeVisible();
    await expect(page.locator('link[rel="canonical"]')).toHaveCount(0);
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');

    expect(consoleErrors).toEqual([
      expect.stringContaining('404 (Not Found)'),
    ]);
  } finally {
    await deleteIfPresent(page, titles.first);
    await deleteIfPresent(page, titles.second);
    await deleteIfPresent(page, titles.future);
  }
});

test('edita una noticia por bloques sin perder contenido ante errores o guardados desfasados', async ({ page, context }) => {
  const title = 'Noticia E2E Editor';
  const consoleErrors = [];
  collectConsoleErrors(page, consoleErrors);
  await loginAdmin(page);

  const blocks = page.locator('.news-block');
  const titles = () => page.locator('.news-block-title').allTextContents();
  const add = async (type, after = -1) => {
    const inserters = page.locator('.news-inserter');
    const inserter = inserters.nth(after + 1);
    await inserter.getByRole('button', { name: '+ Añadir bloque' }).click();
    await inserter.getByRole('button', { name: type, exact: true }).click();
  };

  try {
    await page.goto(`${backendBaseURL}/admin/news-articles/create`);
    await page.getByLabel('Título', { exact: true }).fill(title);
    await page.getByLabel('Resumen').fill('Resumen del editor E2E.');
    await page.getByRole('button', { name: 'Crear borrador' }).click();
    await expect(page.getByText('Noticia creada como borrador.')).toBeVisible();

    // Keyboard, formatting, links and plain-text paste.
    await add('Encabezado');
    await page.keyboard.type('Primera parte');
    await blocks.nth(0).getByLabel('Texto del encabezado').fill('Primera parte');
    await add('Texto', 0);
    const editor = blocks.nth(1).getByRole('textbox', { name: 'Texto del bloque' });
    await page.keyboard.type('Hola ');
    await page.keyboard.press('Control+b');
    await page.keyboard.type('club');
    await page.keyboard.press('Control+b');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Enlace');
    await page.keyboard.press('Shift+Home');
    await blocks.nth(1).getByRole('button', { name: 'Enlace', exact: true }).click();
    const url = blocks.nth(1).getByLabel('Dirección del enlace');
    await url.fill('javascript:alert(1)');
    await url.press('Enter');
    await expect(blocks.nth(1).getByText('Dirección no válida.')).toBeVisible();
    await url.fill('/club');
    await url.press('Enter');
    await expect(editor.locator('a')).toHaveAttribute('href', '/club');
    await page.keyboard.press('End');
    await editor.evaluate((element) => {
      const data = new DataTransfer();
      data.setData('text/plain', '\nPegado en claro');
      data.setData('text/html', '<img src=x onerror="window.hacked = true"><b>Pegado</b>');
      element.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    });
    await expect(editor.locator('p')).toHaveCount(3);
    await expect(editor.locator('img')).toHaveCount(0);

    await add('Lista', 1);
    await blocks.nth(2).getByLabel('Elementos').fill('Uno\n\nDos');
    await add('Botón', 2);
    await blocks.nth(3).getByLabel('Texto del botón').fill('Ir');
    await blocks.nth(3).getByLabel('Enlace').fill('javascript:alert(1)');
    await add('Imagen', 3);
    await blocks.nth(4).getByLabel('Subir imagen').setInputFiles(upload('interior.png', 80, 40, [10, 90, 90, 255]));
    await blocks.nth(4).getByLabel('Texto alternativo').fill('Interior verde.');
    await blocks.nth(4).getByLabel('Procedencia privada').fill('Fixture E2E.');
    await blocks.nth(4).getByLabel(/He verificado los derechos/).check();
    await expect(blocks.nth(4).getByRole('img')).toHaveJSProperty('complete', true);
    expect(await blocks.nth(4).getByRole('img').evaluate((image) => image.naturalWidth)).toBe(80);

    // A rejected save keeps everything, including the chosen cover file.
    await page.getByLabel(/Imagen principal/).setInputFiles(upload('cover.png', 96, 54, [90, 20, 20, 255]));
    await page.getByRole('button', { name: 'Guardar noticia' }).click();
    await expect(page.getByRole('alert').filter({ hasText: 'No se ha guardado la noticia' })).toBeFocused();
    await expect(blocks.nth(3).getByText(/Bloque 4 \(Botón\)/)).toBeVisible();
    await expect(editor.locator('p')).toHaveCount(3);
    expect(await page.getByLabel(/Imagen principal/).evaluate((input) => input.files.length)).toBe(1);

    // Duplicate, move with buttons, drag and delete.
    await blocks.nth(3).getByLabel('Enlace').fill('https://example.test');
    await blocks.nth(0).getByRole('button', { name: 'Duplicar' }).click();
    await blocks.nth(1).getByLabel('Texto del encabezado').fill('Segunda parte');
    await blocks.nth(1).getByRole('button', { name: 'Bajar' }).click();
    await expect(blocks.nth(2).getByRole('button', { name: 'Bajar' })).toBeFocused();
    expect(await titles()).toEqual(['1. Encabezado', '2. Texto', '3. Encabezado', '4. Lista', '5. Botón', '6. Imagen']);
    // Origin and destination must be visible at once: the page does not scroll during the drag.
    await page.setViewportSize({ width: 1280, height: 3000 });
    await blocks.nth(5).locator('.news-block-handle')
      .dragTo(blocks.nth(0).locator('.news-block-card'), { targetPosition: { x: 200, y: 5 } });
    expect(await titles()).toEqual(['1. Imagen', '2. Encabezado', '3. Texto', '4. Encabezado', '5. Lista', '6. Botón']);
    page.once('dialog', (dialog) => dialog.accept());
    await blocks.nth(5).getByRole('button', { name: 'Eliminar' }).click();
    await expect(blocks).toHaveCount(5);
    await saveArticle(page);

    await expect(blocks).toHaveCount(5);
    expect(await titles()).toEqual(['1. Imagen', '2. Encabezado', '3. Texto', '4. Encabezado', '5. Lista']);
    const saved = JSON.parse(await page.locator('#news-document').textContent());
    expect(saved.blocks[2].data.paragraphs).toEqual([
      [{ text: 'Hola ' }, { text: 'club', bold: true }],
      [{ text: 'Enlace', href: '/club' }],
      [{ text: 'Pegado en claro' }],
    ]);
    expect(saved.blocks[3].data.text).toBe('Segunda parte');
    expect(saved.blocks[4].data.items).toEqual(['Uno', 'Dos']);
    expect(saved.images).toHaveLength(1);
    expect(await page.evaluate(() => window.hacked)).toBeUndefined();

    // A second tab saves first; this one must neither overwrite it nor lose its text.
    const other = await context.newPage();
    await other.goto(page.url());
    await other.getByLabel('Resumen').fill('Resumen de la otra pestaña.');
    await saveArticle(other);
    await other.close();
    await page.getByLabel('Resumen').fill('Resumen desfasado.');
    await page.getByRole('button', { name: 'Guardar noticia' }).click();
    await expect(page.getByText(/se guardó desde otra pestaña/)).toBeVisible();
    await expect(page.getByLabel('Resumen')).toHaveValue('Resumen desfasado.');
    page.once('dialog', (dialog) => dialog.accept());
    await page.reload();
    await expect(page.getByLabel('Resumen')).toHaveValue('Resumen de la otra pestaña.');

    await page.setViewportSize({ width: 320, height: 900 });
    await expect.poll(() => page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    )).toBe(true);
    // Only the two rejected saves may reach the console.
    expect(consoleErrors.filter((message) => ! /status of (422|409)/.test(message))).toEqual([]);
  } finally {
    // Another tab: this one may still ask before discarding unsaved changes.
    await deleteIfPresent(await context.newPage(), title);
  }
});

test('publica una noticia por bloques y la representa completa en la web', async ({ page, context }) => {
  const title = 'Noticia E2E Bloques';
  const publicPath = '/noticias/noticia-e2e-bloques';
  const apiUrl = `${backendBaseURL}/api/v1/news/noticia-e2e-bloques`;
  const consoleErrors = [];
  collectConsoleErrors(page, consoleErrors);
  await loginAdmin(page);

  const blocks = page.locator('.news-block');
  const add = async (type) => {
    const inserter = page.locator('.news-inserter').last();
    await inserter.getByRole('button', { name: '+ Añadir bloque' }).click();
    await inserter.getByRole('button', { name: type, exact: true }).click();

    return blocks.last();
  };
  const describeImage = async (scope, alt) => {
    await scope.getByLabel('Texto alternativo').fill(alt);
    await scope.getByLabel('Procedencia privada').fill('PRIVADO-E2E');
    await scope.getByLabel(/He verificado los derechos/).check();
  };

  try {
    await createDraft(page, {
      title,
      slug: 'noticia-e2e-bloques',
      excerpt: 'Resumen de la noticia por bloques.',
      body: 'Visita la web del club',
      image: upload('cover.png', 96, 54, [15, 95, 180, 255]),
      alt: 'Portada azul.',
      source: 'PRIVADO-E2E',
    });
    const textBlock = blocks.first();
    await textBlock.getByRole('textbox', { name: 'Texto del bloque' }).click();
    await page.keyboard.press('Control+a');
    await textBlock.getByRole('button', { name: 'Enlace', exact: true }).click();
    await textBlock.getByLabel('Dirección del enlace').fill('/club');
    await textBlock.getByLabel('Dirección del enlace').press('Enter');

    await (await add('Encabezado')).getByLabel('Texto del encabezado').fill('Las partidas');
    const imageBlock = await add('Imagen');
    await imageBlock.getByLabel('Subir imagen').setInputFiles(upload('wide.png', 700, 400, [20, 150, 75, 255]));
    await describeImage(imageBlock, 'Interior verde.');
    await imageBlock.getByLabel('Pie de fotografía (opcional)').fill('Pie de la imagen.');
    await imageBlock.getByLabel('Crédito público (opcional)').fill('Foto del club');
    const gallery = await add('Galería');
    await gallery.getByLabel('Añadir imágenes a la galería').setInputFiles([
      upload('one.png', 400, 300, [170, 75, 25, 255]),
      upload('two.png', 300, 400, [130, 35, 175, 255]),
    ]);
    await expect(gallery.locator('.news-image')).toHaveCount(2);
    await describeImage(gallery.locator('.news-image').nth(0), 'Galería naranja.');
    await describeImage(gallery.locator('.news-image').nth(1), 'Galería violeta.');
    const list = await add('Lista');
    await list.getByLabel('Tipo de lista').selectOption('1');
    await list.getByLabel('Elementos').fill('Uno\nDos');
    const button = await add('Botón');
    await button.getByLabel('Texto del botón').fill('Más noticias');
    await button.getByLabel('Enlace').fill('/noticias');
    const documentBlock = await add('Documento enlazado');
    await documentBlock.getByLabel('Nombre del documento').fill('Bases');
    await documentBlock.getByLabel('Enlace').fill('https://example.test/bases.pdf');
    await saveArticle(page);
    const imageId = JSON.parse(await page.locator('#news-document').textContent()).images[0].id;
    expect((await page.request.get(`${apiUrl}/images/${imageId}`)).status()).toBe(404);
    await publishOpenArticle(page);

    const response = await page.request.get(apiUrl);
    const payload = await response.text();
    const { data } = JSON.parse(payload);
    expect(data.body).toContain('Las partidas');
    expect(data.blocks.map(({ type }) => type))
      .toEqual(['text', 'heading', 'image', 'gallery', 'list', 'button', 'document_link']);
    for (const privateValue of ['PRIVADO-E2E', 'image_key', 'rights', 'edit_version']) {
      expect(payload).not.toContain(privateValue);
    }

    await page.goto(publicPath);
    const article = page.getByRole('article');
    await expect(article.getByRole('heading', { level: 1 })).toHaveText(title);
    await expect(article.getByRole('heading', { name: 'Las partidas', level: 2 })).toBeVisible();
    await expect(article.getByRole('link', { name: 'Visita la web del club' })).toHaveAttribute('href', '/club');
    await expect(article.getByText('Pie de la imagen.')).toBeVisible();
    await expect(article.getByText('Foto del club')).toBeVisible();
    await expect(article.locator('ol > li')).toHaveText(['Uno', 'Dos']);
    await expect(article.getByRole('link', { name: 'Documento Bases' }))
      .toHaveAttribute('href', 'https://example.test/bases.pdf');
    for (const name of ['Interior verde.', 'Galería naranja.', 'Galería violeta.']) {
      const image = article.getByRole('img', { name });
      await image.scrollIntoViewIfNeeded();
      await expect.poll(() => image.evaluate((element) => element.naturalWidth)).toBeGreaterThan(0);
    }
    await expect(article.getByRole('img', { name: 'Interior verde.' })).toHaveAttribute('srcset', /\/320 320w/);

    // Real modal: keyboard, contained focus and focus back to the thumbnail.
    const opener = page.getByRole('button', { name: /Ampliar imagen 1 de 2/ });
    await opener.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Imagen ampliada' });
    await expect(dialog.getByRole('img', { name: 'Galería naranja.' })).toBeVisible();
    await page.keyboard.press('ArrowRight');
    await expect(dialog.getByRole('img', { name: 'Galería violeta.' })).toBeVisible();
    await expect(dialog.getByRole('status')).toHaveText('2 de 2');
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(opener).toBeFocused();

    await page.setViewportSize({ width: 320, height: 800 });
    await expect.poll(() => page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    )).toBe(true);
    await opener.click();
    await expect(dialog.getByRole('button', { name: 'Cerrar' })).toBeInViewport();
    await dialog.getByRole('button', { name: 'Cerrar' }).click();
    await article.getByRole('link', { name: 'Más noticias' }).click();
    await expect(page).toHaveURL(/\/noticias$/);
    await expect(page.getByRole('link', { name: `Leer noticia: ${title}` })).toBeVisible();
    expect(consoleErrors).toEqual([]);
  } finally {
    await deleteIfPresent(await context.newPage(), title);
  }
});

test('comparte cada noticia con sus metadatos en el HTML inicial y en la navegación', async ({ page, context, browser }) => {
  const title = 'Noticia E2E "Social" & <b>segura</b>';
  const slug = 'noticia-e2e-social';
  const consoleErrors = [];
  collectConsoleErrors(page, consoleErrors);
  await loginAdmin(page);
  process.env.VITE_API_BASE_URL = `${backendBaseURL}/api/v1`;
  process.env.VITE_PUBLIC_SITE_URL = 'https://example.test';
  const { default: middleware } = await import('../middleware.js');
  // The test server is not Vercel: the same middleware answers the direct visit.
  const visit = (origin) => middleware(new Request(`${origin}/noticias/${slug}`));
  const social = (target) => target.locator('head').evaluate((head) => (
    [...head.querySelectorAll('meta[property], meta[name^="twitter:"]')]
      .map((meta) => [meta.getAttribute('property') ?? meta.name, meta.content])
  ));

  try {
    await createDraft(page, {
      title: 'Noticia E2E Social',
      slug,
      excerpt: 'Resumen social.',
      body: 'Contenido social.',
      image: upload('social.png', 320, 180, [15, 95, 180, 255]),
      alt: 'Portada "azul".',
      source: 'Fixture E2E.',
      seoTitle: title,
    });
    await page.goto('/noticias');
    const webOrigin = await page.evaluate(() => window.location.origin);
    expect((await visit(webOrigin)).headers.get('x-middleware-next')).toBe('1');

    // The panel previews the draft and its social card.
    await openAdminArticle(page, 'Noticia E2E Social');
    await expect(page.locator('.news-social-card')).toContainText(title);
    const card = page.getByRole('img', { name: /al compartir la noticia/ });
    await card.scrollIntoViewIfNeeded();
    await expect.poll(() => card.evaluate((image) => [image.naturalWidth, image.naturalHeight])).toEqual([1200, 630]);
    const [preview] = await Promise.all([
      context.waitForEvent('page'),
      page.getByRole('link', { name: 'Vista previa' }).click(),
    ]);
    await expect(preview.getByRole('heading', { name: 'Noticia E2E Social', level: 1 })).toBeVisible();
    await expect(preview.getByText('Contenido social.')).toBeVisible();
    await preview.close();
    await publishOpenArticle(page);

    const html = await (await visit(webOrigin)).text();
    const visitor = await browser.newContext({ javaScriptEnabled: false });
    const crawler = await visitor.newPage();
    await crawler.setContent(html);
    const initial = await social(crawler);
    await visitor.close();
    expect(Object.fromEntries(initial)).toMatchObject({
      'og:type': 'article',
      'og:title': title,
      'og:description': 'Resumen social.',
      'og:url': `https://example.test/noticias/${slug}`,
      'og:image:alt': 'Portada "azul".',
      'twitter:card': 'summary_large_image',
    });
    const image = await page.request.get(Object.fromEntries(initial)['og:image']);
    expect([image.status(), image.headers()['content-type']]).toEqual([200, 'image/jpeg']);

    // React takes over the same tags, without duplicates or leftovers. Chromium treats a stubbed
    // document as public, so it needs permission to reach the local API.
    await context.grantPermissions(['local-network-access'], { origin: webOrigin });
    await page.route(`**/noticias/${slug}`, (route) => route.fulfill({ contentType: 'text/html', body: html }));
    await page.goto(`/noticias/${slug}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Noticia E2E Social');
    await expect.poll(() => social(page)).toEqual(initial);
    await expect(page).toHaveTitle(`${title} | Club Galotxes Monòver`);
    await expect(page.locator('title')).toHaveCount(1);
    await expect(page.locator('meta[name="description"]')).toHaveCount(1);
    await page.getByRole('link', { name: 'Volver a Noticias' }).click();
    await expect.poll(async () => Object.fromEntries(await social(page))['og:title']).toBe('Club Galotxes Monòver');
    const general = Object.fromEntries(await social(page));
    expect(general['og:image']).toBe('https://example.test/media/social/club-galotxes.jpg');
    expect(general).not.toHaveProperty('article:published_time');
    expect(consoleErrors).toEqual([]);
  } finally {
    await deleteIfPresent(await context.newPage(), 'Noticia E2E Social');
  }
});

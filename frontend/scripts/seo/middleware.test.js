// @vitest-environment node
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import middleware, { config, TIMEOUT_MS } from '../../middleware.js';
import { createPublicSiteConfig } from '../../src/seo/seoConfig.js';
import { renderInitialHtmlSeo } from './assets.js';

const siteUrl = 'https://example.test';
const apiUrl = 'https://api.example.test/api/v1';
const indexHtml = renderInitialHtmlSeo(
  readFileSync(new URL('../../index.html', import.meta.url), 'utf8'),
  createPublicSiteConfig({ VITE_PUBLIC_SITE_URL: siteUrl }),
);
const article = (overrides = {}) => ({
  slug: 'final',
  title: 'Final',
  excerpt: 'Resumen.',
  published_at: '2026-08-21T10:00:00+00:00',
  seo_title: null,
  seo_description: null,
  content_format: 'text',
  image: { alt: 'Pista' },
  social_image: { url: `${apiUrl}/news/final/social/0123456789abcdef`, width: 1200, height: 630 },
  ...overrides,
});

const realFetch = globalThis.fetch;
let api;
let page;
const request = (path = '/noticias/final', init) => new Request(`https://preview.example.test${path}`, init);
const visit = (...args) => middleware(request(...args));
const isPassThrough = (response) => response.headers.get('x-middleware-next') === '1';

describe('news Routing Middleware', () => {
  beforeEach(() => {
    vi.stubEnv('VITE_API_BASE_URL', apiUrl);
    vi.stubEnv('VITE_PUBLIC_SITE_URL', siteUrl);
    vi.stubEnv('VITE_PUBLIC_INDEXING_ENABLED', 'false');
    api = vi.fn(async () => Response.json({ data: article() }));
    page = vi.fn(async () => new Response(indexHtml));
    vi.stubGlobal('fetch', vi.fn((url, init) => (
      String(url).startsWith(apiUrl) ? api(String(url), init) : page(String(url), init)
    )));
  });

  afterEach(() => {
    vi.unstubAllEnvs();
    vi.unstubAllGlobals();
  });

  it('only declares the news detail route', () => {
    expect(config).toEqual({ matcher: '/noticias/:slug', runtime: 'nodejs' });
  });

  it.each(['text', 'blocks'])('replaces the general tags with those of a %s article', async (format) => {
    api.mockResolvedValue(Response.json({ data: article({ content_format: format }) }));
    const response = await visit();
    const html = await response.text();
    const keys = [...html.matchAll(/<meta (?:name|property)="([^"]+)"/g)].map(([, key]) => key);

    expect(response.status).toBe(200);
    expect(response.headers.get('content-type')).toBe('text/html; charset=utf-8');
    expect(response.headers.get('cache-control')).toBe('public, max-age=0, must-revalidate');
    expect(new Set(keys).size).toBe(keys.length);
    expect(html.match(/<title>.*<\/title>/g)).toEqual(['<title>Final | Club Galotxes Monòver</title>']);
    for (const tag of [
      '<meta property="og:type" content="article" />',
      '<meta property="og:title" content="Final" />',
      '<meta property="og:description" content="Resumen." />',
      '<meta property="og:url" content="https://example.test/noticias/final" />',
      `<meta property="og:image" content="${apiUrl}/news/final/social/0123456789abcdef" />`,
      '<meta property="og:image:alt" content="Pista" />',
      '<meta property="article:published_time" content="2026-08-21T10:00:00+00:00" />',
      '<meta name="twitter:card" content="summary_large_image" />',
      '<meta name="robots" content="noindex, nofollow" />',
      '<div id="root"></div>',
    ]) expect(html).toContain(tag);
    expect(html).not.toContain('canonical');
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(api.mock.calls[0][0]).toBe(`${apiUrl}/news/final`);
    expect(page.mock.calls[0][0]).toBe('https://preview.example.test/index.html');
  });

  it('prefers SEO values and escapes text, attributes and replacement patterns', async () => {
    api.mockResolvedValue(Response.json({ data: article({
      seo_title: '</title><script>alert(1)</script> $& $1',
      seo_description: '"><img src=x onerror=\'x\'> & <!-- galotxas-head:end -->',
    }) }));
    const html = await (await visit()).text();

    expect(html).toContain('<title>&lt;/title&gt;&lt;script&gt;alert(1)&lt;/script&gt; $&amp; $1 | Club Galotxes Monòver</title>');
    expect(html).toContain('content="&quot;&gt;&lt;img src=x onerror=&#39;x&#39;&gt; &amp; &lt;!-- galotxas-head:end --&gt;"');
    expect(html).not.toContain('<script>alert');
    expect(html).not.toContain('<img');
  });

  it('sends protection credentials to its own deployment only', async () => {
    await visit('/noticias/final', { headers: { cookie: 'a=1', 'x-vercel-protection-bypass': 's', 'x-other': 'x' } });

    expect(Object.fromEntries(page.mock.calls[0][1].headers))
      .toEqual({ cookie: 'a=1', 'x-vercel-protection-bypass': 's' });
    expect(api.mock.calls[0][1].headers).toEqual({ Accept: 'application/json' });
    expect(api.mock.calls[0][1].redirect).toBe('error');
  });

  it.each([302, 307])('never carries protection credentials through a %i redirect', async (status) => {
    const listen = (handler) => new Promise((resolve) => {
      const server = createServer(handler).listen(0, '127.0.0.1', () => resolve(server));
    });
    const origin = (server) => `http://127.0.0.1:${server.address().port}`;
    const elsewhere = vi.fn((_, response) => response.end(indexHtml));
    const other = await listen(elsewhere);
    const deployment = vi.fn((_, response) => {
      response.writeHead(status, { Location: `${origin(other)}/index.html` }).end();
    });
    const own = await listen(deployment);
    page.mockImplementation(realFetch);

    try {
      const response = await middleware(new Request(`${origin(own)}/noticias/final`, {
        headers: { cookie: 'a=1', 'x-vercel-protection-bypass': 's' },
      }));

      expect(isPassThrough(response)).toBe(true);
      expect(deployment).toHaveBeenCalledOnce();
      expect(deployment.mock.calls[0][0].headers['x-vercel-protection-bypass']).toBe('s');
      expect(elsewhere).not.toHaveBeenCalled();
    } finally {
      own.close();
      other.close();
    }
  });

  it.each([
    ['the article is not public', () => api.mockResolvedValue(new Response('{}', { status: 404 }))],
    ['the API fails', () => api.mockResolvedValue(new Response('x', { status: 503 }))],
    ['the API is unreachable', () => api.mockRejectedValue(new TypeError('fetch failed'))],
    ['the API returns invalid JSON', () => api.mockResolvedValue(new Response('<html>'))],
    ['the API returns no data', () => api.mockResolvedValue(Response.json(null))],
    ['the article is another one', () => api.mockResolvedValue(Response.json({ data: article({ slug: 'otra' }) }))],
    ['the title is invalid', () => api.mockResolvedValue(Response.json({ data: article({ title: {} }) }))],
    ['the date is invalid', () => api.mockResolvedValue(Response.json({ data: article({ published_at: 'x' }) }))],
    ['the image belongs to another origin', () => api.mockResolvedValue(Response.json({ data: article({
      social_image: { ...article().social_image, url: 'https://evil.test/api/v1/news/final/social/0123456789abcdef' },
    }) }))],
    ['the image is signed', () => api.mockResolvedValue(Response.json({ data: article({
      social_image: { ...article().social_image, url: `${article().social_image.url}?X-Amz-Signature=x` },
    }) }))],
    ['the page is a login screen', () => page.mockResolvedValue(new Response('<html>Log in</html>'))],
    ['the page is unavailable', () => page.mockResolvedValue(new Response('', { status: 401 }))],
    ['the API is not configured', () => vi.stubEnv('VITE_API_BASE_URL', '')],
    ['the site is not configured', () => vi.stubEnv('VITE_PUBLIC_SITE_URL', '')],
  ])('leaves the SPA untouched when %s', async (_, arrange) => {
    arrange();
    expect(isPassThrough(await visit())).toBe(true);
  });

  it.each(['/noticias/Final', '/noticias/a%2Fb', '/noticias/a_b', '/noticias/final.xml'])(
    'does not query the API for %s',
    async (path) => {
      expect(isPassThrough(await visit(path))).toBe(true);
      expect(fetch).not.toHaveBeenCalled();
    },
  );

  it('gives up on a slow API when the time limit expires', async () => {
    const limit = new AbortController();
    const timeout = vi.spyOn(AbortSignal, 'timeout').mockReturnValue(limit.signal);
    api.mockImplementation((_, { signal }) => new Promise((resolve, reject) => {
      signal.addEventListener('abort', () => reject(signal.reason));
      limit.abort(new DOMException('Timeout', 'TimeoutError'));
    }));

    expect(isPassThrough(await visit())).toBe(true);
    expect(timeout).toHaveBeenCalledWith(TIMEOUT_MS);
    expect(TIMEOUT_MS).toBe(2000);
    timeout.mockRestore();
  });
});

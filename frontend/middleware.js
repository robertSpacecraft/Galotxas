import { next } from '@vercel/functions';
import { normalizeNewsSocialImage } from './src/features/news/newsSocialImageContract.js';
import { createPublicSiteConfig, joinPublicUrl } from './src/seo/seoConfig.js';
import { createSocialTags, formatPageTitle, replaceHead } from './src/seo/socialMetadata.js';

/**
 * Vercel Routing Middleware: añade al HTML inicial los metadatos de cada noticia pública. Ante
 * cualquier fallo o demora se sirve la SPA sin cambios. No distingue rastreadores de personas.
 */
export const config = { matcher: '/noticias/:slug', runtime: 'nodejs' };

export const TIMEOUT_MS = 2000;

const isText = (value) => typeof value === 'string' && value.trim() !== '';
const isOptionalText = (value) => value === null || typeof value === 'string';

const fetchArticle = async (slug, signal) => {
  const apiUrl = new URL(process.env.VITE_API_BASE_URL);
  const response = await fetch(`${apiUrl.href.replace(/\/+$/, '')}/news/${slug}`, {
    headers: { Accept: 'application/json' },
    redirect: 'error',
    signal,
  });
  if (!response.ok) return null;

  const { data } = await response.json();
  const image = normalizeNewsSocialImage(data?.social_image, slug);
  const isValid = data?.slug === slug
    && isText(data.title)
    && isText(data.excerpt)
    && isOptionalText(data.seo_title)
    && isOptionalText(data.seo_description)
    && !Number.isNaN(Date.parse(data.published_at))
    && isText(data.image?.alt)
    && image !== null
    && new URL(image.url).origin === apiUrl.origin;

  return isValid ? {
    title: data.seo_title || data.title,
    description: data.seo_description || data.excerpt,
    publishedAt: data.published_at,
    image: { ...image, alt: data.image.alt },
  } : null;
};

const fetchDocument = async (request, signal) => {
  // Las credenciales solo vuelven a este mismo despliegue, que puede estar protegido.
  const headers = new Headers();
  for (const name of ['cookie', 'x-vercel-protection-bypass']) {
    const value = request.headers.get(name);
    if (value) headers.set(name, value);
  }
  const response = await fetch(new URL('/index.html', request.url), {
    headers,
    // `fetch` conservaría las cabeceras propias al seguir una redirección a otro origen.
    redirect: 'error',
    signal,
  });

  return response.ok ? response.text() : null;
};

export default async function middleware(request) {
  const { pathname } = new URL(request.url);
  const slug = /^\/noticias\/([a-z0-9]+(?:-[a-z0-9]+)*)\/?$/.exec(pathname)?.[1];
  if (request.method !== 'GET' || !slug) return next();

  try {
    const { siteUrl } = createPublicSiteConfig(process.env);
    if (!siteUrl) return next();

    const signal = AbortSignal.timeout(TIMEOUT_MS);
    const [article, html] = await Promise.all([
      fetchArticle(slug, signal),
      fetchDocument(request, signal),
    ]);
    const document = article && html && replaceHead(html, {
      title: formatPageTitle(article.title),
      description: article.description,
      tags: createSocialTags({ siteUrl, url: joinPublicUrl(siteUrl, `/noticias/${slug}`), article }),
    });
    if (!document) return next();

    return new Response(document, {
      headers: {
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': 'public, max-age=0, must-revalidate',
      },
    });
  } catch {
    return next();
  }
}

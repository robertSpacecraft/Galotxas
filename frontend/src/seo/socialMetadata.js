import { joinPublicUrl } from './seoConfig.js';
import { PUBLIC_SITE_NAME } from './seoManifest.js';

export const DEFAULT_SOCIAL_DESCRIPTION = 'Campeonatos, resultados, rankings, noticias y escuela del Club Galotxes Monòver.';

/** Variante de `src/assets/home/hero-desktop.webp`: se sustituyen juntas. */
export const DEFAULT_SOCIAL_IMAGE = Object.freeze({
  path: '/media/social/club-galotxes.jpg',
  width: 1200,
  height: 630,
  alt: 'Jugadores durante una partida de galotxas.',
});

const START_MARKER = '<!-- galotxas-head:start -->';
const END_MARKER = '<!-- galotxas-head:end -->';

export const formatPageTitle = (title) => (
  title === PUBLIC_SITE_NAME ? title : `${title} | ${PUBLIC_SITE_NAME}`
);

/**
 * Etiquetas Open Graph y Twitter Card. Sin `article`, las generales del Club. Las comparten el HTML
 * inicial, el middleware de noticias y React, para que nunca difieran.
 */
export const createSocialTags = ({ siteUrl, url = null, article = null }) => {
  const title = article?.title ?? PUBLIC_SITE_NAME;
  const description = article?.description ?? DEFAULT_SOCIAL_DESCRIPTION;
  // Una URL relativa no sirve en Open Graph: sin origen público no hay imagen general.
  const image = article?.image ?? (siteUrl
    ? { ...DEFAULT_SOCIAL_IMAGE, url: joinPublicUrl(siteUrl, DEFAULT_SOCIAL_IMAGE.path) }
    : null);

  return [
    ['property', 'og:type', article ? 'article' : 'website'],
    ['property', 'og:site_name', PUBLIC_SITE_NAME],
    ['property', 'og:locale', 'es_ES'],
    ['property', 'og:title', title],
    ['property', 'og:description', description],
    ['property', 'og:url', url],
    ['property', 'og:image', image?.url],
    ['property', 'og:image:width', image?.width],
    ['property', 'og:image:height', image?.height],
    ['property', 'og:image:alt', image?.alt],
    ['property', 'article:published_time', article?.publishedAt],
    ['name', 'twitter:card', image ? 'summary_large_image' : 'summary'],
    ['name', 'twitter:title', title],
    ['name', 'twitter:description', description],
    ['name', 'twitter:image', image?.url],
    ['name', 'twitter:image:alt', image?.alt],
  ]
    .filter(([, , content]) => content !== null && content !== undefined)
    .map(([attribute, key, content]) => ({ attribute, key, content: String(content) }));
};

export const escapeHtml = (value) => String(value)
  .replaceAll('&', '&amp;')
  .replaceAll('<', '&lt;')
  .replaceAll('>', '&gt;')
  .replaceAll('"', '&quot;')
  .replaceAll("'", '&#39;');

const renderHead = ({ title, description, tags }) => [
  START_MARKER,
  `<title>${escapeHtml(title)}</title>`,
  `<meta name="description" content="${escapeHtml(description)}" />`,
  ...tags.map(({ attribute, key, content }) => (
    `<meta ${attribute}="${key}" content="${escapeHtml(content)}" />`
  )),
  END_MARKER,
].join('\n    ');

/** Sustituye el bloque delimitado de `index.html`. Devuelve `null` si no aparece exactamente una vez. */
export const replaceHead = (html, head) => {
  const [before, block, ...extraStarts] = html.split(START_MARKER);
  const [, after, ...extraEnds] = (block ?? '').split(END_MARKER);
  if (after === undefined || extraStarts.length > 0 || extraEnds.length > 0) return null;

  return `${before}${renderHead(head)}${after}`;
};

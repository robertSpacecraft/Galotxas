const isPositiveInteger = (value) => Number.isInteger(value) && value > 0;

/** Portada para redes. Devuelve `null` si no es la ruta versionada de esa noticia. */
export const normalizeNewsSocialImage = (image, slug) => {
  if (!isPositiveInteger(image?.width) || !isPositiveInteger(image.height)) return null;

  let url;
  try {
    url = new URL(image.url);
  } catch {
    return null;
  }

  const prefix = `/api/v1/news/${slug}/social/`;
  const isStable = ['http:', 'https:'].includes(url.protocol)
    && url.username === ''
    && url.password === ''
    && url.search === ''
    && url.hash === ''
    && url.pathname.startsWith(prefix)
    && /^[0-9a-f]{16}$/.test(url.pathname.slice(prefix.length));

  return isStable ? { url: url.href, width: image.width, height: image.height } : null;
};

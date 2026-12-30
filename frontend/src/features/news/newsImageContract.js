import { normalizeResponsiveVariants } from '../../utils/responsiveImageContract';

const isPositiveInteger = (value) => Number.isInteger(value) && value > 0;

const stablePath = (value) => {
  if (typeof value !== 'string' || value.trim() === '' || /x-amz-/i.test(value)) return null;

  try {
    const url = new URL(value, window.location.origin);
    const isStable = ['http:', 'https:'].includes(url.protocol)
      && url.username === ''
      && url.password === ''
      && url.search === ''
      && url.hash === '';

    return isStable ? url.pathname : null;
  } catch {
    return null;
  }
};

/** Devuelve `null` si la imagen no apunta a una ruta estable de su noticia o está incompleta. */
export const normalizeNewsImage = (image, isExpectedPath) => {
  const path = stablePath(image?.url);
  if (
    path === null
    || !isExpectedPath(path)
    || !isPositiveInteger(image.width)
    || !isPositiveInteger(image.height)
    || typeof image.alt !== 'string'
    || image.alt.trim() === ''
    || !(image.credit === null || typeof image.credit === 'string')
  ) {
    return null;
  }

  const variants = normalizeResponsiveVariants({
    variants: image.variants,
    masterUrl: image.url,
    masterPath: path,
  }) ?? [];

  return {
    url: image.url,
    width: image.width,
    height: image.height,
    alt: image.alt,
    credit: image.credit,
    ...(variants.length > 0 ? { variants } : {}),
  };
};

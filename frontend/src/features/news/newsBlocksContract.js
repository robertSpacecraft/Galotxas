import { normalizeNewsImage } from './newsImageContract';

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const isText = (value) => typeof value === 'string' && value.trim() !== '';
const compact = (values) => values.filter((value) => value !== null);

/** Mismas reglas que el servidor: http(s), correo o ruta interna. `null` si no es admisible. */
export const normalizeNewsLink = (value, { allowMail = true } = {}) => {
  if (!isText(value) || /[\p{C}\p{Z}\\<>"]/u.test(value)) return null;
  if (/^\/(?!\/)/.test(value)) return value;
  if (allowMail && /^mailto:[^@/?#:]+@[^@/?#:]+$/.test(value)) return value;

  const match = /^https?:\/\/[^/?#@:]+(?::(\d{1,5}))?(?:[/?#]|$)/i.exec(value);
  const port = Number(match?.[1] ?? 443);

  return match !== null && port >= 1 && port <= 65535 ? value : null;
};

const normalizeFragment = (fragment) => {
  if (!isObject(fragment) || typeof fragment.text !== 'string' || fragment.text === '') return null;
  // Un destino no admisible pierde el enlace, no el texto.
  const href = normalizeNewsLink(fragment.href);

  return {
    text: fragment.text,
    bold: fragment.bold === true,
    italic: fragment.italic === true,
    href,
  };
};

const normalizeImageItem = (item, slug) => {
  const prefix = `/api/v1/news/${slug}/images/`;
  const image = normalizeNewsImage(
    item,
    (path) => path.startsWith(prefix) && /^[1-9]\d*$/.test(path.slice(prefix.length)),
  );

  return image === null ? null : { ...image, caption: isText(item.caption) ? item.caption : null };
};

const normalizeLinkBlock = (data, options) => {
  const url = normalizeNewsLink(data.url, options);

  return isText(data.label) && url !== null ? { label: data.label, url } : null;
};

const normalizers = {
  heading: ({ level, text }) => ([2, 3, 4].includes(level) && isText(text) ? { level, text } : null),
  text: ({ paragraphs }) => {
    if (!Array.isArray(paragraphs)) return null;
    const valid = paragraphs
      .map((fragments) => (Array.isArray(fragments) ? compact(fragments.map(normalizeFragment)) : []))
      .filter((fragments) => fragments.length > 0);

    return valid.length > 0 ? { paragraphs: valid } : null;
  },
  image: (data, slug) => {
    const image = normalizeImageItem(data, slug);

    return image === null ? null : { image };
  },
  gallery: ({ images }, slug) => {
    if (!Array.isArray(images)) return null;
    const valid = compact(images.map((item) => normalizeImageItem(item, slug)));

    return valid.length > 0 ? { images: valid } : null;
  },
  list: ({ ordered, items }) => {
    const valid = Array.isArray(items) ? items.filter(isText) : [];

    return valid.length > 0 ? { ordered: ordered === true, items: valid } : null;
  },
  button: (data) => normalizeLinkBlock(data),
  document_link: (data) => normalizeLinkBlock(data, { allowMail: false }),
};

const normalizeBlock = (block, slug) => {
  if (!isObject(block) || !isObject(block.data) || !Object.hasOwn(normalizers, block.type)) return null;
  const data = normalizers[block.type](block.data, slug);

  return data === null ? null : { type: block.type, data };
};

/**
 * Bloques representables. Los desconocidos o inválidos se omiten; sin ninguno válido, la página
 * muestra `body`, igual que con las noticias de texto y las respuestas sin `content_format`.
 */
export const normalizeNewsBlocks = ({ content_format: format, blocks }, slug) => (
  format === 'blocks' && Array.isArray(blocks)
    ? compact(blocks.map((block) => normalizeBlock(block, slug)))
    : []
);

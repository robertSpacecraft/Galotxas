import { describe, expect, it } from 'vitest';
import { normalizeNewsLink } from './newsBlocksContract';
import { InvalidNewsResponseError, normalizeNewsArticleResponse } from './newsContract';

const base = 'https://api.example.test/api/v1/news/final';
const image = (id, overrides = {}) => ({
  url: `${base}/images/${id}`,
  width: 700,
  height: 400,
  alt: `Imagen ${id}`,
  credit: null,
  caption: null,
  ...overrides,
});
const normalize = (overrides) => normalizeNewsArticleResponse({
  data: {
    slug: 'final',
    title: 'Final',
    excerpt: 'Resumen.',
    published_at: '2026-08-21T10:00:00+00:00',
    image: { url: `${base}/image`, width: 1600, height: 900, alt: 'Portada', credit: null },
    body: 'Proyección.',
    seo_title: null,
    seo_description: null,
    ...overrides,
  },
});
const blocksOf = (blocks) => normalize({ content_format: 'blocks', blocks }).blocks;

describe('newsBlocksContract', () => {
  it.each([
    [{}],
    [{ content_format: 'text', blocks: [] }],
    [{ content_format: 'text', blocks: [{ type: 'heading', data: { level: 2, text: 'No' } }] }],
    [{ content_format: 'futuro', blocks: [{ type: 'heading', data: { level: 2, text: 'No' } }] }],
    [{ content_format: 'blocks', blocks: null }],
  ])('keeps the textual contract %#', (overrides) => {
    expect(normalize(overrides)).toMatchObject({ body: 'Proyección.', blocks: [] });
  });

  it('requires body in both formats and counts characters like the server', () => {
    expect(() => normalize({ content_format: 'blocks', blocks: [], body: '' }))
      .toThrow(InvalidNewsResponseError);
    expect(normalize({ body: '🎾'.repeat(20000) }).body).toHaveLength(40000);
    expect(() => normalize({ body: 'a'.repeat(20001) })).toThrow(InvalidNewsResponseError);
  });

  it('keeps the order of the seven types and drops unknown fields', () => {
    const variants = [{ url: `${base}/images/7/320`, width: 320, height: 183, mime_type: 'image/webp' }];
    const blocks = blocksOf([
      { type: 'text', data: { paragraphs: [[{ text: 'Hola', bold: true, html: '<b>' }]] } },
      { type: 'heading', data: { level: 4, text: 'Título', extra: 1 } },
      { type: 'gallery', data: { images: [image(9, { caption: 'Pie' }), image(7, { variants })] } },
      { type: 'image', data: image(7, { source: 'PRIVATE' }) },
      { type: 'list', data: { ordered: true, items: ['Uno'] } },
      { type: 'button', data: { label: 'Escribir', url: 'mailto:club@example.test' } },
      { type: 'document_link', data: { label: 'Bases', url: '/bases.pdf' } },
    ]);

    expect(blocks).toEqual([
      { type: 'text', data: { paragraphs: [[{ text: 'Hola', bold: true, italic: false, href: null }]] } },
      { type: 'heading', data: { level: 4, text: 'Título' } },
      { type: 'gallery', data: { images: [image(9, { caption: 'Pie' }), image(7, { variants })] } },
      { type: 'image', data: { image: image(7) } },
      { type: 'list', data: { ordered: true, items: ['Uno'] } },
      { type: 'button', data: { label: 'Escribir', url: 'mailto:club@example.test' } },
      { type: 'document_link', data: { label: 'Bases', url: '/bases.pdf' } },
    ]);
  });

  it('omits unknown and invalid blocks without losing the valid ones', () => {
    expect(blocksOf([
      null,
      'texto',
      { type: 'video', data: { url: 'https://example.test' } },
      { type: 'constructor', data: {} },
      { type: 'heading', data: { level: 1, text: 'No' } },
      { type: 'heading', data: null },
      { type: 'text', data: { paragraphs: 'No' } },
      { type: 'list', data: { ordered: false, items: [] } },
      { type: 'button', data: { label: 'No', url: 'javascript:alert(1)' } },
      { type: 'document_link', data: { label: 'No', url: 'mailto:club@example.test' } },
      { type: 'document_link', data: { label: 'No', url: 'https://example.test:99999/bases.pdf' } },
      { type: 'image', data: image(1, { alt: '' }) },
      { type: 'image', data: image(1, { url: 'https://api.example.test/api/v1/news/otra/images/1' }) },
      { type: 'image', data: image(1, { url: `${base}/images/1?X-Amz-Signature=x` }) },
      { type: 'image', data: image(1, { url: `${base}/image` }) },
      { type: 'gallery', data: { images: [image(2, { width: 0 }), image(3)] } },
    ])).toEqual([{ type: 'gallery', data: { images: [image(3)] } }]);
  });

  it('keeps the text of a fragment whose link is not allowed', () => {
    expect(blocksOf([
      { type: 'text', data: { paragraphs: [[{ text: 'Texto', href: 'javascript:alert(1)' }], []] } },
    ])[0].data.paragraphs).toEqual([[{ text: 'Texto', bold: false, italic: false, href: null }]]);
  });

  it.each([
    '/', '/club?a=1#b', '/club:99999', 'https://example.test', 'HTTP://example.test:8080/x', 'https://example.test:1/',
    'https://example.test:65535?a=1', 'https://example.test:00443/', 'https://example.test/a:99999', 'mailto:a@b.es',
  ])(
    'accepts the link %s',
    (url) => expect(normalizeNewsLink(url)).toBe(url),
  );

  it.each([
    'javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.test', '/\\evil.test', '/\t/evil.test',
    'https://user:pass@evil.test', 'https:evil.test', 'https://evil.test:0/', 'https://evil.test:65536',
    'http://evil.test:99999/x', 'https://evil.test:123456', 'https://evil.test:', 'https://evil.test:80a', 'mailto:a@b.es?bcc=c@d.es', 'club', '#x', ' /club', '', null, {},
  ])('rejects the link %s', (url) => expect(normalizeNewsLink(url)).toBeNull());
});

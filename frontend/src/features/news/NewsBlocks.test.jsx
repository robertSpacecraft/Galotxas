import { fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeAll, describe, expect, it } from 'vitest';
import { installDialogPolyfill, pressEscape } from '../../test/dialog';
import { renderWithProviders } from '../../test/renderWithProviders';
import { NewsBlocks } from './NewsBlocks';

const image = (id, overrides = {}) => ({
  url: `https://api.example.test/api/v1/news/final/images/${id}`,
  width: 700,
  height: 400,
  alt: `Imagen ${id}`,
  credit: null,
  caption: null,
  ...overrides,
});
const fragment = (text, overrides = {}) => ({ text, bold: false, italic: false, href: null, ...overrides });
const show = (...blocks) => renderWithProviders(
  <NewsBlocks blocks={blocks.map(([type, data]) => ({ type, data }))} />,
);

describe('NewsBlocks', () => {
  beforeAll(installDialogPolyfill);

  it('renders headings, rich text and lists in order, without interpreting HTML', () => {
    const { container } = show(
      ['heading', { level: 2, text: 'Dos' }],
      ['text', {
        paragraphs: [
          [fragment('Hola '), fragment('club', { bold: true, italic: true }), fragment('<img src=x>')],
          [fragment('dentro', { href: '/club' }), fragment('fuera', { href: 'https://example.test/' })],
        ],
      }],
      ['heading', { level: 3, text: 'Tres' }],
      ['list', { ordered: true, items: ['Uno', 'Dos'] }],
      ['heading', { level: 4, text: 'Cuatro' }],
      ['list', { ordered: false, items: ['Tres'] }],
    );

    expect([...container.querySelectorAll('h2, p, h3, ol, h4, ul')].map(({ tagName }) => tagName))
      .toEqual(['H2', 'P', 'P', 'H3', 'OL', 'H4', 'UL']);
    expect(container.querySelector('strong em')).toHaveTextContent('club');
    expect(container.querySelector('p')).toHaveTextContent('Hola club<img src=x>');
    expect(container.querySelector('img')).toBeNull();
    expect(screen.getByRole('link', { name: 'dentro' })).not.toHaveAttribute('target');
    const external = screen.getByRole('link', { name: 'fuera' });
    expect(external).toHaveAttribute('target', '_blank');
    expect(external).toHaveAttribute('rel', 'noopener noreferrer');
  });

  it('renders buttons and linked documents with their destination', () => {
    show(
      ['button', { label: 'Inscribirse', url: '/escuela' }],
      ['button', { label: 'Escribir', url: 'mailto:club@example.test' }],
      ['document_link', { label: 'Bases', url: '/bases.pdf' }],
    );

    expect(screen.getByRole('link', { name: 'Inscribirse' })).toHaveAttribute('href', '/escuela');
    expect(screen.getByRole('link', { name: 'Escribir' })).toHaveAttribute('href', 'mailto:club@example.test');
    expect(screen.getByRole('link', { name: 'Documento Bases' })).toHaveAttribute('href', '/bases.pdf');
  });

  it('renders a responsive image with caption and credit, and a fallback when it fails', () => {
    show(['image', {
      image: image(1, {
        caption: 'Pie',
        credit: 'Autoría',
        variants: [{ url: image(1).url + '/320', width: 320, height: 183, mime_type: 'image/webp' }],
      }),
    }]);

    const element = screen.getByRole('img', { name: 'Imagen 1' });
    expect(element).toHaveAttribute('srcset', `${image(1).url}/320 320w, ${image(1).url} 700w`);
    expect(element).toHaveAttribute('sizes');
    expect(screen.getByRole('figure')).toHaveTextContent('PieAutoría');
    fireEvent.error(element);
    fireEvent.error(screen.getByRole('img'));
    expect(screen.getByRole('img', { name: /no disponible/ })).toBeInTheDocument();
  });

  it('enlarges gallery images, moves between them and gives the focus back', async () => {
    const user = userEvent.setup();
    show(['gallery', { images: [image(1), image(2, { caption: 'Segundo pie' }), image(3)] }]);
    expect(screen.getAllByRole('img').map(({ alt }) => alt)).toEqual(['Imagen 1', 'Imagen 2', 'Imagen 3']);

    const opener = screen.getByRole('button', { name: 'Ampliar imagen 2 de 3: Imagen 2' });
    await user.click(opener);
    const dialog = screen.getByRole('dialog', { name: 'Imagen ampliada' });
    expect(within(dialog).getByRole('img', { name: 'Imagen 2' })).toBeInTheDocument();
    expect(dialog).toHaveTextContent('Segundo pie');
    await user.click(within(dialog).getByRole('button', { name: 'Siguiente' }));
    expect(within(dialog).getByRole('status')).toHaveTextContent('3 de 3');
    fireEvent.keyDown(dialog, { key: 'ArrowRight' });
    expect(within(dialog).getByRole('img', { name: 'Imagen 1' })).toBeInTheDocument();
    fireEvent.keyDown(dialog, { key: 'ArrowLeft' });
    expect(within(dialog).getByRole('img', { name: 'Imagen 3' })).toBeInTheDocument();

    pressEscape(dialog);
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(opener).toHaveFocus();
  });

  it('offers no navigation in a gallery of one image', async () => {
    const user = userEvent.setup();
    show(['gallery', { images: [image(1)] }]);
    await user.click(screen.getByRole('button', { name: /Ampliar/ }));
    expect(screen.queryByRole('button', { name: 'Siguiente' })).toBeNull();
    await user.click(screen.getByRole('button', { name: 'Cerrar' }));
    expect(screen.queryByRole('dialog')).toBeNull();
  });
});

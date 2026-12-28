import { describe, expect, it } from 'vitest';
import { clubUpdateMessages, presentClubUpdate } from './clubUpdatePresentation';

const names = { category_name: 'Primera', championship_name: 'Liga de otoño' };
const category = { type: 'category', id: 12 };
const occurredAt = '2026-10-02T09:00:00.000000Z';

describe('presentClubUpdate', () => {
  it.each([
    ['news.published', { title: 'Jornada' }, { type: 'news', slug: 'jornada-1' }, 'Nueva noticia', 'Jornada', 'publicación', '/noticias/jornada-1'],
    ['championship.published', { championship_name: 'Liga de otoño' }, { type: 'championship', id: 4 },
      'Nuevo campeonato', 'Liga de otoño', 'publicación', '/torneos/4'],
    ['category.published', names, category, 'Nueva categoría', 'Liga de otoño · Primera', 'publicación', '/categories/12'],
    ['league.result_officialized', names, category, 'Resultado oficial de Liga', 'Liga de otoño · Primera', 'oficialización', '/categories/12/standings'],
    ['cup.result_officialized', names, category, 'Resultado oficial de Copa', 'Liga de otoño · Primera', 'oficialización', '/categories/12/cup'],
  ])('presenta %s con su contexto, fecha y destino', (type, context, target, title, detail, dateKind, path) => {
    expect(presentClubUpdate({ type, context, target, occurred_at: occurredAt })).toEqual({
      title, detail, path, dateLabel: `Fecha de ${dateKind}`, date: { value: occurredAt, text: expect.stringMatching(/2 oct 2026, 11:00/) },
    });
  });

  it('cubre exactamente los cinco tipos publicados', () => {
    expect(Object.keys(clubUpdateMessages)).toHaveLength(5);
  });

  it.each([
    [null], [{}], [{ type: 'toString', context: null, target: null, occurred_at: 'no' }], [{ type: 7, context: { title: {} }, target: 'x', occurred_at: 0 }],
  ])('un elemento desconocido o vacío (%j) no se rompe ni inventa datos', (update) => {
    expect(presentClubUpdate(update)).toEqual({ title: 'Novedad del club', dateLabel: 'Fecha de la novedad', detail: null, date: null, path: null });
  });

  it('conserva lo que hay de un contexto incompleto', () => {
    expect(presentClubUpdate({ type: 'category.published', context: { category_name: 'Primera', championship_name: ' ' }, target: category }))
      .toMatchObject({ detail: 'Primera', path: '/categories/12' });
  });

  it.each([
    [{ type: 'news', slug: '../player' }], [{ type: 'news', slug: '//otro.test' }], [{ type: 'news', id: 3 }], [{ type: 'category', id: '12' }],
    [{ type: 'category', id: -1 }], [{ type: 'championship' }], [{ type: 'player', id: 3 }],
  ])('no enlaza el destino inválido %j', (target) => {
    expect(presentClubUpdate({ type: 'news.published', context: {}, target }).path).toBeNull();
  });
});

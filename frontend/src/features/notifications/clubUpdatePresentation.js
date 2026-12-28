import { newsArticlePath } from '../news/newsRoutes';
import {
  getCategoryCupPath,
  getCategoryDetailPath,
  getCategoryStandingsPath,
  getChampionshipDetailPath,
} from '../../navigation/competitionRoutes';
import { formatCompetitionDateTime } from '../../utils/competitionDate';

/*
 * Textos de las novedades generales, sin JSX, como los de `notificationPresentation.js`
 * (ADR-046). Un resultado oficial solo comunica el hecho: el detalle está en su destino.
 */
export const clubUpdateMessages = Object.freeze({
  'news.published': { title: 'Nueva noticia', dateLabel: 'Fecha de publicación' },
  'championship.published': { title: 'Nuevo campeonato', dateLabel: 'Fecha de publicación' },
  'category.published': { title: 'Nueva categoría', dateLabel: 'Fecha de publicación' },
  'league.result_officialized': { title: 'Resultado oficial de Liga', dateLabel: 'Fecha de oficialización' },
  'cup.result_officialized': { title: 'Resultado oficial de Copa', dateLabel: 'Fecha de oficialización' },
});

const unknownMessage = Object.freeze({ title: 'Novedad del club', dateLabel: 'Fecha de la novedad' });

const isId = (value) => Number.isSafeInteger(value) && value > 0;
const isSlug = (value) => typeof value === 'string' && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(value);
const isText = (value) => typeof value === 'string' && value.trim() !== '';

/** Ruta pública del recurso, o `null` si el destino no es válido. */
const getPath = (type, target) => {
  if (target?.type === 'news') return isSlug(target.slug) ? newsArticlePath(target.slug) : null;
  if (!isId(target?.id)) return null;
  if (target.type === 'championship') return getChampionshipDetailPath(target.id);
  if (target.type !== 'category') return null;
  // Estas dos páginas muestran el resultado oficial vigente.
  if (type === 'league.result_officialized') return getCategoryStandingsPath(target.id);
  if (type === 'cup.result_officialized') return getCategoryCupPath(target.id);

  return getCategoryDetailPath(target.id);
};

export const presentClubUpdate = (update) => {
  const { type, context, target, occurred_at: occurredAt } = update ?? {};
  const known = typeof type === 'string' && Object.hasOwn(clubUpdateMessages, type);
  const date = typeof occurredAt === 'string' ? formatCompetitionDateTime(occurredAt, null) : null;

  return {
    ...(known ? clubUpdateMessages[type] : unknownMessage),
    detail: [context?.title, context?.championship_name, context?.category_name].filter(isText).join(' · ') || null,
    date: date ? { text: date, value: occurredAt } : null,
    path: getPath(type, target),
  };
};

import {
  getCategoryDetailPath,
  getMatchDetailPath,
} from '../../navigation/competitionRoutes';
import { dashboardTabIds, getDashboardPath } from '../../navigation/accountRoutes';
import { formatCompetitionDateTime } from '../../utils/competitionDate';

/*
 * Todos los textos de los avisos están aquí, sin JSX, para poder trasladarlos al
 * sistema de idiomas de ADR-046. Solo afirman lo que acredita el contrato de la API:
 * el estado actual se consulta en el recurso de destino.
 */
export const notificationMessages = Object.freeze({
  'match.result_recorded': {
    title: 'Resultado registrado',
    body: 'Se ha registrado el resultado de tu partido.',
  },
  'match.result_disputed': {
    title: 'Discrepancia en un resultado',
    body: 'Se ha comunicado una discrepancia. La organización debe revisarla.',
  },
  'match.dispute_resolved': {
    title: 'Discrepancia resuelta',
    body: 'La organización ha cerrado la discrepancia. Consulta el partido para ver cómo ha quedado.',
  },
  'match.postponed': {
    title: 'Partido aplazado',
    body: 'La organización ha aplazado tu partido.',
  },
  'match.cancelled': {
    title: 'Partido cancelado',
    body: 'La organización ha cancelado tu partido.',
  },
  'registration.approved': {
    title: 'Inscripción aceptada',
    body: 'La organización ha aceptado tu solicitud de inscripción.',
  },
  'registration.rejected': {
    title: 'Inscripción rechazada',
    body: 'La organización ha rechazado tu solicitud de inscripción.',
  },
  'league.entry_withdrawn': {
    title: 'Retirada en la Liga',
    body: 'Se ha registrado una retirada en una categoría en la que participas.',
  },
  'league.calendar_available': {
    title: 'Calendario disponible',
    body: 'Ya puedes consultar tu calendario de Liga.',
  },
  'cup.phase_qualified': {
    title: 'Nueva fase de Copa',
    body: 'Participas en una nueva fase de Copa.',
  },
});

const unknownMessage = Object.freeze({
  title: 'Nuevo aviso',
  body: 'Tienes un aviso de Galotxas.',
});

const resolutionBodies = Object.freeze({
  validated: 'La organización ha cerrado la discrepancia y ha validado el resultado.',
  submitted: 'La organización ha cerrado la discrepancia, pero el resultado quedó pendiente de validar.',
  scheduled: 'La organización ha cerrado la discrepancia sin resultado: el partido volvió a quedar programado.',
  postponed: 'La organización ha cerrado la discrepancia sin resultado: el partido quedó aplazado.',
  cancelled: 'La organización ha cerrado la discrepancia sin resultado: el partido quedó cancelado.',
});

const cupStageMessages = Object.freeze({
  semifinal: { title: 'Semifinales de Copa', body: 'Participas en las semifinales de Copa.' },
  final: { title: 'Final de Copa', body: 'Participas en la final de Copa.' },
  third_place: { title: 'Tercer puesto de Copa', body: 'Participas en el partido por el tercer puesto de Copa.' },
});

const ownWithdrawalMessage = Object.freeze({
  title: 'Tu retirada de la Liga',
  body: 'Se ha registrado la retirada de tu participación en la Liga.',
});

const UNAVAILABLE_DETAIL = 'Los detalles ya no están disponibles.';

const datedTypes = new Set(['match.result_recorded', 'match.result_disputed', 'cup.phase_qualified']);

const own = (dictionary, key) => (
  typeof key === 'string' && Object.hasOwn(dictionary, key) ? dictionary[key] : null
);

const getMessage = (type, context) => {
  const message = own(notificationMessages, type) ?? unknownMessage;

  if (type === 'match.dispute_resolved') {
    return { ...message, body: own(resolutionBodies, context?.resolution_status) ?? message.body };
  }
  if (type === 'cup.phase_qualified') {
    return own(cupStageMessages, context?.cup?.stage) ?? message;
  }
  if (type === 'league.entry_withdrawn' && context?.withdrawal) {
    const { own: isOwn, participant_name: name } = context.withdrawal;

    if (isOwn === true) return ownWithdrawalMessage;
    if (name) return { ...message, body: `${name} se ha retirado de la Liga.` };
  }

  return message;
};

const getDetails = (type, context) => {
  const match = context?.match;
  const names = match ?? context?.registration ?? context?.withdrawal ?? context?.calendar;
  const date = datedTypes.has(type) ? formatCompetitionDateTime(match?.scheduled_date, null) : null;

  return [
    match?.home_name && match?.away_name ? `${match.home_name} contra ${match.away_name}` : null,
    [names?.championship_name, names?.category_name].filter(Boolean).join(' · '),
    date ? `Fecha prevista: ${date}` : null,
  ].filter(Boolean);
};

/** Ruta interna del destino, o `null` si el aviso es solo informativo. */
export const getNotificationPath = (target) => {
  switch (target?.type) {
    case 'match':
      return getMatchDetailPath(target.id);
    case 'category':
      return getCategoryDetailPath(target.id);
    case 'championship_registration':
      return getDashboardPath(dashboardTabIds.registrations, { inscripcion: target.id });
    case 'category_calendar':
      return getDashboardPath(dashboardTabIds.calendar);
    default:
      return null;
  }
};

export const presentNotification = ({ type, context, target }) => {
  const known = own(notificationMessages, type) !== null;

  return {
    ...getMessage(type, context),
    details: known && !context ? [UNAVAILABLE_DETAIL] : getDetails(type, context),
    path: getNotificationPath(target),
  };
};

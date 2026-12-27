import { describe, expect, it } from 'vitest';
import { notificationMessages, presentNotification } from './notificationPresentation';

const names = { category_name: 'Primera', championship_name: 'Liga 2027' };
const match = { ...names, home_name: 'Ada L.', away_name: 'Grace H.', scheduled_date: '2027-07-02T17:00:00+02:00' };
const matchTarget = { type: 'match', id: 12 };

describe('presentNotification', () => {
  it.each([
    ['match.result_recorded', { match }, matchTarget, 'Resultado registrado', /registrado el resultado/, '/matches/12'],
    ['match.result_disputed', { match }, matchTarget, 'Discrepancia en un resultado', /debe revisarla/, '/matches/12'],
    ['match.dispute_resolved', { match, resolution_status: 'validated' }, matchTarget, 'Discrepancia resuelta', /ha validado el resultado/, '/matches/12'],
    ['match.postponed', { match }, matchTarget, 'Partido aplazado', /aplazado/, '/matches/12'],
    ['match.cancelled', { match }, matchTarget, 'Partido cancelado', /cancelado/, '/matches/12'],
    ['registration.approved', { registration: { championship_name: 'Liga 2027' } }, { type: 'championship_registration', id: 5 },
      'Inscripción aceptada', /aceptado/, '/player?tab=inscripciones&inscripcion=5'],
    ['registration.rejected', { registration: { championship_name: 'Liga 2027' } }, { type: 'championship_registration', id: 5 },
      'Inscripción rechazada', /rechazado/, '/player?tab=inscripciones&inscripcion=5'],
    ['league.entry_withdrawn', { withdrawal: { own: false, participant_name: 'Ada L.', ...names } }, { type: 'category', id: 8 },
      'Retirada en la Liga', /^Ada L\. se ha retirado/, '/categories/8'],
    ['league.calendar_available', { calendar: names }, { type: 'category_calendar', id: 8 },
      'Calendario disponible', /tu calendario de Liga/, '/player?tab=calendario'],
    ['cup.phase_qualified', { cup: { stage: 'final' }, match }, matchTarget, 'Final de Copa', /la final de Copa/, '/matches/12'],
  ])('presenta %s con su destino', (type, context, target, title, body, path) => {
    const presented = presentNotification({ type, context, target });

    expect(presented).toMatchObject({ title, path, body: expect.stringMatching(body) });
    expect(presented.details.join(' ')).toContain('Liga 2027');
  });

  it('cubre exactamente los diez tipos publicados', () => {
    expect(Object.keys(notificationMessages)).toHaveLength(10);
  });

  it('solo afirma un resultado validado cuando la resolución lo acredita', () => {
    const bodies = ['submitted', 'scheduled', 'postponed', 'cancelled', 'otro', undefined].map((status) => (
      presentNotification({ type: 'match.dispute_resolved', context: { match, resolution_status: status }, target: null }).body
    ));

    expect(bodies.every((body) => !/ha validado/.test(body))).toBe(true);
    expect(new Set(bodies.slice(0, 4)).size).toBe(4);
    expect(bodies[4]).toBe(bodies[5]);
  });

  it('distingue la retirada propia y no identifica a nadie en categorías no públicas', () => {
    const withdrawal = (own) => presentNotification({
      type: 'league.entry_withdrawn', context: { withdrawal: { own, participant_name: null, ...names } }, target: null,
    });

    expect(withdrawal(true)).toMatchObject({ title: 'Tu retirada de la Liga', path: null });
    expect(withdrawal(false)).toMatchObject({ title: 'Retirada en la Liga', body: expect.stringMatching(/una retirada en una categoría/) });
  });

  it.each([['semifinal', 'Semifinales de Copa'], ['third_place', 'Tercer puesto de Copa'], ['otra', 'Nueva fase de Copa']])(
    'identifica la fase %s', (stage, title) => {
      expect(presentNotification({ type: 'cup.phase_qualified', context: { cup: { stage }, match }, target: matchTarget }).title).toBe(title);
    },
  );

  it('solo muestra la fecha prevista cuando sigue teniendo sentido', () => {
    const details = (type) => presentNotification({ type, context: { match }, target: matchTarget }).details.join(' ');

    expect(details('match.result_recorded')).toContain('Fecha prevista');
    expect(details('match.postponed')).not.toContain('Fecha prevista');
    expect(details('match.cancelled')).not.toContain('Fecha prevista');
  });

  it('ofrece un texto genérico sin contexto, sin destino o con un tipo desconocido', () => {
    Object.keys(notificationMessages).forEach((type) => {
      expect(presentNotification({ type, context: null, target: null })).toMatchObject({
        ...notificationMessages[type], details: ['Los detalles ya no están disponibles.'], path: null,
      });
    });
    ['futuro.tipo', 'constructor', null].forEach((type) => {
      expect(presentNotification({ type, context: null, target: { type: 'otro', id: 1 } }))
        .toEqual({ title: 'Nuevo aviso', body: 'Tienes un aviso de Galotxas.', details: [], path: null });
    });
  });
});

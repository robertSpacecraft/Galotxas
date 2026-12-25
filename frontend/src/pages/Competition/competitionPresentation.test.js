import { describe, expect, it } from 'vitest';
import {
  formatCompetitionNumber,
  getCategoryGenderLabel,
  getCategoryLevelLabel,
  getCategoryStatusLabel,
  getChampionshipStatusLabel,
  getChampionshipTypeLabel,
  getCompetitionDateLabel,
  getCompetitionDateRangeLabel,
  getLeagueWithdrawalLabel,
  getMatchDateLabel,
  getMatchResolutionLabel,
  getMatchStatusLabel,
  getSeasonStatusLabel,
} from './competitionPresentation';

describe('competitionPresentation', () => {
  it('labels every SeasonStatus value without deriving state from dates', () => {
    expect([
      getSeasonStatusLabel('planned'),
      getSeasonStatusLabel('active'),
      getSeasonStatusLabel('finished'),
      getSeasonStatusLabel('cancelled'),
    ]).toEqual(['Planificada', 'Activa', 'Finalizada', 'Cancelada']);
  });

  it('labels every ChampionshipStatus and ChampionshipType value', () => {
    expect([
      getChampionshipStatusLabel('pending'),
      getChampionshipStatusLabel('active'),
      getChampionshipStatusLabel('finished'),
      getChampionshipStatusLabel('cancelled'),
    ]).toEqual(['Pendiente', 'Activo', 'Finalizado', 'Cancelado']);
    expect([
      getChampionshipTypeLabel('singles'),
      getChampionshipTypeLabel('doubles'),
    ]).toEqual(['Individual', 'Dobles']);
  });

  it('omits nullable or invalid dates instead of inventing a value', () => {
    expect(getCompetitionDateLabel(null)).toBeNull();
    expect(getCompetitionDateLabel('invalid-date')).toBeNull();
    expect(getCompetitionDateLabel('2026-07-19')).toBe('19/7/2026');
  });

  it('formats partial date ranges without empty separators or repeated fallbacks', () => {
    expect(getCompetitionDateRangeLabel('2026-07-19', '2026-07-20'))
      .toBe('Del 19/7/2026 al 20/7/2026');
    expect(getCompetitionDateRangeLabel('2026-07-19', null)).toBe('Desde 19/7/2026');
    expect(getCompetitionDateRangeLabel(null, '2026-07-20')).toBe('Hasta 20/7/2026');
    expect(getCompetitionDateRangeLabel(null, null)).toBeNull();
  });

  it('uses neutral labels for category, match and unknown enum values', () => {
    expect(getCategoryStatusLabel('active')).toBe('Activa');
    expect(getCategoryGenderLabel('mixed')).toBe('Mixta');
    expect(getCategoryLevelLabel(5)).toBe('Nivel 5');
    expect(getMatchStatusLabel('under_review')).toBe('En revisión');
    expect(getChampionshipStatusLabel('future-value')).toBe('Estado no reconocido');
    expect(getChampionshipTypeLabel('future-value')).toBe('Modalidad no disponible');
  });

  it('formats numeric API values without exposing NaN', () => {
    expect(formatCompetitionNumber('12.5')).toBe('12,50');
    expect(formatCompetitionNumber(undefined)).toBe('—');
  });


  it('words the backend League withdrawal state without deriving it from status', () => {
    const entries = {
      home_entry: { public_display_name: 'Pareja Blava', withdrawn: true },
      away_entry: { public_display_name: 'Pareja Roja' },
    };

    expect(getLeagueWithdrawalLabel({ ...entries, league_withdrawal: { outcome: 'not_played', withdrawn_side: 'home', upcoming: true } }))
      .toBe('No se disputará · Retirada de Pareja Blava');
    expect(getLeagueWithdrawalLabel({ league_withdrawal: { outcome: 'not_played', withdrawn_side: null, upcoming: true } }))
      .toBe('No se disputará · Retirada');
    expect(getLeagueWithdrawalLabel({ ...entries, league_withdrawal: { outcome: 'not_played', withdrawn_side: 'home', upcoming: false } }))
      .toBe('No disputado por retirada');
    expect(getLeagueWithdrawalLabel({ league_withdrawal: { outcome: 'legacy_annulled', upcoming: false } }))
      .toBe('Resultado anulado por retirada');
    expect(getLeagueWithdrawalLabel({ ...entries, status: 'cancelled' })).toBeNull();
    expect(getMatchResolutionLabel({ cup_sporting_state: { outcome: 'walkover' } }))
      .toBe('Resuelto por retirada · No disputado');
  });

  it('keeps a reserved date only for Cup resolutions and words a released League date as planned', () => {
    const date = '2027-05-15T10:00:00+02:00';

    expect(getMatchDateLabel({ scheduled_date: date, cup_sporting_state: { outcome: 'walkover', venue_reserved: true } }))
      .toBe('Fecha reservada');
    expect(getMatchDateLabel({ scheduled_date: date, league_withdrawal: { outcome: 'not_played', upcoming: true } }))
      .toBe('Fecha prevista');
    expect(getMatchDateLabel({ scheduled_date: date, league_withdrawal: { outcome: 'legacy_annulled', upcoming: false } }))
      .toBe('Fecha prevista');
    expect(getMatchDateLabel({ scheduled_date: date, status: 'cancelled' })).toBe('Fecha');
    expect(getMatchDateLabel({ scheduled_date: null, league_withdrawal: { outcome: 'not_played', upcoming: false } }))
      .toBe('Fecha');
  });

  // G0.5b-FIX2: the reservation is accredited by the backend, never inferred
  // from a kept date. G0.5b-R observed «Fecha reservada» on all three.
  it.each([
    ['scheduled', true, 'Fecha reservada'],
    ['postponed', false, 'Fecha'],
    ['cancelled', false, 'Fecha'],
  ])('labels a resolved %s Cup fixture from the accredited reservation', (status, reserved, label) => {
    const date = '2027-01-01T10:00:00+01:00';
    for (const outcome of ['walkover', 'double_withdrawal']) {
      expect(getMatchDateLabel({
        status,
        scheduled_date: date,
        cup_sporting_state: { outcome, playable: false, winning_side: null, venue_reserved: reserved },
      })).toBe(label);
    }
  });

  it('stays neutral when the reservation is not accredited', () => {
    const date = '2027-01-01T10:00:00+01:00';

    expect(getMatchDateLabel({ status: 'scheduled', scheduled_date: date, cup_sporting_state: { outcome: 'walkover' } }))
      .toBe('Fecha');
    expect(getMatchDateLabel({
      status: 'scheduled', scheduled_date: date, cup_sporting_state: { outcome: 'walkover', venue_reserved: 'true' },
    })).toBe('Fecha');
    expect(getMatchDateLabel({
      status: 'scheduled', scheduled_date: date, cup_sporting_state: { outcome: 'pending', venue_reserved: true },
    })).toBe('Fecha');
  });
});

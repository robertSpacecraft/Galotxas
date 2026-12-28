export const ACCOUNT_PATH = '/player';
export const NOTIFICATIONS_PATH = '/player/notificaciones';

export const dashboardTabIds = Object.freeze({
  summary: 'resumen',
  registrations: 'inscripciones',
  matches: 'partidos',
  calendar: 'calendario',
  rankings: 'rankings',
});

const allowedTabs = new Set(Object.values(dashboardTabIds));

/** Pestaña pedida en la URL. Un valor desconocido abre el resumen. */
export const resolveDashboardTab = (value) => (
  allowedTabs.has(value) ? value : dashboardTabIds.summary
);

export const getDashboardPath = (tab, params = {}) => (
  `${ACCOUNT_PATH}?${new URLSearchParams({ tab: resolveDashboardTab(tab), ...params })}`
);

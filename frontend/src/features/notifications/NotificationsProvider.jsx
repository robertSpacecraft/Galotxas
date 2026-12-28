import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { useAuth } from '../../hooks/useAuth';
import { clubUpdatesService } from './clubUpdatesService';
import { NotificationsContext } from './notificationsContext';
import { notificationsService } from './notificationsService';

export const PASSIVE_REFRESH_INTERVAL_MS = 60_000;

// Cada sesión estrena objeto: una respuesta tardía de otra nunca coincide con él.
const createSession = (userId) => ({
  token: Symbol('notifications-session'),
  userId,
  unreadCount: null,
  hasNewClubUpdates: false,
  readAt: {},
  readUntil: null,
});

// Estado operativo de una sesión. `issued` ordena las lecturas de los indicadores. Cada uno
// tiene su `applied`: ignora las respuestas anteriores a la última que le vale, y una
// escritura en uno no descarta las lecturas del otro.
const createOperations = (token) => ({
  token,
  issued: 0,
  applied: { personal: 0, club: 0 },
  // Lecturas y confirmaciones iniciadas: cualquiera puede conocer una novedad más reciente.
  clubRequests: 0,
  refreshedAt: null,
  writing: new Set(),
});

// Tras una escritura, las lecturas de su indicador pedidas antes ya no son fiables.
const discardEarlierReads = (operations, indicator) => {
  operations.issued += 1;
  operations.applied[indicator] = operations.issued;
};

/**
 * Única fuente de los indicadores y de las lecturas hechas en esta sesión. Los listados
 * viven en cada vista. Solo memoria: nada se guarda en el navegador.
 */
export const NotificationsProvider = ({ children }) => {
  const { user, authStatus } = useAuth();
  const { pathname } = useLocation();
  const userId = authStatus === 'authenticated' ? user?.id ?? null : null;
  const [session, setSession] = useState(() => createSession(userId));
  const currentOperations = useRef(null);

  if (session.userId !== userId) {
    setSession(createSession(userId));
  }

  const { token } = session;

  // Antes que los efectos de las vistas, que ya piden datos de la sesión nueva.
  useLayoutEffect(() => {
    currentOperations.current = createOperations(token);
  }, [token]);

  // Nada para una función que conserva una sesión anterior: no puede originar peticiones.
  const getOperations = useCallback(() => (
    userId !== null && currentOperations.current?.token === token ? currentOperations.current : null
  ), [token, userId]);

  const updateSession = useCallback((change) => {
    setSession((current) => (current.token === token ? { ...current, ...change(current) } : current));
  }, [token]);

  const refreshIndicators = useCallback(async () => {
    const operations = getOperations();

    if (!operations) return;

    operations.issued += 1;
    operations.clubRequests += 1;
    operations.refreshedAt = performance.now();
    const request = operations.issued;

    try {
      const { unreadCount, hasNewClubUpdates } = await notificationsService.getIndicators();
      const change = {};

      if (request > operations.applied.personal) {
        operations.applied.personal = request;
        change.unreadCount = unreadCount;
      }
      if (request > operations.applied.club) {
        operations.applied.club = request;
        change.hasNewClubUpdates = hasNewClubUpdates;
      }
      updateSession(() => change);
    } catch {
      // Dato auxiliar: se conserva el último valor. El cliente API trata la sesión caducada.
    }
  }, [getOperations, updateSession]);

  const refreshPassively = useCallback(() => {
    const operations = getOperations();

    if (!operations) return;

    const { refreshedAt } = operations;

    if (refreshedAt === null || performance.now() - refreshedAt >= PASSIVE_REFRESH_INTERVAL_MS) {
      void refreshIndicators();
    }
  }, [getOperations, refreshIndicators]);

  useEffect(() => {
    void refreshIndicators();
  }, [refreshIndicators]);

  useEffect(() => {
    refreshPassively();
  }, [pathname, refreshPassively]);

  useEffect(() => {
    if (userId === null) return undefined;

    const handleVisible = () => {
      if (document.visibilityState === 'visible') refreshPassively();
    };

    window.addEventListener('focus', handleVisible);
    document.addEventListener('visibilitychange', handleVisible);

    return () => {
      window.removeEventListener('focus', handleVisible);
      document.removeEventListener('visibilitychange', handleVisible);
    };
  }, [refreshPassively, userId]);

  // Una sola escritura por aviso, o por límite, a la vez.
  const write = useCallback(async (key, request, apply) => {
    const operations = getOperations();

    if (!operations || operations.writing.has(key)) return false;

    operations.writing.add(key);

    try {
      const response = await request();
      discardEarlierReads(operations, 'personal');
      updateSession((current) => apply(current, response));

      return true;
    } catch {
      return false;
    } finally {
      operations.writing.delete(key);
    }
  }, [getOperations, updateSession]);

  const markAsRead = useCallback(async ({ id }) => {
    const marked = await write(
      id,
      () => notificationsService.markAsRead(id),
      (current, updated) => ({ readAt: { ...current.readAt, [id]: updated.read_at } }),
    );

    if (marked) void refreshIndicators();

    return marked;
  }, [refreshIndicators, write]);

  const markAllAsRead = useCallback((until) => write(
    'all',
    () => notificationsService.markAllAsRead(until),
    (current, unreadCount) => ({
      unreadCount,
      readUntil: current.readUntil > until ? current.readUntil : until,
    }),
  ), [write]);

  // El punto solo se apaga con la respuesta del servidor. Si falla, sigue encendido y la
  // siguiente apertura de la sección vuelve a confirmar. Si mientras tanto se ha iniciado
  // otra petición, no se sabe cuál es más reciente: no se aplica y se vuelve a preguntar.
  const confirmClubUpdates = useCallback(async (until) => {
    const operations = getOperations();

    if (!operations) return;

    operations.clubRequests += 1;
    const request = operations.clubRequests;

    try {
      const hasNewClubUpdates = await clubUpdatesService.confirmSeen(until);
      discardEarlierReads(operations, 'club');

      if (operations.clubRequests === request) {
        updateSession(() => ({ hasNewClubUpdates }));
      } else {
        void refreshIndicators();
      }
    } catch {
      // Dato auxiliar: no interrumpe la consulta de las novedades.
    }
  }, [getOperations, refreshIndicators, updateSession]);

  const value = useMemo(() => ({
    unreadCount: session.unreadCount,
    hasNewClubUpdates: session.hasNewClubUpdates,
    // `created_at` tiene siempre el mismo formato UTC con seis decimales: se compara como texto.
    isRead: ({ id, read_at: readAt, created_at: createdAt }) => Boolean(
      readAt || session.readAt[id] || (session.readUntil && createdAt <= session.readUntil),
    ),
    refreshIndicators,
    markAsRead,
    markAllAsRead,
    confirmClubUpdates,
  }), [confirmClubUpdates, markAllAsRead, markAsRead, refreshIndicators, session]);

  return (
    <NotificationsContext.Provider value={value}>
      {children}
    </NotificationsContext.Provider>
  );
};

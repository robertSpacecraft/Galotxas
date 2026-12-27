import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { useAuth } from '../../hooks/useAuth';
import { NotificationsContext } from './notificationsContext';
import { notificationsService } from './notificationsService';

export const PASSIVE_REFRESH_INTERVAL_MS = 60_000;

// Cada sesión estrena objeto: una respuesta tardía de otra nunca coincide con él.
const createSession = (userId) => ({
  token: Symbol('notifications-session'),
  userId,
  unreadCount: null,
  readAt: {},
  readUntil: null,
});

// Estado operativo de una sesión. `issued` y `applied` ordenan las lecturas del contador:
// una respuesta anterior a la última aplicada se ignora.
const createOperations = (token) => ({
  token,
  issued: 0,
  applied: 0,
  refreshedAt: null,
  writing: new Set(),
});

// Las lecturas del contador pedidas antes de una escritura ya no son fiables.
const discardEarlierCounts = (operations) => {
  operations.issued += 1;
  operations.applied = operations.issued;
};

/**
 * Única fuente del contador y de las lecturas hechas en esta sesión. Los listados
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

  const refreshUnreadCount = useCallback(async () => {
    const operations = getOperations();

    if (!operations) return;

    operations.issued += 1;
    operations.refreshedAt = performance.now();
    const request = operations.issued;

    try {
      const unreadCount = await notificationsService.getUnreadCount();

      if (request > operations.applied) {
        operations.applied = request;
        updateSession(() => ({ unreadCount }));
      }
    } catch {
      // Dato auxiliar: se conserva el último valor. El cliente API trata la sesión caducada.
    }
  }, [getOperations, updateSession]);

  const refreshPassively = useCallback(() => {
    const operations = getOperations();

    if (!operations) return;

    const { refreshedAt } = operations;

    if (refreshedAt === null || performance.now() - refreshedAt >= PASSIVE_REFRESH_INTERVAL_MS) {
      void refreshUnreadCount();
    }
  }, [getOperations, refreshUnreadCount]);

  useEffect(() => {
    void refreshUnreadCount();
  }, [refreshUnreadCount]);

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
      discardEarlierCounts(operations);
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

    if (marked) void refreshUnreadCount();

    return marked;
  }, [refreshUnreadCount, write]);

  const markAllAsRead = useCallback((until) => write(
    'all',
    () => notificationsService.markAllAsRead(until),
    (current, unreadCount) => ({
      unreadCount,
      readUntil: current.readUntil > until ? current.readUntil : until,
    }),
  ), [write]);

  const value = useMemo(() => ({
    unreadCount: session.unreadCount,
    // `created_at` tiene siempre el mismo formato UTC con seis decimales: se compara como texto.
    isRead: ({ id, read_at: readAt, created_at: createdAt }) => Boolean(
      readAt || session.readAt[id] || (session.readUntil && createdAt <= session.readUntil),
    ),
    refreshUnreadCount,
    markAsRead,
    markAllAsRead,
  }), [markAllAsRead, markAsRead, refreshUnreadCount, session]);

  return (
    <NotificationsContext.Provider value={value}>
      {children}
    </NotificationsContext.Provider>
  );
};

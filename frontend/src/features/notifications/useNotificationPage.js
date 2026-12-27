import { useCallback, useEffect, useState } from 'react';
import { notificationsService } from './notificationsService';
import { useNotifications } from './useNotifications';

/** Página de avisos de la API. Cada carga actualiza también el contador compartido. */
export const useNotificationPage = (page) => {
  const { refreshUnreadCount } = useNotifications();
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState(null);
  const requestKey = `${page}:${attempt}`;

  useEffect(() => {
    const controller = new AbortController();
    const complete = (outcome) => {
      if (!controller.signal.aborted) setResult({ requestKey, ...outcome });
    };

    void refreshUnreadCount();
    notificationsService.getPage(page, { signal: controller.signal }).then(
      ({ items, meta }) => complete({ status: items.length > 0 ? 'content' : 'empty', items, meta }),
      () => complete({ status: 'error', items: [], meta: null }),
    );

    return () => controller.abort();
  }, [page, refreshUnreadCount, requestKey]);

  const reload = useCallback(() => setAttempt((current) => current + 1), []);
  const { status, items, meta } = result?.requestKey === requestKey
    ? result
    : { status: 'loading', items: [], meta: null };

  return { status, items, meta, reload };
};

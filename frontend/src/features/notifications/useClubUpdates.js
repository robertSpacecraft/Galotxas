import { useCallback, useEffect, useState } from 'react';
import { clubUpdatesService } from './clubUpdatesService';

/**
 * Novedades generales vigentes. Vive lo que dure abierta su sección: cada apertura
 * vuelve a consultar y no comparte estado con las notificaciones personales.
 */
export const useClubUpdates = () => {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState(null);

  useEffect(() => {
    const controller = new AbortController();
    const complete = (outcome) => {
      if (!controller.signal.aborted) setResult({ attempt, ...outcome });
    };

    clubUpdatesService.getLatest({ signal: controller.signal }).then(
      (items) => complete({ status: items.length > 0 ? 'content' : 'empty', items }),
    ).catch(() => complete({ status: 'error', items: [] }));

    return () => controller.abort();
  }, [attempt]);

  const reload = useCallback(() => setAttempt((current) => current + 1), []);
  const { status, items } = result?.attempt === attempt ? result : { status: 'loading', items: [] };

  return { status, items, reload };
};

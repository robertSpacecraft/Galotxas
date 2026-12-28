import { useEffect } from 'react';
import { ClubUpdateItem } from './ClubUpdateItem';
import { useClubUpdates } from './useClubUpdates';
import { useNotifications } from './useNotifications';
import styles from './NotificationPanel.module.css';

export const ClubUpdatesSection = ({ onNavigate }) => {
  const { status, items, reload } = useClubUpdates();
  const { confirmClubUpdates, refreshIndicators } = useNotifications();

  // La referencia es la novedad más reciente mostrada: lo publicado después sigue pendiente.
  useEffect(() => {
    if (status === 'content') void confirmClubUpdates(items[0]?.occurred_at);
    // Nada que confirmar: lo que encendió el punto ya no está disponible.
    if (status === 'empty') void refreshIndicators();
  }, [confirmClubUpdates, items, refreshIndicators, status]);

  return (
    <div className={styles.content}>
      {status === 'loading' ? <p role="status" className={styles.state}>Cargando novedades...</p> : null}
      {status === 'error' ? (
        <div role="alert" className={styles.state}>
          <p>No se han podido cargar las novedades del club.</p>
          <button type="button" className={styles.retry} onClick={reload}>Reintentar</button>
        </div>
      ) : null}
      {status === 'empty' ? <p className={styles.state}>No hay novedades del club.</p> : null}
      {status === 'content' ? (
        <ul className={styles.list}>
          {/* Sin identificador propio: la lista se sustituye entera en cada consulta. */}
          {items.map((update, index) => <ClubUpdateItem key={index} update={update} onNavigate={onNavigate} />)}
        </ul>
      ) : null}
    </div>
  );
};

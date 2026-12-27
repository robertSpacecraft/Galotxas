import { ClubUpdateItem } from './ClubUpdateItem';
import { useClubUpdates } from './useClubUpdates';
import styles from './NotificationPanel.module.css';

export const ClubUpdatesSection = ({ onNavigate }) => {
  const { status, items, reload } = useClubUpdates();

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

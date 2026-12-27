import { useRef } from 'react';
import { Link } from 'react-router-dom';
import { NOTIFICATIONS_PATH } from '../../navigation/accountRoutes';
import { MarkAllButton } from './MarkAllButton';
import { NotificationItem } from './NotificationItem';
import { useNotificationPage } from './useNotificationPage';
import styles from './NotificationPanel.module.css';

const RECENT_LIMIT = 6;

export const NotificationPanel = ({ titleId, onNavigate }) => {
  const { status, items, reload } = useNotificationPage(1);
  const titleRef = useRef(null);
  const recent = items.slice(0, RECENT_LIMIT);

  return (
    <>
      <div className={styles.header}>
        <h2 id={titleId} ref={titleRef} tabIndex={-1} className={styles.title}>Notificaciones</h2>
        <MarkAllButton until={recent[0]?.created_at} items={recent} focusRef={titleRef} />
      </div>
      <div className={styles.content}>
        {status === 'loading' ? <p role="status" className={styles.state}>Cargando notificaciones...</p> : null}
        {status === 'error' ? (
          <div role="alert" className={styles.state}>
            <p>No se han podido cargar tus notificaciones.</p>
            <button type="button" className={styles.retry} onClick={reload}>Reintentar</button>
          </div>
        ) : null}
        {status === 'empty' ? <p className={styles.state}>No tienes notificaciones.</p> : null}
        {status === 'content' ? (
          <ul className={styles.list}>
            {recent.map((notification) => (
              <NotificationItem key={notification.id} notification={notification} onNavigate={onNavigate} />
            ))}
          </ul>
        ) : null}
      </div>
      <Link to={NOTIFICATIONS_PATH} className={styles.historyLink} onClick={() => onNavigate(NOTIFICATIONS_PATH)}>
        Ver todas las notificaciones
      </Link>
    </>
  );
};

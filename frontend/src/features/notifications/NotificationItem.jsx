import { useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { formatCompetitionDateTime } from '../../utils/competitionDate';
import { presentNotification } from './notificationPresentation';
import { restoreFocus } from './restoreFocus';
import { useNotifications } from './useNotifications';
import styles from './NotificationItem.module.css';

export const NotificationItem = ({ notification, headingLevel = 'h3', onNavigate }) => {
  const { isRead, markAsRead } = useNotifications();
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const itemRef = useRef(null);
  const Heading = headingLevel;
  const read = isRead(notification);
  const { title, body, details, path } = presentNotification(notification);

  const handleMark = async (event) => {
    const button = event.currentTarget;

    setBusy(true);
    setFailed(false);
    const marked = await markAsRead(notification);
    setBusy(false);
    setFailed(!marked);
    if (marked) restoreFocus(button, itemRef.current);
  };

  // Abrir el destino no espera a la lectura ni depende de ella.
  const handleOpen = () => {
    if (!read) void markAsRead(notification);
    onNavigate?.(path);
  };

  return (
    <li ref={itemRef} tabIndex={-1} className={`${styles.item} ${read ? '' : styles.unread}`}>
      <div className={styles.heading}>
        <Heading className={styles.title}>
          {path ? (
            <Link
              to={path}
              state={{ fromNotification: true }}
              className={styles.link}
              onClick={handleOpen}
            >
              {title}
            </Link>
          ) : title}
        </Heading>
        {read ? null : <span className={styles.badge}>Sin leer</span>}
      </div>
      <p className={styles.body}>{body}</p>
      {details.map((detail) => <p key={detail} className={styles.detail}>{detail}</p>)}
      <div className={styles.footer}>
        <p className={styles.time}>
          Recibida: <time dateTime={notification.created_at}>{formatCompetitionDateTime(notification.created_at, '')}</time>
        </p>
        {read ? null : (
          <button
            type="button"
            className={styles.markButton}
            aria-label={`Marcar como leída: ${title}`}
            disabled={busy}
            onClick={handleMark}
          >
            Marcar como leída
          </button>
        )}
      </div>
      {failed && !read ? (
        <p role="alert" className={styles.error}>No se ha podido marcar como leída. Inténtalo de nuevo.</p>
      ) : null}
    </li>
  );
};

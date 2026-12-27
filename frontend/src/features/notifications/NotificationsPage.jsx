import { useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useAuth } from '../../hooks/useAuth';
import { ACCOUNT_PATH } from '../../navigation/accountRoutes';
import { MarkAllButton } from './MarkAllButton';
import { NotificationItem } from './NotificationItem';
import { useNotificationPage } from './useNotificationPage';
import { useNotifications } from './useNotifications';
import styles from './NotificationsPage.module.css';

const parsePage = (value) => (/^[1-9]\d{0,5}$/.test(value ?? '') ? Number(value) : 1);

const getUnreadLabel = (count) => {
  if (count === null) return '';
  if (count === 0) return 'No tienes notificaciones sin leer.';

  return count === 1 ? 'Tienes 1 notificación sin leer.' : `Tienes ${count} notificaciones sin leer.`;
};

const NotificationHistory = () => {
  const [searchParams] = useSearchParams();
  const page = parsePage(searchParams.get('page'));
  const { unreadCount } = useNotifications();
  const { status, items, meta, reload } = useNotificationPage(page);
  const headingRef = useRef(null);
  // Al pasar de página sigue contando el aviso más reciente ya mostrado.
  const [newestShown, setNewestShown] = useState(null);
  const newestHere = items[0]?.created_at ?? null;

  if (newestHere !== null && (newestShown === null || newestHere > newestShown)) {
    setNewestShown(newestHere);
  }

  const focusHeading = () => headingRef.current?.focus();
  const lastPage = meta?.last_page ?? 1;
  const isBeyondLastPage = status === 'empty' && page > 1;

  return (
    <div className={`page-container ${styles.page}`}>
      <Link to={ACCOUNT_PATH} className={styles.backLink}>← Volver a Mi Panel</Link>
      <h1 ref={headingRef} tabIndex={-1} className={styles.title}>Notificaciones</h1>
      <div className={styles.toolbar}>
        <p role="status" className={styles.summary}>{getUnreadLabel(unreadCount)}</p>
        <MarkAllButton until={newestShown} items={items} focusRef={headingRef} />
      </div>

      {status === 'loading' ? <p role="status" className={styles.state}>Cargando notificaciones...</p> : null}
      {status === 'error' ? (
        <div role="alert" className={styles.state}>
          <p>No se han podido cargar tus notificaciones.</p>
          <button type="button" className={styles.retry} onClick={reload}>Reintentar</button>
        </div>
      ) : null}
      {status === 'empty' ? (
        <div className={styles.state}>
          <p>{isBeyondLastPage ? 'Esta página no tiene notificaciones.' : 'No tienes notificaciones.'}</p>
          {isBeyondLastPage ? <Link to="?" className={styles.pageLink}>Ver las más recientes</Link> : null}
        </div>
      ) : null}
      {status === 'content' ? (
        <>
          <ul className={styles.list}>
            {items.map((notification) => (
              <NotificationItem key={notification.id} notification={notification} headingLevel="h2" />
            ))}
          </ul>
          {lastPage > 1 ? (
            <nav aria-label="Páginas de notificaciones" className={styles.pagination}>
              {page > 1 ? (
                <Link to={`?page=${page - 1}`} className={styles.pageLink} onClick={focusHeading}>Más recientes</Link>
              ) : null}
              <span>Página {page} de {lastPage}</span>
              {page < lastPage ? (
                <Link to={`?page=${page + 1}`} className={styles.pageLink} onClick={focusHeading}>Más antiguas</Link>
              ) : null}
            </nav>
          ) : null}
        </>
      ) : null}
    </div>
  );
};

export default function NotificationsPage() {
  const { user } = useAuth();

  // Otra cuenta en otra pestaña cambia el usuario sin desmontar la ruta.
  return <NotificationHistory key={user?.id} />;
}

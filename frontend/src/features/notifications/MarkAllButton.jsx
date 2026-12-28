import { useState } from 'react';
import { restoreFocus } from './restoreFocus';
import { useNotifications } from './useNotifications';
import styles from './MarkAllButton.module.css';

/** `until`: `created_at` original del aviso más reciente que ha visto el usuario. */
export const MarkAllButton = ({ until, items, focusRef }) => {
  const { unreadCount, isRead, markAllAsRead } = useNotifications();
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);

  if (!until || (!unreadCount && items.every(isRead))) return null;

  const handleClick = async (event) => {
    const button = event.currentTarget;

    setBusy(true);
    setFailed(false);
    const marked = await markAllAsRead(until);
    setBusy(false);
    setFailed(!marked);
    if (marked) restoreFocus(button, focusRef.current);
  };

  return (
    <div className={styles.container}>
      <button type="button" className={styles.button} disabled={busy} onClick={handleClick}>
        Marcar todas como leídas
      </button>
      {failed ? (
        <p role="alert" className={styles.error}>No se han podido marcar como leídas. Inténtalo de nuevo.</p>
      ) : null}
    </div>
  );
};

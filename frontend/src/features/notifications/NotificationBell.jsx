import { useLocation } from 'react-router-dom';
import { NotificationPanel } from './NotificationPanel';
import { useNotifications } from './useNotifications';
import styles from './NotificationBell.module.css';

const PANEL_ID = 'notifications-panel';
const TITLE_ID = 'notifications-panel-title';

const getLabel = (unreadCount, hasNewClubUpdates) => [
  'Notificaciones',
  unreadCount > 0 ? `${unreadCount} sin leer` : null,
  hasNewClubUpdates ? 'hay novedades del club' : null,
].filter(Boolean).join(', ');

/** La apertura la gobierna `Navbar`, como en el resto de sus desplegables. */
export const NotificationBell = ({ containerRef, triggerRef, isOpen, onToggle, onClose }) => {
  const { unreadCount, hasNewClubUpdates } = useNotifications();
  const { pathname } = useLocation();

  const handleNavigate = (path) => {
    onClose();
    // Un cambio solo de parámetros no pasa por RouteAccessibility.
    if (path.split('?')[0] === pathname) {
      document.getElementById('main-content')?.focus({ preventScroll: true });
    }
  };

  return (
    <div ref={containerRef} className={styles.container}>
      <button
        type="button"
        ref={triggerRef}
        className={styles.trigger}
        aria-label={getLabel(unreadCount, hasNewClubUpdates)}
        aria-expanded={isOpen}
        aria-controls={PANEL_ID}
        onClick={onToggle}
      >
        <svg className={styles.icon} viewBox="0 0 24 24" aria-hidden="true" focusable="false">
          <path d="M6 9a6 6 0 0 1 12 0c0 6 2.5 7.5 2.5 7.5h-17S6 15 6 9" />
          <path d="M10 20a2.2 2.2 0 0 0 4 0" />
        </svg>
        {unreadCount > 0 ? (
          <span className={styles.count} aria-hidden="true">{unreadCount > 99 ? '99+' : unreadCount}</span>
        ) : null}
        {hasNewClubUpdates ? <span className={styles.dot} aria-hidden="true" /> : null}
      </button>
      <section id={PANEL_ID} aria-labelledby={TITLE_ID} className={styles.panel} hidden={!isOpen}>
        {isOpen ? <NotificationPanel titleId={TITLE_ID} onNavigate={handleNavigate} /> : null}
      </section>
    </div>
  );
};

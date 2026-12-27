import { useEffect, useRef, useState } from 'react';
import { useAuth } from '../../hooks/useAuth';
import { ClubUpdatesSection } from './ClubUpdatesSection';
import { PersonalNotificationsSection } from './PersonalNotificationsSection';
import { useNotifications } from './useNotifications';
import styles from './NotificationPanel.module.css';

const PERSONAL = 'personal';
const CLUB = 'club';
const PANEL_ID = 'notifications-section';

const sections = Object.freeze([
  { id: PERSONAL, label: 'Personales' },
  { id: CLUB, label: 'Novedades del club' },
]);

const getTabId = (section) => `notifications-tab-${section}`;

/** Se monta al abrir la campana. Solo la sección visible está montada y consulta datos. */
export const NotificationPanel = ({ titleId, onNavigate }) => {
  const { user } = useAuth();
  const { unreadCount, refreshUnreadCount } = useNotifications();
  // Se decide al abrir: un contador que llega después no mueve a quien ya está leyendo.
  const [initialSection] = useState(() => (unreadCount > 0 || user?.player ? PERSONAL : CLUB));
  const [active, setActive] = useState(initialSection);
  const titleRef = useRef(null);
  const tabRefs = useRef({});

  // Abrir la campana actualiza el contador. La sección personal ya lo hace al cargar.
  useEffect(() => {
    if (initialSection === CLUB) void refreshUnreadCount();
  }, [initialSection, refreshUnreadCount]);

  const handleKeyDown = (event) => {
    const next = {
      ArrowLeft: active === PERSONAL ? CLUB : PERSONAL,
      ArrowRight: active === PERSONAL ? CLUB : PERSONAL,
      Home: PERSONAL,
      End: CLUB,
    }[event.key];

    if (!next) return;

    event.preventDefault();
    setActive(next);
    tabRefs.current[next]?.focus();
  };

  return (
    <>
      <div className={styles.header}>
        <h2 id={titleId} ref={titleRef} tabIndex={-1} className={styles.title}>Notificaciones</h2>
        <div role="tablist" aria-labelledby={titleId} className={styles.tabs}>
          {sections.map(({ id, label }) => (
            <button
              key={id}
              ref={(element) => { tabRefs.current[id] = element; }}
              type="button"
              id={getTabId(id)}
              role="tab"
              aria-selected={active === id}
              aria-controls={active === id ? PANEL_ID : undefined}
              tabIndex={active === id ? 0 : -1}
              className={`${styles.tab} ${active === id ? styles.activeTab : ''}`}
              onClick={() => setActive(id)}
              onKeyDown={handleKeyDown}
            >
              {label}
            </button>
          ))}
        </div>
      </div>
      <div
        key={active}
        id={PANEL_ID}
        role="tabpanel"
        aria-labelledby={getTabId(active)}
        tabIndex={0}
        className={styles.section}
      >
        {active === PERSONAL
          ? <PersonalNotificationsSection focusRef={titleRef} onNavigate={onNavigate} />
          : <ClubUpdatesSection onNavigate={onNavigate} />}
      </div>
    </>
  );
};

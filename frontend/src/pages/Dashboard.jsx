import { formatCompetitionDate } from '../utils/competitionDate';
import { useState, useEffect, useRef } from 'react';
import { useLocation, useNavigate, useSearchParams, Link } from 'react-router-dom';
import { useAuth } from '../hooks/useAuth';
import { captureSession } from '../api/authSession';
import { meService } from '../api/me';
import { matchesService } from '../api/matches';
import MatchCard from '../components/MatchCard';
import { PendingMatchActions } from '../components/PendingMatchActions/PendingMatchActions';
import { ProfilePhotoCard } from '../features/profilePhoto/ProfilePhotoCard';
import { PlayerProfileEditor } from '../features/playerProfile/PlayerProfileEditor';
import { accountProfileNotice } from '../features/legal/formNoticeRepository';
import { dashboardTabIds, resolveDashboardTab } from '../navigation/accountRoutes';
import { getMatchStatusLabel } from './Competition/competitionPresentation';
import styles from './Dashboard.module.css';

const registrationStatusLabels = {
    pending: 'Pendiente',
    approved: 'Aprobada',
    rejected: 'Rechazada'
};

const paymentStatusLabels = {
    pending: 'Pendiente',
    paid: 'Pagado',
    refunded: 'Reembolsado',
    cancelled: 'Cancelado'
};

const registrationStatusClasses = {
    pending: styles.statusPending,
    approved: styles.statusApproved,
    rejected: styles.statusRejected
};

const dashboardTabs = Object.freeze([
    { id: dashboardTabIds.summary, label: 'Resumen' },
    { id: dashboardTabIds.registrations, label: 'Mis Inscripciones' },
    { id: dashboardTabIds.matches, label: 'Mis Partidos' },
    { id: dashboardTabIds.calendar, label: 'Calendario' },
    { id: dashboardTabIds.rankings, label: 'Rankings' }
]);

const getDashboardTabId = (tabId) => `dashboard-tab-${tabId}`;
const getDashboardPanelId = (tabId) => `dashboard-panel-${tabId}`;

const getRegistrationStatusLabel = (status) => registrationStatusLabels[status] || status || 'Desconocido';

const getPaymentStatusLabel = (status) => paymentStatusLabels[status] || status || 'No indicado';

const getDisplayName = (value, fallback = '-') => {
    if (value === null || value === undefined || value === '') {
        return fallback;
    }

    if (typeof value === 'string' || typeof value === 'number') {
        return value;
    }

    return value.name || value.title || fallback;
};

const formatCalendarDate = (date) => formatCompetitionDate(date, {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
}, date || 'Por programar');

const normalizeCalendarDays = (calendarItems) => {
    if (!Array.isArray(calendarItems)) {
        return [];
    }

    const isGroupedByDay = calendarItems.every(item => item && Array.isArray(item.matches));

    if (isGroupedByDay) {
        return calendarItems.map(day => ({
            date: day.date,
            matches: day.matches || []
        }));
    }

    return Object.entries(calendarItems.reduce((acc, match) => {
        const dateKey = match.scheduled_date ? match.scheduled_date.slice(0, 10) : 'Por programar';
        acc[dateKey] = [...(acc[dateKey] || []), match];
        return acc;
    }, {})).map(([date, matches]) => ({ date, matches }));
};

export default function Dashboard() {
    const { user, createPlayerProfile, updatePlayerProfile, refreshUser, updateProfilePhoto } = useAuth();
    const location = useLocation();
    const navigate = useNavigate();
    
    // Auto-open registration if context came from tournament detail
    const [isRegistering, setIsRegistering] = useState(location.state?.action === 'createProfile');
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [generalDeclarationAccepted, setGeneralDeclarationAccepted] = useState(false);
    const [birthDateConfirmed, setBirthDateConfirmed] = useState(false);

    const [registrations, setRegistrations] = useState([]);
    const [regsLoading, setRegsLoading] = useState(false);
    const [regsError, setRegsError] = useState(null);

    // New States
    const [searchParams, setSearchParams] = useSearchParams();
    const activeTab = resolveDashboardTab(searchParams.get('tab'));
    const highlightedRegistration = searchParams.get('inscripcion');
    // El foco itinerante vuelve a la pestaña activa cuando esta cambia.
    const [tabFocus, setTabFocus] = useState({ activeTab, id: activeTab });
    const focusedTab = tabFocus.activeTab === activeTab ? tabFocus.id : activeTab;
    const setFocusedTab = (id) => setTabFocus({ activeTab, id });
    const tabRefs = useRef({});
    // Un aviso habla de algo que ha cambiado: su enlace no puede mostrar datos ya cargados.
    const refreshedVisit = useRef(null);
    
    // Matches
    const [matches, setMatches] = useState([]);
    const [matchesLoading, setMatchesLoading] = useState(false);
    const [matchesError, setMatchesError] = useState(null);

    // Calendar
    const [calendar, setCalendar] = useState([]);
    const [calendarLoading, setCalendarLoading] = useState(false);
    const [calendarError, setCalendarError] = useState(null);

    // Rankings
    const [rankings, setRankings] = useState([]);
    const [rankingsLoading, setRankingsLoading] = useState(false);
    const [rankingsError, setRankingsError] = useState(null);

    // Pending match actions
    const [pendingActions, setPendingActions] = useState([]);
    const [pendingActionsLoading, setPendingActionsLoading] = useState(false);
    const [pendingActionsError, setPendingActionsError] = useState(null);

    const isPlayer = !!user?.player;
    const visitKey = location.key;
    const fromNotification = location.state?.fromNotification === true;

    useEffect(() => {
        refreshUser().catch(() => {});
    }, [refreshUser]);

    useEffect(() => {
        if (!isPlayer) return;

        const mustRefresh = fromNotification && refreshedVisit.current !== visitKey;
        refreshedVisit.current = visitKey;

        if (activeTab === 'inscripciones' && (mustRefresh || registrations.length === 0)) {
            setRegsLoading(true);
            setRegsError(null);
            meService.getRegistrations()
                .then(data => setRegistrations(data || []))
                .catch(() => setRegsError("No se pudieron cargar tus inscripciones en este momento."))
                .finally(() => setRegsLoading(false));
        }

        if (activeTab === 'partidos' && matches.length === 0) {
            setMatchesLoading(true);
            meService.getMatches()
                .then(data => setMatches(data || []))
                .catch(() => setMatchesError("No se pudieron cargar tus partidos en este momento."))
                .finally(() => setMatchesLoading(false));
        }

        if (activeTab === 'calendario' && (mustRefresh || calendar.length === 0)) {
            setCalendarLoading(true);
            setCalendarError(null);
            meService.getCalendar()
                .then(data => setCalendar(data || []))
                .catch(() => setCalendarError("No se pudo cargar tu calendario en este momento."))
                .finally(() => setCalendarLoading(false));
        }

        if (activeTab === 'rankings' && rankings.length === 0) {
            setRankingsLoading(true);
            meService.getRankings()
                .then(data => setRankings(data || []))
                .catch(() => setRankingsError("No se pudieron cargar tus rankings en este momento."))
                .finally(() => setRankingsLoading(false));
        }
    }, [isPlayer, activeTab, visitKey, fromNotification, registrations.length, matches.length, calendar.length, rankings.length]);

    useEffect(() => {
        if (!isPlayer) return;

        let active = true;

        setPendingActionsLoading(true);
        setPendingActionsError(null);

        matchesService.getPendingActions()
            .then(data => {
                if (active) setPendingActions(Array.isArray(data) ? data : []);
            })
            .catch(() => {
                if (active) setPendingActionsError('No se pudieron cargar tus acciones pendientes en este momento.');
            })
            .finally(() => {
                if (active) setPendingActionsLoading(false);
            });

        return () => {
            active = false;
        };
    }, [isPlayer]);

    const [playerData, setPlayerData] = useState({
        nickname: '',
        dni: '',
        birth_date: '',
        gender: '',
        level: '',
        license_number: '',
        dominant_hand: '',
        notes: ''
    });

    const handlePlayerChange = (e) => {
        const { name, value } = e.target;
        setPlayerData(prev => ({ ...prev, [name]: value }));
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        const isSessionCurrent = captureSession();
        setError(null);
        setLoading(true);

        try {
            const preparedPlayerData = {
                ...playerData,
                level: playerData.level ? parseInt(playerData.level, 10) : null
            };

            const filteredPlayerProfile = Object.fromEntries(
                Object.entries(preparedPlayerData).filter(([, value]) => value !== '' && value !== null)
            );

            if (user?.profile_declaration_required) {
                filteredPlayerProfile.profile_declaration_accepted = generalDeclarationAccepted;
                filteredPlayerProfile.profile_notice_id = accountProfileNotice?.id;
                filteredPlayerProfile.profile_notice_version = accountProfileNotice?.version;
            }
            filteredPlayerProfile.birth_date_confirmed = birthDateConfirmed;
            filteredPlayerProfile.profile_notice_id = accountProfileNotice?.id;
            filteredPlayerProfile.profile_notice_version = accountProfileNotice?.version;
            
            await createPlayerProfile(filteredPlayerProfile);

            if (!isSessionCurrent()) return;

            // Redirect back to tournament if we came from there
            if (location.state?.from) {
                navigate(location.state.from, { replace: true });
            } else {
                setIsRegistering(false);
            }
        } catch (err) {
            console.error('No se ha podido guardar el perfil de jugador.');
            setError(err.response?.data?.message || 'Error al guardar el perfil de jugador. Verifica los datos introducidos.');
        } finally {
            setLoading(false);
        }
    };

    const renderCalendar = () => {
        if (calendarLoading) return <p style={{ padding: '1rem', color: 'var(--text-secondary)' }}>Cargando calendario...</p>;
        if (calendarError) return <p style={{ padding: '1rem', color: '#ff7b72' }}>{calendarError}</p>;
        if (!calendar || calendar.length === 0) return (
            <div className={styles.emptyState}>
                <p>No tienes eventos próximos en el calendario.</p>
            </div>
        );

        const calendarDays = normalizeCalendarDays(calendar);

        return (
            <div className={styles.tabContent}>
                <h2 className={styles.sectionTitle}>Mi Calendario</h2>
                {calendarDays.map(day => (
                    <div key={day.date || 'unscheduled'} className={styles.calendarDay}>
                        <h3 className={styles.calendarDateTitle}>{formatCalendarDate(day.date)}</h3>
                        <div className={styles.matchesGrid}>
                            {day.matches.map(match => (
                                <MatchCard key={match.id} match={match} translateStatus={getMatchStatusLabel} />
                            ))}
                        </div>
                    </div>
                ))}
            </div>
        );
    };

    const activateTab = (tabId) => {
        setTabFocus({ activeTab: tabId, id: tabId });
        setSearchParams(tabId === dashboardTabIds.summary ? {} : { tab: tabId }, { replace: true });
    };

    const focusTab = (tabId) => {
        setFocusedTab(tabId);
        tabRefs.current[tabId]?.focus();
    };

    const handleTabKeyDown = (event, tabIndex) => {
        let nextIndex = null;

        if (event.key === 'ArrowRight') {
            nextIndex = (tabIndex + 1) % dashboardTabs.length;
        } else if (event.key === 'ArrowLeft') {
            nextIndex = (tabIndex - 1 + dashboardTabs.length) % dashboardTabs.length;
        } else if (event.key === 'Home') {
            nextIndex = 0;
        } else if (event.key === 'End') {
            nextIndex = dashboardTabs.length - 1;
        }

        if (nextIndex === null) {
            return;
        }

        event.preventDefault();
        focusTab(dashboardTabs[nextIndex].id);
    };

    return (
        <div className={`page-container ${styles.dashboardPage}`}>
            <h1>Panel de Control</h1>

            {isPlayer && (
                <div
                    className={styles.tabsContainer}
                    role="tablist"
                    aria-label="Secciones de Mi Panel"
                >
                    {dashboardTabs.map((tab, index) => (
                        <button
                            key={tab.id}
                            ref={(element) => {
                                tabRefs.current[tab.id] = element;
                            }}
                            type="button"
                            id={getDashboardTabId(tab.id)}
                            role="tab"
                            aria-selected={activeTab === tab.id}
                            aria-controls={getDashboardPanelId(tab.id)}
                            tabIndex={focusedTab === tab.id ? 0 : -1}
                            className={`${styles.tabLink} ${activeTab === tab.id ? styles.activeTab : ''}`}
                            onClick={() => activateTab(tab.id)}
                            onFocus={() => setFocusedTab(tab.id)}
                            onKeyDown={(event) => handleTabKeyDown(event, index)}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
            )}

            <div
                id={isPlayer ? getDashboardPanelId('resumen') : undefined}
                role={isPlayer ? 'tabpanel' : undefined}
                aria-labelledby={isPlayer ? getDashboardTabId('resumen') : undefined}
                tabIndex={isPlayer ? 0 : undefined}
                hidden={isPlayer && activeTab !== 'resumen'}
                className={isPlayer ? styles.tabPanel : undefined}
            >
                {(!isPlayer || activeTab === 'resumen') && (
                    <div className={styles.tabContent}>

            <div className={styles.dashboardGrid}>
                {/* User Info Block */}
                <div className={styles.infoBlock}>
                    <h2 className={styles.sectionTitle}>Datos de Usuario</h2>
                    <div className={styles.profileCard}>
                        <ProfilePhotoCard user={user} onProfilePhotoChange={updateProfilePhoto} />
                        <div className={styles.infoField}>
                            <span className={styles.label}>Nombre y Apellidos</span>
                            <span className={styles.value}>{user.name} {user.lastname}</span>
                        </div>
                        <div className={styles.infoField}>
                            <span className={styles.label}>Correo Electrónico</span>
                            <span className={styles.value}>{user.email}</span>
                        </div>
                        <div className={styles.infoField}>
                            <span className={styles.label}>Rol de cuenta</span>
                            <span className={styles.value}>{user.role === 'admin' ? 'Administrador' : 'Usuario Estándar'}</span>
                        </div>
                    </div>
                    
                    {!isPlayer && !isRegistering && (
                        <div className={styles.ctaBox}>
                            <p>¿Quieres competir en torneos y aparecer en los rankings?</p>
                            <button className={styles.actionBtn} onClick={() => setIsRegistering(true)}>
                                Quiero ser jugador
                            </button>
                        </div>
                    )}
                </div>

                {/* Player Info Block */}
                {isPlayer && (
                    <div className={styles.infoBlock}>
                        <h2 className={styles.sectionTitle}>Perfil de Jugador</h2>
                        <div className={`${styles.profileCard} ${styles.playerCard}`}>
                            <div className={styles.infoField}>
                                <span className={styles.label}>Apodo (Nickname)</span>
                                <span className={styles.value}>{user.player.nickname || '-'}</span>
                            </div>
                            <div className={styles.infoField}>
                                <span className={styles.label}>DNI / NIE</span>
                                <span className={styles.value}>{user.player.dni || 'No proporcionado'}</span>
                            </div>
                            <div className={styles.infoField}>
                                <span className={styles.label}>Género</span>
                                <span className={styles.value}>{user.player.gender === 'male' ? 'Masculino' : user.player.gender === 'female' ? 'Femenino' : 'Otro'}</span>
                            </div>
                            <div className={styles.infoField}>
                                <span className={styles.label}>Nivel actual</span>
                                <span className={`${styles.value} ${styles.highlightValue}`}>{user.player.level || '0'}</span>
                            </div>
                            <div className={styles.infoField}>
                                <span className={styles.label}>Mano Dominante</span>
                                <span className={styles.value}>{user.player.dominant_hand === 'right' ? 'Diestro' : user.player.dominant_hand === 'left' ? 'Zurdo' : user.player.dominant_hand === 'both' ? 'Ambidiestro' : 'Sin especificar'}</span>
                            </div>
                            <div className={styles.infoField}>
                                <span className={styles.label}>Nº Licencia</span>
                                <span className={styles.value}>{user.player.license_number || 'Sin licencia'}</span>
                            </div>
                            <div className={styles.infoField}>
                                <span className={styles.label}>Fecha de nacimiento</span>
                                <span className={styles.value}>{user.player.birth_date || 'No proporcionada'}</span>
                            </div>
                            {user.player.notes && (
                                <div className={styles.infoFieldFull}>
                                    <span className={styles.label}>Notas / Observaciones</span>
                                    <span className={styles.notesValue}>{user.player.notes}</span>
                                </div>
                            )}
                        </div>
                        <PlayerProfileEditor
                            player={user.player}
                            generalDeclarationRequired={user.profile_declaration_required === true}
                            onSave={updatePlayerProfile}
                        />
                    </div>
                )}
            </div>

            {isPlayer && (
                <PendingMatchActions
                    actions={pendingActions}
                    loading={pendingActionsLoading}
                    error={pendingActionsError}
                />
            )}

            {!isPlayer && isRegistering && (
                <div className={styles.playerFormSection}>
                    <h3 className={styles.formTitle}>Completar Perfil de Jugador</h3>
                    
                    {error && <div className={styles.errorMsg}>{error}</div>}

                    <form onSubmit={handleSubmit} className={styles.form}>
                        <div className={styles.row}>
                            <div className={styles.fieldGroup}>
                                <label htmlFor="dashboard-player-nickname">Apodo deportivo</label>
                                <input
                                    id="dashboard-player-nickname"
                                    type="text"
                                    name="nickname"
                                    value={playerData.nickname}
                                    onChange={handlePlayerChange}
                                    className={styles.input}
                                    placeholder="Tu apodo en la pista"
                                    aria-describedby="dashboard-player-nickname-help"
                                />
                                <small id="dashboard-player-nickname-help">Apodo deportivo por el que te conocen en la pista. No uses tu nombre habitual salvo que también sea tu apodo deportivo.</small>
                            </div>
                            <div className={styles.fieldGroup}>
                                <label>DNI / NIE</label>
                                <input
                                    type="text"
                                    name="dni"
                                    value={playerData.dni}
                                    onChange={handlePlayerChange}
                                    className={styles.input}
                                    placeholder="12345678X"
                                />
                            </div>
                        </div>

                        <div className={styles.row}>
                            <div className={styles.fieldGroup}>
                                <label htmlFor="dashboard-player-birth-date">Fecha de Nacimiento *</label>
                                <input
                                    id="dashboard-player-birth-date"
                                    type="date"
                                    name="birth_date"
                                    value={playerData.birth_date}
                                    onChange={handlePlayerChange}
                                    required
                                    className={styles.input}
                                />
                            </div>
                            <div className={styles.fieldGroup}>
                                <label>Género</label>
                                <select 
                                    name="gender" 
                                    value={playerData.gender} 
                                    onChange={handlePlayerChange}
                                    className={styles.select}
                                >
                                    <option value="">Selecciona...</option>
                                    <option value="male">Masculino</option>
                                    <option value="female">Femenino</option>
                                    <option value="other">Otro</option>
                                </select>
                            </div>
                        </div>

                        <div className={styles.row}>
                            <div className={styles.fieldGroup}>
                                <label htmlFor="dashboard-player-level">Nivel de juego (1-10)</label>
                                <input
                                    id="dashboard-player-level"
                                    type="number"
                                    name="level"
                                    min="1"
                                    max="10"
                                    value={playerData.level}
                                    onChange={handlePlayerChange}
                                    className={styles.input}
                                    placeholder="Tu nivel"
                                />
                            </div>
                            <div className={styles.fieldGroup}>
                                <label>Nº Licencia</label>
                                <input
                                    type="text"
                                    name="license_number"
                                    value={playerData.license_number}
                                    onChange={handlePlayerChange}
                                    className={styles.input}
                                    placeholder="Opcional"
                                />
                            </div>
                        </div>

                        <div className={styles.row}>
                            <div className={styles.fieldGroup}>
                                <label>Mano Dominante</label>
                                <select 
                                    name="dominant_hand" 
                                    value={playerData.dominant_hand} 
                                    onChange={handlePlayerChange}
                                    className={styles.select}
                                >
                                    <option value="">Selecciona...</option>
                                    <option value="right">Diestro</option>
                                    <option value="left">Zurdo</option>
                                    <option value="both">Ambidiestro</option>
                                </select>
                            </div>
                        </div>

                        <div className={styles.fieldGroup}>
                            <label>Notas / Observaciones</label>
                            <textarea
                                name="notes"
                                value={playerData.notes}
                                onChange={handlePlayerChange}
                                className={styles.textarea}
                                placeholder="Algo que debamos saber..."
                            />
                        </div>

                        {user?.profile_declaration_required && (
                            <label className={styles.declarationRow}>
                                <input
                                    type="checkbox"
                                    checked={generalDeclarationAccepted}
                                    onChange={(event) => setGeneralDeclarationAccepted(event.target.checked)}
                                    required
                                />
                                <span>He leído la <Link to="/legal/privacidad">Política de Privacidad</Link> y declaro que los datos facilitados son exactos y veraces.</span>
                            </label>
                        )}

                        {playerData.birth_date && (
                            <label className={styles.declarationRow}>
                                <input
                                    type="checkbox"
                                    checked={birthDateConfirmed}
                                    onChange={(event) => setBirthDateConfirmed(event.target.checked)}
                                    required
                                />
                                <span>Confirmo que la fecha de nacimiento indicada es correcta.</span>
                            </label>
                        )}

                        <button 
                            type="submit" 
                            disabled={loading} 
                            className={styles.submitBtn}
                        >
                            {loading ? 'Guardando...' : 'Convertirme en Jugador'}
                        </button>
                        
                        <button 
                            type="button" 
                            disabled={loading} 
                            onClick={() => setIsRegistering(false)} 
                            className={styles.cancelBtn}
                        >
                            Cancelar
                        </button>
                    </form>
                </div>
            )}
                    </div>
                )}
            </div>

            {isPlayer && (
                <div
                    id={getDashboardPanelId('inscripciones')}
                    role="tabpanel"
                    aria-labelledby={getDashboardTabId('inscripciones')}
                    tabIndex={0}
                    hidden={activeTab !== 'inscripciones'}
                    className={styles.tabPanel}
                >
                    {activeTab === 'inscripciones' && (
                        <div className={styles.tabContent}>
                    <h2 className={styles.sectionTitle}>Mis Inscripciones a Campeonatos</h2>
                    {regsLoading ? (
                        <p style={{ padding: '1rem', color: 'var(--text-secondary)' }}>Cargando inscripciones...</p>
                    ) : regsError ? (
                        <p style={{ padding: '1rem', color: '#ff7b72' }}>{regsError}</p>
                    ) : registrations.length > 0 ? (
                        <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
                            {registrations.map(reg => (
                                <div
                                    key={reg.id}
                                    aria-current={String(reg.id) === highlightedRegistration ? 'true' : undefined}
                                    className={String(reg.id) === highlightedRegistration ? styles.highlightedRegistration : undefined}
                                    style={{ padding: '1rem', background: 'rgba(255,255,255,0.02)', borderRadius: '8px', border: '1px solid var(--surface-border)', display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '1rem' }}
                                >
                                    <div>
                                        <h3 style={{ margin: '0 0 0.5rem 0', fontSize: '1.1rem', color: 'white' }}>{reg.championship?.name || 'Torneo'}</h3>
                                        <p style={{ margin: 0, fontSize: '0.9rem', color: 'var(--text-secondary)' }}>
                                            Estado de la solicitud: <span className={styles.statusBadge + ' ' + (registrationStatusClasses[reg.status] || styles.statusUnknown)}>{getRegistrationStatusLabel(reg.status)}</span>
                                        </p>
                                        {reg.payment_status && (
                                            <p style={{ margin: '0.35rem 0 0', fontSize: '0.9rem', color: 'var(--text-secondary)' }}>
                                                Estado de pago: <span className={styles.statusBadge}>{getPaymentStatusLabel(reg.payment_status)}</span>
                                            </p>
                                        )}
                                    </div>
                                    <Link to={`/torneos/${reg.championship_id}`} style={{ padding: '0.6rem 1.2rem', background: 'var(--brand-primary)', color: 'white', textDecoration: 'none', borderRadius: '6px', fontSize: '0.9rem', fontWeight: 'bold', transition: 'all 0.2s' }}>
                                        Ver torneo
                                    </Link>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className={styles.emptyState}>
                            <p>Aún no te has inscrito a ningún torneo.</p>
                            <Link to="/torneos" className={styles.actionBtn} style={{ display: 'inline-block', textDecoration: 'none' }}>Ver campeonatos disponibles</Link>
                        </div>
                    )}
                        </div>
                    )}
                </div>
            )}

            {isPlayer && (
                <div
                    id={getDashboardPanelId('partidos')}
                    role="tabpanel"
                    aria-labelledby={getDashboardTabId('partidos')}
                    tabIndex={0}
                    hidden={activeTab !== 'partidos'}
                    className={styles.tabPanel}
                >
                    {activeTab === 'partidos' && (
                        <div className={styles.tabContent}>
                    <h2 className={styles.sectionTitle}>Mis Partidos</h2>
                    {matchesLoading ? (
                        <p style={{ padding: '1rem', color: 'var(--text-secondary)' }}>Cargando partidos...</p>
                    ) : matchesError ? (
                        <p style={{ padding: '1rem', color: '#ff7b72' }}>{matchesError}</p>
                    ) : matches.length > 0 ? (
                        <div className={styles.matchesGrid}>
                            {matches.map(match => (
                                <MatchCard key={match.id} match={match} translateStatus={getMatchStatusLabel} />
                            ))}
                        </div>
                    ) : (
                        <div className={styles.emptyState}>
                            <p>No tienes partidos registrados todavía.</p>
                        </div>
                    )}
                        </div>
                    )}
                </div>
            )}

            {isPlayer && (
                <div
                    id={getDashboardPanelId('calendario')}
                    role="tabpanel"
                    aria-labelledby={getDashboardTabId('calendario')}
                    tabIndex={0}
                    hidden={activeTab !== 'calendario'}
                    className={styles.tabPanel}
                >
                    {activeTab === 'calendario' && renderCalendar()}
                </div>
            )}

            {isPlayer && (
                <div
                    id={getDashboardPanelId('rankings')}
                    role="tabpanel"
                    aria-labelledby={getDashboardTabId('rankings')}
                    tabIndex={0}
                    hidden={activeTab !== 'rankings'}
                    className={styles.tabPanel}
                >
                    {activeTab === 'rankings' && (
                        <div className={styles.tabContent}>
                    <h2 className={styles.sectionTitle}>Posición en Rankings</h2>
                    {rankingsLoading ? (
                        <p style={{ padding: '1rem', color: 'var(--text-secondary)' }}>Cargando rankings...</p>
                    ) : rankingsError ? (
                        <p style={{ padding: '1rem', color: '#ff7b72' }}>{rankingsError}</p>
                    ) : rankings.length > 0 ? (
                        <table className={styles.minimalTable}>
                            <thead>
                                <tr>
                                    <th>Pos</th>
                                    <th>Nombre (Equipo o Jugador)</th>
                                    <th>Competición / Categoría</th>
                                    <th>PJ</th>
                                    <th>PG</th>
                                    <th>PP</th>
                                    <th>Pts</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rankings.map((rk, i) => (
                                    <tr key={i}>
                                        <td><span style={{ background: 'var(--brand-primary)', color: 'white', padding: '0.2rem 0.6rem', borderRadius: '4px', fontWeight: 'bold' }}>{rk.position || '-'}</span></td>
                                        <td>
                                            <div style={{ fontWeight: 'bold', color: 'white' }}>{rk.entry_name || '-'}</div>
                                            <div style={{ fontSize: '0.8rem', color: 'var(--text-secondary)' }}>{rk.entry_type === 'team' ? 'Equipo' : 'Individual'}</div>
                                        </td>
                                        <td>
                                            <div style={{ fontWeight: 'bold', color: '#e2e8f0' }}>{getDisplayName(rk.championship)}</div>
                                            <div style={{ fontSize: '0.8rem', color: 'var(--text-secondary)' }}>{getDisplayName(rk.category)}</div>
                                        </td>
                                        <td>{rk.played !== undefined ? rk.played : '-'}</td>
                                        <td>{rk.wins !== undefined ? rk.wins : '-'}</td>
                                        <td>{rk.losses !== undefined ? rk.losses : '-'}</td>
                                        <td><strong style={{ color: '#4ade80' }}>{rk.points !== undefined ? rk.points : '-'}</strong></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    ) : (
                        <div className={styles.emptyState}>
                            <p>No tienes datos de ranking registrados todavía en tus categorías activas.</p>
                        </div>
                    )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

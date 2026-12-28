import { formatCompetitionDateTime } from '../utils/competitionDate';
import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { MatchWorkflow } from '../components/MatchWorkflow/MatchWorkflow';
import { PageMetadata } from '../components/PublicLanding/PageMetadata';
import { captureSession } from '../api/authSession';
import { matchesService } from '../api/matches';
import { useAuth } from '../hooks/useAuth';
import { dashboardTabIds, getDashboardPath } from '../navigation/accountRoutes';
import {
    getCategorySchedulePath,
    TOURNAMENTS_PATH,
} from '../navigation/competitionRoutes';
import { getCompetitionEntryLabel, getPublicCompetitionDisplayName } from '../utils/publicCompetitionIdentity';
import { getMatchDateLabel, getMatchResolutionLabel, getMatchStatusLabel } from './Competition/competitionPresentation';
import styles from './MatchDetails.module.css';

const formatDateTime = (value) => formatCompetitionDateTime(value, value || 'Fecha sin definir');

const scoreValue = (value) => value ?? '-';

const PUBLIC_DESCRIPTION = 'Consulta el detalle público de un partido con identidad minimizada.';
const PARTICIPANT_DESCRIPTION = 'Consulta el detalle de tu partido.';

// Un 404 del detalle público también significa «no es público». Solo el workflow
// autenticado decide si quien pregunta participa; para cualquier otro sigue siendo 404.
const loadMatch = async (matchId, isAuthenticated) => {
    const isSessionCurrent = captureSession();

    try {
        return { match: await matchesService.getMatch(matchId), isPublic: true };
    } catch (error) {
        if (!isAuthenticated || error.response?.status !== 404 || !isSessionCurrent()) {
            throw error;
        }

        const { match } = await matchesService.getWorkflow(matchId);

        return { match, isPublic: false };
    }
};

const MatchLoading = () => (
    <div className={styles.container}>
        <PageMetadata
            title="Partido"
            description="Consulta el detalle de un partido público de Galotxas."
        />
        <p className={styles.stateMessage} role="status">Cargando partido…</p>
    </div>
);

const MatchDetailsView = ({ matchId, isAuthenticated }) => {
    const [match, setMatch] = useState(null);
    const [isPublic, setIsPublic] = useState(true);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        let active = true;

        loadMatch(matchId, isAuthenticated)
            .then((loaded) => {
                if (!active) return;
                setMatch(loaded.match);
                setIsPublic(loaded.isPublic);
            })
            .catch((err) => {
                if (active) setError(err.response?.data?.message || 'No se ha podido cargar el partido.');
            })
            .finally(() => {
                if (active) setLoading(false);
            });

        return () => {
            active = false;
        };
    }, [matchId, isAuthenticated, attempt]);

    const retry = () => {
        setLoading(true);
        setError(null);
        setAttempt((current) => current + 1);
    };

    const handleWorkflowMatchChange = useCallback((updatedMatch) => {
        setMatch(updatedMatch);
    }, []);

    if (loading) {
        return <MatchLoading />;
    }

    if (error) {
        return (
            <div className={styles.container}>
                <PageMetadata
                    title="Partido"
                    description="Consulta el detalle de un partido público de Galotxas."
                />
                <Link to={TOURNAMENTS_PATH} className={styles.backLink}>← Volver a Campeonatos</Link>
                <div className={styles.error} role="alert">
                    <p>{error}</p>
                    <button type="button" className={styles.retryButton} onClick={retry}>
                        Reintentar
                    </button>
                </div>
            </div>
        );
    }

    if (!match) {
        return (
            <div className={styles.container}>
                <p className={styles.stateMessage}>Partido no encontrado.</p>
            </div>
        );
    }

    const category = match.round?.category;
    const championship = category?.championship;
    const publicBackTarget = getCategorySchedulePath(category?.id) || TOURNAMENTS_PATH;
    const publicBackLabel = category?.id ? 'Volver al calendario de la categoría' : 'Volver a Campeonatos';
    // Las rutas públicas de una categoría no pública responderían 404.
    const backTarget = isPublic ? publicBackTarget : getDashboardPath(dashboardTabIds.matches);
    const backLabel = isPublic ? publicBackLabel : 'Volver a Mis Partidos';
    const homeName = getCompetitionEntryLabel(getPublicCompetitionDisplayName(match.home_entry), match.home_entry);
    const awayName = getCompetitionEntryLabel(getPublicCompetitionDisplayName(match.away_entry), match.away_entry);
    const resolution = getMatchResolutionLabel(match);

    return (
        <div className={styles.container}>
            <PageMetadata
                title="Partido"
                description={isPublic ? PUBLIC_DESCRIPTION : PARTICIPANT_DESCRIPTION}
            />
            <h1 className={styles.visuallyHidden}>Partido: {homeName} contra {awayName}</h1>

            <div className={styles.spacingBottom}>
                <Link to={backTarget} className={styles.backLink}>
                    ← {backLabel}
                </Link>
            </div>

            <header className={styles.header}>
                <div className={styles.matchMeta}>
                    {championship?.name || 'Campeonato'} · {category?.name || 'Categoría'} · {match.round?.name || 'Jornada'}
                    {category?.archived_at ? ' · Archivada' : ''}
                </div>

                <div className={styles.scoreboard}>
                    <div className={`${styles.teamName} ${styles.homeTeam}`}>
                        {homeName}
                    </div>

                    {!resolution && <div className={styles.scoreBox} aria-label={`${homeName} contra ${awayName}`}>
                        <span className={`${styles.score} ${match.status === 'validated' ? styles.scoreValidated : styles.scorePending}`}>
                            {scoreValue(match.home_score)}
                        </span>
                        <span className={styles.vs}>vs</span>
                        <span className={`${styles.score} ${match.status === 'validated' ? styles.scoreValidated : styles.scorePending}`}>
                            {scoreValue(match.away_score)}
                        </span>
                    </div>}

                    <div className={`${styles.teamName} ${styles.awayTeam}`}>
                        {awayName}
                    </div>
                </div>

                <div className={styles.statusContainer}>
                    <span className={`${styles.statusBadge} ${styles[`status_${match.status}`] || styles.statusDefault}`}>
                        {resolution ?? getMatchStatusLabel(match.status)}
                    </span>
                </div>
            </header>

            {!category?.archived_at && (isAuthenticated ? (
                <MatchWorkflow matchId={matchId} onMatchChange={handleWorkflowMatchChange} />
            ) : !resolution && (
                <section className={styles.workflowPrompt}>
                    <h2>Gestión del resultado</h2>
                    <p>
                        Inicia sesión como participante para gestionar el resultado de este partido.
                    </p>
                    <Link to="/login" className={styles.loginLink}>Iniciar sesión</Link>
                </section>
            ))}

            <section className={styles.detailsSection}>
                <h2 className={styles.sectionTitle}>Detalles de la partida</h2>
                <div className={styles.detailsGrid}>
                    <div>
                        <div className={styles.detailItemLabel}>{getMatchDateLabel(match)}</div>
                        <div className={styles.detailItemValue}>{formatDateTime(match.scheduled_date)}</div>
                    </div>
                    <div>
                        <div className={styles.detailItemLabel}>Pista</div>
                        <div className={styles.detailItemValue}>{match.venue?.name || 'No especificada'}</div>
                    </div>
                    <div>
                        <div className={styles.detailItemLabel}>Categoría</div>
                        <div className={styles.detailItemValue}>{category?.name || 'Desconocida'}</div>
                    </div>
                    <div>
                        <div className={styles.detailItemLabel}>Campeonato</div>
                        <div className={styles.detailItemValue}>{championship?.name || 'Desconocido'}</div>
                        {championship?.season?.name ? (
                            <div className={styles.detailItemSubValue}>{championship.season.name}</div>
                        ) : null}
                    </div>
                </div>
            </section>
        </div>
    );
};

export default function MatchDetails() {
    const { matchId } = useParams();
    const { user, isAuthenticated, authStatus } = useAuth();

    // Hasta saber quién consulta no se puede distinguir un 404 de un partido propio no público.
    if (authStatus === 'restoring') {
        return <MatchLoading />;
    }

    // Al cambiar de cuenta o cerrar sesión se desmonta: ni datos ni respuestas anteriores sobreviven.
    return (
        <MatchDetailsView
            key={`${matchId}:${isAuthenticated ? user?.id : 'anonymous'}`}
            matchId={matchId}
            isAuthenticated={isAuthenticated}
        />
    );
}

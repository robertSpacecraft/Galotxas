import { useEffect, useRef, useState } from 'react';
import { useMatchWorkflow } from '../../hooks/useMatchWorkflow';
import { getMatchResolutionLabel } from '../../pages/Competition/competitionPresentation';
import { ResultConfirmDialog } from './ResultConfirmDialog';
import { ResultReport } from './ResultReport';
import { ResultScoreForm } from './ResultScoreForm';
import { ScoreComparison } from './ScoreComparison';
import styles from './MatchWorkflow.module.css';

const statusLabels = {
  scheduled: 'Programado',
  submitted: 'Pendiente de confirmación',
  validated: 'Validado',
  under_review: 'En revisión',
  postponed: 'Aplazado',
  cancelled: 'Cancelado',
};

const blockedReasonLabels = {
  category_archived: 'La categoría está archivada.',
  cup_match_resolved: 'La resolución de Copa impide enviar o confirmar un resultado.',
  league_withdrawal: 'La retirada de un participante cerró este partido: no admite resultados ni reprogramaciones.',
  incident_closed: 'La organización cerró una incidencia de este partido: no admite nuevos reportes ni confirmaciones desde aquí.',
  match_closed: 'El partido ya está cerrado y no admite nuevos reportes.',
  under_review: 'El partido está en revisión por discrepancia de resultados.',
  already_reported_by_you: 'Ya has enviado tu resultado para este partido.',
  already_reported_by_teammate: 'Tu pareja ya ha enviado un resultado para este partido.',
  organization_required: 'El resultado de este partido lo debe establecer la organización. No puedes introducirlo ni confirmarlo desde aquí.',
};

const getEntryName = (entry) => {
  if (!entry) {
    return 'Por determinar';
  }

  if (entry.team) {
    return entry.team.name || `Equipo #${entry.team.id}`;
  }

  if (entry.player) {
    return entry.player.nickname
      || `${entry.player.name || ''} ${entry.player.lastname || ''}`.trim()
      || `Jugador #${entry.player.id}`;
  }

  return 'Participante';
};

const getStatusLabel = (status) => statusLabels[status] || status || 'Desconocido';

const hasValidScores = (homeScore, awayScore) => {
  if (homeScore === '' || awayScore === '') {
    return false;
  }

  const parsedHome = Number(homeScore);
  const parsedAway = Number(awayScore);

  return Number.isInteger(parsedHome)
    && Number.isInteger(parsedAway)
    && parsedHome >= 0
    && parsedAway >= 0;
};

const emptyForm = { home_score: '', away_score: '', comment: '' };

export const MatchWorkflow = ({ matchId, onMatchChange }) => {
  const {
    match,
    workflow,
    loading,
    actionLoading,
    stale,
    error,
    message,
    fetchWorkflow,
    submitResult,
    confirmResult,
    disputeResult,
  } = useMatchWorkflow(matchId);

  const [form, setForm] = useState({ action: null, values: emptyForm });
  const [formError, setFormError] = useState(null);
  const [pendingResult, setPendingResult] = useState(null);
  const [disputeOpen, setDisputeOpen] = useState(false);
  const [settledActions, setSettledActions] = useState(0);
  const titleRef = useRef(null);
  const disputeButtonRef = useRef(null);

  useEffect(() => {
    fetchWorkflow();
  }, [fetchWorkflow]);

  useEffect(() => {
    if (match && onMatchChange) {
      onMatchChange(match);
    }
  }, [match, onMatchChange]);

  // El control que inició la operación puede haber desaparecido.
  useEffect(() => {
    if (settledActions > 0) {
      titleRef.current?.focus();
    }
  }, [settledActions]);

  if (loading) {
    return <div className={styles.stateMessage} role="status">Cargando gestión del resultado...</div>;
  }

  if (!workflow) {
    return <div className={styles.stateMessage}>No se ha podido iniciar la gestión del resultado.</div>;
  }

  const homeName = getEntryName(match?.home_entry);
  const awayName = getEntryName(match?.away_entry);
  const resolution = getMatchResolutionLabel(match);
  const matchStatus = stale ? match?.status ?? workflow.match_status : workflow.match_status;
  const { my_report: myReport, opposite_report: oppositeReport, same_side_report_by_teammate: teammateReport } = workflow;
  // El contrato anterior a R1 no informa de `can_dispute`: allí el primer envío queda pendiente.
  const validatesDirectly = typeof workflow.can_dispute === 'boolean';
  const isValidated = matchStatus === 'validated' && !resolution;
  const isUnderReview = matchStatus === 'under_review';
  // Mientras se discrepa, el resultado anterior deja de anunciarse como válido.
  const showValidated = !stale && isValidated && !(actionLoading && workflow.can_dispute === true);
  const showUnderReview = !stale && isUnderReview;
  // El estado recargado ya informa del desenlace: el mensaje de la API solo se muestra si aquel no lo cubre.
  const showMessage = message && !actionLoading && (stale || !(isValidated || isUnderReview));
  const hasScore = isValidated && Number.isInteger(match?.home_score) && Number.isInteger(match?.away_score);
  const blockedReason = blockedReasonLabels[workflow.blocked_reason] || null;
  const showBlockedReason = blockedReason
    && matchStatus !== 'validated'
    && matchStatus !== 'under_review';

  let action = null;
  if (workflow.can_report) {
    action = oppositeReport ? 'answer' : 'establish';
  } else if (workflow.can_dispute === true) {
    action = 'dispute';
  }

  // Un tanteo escrito para una operación nunca se traslada a otra distinta.
  const values = form.action === action ? form.values : emptyForm;

  const handleChange = (event) => {
    const { name, value } = event.target;
    setForm({ action, values: { ...values, [name]: value } });
    setFormError(null);
  };

  const runAction = async (operation) => {
    setFormError(null);
    const accepted = await operation();

    setPendingResult(null);
    if (accepted) {
      setForm({ action: null, values: emptyForm });
      setDisputeOpen(false);
    }
    setSettledActions((current) => current + 1);
  };

  const handleSubmit = (event) => {
    event.preventDefault();

    if (!hasValidScores(values.home_score, values.away_score)) {
      setFormError('Indica tanteos válidos para ambos participantes.');
      return;
    }

    const result = {
      home_score: Number(values.home_score),
      away_score: Number(values.away_score),
      comment: values.comment.trim() || null,
    };

    if (action === 'establish') {
      setFormError(null);
      setPendingResult(result);
    } else if (action === 'answer') {
      runAction(() => submitResult(result));
    } else if (action === 'dispute') {
      runAction(() => disputeResult(result));
    }
  };

  const handleRefresh = async () => {
    await fetchWorkflow();
    setSettledActions((current) => current + 1);
  };

  const closeDispute = () => {
    setDisputeOpen(false);
    setFormError(null);
    setForm({ action: null, values: emptyForm });
    disputeButtonRef.current?.focus();
  };

  const formProps = {
    homeName,
    awayName,
    values,
    error: formError,
    busy: actionLoading,
    onChange: handleChange,
    onSubmit: handleSubmit,
  };
  const reportProps = { homeName, awayName, historical: isValidated };

  return (
    <section className={styles.container} aria-labelledby="match-workflow-title">
      <div className={styles.header}>
        <div>
          <h2 id="match-workflow-title" ref={titleRef} tabIndex={-1} className={styles.title}>Gestión del resultado</h2>
          <p className={styles.subtitle}>
            Estado del flujo: <strong>{resolution ?? getStatusLabel(matchStatus)}</strong>
          </p>
        </div>
      </div>

      {error ? <div className={styles.error} role="alert">{error}</div> : null}
      <div role="status">
        {showMessage ? <div className={styles.success}>{message}</div> : null}
        {showUnderReview ? (
          <div className={styles.noticeReview}>
            Hay una discrepancia entre reportes. El partido queda pendiente de resolución administrativa.
          </div>
        ) : null}
        {showValidated ? <div className={styles.noticeSuccess}>Resultado validado.</div> : null}
      </div>

      {stale ? (
        <div className={styles.notice}>
          <p>
            {message
              ? 'La operación se ha registrado, pero no se ha podido actualizar esta pantalla. No hace falta que la repitas.'
              : 'No se ha podido actualizar el estado del partido.'}
          </p>
          <button type="button" className={styles.secondaryButton} onClick={handleRefresh}>
            Actualizar estado
          </button>
        </div>
      ) : (
        <>
          {!workflow.participates ? (
            <div className={styles.notice}>
              Solo los participantes del partido pueden gestionar el resultado desde esta pantalla.
            </div>
          ) : null}

          {hasScore ? (
            <div className={styles.reportBox}>
              <h3 className={styles.reportTitle}>Resultado registrado</h3>
              <ScoreComparison
                homeName={homeName}
                awayName={awayName}
                homeScore={match.home_score}
                awayScore={match.away_score}
              />
            </div>
          ) : null}

          {myReport ? <ResultReport title="Tu reporte" report={myReport} {...reportProps} /> : null}

          {teammateReport ? (
            <ResultReport title="Reporte de tu pareja" report={teammateReport} {...reportProps} />
          ) : null}

          {oppositeReport ? (
            <ResultReport
              title={`Reporte de ${oppositeReport.side === 'home' ? homeName : awayName}`}
              report={oppositeReport}
              {...reportProps}
            >
              {action === 'answer' ? (
                <button
                  type="button"
                  className={styles.confirmButton}
                  onClick={() => runAction(() => confirmResult(values.comment.trim() || null))}
                  disabled={actionLoading}
                >
                  {actionLoading ? 'Enviando...' : 'Confirmar este resultado'}
                </button>
              ) : null}
            </ResultReport>
          ) : null}

          {action === 'establish' ? (
            <ResultScoreForm
              {...formProps}
              title="Enviar resultado"
              description="Introduce el tanteo final. Podrás revisarlo antes de confirmarlo."
              submitLabel="Enviar resultado"
            />
          ) : null}

          {action === 'answer' ? (
            <ResultScoreForm
              {...formProps}
              title="Reportar una discrepancia"
              description="Si no estás de acuerdo con el resultado comunicado, indica el tanteo que consideras correcto."
              submitLabel="Enviar discrepancia"
            />
          ) : null}

          {action === 'dispute' ? (
            <>
              {!disputeOpen ? (
                <p className={styles.reportMeta}>
                  Si el resultado no es correcto, puedes comunicarlo. No tienes que confirmar nada si estás de acuerdo.
                </p>
              ) : null}
              <button
                type="button"
                ref={disputeButtonRef}
                className={`${styles.secondaryButton} ${styles.disputeButton}`}
                aria-expanded={disputeOpen}
                disabled={actionLoading}
                onClick={() => (disputeOpen ? closeDispute() : setDisputeOpen(true))}
              >
                Comunicar discrepancia
              </button>
              {disputeOpen ? (
                <ResultScoreForm
                  {...formProps}
                  autoFocus
                  title="Indica el tanteo correcto"
                  description="El partido quedará en revisión, sin resultado, hasta que la administración gestione la incidencia."
                  submitLabel="Enviar discrepancia"
                  onCancel={closeDispute}
                />
              ) : null}
            </>
          ) : null}

          {action === null && showBlockedReason ? (
            <div className={styles.notice}>{blockedReason}</div>
          ) : null}
        </>
      )}

      {pendingResult ? (
        <ResultConfirmDialog
          homeName={homeName}
          awayName={awayName}
          result={pendingResult}
          busy={actionLoading}
          description={validatesDirectly
            ? 'El resultado quedará validado al confirmarlo y no podrás modificarlo. Más adelante, el lado contrario podrá comunicar una discrepancia si no está de acuerdo.'
            : 'El resultado quedará pendiente hasta que el lado contrario lo confirme o comunique otro. No podrás modificarlo.'}
          onCancel={() => setPendingResult(null)}
          onConfirm={() => runAction(() => submitResult({ ...pendingResult, confirmed: true }))}
        />
      ) : null}
    </section>
  );
};

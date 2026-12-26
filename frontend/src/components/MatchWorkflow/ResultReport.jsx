import { ScoreComparison } from './ScoreComparison';
import styles from './MatchWorkflow.module.css';

const reportStatusLabels = {
  submitted: 'Pendiente de confirmación',
  validated: 'Validado',
  conflict: 'En discrepancia',
};

/**
 * Declaración de un participante. Con el partido validado es solo un registro
 * histórico: el tanteo vigente es el del partido.
 */
export const ResultReport = ({ title, report, homeName, awayName, historical = false, children }) => (
  <div className={styles.reportBox}>
    <h3 className={styles.reportTitle}>{title}</h3>
    {historical ? (
      <p className={styles.reportMeta}>
        Declaración original: {homeName} {report.home_score} - {report.away_score} {awayName}
      </p>
    ) : (
      <>
        <ScoreComparison
          homeName={homeName}
          awayName={awayName}
          homeScore={report.home_score}
          awayScore={report.away_score}
        />
        <p className={styles.reportState}>
          Estado: {reportStatusLabels[report.status] || 'Desconocido'}
        </p>
      </>
    )}
    {report.comment ? <p className={styles.comment}>{report.comment}</p> : null}
    {children}
  </div>
);

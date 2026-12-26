import styles from './MatchWorkflow.module.css';

export const ScoreComparison = ({ homeName, awayName, homeScore, awayScore }) => (
  <div className={styles.scoreComparison}>
    <div className={styles.scoreItem}>
      <span>{homeName}</span>
      <strong>{homeScore}</strong>
    </div>
    <div className={styles.scoreItem}>
      <span>{awayName}</span>
      <strong>{awayScore}</strong>
    </div>
  </div>
);

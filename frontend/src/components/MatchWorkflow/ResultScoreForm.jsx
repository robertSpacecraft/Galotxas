import styles from './MatchWorkflow.module.css';

export const ResultScoreForm = ({
  title,
  description,
  submitLabel,
  homeName,
  awayName,
  values,
  error,
  busy,
  autoFocus = false,
  onChange,
  onSubmit,
  onCancel,
}) => (
  <form className={styles.form} onSubmit={onSubmit}>
    <div className={styles.formIntro}>
      <h3 className={styles.formTitle}>{title}</h3>
      <p>{description}</p>
    </div>

    <div className={styles.scoreFields}>
      <label className={styles.fieldGroup}>
        <span>{homeName}</span>
        <input
          type="number"
          name="home_score"
          min="0"
          required
          autoFocus={autoFocus}
          disabled={busy}
          className={styles.input}
          value={values.home_score}
          onChange={onChange}
        />
      </label>

      <label className={styles.fieldGroup}>
        <span>{awayName}</span>
        <input
          type="number"
          name="away_score"
          min="0"
          required
          disabled={busy}
          className={styles.input}
          value={values.away_score}
          onChange={onChange}
        />
      </label>
    </div>

    <label className={styles.fieldGroup}>
      <span>Comentario opcional</span>
      <textarea
        name="comment"
        maxLength={2000}
        disabled={busy}
        className={styles.textarea}
        value={values.comment}
        onChange={onChange}
        placeholder="Añade una observación si hace falta"
      />
    </label>

    {error ? <div className={styles.error} role="alert">{error}</div> : null}

    <button type="submit" className={styles.submitButton} disabled={busy}>
      {busy ? 'Enviando...' : submitLabel}
    </button>
    {onCancel ? (
      <button type="button" className={styles.secondaryButton} disabled={busy} onClick={onCancel}>
        Cancelar
      </button>
    ) : null}
  </form>
);

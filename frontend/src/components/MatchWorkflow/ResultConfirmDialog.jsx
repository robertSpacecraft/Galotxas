import { useLayoutEffect, useRef } from 'react';
import { ScoreComparison } from './ScoreComparison';
import sharedStyles from './MatchWorkflow.module.css';
import styles from './ResultConfirmDialog.module.css';

/**
 * El elemento nativo aporta el foco contenido, el fondo inerte, Escape y la
 * devolución del foco al control que abrió la ventana.
 */
export const ResultConfirmDialog = ({
  homeName,
  awayName,
  result,
  description,
  busy,
  onCancel,
  onConfirm,
}) => {
  const dialogRef = useRef(null);

  useLayoutEffect(() => {
    const dialog = dialogRef.current;
    dialog.showModal();

    return () => dialog.close();
  }, []);

  const handleEscape = (event) => {
    if (busy) {
      event.preventDefault();
    }
  };

  // El navegador puede cerrar la ventana por su cuenta: el estado debe seguirlo.
  const handleClose = () => {
    if (!dialogRef.current?.open) {
      onCancel();
    }
  };

  return (
    <dialog
      ref={dialogRef}
      className={styles.dialog}
      aria-labelledby="result-confirm-title"
      aria-describedby="result-confirm-description"
      onCancel={handleEscape}
      onClose={handleClose}
    >
      <h3 id="result-confirm-title" className={styles.title}>Confirma el resultado</h3>
      <ScoreComparison
        homeName={homeName}
        awayName={awayName}
        homeScore={result.home_score}
        awayScore={result.away_score}
      />
      <p id="result-confirm-description" className={styles.description}>{description}</p>
      <div className={styles.actions}>
        <button
          type="button"
          className={sharedStyles.secondaryButton}
          aria-disabled={busy}
          onClick={busy ? undefined : onCancel}
        >
          Cancelar
        </button>
        {/* aria-disabled conserva el foco dentro de la ventana durante el envío. */}
        <button
          type="button"
          className={sharedStyles.submitButton}
          aria-disabled={busy}
          onClick={busy ? undefined : onConfirm}
        >
          {busy ? 'Confirmando...' : 'Confirmar resultado'}
        </button>
      </div>
    </dialog>
  );
};

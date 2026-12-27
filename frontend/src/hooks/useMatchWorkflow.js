import { useCallback, useRef, useState } from 'react';
import { captureSession } from '../api/authSession';
import { matchesService } from '../api/matches';

const LOAD_ERROR = 'No se ha podido cargar el flujo del partido.';
const UNKNOWN_OUTCOME = 'No se ha podido comprobar si la operación se ha registrado. Revisa el estado del partido antes de volver a intentarlo.';

// Sin respuesta, o con un fallo del servidor, no se sabe si la escritura se guardó.
const getWriteError = (err, fallback) => {
  const status = err.response?.status;

  return !status || status >= 500 ? UNKNOWN_OUTCOME : err.response.data?.message || fallback;
};

export const useMatchWorkflow = (matchId) => {
  const [match, setMatch] = useState(null);
  const [workflow, setWorkflow] = useState(null);
  const [loading, setLoading] = useState(true);
  const [actionLoading, setActionLoading] = useState(false);
  // El workflow mostrado es anterior a la última escritura y no se pudo recargar.
  const [stale, setStale] = useState(false);
  const [error, setError] = useState(null);
  const [message, setMessage] = useState(null);
  const writing = useRef(false);

  const loadWorkflow = useCallback(async () => {
    const data = await matchesService.getWorkflow(matchId);
    setMatch(data?.match ?? null);
    setWorkflow(data?.workflow ?? null);
    setStale(false);
  }, [matchId]);

  const fetchWorkflow = useCallback(async () => {
    if (!matchId) {
      setLoading(false);
      return;
    }
    try {
      setLoading(true);
      setError(null);
      await loadWorkflow();
    } catch (err) {
      setError(err.response?.data?.message || err.message || LOAD_ERROR);
    } finally {
      setLoading(false);
    }
  }, [matchId, loadWorkflow]);

  // Una sola escritura a la vez y sin reintentos. Después se recarga siempre el
  // workflow: aceptada o rechazada, las acciones disponibles pueden haber cambiado.
  const write = async (request, successMessage, errorMessage) => {
    if (writing.current) {
      return false;
    }

    const isSessionCurrent = captureSession();
    writing.current = true;
    setActionLoading(true);
    setError(null);
    setMessage(null);

    let accepted = false;

    try {
      const response = await request();
      accepted = true;

      if (!isSessionCurrent()) return accepted;

      setMessage(response?.message ?? successMessage);
      if (response?.data?.match) {
        setMatch(response.data.match);
      }
    } catch (err) {
      if (!isSessionCurrent()) return accepted;

      setError(getWriteError(err, errorMessage));
    }

    try {
      await loadWorkflow();
    } catch {
      setStale(true);
    }

    writing.current = false;
    setActionLoading(false);

    return accepted;
  };

  const submitResult = (params) => write(
    () => matchesService.submitResult(matchId, params),
    'Resultado enviado correctamente.',
    'No se ha podido enviar el resultado.',
  );

  const confirmResult = (comment = null) => write(
    () => matchesService.confirmResult(matchId, comment),
    'Resultado confirmado correctamente.',
    'No se ha podido confirmar el resultado.',
  );

  const disputeResult = (params) => write(
    () => matchesService.disputeResult(matchId, params),
    'Discrepancia comunicada correctamente.',
    'No se ha podido comunicar la discrepancia.',
  );

  return {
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
  };
};

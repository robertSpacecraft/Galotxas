export const AUTH_SESSION_CLEARED_EVENT = 'galotxas:auth-session-cleared';
export const AUTH_MODE_HEADER = 'X-Galotxas-Auth-Mode';
export const AUTH_MODE_SESSION = 'session';
export const CSRF_HEADER = 'X-CSRF-TOKEN';
export const AUTH_CHANNEL_NAME = 'galotxas-auth';
export const AUTH_EVENT_SESSION_CHANGED = 'session-changed';
export const AUTH_EVENT_SESSION_ENDED = 'session-ended';
export const AUTH_SESSION_CHECK_EVENT = 'galotxas:auth-session-check';
export const SESSION_MISMATCH_MESSAGE = 'No se ha guardado nada porque tu sesión ha cambiado. Comprueba tu cuenta y vuelve a intentarlo.';
export const SESSION_CHANGED_MESSAGE = 'Se ha completado, pero tu sesión ha cambiado mientras tanto. Comprueba tu cuenta antes de continuar.';
export const INACTIVE_USER_AUTH_MESSAGE = 'El usuario está inactivo.';

// Claves del contrato Bearer anterior. Sólo se usan para borrar almacenamiento obsoleto.
const LEGACY_TOKEN_STORAGE_KEY = 'token';
const LEGACY_USER_STORAGE_KEY = 'user';

/** La sesión en la que empezó la operación ya no es la vigente. Su mensaje es para quien la hacía. */
export class SessionChangedError extends Error {
  constructor(message = SESSION_MISMATCH_MESSAGE) {
    super(message);
    this.name = 'SessionChangedError';
  }
}

const SAFE_METHODS = new Set(['get', 'head', 'options']);

// Estado de sesión sólo en memoria: ningún valor de este módulo se persiste.
let csrfToken = null;
let sessionExpected = false;
// Cada sesión de esta pestaña estrena objeto: volver a la misma cuenta es otra sesión.
let currentSession = {};

export const isSafeMethod = (method) => SAFE_METHODS.has(String(method || 'get').toLowerCase());

export const getCsrfToken = () => csrfToken;

export const setCsrfToken = (token) => {
  csrfToken = typeof token === 'string' && token !== '' ? token : null;
};

export const clearCsrfToken = () => {
  csrfToken = null;
};

export const isSessionExpected = () => sessionExpected;

export const setSessionExpected = (expected) => {
  sessionExpected = expected === true;
};

/**
 * Recuerda la sesión vigente al empezar una operación. La función devuelta dice si sigue
 * siéndolo: si no, la operación no puede modificar nada ni pedir nada más.
 */
export const captureSession = () => {
  const session = currentSession;

  return () => session === currentSession;
};

/** Termina la sesión de esta pestaña sin avisar a nadie: lo que tenga pendiente queda obsoleto. */
export const resetSessionState = () => {
  currentSession = {};
  clearCsrfToken();
  setSessionExpected(false);
};

// Un 419 no está aquí: dice que el token no es de la sesión de las cookies, no que esta haya acabado.
export const shouldInvalidateAuthSession = (error) => {
  const status = error?.response?.status;

  if (status === 401) {
    return true;
  }

  return status === 403
    && error?.response?.data?.message === INACTIVE_USER_AUTH_MESSAGE;
};

// --- Sincronización entre pestañas (sin credenciales ni datos personales) ---

const TAB_ID = (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function')
  ? crypto.randomUUID()
  : `tab-${Math.random().toString(36).slice(2)}`;

const openChannel = () => {
  if (typeof BroadcastChannel === 'undefined') {
    return null;
  }

  try {
    return new BroadcastChannel(AUTH_CHANNEL_NAME);
  } catch {
    return null;
  }
};

export const broadcastAuthEvent = (type) => {
  const channel = openChannel();

  try {
    channel?.postMessage({ type, source: TAB_ID });
  } catch {
    // Sincronización best-effort: la siguiente petición revelará el estado real.
  } finally {
    channel?.close();
  }
};

/** Escucha eventos de otras pestañas. Devuelve la función que cierra el canal. */
export const subscribeAuthEvents = (handler) => {
  const channel = openChannel();

  if (!channel) {
    return () => {};
  }

  channel.onmessage = (event) => {
    const message = event?.data;

    if (!message || message.source === TAB_ID) {
      return;
    }

    if (message.type === AUTH_EVENT_SESSION_CHANGED || message.type === AUTH_EVENT_SESSION_ENDED) {
      handler(message.type);
    }
  };

  return () => {
    channel.onmessage = null;
    channel.close();
  };
};

/** Pide a la app que pregunte al servidor de quién es la sesión. */
export const requestSessionCheck = () => {
  window.dispatchEvent(new CustomEvent(AUTH_SESSION_CHECK_EVENT));
};

/**
 * Cierra la sesión local por invalidación observada y avisa a la app. A las otras pestañas
 * solo les pide que comprueben la suya: pueden tener ya una posterior.
 */
export const clearAuthSession = (reason) => {
  resetSessionState();

  window.dispatchEvent(new CustomEvent(AUTH_SESSION_CLEARED_EVENT, {
    detail: { reason }
  }));
  broadcastAuthEvent(AUTH_EVENT_SESSION_CHANGED);
};

// --- Migración desde el contrato Bearer anterior ---

/**
 * Borra el almacenamiento local heredado cuando vuelve un navegador antiguo.
 * Nunca lee el valor, lo reutiliza ni lo transmite: sólo elimina las claves.
 * Tolera que localStorage no esté disponible.
 */
export const cleanupLegacyAuthStorage = () => {
  try {
    localStorage.removeItem(LEGACY_TOKEN_STORAGE_KEY);
    localStorage.removeItem(LEGACY_USER_STORAGE_KEY);
  } catch {
    // Sin almacenamiento accesible no queda nada que borrar.
  }
};

import axios from 'axios';
import {
    AUTH_MODE_HEADER,
    AUTH_MODE_SESSION,
    CSRF_HEADER,
    SESSION_MISMATCH_MESSAGE,
    captureSession,
    clearAuthSession,
    getCsrfToken,
    isSafeMethod,
    isSessionExpected,
    requestSessionCheck,
    setCsrfToken,
    shouldInvalidateAuthSession,
} from './authSession';
import { resolveApiBaseUrl } from './apiBaseUrl';

const sendRequest = axios.getAdapter(axios.defaults.adapter);

// La petición se prepara al pedirla, pero sale después: si quien la pide la cancela en ese
// mismo instante, no llega al servidor.
const sendUnlessCancelled = async (config) => {
    await Promise.resolve();

    if (config.signal?.aborted) {
        throw new axios.CanceledError(null, config);
    }

    return sendRequest(config);
};

const api = axios.create({
    adapter: sendUnlessCancelled,
    baseURL: resolveApiBaseUrl({
        configuredUrl: import.meta.env.VITE_API_BASE_URL,
        isDevelopment: import.meta.env.DEV,
    }),
    withCredentials: true,
    headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json'
    }
});

const usesSessionMode = (config) => config.sessionMode === true || isSessionExpected();

// Síncrono: la petición queda ligada a la sesión, y a su token, en el momento de pedirla.
api.interceptors.request.use(config => {
    config.isSessionCurrent = captureSession();

    if (usesSessionMode(config)) {
        config.headers.set(AUTH_MODE_HEADER, AUTH_MODE_SESSION);

        const csrfToken = getCsrfToken();
        if (csrfToken && !isSafeMethod(config.method)) {
            config.headers.set(CSRF_HEADER, csrfToken);
        }
    }

    return config;
}, null, { synchronous: true });

const assertSessionCurrent = (isSessionCurrent) => {
    if (!isSessionCurrent()) {
        throw new Error('La sesión ha cambiado durante la renovación CSRF.');
    }
};

let csrfRequest = null;

/**
 * Pide el token CSRF de la sesión de las cookies, sin guardarlo. Las llamadas simultáneas de
 * una misma sesión comparten la petición. Falla si la sesión cambia mientras tanto.
 */
export const requestSpaCsrfToken = () => {
    if (csrfRequest?.isSessionCurrent()) return csrfRequest.promise;

    const isSessionCurrent = captureSession();
    const request = { isSessionCurrent };

    request.promise = api.get('/auth/csrf', { sessionMode: true })
        .then((response) => {
            const token = response.data?.data?.csrf_token;

            if (typeof token !== 'string' || token === '') {
                throw new Error('Respuesta CSRF no válida.');
            }
            assertSessionCurrent(isSessionCurrent);

            return token;
        })
        .finally(() => {
            if (csrfRequest === request) csrfRequest = null;
        });
    csrfRequest = request;

    return request.promise;
};

/** Prepara un inicio de sesión o un registro, que aún no actúan en nombre de ninguna cuenta. */
export const refreshSpaCsrfToken = async () => {
    const isSessionCurrent = captureSession();
    const token = await requestSpaCsrfToken();

    // Entre la respuesta y este punto ha podido empezar otra sesión, con su propio token.
    assertSessionCurrent(isSessionCurrent);
    setCsrfToken(token);

    return token;
};

api.interceptors.response.use(
    response => response,
    error => {
        const { config, response } = error;
        const status = response?.status;
        const isMismatch = status === 419 && Boolean(config) && usesSessionMode(config);

        // Ninguna escritura rechazada se repite: las cookies pueden ser ya de otra cuenta.
        if (isMismatch) {
            response.data = { message: SESSION_MISMATCH_MESSAGE, data: null };
        }

        // La respuesta de una sesión anterior no dice nada de la vigente.
        if (isSessionExpected() && config?.isSessionCurrent?.()) {
            if (isMismatch) {
                requestSessionCheck();
            } else if (shouldInvalidateAuthSession(error)) {
                clearAuthSession(`http-${status}`);
            }
        }

        return Promise.reject(error);
    }
);

export default api;

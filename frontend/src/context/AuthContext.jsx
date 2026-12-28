import { useCallback, useState, useEffect, useRef } from 'react';
import api, { requestSpaCsrfToken } from '../api/client';
import { meService } from '../api/me';
import {
    AUTH_EVENT_SESSION_CHANGED,
    AUTH_EVENT_SESSION_ENDED,
    AUTH_SESSION_CHECK_EVENT,
    AUTH_SESSION_CLEARED_EVENT,
    SESSION_CHANGED_MESSAGE,
    SessionChangedError,
    broadcastAuthEvent,
    captureSession,
    cleanupLegacyAuthStorage,
    clearAuthSession,
    resetSessionState,
    setCsrfToken,
    setSessionExpected,
    shouldInvalidateAuthSession,
    subscribeAuthEvents,
} from '../api/authSession';
import { AuthContext } from './authContext';

const normalizeAuthUser = (rawData) => {
    const userData = rawData.user ? { ...rawData.user } : { ...rawData };

    if (rawData.player) {
        userData.player = rawData.player;
    }

    delete userData.token;
    delete userData.csrf_token;

    return userData;
};

export const AuthProvider = ({ children }) => {
    const [user, setUser] = useState(null);
    const [restoring, setRestoring] = useState(true);
    const [sessionRestoreFailed, setSessionRestoreFailed] = useState(false);

    // Cada sesión estrena objeto. Una operación solo puede cambiar el usuario si, al
    // responder, sigue vigente la sesión en la que empezó.
    const currentSession = useRef(null);
    const [shownSession, setShownSession] = useState(null);

    // También para el cliente HTTP: lo que la sesión anterior tenga pendiente queda obsoleto.
    const startSession = useCallback((nextUser, { restoring: isRestoring = false, csrfToken = null } = {}) => {
        const session = {
            userId: nextUser?.id ?? null,
            isAnonymous: !nextUser && !isRestoring,
            verification: null,
        };

        resetSessionState();
        setCsrfToken(csrfToken);
        setSessionExpected(Boolean(nextUser));
        currentSession.current = session;
        setShownSession(session);
        setUser(nextUser);
        setRestoring(isRestoring);
        setSessionRestoreFailed(false);

        return session;
    }, []);

    // Adopta el token CSRF vigente solo si es de la cuenta mostrada. El orden importa: entrar o
    // salir renueva el token, así que si /me, preguntado después, responde por la cuenta, el
    // token es suyo o ya no sirve. Al revés podría ser de otra que acabase de entrar.
    const verifySession = useCallback(() => {
        const session = currentSession.current;
        const verify = async () => {
            try {
                const csrfToken = await requestSpaCsrfToken();

                if (currentSession.current !== session) return;

                const response = await api.get('/me', { sessionMode: true });

                if (currentSession.current !== session) return;

                const verifiedUser = normalizeAuthUser(response.data.data);

                if ((verifiedUser.id ?? null) === session.userId) {
                    setCsrfToken(csrfToken);
                } else {
                    startSession(verifiedUser, { csrfToken });
                }
            } catch (error) {
                if (currentSession.current !== session) return;

                if (shouldInvalidateAuthSession(error)) {
                    clearAuthSession(`verify-http-${error.response.status}`);
                } else {
                    console.error('No se ha podido preparar la protección CSRF de la sesión.');
                }
            } finally {
                session.verification = null;
            }
        };

        session.verification ??= verify();

        return session.verification;
    }, [startSession]);

    // La verdad de la sesión es el servidor: /me decide quién es el usuario.
    const restoreSession = useCallback(async ({ reason } = {}) => {
        // La cuenta mostrada deja de estar acreditada: se retira antes de preguntar. Una
        // pestaña anónima no tiene nada que ocultar y no interrumpe lo que muestra.
        const wasAnonymous = currentSession.current?.isAnonymous === true;
        const session = startSession(null, { restoring: reason !== 'sync' || !wasAnonymous });

        try {
            const response = await api.get('/me', { sessionMode: true });

            if (currentSession.current !== session) return;

            const restoredUser = normalizeAuthUser(response.data.data);
            session.userId = restoredUser.id ?? null;
            session.isAnonymous = false;
            setSessionExpected(true);
            setUser(restoredUser);
            await verifySession();
        } catch (error) {
            if (currentSession.current !== session) return;

            if (shouldInvalidateAuthSession(error)) {
                session.isAnonymous = true;
            } else {
                session.isAnonymous = false;
                console.error('No se ha podido restaurar la sesión autenticada.');
                setSessionRestoreFailed(true);
            }
        } finally {
            if (currentSession.current === session) {
                setRestoring(false);
            }
        }
    }, [startSession, verifySession]);

    useEffect(() => {
        cleanupLegacyAuthStorage();
        void restoreSession();
    }, [restoreSession]);

    useEffect(() => {
        const handleSessionCleared = () => {
            startSession(null);
        };

        window.addEventListener(AUTH_SESSION_CLEARED_EVENT, handleSessionCleared);

        return () => {
            window.removeEventListener(AUTH_SESSION_CLEARED_EVENT, handleSessionCleared);
        };
    }, [startSession]);

    useEffect(() => {
        const handleSessionCheck = () => {
            void verifySession();
        };

        window.addEventListener(AUTH_SESSION_CHECK_EVENT, handleSessionCheck);

        return () => {
            window.removeEventListener(AUTH_SESSION_CHECK_EVENT, handleSessionCheck);
        };
    }, [verifySession]);

    // El aviso puede llegar cuando las cookies son ya de una sesión posterior a la cerrada:
    // la cuenta se retira y decide el servidor.
    useEffect(() => subscribeAuthEvents((type) => {
        const isAlreadyClosed = type === AUTH_EVENT_SESSION_ENDED && currentSession.current?.isAnonymous;

        if (!isAlreadyClosed) {
            void restoreSession({ reason: 'sync' });
        }
    }), [restoreSession]);

    // Entra o se registra. El token que lo prepara es de las cookies vigentes, quizá de otra
    // cuenta: solo sirve para esta petición y, si se rechaza, la cuenta mostrada conserva el suyo.
    const openSession = async (url, data) => {
        const session = currentSession.current;
        const csrfToken = await requestSpaCsrfToken();

        if (currentSession.current !== session) throw new SessionChangedError();

        const response = await api.post(url, data, { sessionMode: true, csrfToken });

        if (currentSession.current !== session) {
            // El servidor ha abierto la sesión, pero esta pestaña ya había empezado otra: solo él
            // sabe de quién son ahora las cookies.
            void restoreSession({ reason: 'sync' });
            broadcastAuthEvent(AUTH_EVENT_SESSION_CHANGED);

            throw new SessionChangedError(SESSION_CHANGED_MESSAGE);
        }

        const rawData = response.data.data;
        const userData = normalizeAuthUser(rawData);

        startSession(userData, { csrfToken: rawData.csrf_token });
        const isSessionCurrent = captureSession();
        broadcastAuthEvent(AUTH_EVENT_SESSION_CHANGED);

        return { user: userData, isSessionCurrent };
    };

    const login = async (email, password) => (
        (await openSession('/auth/session/login', { email, password })).user
    );

    /** `isSessionCurrent` dice si lo que se haga después sigue siendo de la cuenta registrada. */
    const register = (userDataInput) => openSession('/auth/session/register', userDataInput);

    const createPlayerProfile = async (playerData) => {
        const session = currentSession.current;
        const response = await api.post('/me/player-profile', playerData);
        const newPlayer = response.data.data;

        if (currentSession.current === session) {
            setUser((currentUser) => ({
                ...currentUser,
                player: newPlayer,
                profile_declaration_required: false,
            }));
        }

        return newPlayer;
    };

    const logout = useCallback(async () => {
        const session = currentSession.current;

        try {
            await api.post('/auth/session/logout', null, { sessionMode: true });
        } catch (error) {
            const status = error.response?.status;

            if (status === 419 && currentSession.current === session) {
                // No se ha cerrado nada. Puede haber caducado, ser de otra cuenta o seguir abierta.
                await verifySession();
            }

            // Con un 401, o con otra sesión ya vigente, la que se quería cerrar no existe.
            if (status !== 401 && currentSession.current === session) {
                // Sin confirmación del servidor no se afirma que la sesión se haya cerrado.
                console.error('No se ha podido cerrar la sesión en el servidor.');

                return false;
            }
        }

        if (currentSession.current === session) {
            startSession(null);
            broadcastAuthEvent(AUTH_EVENT_SESSION_ENDED);
        }

        return true;
    }, [startSession, verifySession]);

    const refreshUser = useCallback(async () => {
        const session = currentSession.current;

        try {
            const response = await api.get('/me');
            const rawData = response.data.data;
            const userData = normalizeAuthUser(rawData);

            if (currentSession.current !== session) {
                return null;
            }

            if ((userData.id ?? null) === session.userId) {
                setUser(userData);
            } else {
                // Sin aviso de otra pestaña, el servidor responde ya por otra cuenta.
                startSession(userData);
                void verifySession();
            }

            return userData;
        } catch (error) {
            const status = error.response?.status;

            if (currentSession.current !== session) {
                throw error;
            }

            if (shouldInvalidateAuthSession(error)) {
                clearAuthSession(`refresh-http-${status}`);
            } else {
                console.error('No se han podido actualizar los datos de la cuenta.');
            }

            throw error;
        }
    }, [startSession, verifySession]);

    const updatePlayerProfile = useCallback(async (playerData) => {
        const session = currentSession.current;
        const updatedPlayer = await meService.updatePlayerProfile(playerData);

        if (currentSession.current !== session) {
            return updatedPlayer;
        }

        setUser((currentUser) => currentUser
            ? { ...currentUser, player: updatedPlayer }
            : currentUser);
        await refreshUser();

        return updatedPlayer;
    }, [refreshUser]);

    // Llega al terminar una subida: solo vale para la sesión que la inició.
    const updateProfilePhoto = useCallback((profilePhoto) => {
        if (currentSession.current !== shownSession) return;

        setUser((currentUser) => currentUser && { ...currentUser, profile_photo: profilePhoto });
    }, [shownSession]);

    const forgotPassword = async (email) => {
        const response = await api.post('/auth/forgot-password', { email });
        return response.data;
    };

    const resetPassword = async (data) => {
        const session = currentSession.current;
        const response = await api.post('/auth/reset-password', data);

        // El servidor ya ha revocado todas las sesiones de la cuenta.
        if (currentSession.current === session) startSession(null);
        broadcastAuthEvent(AUTH_EVENT_SESSION_ENDED);

        return response.data;
    };

    // restoring | failed (servidor/red no alcanzable) | authenticated | anonymous (confirmado)
    let authStatus = user ? 'authenticated' : 'anonymous';
    if (restoring) {
        authStatus = 'restoring';
    } else if (!user && sessionRestoreFailed) {
        authStatus = 'failed';
    }

    const value = {
        user,
        authStatus,
        sessionRestoreFailed,
        retrySessionRestore: restoreSession,
        login,
        register,
        logout,
        createPlayerProfile,
        updatePlayerProfile,
        forgotPassword,
        resetPassword,
        refreshUser,
        updateProfilePhoto,
        isAuthenticated: !!user,
        isAdmin: user?.role === 'admin'
    };

    return (
        <AuthContext.Provider value={value}>
            {children}
        </AuthContext.Provider>
    );
};

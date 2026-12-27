import { useCallback, useState, useEffect, useRef } from 'react';
import api, { refreshSpaCsrfToken } from '../api/client';
import { meService } from '../api/me';
import {
    AUTH_EVENT_SESSION_CHANGED,
    AUTH_EVENT_SESSION_ENDED,
    AUTH_SESSION_CLEARED_EVENT,
    broadcastAuthEvent,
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

const establishSession = (rawData) => {
    setCsrfToken(rawData.csrf_token);
    setSessionExpected(true);
};

export const AuthProvider = ({ children }) => {
    const [user, setUser] = useState(null);
    const [restoring, setRestoring] = useState(true);
    const [sessionRestoreFailed, setSessionRestoreFailed] = useState(false);

    // Cada sesión estrena objeto. Una operación solo puede cambiar el usuario si, al
    // responder, sigue vigente la sesión en la que empezó.
    const currentSession = useRef(null);

    const startSession = useCallback((nextUser, { restoring: isRestoring = false } = {}) => {
        const session = {
            userId: nextUser?.id ?? null,
            isAnonymous: !nextUser && !isRestoring,
        };

        currentSession.current = session;
        setUser(nextUser);
        setRestoring(isRestoring);
        setSessionRestoreFailed(false);

        return session;
    }, []);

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
            setUser(restoredUser);
            setSessionExpected(true);

            try {
                await refreshSpaCsrfToken();
            } catch {
                console.error('No se ha podido preparar la protección CSRF de la sesión.');
            }
        } catch (error) {
            if (currentSession.current !== session) return;

            if (shouldInvalidateAuthSession(error)) {
                resetSessionState();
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
    }, [startSession]);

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

    useEffect(() => subscribeAuthEvents((type) => {
        if (type === AUTH_EVENT_SESSION_ENDED) {
            resetSessionState();
            startSession(null);
        } else if (type === AUTH_EVENT_SESSION_CHANGED) {
            void restoreSession({ reason: 'sync' });
        }
    }), [restoreSession, startSession]);

    const login = async (email, password) => {
        await refreshSpaCsrfToken();

        const response = await api.post('/auth/session/login', { email, password }, { sessionMode: true });
        const rawData = response.data.data;
        const userData = normalizeAuthUser(rawData);

        establishSession(rawData);
        startSession(userData);
        broadcastAuthEvent(AUTH_EVENT_SESSION_CHANGED);

        return userData;
    };

    const register = async (userDataInput) => {
        await refreshSpaCsrfToken();

        const response = await api.post('/auth/session/register', userDataInput, { sessionMode: true });
        const rawData = response.data.data;
        const userData = normalizeAuthUser(rawData);

        establishSession(rawData);
        startSession(userData);
        broadcastAuthEvent(AUTH_EVENT_SESSION_CHANGED);

        return userData;
    };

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
        try {
            await api.post('/auth/session/logout', null, { sessionMode: true });
        } catch (error) {
            const status = error.response?.status;

            if (status === 401 || status === 419) {
                // La sesión ya no existía en el servidor: el estado local pasa a anónimo.
            } else {
                // Sin confirmación del servidor no se afirma que la sesión se haya cerrado.
                console.error('No se ha podido cerrar la sesión en el servidor.');

                return false;
            }
        }

        resetSessionState();
        startSession(null);
        broadcastAuthEvent(AUTH_EVENT_SESSION_ENDED);

        return true;
    }, [startSession]);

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
    }, [startSession]);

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

    // Llega al terminar una subida: solo vale para la cuenta que la inició.
    const accountId = user?.id;
    const updateProfilePhoto = useCallback((profilePhoto) => {
        setUser((currentUser) => currentUser && currentUser.id === accountId
            ? { ...currentUser, profile_photo: profilePhoto }
            : currentUser);
    }, [accountId]);

    const forgotPassword = async (email) => {
        const response = await api.post('/auth/forgot-password', { email });
        return response.data;
    };

    const resetPassword = async (data) => {
        const response = await api.post('/auth/reset-password', data);

        // El servidor ya ha revocado todas las sesiones de la cuenta.
        resetSessionState();
        startSession(null);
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

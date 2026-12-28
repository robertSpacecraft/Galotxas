import { useState } from 'react';
import { useNavigate, Navigate, Link, useLocation } from 'react-router-dom';
import { SessionChangedError } from '../api/authSession';
import { useAuth } from '../hooks/useAuth';
import { AuthRestoreFeedback } from '../components/AuthRestoreFeedback/AuthRestoreFeedback';
import styles from './Login.module.css';

export default function Login() {
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(false);
    const navigate = useNavigate();
    const location = useLocation();
    const { login, isAuthenticated, authStatus, retrySessionRestore } = useAuth();

    if (authStatus === 'restoring' || authStatus === 'failed') {
        return (
            <div className={`page-container ${styles.loginContainer}`}>
                <AuthRestoreFeedback status={authStatus} onRetry={() => retrySessionRestore()} />
            </div>
        );
    }

    if (isAuthenticated) {
        return <Navigate to="/player" replace />;
    }

    const handleLogin = async (e) => {
        e.preventDefault();
        setError(null);
        setLoading(true);
        try {
            await login(email, password);
            const from = location.state?.from || '/player';
            navigate(from, { replace: true });
        } catch (err) {
            setError(err instanceof SessionChangedError
                ? err.message
                : err.response?.data?.message || 'Credenciales incorrectas o error de conexión');
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className={`page-container ${styles.loginContainer}`}>
            <h1 className={styles.title}>Acceso Jugadores</h1>

            {error && <div className={styles.error}>{error}</div>}

            <form onSubmit={handleLogin} className={styles.form}>
                <div className={styles.fieldGroup}>
                    <label htmlFor="login-email">Correo Electrónico</label>
                    <input
                        id="login-email"
                        type="email"
                        autoComplete="email"
                        value={email} onChange={e => setEmail(e.target.value)}
                        required
                        className={styles.input}
                        placeholder="tu@email.com"
                    />
                </div>
                <div className={styles.fieldGroup}>
                    <label htmlFor="login-password">Contraseña</label>
                    <input
                        id="login-password"
                        type="password"
                        autoComplete="current-password"
                        value={password} onChange={e => setPassword(e.target.value)}
                        required
                        className={styles.input}
                        placeholder="••••••••"
                    />
                </div>

                <button type="submit" disabled={loading} className={styles.submitBtn}>
                    {loading ? 'Accediendo...' : 'Iniciar Sesión'}
                </button>
            </form>

            <div className={styles.authLinks}>
                <Link to="/register" className={styles.link}>¿No tienes cuenta? Regístrate</Link>
                <Link to="/forgot-password" className={styles.link}>No puedo iniciar sesión</Link>
            </div>
        </div>
    );
}

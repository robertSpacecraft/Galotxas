import { useEffect, useRef, useState } from 'react';
import { PageMetadata } from '../../components/PublicLanding/PageMetadata';
import { LegalRenderer } from '../legal/LegalRenderer';
import { minorPublicIdentityNotice } from '../legal/formNoticeRepository';
import { publicIdentityService } from './publicIdentityService';
import styles from './PublicIdentityConfirmationPage.module.css';

const modeLabels = {
  alias: 'Alias deportivo',
  name_initial: 'Nombres de pila e inicial del primer apellido',
  anonymous: 'Identidad anónima',
};

// G0.5b-FIX2: render and initializers only read the fragment. A render that
// React discards (Suspense, StrictMode) must leave the URL untouched, or the
// committed render would no longer find the token.
const readTokenFromLocation = () => (
  new URLSearchParams(window.location.hash.slice(1)).get('token') ?? ''
);

const removeFragmentFromLocation = () => {
  if (!window.location.hash) return;
  window.history.replaceState(
    window.history.state,
    '',
    `${window.location.pathname}${window.location.search}`,
  );
};

export const PublicIdentityConfirmationPage = () => {
  // The token lives only in memory: never in storage, cookies, logs or query.
  const [initialToken] = useState(readTokenFromLocation);
  const token = useRef(initialToken);
  const decisionPending = useRef(false);
  const result = useRef(null);
  const [state, setState] = useState(() => ({
    status: initialToken.length < 40 ? 'invalid' : 'loading',
    data: null,
  }));

  useEffect(() => {
    // The mount is committed: drop the fragment before the lookup leaves.
    removeFragmentFromLocation();
    if (token.current.length < 40) return undefined;

    let current = true;
    const controller = new AbortController();
    publicIdentityService.lookup(token.current, { signal: controller.signal })
      .then((data) => {
        if (!current) return;
        const noticeMatches = data
          && minorPublicIdentityNotice
          && data.scope === minorPublicIdentityNotice.scope
          && data.notice_version === minorPublicIdentityNotice.version;
        setState({
          status: noticeMatches ? 'ready' : 'invalid',
          data: noticeMatches ? data : null,
        });
      })
      .catch((error) => {
        if (!current || error.name === 'CanceledError') return;
        setState({
          status: error.response?.status === 429 ? 'rate-limited' : 'invalid',
          data: null,
        });
      });

    return () => {
      current = false;
      controller.abort();
    };
  }, []);

  useEffect(() => {
    if (['confirmed', 'denied', 'invalid', 'rate-limited'].includes(state.status)) {
      result.current?.focus();
    }
  }, [state.status]);

  const decide = async (decision) => {
    if (state.status !== 'ready' || decisionPending.current) return;
    decisionPending.current = true;
    setState((current) => ({ ...current, status: 'submitting' }));
    try {
      await publicIdentityService[decision](token.current);
      token.current = '';
      setState({
        status: decision === 'confirm' ? 'confirmed' : 'denied',
        data: null,
      });
    } catch (error) {
      decisionPending.current = false;
      setState({
        status: error.response?.status === 429 ? 'rate-limited' : 'invalid',
        data: null,
      });
    }
  };

  return (
    <div className={styles.page}>
      <PageMetadata
        title="Decisión de identidad pública"
        description="Ruta temporal para registrar una decisión de identidad pública."
      />
      <section className={styles.card} aria-labelledby="identity-confirmation-title">
        <p className={styles.brand}>Club Galotxes Monòver</p>
        <h1 id="identity-confirmation-title">Identidad pública en competición</h1>

        {state.status === 'loading' ? (
          <p role="status" aria-live="polite">Comprobando el enlace…</p>
        ) : null}

        {state.status === 'ready' || state.status === 'submitting' ? (
          <>
            <p>
              Se ha solicitado el modo <strong>{modeLabels[state.data.mode]}</strong> para
              calendarios, partidos, resultados, clasificaciones, rankings e histórico de
              competición.{state.data.mode === 'name_initial' ? ' Esta modalidad autoriza los nombres de pila con la inicial del primer apellido y también el uso del alias deportivo que conste asociado al jugador mientras la autorización siga vigente.' : ''}
            </p>
            <p>
              La inscripción y la participación no dependen de esta decisión. Confirmar no
              publica automáticamente la identidad: el club debe completar su revisión antes
              de publicarla.
            </p>
            <aside
              className={styles.notice}
              aria-labelledby="public-identity-notice-title"
            >
              <h2 id="public-identity-notice-title">{minorPublicIdentityNotice.title}</h2>
              <LegalRenderer blocks={minorPublicIdentityNotice.blocks} />
              <p>
                Aviso {minorPublicIdentityNotice.id}, versión{' '}
                {minorPublicIdentityNotice.version}.
              </p>
            </aside>
            <div className={styles.actions}>
              <button
                type="button"
                className={styles.primaryButton}
                disabled={state.status === 'submitting'}
                onClick={() => decide('confirm')}
              >
                Confirmar autorización
              </button>
              <button
                type="button"
                className={styles.secondaryButton}
                disabled={state.status === 'submitting'}
                onClick={() => decide('deny')}
              >
                Rechazar y mantener “Participante”
              </button>
            </div>
            {state.status === 'submitting' ? (
              <p role="status" aria-live="polite">Registrando la decisión…</p>
            ) : null}
          </>
        ) : null}

        {state.status === 'confirmed' ? (
          <div ref={result} role="status" tabIndex="-1">
            <h2>Confirmación registrada</h2>
            <p>La identidad seguirá como “Participante” hasta que el club complete su revisión.</p>
          </div>
        ) : null}

        {state.status === 'denied' ? (
          <div ref={result} role="status" tabIndex="-1">
            <h2>Rechazo registrado</h2>
            <p>La identidad individual no se publicará y se mostrará “Participante”.</p>
          </div>
        ) : null}

        {state.status === 'invalid' ? (
          <div ref={result} role="alert" tabIndex="-1">
            <h2>Enlace no disponible</h2>
            <p>El enlace no es válido, ha caducado o ya fue utilizado.</p>
          </div>
        ) : null}

        {state.status === 'rate-limited' ? (
          <div ref={result} role="alert" tabIndex="-1">
            <h2>Demasiados intentos</h2>
            <p>Espera un momento antes de volver a intentarlo.</p>
          </div>
        ) : null}

        <p className={styles.privacyLink}>
          <a href="/legal/privacidad">Consultar la Política de privacidad</a>
        </p>
      </section>
    </div>
  );
};

export default PublicIdentityConfirmationPage;

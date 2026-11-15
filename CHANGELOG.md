# Changelog

Este archivo registra los cambios relevantes de Galotxas. La estructura sigue de forma simplificada [Keep a Changelog](https://keepachangelog.com/) y las versiones propuestas siguen SemVer.

## Unreleased

### Added

- **G0.3-B2.c2b Stage 2 — remediación M-1–M-5, sólo local:** errores de precondición visibles en Blade; errores técnicos de calendario sin exposición de SQL; GET/HEAD de integridad con 409 sin bucles; formularios reales Liga/Copa/conflicto probados; limpieza de memoria de tests restaura la suite oficial a 256 MB. Guards E6 diferidos expresamente, sin nuevos preflights ni cambios P1/P2/c3. Evidencia e inventario: `docs/38-result-revision-writers.md` y `docs/05-testing.md`.

- **G0.3-B2.c2b — etapa 2, sólo local:** revisiones transaccionales de resultados administrativos, reportes y cancelaciones por retirada; precondición administrativa obligatoria `gmrs1` coordinada en Blade/API/React (D1); calendario puro conserva autoría sin revisión deportiva (D2). Sin migración nueva, E6 de contenedores, P1/P2, c3 ni activación remota. Pendiente de auditoría independiente de implementación. Contrato: `docs/38-result-revision-writers.md`.

- **G0.3-B2.c2b — etapa 1 CREATE-only, sólo local:** tabla vacía de revisiones de resultado con cadena y causalidad SQL, ejecutor/journal independientes y adaptación de harnesses históricos. Sin writers, guards E6, backfill ni despliegue; c2 permanece intacto. Contrato, verificación y límites: `docs/37-result-revision-persistence.md` y `docs/05-testing.md`.

- **SECURITY-2026-10 — REMEDIACIÓN DE SEGURIDAD PHP/LARAVEL Y ENDURECIMIENTO DEL BACKEND (CLOSED / PASS CON RIESGO RESIDUAL DOCUMENTADO):** Tras el incidente de seguridad comunicado por Railway en octubre de 2026, se realizó una auditoría específica del runtime PHP, dependencias Composer, autenticación administrativa, permisos Docker e infraestructura. Se aplicaron cinco correcciones: (1) desactivación de `session.upload_progress.enabled` manteniendo `file_uploads=On`; (2) actualización de Laravel y Symfony HttpFoundation; (3) actualización de CommonMark, Flysystem y Symfony YAML, con `composer audit --locked` sin avisos; (4) limitación del login administrativo a cinco intentos por minuto por correo normalizado e IP, con respuesta HTTP 429; y (5) restricción de permisos de escritura del usuario `laravel` a `storage` y `bootstrap/cache`, protegiendo el código de aplicación. La suite completa del backend superó **2.189 pruebas y 20.565 aserciones** mediante Docker/MariaDB, además de `composer validate --strict` y las comprobaciones de Git. Los cinco commits funcionales (`b708c14`, `6a4ec9a`, `90e554b`, `ba1ec5a`, `08f09b7`) se integraron en `develop` mediante `064840b` y se promovieron a `main` mediante `e1caf4a`. Staging y Producción completaron despliegues Railway `SUCCESS` y validación funcional. Producción confirmó PHP-FPM 8.2.35, `session.upload_progress.enabled=Off`, subidas habilitadas y funcionamiento correcto de web, imágenes, clasificaciones y autenticación. El backup productivo del 26/10/2026 finalizó correctamente, sin que ello constituya una prueba de restauración. Las credenciales S3 fueron regeneradas tras el incidente; la rotación de los restantes secretos potencialmente expuestos se aplaza expresamente hasta diciembre de 2026 por decisión del responsable, priorizando la continuidad del campeonato y aceptando temporalmente el riesgo residual. No se introdujeron migraciones ni cambios de esquema. **Remediación técnica CLOSED / PASS; rotación de credenciales y ensayo de restauración pendientes de seguimiento.**

- **5.7-J J4 — RETIRADA CONTROLADA DE BEARER LEGACY / 5.7-J CLOSED / PASS:** Secuencia: informe de uso de PAT de sólo lectura (`auth:legacy-pat-report`, `ee6331f`) → gate de emisión (`RequireLegacyBearerIssuance`) y gate de aceptación (`RejectLegacyBearer`, antes de Sanctum) con invariante de `deploy:check` (`4f81553`) → migración de dependencias de primera parte, E2E de Copa a sesión SPA y eliminación de `test_api.js` (`59a4cac`) → rollout controlado en staging y producción (`true/true` → `false/true` → `false/false`) → purga segura (`auth:purge-legacy-pats`, dry-run por defecto, confirmación exacta, sólo `App\Models\User`, `5a72a60`) → defaults fail-closed `false/false`, ejemplos de entorno y limpieza de `localStorage` sólo de borrado, sin leer ni transmitir el token (`bfeac1f`). Estado final de staging y producción: `SPA_SESSION_AUTH_ENABLED=true`, `LEGACY_BEARER_ISSUANCE_ENABLED=false`, `LEGACY_BEARER_ACCEPTANCE_ENABLED=false`; 0 PAT de usuario tras la purga (staging: 12 eliminados; producción: 63 eliminados). Despliegue final `bfeac1f0959cf395a17ae5b9f95e89b24cfa0574` en Railway/Vercel de staging y producción, con `deploy:check` y smoke SPA PASS. Sin migración de esquema; `HasApiTokens`, `personal_access_tokens` y las rutas legacy permanecen como infraestructura de compatibilidad explícita (ADR-061). Backend completo 2187 passed / 20529 aserciones; Vitest completo 815 passed / 5 failed (fallos previos conocidos del compilador de Knowledge) y E2E completo no verde por fallos previos ajenos (J4.4: 57 passed / 5 failed / 19 not run). Las entradas históricas J1/J2/J3 describen el estado vigente en su momento. **5.7-J CLOSED / PASS; NEXT 5.7-G.**
- **5.7-J J3 — MIGRACIÓN DE REACT A SESIÓN POR COOKIE HTTPONLY (CLOSED / PASS EN PRODUCCIÓN):** Commit `526cf7f369eabbc11e0c1b4cbbbda6ca8fec98c4` (`feat(auth): migrate SPA to cookie sessions`), desplegado y aceptado manualmente en staging sin incidencias (navegación pública anónima, login por sesión SPA, recarga Ctrl+F5, zona protegida, mutación con CSRF, inscripción de Escuela autenticada y anónima, logout y rechazo posterior de la ruta protegida, registro con perfil y recarga, y restablecimiento de contraseña con nuevo login); J3 queda CLOSED / PASS: Producción — rollout y aceptación manual PASS, sin incidencias. Commit final `f7408d56c5f03b497dfe8179a06da846f0ad6655` (`docs(auth): record J3 staging acceptance`), que contiene el commit funcional `526cf7f369eabbc11e0c1b4cbbbda6ca8fec98c4`. Secuencia: (1) el backend J2 (`84f8b5099d3603eb69096c4293e463b4f71e72ef`) se promovió antes de forma independiente; (2) variables `SPA_SESSION_COOKIE=galotxas-spa-session` y `SPA_SESSION_AUTH_ENABLED=false`; (3) frontend Bearer anterior verificado; (4) `SPA_SESSION_AUTH_ENABLED=true`; (5) contrato SPA verificado: `GET /api/v1/auth/csrf` 200, `Access-Control-Allow-Origin: https://galotxesmonover.es` exacto, `Access-Control-Allow-Credentials: true`, cookie `galotxas-spa-session` `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, sin `Domain` (host-only), `Max-Age=7200` y `csrf_token` devuelto; (6) frontend Bearer verificado de nuevo con el flag activo; (7) promoción de J3; (8) Railway producción SUCCESS y (9) Vercel producción READY sobre `f7408d56c5f03b497dfe8179a06da846f0ad6655`; (10) smoke manual real: navegación pública, login por sesión SPA, estado autenticado tras Ctrl+F5, zona protegida, mutación reversible autenticada, `localStorage.token` y `localStorage.user` ausentes, logout, `/player` rechaza el acceso anónimo y redirige a login, y nuevo login correcto. `SCHOOL_ENROLLMENT_ENABLED` sigue en `false` en producción, por lo que no se realizó ninguna mutación de inscripción de Escuela allí (intencionado; el comportamiento autenticado y anónimo ya se aceptó en staging). J4 (corte y limpieza de PAT legacy) es la siguiente subfase pendiente; 5.7-J permanece ACTIVE. React deja de guardar y enviar el Bearer: usa la cookie de sesión SPA HttpOnly (`credentials: include`), la cabecera `X-Galotxas-Auth-Mode: session`, `/auth/session/login|register|logout` y `/me` como verdad del servidor. El token CSRF de `/auth/csrf` vive sólo en memoria y se envía como `X-CSRF-TOKEN` en las peticiones mutantes; un primer `419` refresca el CSRF una vez (compartido entre peticiones concurrentes) y reintenta una vez, y un segundo `419` invalida la sesión local sin bucles. El estado de restauración tiene cuatro valores (`restoring`, `anonymous`, `authenticated`, `failed`): el contenido público se pinta al instante y sólo `ProtectedRoute`, el área de cuenta del Navbar y Login esperan; un fallo de red o 5xx de `/me` ofrece reintento y no se trata como anónimo confirmado. Un logout sin confirmación del servidor conserva la sesión y muestra un error accesible. `BroadcastChannel` `galotxas-auth` sincroniza pestañas sin transportar credenciales ni datos personales. Un token Bearer heredado en `localStorage` se retira una vez, se revoca con un `/auth/logout` best-effort y nunca se restaura ni se canjea por sesión. En backend, `POST /school/enrollments` incorpora el marcador `SpaSessionWhenClaimed`: sin cabecera de modo sigue siendo público, sin estado y compatible con Bearer; con la cabecera nunca se degrada a anónimo (`403` con el flag apagado, `401` sin sesión autenticada). La infraestructura E2E pasa a SPA session activada, driver `database`, red compartida del runner en `127.0.0.1` y healthcheck `/up`. `legal/cookies.md` (LEG-003) sube a 1.1.0 y se regenera la proyección legal. Producción ejecuta J3 con `SPA_SESSION_AUTH_ENABLED=true` y sesión SPA por cookie; J4 (corte y limpieza de PAT legacy) sigue pendiente. Sin migración. ADR-060; evidencia en `docs/05-testing.md`.
- **5.7-J J2 — BACKEND DE SESIÓN SPA DE DOBLE MODO (CLOSED / PASS EN STAGING; OFF POR DEFECTO):** Capacidad de backend desactivada por defecto (`SPA_SESSION_AUTH_ENABLED=false`) que añade `GET /api/v1/auth/csrf` y `POST /api/v1/auth/session/login|register|logout`. Entra en modo sesión sólo con la cabecera `X-Galotxas-Auth-Mode: session`, flag activo, `Origin` exactamente igual a `FRONTEND_URL` y sin `Authorization`; usa una cookie propia (`galotxas-spa-session`) host-only, HttpOnly, Secure fuera de local, SameSite=Lax y aislada de la de Blade, con CSRF devuelto por JSON (`X-CSRF-TOKEN`) y sin emitir personal access tokens. Los clientes Bearer y el tráfico público no cambian ni exigen CSRF; CORS sólo admite credenciales con el flag activo, siempre con origen exacto; `deploy:check` valida la configuración. El logout legacy invocado desde una sesión responde 409. Sin migración. En el momento de este cierre React seguía con Bearer; la migración es J3 (entrada superior). Evidencia: ver `docs/05-testing.md`. ADR-059.
- **5.7-J J1 — REVOCACIÓN DE CREDENCIALES (CLOSED / PASS):** Fundación de revocación para J1. Un restablecimiento de contraseña exitoso, un cambio de contraseña por un administrador o la desactivación de una cuenta (active=false) revocan ahora de forma inmediata todos los personal access tokens (Sanctum) y todas las sesiones duraderas de base de datos del usuario afectado. La reactivación no restaura las credenciales revocadas. El middleware `EnsureUserIsActive` opera como ruta defensiva de revocación total, no únicamente del token actual. El logout normal de la API mantiene deliberadamente la semántica de revocar sólo el token actual y siguen permitidas múltiples sesiones activas por usuario. La expiración de tokens se abordará más adelante dentro de 5.7-J, y la migración a arquitectura de sesiones para SPA (J2) queda como "NEXT" y no se ha implementado. Si el administrador cambia su propia contraseña o se desactiva a sí mismo, su sesión Blade termina explícitamente y debe iniciar sesión de nuevo. Evidencia: 31 tests/213 aserciones (focal) y 17 clases/221 tests/2265 aserciones (regresión backend) pasaron localmente. A la espera de aceptación en staging/producción. 5.7-J permanece ACTIVE.
- **5.7-F — OCUPACIÓN GLOBAL Y PLANIFICACIÓN DE LIGA/COPA (CLOSED / PASS):** F1–F5 implementan ocupación física global con garantía DB, metadatos explícitos de pista/edad, Liga atómica por campeonato y Copa en los dos viernes reservados. Regresión local PASS (2047 tests / 19457 aserciones / 159,86 s) y aceptación sintética de staging preservadas. Producción completó F2 → F3 → clasificación humana/remediación autorizada → regeneración → preflight final → F1 bajo congelación continua de writers; auditoría de 69 rondas/311 partidos sin colisiones y probe DB revertido rechazado con 1062 sin cambios. Mantenimiento levantado y aceptación humana PASS, con el resultado real reintroducido por el workflow normal. 5.7-J pasa a ACTIVE / NEXT con su gate de seguridad pendiente. Commits y evidencia detallada en `05-testing.md`; procedimiento seguro en el runbook.
- **5.7-E — INTEGRIDAD DE CATEGORYENTRY (CLOSED / PASS):** Una entrada referencia exactamente un jugador o un equipo, coherente con su tipo, y cada identidad aparece como máximo una vez por categoría con independencia de `status`. `CategoryEntryService` concentra la escritura bajo el guard `PARTICIPANTS` y el orden de locks canónico: XOR y tipo, duplicados, modalidad del campeonato, inscripción `approved`, y para equipos, misma categoría y dos jugadores distintos delantero y zaguero. `POST /api/v1/admin/categories/{category}/entries` conserva ruta y respuesta, valida con `StoreCategoryEntryRequest`, devuelve `422` controlado —también ante carreras detectadas por la base de datos— sin SQL, mantiene el `409` de resultados oficiales y crea siempre entradas `approved`. En individuales, la inscripción sólo reutiliza una entrada previa exactamente coherente y `approved`; cualquier otra entrada existente aborta la inscripción con un error controlado, sin promoverla, sustituirla ni duplicarla, y revierte la inscripción recién creada. Las altas y bajas de inscripción de dobles usan el mismo guard y locks, y no puede retirarse la inscripción de un jugador que pertenece a un equipo de la categoría. Cambiar el `type` de un campeonato se rechaza mientras existan inscripciones, entradas o equipos, sin convertir ni borrar datos. La migración forward-only `2026_09_24_000000_enforce_category_entry_identity_integrity` aborta con diagnóstico antes de cualquier cambio si hay datos heredados incoherentes y añade en un único `ALTER` el `CHECK` `category_entries_identity_check` y los `UNIQUE` `category_entries_category_player_unique` y `category_entries_category_team_unique`; MariaDB 11.4.10 aceptó el `CHECK` sobre columnas con claves foráneas `ON DELETE CASCADE` y sustituye el índice implícito de `category_id` por el `UNIQUE` compuesto. No cambian las acciones `ON DELETE`, `status`, React ni los contratos públicos. La revisión humana está completada. Evidencia: la suite backend completa posterior a la revisión 1 terminó en PASS; staging y producción ejecutaron preflights read-only P0-P21 en PASS con todos los probes de inconsistencia en 0 (11 entradas en staging, 78 en producción, todas `player` y `approved`). Las migraciones remotas se aplicaron con éxito y conservaron intacto el número de filas. Staging superó aceptación humana; producción desplegó y validó índices, autorizándose el cierre. Deuda de seguimiento: la regla funcional de inscripción vigente —un jugador no puede estar asignado a dos categorías del mismo campeonato— se comprueba sólo en la aplicación y su serialización concurrente entre las categorías del campeonato sigue sin resolverse. Ver ADR-057.
- **MINOR-PUBLIC-IDENTITY-DIRECT-1 (CLOSED / PASS):** Los commits funcional `6fc2ed1` y documental `4d56b61` validan operativamente la autorización administrativa de la identidad pública verificable de menores (modos `alias` o `name_initial`), solicitada de forma directa desde la ficha de un jugador menor preexistente. Requiere la confirmación por correo del representante bajo un aviso versionado exacto, y para edades de 14–17 años se registra administrativamente la conformidad informada del menor antes de su aprobación final. La proyección pública es fail-closed y revocable. El correo privado identifica al menor registrado omitiendo su DOB, DNI, IDs internos o alias. La entrega real de correo en staging se completó exitosamente tras configurar el mailer desde `array` a `resend`. En producción, el código está desplegado y los flags de autorización y notificación han sido activados. La gate de identidad privada en contextos autenticados sigue abierta.
- **CATEGORY-COMPETITION-PDF-VISUAL-1 (CLOSED / PASS):** El commit `97706d186f4946f280e2760c7d4f413b71b8b741` aplica el refinamiento visual de la exportación live de categoría en PDF 6.F.3D.1 (no snapshots de entrega). Mejora la agrupación visual de jornadas y fases deportivas conservando la estricta paginación de una única página A4. Las celdas de partidos sin resultado quedan en blanco para facilitar la anotación manual en papel, mientras los estados explícitos aplazado o cancelado se mantienen visibles. Superó la regresión focal y completa del backend antes del commit, con aceptación humana en staging y despliegue productivo. No requiere migración.
- **PROFILE-SELF-SERVICE-1 (CLOSED / PASS):** En los commits `8c10b853318c217664dd1fbee8a0fe2c8d8c5a57`, `ceac94aa39b6017bfc11981a525881bc3efa4212`, `2aca545c07d3d5bef7166771e6782660ff7ec3f1` y `ba9e6859dd923fe94b8fed6d50894431c49d87ae`, se añade el perfil editable self-service y la integridad de sus campos. Se refuerza la unicidad nullable del apodo (nickname) y el control de colisiones tras normalización. Se implementa la integridad de la fecha de nacimiento (DOB) con protección fail-closed en torno a menores conocidos y a la evidencia de autorizaciones preexistentes, así como el guardado de declaraciones versionadas. Todo ha sido aceptado en staging, desplegado en producción y las migraciones productivas requeridas han sido completadas.
- **5.7-C — HARDENING DE LA API DE REPROGRAMACIONES (CLOSED / PASS):** El commit funcional `2df9da1263fa4b12e98a4f15b1a761d607046f3d` (`fix(api): endurecer reprogramaciones de partidos`) endurece los tres endpoints autenticados de reprogramación sin cambiar su dominio. Añade `SubmitMatchRescheduleRequest` y `ConfirmMatchRescheduleRequest`, fecha estricta `Y-m-d` entre `1000-01-01` y `today()->addYearsNoOverflow(2)`, hora `H:i`, pista existente, comentario opcional de hasta 2.000 caracteres y mensajes explícitos en castellano; las fechas históricas válidas siguen admitidas. El workflow y la confirmación usan `ParticipantMatchResource`, mientras `MatchRescheduleRequestResource` queda contraído a `side`, fecha propuesta, estado, comentario y pista `{id, name}`, sin IDs técnicos, timestamps, usuario, jugador, email ni trazabilidad del actor; también se retiraron eager loads innecesarios. Se alinea `can_submit=true`, `can_confirm=false` y `blocked_reason=null` para que el autor actualice su propuesta `submitted` mientras no exista una rival, sin reabrir solicitudes validadas. El limiter `match.reschedules` comparte diez intentos/minuto por usuario/IP entre ambos `POST`, conserva cabeceras estándar y envelope `429`, y no afecta al `GET`. Se preservan perfiles y lados singles/doubles, locks y transacciones, unicidad partido/lado, bloqueo de compañero, confirmación rival, colisión exacta dentro del mismo campeonato, recheck de ocupación y `OfficialResultMutationGuard`, sin estados nuevos. Evidencia: focal final post-Pint 44 tests/443 aserciones, `ApiRateLimitingTest` 7/57, `OfficialResultMutationGuardTest` 27/87, regresión dirigida 116/1.091 y suite backend completa 1.764/17.946 en MariaDB aislada (134,14 s), todo PASS; la dirigida y la completa precedieron a una corrección exclusivamente estilística de imports/tipo en un test nuevo y no se atribuye una suite completa posterior. También pasaron `php -l` sobre diez PHP, Pint focal, `git diff --check`, `git diff --cached --check` y auditoría humana exacta; no se limpió la deuda Pint global. Railway staging desplegó el SHA exacto con SUCCESS, arranque/readiness, caches, healthcheck y HTTP `200`; el usuario lo aceptó y autorizó la promoción, pero no se ejecutó ni se atribuye un walkthrough manual paso a paso de la API. `main` recibió el commit por fast-forward sin merge commit. Railway producción desplegó el mismo SHA con SUCCESS, build/push, caches de rutas y Blade, PHP-FPM ready, `/up` y HTTP `200`; su evidencia es sólo despliegue/readiness/salud, sin smoke funcional de reprogramación ni datos fabricados. No hubo migración, cambio frontend/React, contrato público de resultados ni cambio de los Resources de partido administrativo o de participante; 5.7-F conserva la ocupación física compartida/concurrencia, 5.7-D la UI React y la identidad privada/de menores su gate separada. El siguiente bloque canónico es **5.7-E — Integridad de `CategoryEntry`**.
- **5.7-B — PRIVACIDAD DEL RECURSO DE PARTIDOS DE PARTICIPANTE (CLOSED / PASS):** El commit funcional `1a628f2120e911daaea6f36bbc9003471c600271` (`fix(api): minimizar recursos de partidos de participante`) sustituye el `MatchResource` amplio por `ParticipantMatchResource` en `GET /api/v1/me/matches` y en los partidos de `GET /api/v1/me/calendar`, con allowlists exactas. Ambas respuestas dejan de incluir `result_reports`, comentarios y email del reportante, `submitted_by`/`validated_by` y sus objetos de usuario, claves foráneas internas, timestamps y metadatos editoriales exclusivos del Resource heredado. La consulta de participante ya no carga `resultReports.user`, `resultReports.player.user`, `submittedBy` ni `validatedBy`, y `pending-actions` carga por sí solo `resultReports`. Un tanteo almacenado en un partido `submitted` —estado que la administración puede producir— queda oculto hasta que el partido está `validated`; los tanteos validados siguen visibles. La visibilidad pública de los resultados validados no cambia, y el `MatchResource` y el `MatchResultReportResource` administrativos, `PublicMatchResource` y las reprogramaciones —propiedad posterior de 5.7-C— permanecieron sin cambios en aquel cierre. La evidencia automatizada fue `ParticipantMatchPrivacyTest` con 10 tests y 155 aserciones tras un endurecimiento final exclusivamente de tests (10 y 152 antes de él), regresión backend dirigida de 115 tests y 1.269 aserciones, suite backend oficial de 1.719 tests y 17.482 aserciones sobre MariaDB aislada y 21 tests frontend dirigidos, todos en PASS, además de `php -l`, Pint afectado y `git diff --check`. Las ejecuciones dirigida y completa son anteriores a ese endurecimiento final y la suite completa no se repitió por tratarse de un cambio sólo de tests. Staging desplegó el SHA exacto con healthcheck correcto y la aceptación humana fue PASS. Producción desplegó el mismo SHA con estado SUCCESS, arranque correcto y salud HTTP `200`, pero carece de datos de competición representativos: su evidencia es exclusivamente de despliegue y salud, no un smoke funcional, y no se fabricaron datos. No hubo migración, cambio de configuración ni cambio de código React. La gate de producto/privacidad sobre la identidad privada de participantes y de menores en contextos autenticados permanece abierta y fuera de este bloque. 5.7 permanece abierto; en aquel cierre el siguiente bloque canónico era 5.7-C y su cierre actual queda registrado en la entrada superior.
* **Actualización de textos legales públicos:** se actualizan el Aviso Legal a la versión `1.1.0` y la Política de Privacidad a la versión `1.2.0` con los textos revisados vigentes desde el 19/09/2026. Se regenera la proyección legal consumida por el frontend y se adaptan las pruebas a la nueva estructura documental. La Política de Cookies y los avisos específicos de formularios permanecen sin cambios. Validación en PASS mediante `legal:build`, `legal:check`, 21 tests unitarios dirigidos y 6 E2E legales ejecutados con el runner Docker oficial.
- **5.7-A — VALIDACIÓN ESTRICTA DE FECHA EN ADMINISTRACIÓN DE PARTIDOS (CLOSED / PASS):** Los commits funcionales `1436c1d671b91640e8d78b03874aac8257b43e70` y `bc37983664220c7ddb2c43e69bb3954d14f9137f` validan `scheduled_date` antes de construir Carbon con una fecha real y canónica `Y-m-d`, mínimo técnico `1000-01-01` y máximo funcional dinámico `today() + 2` años naturales sin desbordamiento. Los formularios repetidos de Liga y Copa reflejan esos límites y muestran dinámicamente un aviso no bloqueante para fechas anteriores a `today() - 5` años; las fechas históricas válidas siguen admitiéndose y los errores de fecha usan mensajes explícitos en castellano. La regresión final fue 14 tests/132 aserciones focales, 54/286 dirigidos y 1.709/17.331 en la suite backend oficial sobre MariaDB aislada, además de checks de sintaxis, Pint afectado y diff en PASS. La aceptación manual completa de staging fue PASS y el código fue promovido a `main`. Producción no dispone de datos de competición representativos para repetir el smoke manual dependiente de partidos; por decisión humana no se fabricaron datos ni se atribuye esa comprobación no realizada. No hubo migración, cambio de API pública, React, reprogramaciones ni refactor del controlador. 5.7 permanece abierto; en aquel cierre el siguiente bloque canónico era 5.7-B y su cierre actual queda registrado en la entrada superior.
- **P1.D.3 / P1.D — CIERRE OPERACIONAL RESPONSIVE (CLOSED / STAGING PASS):** Tras readiness audit, descubrimiento read-only y confirmación explícita del freeze de writers, staging ejecutó exactamente un canary APPLY autorizado sobre `news#1` (`--domain=news --after-id=0 --limit=1`). El run `cf2a56f9-6af0-400d-8af6-55304aa2544b` terminó `completed`, outcome `success` y exit 0, con un item publicado, cuatro variantes y un manifest creados; el journal posterior quedó en runs/items/objects/events `1/1/5/0`, Barrier V2 `clear`, sin ambigüedad ni cleanup, y el dry-run reclasificó la referencia como `responsive_ok`. La reconciliación posterior fue read-only y no mutó journal o storage; mantenimiento se conservó hasta terminar los checks y la imagen recibió aceptación visual humana tras restaurar staging. El canary acredita sólo el camino normal bajo el freeze auditado: no es un backfill completo, no implementa forward reconciliation, cleanup, ausencia confirmada o `--resume`, y no habilita mutación automática. No hubo retry, cleanup, reconciliación mutante, APPLY o mutación de datos en producción; una migración productiva futura requiere autorización e inventario/freeze/gates nuevos y no bloquea el cierre de P1.D. El siguiente bloque canónico es 5.7 — Hardening P1/P2 vigente.
- **6.C — PORTADAS OPCIONALES DE COMPETICIÓN (CLOSED / PASS):** Los commits funcionales `744b10eb98cf13098f1e68706b372fe52526a866` y `97d11a52acc9aa5143d706d2acae9c0af4c8d4f8` incorporan una portada propia, opcional e independiente para cada Temporada, Campeonato y Categoría. Backend y Blade reutilizan la multimedia privada persistente con perfil `banner`, lifecycle con compensación y cleanup posterior al commit, preview administrativo autorizado y rutas públicas estables; la API sólo expone `image: { "url": "..." }` o `null`, nunca keys ni referencias de storage. React presenta las portadas en `/competicion`, tarjetas y detalle de Campeonatos y resumen de Categoría, con layout estable, carga diferida por defecto y ocultación fail-soft; Clasificación, Calendario y resultados, y Copa quedan fuera y no existe herencia entre niveles. 6.C.1 acreditó 820 tests/6.698 aserciones de backend y 127/1.337 focales; 6.C.2, 708/708 tests frontend y 76/76 focales, además de lint, build, checks acotados y aceptación humana local, staging y producción. Producción aceptó el comportamiento disponible, aunque su dataset real no permite recorrer todos los escenarios dependientes de datos; no se declara E2E global ni se reabre la mejora P1 separada de variantes responsive, compresión y entrega.
- **6.F.3D.1 — EXPORTACIÓN PDF DE COMPETICIÓN POR CATEGORÍA (CLOSED / PASS):** El commit funcional `903eefce4d573f2447a0891dde914bf2a43ff6a9` añade al detalle administrativo de categoría una descarga directa con el estado `live` completo de Liga y Copa en un PDF binario A4 portrait de exactamente una página. El builder proyecta identidad pública sin PII y sólo publica tanteos `validated` coherentes; el renderer Dompdf 3.1.6 prueba los presets `standard`, `compact` y `dense`, cuenta páginas y falla cerrado ante overflow sin recortar partidos o nombres ni persistir el documento. La validación acreditó 14 tests/106 aserciones focales, 177/1.384 dirigidos y 689/5.266 de backend sobre MariaDB, fixture 10 participantes/45 Liga/4 Copa, inspección independiente A4, benchmark dentro de gates y aceptación humana local, staging y producción. La exportación es operativa y actual: no consume snapshots oficiales ni constituye un certificado histórico. El refinamiento visual fue cerrado posteriormente por CATEGORY-COMPETITION-PDF-VISUAL-1 en el commit `97706d1`.
- **6.F.3D — OFICIALIZACIÓN Y REAPERTURA DE LIGA (CLOSED / PASS):** El commit funcional `04231bd1368c10303476efd4b76f4edddf1bb437` incorpora un lifecycle service-only y fail-closed para convertir una Liga completa en evidencia oficial reproducible: readiness estructural y deportiva, cálculo compartido con el ranking vivo, snapshot versionado de clasificación y partidos, identidad pública minimizada a fecha de oficialización, actor y motivo de reapertura preservados, y digest SHA-256 canónico `league-source-v1`. La secuencia `v1 official → v1 reopened → v2 official` conserva intacta cada versión y usa el mutex común por `Category`; un oficial vigente de Copa puede coexistir con la oficialización o reapertura de Liga, pero sigue protegiendo los writers dependientes. La validación obtuvo 126 tests/1.067 aserciones dirigidos, 675/5.160 de backend y siete carreras E2E sobre MariaDB real, además de lifecycle humano local y aceptación técnica y humana en staging y producción. No hubo migración ni se añadieron controller, request, route, Blade, API o React: la administración queda para 6.F.3F y el contrato público para 6.F.3G. Los entornos remotos no ejecutaron lifecycle ni acreditaron delta PRE/POST: staging conservó dos muestras POST iguales y producción, sin dataset deportivo, conservó también dos muestras POST iguales; no se fabricaron datos. Pint del diff fue PASS, mientras las 23 incidencias globales preexistentes y los dos avisos `npm audit` del frontend permanecen como deuda independiente.
- **6.F.3C — LOCKING COMÚN Y PROTECCIÓN DE MUTACIONES (CLOSED / PASS):** El commit funcional `82d5c35b3c1b20fe6595c4d25f775298b765a154` introduce un mutex común por categoría y ordena de forma determinista los locks de `Category`, resultados oficiales vigentes —Liga antes que Copa—, rondas, partidos, entradas y equipos dentro de una misma transacción. Los mutation guards bloquean resultado o estructura de Liga ante un oficial vigente de Liga o Copa, las mutaciones decisivas de Copa ante un oficial vigente de Copa y cualquier cambio de participantes ante cualquiera de las dos partes; el tercer puesto queda fuera de v1 y una clasificación estructural ambigua falla de forma cerrada. Los borrados protegidos combinan precheck de dominio con `RESTRICT`, sin bypass administrativo ni force-delete. Blade devuelve un mensaje comprensible y la API administrativa un `409` con `{ "message": "...", "data": null }`, mientras los estados administrativos, visibilidad y metadatos no deportivos continúan independientes. La validación obtuvo 39 tests/218 aserciones focales, 168/1.265 dirigidos y 641/4.844 de backend, Pint del diff, `php -l` y `git diff --check`, además de aceptación automática y humana local, en staging y en producción. No hubo migración nueva ni se añadieron servicios de oficialización/reapertura, UI o endpoint público. Producción está desplegada y conserva las nueve tablas deportivas implicadas a cero; no se fabricaron datos para reproducir el bloqueo condicionado y esta limitación no impide el cierre.
- **6.F.3B — PERSISTENCIA/VERSIONADO DE RESULTADOS OFICIALES (CLOSED / PASS):** `CategoryOfficialResult` persiste por categoría y parte (`league` o `cup`) versiones con lifecycle `official`/`reopened`, historial inmutable y un único resultado vigente por categoría y parte mediante `current_slot` generado e índice único. Cada versión congela sus partidos y, según corresponda, la clasificación completa de Liga o exclusivamente el campeón de Copa; las proyecciones de identidad separan el nombre histórico interno del nombre público y excluyen datos personales sensibles. Las referencias de origen actúan como evidencia sin dependencia destructiva, la categoría queda protegida por `RESTRICT`, los actores pueden desaparecer con `SET NULL` conservando sus nombres snapshot y sólo los hijos técnicos dependen por `CASCADE` de su versión. La migración fail-closed no hace backfill, preserva cualquier tabla preexistente y sólo limpia tablas marcadas que haya empezado a crear en la misma ejecución. El commit funcional `bf698708712a6682fa4a7faf6b8ce22defa1fd98` superó 28 tests/173 aserciones del dominio, 4/92 de migración, 129/1.245 dirigidos y 613/4.755 de backend, además de Pint, `php -l` y `git diff --check`; staging y producción completaron backup/restore, migración manual única, verificación de esquema, smoke y aceptación humana con backfill cero. En aquel cierre aún no existían servicios de oficialización/reapertura, mutation guards, cálculo de digest, administración, endpoint API ni presentación React; 6.F.3C incorporó posteriormente los guards, como registra la entrada superior.
- **6.F.3A — CICLO DE VIDA DE TEMPORADA ACTIVA ÚNICA (CLOSED / PASS):** `SeasonStatus` queda alineado con `planned`, `active`, `finished` y `cancelled`, y el default histórico `pending` pasa a `planned`. Backend y MariaDB admiten cero o una temporada activa y rechazan dos o más: `SeasonService` unifica las escrituras Blade/API, mientras la columna generada `active_slot = IF(status = 'active', 1, NULL)` y el índice único `seasons_one_active_unique` aportan la defensa final y traducen el conflicto a validación de dominio. Los estados `finished` y `cancelled` de temporada o campeonato siguen siendo operativos y no equivalen a un resultado oficial. El commit funcional `dc517f1635817ad63c60dd9ab8e0e1b493ff1624` superó 36 tests y 260 aserciones dirigidas, la suite backend de 585 tests y 4.582 aserciones, Pint acotado, `php -l` y `git diff --check`; staging y producción completaron backup/restore, migración manual, smoke y aceptación humana. Producción conserva su dataset real de cero temporadas, por lo que allí no se fabricaron datos para probar una segunda activa. En aquel cierre, el siguiente microbloque era **6.F.3B — Persistencia/versionado de resultados oficiales**; su cierre actual queda registrado en la entrada superior.
- **6.F.2 — JERARQUÍA DE `/competicion` (CLOSED / PASS):** `/competicion` prioriza visualmente todas las temporadas `active`, muestra sus campeonatos directamente, separa las `planned` y limita el histórico compacto a tres `finished` con enlaces a `/torneos?season_id={id}`. `/torneos` continúa como explorador/archivo compatible y sincroniza `season_id` con la URL sin descartar parámetros ajenos. El commit funcional `1cf5e687e482b31c7bfedd3e6f97ae2e87c2ccd4` superó 93 archivos y 676 tests frontend, ESLint, build Vite, smoke público 19/19, staging con datos y aceptación humana, y producción `READY`. La regresión E2E global observada en ese ciclo fue 67/68: el único fallo, un dropdown Blade del CMS administrativo que intercepta `Crear bloque`, es independiente y continúa abierto. Producción no contiene todavía temporadas, campeonatos ni rankings; el smoke dependiente de datos queda diferido hasta disponer de dataset deportivo real, sin que esta limitación conocida reabra 6.F.2.
- **P1-UX-MIPANEL-NAV-MOBILE (CLOSED / PASS):** Mi Panel sustituye la fila con scroll horizontal oculto por cinco pestañas siempre visibles: 2+2+1 hasta 480 px, 3+2 entre 481–900 px y una fila desde 901 px cuando cabe. El patrón accesible incorpora `tablist`/`tab`/`tabpanel`, relaciones ARIA, `roving tabindex`, foco visible y activación manual por teclado sin disparar lazy loading al mover el foco. El commit `09dc4b51f2eecd8155f31b1bbd3e8d880af285a7` superó Dashboard 5/5, E2E focalizado 1/1, 93 archivos y 680 tests frontend, ESLint, build y smoke Chromium en staging y producción. Las APIs privadas se interceptaron y no se ejercitaron mutaciones reales de formularios, foto o datos, por diseño no destructivo; la limitación del smoke no constituye un defecto conocido. En aquel cierre, el siguiente bloque oficial era 6.F.3 — dominio de resultados oficiales.
- **6.A — AGRUPACIÓN CMS DEL ADMIN (CLOSED / PASS):** El menú Blade agrupa ahora `Páginas` y `Navegación` bajo el desplegable `CMS`, sin añadir una ruta al padre ni cambiar las rutas o comportamientos existentes. Las dos familias conservan estados activos accesibles mediante `aria-expanded` y `aria-current="page"`; `AdminCmsMenuTest` incorpora su cobertura de regresión. La suite backend segura pasó con 571 tests y 4.524 assertions, y la validación humana fue PASS en local, staging y producción. No se añadieron modelos, controladores, API, dominio ni migraciones; el siguiente bloque oficial es 6.F.
- **6.B — HERO FOTOGRÁFICO DE HOME (CLOSED / PASS):** Home integra fotografía responsive mediante variantes WebP optimizadas para desktop y mobile, conserva el tratamiento azul en CSS, el H1 `Galotxes en Monóvar` y sus CTA funcionales. Se retiraron los PNG y el componente `Hero` legado huérfanos. El bloque superó validación automática y aceptación humana local, staging `READY` con aceptación humana desktop/mobile y despliegue y smoke productivos; 6.B queda cerrado y el siguiente bloque oficial es 6.A.
- **RECONCILIACIÓN DOCUMENTAL POST-MVP DE GATES Y PLAN:** Se cierran a nivel arquitectónico, sin implementar funcionalidad, las gates de i18n React castellano/valenciano y del sistema visual Liquid Glass con Light/Dark/System. Castellano (`es`) continúa como fuente y URL sin prefijo; valenciano (`ca-valencia`) usará `/va/` y slugs compartidos inicialmente. `/admin` permanece Blade, en castellano y fuera de i18n, Liquid Glass y dark mode. ADR-046/ADR-047, gobernanza, pipeline Knowledge, navegación y estilo frontend conservan estas decisiones. El plan definitivo post-MVP fija 6.B Hero fotográfico de Home como primer bloque —comenzando por auditar el asset, su enlace/renderizado y su idoneidad antes de seleccionar la imagen con el usuario— y 6.A agrupación CMS como segundo; Liquid Glass se aislará en `feature/liquid-glass` y exigirá piloto y aceptación humana. Este cambio es exclusivamente documental.
- **CIERRE DOCUMENTAL POST-RELEASE DE 7G.7 Y DEL MVP:** La autorización humana expresa fue concedida, 7G.7 queda PASS/CERRADO y Fase 7G y el MVP quedan CERRADOS/PUBLICADOS. La release estable [`v0.1.0`](https://github.com/robertSpacecraft/Galotxas/releases/tag/v0.1.0) existe y su tag anotado remoto apunta exclusivamente a `30a22844697e403d699926c2a5a0193f78a5bc71`. El hash `0b78552612231a9bfd450e96bf258f66c3192586` se mantiene como evidencia técnica histórica de 7G.3, no como hash de release. Esta reconciliación documental es posterior a la publicación y no forma parte del contenido etiquetado como `v0.1.0`.
- **EVIDENCIA PRODUCTIVA FINAL:** Producción permanece `live` + `indexing=true`; el fix SEO está desplegado, el sitemap ofrece 53 URLs y Search Console lo registra como correcto con 53 URLs descubiertas, sin afirmar que todas estén indexadas. Home está indexada, las URLs públicas seleccionadas superaron la prueba en vivo y `/login` conserva `noindex,nofollow`. PageSpeed obtuvo 96/100/100/100 en móvil y 100/100/100/100 en escritorio; `SportsClub` obtuvo 0 errores y 0 warnings. El reset real mediante Resend, el backup cifrado DB+media posterior al contenido y el smoke productivo 7G.6 finalizaron con PASS. Vercel producción despliega `main`, Vercel staging despliega `develop` y Railway backend despliega `main`; los filtros de build evitan previews cruzadas. El push documental `30a228...` quedó correctamente `SKIPPED` en Railway al no modificar `backend/**`.
- **EXCEPCIÓN Y CONTINUIDAD POST-MVP:** El rollback rehearsal remoto de 7G.3 NO FUE EJECUTADO y conserva su excepción humana histórica; no se reclasifica como PASS. Las prioridades P1/P2 permanecen como trabajo post-MVP y no bloquean la release publicada.
- **CIERRE DE 7G.3 (PASS CON EXCEPCIÓN HUMANA DOCUMENTADA) Y ENTRADA A 7G.4:** Se cierra formalmente el gate 7G.3 tras completar las validaciones pendientes y registrar la decisión humana final. El hash candidato exacto fijado y validado es `0b78552612231a9bfd450e96bf258f66c3192586`. El ensayo de rollback (rollback rehearsal) remoto **NO FUE EJECUTADO** por decisión humana explícita del operador único, asumiendo el riesgo residual para la primera publicación al no haber artefactos web reales previos en producción y basándose en la compatibilidad auditada con 7G.2 y mecanismos fallback identificados. Esta excepción no autoriza rollbacks de BD automáticos y la estrategia DB sigue siendo forward-only. Validaciones finales superadas: Backend (566 tests / 4.350 assertions, PHP lint 0 errores), Composer (strict y audit PASS), Backup tests (9/9) y Docker build, Frontend (`npm ci`, 660 tests Vitest, ESLint y audit PASS), Legal/Knowledge/SEO (PASS, noindex), `deploy:check`/`build` (PASS), y E2E aislado (68/68 Chromium). P1 documentado no bloqueante: Pint detectó 28 incidencias históricas de formato. La publicación `initial` + `noindex` avanza al siguiente gate: 7G.4 (GO PRODUCCIÓN explícito / CLOSED).
- **OPERACIÓN Y CONTROL SOURCE BACKUP 7G.3:** Se valida la operatividad productiva del automatismo de backup y se cierra el P0 de control de source/autodeploy mediante una política deliberadamente manual para la primera publicación. Se configuró el usuario dedicado `galotxas_backup` en MariaDB con mínimos privilegios. El P0 de autodeploy se resuelve desactivando el autodeploy de GitHub en `backend-production` (conectado a `main`) y manteniendo `backup-production` source-less (sin integración a GitHub), desplegado exitosamente vía `railway up` manual desde un árbol limpio de `develop`. Esta política exige acción humana explícita para cada despliegue. En la infraestructura de backup, se validó el servicio con secretos, retención, cron UTC y alertas. Se ejecutó exitosamente el modo `check` y el primer backup productivo supervisado, creando el snapshot `b7225bfc` sobre un esquema pre-migraciones, cuya integridad fue ratificada (SHA256 PASS) en restauración. El gate 7G.3 cerró con excepción documentada del rollback rehearsal; el hash técnico de ese gate fue validado. El P0 de ownership ha sido resuelto documentando una política formal de mantenedor único, asumiendo explícitamente el bus factor 1 como riesgo y estableciendo la congelación de despliegues y operaciones privilegiadas ante indisponibilidad (sin suplente interno ni escalado ficticio; el soporte de proveedor no sustituye el ownership).
- **OAUTH Y BACKUP 7G.3 (DRIVE.FILE):** Se reconcilia el subbloque OAuth/Google Drive para backups automáticos (`fix(ops): limitar backups a Google Drive drive.file`). La App `Galotxas Backup` se pasa a 'En producción' (tipo External). Se utiliza exclusivamente el scope restringido `drive.file`. El repositorio remoto canónico cambia a `galotxes-backup-drivefile/production`, ya que el scope limitado impide leer el repositorio antiguo (`galotxes-backup/production`), el cual queda preservado intacto con su snapshot `7G.3-pre-migration`. El script `backend/backup/backup.sh` impone `scope = drive.file` sin fallback.
- **AUTOMATIZACIÓN DE BACKUP 7G.3 PREPARADA:** Se añade imagen efímera independiente con cliente MariaDB 11.4, rclone y restic; limpieza garantizada, modo `check` y retención agrupada.
- **AUDITORÍA PREPARATORIA 7G.3:** Se superó el drill manual de recuperación de producción. Se constató la infraestructura backend en Railway y se corrigió operativamente la `APP_KEY`. Se preparó y acreditó la infraestructura externa y credenciales para el correo productivo con Resend, difiriendo el test de entrega real al smoke post-despliegue (validado exitosamente a posteriori en 7G.6). El P0 de ownership fue cerrado aprobando la política de mantenedor único y bus factor 1. El proyecto Vercel productivo `galotxas` está inerte. El gate 7G.3 cerró con excepción.
- **COPA STAGING PASS:** Aceptación humana completa y exitosa del flujo y visualización de Copa en el entorno de staging. Se documentan dos mejoras UX de Copa como P1 post-MVP (no bloqueantes). Queda pendiente la regresión global final 7G.2.

- **REGRESIÓN GLOBAL 7G.2 (PASS / CERRADO):** Se ha completado la regresión global sobre el candidato `e2b299cfd7e6d9fa1d59d15d09d177605bcb35ba` en Vercel Staging y Railway Staging. Los hallazgos previos (falso positivo `P0-STAGING-NEWS-DETAIL`, vulnerabilidades npm, contrato `/sitemap.xml` SPA fallback) están cerrados. La suite completa de backend, frontend y recorridos E2E fue superada exitosamente con 0 bloqueos P0/P1 y cobertura SEO, accessibility y legal validada. La evidencia de Railway que devolvía `Unauthorized` también ha sido cerrada tras verificación externa read-only de despliegue exitoso (commit `dfa5f34`). El gate 7G.2 se considera PASS formalmente. El siguiente paso técnico es 7G.3. La Fase 7G.4 NO está iniciada y Producción continúa sin desplegar.

- **RESTORE DRILL 7G.1D:** PASS técnico obtenido en el restore lógico aislado de la MariaDB de staging. Se valida el uso de un dump lógico (con checksum SHA-256) restaurado sobre una base de datos efímera y comprobado estructuralmente, obteniendo un RTO de pared de 5 minutos 27 segundos. Se cierra el P0 de recuperación MariaDB para el entorno de staging sin modificar infraestructura ni usar snapshots nativos. Producción y media se mantienen como gates productivos pendientes.

- **CORRECCIÓN FORWARD-ONLY 7G.1C:** Se verifica operativamente en el workspace que Railway Hobby restringe los backups nativos y PITR al plan Pro (`maxBackupsCount = 0`). La documentación se corrige para desestimar cualquier expectativa de "snapshot nativo" predeploy. La estrategia vigente se apoya en dumps lógicos portables con compresión, cifrado, checksum, copia externa y prueba de restore aislado; Media (Buckets) se gestiona de manera completamente independiente con su propio inventario y copia externa. Esta corrección no muta entornos ni dependencias.

- Fase 7G.1C reconcilia el P0 de backup/restore con la documentación oficial
  vigente de Railway: snapshots manuales y programados de volumen disponibles
  sin restricción Hobby publicada, backup pre-Image Auto Update específico de
  Pro, restore staged en el mismo project/environment y límites/coste actuales.
- Se documenta la arquitectura recuperable MariaDB/bucket/Git, una estrategia
  de snapshot nativo + dump lógico cifrado fuera del proyecto + copia
  independiente de media, el gate predeploy, RPO/RTO propuestos y rollback por
  superficie. No se creó backup ni se ejecutó restore; el P0 permanece abierto
  hasta el drill lógico aislado y el rollback rehearsal.

- Fase 7G.1B integra el transport oficial de Resend para Laravel 12, prepara
  producción con `resend` y staging seguro con `array`, endurece el preflight
  y hace no enumerable el fallo de entrega con invalidación del token y log
  saneado. La validación extrema a extremo en staging se ha cerrado operativamente
  con éxito tras comprobar entrega, flujo de reset y limpieza en log.
  El baseline seguro staging quedó restaurado y el P0 de correo queda pendiente
  de llave y smoke test productivo.

- Fase 7G.1A audita extremo a extremo el reset de contraseña y el runtime de
  correo, confirma el bloqueo SMTP de Railway Hobby y selecciona Resend por
  API HTTPS, con Postmark como alternativa. Se documentan contrato de
  variables, cambios y gates pendientes sin integrar proveedor, instalar
  dependencias, cargar secrets, tocar entornos ni cerrar el P0.

- Se prepara documentalmente Fase 7G mediante
  `MVP-FINAL-GATE-READINESS-1`: baseline reconciliado, vigencia de evidencias,
  matriz staging/producción, flags, restricciones de proveedor, checklist de
  regresión 7F.2, Go/No-Go y gates 7G.1–7G.7. No se acepta Copa, no se ejecuta
  la regresión global ni se inicia producción, migraciones, flags, tag o
  release; 7G permanece abierta.

- Fase 7F.2F incorpora `CmsNavigationItem` con slot DB/PHP único `club`,
  constraint página/slot, activación privada por defecto, relación cascade y
  administración Blade separada; las cuatro fachadas estructurales Club son
  slugs reservados y no existe URL manual ni editor libre de menú.
- Se publica `GET /api/v1/cms-navigation` con allowlist cerrada, URL derivada y
  filtro de placement activo más `CmsPage` efectivamente publicada. React
  valida fail-closed y añade los hijos al final de Club sin mutar la navegación
  protegida; Home, footer, Cuenta y demás ramas permanecen intactos.
- La cobertura 7F.2F incluye constraints, permisos, payloads manipulados,
  publicación y N+1; contrato/servicio/hook/composición/Navbar; y E2E temporal
  Blade→API→React con 320 px, teclado, ciclo editorial y cleanup. ADR-045 y el
  checklist documentan la decisión. Migración aplicada y flujo completo aceptado
  manualmente en staging, cerrando 7F.2F.
- Se documenta como mejora futura (P1) el borrado/retirada administrativa de
  páginas CMS con política de integridad, referencias, bloques, navegación y
  seguridad (soft delete vs hard delete). No invalida 7F.2F porque el placement
  puede eliminarse y la página retirarse.

- Se cierra localmente el gap preproducción de Copa: la caracterización confirma
  persistencia correcta por admin, reportes coincidentes y conflictos; la única
  incoherencia reproducida, tanteos con estado incompatible descartados en
  silencio, pasa a rechazarse mediante validación común a Liga y Copa.
- Semifinal, Final y tercer puesto usan `phase=cup` y stages explícitos; la
  generación valida exactamente dos semifinales validadas sin empate, conserva
  ganadores/perdedores, nace sin programación y sigue siendo idempotente.
- El schedule público existente añade fase, stage y `winner_entry` allowlisted,
  orden estable y tanteos sólo de partidos validados. React incorpora la ruta diferida
  `/categories/{id}/cup`, navegación contextual de cuatro vistas y un cuadro
  accesible y responsive con pendientes y campeón derivado exclusivamente del
  ganador backend. `Calendario y resultados` queda reservado a Liga.
- El frontend selecciona Copa únicamente mediante `type=cup`, `phase=cup` y un
  stage admitido, sin inferir datos legados por nombre u orden. La clasificación
  de categoría y Mi Panel excluyen Copa; campeonato, temporada e histórico
  incluyen partidos de Copa validados con el reparto común y sin bonus.
- La implementación de Copa queda validada localmente y pendiente de aceptación
  en staging; la regresión refinada completa 557 tests backend con 4.314
  aserciones, 659 frontend y 68 E2E, sin anunciar todavía su cierre productivo.

- Fase 7F.2E implementa Noticias como dominio editorial dedicado: modelo y
  migración `news_articles`, administración Blade, borrador/programación,
  publicación efectiva, slug histórico, soft delete y ADR-044, sin reutilizar
  CMS ni reinterpretar `/contenidos/prensa-media`.
- Las portadas reutilizan el núcleo multimedia privado con perfil
  `news_cover`, confirmación administrativa de derechos, lifecycle con
  compensación/cleanup y serving estable: local vía Nginx `internal`, S3 vía
  redirect público temporal; keys, procedencia y derechos no salen por API.
- Se publican `GET /api/v1/news`, detalle e imagen por slug, con paginación de
  12 y Resources cerrados; React añade `/noticias`, `/noticias/:slug` y el
  enlace estructural Noticias en Navbar, sin feed Home, footer ni adelantar
  7F.2F.
- El índice entra en el sitemap estático y el detalle aplica canonical, Open
  Graph article y JSON-LD tras validar la respuesta. Los slugs runtime quedan
  fuera del sitemap MVP como deuda P1, así como metadata client-side y SSR
  dinámico. La fase pasa 526 tests backend, 601 frontend y 66 E2E.
- Se promueve 7F.2E a staging; un 500 inicial evidenció la tabla `news_articles`
  ausente al no ejecutarse migraciones automáticamente en el deploy.
- Se aplica explícitamente `migrate --force` con éxito y se acepta manualmente
  en staging todo el flujo técnico/funcional de Noticias, cerrando 7F.2E.
  Este cierre dio paso a 7F.2F (Navegación CMS administrable).
- Se acepta en staging el flujo funcional de Sponsor (Fase 7F.2C); migración, alta administrativa, almacenamiento real, render público y desactivar/reactivar confirmados. Se validaron manualmente los gates secundarios diferidos (redeploy, borrado físico de imagen, programación temporal excluyente y accesibilidad responsive 320 px). 7F.2C queda completamente aceptada y cerrada.
- 7F.2D aceptada completamente en staging y cerrada.
- Se documentan como mejoras futuras (post-MVP) los patrocinios contextuales (campeonatos y pistas) y el perfil público deportivo opcional de jugador. Ninguna altera 7F.2E (Noticias) ni 7F.2F (Menú CMS).

- Fase 7F.2D implementa en `develop` la foto privada de `User` sin migración:
  lifecycle transaccional, cleanup post-commit, keys `avatars/` estrictas,
  API `/me` autenticada, serving local/S3 privado y rate limit de mutaciones.
- Mi Panel permite previsualizar, subir, sustituir y eliminar la foto mediante
  descarga Bearer como blob, object URLs revocables y fallback de iniciales.
  La foto no se publica ni amplía el consentimiento de identidad deportiva;
  7F.2D permanece abierta hasta su aceptación manual en staging.
- Nginx conserva el origen CORS exacto ya autorizado por Laravel durante la
  entrega `X-Accel-Redirect`, sin abrir el recurso privado a otros orígenes.

- Fase 7F.2C implementa en `develop` patrocinadores/colaboradores administrables:
  `Sponsor`, CRUD Blade, ventanas efectivas, lifecycle privado, API allowlisted,
  serving estable local/S3 y rejilla React inmediatamente antes del footer.
  No crea plataforma publicitaria, tracking, cookies, CTA, placement o carousel;
  el bloque permanece abierto hasta la aceptación manual de staging.
- La regresión de Colaboradores cubre dominio, permisos, validación, fallos y
  cleanup multimedia, contrato/serving público, estados React y un E2E real de
  dos logos, orden, reemplazo, 320 px y borrado sobre volumen efímero aislado.
- Se cierra la Fase 7F.2B tras validar la infraestructura multimedia persistente S3-compatible en staging, verificando el probe, limpieza y persistencia real tras redeploy; la producción multimedia sigue sin configurarse y el siguiente bloque oficial es 7F.2C Banners.
- Fase 7F.2B.1 incorpora el núcleo multimedia local sin consumidores: discos
  privados `media_local`/`media_s3`, configuración `MEDIA_DISK`, adaptador
  Flysystem S3, normalización JPEG/PNG/WebP con GD/EXIF, keys UUID, servicio de
  storage y probe con cleanup.
- Docker de test y Railway quedan preparados con JPEG/PNG/WebP y límites
  Nginx/PHP de 12M/10M/12M. La cobertura añade 22 tests dirigidos y la suite
  backend pasa 459 pruebas; no existe bucket, secret, endpoint o integración
  de feature; en ese subbloque 7F.2B continuaba abierta.
- Fase 7F.1 prepara, sin desplegar, los contratos separados de staging y
  producción para Vercel, Railway y MariaDB: dominio/API canónicos, plantillas
  de entorno sin secretos, CORS exacto, proxy, headers prudentes, liveness
  mínima, preflights frontend/backend y bootstrap administrativo seguro.
- Se incorporan artefactos reproducibles de Vercel y Railway sin migraciones
  en startup, más el runbook de DB forward-only, CMS manual, DonDominio sin
  password, DNS/MX, backup/restore, rollback, mantenimiento, observabilidad,
  smoke y activación gradual. ADR-041 fija la separación física de entornos.
- La validación de 7F.1 pasa 431 tests backend, 493 frontend y 63 E2E, además de
  lint, Pint, sintaxis, caches, builds temporales, SEO, Legal, Knowledge y
  hashes. En aquel cierre técnico, 7F, 7G, Fase 7 y MVP permanecían abiertos;
  no hubo deploy ni activación en ese bloque.
- Fase 7E incorpora apertura fail-closed de Escuela centralizada en Laravel con
  estados `open`, `closed` y `unavailable`, flag productiva desactivada por
  defecto y gate de configuración completa. Presentación y proceso pasan a
  `SchoolProgram`; el agregado público deja de exponer teléfono y correo.
- `NOTICE-SCHOOL-ENROLLMENT` 1.0.0 versiona la primera capa independiente de
  identidad pública. Las inscripciones añaden trazabilidad administrativa,
  vencimiento, holds, anonimización y purga manual idempotente conforme a los
  plazos publicados, sin scheduler ni correo productivo.
- La operación se valida con 421 tests backend, 484 frontend y 63 E2E, además
  de lint, Pint, sintaxis, Legal, Knowledge, SEO, hashes y build temporal. 7E
  quedó cerrada técnicamente sin datos inventados ni activación; en aquel
  momento 7F, 7G, Fase 7 y MVP permanecían abiertos.
- Fase 7D.3 incorpora inventario y clasificación de rutas, metadata y canonical
  centralizados, aliases institucionales `noindex`, Open Graph prudente,
  JSON-LD confirmado de Home y `seo:check` sin dependencias nuevas.
- Vite genera `robots.txt` y un sitemap determinista de 52 URLs sólo bajo una
  URL HTTPS y activación explícita; el default bloquea rastreo y omite sitemap.
  Foco y announcer SPA, reduced motion y 61 escenarios responsive/E2E completan
  el cierre técnico de 7D. En ese momento, Fase 7, MVP, dominio y despliegue
  permanecían abiertos.
- Fase 7D.2C2B incorpora `NOTICE-CONTACT-FORM` 1.0.0, primera capa visible,
  consentimiento no premarcado y trazable, configuración fail-closed y
  proyecciones legales deterministas sin crear una cuarta página pública.
- `ContactRequest` añade estados de notificación, historial mínimo, reintento
  manual limitado, From/Reply-To controlados, cierre, retención de 12 meses,
  holds, anonimización y purga idempotente del HMAC a 30 días. ADR-038 fija que
  la persistencia acredita recepción y el correo es auxiliar.
- Blade incorpora filtros y operación completa de las solicitudes; React
  conserva siempre el CMS y sólo muestra aviso/formulario si API y artefacto
  coinciden. Los defaults productivos siguen desactivados, sin proveedor,
  secretos, despliegue, scheduler o backups configurados. 7D.2 queda cerrada;
  el cierre posterior de 7D se registra en la entrada de 7D.3.
- Fase 7D.2C2A incorpora autorización versionada, verificable y revocable de
  identidad pública de menores para `public_competition_identity`, con estados
  explícitos, modos `alias|name_initial|anonymous`, tokens hash de un uso,
  confirmación de representante, conformidad 14–17, revisión e historial Blade.
- Escuela integra la decisión opcional sin condicionar la inscripción; la
  vinculación con `Player` usa nacimiento sólo como compatibilidad, exige
  selección y confirmación administrativa explícitas, conserva correcciones en
  el historial y bloquea cambios de sujeto tras confirmar evidencia; toda la
  superficie pública de Competición conserva `Participante` salvo autorización
  efectiva. El correo y los flags productivos continúan desactivados.
- React retira el token del fragmento durante su captura y antes de cualquier
  petición remota, sin almacenamiento, logs, repetición tras recarga ni
  reexposición al volver atrás. 7D.2C2B mantiene su alcance aprobado de Contacto
  y correo operativo; las imágenes quedan en un frente posterior independiente.
- `legal/notices/public-identity-minors.md` y sus proyecciones de formulario
  amplían el pipeline sin crear una cuarta página legal; ADR-037 y el documento
  23 registran dominio, privacidad, retención, E2E y gates restantes.
- Fase 7D.2C1 crea `legal/` como fuente pública versionada, un compilador
  build-time fail-closed independiente de Knowledge, la proyección legal
  determinista, tres rutas React diferidas y los enlaces del footer. Publica
  versión, fecha, política de menores y conservación sin activar Contacto,
  correo, consentimientos verificables, imágenes o despliegue.
- ADR-036 fija que los textos legales no pertenecen al CMS ni a JSX; las
  pruebas de pipeline, frontend y E2E cubren allowlist, metadatos, 404,
  accesibilidad, responsive y ausencia de recursos automáticos de terceros.
- Fase 7D.2B incorpora una proyección pública de identidad deportiva
  centralizada y fail-closed, Resources deportivos con allowlists, consumo
  React de `public_display_name`, bootstrap autenticado mediante `/me` sin
  persistir el perfil, y recursos locales para frontend y Blade sin Google
  Fonts, Bunny Fonts o jsDelivr. Contacto, páginas legales, CMS, imágenes y
  Knowledge permanecen sin publicar o modificar.
- La invalidación React distingue credencial o sesión inválida (`401`, `419` y
  el `403` explícito de usuario inactivo) de un `403` de autorización ordinario,
  que conserva Cuenta y el Bearer para peticiones posteriores.

- Fase 7D.2A documenta la matriz institucional, estatutos históricos,
  tratamientos de datos, identidad deportiva, menores, imágenes, cookies,
  almacenamientos y terceros, y añade cinco borradores internos expresamente
  no publicables sin crear rutas o enlaces legales; el compilador excluye
  `EST-REF-001` de forma exacta y mantiene inalterados ambos artefactos. El
  ajuste de cierre conserva el renombrado histórico, clasifica CIF, domicilio,
  constitución, presidencia y Junta según sus fuentes confirmadas, y mantiene
  separadas las acreditaciones registrales y validaciones pendientes.

- Se completa Fase 7D.1 con configuración única de navegación, disclosures accesibles Aprende/Club, Cuenta separada, Home con recorridos reales y footer global con rutas Club, identidad y redes confirmadas, conservando lazy loading y el legado.
- Se completa 7C.2 y la Fase 7C con cuatro fachadas Club diferidas sobre slugs CMS cerrados, estados remotos completos, metadatos, formulario de Contacto condicionado, compatibilidad legada y cobertura frontend/backend/E2E sin cambiar Navbar ni contenido editorial.
- Se amplía el escenario E2E protegido con páginas CMS institucionales ficticias y activación de Contacto exclusiva del entorno temporal, sin modificar `DatabaseSeeder` ni datos de desarrollo.
- Se completa técnicamente 7C.1 con auditoría de assets y `dist`, guía de carga CMS manual y `ContactRequest`: persistencia local, API pública protegida, configuración allowlisted, honeypot, rate limit HMAC, administración Blade, notificación opcional y servicio React aislado, todo desactivado y sin rutas Club o contenido editorial.
- Se completa documentalmente 7C.0 con `CLUB-VERTICAL-READINESS-AUDIT-1`: inspección de Knowledge, CMS, API, React, `/nosotros`, rutas y recursos; contraste de la información aportada, inventario de imágenes, readiness, preguntas y gates, sin implementar 7C ni cargar contenido.
- Se completa documentalmente Fase 7B con `MVP-EDITORIAL-NAVIGATION-CONTRACT-1`: navegación final, rutas institucionales canónicas, plantillas editoriales, matriz legal, inventario de identidad pública, checklist School, gates humanos y plan refinado 7C–7G, sin implementar código, contenido ni datos.
- Se completa MVP-PARITY-AUDIT-1 de Fase 7A con inventarios de backend, Blade, API, React, CMS y autogestión, definición observable del MVP, priorización P0–P2, recomendación de navegación y plan 7B–7G, sin implementar funciones ni modificar datos.
- Se incorpora la base administrativa `is_public` para temporadas, campeonatos y categorías, con nuevos registros privados, backfill compatible y validación jerárquica sin cascadas; la API pública todavía no filtra por este campo.
- Se documenta el contrato de navegación pública de Fase 3A: cinco áreas canónicas, fuentes de verdad, rutas secundarias, compatibilidad heredada y gates de implementación, sin cambios visibles en Navbar ni nuevas landings.
- Se incorpora la navegación pública progresiva de Fase 3B con configuración única para Inicio y Competición, cuenta separada y landing mínima `/competicion` enlazada a Torneos y Rankings.
- Se añade una experiencia 404 de React Router con enlaces de recuperación, sin redirects ni cambios de hosting.
- Se incorpora el sistema común de landings públicas de Fase 3C con contenedor, cabecera, acciones, secciones, rejilla y tarjetas-enlace desacoplados de las fuentes de contenido.
- Se añaden metadatos básicos reversibles por ruta para Competición y 404, semántica y teclado cubiertos y una matriz responsive de 320 a 1440 px, cerrando técnicamente la Fase 3 sin publicar nuevas áreas.
- Se completa la auditoría y el contrato documental de Fase 6A para Escuela de Galotxas: arquitectura híbrida, fuentes de verdad, MVP informativo-operativo, dominio provisional, privacidad, migración futura de `academy` y planes pendientes de 6B/6C, sin modelos, API, ruta, Navbar o formulario.
- Se cierra documentalmente en Fase 6A.1 el contrato funcional de la Escuela permanente: niveles, horarios semanales, solicitud pública sin cuenta obligatoria, ciclo pendiente/activa/rechazada/baja, centros, actividades y plan 6B.1–6B.4, sin implementar modelos, API, administración o frontend.
- Se incorpora en Fase 6B.1 el núcleo operativo administrable de Escuela con programa, niveles, ubicaciones y horarios, defaults seguros, visibilidad efectiva, integridad relacional, permisos y cobertura MariaDB, sin API ni experiencia React públicas.
- Se incorpora en Fase 6B.2 `SchoolEnrollment` con solicitudes anónimas o vinculadas opcionalmente a la sesión, validación de menores y adultos, ciclo pendiente/activa/rechazada/baja, nivel controlado, administración Blade, rate limiting y respuesta pública sin identificador ni datos personales, sin lectura pública, centros, actividades o React.
- Se incorpora en Fase 6B.3 la gestión administrativa de centros educativos y actividades con nombre libre, estados planificada/completada/cancelada, fechas, horas emparejadas, alumnado previsto, ubicación escolar opcional, transiciones y borrados conservadores, sin API pública, frontend ni asistentes nominales.
- Se incorpora en Fase 6B.4 `GET /api/v1/school` con programa público, apertura efectiva, contacto nullable, ubicación habitual activa, niveles y horarios efectivos ordenados, Resources cerrados y privacidad verificada, sin publicar `/escuela`, centros, actividades o inscripciones.
- Se completa Fase 6C y la Fase 6 con `/escuela` diferida, consumo del agregado público, niveles, horarios, ubicaciones, contacto, apertura y formulario anónimo para menores y adultos; el Navbar y Home enlazan la sección sin migrar ni redirigir el CMS `academy`.
- Se incorpora DOCKER-ENVIRONMENT-ISOLATION-1 con proyectos y archivos Compose independientes para desarrollo, backend test y E2E, runners seguros, configuración resuelta validada y cleanup limitado por proyecto.
- Se incorpora la landing dinámica de Competición de Fase 4A con temporadas y campeonatos públicos obtenidos en una única carga, estados loading/error/retry/vacío y enlaces contextuales al detalle.
- Se integra en `/competicion` el preview histórico de Fase 4B mediante una carga independiente, limitado visualmente a cinco filas en el orden del backend y enlazado a la experiencia completa `/rankings`.
- Se completa la Fase 4 con el recorrido público de Competición desde la landing hasta campeonato, categoría, clasificación, calendario y partido, con retornos deterministas, metadatos básicos y navegación contextual accesible.
- Se formaliza en Fase 5A el contrato de seis metadatos para 40 documentos compilables de Reglamento y Conceptos, con namespaces, orden y exclusiones explícitas.
- Se incorpora un validador y compilador build-time sin dependencias para `knowledge/`, con referencias y contenido ejecutable controlados, salida JSON determinista de esquema v1 y escritura segura.
- Se añade KNOWLEDGE-COMPILER-1 con fixtures temporales, validación del corpus real, sincronía byte a byte del artefacto y regresión del build frontend, sin publicar rutas de Aprende a jugar o Manual.
- Se registra la aprobación editorial inicial de `REG-001`–`REG-008` y se prepara para Fase 5B un corpus canónico de 40 documentos `Vigente`, sin crear proyección pública, renderer ni rutas React.
- Se añade `public-knowledge.json` como proyección versionada exclusiva de documentos `Vigente`, sin Markdown, estado ni datos editoriales de borradores, con escritura coordinada junto al artefacto canónico.
- Se incorpora un parser build-time limitado y un renderer React semántico para headings, párrafos, énfasis, listas, tabla, separadores y referencias internas, sin HTML inyectado.
- Se publican la landing `/aprende-a-jugar`, el Manual, los documentos de Reglamento y los tres grupos de Conceptos, con repositorio frontend, metadatos, retorno y 404 segura.
- El Navbar incorpora Aprende a jugar tras Competición y mantiene activa toda la rama formativa en desktop y móvil, con cuenta separada.
- Se completa Fase 5C con resumen derivado de Aprende, accesos a colecciones, contexto documental local, tabla de contenidos y navegación anterior/siguiente sin cruzar colecciones.
- Los headings compilados disponen de deep links estables que funcionan tanto en navegación SPA como tras recarga directa.

### Changed

- Composer incorpora `resend/resend-php` 1.10.0 y actualiza Guzzle y CommonMark
  a sus parches compatibles tras detectar advisories nuevos; la auditoría del
  lock vuelve a quedar sin vulnerabilidades conocidas.

- `aria-current="page"` queda reservado a coincidencias exactas; los descendientes mantienen el estado visual de su rama. Legal y activación productiva de Contacto permanecen pendientes de 7D.2, sin enlaces vacíos ni nuevas rutas.
- La carga editorial local de Club se mantiene manual y fuera del repositorio; cada entorno debe revisar y publicar sus páginas, mientras `/nosotros` y `/contenidos/:slug` se conservan hasta acreditar paridad y 7D.2 permanece pendiente.
- ADR-034 sustituye únicamente la decisión inicial de Contacto sin formulario: el CMS conserva el contenido institucional, mientras el formulario usa dominio funcional separado, persiste antes de notificar y permanece bloqueado por privacidad y configuración productiva.
- Los bloques CMS de enlace admiten `mailto:` con dirección válida; media continúa limitada a rutas internas y `http(s)`, y los protocolos peligrosos siguen rechazándose.
- ADR-033 sustituye documentalmente la topología pública plana por Inicio y Competición como enlaces, Aprende y Club como disclosures y Cuenta separada; fija cuatro rutas Club y un footer contractual; su decisión inicial de Contacto sin formulario queda sustituida por ADR-034.
- La API administrativa de temporadas, campeonatos y categorías utiliza Form Requests, persistencia explícita y Resources dedicados, con contratos y permisos de administrador activo verificados.
- Se elimina la asignación no validada de esos CRUD; `is_public` respeta la jerarquía de Blade y los campos protegidos, incluidas imágenes y relaciones, no pueden manipularse mediante payload.
- La API pública de competición excluye las ramas privadas en listados, detalles, relaciones, partidos, rankings, standings, schedules e inicio de inscripciones, manteniendo los contratos serializados.
- La visibilidad efectiva se aplica con scopes locales sin limitar la administración, los servicios internos ni los datos relacionados de Mi Panel.
- El CMS crea las páginas como borrador y exige contenido validado antes de publicarlas.
- `published_at = null` representa publicación inmediata; las fechas futuras se presentan como Programada según la zona horaria configurada por Laravel.
- El panel distingue Borrador, Programada y Publicada y muestra el feedback de las operaciones de bloques.
- El Navbar comparte estructura entre desktop y móvil, representa el área activa en toda la rama deportiva, devuelve el foco al cerrar con Escape y evita la cabecera intermedia en dos filas.
- Torneos, Rankings y las rutas deportivas, CMS e institucionales existentes se conservan, aunque dejan de ocupar el primer nivel público.
- En Fase 3C, la landing mínima `/competicion` reutiliza la estructura común y mantiene su copy y destinos reales sin API ni datos simulados; la 404 conserva identidad propia y reutiliza sólo acciones y metadatos.
- `/competicion` presenta desde 4A la jerarquía pública real de temporadas y campeonatos, conserva Torneos y Rankings en todos los estados y añade semántica, teclado y responsive 320–1440 px sin volver a filtrar la visibilidad decidida por backend.
- Los detalles de campeonato y categoría exponen accesos claros a detalle, clasificación y calendario mediante las rutas deportivas existentes y generadores de URL compartidos, sin rutas nuevas ni cambios de API.
- Torneos, detalles deportivos y Rankings distinguen loading, error recuperable, vacío y contenido; el fallo de un ranking o del contexto no oculta datos independientes ya disponibles.
- El detalle de categoría queda como resumen de la entidad y delega clasificación y calendario en sus vistas dedicadas, eliminando su doble representación.
- Se normalizan los 40 documentos canónicos a un H1 inicial único y una jerarquía H2/H3 coherente, preservando íntegramente texto, títulos, IDs, slugs, versiones y referencias.
- El compilador de Knowledge valida la jerarquía de headings y rechaza referencias desde contenido `Vigente` hacia destinos no vigentes o inexistentes, con diagnóstico contextual de origen y destino.
- `knowledge:check` valida en memoria y de forma determinista los dos artefactos; `knowledge:build` los promueve como pareja y restaura ambos si falla una escritura.
- React importa únicamente la proyección pública mediante una capa de repositorio; el artefacto canónico permanece fuera del bundle.
- Las rutas de Aprende se cargan mediante `React.lazy` y `Suspense`; el corpus público sale del chunk inicial sin alterar rutas, metadatos, Navbar o la 404.
- El repositorio Knowledge devuelve copias de sus colecciones y documentos y resuelve posición y vecinos según el orden canónico de cada colección.

### Fixed

- Hotfix en Fase 7F.2D: el serving privado S3 del avatar de usuario se transmite a través del backend (200 OK) en lugar de usar un redirect cruzado a la URL prefirmada, resolviendo el bloqueo CORS cross-origin del navegador en Mi Panel. Sponsor conserva su redirect S3 directo.
- Se aplicó y validó regla CORS explícita (GET/HEAD) en el bucket S3 media-staging.

- La foto privada en `media_s3` deja de redirigir el XHR Bearer al bucket:
  Laravel transmite el binario con `200`, cabeceras privadas y sin `Location`
  ni URL prefirmada. `media_local` conserva `X-Accel-Redirect` y los logos S3
  de Sponsor mantienen su redirect temporal público. No se relaja CORS ni se
  acepta `Origin: null`; 7F.2D continúa abierta hasta repetir staging.
- Se impide eliminar el último bloque de una página `published` sin despublicarla primero.
- Se amplía la cobertura Feature del flujo editorial, el criterio público compartido y las sesiones administrativas activas.
- El CRUD Blade de Temporadas valida y persiste nombre, estado y fechas nullable, respeta la cronología y selecciona correctamente el enum casteado al editar.
- El CRUD Blade de Campeonatos valida y persiste explícitamente todos los campos no multimedia, recupera correctamente valores y errores, y conserva `image_path` durante la edición.
- El CRUD Blade de Categorías valida y persiste sus campos no multimedia, respeta la relación con Campeonato y los valores nullable, y conserva `image_path` durante la edición.
- Home y el índice CMS evitan landmarks `<main>` duplicados dentro del layout global.
- Las vistas públicas usan etiquetas deportivas coherentes, fechas parciales sin separadores vacíos y posiciones suministradas por backend; las tablas quedan contenidas y navegables en la matriz responsive 320–1440 px.
- Las tarjetas de torneo eliminan el doble CTA al mismo detalle y los partidos regresan al calendario real de su categoría.
- Se remedia la colisión Compose que durante la validación de 6C eliminó el volumen local de desarrollo: se retiran servicios compartidos y nombres fijos, se añaden guardas negativas y una prueba centinela de no destrucción, y se revalida Escuela completa sin reconstruir la base perdida.

El primer candidato MVP continúa pendiente de revisión humana, commit de preparación, etiquetado y publicación.

## 0.1.0-rc.1 — pendiente de publicación

### Added

- **AUDITORÍA PREPARATORIA 7G.3:** Se superó el drill manual de recuperación de producción (dump lógico, snapshot restic cifrado en Google Drive, copia de media y restauración aislada correcta). Se constató la infraestructura backend en Railway (`mariadb-production` activa, `backend-production` pre-provisionada sin despliegues). Se corrigió operativamente la `APP_KEY` a una clave Laravel válida (formato base64, adecuada para AES-256) sin efectuar deployment. El proyecto Vercel productivo `galotxas` está creado (Node.js 22.x, root `frontend`, Vite, `npm ci`, `npm run deploy:build`, `dist`, cinco variables Production-only) pero permanece inerte sin Git, sin dominios y con 0 deployments hasta 7G.5. El gate 7G.3 cerró con excepción humana para el rollback rehearsal y un hash validado; el siguiente paso es 7G.4.
- **COPA STAGING PASS:** Aceptación humana completa y exitosa del flujo y visualización de Copa en el entorno de staging. Se documentan dos mejoras UX de Copa como P1 post-MVP (no bloqueantes). Queda pendiente la regresión global final 7G.2.

- **REGRESIÓN GLOBAL 7G.2 (PASS / CERRADO):** Se ha completado la regresión global sobre el candidato `e2b299cfd7e6d9fa1d59d15d09d177605bcb35ba` en Vercel Staging y Railway Staging. Los hallazgos previos (falso positivo `P0-STAGING-NEWS-DETAIL`, vulnerabilidades npm, contrato `/sitemap.xml` SPA fallback) están cerrados. La suite completa de backend, frontend y recorridos E2E fue superada exitosamente con 0 bloqueos P0/P1 y cobertura SEO, accessibility y legal validada. La evidencia de Railway que devolvía `Unauthorized` también ha sido cerrada tras verificación externa read-only de despliegue exitoso (commit `dfa5f34`). El gate 7G.2 se considera PASS formalmente. El siguiente paso técnico es 7G.3. La Fase 7G.4 NO está iniciada y Producción continúa sin desplegar.

- **RESTORE DRILL 7G.1D:** PASS técnico obtenido en el restore lógico aislado de la MariaDB de staging. Se valida el uso de un dump lógico (con checksum SHA-256) restaurado sobre una base de datos efímera y comprobado estructuralmente, obteniendo un RTO de pared de 5 minutos 27 segundos. Se cierra el P0 de recuperación MariaDB para el entorno de staging sin modificar infraestructura ni usar snapshots nativos. Producción y media se mantienen como gates productivos pendientes.

- **CORRECCIÓN FORWARD-ONLY 7G.1C:** Se verifica operativamente en el workspace que Railway Hobby restringe los backups nativos y PITR al plan Pro (`maxBackupsCount = 0`). La documentación se corrige para desestimar cualquier expectativa de "snapshot nativo" predeploy. La estrategia vigente se apoya en dumps lógicos portables con compresión, cifrado, checksum, copia externa y prueba de restore aislado; Media (Buckets) se gestiona de manera completamente independiente con su propio inventario y copia externa. Esta corrección no muta entornos ni dependencias.

- Autenticación de usuarios, recuperación de contraseña y control de cuentas activas.
- Perfil deportivo, temporadas, campeonatos, categorías, solicitudes de inscripción, asignaciones, participantes y equipos.
- Gestión administrativa Blade de usuarios, jugadores, competiciones, pistas, CMS y conflictos de resultados.
- Generación de liga, copa, final y tercer puesto sobre pistas configuradas.
- Consulta pública de campeonatos, categorías, calendarios, partidos, rankings y contenidos CMS.
- Mi Panel con perfil, inscripciones, partidos, calendario, rankings y acciones pendientes.
- Workflow de resultados con reporte inmutable por lado, confirmación, discrepancia y resolución administrativa.
- Rankings de categoría, campeonato, temporada e histórico con desempates deterministas.
- Tests Laravel sobre MariaDB aislada, Vitest/RTL y smoke Playwright con stack E2E desechable.

### Changed

- MariaDB queda como único motor de base de datos soportado.
- El frontend resuelve la API mediante `VITE_API_BASE_URL`, con fallback local en desarrollo y `/api/v1` en producción.
- Los contratos públicos y de participante utilizan Resources específicos en los contextos críticos del MVP.
- Las dependencias vulnerables se actualizaron dentro de las versiones principales aprobadas y quedaron fijadas en sus lockfiles.
- La documentación técnica y la base `knowledge/` se separaron como fuentes de arquitectura y dominio deportivo.

### Fixed

- Calendario público alineado con el contrato real de jornadas y partidos.
- Navegación pública responsive, semántica de formularios y control móvil del panel administrativo.
- Fechas ausentes de campeonatos sin valores de 1970.
- Invalidación de sesión sin logs de aplicación duplicados para respuestas
  esperadas `401`/`419` y el `403` explícito de usuario inactivo.
- Ruta pública `/torneos` sin placeholder duplicado.
- Limpieza de artefactos Playwright tras ejecuciones satisfactorias y exclusión de `Zone.Identifier`.

### Security

- Tokens Sanctum Bearer y revocación del token actual durante logout.
- Middleware de usuarios y administradores activos.
- Rate limiting de autenticación y escritura de resultados.
- Recuperación de contraseña sin enumeración de emails.
- Resources públicos y de participante sin trazabilidad administrativa ni datos privados innecesarios.
- Auditorías del candidato con 0 vulnerabilidades npm y 0 advisories Composer.

### Known limitations

- El token Bearer permanece en `localStorage`; un `403` ordinario conserva la
  sesión y el `403` de usuario inactivo limpia el token revocado en servidor.
- La reprogramación no tiene interfaz React; 5.7-C incorporó posteriormente el limiter específico compartido de sus escrituras.
- La edición del perfil React, los contratos API heredados y varios componentes amplios siguen pendientes de evolución.
- Solo Chromium forma parte del smoke E2E; correo real, TLS, proxy, backups y monitorización no están validados.
- El despliegue productivo no forma parte de este candidato.
- Las limitaciones completas y su clasificación se mantienen en `docs/09-release-candidate.md`.

# Sistema de notificaciones — Diseño funcional y estrategia (6.D)

**Estado: notificaciones personales (6.D.3) y generales (6.D.4) desplegadas en producción el 2026-12-28 y aceptadas por
Roberto. Bloque 6.D cerrado. El resto, sin implementar.** El alcance y las limitaciones definitivas están en
[12.24](#1224-cierre-definitivo). Los apartados anteriores conservan el estado de su fecha, incluidas las menciones «sin desplegar».

**Terminología vigente desde 6.D.4-b.** «Generales» sustituye a «públicas» y «personales» a
«privadas». Las generales se reservan a cuentas activas; un visitante no tiene campana. El
[apartado 12.20](#1220-implementación-de-6d4-b) prevalece sobre cualquier mención anterior al
acceso anónimo, y el [12.21](#1221-implementación-de-6d4-c) sobre la ausencia de indicador para las
generales. Lo anterior se conserva como historia.

Este documento no autoriza a iniciar las fases pendientes.

- Decisiones duraderas: [ADR-065](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales).
- Fases y activación: [bloque 6.D del roadmap](06-roadmap.md#13-6d--sistema-general-de-correo-y-notificaciones).
- Aquí: alcance funcional, criterios, restricciones detectadas y cuestiones
  pendientes.
- El [apartado 12](#12-conclusiones-de-la-auditoría-6d2) recoge la auditoría 6.D.2
  y las decisiones aprobadas el 2026-12-27. Prevalece sobre los apartados
  anteriores si hay diferencias.

## 1. Punto de partida

Comprobado en el código el 2026-12-26, antes de implementar:

- No hay notificaciones internas, tabla de notificaciones, eventos de dominio,
  listeners, jobs ni service worker.
- `User` usa el trait `Notifiable`. Solo lo aprovecha la recuperación de
  contraseña, por correo.
- El correo operativo se limita a recuperación de contraseña, aviso auxiliar de
  Contacto y confirmación de identidad de menores, según sus flags. Se conserva
  sin cambios.
- Producción usa cola síncrona, sin worker ni scheduler
  ([runbook](27-production-readiness-and-deployment-runbook.md#scheduler-y-comandos-de-purga)).
- `/me/matches/pending-actions` ya informa de acciones pendientes
  ([ADR-021](07-decisions.md#adr-021--contrato-específico-para-acciones-pendientes-e-inclusión-informativa-de-revisiones)).
  Refleja el estado actual del partido; no es un historial de avisos.

## 2. Canales

| Canal | Situación prevista |
|---|---|
| Interno (in-app) | Prioritario. Primer alcance |
| Web Push | Ampliación futura, sin fecha ni fase |
| Correo electrónico | Fuera del alcance inicial |

## 3. Notificaciones públicas

Hoy, **notificaciones generales**: para todas las cuentas activas, sean o no jugadores
([rectificación](#1220-implementación-de-6d4-b)).

Se apoyan en las fuentes de verdad existentes. No copian contenido editorial ni
generan sin necesidad una fila por usuario.

| Acontecimiento | Fuente actual | Observación |
|---|---|---|
| Publicación de noticias | `NewsArticle` | Lo programado se hace visible al llegar `published_at`, sin que se ejecute ninguna operación |
| Publicación de campeonatos y categorías | `is_public` | Fecha de primera publicación desde 6.D.4-a ([12.19](#1219-implementación-de-6d4-a)). La visibilidad efectiva depende también de los padres ([ADR-027](07-decisions.md#adr-027--visibilidad-explícita-y-jerárquica-de-la-competición)). Crear no es publicar |
| Apertura y próximo cierre de inscripciones | Estado y fechas de inscripción de `Championship` | Dependen del paso del tiempo |
| Publicación de resultados oficiales | Resultado oficial de Liga o Copa | Exige categoría visible. Puede reabrirse. Validar un partido no es oficializar |
| Comunicados relevantes del club | Sin fuente específica | Propuesta: `NewsArticle` ([12.4](#124-novedades-públicas)) |

## 4. Notificaciones privadas

### Alcance inicial aprobado

| Acontecimiento | Situación en el dominio actual |
|---|---|
| Resultado introducido por el rival | Validación directa ([ADR-064](07-decisions.md#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1)). Hoy no hay aviso (D4) |
| Incidencia sobre un resultado y su resolución | Discrepancia y resolución administrativa |
| Aplazamiento o cancelación de una partida | Estados `postponed` y `cancelled` |
| Retirada en Liga | Retirada administrativa de una entrada. Un único aviso por retirada |
| Aceptación o rechazo de una inscripción | Estados `approved` y `rejected`. Una solicitud puede volver a `pending` |
| Disponibilidad efectiva del calendario | No hay un acto de publicación: el calendario generado es visible si la categoría lo es |
| Clasificación para una nueva fase | La clasificación se materializa al generar semifinales, final o tercer puesto |

### Ampliaciones

- Solicitud y confirmación de cambios de fecha entre jugadores, ligadas a la
  evolución de 5.7-D.
- Cambios de fecha o pista hechos por la organización.
- Recordatorios de partidas programadas ([apartado 7](#7-recordatorios)).
- Resúmenes competitivos y otros hitos deportivos.
- Cambios de posición en rankings: aplazados por su volumen, su complejidad y
  el riesgo de generar ruido.

### Destinatarios

Los destinatarios aprobados figuran en
[12.3](#123-acontecimientos-privados-y-destinatarios). Una notificación nunca amplía lo que su destinatario puede consultar.

## 5. Experiencia de usuario

- Campana integrada en React, con contador de pendientes de lectura.
- Diferencia visible entre comunicaciones públicas y personales.
- Historial de notificaciones personales en Mi Panel.
- Marcado como leídas, individual y global.
- Navegación al recurso relacionado. El backend vuelve a comprobar permisos y
  disponibilidad; un recurso retirado u oculto tiene una salida comprensible.
- Sin polling continuo ni tiempo real obligatorio en la primera versión.

Leer una notificación no resuelve la acción pendiente a la que se refiere.

## 6. Criterios de generación y entrega

- Laravel decide qué se notifica y a quién. React solo lo presenta.
- Solo notifica un acontecimiento efectivo: nunca una operación fallida o
  revertida.
- Un fallo de entrega no revierte ni bloquea la operación deportiva.
- Un reintento o una repetición no produce avisos duplicados.
- El acontecimiento se genera sin conocer los canales que lo distribuirán.

### Restricciones técnicas detectadas

- **Guardas del grafo competitivo.**
  `backend/app/Services/CompetitionHistory/ScheduleGenerationPrerequisites.php`
  rechaza la generación de calendario si encuentra listeners u observers de
  Eloquent en modelos como `GameMatch`, `Category`, `Player` o `User`, o si
  cambia la huella de esos archivos o de los traits de notificaciones. Por
  tanto, generar avisos mediante observers de esos modelos bloquearía la
  generación. El [documento 39](39-competitive-history-deletion-guards.md)
  tampoco autoriza invocar `notify` dentro de las operaciones E6.
- **Transacciones.** Hay operaciones con raíz transaccional propia y otras que
  pueden anidarse. La generación debe esperar a la confirmación definitiva.
- **Cola síncrona.** Sin worker, la entrega se ejecutaría dentro de la propia
  petición.
- **Acontecimientos temporales.** Sin scheduler, nada se ejecuta al llegar la
  hora de una noticia programada, de un plazo de inscripción o de un
  recordatorio.

## 7. Recordatorios

Ampliación futura, sin fecha. Son avisos previos a partidas programadas. Deben
respetar:

- la fecha y el estado vigentes en el momento del envío;
- aplazamientos, cancelaciones y retiradas;
- la zona horaria `Europe/Madrid`;
- la prevención de duplicados;
- las preferencias del destinatario.

`scheduled_date` guarda la hora civil de Madrid y la aplicación trabaja en UTC:
no pueden compararse directamente. Este canal exige decidir antes la ejecución
de tareas programadas.

## 8. Web Push

Ampliación futura, sin fecha, mediante estándares web, con:

- suscripción por dispositivo y autorización voluntaria;
- preferencias por tipo de comunicación;
- gestión de suscripciones revocadas o caducadas;
- estudio de compatibilidad entre navegadores, en especial iOS/iPadOS;
- evaluación de una PWA mínima, sin dar por necesarias funciones offline.

La infraestructura se decidirá tras validar la utilidad del canal y sus
implicaciones técnicas y jurídicas.

## 9. Privacidad y seguridad

Debe evaluarse antes de implementar lo que corresponda:

- RGPD, LOPDGDD y LSSI según el tipo de comunicación, con bases jurídicas
  diferenciadas y consentimiento cuando sea aplicable;
- separación entre comunicaciones operativas y promocionales;
- tratamiento de datos de menores;
- minimización, retención y eliminación, también al borrar una cuenta;
- autorización estricta: cada usuario accede solo a sus notificaciones privadas;
- protección de las suscripciones Web Push;
- información visible en pantallas de bloqueo.

La autorización de identidad pública deportiva no sirve como autorización para
notificar. Además, el texto de una notificación debe respetar esa misma
política cuando nombre a otra persona.

Los textos legales publicados no cambian ahora. Su revisión es requisito previo
cuando corresponda. En concreto, la [política de cookies](../legal/cookies.md)
declara que la web no incorpora service workers, algo que Web Push cambiaría.

## 10. Fuera de alcance

- Redis, WebSockets, Firebase, aplicaciones nativas, motores genéricos de
  reglas y plataformas comerciales de notificaciones.
- Tareas programadas y refactorizaciones anticipadas.
- Cambios en reglas deportivas o flujos vigentes.
- Correo nuevo. Lo aplazado consta en el [roadmap](06-roadmap.md#correo-aplazado).

## 11. Cuestiones para la auditoría 6.D.2

Se conservan como se plantearon. Su resolución está en
[12.12](#1212-resolución-de-las-20-cuestiones).

### Dominio y producto

1. Destinatarios por acontecimiento: ambos integrantes de la pareja, el
   compañero de quien actúa, participantes retirados y usuarios inactivos.
2. Significado de «suspensión»: si equivale a `postponed` o exige otro concepto.
   Hay que decidir también si avisan los aplazamientos masivos al archivar una
   categoría y los partidos que una retirada deja sin disputar.
3. Resolución de una solicitud de cambio de fecha: qué se comunica en la
   confirmación y en el cierre administrativo, y si la falta de rechazo basta.
4. Qué hecho equivale a «publicar el calendario» y cómo tratar una regeneración.
5. Qué hecho acredita la clasificación para una fase nueva.
6. Cambios que se deshacen: resultado oficial reabierto, inscripción devuelta a
   pendiente o contenido ocultado después de notificarse.
7. Fuente de los comunicados del club: noticias, CMS u otra. No debe duplicar
   una existente.
8. Relación entre notificaciones y `pending-actions`, para no mostrar dos
   contadores contradictorios.
9. Avisos públicos para visitantes sin cuenta y forma de registrar su lectura.
   Sustituida: los visitantes no reciben avisos ([12.20](#1220-implementación-de-6d4-b)).

### Arquitectura

10. Punto de generación compatible con las guardas del grafo competitivo y con
    las transacciones anidadas.
11. Garantía ante un fallo entre la confirmación de la operación y la creación
    del aviso: si se acepta la pérdida o se exige recuperación.
12. Clave de deduplicación por acontecimiento y destinatario.
13. Encaje del canal de base de datos de Laravel, incluidos borrado de usuarios,
    índices y retención.
14. Tratamiento de acontecimientos temporales sin scheduler, o condiciones para
    introducirlo.
15. Volumen esperado y suficiencia de la ejecución síncrona.
16. Momento de actualización del contador sin polling.
17. Contenido guardado como texto o como tipo y datos, para ser compatible con
    [ADR-046](07-decisions.md#adr-046--internacionalización-frontend-castellanovalenciano).

### Privacidad

18. Base jurídica de cada tipo de aviso y cuáles admiten desactivación.
19. Avisos a menores y, en su caso, a sus representantes.
20. Plazos de retención y textos legales que deben actualizarse antes de activar.

## 12. Conclusiones de la auditoría 6.D.2

**Estado: auditoría cerrada. Decisiones aprobadas por Roberto y ChatGPT el
2026-12-27.** Las [decisiones](#1211-decisiones-aprobadas) son definitivas. El
diseño técnico de 12.5 a 12.8 es la propuesta de partida. Lo construido hasta ahora
está en [12.15](#1215-implementación-de-6d3-a), [12.16](#1216-implementación-de-6d3-b), [12.17](#1217-implementación-de-6d3-c) y
[12.18](#1218-consolidación-de-6d3-d).

Auditado el 2026-12-26 por lectura de código sobre `442a47b`, sin ejecutar tests
ni acceder a staging o producción. Las rutas de backend son relativas a
`backend/app/` y las de React a `frontend/src/`.

### 12.1. Dictamen

**GO para iniciar 6.D.3-a**, en un bloque propio. La auditoría dio GO
condicionado y las decisiones que lo condicionaban, A1 a A4, están aprobadas. No
se ha encontrado ningún bloqueo técnico: el canal interno funciona con la
infraestructura actual, sin worker, scheduler ni dependencias nuevas.

Activar en producción exige además la validación jurídica J1 a J3 de
[12.10](#1210-privacidad).

### 12.2. Hallazgos

Defectos o límites comprobados en el código:

| # | Hallazgo | Evidencia | Consecuencia |
|---|---|---|---|
| H1 | React no tiene interfaz para proponer ni confirmar cambios de fecha. Solo existe la API | `api/matches.js` no llama a `request-reschedule` ni a `confirm-reschedule`. Pendiente en 5.7-D del [roadmap](06-roadmap.md) | Un aviso de solicitud llevaría a una página donde no se puede responder. Depende de 5.7-D |
| H2 | Un participante recibe 404 al abrir un partido de una categoría no pública | `pages/MatchDetails.jsx` carga `GET /matches/{id}`; `MatchController::show()` exige `isEffectivelyPublic()`. En cambio, `workflow()` sí admite al participante | El enlace del aviso fallaría y el rival no podría discrepar. Ya afecta a los enlaces de `PendingMatchActions` |
| H3 | Aprobar o rechazar una inscripción no comprueba el estado previo ni usa transacción o bloqueo | `Services/ChampionshipRegistrationRequestService.php:85-125` | Repetir la aprobación repetiría el aviso. Hay que detectar la transición real |
| H4 | Una discrepancia puede resolverse por dos vías | `MatchResultService::resolveConflict()` y `updateFromAdmin()`, que registra `admin_set_result` | Integrar solo la primera dejaría resoluciones sin aviso |
| H5 | Cambiar solo la fecha o la pista desde Blade no deja revisión en el diario | `GameMatchResultRevisionWriter::classify()` devuelve `null` | No hay identificador previo para deduplicar. Queda fuera del alcance inicial |
| H6 | `is_public` no tiene fecha de publicación | Solo existen `created_at` y `updated_at` | No se puede fechar «campeonato publicado» con fiabilidad |
| H7 | Las fechas de inscripción se introducen sin zona y se interpretan en UTC | `StoreChampionshipRequest`, `config/app.php:69` y `Championship::registrationIsOpen()` | El cierre real se produce una o dos horas después de la hora de Madrid prevista. Afecta a «próximo cierre» |

H2 y H7 son anteriores a este bloque. H2 se corrigió en 6.D.3-c (A4) y H6 en
6.D.4-a ([12.19](#1219-implementación-de-6d4-a)). H7 queda
registrado como [defecto separado](06-roadmap.md#zona-horaria-de-los-plazos-de-inscripción).

### 12.3. Acontecimientos privados y destinatarios

«Diario» es la tabla `game_match_result_revisions`, inmutable y con
`operation_id` por operación.

#### Alcance inicial aprobado

| Acontecimiento | Punto de escritura | Qué lo acredita | Destinatarios | Clave estable propuesta |
|---|---|---|---|---|
| Resultado introducido | `MatchResultReportService::submitReport()`. Solo API/React | Revisión `report_submitted` (o `reports_agreed` en el flujo antiguo); partido `validated` | Rival y compañero del autor | `operation_id` |
| Discrepancia | `MatchResultReportService::disputeResult()`, y `submitReport()` en el flujo antiguo. Solo API/React | Revisión `reports_disagreed`; partido `under_review` | Participantes, salvo quien la presenta | `operation_id` |
| Resolución de la discrepancia | `MatchResultService::resolveConflict()` (Blade y API) y `updateFromAdmin()` (Blade) | Salida de `under_review` por cualquiera de las dos vías | Participantes | `operation_id` |
| Aplazamiento o cancelación | `MatchResultService::updateFromAdmin()`. Solo Blade | Transición a `postponed` o `cancelled` | Participantes | `operation_id` |
| Retirada en Liga | `CategoryEntryWithdrawalService::confirm()`. Solo Blade | Fila de `CategoryEntryWithdrawal` | Miembros de la categoría | Retirada |
| Inscripción aprobada o rechazada | `approve()` y `reject()` (Blade, incluida la aprobación masiva, y API) | Transición efectiva de `status` | Usuario solicitante | Solicitud, estado y momento de la transición |
| Calendario disponible | `GenerateLeagueScheduleService`, después de `run()`. Ver más abajo | Calendario generado y efectivamente disponible | Participantes de la categoría | Categoría |
| Clasificación para una fase | `GenerateCupService`, después de `run()`. Solo Blade | Partidos insertados de semifinal, final o tercer puesto | Participantes clasificados | Categoría y fase |

La clave se combina siempre con el usuario.

**Retirada.** Un único aviso por retirada y destinatario; en dobles, la retirada
de la pareja es un solo acontecimiento. Las partidas que cancela no generan
avisos propios. No incluye el motivo. El nombre de quien se retira se resuelve al
leer, con la política de identidad pública.

**Clasificación.** Se toma de los partidos que inserta el dominio. El sistema de
notificaciones no calcula posiciones ni ganadores. Si se regenera la misma fase,
quien ya recibió el aviso no recibe otro.

**Calendario.** El dominio no tiene un acto único de publicación y
`changeComposition()` regenera la Liga al añadir o quitar participantes. Se avisa
cuando el calendario existe y el participante puede consultarlo en Mi Panel, aunque
la categoría no sea pública (D1). Las regeneraciones son silenciosas para quien ya lo
tenía.

#### Aplazados

| Acontecimiento | Situación comprobada | Motivo |
|---|---|---|
| Solicitud y confirmación de cambio de fecha | `MatchRescheduleRequestService`. Reenviar una propuesta actualiza la misma fila, así que su `id` no basta como clave | Se incorporan con la evolución de 5.7-D (H1) |
| Cambio de fecha o pista por la organización | `MatchResultService::updateFromAdmin()` | Los ajustes son frecuentes al preparar un campeonato y no hay necesidad suficiente |
| Cierre administrativo de incidencias | `LeagueIncidentResolutionService::resolve()`, solo Liga y Blade | Fuera del alcance. Su `reason` es interno y no debe publicarse |
| Aplazamiento masivo al archivar | `CategoryArchiveService::release()`, operación E6 | No avisa (D4) |
| Retiradas y renuncias en Copa | `CupWithdrawalService` y `CupRenunciationService` | El alcance aprobado cubre solo la retirada en Liga |

#### Reglas comunes de destinatarios

- Quien actúa no recibe aviso de su propia acción.
- En individuales, `entry->player`; en dobles, todos los miembros de
  `team->players`, como ya hace `entryContainsPlayer()`.
- No hay jugadores sin cuenta: `players.user_id` es obligatorio y único.
- Usuario inactivo: no se crea aviso. `EnsureUserIsActive` le impide leerlo.
- Jugador inactivo con usuario activo: sí se crea si es destinatario.
- El aviso pertenece al usuario. Blade permite reasignar un jugador a otra
  cuenta, por lo que el acceso al recurso se comprueba de nuevo al leer.
- Una situación posterior no borra avisos: genera otro si es un acontecimiento
  del alcance. Al leer se comprueba el permiso vigente.

Pruebas que ya protegen estos flujos: `DirectMatchResultTest`,
`DoublesMatchResultWorkflowTest`, `MatchResultWorkflowTest`,
`ResultRevisionConcurrencyTest`, `ChampionshipRegistrationRequestAdminTest`,
`GenerateLeagueScheduleServiceTest` y `GenerateCupServiceTest`.

### 12.4. Novedades públicas

El catálogo aprobado del [apartado 3](#3-notificaciones-públicas) se conserva. Salvo
la publicación de campeonatos (H6), todo puede obtenerse por consulta, sin copias ni
filas por usuario. Ninguna exige scheduler. Lo oculto, retirado o reabierto deja de
aparecer en la siguiente consulta.

| Novedad | Consulta | Fecha de orden | Propuesta |
|---|---|---|---|
| Noticia, también programada | `NewsArticle::effectivelyPublished()` | `published_at` | Incluir |
| Resultado oficial | `CategoryOfficialResult` en estado `official` y categoría `effectivelyPublic()` | `officialized_at` | Incluir, sin nombres ni clasificación |
| Inscripción abierta o próxima a cerrar | `Championship::effectivelyPublic()` y `registrationIsOpen()` | No siempre existe: las fechas son opcionales | Fuera de 6.D.4-a. Pendiente de resolver H7 |
| Campeonato o categoría publicados | `is_public` | `published_at` desde 6.D.4-a | Incluir desde su primera publicación conocida |
| Comunicado del club | `NewsArticle` | `published_at` | Usar noticias, sin fuente nueva |

### 12.5. Integridad transaccional

| Alternativa | Garantía | Coste | Valoración |
|---|---|---|---|
| 1. Dentro de la transacción | Aviso y operación se confirman juntos | Un fallo del aviso revierte la operación. En E6, cualquier fallo SQL invalida la unidad aunque se capture (`CompetitionConnection.php:127`). Alarga bloqueos | Descartada: contradice el principio aprobado |
| 2. Tras la confirmación | Nunca hay aviso de una operación fallida y un fallo del aviso no la afecta | Si el proceso muere entre ambos pasos, se pierde el aviso | **Aprobada** (A3) |
| 3. Recuperación adicional | Repone avisos perdidos | Comando y consultas de reconciliación | Descartada en el alcance aprobado (A3) |

La pérdida es tolerable porque el dominio y Mi Panel siguen siendo la fuente de
verdad y muestran el estado real.

Integración propuesta:

1. En los acontecimientos del diario, el servicio crea el `operation_id` y lo pasa
   a `GameMatchResultRevisionWriter::append()`, que ya admite ese parámetro.
2. Al volver de `transaction->run()`, llama a un notificador explícito. Este usa
   `DB::afterCommit`, de modo que una transacción exterior revertida no genera
   avisos.
3. El notificador captura y registra **todo** `Throwable`, sin datos personales.
   Es imprescindible: Laravel ejecuta esos callbacks tras el commit y propaga sus
   excepciones, por lo que una operación válida se mostraría como fallida.

No se usan observers, eventos de Eloquent ni `notify` dentro de E6. Tampoco se
edita `User.php`, cuya huella vigila `ScheduleGenerationPrerequisites` y que ya
usa `Notifiable`. `DatabaseNotification` no forma parte de los modelos vigilados.

### 12.6. Persistencia

La tabla estándar del canal `database` de Laravel 12.69 es suficiente. Esquema
conceptual, sin columnas añadidas:

| Campo | Uso propuesto |
|---|---|
| `id` | UUIDv5 determinista de acontecimiento y usuario |
| `type` | Nombre estable mediante `databaseType()`, no el nombre de la clase |
| `notifiable` | Usuario |
| `data` | Versión e identificadores, por ejemplo `match_id`. Sin nombres, tanteos, comentarios ni motivos |
| `read_at`, `created_at`, `updated_at` | Estándar |

- **Duplicados y concurrencia.** `NotificationSender` respeta un `id` ya
  asignado. La clave primaria impide el duplicado y la violación de unicidad se
  trata como «ya entregado». Se crea una instancia por destinatario.
- **Índices.** Basta el de `notifiable`. Se añadirá otro solo si una medición lo
  justifica.
- **Texto.** React lo compone a partir del tipo y los datos, lo que respeta
  ADR-046. El contexto visible se resuelve al leer.
- **Borrado de usuario.** La relación es polimórfica y no tiene clave foránea:
  `ProfilePhotoService::deleteUser()` debe borrar también sus avisos.
- **Retención.** Seis meses, plazo aprobado en 6.D-G7 (J2). La propuesta inicial preveía además que la lectura
  excluyera lo caducado, y no se implementó. Un comando manual con simulación previa lo elimina, como
  las purgas actuales.

### 12.7. Contrato API mínimo propuesto

Los endpoints personales van en el grupo autenticado existente
(`RejectLegacyBearer`, `auth:sanctum`, `EnsureUserIsActive`).

| Endpoint | Comportamiento |
|---|---|
| `GET /api/v1/me/notifications` | Paginada, por `created_at` e `id` descendentes |
| `GET /api/v1/me/notifications/unread-count` | Solo el número |
| `PATCH /api/v1/me/notifications/{id}/read` | Idempotente |
| `POST /api/v1/me/notifications/read-all` | Hasta el instante indicado, para no marcar avisos aún no vistos |
| `GET /api/v1/updates` | Novedades generales, con un máximo fijo. Propuesto sin sesión; exige cuenta activa desde 6.D.4-b |

- Toda consulta parte de `$request->user()->notifications()`. Un aviso ajeno
  responde 404, igual que uno inexistente.
- Formato `ApiResponse`, metadatos de paginación como los de noticias,
  `Cache-Control: no-store` y un Resource propio.
- Cada elemento indica tipo, fecha, lectura, contexto mínimo y destino. Si el
  recurso ya no es accesible, el destino es nulo y el aviso sigue siendo legible.
- El contexto se carga por lotes. Si nombra a alguien, usa `public_display_name`.
- Limitador propio por usuario para las escrituras.

### 12.8. Frontend

- **Campana.** En la zona de cuenta de `components/Navbar/Navbar.jsx`, visible
  fuera del menú móvil. Reutiliza su patrón de desplegable: `aria-expanded`,
  Escape y clic exterior. Por debajo de 640 px el espacio es justo: hay que
  probar a 320 y 360 px.
- **Panel rápido.** Últimos avisos personales, marcar todo como leído y enlace al
  historial. En 6.D.4 se añade una sección separada «Novedades del club».
- **Historial.** Ruta protegida propia, por ejemplo `/player/notificaciones`. Las
  pestañas de `Dashboard.jsx` no tienen URL y solo aparecen con perfil de
  jugador. La ruta debe añadirse a `seo/seoManifest.js`.
- **Contadores.** Separados. La campana cuenta avisos no leídos; «acciones
  pendientes» refleja lo que queda por hacer. No se suman ni se marcan entre sí.
- **Actualización.** Al iniciar o restaurar sesión, al navegar o volver a la
  pestaña con un intervalo mínimo de 60 segundos, al abrir el panel y al marcar
  como leído. Sin temporizadores.
- **Público.** Mismas novedades con o sin sesión, sin contador ni registro de
  lectura. Sustituido en 6.D.4-b: solo con sesión. No se guarda ningún identificador ni preferencia en el navegador.
- **Patrón de código.** Servicio, contrato y hook, como `features/news/`, con
  estados de carga, error, vacío y contenido.

Una petición de la campana con la sesión caducada recibe 401 y limpia la sesión
local. Es el comportamiento actual del cliente y es correcto.

### 12.9. Infraestructura y costes

- **Servicios nuevos:** ninguno. Cola síncrona y MariaDB actuales.
- **Escritura:** una consulta de destinatarios y, por resultado, una inserción en
  individuales o tres en dobles. Retiradas y calendario generan una por miembro de
  la categoría.
- **Lectura:** una consulta de recuento por actualización y varias por página del
  historial.
- **Almacenamiento:** filas pequeñas, limitadas por la retención. No se ha
  medido el volumen real, porque no se ha accedido a producción.
- **Recordatorios persistentes (futuro):** exigirían scheduler y comparar fechas
  con la hora civil de Madrid.
- **Web Push (futuro):** exigiría service worker, claves VAPID,
  suscripciones, cambios legales y, para volumen o reintentos, un worker.

### 12.10. Privacidad

No es un dictamen jurídico.

**Conclusiones técnicas**

- No se copian datos de terceros: se guardan referencias. El aviso de retirada sí
  comunica la situación de otra persona a toda la categoría.
- El tratamiento añadido es el historial de avisos y su momento de lectura.
- Desde 6.D.4-c se guarda además, por cuenta, la fecha de la última novedad mostrada. No
  registra qué se abrió y se elimina con la cuenta.
- La campana usa la sesión existente: no necesita cookies, almacenamiento local
  ni service worker.

**Alcance vigente**

- **Personales:** avisos operativos de la actividad deportiva, para las cuentas a las que afecta el hecho.
- **Generales:** noticias, competiciones publicadas y resultados oficiales, para todas las cuentas activas.
- Sin correo, Web Push ni comunicaciones comerciales. Cualquiera de ellas exige su propio análisis.

**Criterios aprobados por Roberto el 2026-12-28 (6.D-G7.1) y ratificados por él en representación del Club,**
responsable del tratamiento. No se ha hecho una revisión jurídica profesional.

**J1 / R1. Bases jurídicas**

| Finalidad | Base | Por qué |
|---|---|---|
| Avisar a cada participante de su inscripción, sus partidos, su calendario y su fase de Copa | Ejecución de la relación deportiva (art. 6.1.b RGPD) | Son los avisos propios necesarios para la actividad en la que se ha inscrito |
| Informar a quien se retira de su propia retirada | Ejecución de la relación deportiva | Es una decisión registrada sobre su participación |
| Comunicar esa retirada al resto de la categoría | Interés legítimo (art. 6.1.f) | Difunde la situación de una persona a otras |
| Mostrar novedades generales y guardar la fecha de la última mostrada | Interés legítimo | No es necesario para participar |

Sin comunicaciones comerciales ni canales externos. Valoración del interés legítimo:

| | Retirada comunicada a los demás | Novedades generales |
|---|---|---|
| **Finalidad** | Que quienes compiten conozcan un cambio que altera su calendario y su clasificación | Mantener informadas a las cuentas registradas de la actividad del Club |
| **Necesidad** | La web muestra el efecto, pero solo a quien entra a mirarlo. Un aviso genérico, sin nombre, sería menos intrusivo; se descarta en categorías públicas porque el nombre ya figura en su competición | Sin la fecha no se puede indicar que hay algo nuevo. Se guarda una sola por cuenta, no qué se abre |
| **Proporcionalidad** | Una vez, solo a la categoría, sin el motivo y sin nombre en categorías no públicas | Contenido ya público e igual para todas las cuentas, sin perfiles ni envíos |
| **Impacto** | En una categoría pequeña se puede deducir de quién se trata | Bajo: revela, como mucho, hasta qué novedad ha llegado la cuenta |
| **Menores** | Pesa más su interés: su retirada puede tener causas sensibles. Por eso no se da el motivo y, en individuales, figura como `Participante` sin autorización vigente. En dobles hay una [limitación](#limitaciones-de-privacidad-que-deben-resolverse) | No se les dirige nada específico ni comercial |
| **Resultado** | Favorable, condicionado a cuidar los nombres de las parejas y a poder atender una oposición | Favorable, condicionado a poder atender una oposición |

**J1 / R2. Derecho de oposición**

Atención individual, sin ajustes de notificaciones. Unas preferencias configurables quedan como posible
mejora futura. Procedimiento:

1. **Recibir** la solicitud en el correo o el domicilio que indica la [política de privacidad](../legal/privacidad.md),
   y anotar la fecha.
2. **Identificar** a la persona con lo mínimo necesario. Si es menor, comprobar quién puede actuar por él.
3. **Concretar** a qué se opone: su nombre en un aviso de retirada, recibir avisos de otros o las novedades.
4. **Valorar** su situación. El Club deja de tratar los datos salvo que acredite motivos imperiosos que prevalezcan.
5. **Aplicar** la medida disponible:

   | Solicitud | Qué se puede hacer hoy |
   |---|---|
   | Menor nombrado individualmente | Retirar su autorización de identidad pública. Pasa a `Participante` también en los avisos ya enviados y en toda la web |
   | Persona adulta nombrada individualmente | Cambiar su alias. Solo sustituye el nombre visible; no hay una opción anónima |
   | Que no se comunique una retirada concreta | **Nada viable.** Registrar la retirada genera siempre el aviso |
   | No recibir avisos de retiradas de otros | **Nada viable** |
   | No recibir novedades o no guardar su fecha | **Nada viable** |

6. **Responder** en el plazo de un mes, también si no se puede aplicar la medida, y registrar la decisión sin
   copiar el contenido de los avisos.

Desactivar la cuenta detiene todo, pero impide usarla. No es una forma de atender la oposición, salvo que la
persona lo pida expresamente.

**J2 / R5. Conservación**

- **Objetivo:** seis meses desde la creación, leídos o no. Limpieza manual mensual por el administrador
  responsable, con el [procedimiento del runbook](27-production-readiness-and-deployment-runbook.md#limpieza-manual-de-notificaciones).
  Sin scheduler ni automatización.
- **Datos activos:** entre seis y unos siete meses. Si se omite una limpieza, más.
- **Copias de seguridad:** lo eliminado puede seguir en ellas hasta unos doce meses más, por las doce copias
  mensuales que conserva el job. En total, cerca de diecinueve meses desde la creación. Las copias protegidas a mano no caducan solas.
- **`club_update_views`:** mientras exista la cuenta. Se elimina con ella.
- **Cuentas con jugador asociado o con historial deportivo:** el panel no permite eliminarlas, solo desactivarlas.
  Sus avisos siguen el plazo ordinario, y la fecha de consulta permanece sin un final definido.

**J3 / R3. Menores**

- No se amplían los datos del registro. **El Club no conoce necesariamente la edad** de una cuenta sin perfil
  deportivo, ni la de un perfil sin fecha de nacimiento.
- **Con consentimiento:** la identidad pública de menores y, cuando proceda, las imágenes. Por debajo de 14 años
  lo prestan sus representantes.
- **Sin consentimiento:** las notificaciones, que se apoyan en la relación deportiva o en el interés legítimo.
  El límite de 14 años no las hace lícitas ni ilícitas por sí solo, pero obliga a ponderar con más cuidado.
- Los avisos llegan solo a la cuenta del menor. No hay cuentas de representantes.
- **Cuestión independiente:** revisar la [gestión de cuentas de menores](06-roadmap.md#privacidad-de-las-notificaciones-pendientes).

**J3 / R4. Política de privacidad**

La versión `1.3.0` está ratificada y publicada el 28/12/2026. Se contrastó con el código el 2026-12-28:

| Afirmación | Resultado |
|---|---|
| Datos guardados, tipos de aviso y destinatarios | Coincide |
| La retirada no indica el motivo y no identifica a nadie en categorías no públicas | Coincide |
| Un menor sin autorización figura como «Participante» | Solo en individuales. **Texto corregido:** en dobles se muestra el nombre de la pareja |
| Los avisos y la fecha se eliminan con la cuenta | Coincide, pero algunas cuentas solo se pueden desactivar. **Texto completado** |
| Seis meses, con revisión mensual | Depende de ejecutar la limpieza |

Cookies, el aviso legal y los avisos de formularios no cambian.

#### Limitaciones de privacidad que deben resolverse

1. **Oposición sin mecanismo.** Los tres casos «Nada viable» no se pueden cumplir hoy. Una solicitud procedente
   exigirá una intervención técnica en un bloque propio, dentro del plazo de respuesta.
2. **Nombre de las parejas.** Al crear una pareja sin escribir su nombre, el sistema usa el alias de cada jugador
   o, si no tiene, **su nombre y apellidos**. No comprueba si es menor ni si hay autorización. Ese nombre se
   muestra en la competición pública y, por tanto, en los avisos de retirada. Es anterior a las notificaciones.
   Mientras no se corrija, hay que escribir siempre un nombre de pareja que no identifique a menores sin
   autorización. El panel no permite renombrar una pareja ya creada. La consulta en producción
   que confirmó Roberto devolvió cero equipos con menores según su fecha de nacimiento. No cubre a quien no la tenga
   registrada ni a las parejas futuras, y **el defecto sigue sin corregir**.

### 12.11. Decisiones aprobadas

Aprobadas por Roberto y ChatGPT el 2026-12-27.

| # | Decisión |
|---|---|
| A1 | **Destinatarios:** los de [12.3](#123-acontecimientos-privados-y-destinatarios), sin cuentas inactivas ni avisos sobre acciones propias |
| A2 | **Alcance inicial:** exclusivamente los ocho acontecimientos de 12.3. La aceptación de inscripciones tiene especial interés |
| A3 | **Entrega best effort:** tras la confirmación definitiva, sin duplicados, con fallos aislados y registrados sin datos personales innecesarios. Se acepta perder un aviso si el proceso falla después del commit. Sin outbox, broker, colas persistentes ni recuperación automática |
| A4 | **Partidas no públicas:** 6.D.3 corrige el acceso al detalle para usuarios autenticados y autorizados, sin relajar la API pública |
| A5 | **Reprogramaciones:** sus avisos se aplazan y se incorporan con la evolución de [5.7-D](06-roadmap.md#notificaciones-y-57-d), tras la evaluación de Roberto |
| A6 | **Web Push y recordatorios:** salen del plan activo, sin fecha. No se anticipan service workers, manifest PWA, suscripciones, workers, scheduler ni preferencias |
| A7 | **Campeonatos (H6):** la fecha de publicación se resuelve en 6.D.4, sin anticipar migraciones |
| A8 | **Zona horaria (H7):** debe corregirse antes de introducir avisos que dependan de los plazos |

Decisiones de 6.D.3-b, aprobadas el 2026-12-27. Cierran las cuestiones que dejó
abiertas la auditoría:

| # | Decisión |
|---|---|
| D1 | **Calendario:** se avisa cuando está disponible por primera vez para el participante, también en categorías no públicas. No se repite al regenerar y sí se avisa a quien se incorpora |
| D2 | **Quién se retira:** recibe también el aviso, igual que los dos miembros de una pareja, salvo que ejecutaran ellos la operación |
| D3 | **Privacidad de la retirada:** un único aviso por retirada y destinatario, sin motivo. En categorías públicas se nombra según la identidad pública vigente; en las no públicas no se identifica a nadie ante los demás |
| D4 | **Archivo de categorías:** no genera avisos. Una comunicación agregada queda como mejora futura |

### 12.12. Resolución de las 20 cuestiones

Clasificación de la auditoría con el resultado aprobado. Ninguna queda como
**Bloqueante** para 6.D.3-a.

| # | Clasificación | Resultado |
|---|---|---|
| 1 | Decisión de producto | Aprobada (A1) |
| 2 | Decisión de producto | Aprobada: `postponed` y `cancelled`, y un único aviso por retirada de Liga. El archivo no avisa (D4) |
| 3 | Aplazada | Se incorpora con 5.7-D (A5) |
| 4 | Decisión de producto | Aprobado avisar de la disponibilidad efectiva (A2), con el criterio de D1 |
| 5 | Resuelta técnicamente | Inserción de semifinales, final o tercer puesto. Incluida en el alcance (A2) |
| 6 | Resuelta técnicamente | Lo público desaparece por consulta; lo privado se conserva y muestra el estado vigente |
| 7 | Decisión de producto | Propuesta para 6.D.4: noticias, sin fuente nueva |
| 8 | Resuelta técnicamente | Contadores separados |
| 9 | Sustituida en 6.D.4-b | Mismas novedades para todas las cuentas activas, sin registro de lectura |
| 10 | Resuelta técnicamente | Notificador explícito tras `run()` con `DB::afterCommit` |
| 11 | Decisión de producto | Aprobada: se acepta la pérdida residual (A3) |
| 12 | Resuelta técnicamente | UUIDv5 en la clave primaria |
| 13 | Resuelta técnicamente | Tabla estándar, con borrado explícito al eliminar el usuario |
| 14 | Resuelta técnicamente | Por consulta. Solo los recordatorios persistentes necesitan scheduler |
| 15 | Resuelta técnicamente | Síncrono suficiente para el primer alcance; volumen real sin medir |
| 16 | Resuelta técnicamente | Eventos de uso, con intervalo mínimo |
| 17 | Resuelta técnicamente | Tipo y datos |
| 18 | Validación jurídica | J1 |
| 19 | Validación jurídica | J3 |
| 20 | Validación jurídica | J2 y J3 |

### 12.13. Plan aprobado

Los sub-bloques de 6.D.3 y 6.D.4 están implementados en local.

| Sub-bloque | Contenido | Capas y archivos previstos | Depende de |
|---|---|---|---|
| 6.D.3-a | Núcleo, avisos de resultado, discrepancia y resolución, y API personal | Migración estándar; `Notifications/`; servicio notificador; `MatchResultReportService`, `MatchResultService`; borrado de usuario; controlador, Resource, rutas y contrato | — |
| 6.D.3-b | Aplazamiento, cancelación, retirada, inscripciones, calendario, clasificación y gestión de retención | Los servicios de 12.3; transacción y bloqueo en `ChampionshipRegistrationRequestService` (H3); comando de limpieza | 6.D.3-a |
| 6.D.3-c | Campana, contador, panel, historial y acceso a partidas no públicas (A4) | `features/notifications/`, `Navbar`, `App.jsx`, `seoManifest.js`, `MatchDetails.jsx` | 6.D.3-a |
| 6.D.3-d | Consolidación: aislamiento entre cuentas y validación funcional | `NotificationsProvider`, `AuthContext`, `ProtectedRoute`, `TournamentDetail.jsx` | 6.D.3-c |
| 6.D.4-a | Novedades públicas, backend. Resuelve H6 | Servicio de consulta, controlador, Resource y contrato | Ninguna técnica. «Próximo cierre» exige corregir H7 |
| 6.D.4-b | Novedades públicas, frontend | `features/notifications/`, `Navbar` | 6.D.3-c, 6.D.4-a |
| 6.D.4-c | Indicador de novedades pendientes | Tabla auxiliar, `ClubUpdateViewService`, `NotificationsProvider`, campana | 6.D.4-b |

**Esfuerzo orientativo.** Tiempo de un agente como el que firma esta auditoría,
con tests dirigidos: 30 a 60 minutos para 6.D.3-a y para 6.D.3-c, 45 a 90 para
6.D.3-b, y 15 a 30 para cada parte de 6.D.4. En total, entre dos y cinco horas.
Es una estimación, no un compromiso. Excluye las decisiones, la revisión humana,
la validación jurídica, la regresión completa y el despliegue, que previsiblemente
marcarán el plazo real.

**Riesgos**

| Riesgo | Mitigación |
|---|---|
| Una excepción del aviso hace parecer fallida una operación válida | Captura total y prueba con fallo provocado |
| Alterar servicios protegidos | Solo se añade la llamada posterior a `run()`; se ejecutan sus tests actuales |
| Exceso de avisos | Alcance cerrado; un aviso por retirada y por calendario, regeneraciones silenciosas |
| Cabecera saturada en móvil | Prueba a 320 y 360 px antes de cerrar 6.D.3-c |
| Una actualización de Laravel | Ya exige revisar las huellas; se añade el canal a esa revisión |

**Recordatorios y Web Push.** Fuera del plan activo (A6). Un recordatorio interno
solo lo ve quien ya ha abierto la web, donde el calendario muestra la misma
información; si se retoman, conviene valorarlos juntos.

### 12.14. Criterios de aceptación y pruebas

6.D.3 se acepta si:

- cada acontecimiento del alcance crea un aviso por destinatario, en
  individuales y en dobles, y ninguno para quien actúa ni para cuentas inactivas;
- la discrepancia resuelta avisa por cualquiera de las dos vías administrativas;
- una retirada crea un solo aviso por miembro de la categoría, sin motivo y sin
  avisos añadidos por cada partida que cancela;
- una inscripción avisa solo si su estado cambia de verdad;
- generar y regenerar el calendario no produce avisos intermedios ni repetidos;
- la clasificación avisa solo a quien figura en los partidos insertados;
- cambiar únicamente la fecha o la pista no avisa;
- un participante autorizado abre su partida no pública y cualquier otro usuario
  sigue recibiendo 404;
- una operación rechazada, fallida o revertida, también dentro de una transacción
  exterior, no crea ninguno;
- repetir la operación o ejecutarla en paralelo no duplica;
- si falla la escritura del aviso, la operación se confirma, la respuesta es de
  éxito y queda registro sin datos personales;
- nadie lee, cuenta ni marca avisos ajenos, y un usuario inactivo no accede;
- un recurso eliminado o inaccesible no rompe la lista ni revela información;
- generar o leer avisos no altera el diario ni el historial deportivo;
- la generación de calendario sigue funcionando tras el cambio, según
  `ScheduleGenerationPrerequisitesTest`;
- React cubre carga, error, vacío, contenido, sesión caducada, teclado y móvil.

6.D.4 se acepta si las novedades respetan la visibilidad efectiva, una noticia
programada aparece al llegar su hora, un resultado reabierto desaparece y no se
crea ninguna fila por usuario ni almacenamiento en el navegador. Desde la
rectificación de 6.D.4-b, además: un visitante no ve la campana ni origina
peticiones, toda cuenta activa recibe lo mismo, el contador y la lectura son solo
personales y los recursos anunciados siguen siendo públicos.

Se ejecutan tests dirigidos en cada sub-bloque. La regresión completa se reserva
para la auditoría global previa a la integración.

### 12.15. Implementación de 6.D.3-a

**Implementado y validado en local el 2026-12-27. Sin desplegar.** La activación en
producción sigue sujeta a J1, J2 y J3. [Pruebas](05-testing.md#6d3-a--núcleo-de-notificaciones),
[arquitectura](02-architecture.md#notificaciones-internas-6d3) y
[contrato API](03-api-contract.md#notificaciones-personales-6d3).

**Acontecimientos cubiertos**

| Tipo | Se genera cuando | Recibe |
|---|---|---|
| `match.result_recorded` | El partido queda validado por un participante, también al coincidir con un reporte antiguo | Participantes, salvo quien actúa |
| `match.result_disputed` | El partido pasa a revisión, también por el flujo antiguo | Participantes, salvo quien actúa |
| `match.dispute_resolved` | El partido sale de `under_review` por cualquiera de las dos vías administrativas | Participantes, salvo quien actúa |

La resolución guarda el estado que dejó. Solo `validated` acredita un resultado: el
editor de partidos también puede dejarlo provisional, programado, aplazado o cancelado.

**Precisiones sobre el diseño de partida**

- **Tabla:** la estándar, con microsegundos en `created_at` y `updated_at`. Sin ellos,
  «marcar todas» podría incluir un aviso no visto creado en el mismo segundo.
- **Identidad:** UUIDv5 del `operation_id` y el usuario. Una operación produce como
  máximo un aviso por persona, aunque 6.D.3-b añada tipos para la misma operación.
- **Colisión:** solo cuenta como entregado si la fila existente es de la misma persona.
  Cualquier otro error se registra.
- **Registro de fallos:** tipo, `operation_id`, clase de excepción y código del driver.
  No se guarda el mensaje, que podría incluir datos.
- **Contexto:** fecha prevista, nombres públicos, categoría y campeonato. El estado y el
  resultado se consultan en el propio partido.

**Limitaciones**

- Si el proceso muere tras el commit, el aviso se pierde (A3).
- La entrega es síncrona y una cuenta bloqueada retrasa la respuesta, con el límite de
  [12.16](#1216-implementación-de-6d3-b).
- Si la organización deja el resultado provisional y lo valida después, la segunda
  operación no avisa: ya no resuelve una discrepancia.
- La migración nueva deja `withdrawals:migrate` bloqueado, como exige su lista cerrada.
  Ya se ejecutó en los dos entornos ([runbook](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate)).

### 12.16. Implementación de 6.D.3-b

**Implementado y validado en local el 2026-12-27. Sin desplegar ni migraciones nuevas.**
La activación en producción sigue sujeta a J1, J2 y J3.
[Pruebas](05-testing.md#6d3-b--acontecimientos-privados-y-retención),
[arquitectura](02-architecture.md#notificaciones-internas-6d3) y
[contrato API](03-api-contract.md#notificaciones-personales-6d3).

**Acontecimientos cubiertos.** Nadie recibe avisos de su propia acción ni con la cuenta
inactiva.

| Tipo | Se genera cuando | Recibe | Identidad |
|---|---|---|---|
| `registration.approved`, `registration.rejected` | El estado guardado cambia de verdad, por Blade (individual o masivo) o API | Solicitante | Una nueva por transición |
| `match.postponed`, `match.cancelled` | El editor administrativo cambia el estado deportivo | Participantes | `operation_id` del diario |
| `league.entry_withdrawn` | Se registra una retirada en Liga | Inscripciones aprobadas de la categoría y quien se retira | Retirada |
| `league.calendar_available` | Se genera o regenera la Liga | Quien figura en el calendario de esa generación y no figuraba en el reemplazado | Categoría |
| `cup.phase_qualified` | Se insertan semifinales, final o tercer puesto | Quien figura en la fase de esa generación y no figuraba en la reemplazada | Categoría y fase |

**Precisiones**

- **Inscripciones (H3).** El cambio de estado se decide con la fila bloqueada: de dos
  aprobaciones simultáneas solo una es una transición. Como cada transición se detecta una
  sola vez, basta una identidad nueva; el estado o la hora podrían confundir dos distintas.
- **Discrepancias.** Si la resolución deja el partido aplazado o cancelado, solo se envía
  `match.dispute_resolved`, que ya incluye el estado.
- **Miembros de la categoría.** Son sus inscripciones aprobadas. No cuentan las pendientes,
  las retiradas con anterioridad ni quien está registrado en dobles sin pareja.
- **Retirada en Liga.** Hoy solo la registra la organización, desde Blade. Por eso el aviso
  llega también a la persona retirada: para ella es una decisión ajena. Se excluye únicamente
  la cuenta que ejecuta la operación. Si quien administra se retira a sí mismo, no recibe
  aviso, y el resto de la categoría sí, incluida su pareja en dobles.
- **Copa.** Quien se ha retirado del cuadro vigente no recibe el aviso aunque su
  enfrentamiento figure en la fase. Su rival sí.
- **Calendario y Copa.** Dentro de la operación solo se anota quién figuraba antes. Por eso
  no hay avisos retroactivos de calendarios anteriores a esta función.
- **Contexto.** Se comprueba al leer. En Copa se muestra el partido vigente de la fase, no
  el que existía al avisar. El calendario deja de mostrarse si la categoría se archiva,
  como en Mi Panel.

**Entrega colectiva.** La primera pasada no espera por ninguna cuenta bloqueada. Después,
todas las bloqueadas **comparten** unos cinco segundos en total, sea cual sea su número.
Desde 6.D.3-c también comparten esa espera las categorías de una misma generación de Liga y
las fases de una misma generación de Copa.
Quien siga bloqueado pierde el aviso, con registro. La aprobación masiva se entrega como
un solo lote. Sustituye a la espera por destinatario de 6.D.3-a.

**Retención.** `notifications:purge` elimina a mano las anteriores a una fecha, leídas o no
([operación](27-production-readiness-and-deployment-runbook.md#limpieza-manual-de-notificaciones)).
Simula por defecto, no tiene plazo predefinido y no está programado. El plazo de seis meses quedó
aprobado después, en 6.D-G7.

**Limitaciones**

- Purgar un aviso elimina también su protección contra duplicados. Ni una retirada repetida
  ni una regeneración directa lo reenvían, porque lo impide el dominio. Sí podría repetirse
  si, tras la purga, se elimina la Copa y se vuelve a generar, o si alguien sale de la Liga
  y se incorpora de nuevo.
- Si falla el primer aviso de calendario o de fase, una regeneración no lo recupera.
- Quien deja de estar clasificado al regenerar una fase conserva el aviso, sin contexto.
- La aprobación masiva aprueba las solicitudes pendientes al empezar. Si otra persona
  rechaza una en ese instante, puede quedar aprobada y generar los dos avisos. Es el
  comportamiento anterior y no se ha cambiado.

### 12.17. Implementación de 6.D.3-c

**Implementado y validado en local el 2026-12-27. Sin desplegar, sin endpoints ni
migraciones nuevos.** La activación en producción sigue sujeta a J1, J2 y J3.
[Pruebas](05-testing.md#6d3-c--interfaz-de-notificaciones-y-partidos-propios) y
[organización del frontend](02-architecture.md#notificaciones-internas-6d3).

**Experiencia**

- **Campana:** en la zona de cuenta, visible sin abrir el menú también en móvil. Muestra
  solo los avisos sin leer, hasta «99+», y ningún número si son cero. Es independiente de
  las acciones pendientes de Mi Panel.
- **Panel:** los seis avisos más recientes, «Marcar todas como leídas» y el enlace al
  historial. Se cierra con Escape, al pulsar fuera, al abrir el menú o al navegar. En móvil
  ocupa el ancho de la cabecera.
- **Historial:** `/player/notificaciones`, privado y no indexable, con la paginación de la API.
- **Leído o no:** se distingue por el texto «Sin leer», el peso del título y el fondo, no
  solo por el color.

**Comportamiento**

- **Contador:** se pide al confirmar la sesión, al cargar un listado y tras marcar un aviso.
  Al navegar o volver a la aplicación se actualiza como mucho una vez por minuto. No hay
  consultas periódicas.
- **Lectura:** abrir el destino marca el aviso sin esperar a la respuesta. Un aviso sin
  destino se marca con su botón. Leer un aviso no resuelve ninguna acción deportiva.
- **Marcar todas:** el límite es el aviso más reciente que ha mostrado esa vista, con su
  `created_at` original. Los posteriores siguen sin leer.
- **Textos:** están reunidos en `notificationPresentation.js`, preparados para ADR-046. Solo
  una resolución `validated` habla de resultado validado. Un tipo desconocido o un recurso no
  disponible muestra un texto genérico.
- **Mi Panel:** la pestaña activa está en la URL (`?tab=`), con una lista cerrada de valores.
  El aviso de inscripción destaca la solicitud, y su enlace recarga los datos.
- **Privacidad:** los avisos solo están en memoria. Al cerrar sesión o cambiar de cuenta se
  descartan, junto con cualquier respuesta pendiente.

**A4, partidos propios no públicos.** `MatchDetails` pide siempre el detalle público. Solo si
responde `404` y hay sesión confirmada, usa el `workflow` autenticado, que ya comprobaba la
participación. El endpoint público no cambia. En ese caso se vuelve a «Mis Partidos», y los
metadatos de la página no incluyen datos del partido.

**Limitaciones**

- Un partido propio no público necesita una petición pública previa, que el navegador anota
  como `404` en su consola.
- Un historial abierto no incorpora los avisos nuevos hasta recargarlo o abrir el panel.
- Otra pestaña no se entera de una lectura hasta su siguiente actualización.

### 12.18. Consolidación de 6.D.3-d

**Cierra las notificaciones privadas en local, el 2026-12-27.** Sin cambios de backend, API,
diseño ni frecuencia de consulta. J1, J2 y J3 siguen siendo condiciones previas a producción.
[Pruebas y validación funcional](05-testing.md#6d3-d--consolidación-de-notificaciones-privadas).

**Validación funcional.** Roberto validó en local, con sesiones independientes, inscripciones,
calendario, resultados, discrepancias, retiradas, lectura y experiencia general.

**I1, estado operativo del contador. Confirmado y corregido.** El orden de las lecturas y las
escrituras en curso sobrevivían al cambio de cuenta. Una escritura pendiente de la cuenta
anterior podía bloquear la misma en la nueva, descartar su contador o pedir otro. Ahora cada
sesión tiene su propio estado operativo, y una función de una sesión anterior no puede originar
peticiones.

**I2, cambio de cuenta desde otra pestaña. Confirmado y corregido.** La cuenta anterior seguía
visible durante la comprobación, y también si esta fallaba. Además, una respuesta tardía podía
escribir su perfil sobre la cuenta nueva o tras cerrar sesión. Ahora:

- la cuenta mostrada se retira antes de preguntar al servidor; si falla, se ofrece reintentar;
- solo la sesión vigente puede cambiar los datos de la cuenta;
- las rutas protegidas se vuelven a montar con cada cuenta, incluida Mi Panel;
- el estado de la inscripción propia en el detalle de campeonato pertenece a la cuenta que lo
  consultó.

Una pestaña anónima no se interrumpe mientras comprueba la sesión.

**Limitaciones aceptadas**

- El contador puede tardar hasta un minuto en actualizarse al cambiar de pestaña. Abrir la
  campana muestra siempre los avisos vigentes. Es la estrategia prevista.
- Si otra pestaña vuelve a entrar con la misma cuenta, la vista privada se recarga y se pierde
  un formulario sin enviar: hasta preguntar no se sabe que es la misma.
- **Deuda, resuelta en AUTH-1**
  ([ADR-067](07-decisions.md#adr-067--peticiones-ligadas-a-su-sesión-y-sin-reintentos-automáticos)):
  el cliente HTTP no vinculaba cada petición a su sesión. Un `401` tardío de la cuenta
  anterior podía cerrar en la interfaz la sesión nueva, y una escritura rechazada con `419`
  se repetía con la sesión vigente. Además, en `TournamentDetail.jsx` una operación pendiente de
  una sesión de la cuenta A podía afectar a otra sesión posterior de A, tras pasar por B. Era
  anterior a 6.D.

### 12.19. Implementación de 6.D.4-a

**Backend de novedades públicas, implementado y validado en local el 2026-12-27.** Incluye una
migración aditiva y ningún cambio de frontend ni de las notificaciones privadas.
[Contrato](03-api-contract.md#novedades-públicas-6d4-a),
[arquitectura](02-architecture.md#novedades-públicas-6d4-a) y
[pruebas](05-testing.md#6d4-a--novedades-públicas-backend).

**Contenido.** Noticias, también programadas, campeonatos, categorías y resultados oficiales de
Liga y Copa. Los comunicados del club son noticias. No crea filas, contadores ni estados de lectura.

**H6, resuelto** con la fecha de primera publicación
([ADR-066](07-decisions.md#adr-066--fecha-de-primera-publicación-y-novedades-públicas-por-consulta)):

| Situación | Novedad |
|---|---|
| Crear en privado, o editar | Ninguna |
| Publicar, o crear ya público | Aparece con esa fecha |
| Ocultar la entidad, su campeonato o su temporada | Desaparece en la siguiente consulta |
| Volver a publicar la entidad o su padre | Reaparece con la fecha original |
| Registro público anterior a la migración | Ninguna: su fecha es desconocida |
| Registro anterior que se oculta y se republica | Aparece con la fecha de esa republicación |
| Registro anterior visible por primera vez al publicar su padre | Ninguna |
| Mover un campeonato a otra temporada | Conserva su fecha |

**Limitaciones**

- Publicar a la vez un campeonato y varias categorías produce una novedad por cada una. Agruparlas
  queda a la valoración visual de Roberto.
- Los resultados oficiales y las noticias anteriores conservan su fecha real, por lo que sí
  aparecen desde el primer día, en su posición cronológica. No hay límite de antigüedad.
- Una noticia se programa en UTC, como indica su formulario.
- Aperturas y cierres de inscripción siguen fuera por
  [H7](06-roadmap.md#zona-horaria-de-los-plazos-de-inscripción).

J1, J2 y J3 siguen siendo condiciones previas a producción.

### 12.20. Implementación de 6.D.4-b

**Notificaciones generales en la campana, implementadas y validadas en local el 2026-12-27.** Sin
migraciones, tablas ni rutas nuevas, y sin cambios en las reglas de destinatarios.
[Pruebas](05-testing.md#6d4-b--notificaciones-generales-en-la-campana).

**Rectificación aprobada por Roberto**
([ADR-065](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales)).
Las novedades se dirigen a la comunidad registrada, no a cualquier visitante:

| Perfil | Campana | Generales | Personales | Sección inicial |
|---|---|---|---|---|
| Visitante | No | No | No | — |
| Cuenta activa sin perfil de jugador | Sí | Sí | Según destinatario | Novedades del club |
| Cuenta activa con perfil de jugador | Sí | Sí | Según destinatario | Personales |

Con avisos personales sin leer, cualquier cuenta empieza en «Personales». La sección se decide al
abrir: un contador que llega después no la cambia. No se guarda la preferencia.

**Novedades del club**

- Muestra las novedades recibidas, hasta 20, con título, contexto, fecha y enlace. La fecha se
  rotula como de publicación u oficialización, para no confundirla con una fecha deportiva.
- No tiene lectura, «Sin leer», contador ni historial. Todo eso es de la sección personal.
- Se consulta al abrir su sección. No se consulta al navegar ni periódicamente.
- Un resultado de Liga enlaza a la clasificación y uno de Copa a su página, que ya muestran el
  resultado oficial.
- Un tipo desconocido muestra «Novedad del club». Un destino inválido se muestra sin enlace.

**Limitaciones**

- Con el panel abierto no se refleja una ocultación hasta volver a abrirlo. El enlace lleva
  entonces a la página habitual de recurso no disponible.
- Una publicación simultánea de un campeonato y sus categorías muestra una novedad por cada uno.
  Roberto decidirá si conviene agruparlas.

Siguen pendientes H7, y J1, J2 y J3, previas a producción. La
[asociación entre peticiones y sesión](06-roadmap.md#asociación-entre-peticiones-y-sesión-del-cliente)
se resolvió después, en AUTH-1.

### 12.21. Implementación de 6.D.4-c

**Indicador de novedades generales pendientes, implementado y validado en local el 2026-12-27.**
Aceptado, con validación funcional de Roberto.
[Pruebas](05-testing.md#6d4-c--indicador-de-novedades-pendientes) y
[contrato](03-api-contract.md#novedades-públicas-6d4-a).

Roberto validó 6.D.4-b y detectó que una noticia nueva no se advertía desde la campana. Aprobó
[una excepción acotada](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales):
una sola referencia de consulta por cuenta, sin lectura por novedad.

| Pendiente | Campana | Sección inicial |
|---|---|---|
| Nada | Sin indicador | Según perfil, como antes |
| Solo generales | Punto sin número | Novedades del club |
| Solo personales | Contador | Personales |
| Ambas | Contador y punto | Personales |

El punto aparece también en la pestaña «Novedades del club».

**Cuándo se apaga.** Al mostrarse la lista, la interfaz confirma la fecha de la primera novedad y
el servidor responde si queda algo posterior. Abrir la campana, ver las personales o un fallo de
carga o de confirmación no lo apagan. La siguiente apertura de la sección lo reintenta.

**Cuándo se enciende.** Se actualiza con el contador: al iniciar sesión, al abrir la campana y, como
mucho una vez por minuto, al navegar o volver a la pestaña. Vale para todos los dispositivos.

**Semántica temporal.** Las cinco fuentes tienen precisión de segundos. La referencia incluye su
segundo completo, porque excluirlo dejaría el punto encendido tras consultar.

**Limitaciones de la referencia única.** Son excepcionales y no ocultan contenido: la novedad está
en la lista, pero no enciende el punto si:

- se publica en el mismo segundo que la más reciente ya mostrada, después de cargarla;
- su operación tarda en confirmarse, y entretanto se consulta otra novedad de fecha posterior;
- estaba oculta al consultar y reaparece con una fecha original anterior a la referencia.

Las noticias y resultados oficiales anteriores encienden el punto en la primera sesión de cada
cuenta, hasta que consulte la sección.

### 12.22. Aceptación técnica conjunta

**Las notificaciones personales y generales superan la regresión integral local del 2026-12-27.**
[Resultados](05-testing.md#6d-g1--regresión-integral-previa-a-la-auditoría). Sin cambios
funcionales en las notificaciones.

**La [auditoría global independiente](05-testing.md#6d-g2--auditoría-global-independiente) dio después NO-GO** por
G2-B1, un defecto del cliente de autenticación, no de las notificaciones. Les afectaba porque marcar
avisos como leídos y confirmar novedades dependen de que la escritura lleve el token de la cuenta
mostrada. Está corregido en [AUTH-2](05-testing.md#auth-2--token-propio-para-entrar-y-registrarse), aceptado provisionalmente.

**[6.D-G3](05-testing.md#6d-g3--resolución-de-hallazgos) resuelve en local cuatro hallazgos no bloqueantes,** aceptado:

- **G2-N1:** la primera fecha de lectura se conserva aunque coincidan varios marcados.
- **G2-N2:** una publicación que coincide con la ocultación de su padre se rechaza y no queda fechada.
- **G2-N4:** una confirmación solapada con otra petición no decide el punto: se vuelve a preguntar una
  vez. Sin solapamiento no hay consultas nuevas.
- **G2-N6:** los destinatarios de un calendario o de una fase de Copa salen de su propia generación, con
  la exclusión de quien la ejecutó.

**[6.D-G4](05-testing.md#6d-g4--validación-integral-definitiva) supera la regresión integral
definitiva** sobre `4ca6f55`, el 2026-12-28. Es una aceptación técnica en local: no autoriza staging ni
producción.

**G2-N5 sigue abierto:** tras reasignar un jugador, el enlace de un aviso de inscripción puede no
mostrar la solicitud. Su aplazamiento quedó aceptado después, en [12.23](#1223-cierre-previo-a-producción).

**Límites que se mantienen:**

- las cuentas de una entrada se leen al entregar. Si otra operación la elimina o cambia su pareja antes,
  el aviso llega a quien la compone en ese momento, o a nadie;
- una lectura del indicador iniciada antes que la confirmación se descarta. Si el servidor la calculó
  después de una publicación simultánea, el punto espera al siguiente refresco;
- si falla la lectura adicional de G2-N4, el punto conserva su valor hasta el siguiente refresco.

**Riesgo residual.** En un navegador compartido, el historial puede mostrar avisos de otra cuenta si las
cookies cambian sin que llegue el aviso entre pestañas. Su aceptación definitiva está
[pendiente](05-testing.md#6d-g2--auditoría-global-independiente).

Se mantienen las limitaciones de los apartados anteriores y estas condiciones para producción:

- J1, J2 y J3, con la situación de [12.23](#1223-cierre-previo-a-producción);
- aplicar las tres migraciones antes de activar el backend nuevo;
- G2-P1 a P4, de la auditoría, con sus [evidencias exigibles](05-testing.md#6d-g2--auditoría-global-independiente).

H7 y las funciones aplazadas quedan fuera de este cierre.

### 12.23. Cierre previo a producción

**Situación previa al despliegue.** El resultado está en [12.24](#1224-cierre-definitivo).

**6.D-G7, 2026-12-28.** La [integración en `develop` y el despliegue de staging](05-testing.md#6d-g7--cierre-de-staging-y-preparación-de-producción)
están completados sobre `db80b6f`.

**G2-N5, aplazado definitivamente.** Roberto lo acepta como mejora futura e independiente de Mi Panel. **No está
corregido:** tras reasignar un jugador, el enlace de un aviso de inscripción puede no mostrar la solicitud.
El endpoint responde con el alcance correcto y no se expone información de otra cuenta.

**Riesgo residual de lecturas entre pestañas. Aceptado por Roberto, no corregido.** El 2026-12-28 aceptó
expresamente el riesgo técnico para esta versión y no lo considera bloqueante. Después lo ratificó en representación
del Club, como responsable del tratamiento. La
[descripción de la auditoría](05-testing.md#riesgo-residual-de-lecturas) no cambia.

| Aspecto | Contenido |
|---|---|
| Alcance | Un mismo navegador, con las cookies compartidas por dos cuentas. No hay acceso entre navegadores independientes ni para quien solo tiene la sesión de otra persona |
| Circunstancias | Una pestaña sigue mostrando a A, las cookies pasan a B y una lectura sale antes de que la pestaña se entere, o el aviso entre pestañas se pierde |
| Consecuencias | Bajo el nombre de A pueden verse avisos y contexto deportivo de B, o sus inscripciones, con estado de solicitud y de pago. Puede durar hasta la siguiente resincronización. Es más delicado en un equipo compartido con menores |
| Mitigaciones | El servidor autoriza siempre a la cuenta real de la petición. Las escrituras llevan el token de la cuenta mostrada y se rechazan si no coincide. El cambio de sesión se avisa entre pestañas, y la cuenta anterior se retira antes de preguntar al servidor |
| Límite de la recarga | Recargar el navegador sincroniza la interfaz con la sesión vigente. No evita ni revierte una exposición anterior |
| Recomendación de uso | En un equipo compartido, cerrar la sesión y las demás pestañas antes de que entre otra persona |
| Resolución futura | Vincular las respuestas privadas sensibles a la identidad que las pidió y descartarlas si no coincide. Es [deuda técnica](06-roadmap.md#deuda-técnica-conocida) de autenticación y aislamiento de sesiones, sin bloque iniciado |

**Condiciones para producción**

| Condición | Estado |
|---|---|
| G2-P1, esquema antes del tráfico | Cerrada: el mantenimiento persistió y las migraciones se aplicaron y comprobaron |
| G2-P2, recuperación compatible con los datos | Cerrada con el límite escrito: hacia delante desde la reapertura. No se ha ensayado la vuelta atrás, que queda descartada |
| G2-P3, fotos y CORS | Aceptación funcional general, sin evidencia específica de estas comprobaciones |
| G2-P4, J1 a J3 | [Criterios R1 a R5](#1210-privacidad) ratificados. Consulta de parejas con menores: cero casos |

Los pasos son los del [runbook](27-production-readiness-and-deployment-runbook.md#despliegue-de-notificaciones-en-producción).

### 12.24. Cierre definitivo

**6.D cerrado el 2026-12-28.** Desplegado en producción con `fc64be7` y aceptado funcionalmente por Roberto.
[Evidencias y límites](05-testing.md#6d-g8--despliegue-en-producción-y-cierre-de-6d) y
[registro del despliegue](27-production-readiness-and-deployment-runbook.md#ejecución-del-28-de-diciembre-de-2026).

**En producción**

- Avisos personales de resultados, discrepancias, aplazamientos, cancelaciones, inscripciones, retiradas, calendario de
  Liga y fases de Copa, con contador, panel e historial.
- Novedades generales para cuentas activas, con un indicador sin número.
- Solo dentro de la web. Sin correo, Web Push ni comunicaciones comerciales.

**Operación.** [Limpieza manual mensual](27-production-readiness-and-deployment-runbook.md#limpieza-manual-de-notificaciones), con un
objetivo de seis meses. La primera útil será en julio de 2027. No se ha ejecutado ninguna.

**Limitaciones vigentes**

- La entrega es best effort: un aviso puede perderse si el proceso falla después de confirmar la operación.
- El [aislamiento de lecturas entre pestañas](#1223-cierre-previo-a-producción) no es completo.
- Hay [oposiciones que no se pueden cumplir](#limitaciones-de-privacidad-que-deben-resolverse) y nombres automáticos de pareja que
  pueden identificar a un menor.
- G2-N5: tras reasignar un jugador, el enlace de un aviso de inscripción puede no mostrar la solicitud.
- La generación de avisos personales en producción se comprobará con la actividad real.

Lo aplazado está en el [roadmap](06-roadmap.md#ampliaciones-de-notificaciones-aplazadas) y no se reactiva por este cierre.

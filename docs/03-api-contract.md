# Contrato API — Galotxas

## Propósito

Este documento describe el contrato actual de la API REST de Galotxas y las decisiones que afectan a su evolución.

No pretende sustituir una especificación OpenAPI. Su objetivo es documentar los principios del contrato utilizados por el proyecto y el estado real de la API.

---

# 1. Principios

- La API es el contrato entre backend y consumidores.
- El backend controla el dominio.
- Los consumidores no deben depender de modelos Eloquent.
- Los cambios incompatibles deben realizarse de forma planificada.
- La estabilidad del contrato tiene prioridad sobre cambios cosméticos.

---

# 2. Consumidores actuales

Actualmente la API es utilizada por:

- Frontend React.
- Herramientas de pruebas.
- Clientes HTTP de desarrollo.

En el futuro podrán añadirse aplicaciones móviles u otras integraciones.

---

# 3. Versionado

La API se expone actualmente bajo:

`/api/v1`

Los cambios incompatibles deberán introducirse mediante una nueva versión cuando resulte necesario.

Las páginas `/legal/aviso-legal`, `/legal/privacidad` y `/legal/cookies` no son
endpoints API. React las obtiene de una proyección build-time de `legal/`; no se
crean rutas Laravel, Resources ni páginas CMS para estos textos. El formulario
de Contacto continúa condicionado por `GET /contact/config` y desactivado por
defecto.

---

# 4. Estado actual del contrato

Actualmente la API refleja una fase de consolidación.

El proyecto mantiene compatibilidad con los consumidores existentes mientras evoluciona progresivamente hacia un contrato más homogéneo.

Situación actual:

- conviven endpoints completamente serializados mediante Resources con otros heredados;
- existen respuestas que todavía no siguen un formato completamente uniforme;
- el proyecto utiliza actualmente nombres de campos en `snake_case`;
- no existe todavía un envelope completamente homogéneo para todas las respuestas;
- la prioridad es mantener la compatibilidad con el frontend antes que realizar cambios puramente estéticos.

La normalización completa del contrato constituye una fase específica del roadmap.

---

## Inventario de rutas verificado

El inventario siguiente corresponde a `backend/routes/api.php` y a la salida de `php artisan route:list` revisada en DOC-1. Todas las rutas se sirven bajo `/api/v1`.

### Rutas públicas y autenticación

| Método | Ruta | Salida principal |
|---|---|---|
| `GET` | `/auth/csrf` | `data.csrf_token`; inicia la sesión SPA anónima (modo sesión, ver "Sesión SPA") |
| `POST` | `/auth/session/login` | login de la SPA: `user`, `player` y `csrf_token`; sin PAT; cookie de sesión SPA |
| `POST` | `/auth/session/register` | registro de la SPA; exige declaración general versionada; `201`; autentica; sin PAT |
| `POST` | `/auth/session/logout` | cierra la sesión SPA actual y devuelve un `csrf_token` nuevo |
| `POST` | `/auth/register` | endpoint **legacy** de compatibilidad Bearer, bajo `RequireLegacyBearerIssuance`: con la emisión apagada (estado normal) responde `403` y no crea cuenta; sólo con la emisión explícitamente `true` exige declaración general versionada y devuelve token Bearer, usuario y perfil `null` |
| `POST` | `/auth/login` | endpoint **legacy** de compatibilidad Bearer, bajo `RequireLegacyBearerIssuance`: `403` con la emisión apagada (estado normal); con la emisión `true` devuelve token Bearer, usuario y `PlayerProfileResource` opcional |
| `POST` | `/auth/forgot-password` | mensaje genérico sin enumerar emails |
| `POST` | `/auth/reset-password` | mensaje controlado o error `422` |
| `GET` | `/seasons` | colección `SeasonResource` |
| `GET` | `/seasons/{season}/image` | portada pública efectiva por ruta estable |
| `GET` | `/seasons/{season}/image/{width}` | variante publicada por manifest válido |
| `GET` | `/championships` | colección `ChampionshipPublicResource` |
| `GET` | `/championships/{championship}` | `ChampionshipPublicResource` |
| `GET` | `/championships/{championship}/image` | portada pública efectiva por ruta estable |
| `GET` | `/championships/{championship}/image/{width}` | variante publicada por manifest válido |
| `GET` | `/championships/{championship}/ranking` | colección `ChampionshipRankingResource` |
| `GET` | `/categories/{category}` | `CategoryPublicResource` |
| `GET` | `/categories/{category}/image` | portada pública efectiva por ruta estable |
| `GET` | `/categories/{category}/image/{width}` | variante publicada por manifest válido |
| `GET` | `/categories/{category}/official-results` | `PublicCategoryOfficialResultsResource` con Liga/Copa vigentes o `null` |
| `GET` | `/categories/{category}/standings` | colección `CategoryRankingResource` |
| `GET` | `/categories/{category}/schedule` | colección `CategoryScheduleRoundResource` |
| `GET` | `/matches/{gameMatch}` | `PublicMatchResource` |
| `GET` | `/cms/pages` | colección `PublicCmsPageSummaryResource` |
| `GET` | `/cms/pages/{slug}` | `PublicCmsPageResource` o `404` |
| `GET` | `/school` | `PublicSchoolResource` o `data: null` |
| `POST` | `/school/enrollments` | confirmación genérica sin datos personales |
| `GET` | `/sponsors` | colección efectiva de `PublicSponsorResource` |
| `GET` | `/sponsors/{sponsor}/logo` | logo efectivo por ruta estable; binario local o redirect temporal |
| `GET` | `/sponsors/{sponsor}/logo/{width}` | variante efectiva validada por manifest |
| `GET` | `/news/{slug}/image` | portada de noticia efectiva por ruta estable |
| `GET` | `/news/{slug}/image/{width}` | variante de noticia validada por manifest |
| `GET` | `/news/{slug}/social/{version}` | portada JPEG para redes de una noticia efectiva; 60 peticiones por minuto e IP |
| `GET` | `/news/{slug}/images/{image}` | imagen interior citada por una noticia por bloques efectiva |
| `GET` | `/news/{slug}/images/{image}/{width}` | variante de imagen interior validada por manifest |
| `GET` | `/seasons/{season}/ranking` | colección `ChampionshipRankingResource` |
| `GET` | `/rankings/all-time` | colección `AllTimeRankingResource` |

Limiters de autenticación: login legacy y de sesión SPA, `auth.login`, 5/min (email|IP); registro legacy y de sesión SPA, `auth.register`, 5/min (IP); olvidar/restablecer contraseña, `auth.password`, 5/min (email|IP); `GET /auth/csrf` y `POST /auth/session/logout`, `auth.session-bootstrap`, 30/min (IP). Las rutas públicas de lectura no usan estos limiters sensibles.

`POST /auth/forgot-password` conserva exactamente el mismo `200` genérico para
cuentas existentes, inexistentes y fallos del transporte de correo. Un fallo de
entrega invalida el token recién emitido y genera únicamente evidencia interna
saneada, sin correo, token, credencial ni detalle del proveedor en la respuesta
o el contexto del log.

Las lecturas deportivas públicas aplican visibilidad efectiva antes de filtros y serialización:

- `/seasons` exige `season.is_public` y filtra campeonatos y categorías anidados por toda su jerarquía;
- los listados, detalle y ranking de campeonato exigen campeonato y temporada públicos;
- el ranking de temporada exige temporada pública y omite partidos de campeonatos o categorías privados;
- detalle, standings, schedule y resultado oficial de categoría exigen categoría, campeonato y temporada públicos;
- el detalle de partido exige una categoría y toda su rama pública;
- el ranking histórico sólo agrega partidos de ramas efectivamente públicas.

Los listados conservan orden, filtros, campos y envelopes. Un acceso directo que no cumpla la jerarquía responde `404`; `is_public` no se serializa en ningún Resource público. El estado operativo no participa en esta decisión, por lo que los estados públicos admitidos anteriormente continúan admitidos.

### Calendario público común para Liga y Copa

`GET /api/v1/categories/{category}/schedule` continúa siendo el único contrato
público de calendario de categoría. Las rondas se ordenan por `order` e `id` y
los partidos por `id`. Cada ronda incluye los campos existentes y añade la
clasificación estructural `phase` y `stage`:

- Liga: `type=league`, `phase=league`, `stage=matchday`;
- Copa: `type=cup`, `phase=cup` y uno de `semifinal`, `final` o
  `third_place`.

Cada partido conserva `home_entry`, `away_entry`, fecha, pista y estado. Los
tanteos sólo tienen valor público cuando el partido está `validated`; en los
demás estados son `null`. `winner_entry` también es `null` salvo en un partido
validado con ganador y, cuando existe, usa exclusivamente la allowlist
de `PublicCompetitionEntryResource`:

```json
{
    "entry_type": "player",
    "public_display_name": "Pilotari Blau"
}
```

No se publican `winner_entry_id`, `submitted_by`, `validated_by`, reportes ni
datos internos de jugador o equipo. El frontend reconoce las fases de Copa por
`stage`, omite de forma cerrada cualquier stage desconocido y puede presentar
`winner_entry` como ganador del partido validado. Ese dato no proclama ni
sustituye al campeón oficial de Copa, que React obtiene exclusivamente de
`officialResults.cup.champion` tras consumir `official-results`.

Los partidos de Copa acreditada añaden `cup_sporting_state` en el calendario
y en el detalle público. `outcome` toma los valores `pending`, `pending_report`,
`played`, `walkover` o `double_withdrawal`. `playable` indica si el partido
está pendiente y programado. `winning_side` indica `home` o `away` en un
avance por retirada, y es `null` en los demás casos. En ambas resoluciones
los tanteos y el ganador de marcador son nulos. La fecha y la pista conservan
la reserva cuando ya existía. No se publica la causa privada.

`venue_reserved` (G0.5b-FIX2, booleano) indica si el partido ocupa
efectivamente su pista según `VenueOccupancyPolicy`: estado ocupante, pista y
fecha. Un partido resuelto que conserva la fecha en estado aplazado o
cancelado publica `false`. React lo usa solo para elegir entre «Fecha
reservada» y la etiqueta neutra «Fecha». No deduce la reserva de la fecha ni
del estado. Un valor ausente o no booleano se trata como `false`. Es un campo
aditivo del calendario, del detalle público y de Mi Panel. No forma parte de
ningún formato canónico ni de los vectores.

Este endpoint común alimenta dos vistas React distintas: `/categories/{category}/schedule` selecciona sólo
`type=league`, mientras `/categories/{category}/cup` exige conjuntamente
`type=cup`, `phase=cup` y un stage `semifinal`, `final` o `third_place`. El
frontend no infiere rondas legadas por `name` u `order`.

### Rutas autenticadas

`POST /auth/logout` es el logout **legacy** de Bearer. Exige `auth:sanctum`, pero deliberadamente queda fuera de `EnsureUserIsActive` para que un usuario desactivado pueda revocar su token actual. Con la aceptación Bearer apagada (estado final), un intento Bearer explícito se rechaza con `401` antes de Sanctum (`RejectLegacyBearer`). Invocado desde una sesión SPA (no un personal access token) responde `409` y remite a `POST /auth/session/logout`.

Las rutas restantes de esta tabla exigen conjuntamente una identidad autenticada por `auth:sanctum` y usuario activo. `auth:sanctum` resuelve normalmente la sesión SPA (modo sesión, ver "Sesión SPA"); un token Bearer sólo es posible si la compatibilidad se reabre explícitamente (aceptación `true`):

| Método | Ruta | Salida principal |
|---|---|---|
| `GET` | `/me` | `MeResource` |
| `GET` | `/updates` | colección `PublicUpdateResource`, máximo 20 ([contrato](#novedades-públicas-6d4-a)) |
| `POST` | `/updates/seen` | confirma la consulta de novedades de la propia cuenta |
| `GET` | `/me/player-profile` | `PlayerProfileResource` |
| `POST` | `/me/player-profile` | `PlayerProfileResource` |
| `PATCH` | `/me/player-profile` | `PlayerProfileResource`; payload cerrado de apodo, mano dominante, licencia, nacimiento y soporte heredado de notas |
| `GET` | `/me/championship-registrations` | colección `ChampionshipRegistrationRequestResource` |
| `GET` | `/me/matches` | colección `ParticipantMatchResource` |
| `GET` | `/me/matches/pending-actions` | colección `PendingMatchActionResource` |
| `GET` | `/me/calendar` | colección `CalendarDayResource`, con partidos en `ParticipantMatchResource` |
| `GET` | `/me/rankings` | colección `MyRankingResource` |
| `GET` | `/me/notifications` | colección paginada `UserNotificationResource` ([contrato](#notificaciones-personales-6d3)) |
| `GET` | `/me/notifications/unread-count` | `unread_count` |
| `PATCH` | `/me/notifications/{id}/read` | `UserNotificationResource` |
| `POST` | `/me/notifications/read-all` | `unread_count` restante |
| `GET` | `/matches/{gameMatch}/workflow` | `PublicMatchResource` o Resources mínimos de participante según contexto |
| `POST` | `/matches/{gameMatch}/submit-result` | `ParticipantMatchResource` y `ParticipantMatchResultReportResource` |
| `POST` | `/matches/{gameMatch}/confirm-result` | `ParticipantMatchResource` y `ParticipantMatchResultReportResource` |
| `POST` | `/matches/{gameMatch}/dispute-result` | `ParticipantMatchResource` y `ParticipantMatchResultReportResource` |
| `GET` | `/matches/{gameMatch}/reschedule-workflow` | `ParticipantMatchResource` y `MatchRescheduleRequestResource` mínimo |
| `POST` | `/matches/{gameMatch}/request-reschedule` | `MatchRescheduleRequestResource` |
| `POST` | `/matches/{gameMatch}/confirm-reschedule` | `ParticipantMatchResource` y `MatchRescheduleRequestResource` mínimo |
| `GET` | `/championships/{championship}/registration` | payload controlado y `ChampionshipRegistrationRequestResource` opcional |
| `POST` | `/championships/{championship}/register` | `ChampionshipRegistrationRequestResource` |

Los dos endpoints de escritura de resultados comparten un límite de diez intentos por minuto por usuario/IP. `request-reschedule` y `confirm-reschedule` comparten, de forma independiente al anterior, otro límite de diez intentos por minuto por usuario/IP; `reschedule-workflow` no consume esa cuota de escritura.

Los endpoints de registro en campeonato forman parte del inicio de una operación desde la experiencia pública aunque exijan autenticación: sólo admiten campeonatos efectivamente públicos y responden `404` para una rama privada. La categoría sugerida también debe pertenecer al campeonato y ser efectivamente pública. En cambio, `/me/championship-registrations` conserva las solicitudes propias ya existentes aunque después se oculte la competición.

Las rutas `/me/*` y los workflows en los que el usuario participa son contextos personales: no aplican el scope público a sus partidos, calendario, rankings o solicitudes. El fallback de lectura de `/matches/{gameMatch}/workflow` para un usuario no participante sí exige que el partido sea público. Las rutas administrativas mantienen acceso a entidades privadas y gestionan `is_public` sin aplicar scopes públicos.

Las representaciones de categoría incluyen `archived_at` como instante UTC
ISO 8601 o nulo. El archivo conserva la visibilidad efectiva y la consulta
histórica. `/me/calendar` y `/me/matches/pending-actions` excluyen categorías
archivadas. `/me/matches` conserva su historial. Los workflows de resultado
y reprogramación informan `blocked_reason: category_archived` para el
participante y deshabilitan sus acciones. Las rutas de escritura revalidan
el estado bajo bloqueo. Actor, motivo y eventos de archivo son datos de
administración Blade.


### API administrativa

Todas las rutas `/api/v1/admin/*` exigen `auth:sanctum` (sesión SPA en el uso normal), usuario activo y `IsAdmin`.

| Métodos | Ruta | Request de escritura | Salida y código |
|---|---|---|---|
| `GET`, `POST` | `/admin/seasons` | `StoreSeasonRequest` en `POST` | `AdminSeasonResource`; `200` al listar y `201` al crear |
| `GET`, `PUT/PATCH`, `DELETE` | `/admin/seasons/{season}` | `UpdateSeasonRequest` en `PUT/PATCH` | `AdminSeasonResource` con `200`; borrado `204` |
| `GET`, `POST` | `/admin/championships` | `StoreChampionshipRequest` en `POST` | `AdminChampionshipResource`; `200` al listar y `201` al crear |
| `GET`, `PUT/PATCH`, `DELETE` | `/admin/championships/{championship}` | `UpdateChampionshipRequest` en `PUT/PATCH` | `AdminChampionshipResource` con `200`; borrado `204` |
| `GET`, `POST` | `/admin/categories` | `Api\Admin\StoreCategoryRequest` en `POST` | `AdminCategoryResource`; `200` al listar y `201` al crear |
| `GET`, `PUT/PATCH`, `DELETE` | `/admin/categories/{category}` | `UpdateCategoryRequest` en `PUT/PATCH` | `AdminCategoryResource` con `200`; borrado `204` |
| `POST` | `/admin/categories/{category}/entries` | `StoreCategoryEntryRequest`; `CategoryEntry` directo heredado con `201`; `422` de dominio y `409` de resultado oficial |
| `GET` | `/admin/matches/under-review` | colección `MatchResource` |
| `GET` | `/admin/matches/{gameMatch}/conflict` | `MatchResource` y colección `MatchResultReportResource` |
| `POST` | `/admin/matches/{gameMatch}/resolve-conflict` | `MatchResource` y colección `MatchResultReportResource` |
| `POST` | `/admin/matches/{gameMatch}/validate-result` | `MatchResource` |
| `GET` | `/admin/championships/{championship}/registration-requests` | colección `ChampionshipRegistrationRequestResource` |
| `PATCH` | `/admin/championships/{championship}/registration-requests/{registrationRequest}/status` | `ChampionshipRegistrationRequestResource` |

**G0.3-B2.c2b etapa 2, implementación local:** los GET administrativos de
partidos anteriores incluyen `match.write_precondition` (o `write_precondition`
en cada elemento de la colección), derivado en servidor del mismo snapshot
coherente que los datos del formulario. Edición Blade, validación administrativa
y resolución de conflicto exigen ese campo `gmrs1.<64 hex minúsculos>`.
Ausente/malformado: 422 de validación; obsoleto: 409 con `message` y `data:null`,
o redirect Blade con flash `error`. Una cadena incoherente también produce
409 de integridad, que requiere revisión técnica. No se aplica a reportes de
participantes ni se calcula en React. Detalles, D1/D2, semántica y límites:
[documento 38](38-result-revision-writers.md).

Los seis endpoints de colección y los nueve de recurso de estos tres CRUD son rutas planas con route model binding por identificador; no existen variantes anidadas Season → Championship o Championship → Category. Las relaciones mínimas incluidas en los Resources son informativas y no cambian esa resolución. Un modelo inexistente responde `404`; una validación fallida responde `422` con el formato de errores de Laravel.

Las respuestas correctas de listado, detalle, creación y actualización usan el envelope `{ "message": ..., "data": ... }`. El borrado conserva el contrato vacío `204`. Los listados se ordenan por identificador y no aplican `effectivelyPublic()`: un administrador activo puede consultar y editar entidades privadas.

Payloads permitidos:

- temporada: `name`, `status`, `start_date`, `end_date`, `is_public`;
- campeonato: `season_id`, `name`, `description`, `type`, `status`, `start_date`, `end_date`, `registration_status`, `registration_starts_at`, `registration_ends_at`, `is_public`;
- categoría: `name`, `description`, `level`, `gender`, `status`, `is_public`; la creación plana exige además `championship_id` para establecer el padre existente.

Las fechas, descripción y nivel indicados por sus Form Requests son nullable. Los estados, tipo, registro y género se validan contra sus enums reales; los intervalos finales no pueden preceder a sus inicios. `is_public` es booleano: un campeonato público exige temporada pública y una categoría pública exige campeonato y temporada públicos. Ocultar un padre no modifica flags descendientes.

En temporadas, `status` admite `planned`, `active`, `finished` y `cancelled`; la API continúa exigiendo el campo y el default de persistencia es `planned`. Los `POST` y `PUT/PATCH` comparten `SeasonService`: crear o activar una segunda temporada mientras ya existe otra `active` responde `422` con un error de validación en `errors.status`; editar la propia temporada activa sigue permitido y pasarla a otro estado libera la posibilidad de activar otra. La columna técnica `active_slot` no forma parte de ningún Resource o payload API. No se añaden rutas ni se modifica el envelope.

En actualización, `championship_id` no forma parte del contrato de categoría y no puede trasladarla. `id`, timestamps, `image_path`, `image`, `remove_image`, campos calculados, relaciones deportivas y claves desconocidas no se persisten. Los slugs de campeonato y categoría se derivan del nombre; temporada no dispone de slug. La gestión de ficheros pertenece a los formularios Blade y queda fuera de esta API administrativa. Sus Resources tampoco serializan `image_path` ni otra referencia de storage.

### Portadas públicas de competición

`SeasonResource`, `ChampionshipPublicResource` y `CategoryPublicResource`
exponen su portada propia como `"image": { "url": "<ruta Laravel estable>" }`
o `"image": null`. Si existe un manifest válido, el mismo objeto añade
`width`, `height` y `variants`, cuyos elementos contienen exclusivamente
`url`, `width`, `height` y `mime_type`. Sin manifest válido conserva la forma
legacy. `SeasonResource` aplica el mismo descriptor a cada Campeonato anidado y
`ChampionshipPublicResource` a cada Categoría anidada. No existe herencia entre
entidades y nunca se serializan `image_path`, bucket, disco, key o URL firmada.

Las rutas exactas son:

- `GET /api/v1/seasons/{season}/image`;
- `GET /api/v1/seasons/{season}/image/{width}`;
- `GET /api/v1/championships/{championship}/image`;
- `GET /api/v1/championships/{championship}/image/{width}`;
- `GET /api/v1/categories/{category}/image`;
- `GET /api/v1/categories/{category}/image/{width}`.

La entrega exige visibilidad efectiva de toda la rama. Un registro privado,
una key ausente o ajena al espacio gestionado y un objeto inexistente responden
`404`; un fallo del storage responde `503` saneado. El descriptor sólo se
emite para una key válida y siempre apunta a Laravel, no al bucket. `{width}`
sólo sirve una anchura presente en el manifest validado; cualquier otra
responde `404`. Las variantes mantienen `public, max-age=60`.

El `SeasonResource` público heredado conserva una clave `slug`, cuyo valor real es `null` porque `Season` y su tabla no tienen ese atributo. Se mantiene para no introducir una ruptura de contrato sin versionado; añadir, calcular o retirar ese campo es deuda contractual independiente de este endurecimiento administrativo.

El endpoint independiente `POST /admin/categories/{category}/entries` administra participantes de categoría y conserva su respuesta heredada —el modelo `CategoryEntry` creado, con `201`—; no forma parte del CRUD de entidades endurecido en COMPETITION-ADMIN-API-1. Desde 5.7-E valida su payload con `StoreCategoryEntryRequest` (`entry_type` `player` o `team` con exactamente el identificador correspondiente; `422` con `errors` por campo) y delega el dominio en `CategoryEntryService`: modalidad del campeonato, unicidad por categoría, inscripción `approved` y, para equipos, equipo de la misma categoría con dos jugadores distintos delantero y zaguero. Toda violación de dominio, incluida una carrera detectada por la base de datos, devuelve `422` con `{message, errors: {campo: [mensaje]}}` sin detalles SQL, y un resultado oficial vigente sigue devolviendo `409`. El cliente no elige `status`: toda entrada creada nace `approved`, por lo que el modelo devuelto incluye ahora `status: "approved"`. Los endpoints operativos de partidos e inscripciones conservan asimismo sus contratos anteriores.

### Separación respecto al panel Blade

Las rutas `/admin/*` definidas en `routes/web.php` son páginas y formularios web con sesión, CSRF, middleware `auth` e `IsAdmin`. No pertenecen a la API REST, no usan el prefijo `/api/v1` y se documentan en `04-admin-panel.md`.

### Resultados oficiales y conflictos de mutación

6.F.3B–E incorporaron la persistencia versionada, los guards y los lifecycles
internos de Liga y Copa; 6.F.3F añadió su administración Blade e histórico.
6.F.3G incorpora una lectura pública dedicada sin modificar
`CategoryPublicResource`, las respuestas vivas de categoría, clasificación,
calendario o partido, ni los contratos de Mi Panel.

Cuando una escritura JSON intenta modificar evidencia protegida por un
resultado oficial vigente, o borrar una jerarquía que conserva historia
oficial, la API responde `409 Conflict` con el envelope estable:

```json
{
  "message": "No se puede modificar este dato porque la categoría tiene un resultado oficial vigente. Reabre primero el resultado oficial correspondiente.",
  "data": null
}
```

El mensaje de borrado histórico cambia para describir esa causa, pero conserva
el mismo código y shape. No es un error de validación `422` ni existe bypass
administrativo; la operación se revierte sin mutación parcial.

**E6-C1.2-B, implementación local sin despliegue:** los DELETE administrativos
de campeonato y temporada incorporan la evaluación E6 completa sobre todos sus
descendientes y solicitudes propias, dentro de una raíz exclusiva READ COMMITTED.
Un único descendiente protegido o con política temporal pendiente impide borrar
todo el ancestro. El éxito conserva `204` sin cuerpo y sólo se emite después del
COMMIT confirmado. Oficiales vigentes e históricos conservan precedencia y los
mensajes anteriores.

Los nuevos conflictos no oficiales conservan `409` y `{message, data: null}`:

- Campeonato: «No se puede eliminar este campeonato porque conserva historial competitivo o procedencia protegida.»
- Temporada: «No se puede eliminar esta temporada porque conserva historial competitivo o procedencia protegida.»
- DEFER_PRODUCT: «Los datos existentes requieren revisión administrativa antes de eliminar este elemento».

El rechazo DEFER_PRODUCT aplica la contención temporal N-1 A, no una política
permanente ni una clasificación de historia deportiva. No expone detalles de
pagos o inscripciones. Una solicitud externa que sólo pierde su sugerencia
conserva sus datos y no produce DE-2 para el ancestro.

Los errores técnicos JSON pertinentes añaden, sin retirar `message/data`,
`error: {code, outcome, incident_id, retryable: false}`. `code` es exactamente
`championship_deletion_failed` o `season_deletion_failed`, según la operación.
`incident_id` es un UUID correlacionado con el diagnóstico de servidor. No se
serializan SQL, SQLSTATE, excepciones ni trazas. Los cinco outcomes son:

| outcome | Significado y mensaje controlado |
| --- | --- |
| `not_started` | «El borrado no se ha iniciado. No se han realizado cambios en esta operación.» Sólo preparación conocida anterior al establecimiento. |
| `rolled_back` | «No se pudo eliminar el campeonato/la temporada. Los cambios de base de datos se han revertido.» El texto usa la entidad concreta. |
| `rollback_unconfirmed` | «No se ha podido confirmar la reversión de la operación. Requiere revisión administrativa. No repitas el borrado.» |
| `commit_uncertain` | «No se ha podido confirmar si se completó el borrado. Requiere revisión administrativa. No repitas el borrado.» |
| `committed` | «El campeonato se ha eliminado» o «La temporada se ha eliminado», seguido de «, pero una tarea posterior ha fallado. Requiere revisión administrativa. No repitas el borrado.» |

Estos fallos técnicos usan HTTP `500`; no se infiere rollback de ese status.
Un fallo posterior al ACK conserva `committed`, incluso si falla el logger.
Los clientes no deben repetir automáticamente el DELETE. La ausencia tipada
genuina conserva el `404` estándar de Laravel. Un resultado incierto nunca se
convierte en conflicto de dominio o ausencia. La negociación usa el
`expectsJson` efectivo: modo SPA seleccionado mantiene su negociación existente;
fuera de él, la API sin Accept puede recibir redirect con error visible.
No hay renderer global nuevo ni cambio en el contrato de Category DELETE.
La cualificación concurrente completa de ancestros C1.2-C permanece OPEN.

Los tanteos validados y rankings que ya publica la API continúan representando
el estado deportivo vivo; no deben confundirse con la historia oficial
versionada ni se convierten automáticamente en ella. Las operaciones de
oficializar y reabrir continúan fuera de la API REST pública y se realizan
exclusivamente mediante los flujos Blade administrativos de 6.F.3F.

#### Lectura pública del resultado oficial vigente

`GET /api/v1/categories/{category}/official-results` no requiere
autenticación y aplica la misma visibilidad efectiva que el resto de lecturas
públicas de categoría. Una categoría inexistente o una rama con categoría,
campeonato o temporada no públicos responde `404`; los estados operativos no
alteran esta decisión ni determinan la oficialidad.

La respuesta correcta conserva el envelope común. Cuando no existe ninguna
parte `official` vigente devuelve:

```json
{
  "message": null,
  "data": {
    "league": null,
    "cup": null
  }
}
```

Liga y Copa son independientes. Una parte ausente o cuya última versión está
`reopened` vale `null` aunque existan ranking o partidos vivos; la otra puede
seguir publicándose. Si existe una versión vigente de cada parte, el payload es:

```json
{
  "message": null,
  "data": {
    "league": {
      "version": 2,
      "officialized_at": "2026-09-06T10:20:30.000000Z",
      "ranking": [
        {
          "position": 1,
          "entry_type": "player",
          "public_display_name": "Pilotari Blau",
          "played": 9,
          "wins": 8,
          "losses": 1,
          "points": 16,
          "games_for": 90,
          "games_against": 54,
          "games_diff": 36
        }
      ]
    },
    "cup": {
      "version": 2,
      "officialized_at": "2026-09-06T11:21:31.000000Z",
      "champion": {
        "entry_type": "player",
        "public_display_name": "Pilotari Blau"
      }
    }
  }
}
```

`version` es el ordinal de la versión oficial. La primera Copa v2 tiene
ordinal 1 y `source_schema: "cup-source-v2"`. Este formato conserva
`champion` y añade `positions` con las posiciones 1 a 4 en orden oficial.
Cada fila contiene `position`, `entry_type`, `public_display_name` y
`source` (`played` o `walkover`). La Copa v1 conserva el objeto de campeón
del ejemplo.

El servidor verifica el agregado v2 antes de publicarlo. Los documentos y
snapshots de evidencia, identificadores de origen, actores, motivos, reportes
y metadatos de reapertura quedan en sus ámbitos autorizados. Liga conserva su
orden oficial y sus reglas de proyección de snapshots.

##### Identidad en resultados oficiales (G0.5b-FIX)

Toda `public_display_name` de `league.ranking`, `cup.champion` y
`cup.positions`, en v1 y v2, sale de la identidad congelada en la
oficialización, filtrada por la autorización efectiva en el momento de la
lectura:

- una pareja y un adulto conservan la identidad congelada;
- un menor la conserva solo si su autorización efectiva actual produce
  exactamente esa identidad;
- en cualquier otro caso (revocación, caducidad, flag desactivado,
  autorización sustituta, jugador inexistente o sin fecha de nacimiento,
  identidad anonimizada o vacía) se publica `Participante`.

Nunca se sustituye por una identidad más reciente. La forma JSON, el orden y
los campos deportivos no cambian. Para decidirlo, la lectura consulta
jugadores, usuarios y autorizaciones, pero no lee entradas ni parejas.
[Regla](21-privacy-hardening-and-public-identity.md#identidad-histórica-y-autorización-efectiva-en-resultados-oficiales-g05b-fix).

Desde 6.F.4, React usa `league.ranking` como única clasificación oficial y
`cup.champion` como único campeón oficial, en v1 y v2. El resumen puede proyectar el Top 3
de las filas recibidas, pero no las ordena ni recalcula; la tabla de
Clasificación conserva el snapshot completo. Aunque el contrato incluya
`version` y `officialized_at`, la interfaz pública no presenta esos campos ni
actores, digest, reaperturas, motivos, fuentes o identificadores técnicos. Una
parte `null` o un error del endpoint nunca habilitan fallback oficial desde
standings, schedule o `winner_entry`.

Una Liga oficial sin filas o una Copa oficial sin campeón constituyen un
agregado corrupto. El endpoint no reconstruye datos ni devuelve una parte
válida junto a otra corrupta: falla cerrado con `500` y el envelope genérico:

```json
{
  "message": "No se ha podido obtener el resultado oficial.",
  "data": null
}
```

---

# 5. Resources

Siempre que un endpoint exponga información estructurada deberá utilizar Resources cuando resulte razonable.

Los Resources forman parte del contrato público.

Un mismo modelo puede disponer de distintos Resources según el contexto:

- público;
- participante autenticado;
- administrador.

---

# 6. Seguridad

La API distingue claramente entre:

- endpoints públicos;
- endpoints autenticados;
- endpoints administrativos.

Los datos sensibles nunca deben exponerse mediante endpoints públicos.

## Autenticación desde React

Desde 5.7-J J3 el frontend React consume la API autenticada mediante la sesión de primera parte descrita en "Sesión SPA" y no usa tokens Bearer. Desde 5.7-J J4 el Bearer legacy está retirado por defecto (emisión y aceptación apagadas, ver "Bearer legacy retirado"); los endpoints legacy siguen en el código sólo como infraestructura de compatibilidad explícita. No existe un cliente externo o móvil Bearer soportado.

Estrategia actual del cliente React:

- la autenticación es la cookie de sesión SPA HttpOnly, enviada con `credentials: include`; el cliente nunca envía `Authorization`;
- las peticiones de sesión llevan `X-Galotxas-Auth-Mode: session` (forzada en `/me`, `/auth/csrf` y `/auth/session/*`; en el resto, mientras se espera una sesión);
- el perfil autenticado se conserva sólo en memoria y se restaura mediante `GET /me`, que es la verdad del servidor; un `401` es anónimo confirmado y no se pide `/auth/csrf` ni se crea sesión;
- el token CSRF devuelto por `GET /auth/csrf` (y por login, registro y logout) se mantiene sólo en memoria y se envía como `X-CSRF-TOKEN` únicamente en `POST`, `PUT`, `PATCH` y `DELETE` de sesión; no es una credencial de autenticación;
- el cliente Axios obtiene su URL base de `VITE_API_BASE_URL`; sin variable usa el backend local durante desarrollo y `/api/v1` en producción;
- login, registro y logout usan `POST /auth/session/login|register|logout`; no se recibe ningún PAT;
- ante un `419` el cliente **no repite** la petición: la rechaza con un mensaje comprensible, renueva el CSRF una vez (las respuestas concurrentes comparten la renovación) y confirma la cuenta con `/me` antes de adoptarlo. La persona usuaria repite la acción;
- el `419` protege una escritura solo si el cliente envía el token de la cuenta que muestra: el servidor compara token y cookies, no sabe qué cuenta ve la persona. Por eso el token de `/auth/csrf` no se adopta sin confirmar antes la cuenta con `/me`;
- login y registro usan un token propio, pedido para esa petición, que no sustituye al de la cuenta mostrada. Si se rechazan, también con `401` o `403`, esa cuenta conserva su token y su sesión;
- una respuesta de una sesión anterior de la pestaña no invalida la vigente, no renueva su token ni avisa a otras pestañas. Si es un login o un registro correctos, las cookies han podido cambiar: se vuelve a pedir `/me` y se avisa a las demás pestañas;
- las lecturas no llevan token: si las cookies ya son de otra cuenta y no ha llegado el aviso, la respuesta es de esa otra cuenta;
- ante `401` o el `403` contractual `El usuario está inactivo.`, React borra el estado en memoria, el CSRF y la expectativa de sesión, y pide a las demás pestañas que comprueben la suya;
- un `403` de autorización ordinario conserva la sesión y propaga el error, sin redirigir a login;
- el estado de restauración es `restoring`, `anonymous`, `authenticated` o `failed`; un fallo de red o 5xx de `/me` es `failed` (con reintento), nunca anónimo confirmado;
- las pestañas se sincronizan por `BroadcastChannel` `galotxas-auth` (sólo tipo de evento e identificador de pestaña); ante un cambio o un cierre de sesión, la cuenta mostrada se retira antes de volver a pedir `/me`; sin soporte hay consistencia eventual en la siguiente petición;
- un logout sin confirmación del servidor conserva la sesión local; un `401` en logout deja el estado anónimo; tras un `419` se muestra la cuenta que confirme `/me`, y si sigue siendo la misma se avisa de que no se ha cerrado;
- limpieza: `localStorage.token` y `localStorage.user` heredados se eliminan sin leerse, reutilizarse ni transmitirse; no se llama a `/auth/logout` ni se envía ninguna cabecera `Authorization`. El token antiguo nunca se restaura ni se canjea por una sesión.

En este contrato, `401` identifica credencial ausente, inválida o revocada;
`403`, una identidad válida sin autorización, salvo la excepción explícita de
usuario inactivo; y `419`, expiración de sesión/CSRF cuando aplique. Las rutas
API Bearer actuales no generan `419` de forma ordinaria.

### Sesión SPA (5.7-J J2/J3)

Introducida en J2 como capacidad de backend de doble modo y adoptada por React en J3. Estado final: staging y producción ejecutan `SPA_SESSION_AUTH_ENABLED=true`. Históricamente J2 se desplegó con el flag apagado; con el flag apagado las rutas de sesión responden `403`. El runtime sigue siendo fail-closed: si falta la variable, la capacidad queda apagada.

Contrato explícito de modo sesión: un request entra en modo sesión sólo si se cumple todo: flag activo; cabecera `X-Galotxas-Auth-Mode: session`; `Origin` exactamente igual a `FRONTEND_URL`; ninguna cabecera `Authorization`; y ruta de sesión o ruta `auth:*` con la cookie SPA presente. Nunca se deduce del `Origin`/`Referer` y los clientes Bearer, incluso desde el origen de la SPA, no reciben CSRF, cookie ni sesión. El tráfico público/anónimo permanece sin estado y no exige CSRF por venir de un origen propio.

| Método | Ruta | Contrato |
| --- | --- | --- |
| `GET` | `/auth/csrf` | `data.csrf_token`; inicia la sesión SPA anónima; sin XSRF-TOKEN ni ID de sesión en el cuerpo |
| `POST` | `/auth/session/login` | mismas validaciones y errores que el login Bearer; `data` = `user`, `player`, `csrf_token`; sin `token` ni `token_type`; regenera sesión y CSRF |
| `POST` | `/auth/session/register` | mismo dominio y declaraciones; `201`; autentica; sin PAT |
| `POST` | `/auth/session/logout` | cierra sólo la sesión SPA actual y devuelve un `csrf_token` nuevo |

Cookie SPA: `SPA_SESSION_COOKIE` (por defecto `galotxas-spa-session`), host-only en el host de la API, `HttpOnly`, `Secure` en staging/producción, `SameSite=Lax`, `path=/`, distinta de la de Blade. Las peticiones mutantes de sesión exigen `X-CSRF-TOKEN` (`419` si falta o no coincide); J3 debe usar el token devuelto por login/registro/logout y volver a pedir `/auth/csrf` ante un `419`. Las respuestas de modo sesión usan `Cache-Control: no-store, private`. CORS con credenciales sólo con el flag activo, siempre con origen exacto. Un usuario inactivo recibe el `403` habitual y J1 purga todos sus tokens y sesiones.

Inscripción de Escuela (`POST /school/enrollments`): sigue siendo pública, anónima y sin estado; un Bearer explícito se rechaza con `401` mientras la aceptación esté apagada (`RejectLegacyBearer`). La ruta lleva el marcador `SpaSessionWhenClaimed`: sin `X-Galotxas-Auth-Mode` y sin `Authorization` la ruta sigue siendo pública, anónima y sin estado; con `Authorization: Bearer` explícito se aplica primero `RejectLegacyBearer`, que con la aceptación apagada (estado normal) responde `401`, y sólo si la aceptación legacy se reabre explícitamente puede continuar esa compatibilidad Bearer; con intención de sesión SPA explícita (`X-Galotxas-Auth-Mode: session`) `SpaSessionWhenClaimed` aplica el contrato de sesión y nunca se guarda como anónima. Con el flag SPA apagado responde `403` (mismo cuerpo que las rutas de sesión); con el flag activo exige modo sesión (origen exacto) y sesión autenticada o responde `401`; una sesión válida vincula la inscripción al usuario. Olvidar/restablecer contraseña siguen siendo anónimos y no crean sesión; un restablecimiento correcto aplica la revocación total de J1 y React limpia su estado local y el de las demás pestañas.

### Bearer legacy retirado (5.7-J J4)

Estado final y por defecto: `LEGACY_BEARER_ISSUANCE_ENABLED=false` y `LEGACY_BEARER_ACCEPTANCE_ENABLED=false`. Los gates son fail-closed: sólo el booleano exacto `true` abre cada uno.

- `POST /auth/login` y `POST /auth/register` siguen siendo rutas, protegidas por `RequireLegacyBearerIssuance`, y responden `403` mientras la emisión esté apagada.
- `RejectLegacyBearer` se ejecuta antes de Sanctum en el grupo `auth:sanctum`, `POST /auth/logout` y `POST /school/enrollments`: un intento `Authorization: Bearer` explícito responde `401` mientras la aceptación esté apagada.
- Una petición con sesión SPA y `Authorization: Bearer` se rechaza como Bearer; no hay fallback silencioso a la sesión.
- Sin intención de sesión, Escuela sigue siendo pública y anónima; con intención de sesión explícita se rige por el contrato de sesión SPA.
- Estados válidos: `false/false` (normal), `false/true` (transición controlada de parada de emisión), `true/true` (break-glass explícito); `true/false` es inválido y lo rechaza `deploy:check`.
- Sanctum no define expiración global para los PAT: J4 optó por retirar y purgar en lugar de introducir una política de expiración, porque no existe ningún cliente Bearer soportado. `HasApiTokens` y `personal_access_tokens` permanecen intencionadamente.
- La revocación total de J1 (reset, cambio administrativo de contraseña, desactivación) sigue aplicándose a sesiones y a cualquier PAT que existiera si se reabriera la compatibilidad.

---

# 7. Formato de las respuestas

Actualmente la mayoría de los endpoints propios del proyecto utilizan un formato similar al siguiente:

```json
{
    "message": null,
    "data": { ... }
}
```

No obstante, todavía existen respuestas que utilizan directamente el formato estándar de Laravel, especialmente en:

- errores de validación;
- autenticación;
- rate limiting;
- determinadas excepciones del framework.

Esta heterogeneidad es conocida y forma parte del estado actual del proyecto.

La normalización completa del contrato API constituye una fase específica del roadmap.

## Usuario autenticado

`GET /api/v1/me` mantiene el envelope habitual y devuelve la cuenta autenticada junto con su perfil de jugador, si existe:

```json
{
    "message": null,
    "data": {
        "user": {
            "id": 1,
            "name": "Nom",
            "lastname": "Cognoms",
            "email": "jugador@example.com",
            "role": "user",
            "active": true,
            "has_player": true,
            "profile_declaration_required": false,
            "profile_photo": {
                "url": "https://api.example.test/api/v1/me/profile-photo/image"
            }
        },
        "player": {}
    }
}
```

`user` se serializa mediante `UserResource` y solo expone los campos explícitos del contrato. `profile_photo` es `null` o conserva la URL estable autenticada y, con manifest válido, añade dimensiones y variantes autenticadas. No incluye `profile_photo_path`, object key, disco, URL temporal, credenciales, token de sesión, estado de verificación de email, timestamps ni otros atributos internos del modelo.

La respuesta completa se compone mediante `MeResource`, que delega el perfil deportivo en `PlayerProfileResource`. Cuando el usuario no tiene perfil de jugador, `has_player` es `false` y `player` es `null`.

`profile_declaration_required` indica exclusivamente si falta evidencia
reconocida de la declaración general para el aviso vigente. El perfil propio
añade un diagnóstico privado derivado de `PublicPlayerIdentityService`:

```json
{
  "public_identity": {
    "display_name": "Pilotari Blau",
    "status": "adult_alias"
  }
}
```

`status` sólo puede ser `adult_alias`, `adult_name_initial`,
`adult_no_publishable_identity`, `birth_date_unknown`,
`minor_effective_authorization` o `minor_no_effective_authorization`. No incluye
ID o estado de autorización, datos del representante, correo, fecha de
nacimiento, versión legal, motivos privados o timestamps, y no se incorpora a
Resources anónimos.

`PATCH /api/v1/me/player-profile` admite sólo `nickname`, `dominant_hand`,
`license_number`, `birth_date`, `notes` y los campos condicionales de
declaración. Cualquier clave adicional se rechaza con `422`. Apodo y licencia
admiten `null`; el apodo no vacío es único bajo `utf8mb4_unicode_ci` después de
normalizar NFC y espacios, y la licencia conserva formato y mayúsculas elegidos
tras un trim Unicode. Los conflictos esperados de ambos índices se devuelven
como errores de campo, incluso ante una carrera de unicidad.

Una fecha nula puede pasar a adulta o menor, y una fecha adulta a otra adulta,
si se confirma específicamente la exactitud. Se rechazan fecha conocida a
`null`, adulta a menor y cualquier cambio de una persona actualmente menor. Un
cambio real también se rechaza cuando hay autorización pública pendiente o
aprobada; para un menor en ese estado tampoco puede cambiarse el apodo. La mano
dominante y la licencia siguen editables. Un DOB sin cambios no crea evidencia
redundante. El PATCH no recibe, exige ni modifica DNI.

`POST /api/v1/auth/register` exige `profile_declaration_accepted=true`,
`profile_notice_id=NOTICE-ACCOUNT-PROFILE` y su versión vigente. `POST
/api/v1/me/player-profile` exige siempre `birth_date` estricta `Y-m-d` anterior
al día actual, `birth_date_confirmed=true` y el ID y versión vigentes del mismo
aviso. `level` es opcional y nullable entre 1 y 10; si se omite o es `null`, el
servicio persiste explícitamente el valor histórico por defecto `1`. La
declaración general sólo se exige en ese POST para cuentas legadas sin
evidencia reconocida. El PATCH conserva las condiciones previas: declaración
general en el primer write relevante y confirmación DOB sólo ante una fecha
aportada por primera vez o realmente cambiada. La evidencia del registro de
cuenta se conserva aunque falle después la creación opcional del perfil en la
segunda petición React. El alta de cuenta sin Player no recibe ni exige DOB.

7F.2D amplía de forma aditiva `user` con `profile_photo`; el resto de nombres y
la composición `user`/`player` consumida por React se mantiene.

---

## Foto de perfil privada

Las cuatro rutas pertenecen al usuario autenticado y activo; no aceptan ID de
cuenta ni de jugador:

| Método | Ruta | Resultado |
|---|---|---|
| `POST` | `/api/v1/me/profile-photo` | multipart `photo`; crea o sustituye y devuelve `200` |
| `DELETE` | `/api/v1/me/profile-photo` | elimina de forma idempotente y devuelve `200` |
| `GET` | `/api/v1/me/profile-photo/image` | `200` con binario privado tanto en local como en S3 |
| `GET` | `/api/v1/me/profile-photo/image/{width}` | variante privada 128 o 256 presente en manifest válido |

Respuesta de escritura:

```json
{
  "message": "Foto de perfil actualizada correctamente.",
  "data": {
    "profile_photo": {
      "url": "https://api.example.test/api/v1/me/profile-photo/image"
    }
  }
}
```

Respuesta de borrado:

```json
{
  "message": "Foto de perfil eliminada correctamente.",
  "data": { "profile_photo": null }
}
```

`profile_photo.url` conserva siempre la ruta master. Cuando existe un manifest
válido añade dimensiones y `variants` con las rutas autenticadas 128/256. La
ausencia o invalidez del manifest conserva el objeto de una sola URL. Las
variantes requieren el mismo Bearer y usuario activo, usan `private, no-store`
y nunca redirigen a una URL S3 firmada.

El upload admite JPEG, PNG o WebP reales hasta 3 MiB y la normalización es la
autoridad final. Las mutaciones comparten un límite de cinco por minuto por
usuario e IP; la lectura no usa ese límite. Ausencia, key ilegítima u objeto
ausente producen `404`; un fallo operativo de storage produce `503` genérico.
La lectura usa `private, no-store`, `noindex, nofollow`, `nosniff` y variación
por autorización. En `media_local`, Nginx completa el `200` mediante
`X-Accel-Redirect`; en `media_s3`, Laravel transmite el objeto y devuelve su
`Content-Type` y `Content-Length` sin `302`, `Location` ni URL prefirmada.
Ninguna respuesta expone la object key.

Estas rutas no publican la foto ni amplían `public_competition_identity`.

---

## Calendario privado

`GET /api/v1/me/calendar` mantiene el envelope habitual y agrupa los partidos por día:

```json
{
    "message": null,
    "data": [
        {
            "date": "2026-07-15",
            "matches": []
        }
    ]
}
```

Cada elemento de `matches` se serializa mediante `ParticipantMatchResource`, igual que `GET /api/v1/me/matches`. `MatchResource` deja de usarse en estos dos contratos de Mi Panel y queda reservado al contrato administrativo amplio; los endpoints de reprogramación también utilizan el contrato mínimo de participante donde devuelven un partido.

Mi Panel recibe `cup_sporting_state` en `/me/calendar` y `/me/matches`.
El calendario conserva las reservas previas y el listado de partidos incluye
también los enfrentamientos resueltos sin reserva. `/me/matches/pending-actions`
omite estas resoluciones. Los workflows de reportes y reprogramación informan
del bloqueo `cup_match_resolved`. Las escrituras directas pasan por las
guardas transaccionales y pueden devolver el conflicto de oficialización
vigente.

El controlador del calendario no carga `winnerEntry`, `resultReports`, `submittedBy`, `validatedBy` ni `season`; `ParticipantMatchResource` usa `whenLoaded`, por lo que `winner_entry` no aparece en el calendario y `round.category.championship.season` es `null` en este contexto.

El endpoint no devuelve modelos Eloquent directamente ni expone relaciones completas de forma implícita.

Los nombres de los campos se mantienen en `snake_case`.

---

## Cálculo de puntos de rankings

Los endpoints de categoría, campeonato, temporada, histórico y Mi Panel conservan sus campos, tipos y envelopes. Sólo cambia el valor calculado conforme a la regla de dominio: cada partido validado reparte `3-0` si quien pierde suma menos de 8 juegos y `2-1` si suma 8 o más; el total base siempre es tres.

`points` representa el resultado de categoría. En los agregados, `raw_points` parte de ese mismo reparto y `weighted_points` aplica después las contribuciones de jugador y el multiplicador de nivel existentes. Los Services calculan estos valores dinámicamente desde los partidos; los Resources únicamente los serializan y React sólo los presenta.

Precisión de los valores derivados, con la [regla de redondeo del dominio](01-domain.md#redondeo-de-presentación):

| Campo | Rankings | Decimales |
| --- | --- | ---: |
| `weighted_points` | Campeonato, temporada e histórico | 2 |
| `weighted_points_per_match` | Histórico | 4 |
| `win_rate` | Histórico | 2 |

Son números JSON, no cadenas: los ceros finales no aparecen (`40`, `0.345`). Con cero partidos valen `0`. **Son valores de presentación:** el orden correcto es el de la respuesta y `position`, porque dos filas con el mismo `weighted_points` pueden diferir antes de redondear.

El alcance de rondas es deliberadamente distinto: la clasificación de
categoría considera sólo `Round.type=league`, mientras campeonato, temporada e
histórico consideran todos los partidos validados de su ámbito, incluidos los
de Copa. La inclusión de Copa en los agregados no es un defecto ni debe
corregirse añadiendo un filtro de Liga. Tampoco existe un bonus por semifinal,
Final, tercer puesto o título: cada partido de Copa validado aplica el mismo
reparto base, contribución por jugador y multiplicador de nivel.

---

## Elegibilidad de rankings tras retirada (G0.3-B1)

`GET /categories/{category}/standings`, `GET /championships/{championship}/ranking`
y, por reutilización de categoría, `GET /me/rankings` excluyen los partidos
completos contra una entrada con estado `withdrawn` o registro de retirada,
para ambos rivales. Categoría mantiene su restricción a entradas `approved`;
campeonato no incorpora un filtro nuevo para los demás estados. Las posiciones
y estadísticas se calculan sólo con las aportaciones restantes.

`GET /seasons/{season}/ranking` y `GET /rankings/all-time` conservan los
resultados genuinos validados, incluidos los de participantes posteriormente
retirados, con los mismos puntos, juegos y pesos de dobles. Los partidos
cancelados por retirada y las anulaciones legacy explícitas no aportan a
ningún ranking; nunca se reconstruye un marcador desde la evidencia previa.

No cambian envelopes, campos, tipos, Resources ni visibilidad pública. No se
exponen motivo, actor o evidencia de retirada. La lectura oficial de
`/categories/{category}/official-results` sigue usando snapshots persistidos.
B1 no modifica esos snapshots ni readiness o Copa. Las discrepancias entre
estado y registro de retirada se excluyen conservadoramente sin reparar datos;
su validación explícita en readiness queda pendiente de G0.3-B2/B3.

---

## Estado de retirada de Liga (G0.4)

Es una ampliación aditiva, sin cambiar los envelopes:

- `GET /categories/{category}/schedule`, `GET /matches/{match}`, el `workflow`
  del partido, `GET /me/matches`, `GET /me/matches/pending-actions` y
  `GET /me/calendar` añaden `league_withdrawal` a los partidos con evidencia de
  retirada de Liga: `outcome` (`not_played` o `legacy_annulled`),
  `withdrawn_side` (`home`, `away` o `null`) y `upcoming` (booleano, solo
  verdadero en `not_played` con fecha futura). Los partidos sin esa evidencia no
  incluyen la clave.
- Las entradas públicas y de participante añaden `withdrawn: true` solo cuando
  la inscripción está retirada. En los demás casos la clave no aparece.
- `workflow` y `reschedule-workflow` devuelven `blocked_reason:
  "league_withdrawal"` en esos partidos. Desde G0.5b-FIX, `workflow` devuelve
  también `my_report`, `same_side_report_by_teammate` y `opposite_report` a
  `null`: un partido resuelto por retirada no republica marcadores ni
  comentarios de reportes.

### Incidencias cerradas en los workflows (G0.5b-FIX)

Las acciones ofrecidas siguen las guardas de los writers de incidencias:

- `workflow` devuelve `can_report: false` y `blocked_reason:
  "incident_closed"` si el partido tiene un reporte cerrado por una resolución.
  Los reportes cerrados no se serializan;
- `reschedule-workflow` devuelve `can_submit: false`, `can_confirm: false` y
  `blocked_reason: "incident_closed"` si el partido tiene una solicitud
  cerrada, y omite esa solicitud en `my_request` y `opposite_request`;
- `/me/matches/pending-actions` omite los partidos con reportes cerrados;
- una solicitud cerrada no bloquea `workflow`: un resultado genuino posterior
  sigue pudiendo reportarse y confirmarse.

El valor es aditivo dentro del enumerado existente de `blocked_reason`.
[Contrato](42-league-incidents-and-withdrawal-administration.md#acciones-alineadas-con-los-writers-m02m03).

El estado `cancelled` no implica por sí solo una retirada. No se exponen el
motivo, el administrador, los reportes internos, las resoluciones de incidencia
ni las huellas. [Contrato](42-league-incidents-and-withdrawal-administration.md#3-api-y-react).

---

## Rankings privados del participante

`GET /api/v1/me/rankings` mantiene el envelope habitual y devuelve una fila por cada categoría en la que se localiza al jugador autenticado:

```json
{
    "message": null,
    "data": [
        {
            "championship": { "id": 1, "name": "Mà a mà" },
            "category": { "id": 4, "name": "Primera" },
            "entry_type": "player",
            "entry_name": "Jugador",
            "position": 1,
            "played": 3,
            "wins": 2,
            "losses": 1,
            "points": 6,
            "games_for": 28,
            "games_against": 19,
            "games_diff": 9
        }
    ]
}
```

La respuesta se serializa mediante `MyRankingResource`. El cálculo y la localización de la fila del jugador se realizan en `BuildMyRankingsService`, que reutiliza el ranking de categoría existente.

El endpoint no devuelve `CategoryEntry` ni otros modelos Eloquent. Los nombres de los campos y el comportamiento para usuarios sin perfil de jugador (`data: []`) se mantienen sin cambios.

---

## Ranking histórico

`GET /api/v1/rankings/all-time` devuelve el ranking histórico serializado mediante `AllTimeRankingResource`.

El ranking histórico vivo se recalcula en cada consulta a partir de partidos validados. No existe una columna de puntos ni un backfill asociado al cambio de regla; los resultados almacenados permanecen intactos. Este cálculo no lee ni reescribe los snapshots oficiales versionados.

El campo `win_rate` utiliza escala `0–100`, no una fracción `0–1`:

```json
{
    "played": 2,
    "wins": 1,
    "win_rate": 50.0
}
```

Los consumidores deben añadir únicamente el formato visual del porcentaje. No deben multiplicar el valor por `100`. El Resource lo obtiene de `wins` y `played`, con dos decimales, y mantiene valores numéricos válidos.

---

## Resultados de partidos para participantes

### Contrato mínimo de partidos de participante

Los siguientes payloads autenticados de Mi Panel y de los workflows privados se
serializan mediante `ParticipantMatchResource`:

- `GET /me/matches`;
- los partidos de `GET /me/calendar`;
- `GET /me/matches/pending-actions`, envuelto por `PendingMatchActionResource`;
- el `match` de participante de `GET /matches/{gameMatch}/workflow`;
- las respuestas de `POST /matches/{gameMatch}/submit-result` y
  `POST /matches/{gameMatch}/confirm-result`;
- el `match` de `GET /matches/{gameMatch}/reschedule-workflow`;
- el `match` de la respuesta de
  `POST /matches/{gameMatch}/confirm-reschedule`.

Las respuestas de reprogramación utilizan además el
`MatchRescheduleRequestResource` mínimo descrito en su sección. La API
administrativa conserva el `MatchResource` amplio y
`MatchResultReportResource`, incluidos responsables y email del reportante,
porque la resolución de conflictos exige esa trazabilidad.

Las fechas de programación de competición (`scheduled_date` en partidos y
`requested_scheduled_date` en propuestas de reprogramación) se almacenan como
hora civil local de Monòver, sin zona en MariaDB. La API conserva esos
componentes y los interpreta en `Europe/Madrid`, serializando ISO-8601 con
offset explícito según la fecha: `2026-10-23 17:00:00` devuelve
`2026-10-23T17:00:00+02:00` y `2026-10-30 17:00:00` devuelve
`2026-10-30T17:00:00+01:00`. Se aplica a los Resources de participante,
público, administración, calendario de categoría y reprogramación. React debe
presentar estas fechas explícitamente en `Europe/Madrid`, independientemente
de la zona del dispositivo. No cambia la persistencia, el orden de los
partidos ni los timestamps reales UTC (`created_at`, `updated_at`, etc.).

La allowlist top-level es la siguiente; los objetos anidados se muestran de
forma resumida:

```json
{
    "id": 42,
    "scheduled_date": "2026-07-15T18:30:00+02:00",
    "status": "scheduled",
    "home_score": null,
    "away_score": null,
    "home_entry": {
        "id": 7,
        "entry_type": "player",
        "public_display_name": "Local",
        "player": { "id": 3, "name": "Jugador", "lastname": "Local", "nickname": "Local" },
        "team": null
    },
    "away_entry": {},
    "winner_entry": null,
    "venue": { "id": 1, "name": "Pista Central" },
    "round": {}
}
```

Estos contratos excluyen explícitamente:

- `result_reports` y cualquier comentario, identificador o timestamp de reporte;
- el email y el objeto de usuario del reportante;
- `submitted_by`, `validated_by`, `submitted_by_user` y `validated_by_user`;
- `round_id`, `venue_id`, `home_entry_id`, `away_entry_id` y `winner_entry_id`;
- `entry.player_id` y `entry.team_id`;
- `created_at` y `updated_at`;
- `round.order`, `category.slug`, `category.level`, `category.gender`,
  `category.status`, `championship.slug`, `championship.type` y `season.status`.

`home_score`, `away_score` y `winner_entry` siguen la semántica validada de
`ParticipantMatchResource`: sólo se publican cuando el partido está `validated`.
Un tanteo almacenado en un partido `submitted` —estado que la administración
puede producir— no se expone por estos endpoints. Las claves opcionales dependen
de las relaciones cargadas por cada controlador, de modo que `winner_entry` no
aparece en el calendario.

`ParticipantMatchResource` conserva deliberadamente identidad privada de los
participantes del partido —el jugador autenticado, su pareja en dobles y el
rival— junto a `public_display_name`: `player.id`, `player.name`,
`player.lastname`, `player.nickname`, `team.id`, `team.name` y los miembros del
equipo. Es el trato previsto para un contexto privado en
`21-privacy-hardening-and-public-identity.md`, no una proyección pública. React
lee esos campos en `MatchCard`, `PendingMatchActions` y `MatchWorkflow`. Su
posible minimización, y el trato de la identidad de menores en contextos
autenticados, siguen siendo una decisión de producto/privacidad pendiente y no
forman parte de este contrato.

La consulta de partidos de participante no carga `resultReports.user`,
`resultReports.player.user`, `submittedBy` ni `validatedBy`.
`GET /me/matches/pending-actions` añade por sí solo `resultReports` porque
necesita el lado y el jugador de cada reporte para clasificar la acción, sin
hidratar el usuario del reportante.

### Acciones pendientes de Mi Panel

`GET /api/v1/me/matches/pending-actions` requiere Sanctum y usuario activo. Devuelve una colección plana con una entrada por partido relevante para el jugador autenticado:

```json
{
    "message": null,
    "data": [
        {
            "type": "confirm_result",
            "match": {
                "id": 42,
                "scheduled_date": "2026-07-15T18:30:00+02:00",
                "status": "submitted",
                "home_score": null,
                "away_score": null,
                "home_entry": {},
                "away_entry": {},
                "winner_entry": null,
                "venue": {},
                "round": {}
            }
        }
    ]
}
```

Tipos estables:

- `submit_result`: partido `scheduled` sin reportes ni resultado; el jugador puede introducirlo;
- `confirm_result`: existe un reporte rival pendiente anterior a R1 que el lado del jugador todavía puede responder;
- `under_review`: aviso informativo de discrepancia; no habilita escritura.

Los partidos `validated`, `cancelled` y `postponed` no aparecen, tampoco cuando el resultado admite discrepancia: discrepar es opcional. Tampoco aparecen los que solo puede resolver la organización (`organization_required`). Un lado que ya ha reportado tampoco recibe otra acción. En dobles, los dos integrantes representan al mismo lado y obtienen la misma única acción por partido, nunca una acción duplicada por integrante.

El partido se serializa en este contexto mediante `ParticipantMatchResource`, envuelto por `PendingMatchActionResource`. No se incluyen reportes, comentarios, emails, usuarios, responsables, claves de trazabilidad ni timestamps internos. Un usuario autenticado sin perfil de jugador o un jugador sin acciones recibe `data: []`; un jugador ajeno nunca recibe el partido.

React construye el enlace `/matches/{id}` a partir del identificador y resuelve allí cualquier envío, confirmación o discrepancia.

---

El detalle público `GET /api/v1/matches/{gameMatch}` utiliza `PublicMatchResource`. Es accesible sin autenticación y oculta tanteos, ganador y trazabilidad interna mientras el partido no está validado.

La gestión privada del resultado se realiza con endpoints autenticados bajo Sanctum y usuario activo:

- `GET /api/v1/matches/{gameMatch}/workflow`;
- `POST /api/v1/matches/{gameMatch}/submit-result`;
- `POST /api/v1/matches/{gameMatch}/confirm-result`;
- `POST /api/v1/matches/{gameMatch}/dispute-result`.

Los tres `POST` comparten el límite `match.results`.

`POST /submit-result` acepta:

```json
{
    "home_score": 10,
    "away_score": 7,
    "comment": "Partido finalizado",
    "confirmed": true
}
```

`confirmed` distingue los dos usos del endpoint y no sustituye ninguna comprobación:

- **`true`: introducir el resultado.** Obligatorio para el primer resultado de un partido `scheduled`, que queda validado de inmediato. Sin él, la respuesta es `422` con `errors.confirmed` y no se escribe nada, de modo que un cliente anterior a R1 no valida por accidente. Si mientras tanto existe un reporte rival pendiente, responde `422`: nunca se reinterpreta como respuesta a ese reporte.
- **Ausente o `false`: responder a un reporte pendiente anterior a R1** con un tanteo propio.

`home_score` y `away_score` son enteros no negativos obligatorios. `comment` es opcional, puede ser `null` y admite hasta 2.000 caracteres. El backend rechaza empates y marcadores que no alcancen exactamente el objetivo de la modalidad: 10 en individuales y 12 en dobles.

`POST /dispute-result` acepta `home_score`, `away_score` y `comment` con las mismas reglas, sin `confirmed`. Exige un tanteo distinto del validado.

`POST /confirm-result` solo sirve para reportes pendientes anteriores a R1. No permite cambiar el tanteo rival y acepta únicamente el comentario opcional con el mismo límite:

```json
{
    "comment": "Confirmado"
}
```

`GET /workflow` mantiene respuesta `200` para usuarios autenticados con sesión válida, pero adapta el contrato al contexto:

- si el usuario no tiene perfil de jugador o no participa en el partido, `match` se serializa mediante `PublicMatchResource` y el bloque `workflow` devuelve `participates: false`, `can_report: false` y todos los reportes a `null`;
- si el jugador participa, `match` se serializa mediante `ParticipantMatchResource` y los reportes visibles se serializan mediante `ParticipantMatchResultReportResource`;
- las respuestas de `submit-result`, `confirm-result` y `dispute-result` utilizan los mismos Resources seguros del participante.

`ParticipantMatchResource` expone únicamente el partido, participantes visibles, fecha, estado, pista y jerarquía competitiva básica que necesita React. No incluye reportes, emails, responsables internos ni timestamps de trazabilidad. Los tanteos y el ganador validados sólo se incluyen cuando el partido está `validated`; no representan una versión oficial de categoría. Es el mismo Resource que sirven `GET /me/matches` y los partidos de `GET /me/calendar`; su allowlist completa se describe en «Contrato mínimo de partidos de participante».

`ParticipantMatchResultReportResource` expone solo lado, tanteos, estado y comentario. No incluye `user_id`, `player_id`, email ni objetos de usuario.

El bloque `workflow` conserva:

- `participates`;
- `user_side`;
- `can_report`: el lado puede introducir el resultado (`opposite_report: null`) o responder a un reporte pendiente antiguo (`opposite_report` presente);
- `can_dispute`: el lado puede comunicar una discrepancia sobre un resultado validado directamente por el rival;
- `blocked_reason`: motivo de `can_report: false`; `organization_required` indica que solo puede actuar la organización;
- `my_report`;
- `same_side_report_by_teammate`;
- `opposite_report`;
- `match_status`.

| Situación | Señal en `workflow` | Operación |
| --- | --- | --- |
| Introducir resultado | `can_report: true`, `opposite_report: null` | `submit-result` con `confirmed: true` |
| Confirmar un pendiente antiguo | `can_report: true`, `opposite_report` presente | `confirm-result`, o `submit-result` sin `confirmed` con otro tanteo |
| Discrepar | `can_dispute: true` (`match_status: validated`) | `dispute-result` |
| En revisión | `match_status: under_review` | Solo consulta |
| Validado sin opción | `match_status: validated`, `can_dispute: false` | Solo consulta |

Con `can_dispute: true`, `blocked_reason` conserva `match_closed`, porque sigue describiendo el envío ordinario. `can_dispute` es aditivo y siempre está presente; vale `false` para quien no participa.

`can_report` y `can_dispute` proceden de la misma regla que aplica la escritura, incluidas la oficialidad, el archivo, la retirada y las fases posteriores de Copa para la discrepancia. Un `true` no reserva la operación: la escritura la vuelve a comprobar bajo bloqueo.

React consume este contrato desde la pantalla `/matches/{id}`. El frontend solo representa estados y acciones disponibles; la validación deportiva del tanteo, la confirmación automática y la detección de conflicto pertenecen al backend.

Consumo desde R2:

- el primer envío pasa siempre por una ventana de confirmación y viaja con `confirmed: true`; la respuesta a un pendiente antiguo y `dispute-result` nunca lo incluyen;
- la discrepancia se ofrece solo con `can_dispute: true`, aunque `blocked_reason` sea `match_closed`;
- tras cada escritura, aceptada o rechazada, se vuelve a pedir `workflow`. No hay reintentos automáticos de una escritura rechazada ni se convierte en otra operación. Si la recarga falla, se retiran las acciones hasta actualizar;
- sin respuesta o con un `5xx`, se avisa de que el resultado de la operación es desconocido.

**Compatibilidad temporal con el backend anterior a R1.** Allí `can_dispute` no existe: no se ofrece discrepar y la confirmación avisa de que el resultado quedará pendiente. Ese backend ignora `confirmed`, de modo que, si ambos lados envían su primer resultado a la vez, conserva su comportamiento de entonces y trata el segundo como respuesta al primero. Desaparece al publicar R1.

La respuesta limitada para un usuario autenticado ajeno permite mantener el detalle público y mostrar el mensaje de que solo los participantes pueden gestionar el resultado, sin convertir una consulta pública válida en un cierre de sesión frontend.

Cuando un participante introduce el primer resultado, su reporte y el partido quedan `validated`, y la respuesta ya incluye tanteo y ganador. Cada lado solo puede crear un reporte y no puede sobrescribirlo; en dobles, el reporte de un miembro bloquea también a su compañero. De dos envíos simultáneos solo se acepta uno; el otro recibe `422` y nunca abre una discrepancia.

`dispute-result` crea el reporte discrepante, pasa ambos a `conflict` y deja el partido `under_review`, sin tanteo ni ganador, hasta la resolución administrativa. Responde `422` si el partido no procede de una validación directa intacta del rival, y `409` si lo protege un resultado oficial.

Un reporte pendiente anterior a R1 se completa de dos formas:

- `confirm-result` copia el tanteo del reporte contrario: ambos reportes y el partido pasan a `validated`;
- `submit-result` sin `confirmed` declara un tanteo propio: si coincide equivale a confirmar; si difiere, el partido queda `under_review`.

Solo puede actuar un participante del lado correspondiente. Un usuario sin perfil o ajeno no obtiene datos privados y no puede reportar; el mismo lado no puede confirmar su propio reporte. Los estados `validated`, `cancelled`, `postponed` y `under_review` no admiten nuevos envíos ni confirmaciones.

Los errores de validación y de regla de dominio se devuelven con estado `422` y un mensaje apto para mostrar al usuario; los fallos de autenticación o autorización conservan los estados HTTP establecidos por el middleware. La creación del reporte y las transiciones asociadas son atómicas.

### Notificaciones personales (6.D.3)

Avisos internos del usuario autenticado. En producción desde el 2026-12-28.
Exige las mismas condiciones que el resto de `/me/*`: `401`
sin sesión y `403` con la cuenta inactiva. Todas las respuestas llevan
`Cache-Control: no-store`.

`GET /api/v1/me/notifications?page=1` devuelve 20 elementos por página, del más
reciente al más antiguo, con el identificador como desempate:

```json
{
  "message": null,
  "data": [
    {
      "id": "b9c32b6a-ad8f-51e2-9e09-d20adc992458",
      "type": "match.dispute_resolved",
      "created_at": "2026-12-27T10:00:00.123456Z",
      "read_at": null,
      "context": {
        "match": {
          "scheduled_date": "2027-07-02T17:00:00+02:00",
          "home_name": "Participante",
          "away_name": "Ada L.",
          "category_name": "Primera",
          "championship_name": "Liga"
        },
        "resolution_status": "validated"
      },
      "target": { "type": "match", "id": 12 }
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1, "has_more": false }
}
```

| `type` | Significado |
|---|---|
| `match.result_recorded` | Un participante ha establecido el resultado |
| `match.result_disputed` | Hay una discrepancia y la organización debe resolverla |
| `match.dispute_resolved` | La organización ha cerrado la discrepancia |
| `match.postponed` | La organización ha aplazado el partido |
| `match.cancelled` | La organización ha cancelado el partido |
| `registration.approved` | La inscripción en un campeonato se ha aceptado |
| `registration.rejected` | La inscripción en un campeonato se ha rechazado |
| `league.entry_withdrawn` | Una persona o pareja se ha retirado de la Liga |
| `league.calendar_available` | El calendario de Liga del participante está disponible |
| `cup.phase_qualified` | El participante figura en una nueva fase de Copa |

| Tipos | `context` | `target` |
|---|---|---|
| `match.*` | `match`, y `resolution_status` si procede | `match` |
| `registration.*` | `registration`: `championship_name` | `championship_registration`: `id` de la solicitud, como en `/me/championship-registrations` |
| `league.entry_withdrawn` | `withdrawal`: `own`, `participant_name`, `category_name`, `championship_name` | `category`, o `null` si la categoría no es pública |
| `league.calendar_available` | `calendar`: `category_name`, `championship_name` | `category_calendar`: `id` de la categoría dentro de `/me/calendar` |
| `cup.phase_qualified` | `cup`: `stage` (`semifinal`, `final` o `third_place`), y `match` vigente de esa fase | `match` |

- En `league.entry_withdrawn`, `own` indica que la retirada es la del propio usuario o
  su pareja. `participant_name` es `null` en categorías no públicas. Nunca se incluye el
  motivo.

- `context.resolution_status` solo aparece en `match.dispute_resolved`. Es el estado
  que dejó la resolución: **solo `validated` significa que hay un resultado validado**.
  `submitted`, `scheduled`, `postponed` y `cancelled` no lo acreditan.
- Los nombres siguen la política de identidad pública. No se incluyen tanteos,
  comentarios ni quién actuó.
- `context` y `target` son `null` si el recurso ya no existe o el usuario ya no tiene
  acceso a él. Una categoría archivada retira el del calendario. El consumidor muestra entonces un texto genérico según `type`. El
  mismo tratamiento vale para un `type` que no conozca.
- `target` identifica el recurso, no una URL. `GET /matches/{id}` responde `404` en
  una categoría no pública, también a sus participantes. Ellos obtienen el detalle con
  `GET /matches/{id}/workflow`.

`GET /me/notifications/unread-count` devuelve en `data` los dos indicadores de la campana:

```json
{ "unread_count": 1, "has_new_club_updates": true }
```

`unread_count` cuenta sobre el mismo conjunto que el listado. `has_new_club_updates`, añadido en
6.D.4-c, indica si hay [novedades](#novedades-públicas-6d4-a) que la cuenta no ha consultado. Son
independientes y no se suman. Las demás respuestas de este apartado no cambian.

`PATCH /me/notifications/{id}/read` es idempotente y conserva la primera fecha de
lectura. Un identificador ajeno, inexistente o mal formado recibe el mismo `404`. La fecha se
conserva también si coinciden varios marcados, individuales o globales, desde conexiones distintas
([6.D-G3](05-testing.md#6d-g3--resolución-de-hallazgos)).

`POST /me/notifications/read-all` exige `until`, el `created_at` de la notificación más
reciente que ha visto el usuario:

```json
{ "until": "2026-12-27T10:00:00.123456Z" }
```

Marca las no leídas creadas hasta ese instante **incluido** y devuelve las que quedan.
Lo que llegue después sigue sin leer. `until` debe reenviarse **sin modificar**: un
`Date` de JavaScript pierde los microsegundos y otro formato recibe `422`.

Las dos escrituras y `POST /updates/seen` comparten un límite de 60 por minuto y usuario (`429`). Las lecturas
no consumen esa cuota. Marcar como leído no resuelve ninguna acción pendiente.

### Reprogramación de partidos

El backend expone tres endpoints autenticados independientes:

- `GET /api/v1/matches/{gameMatch}/reschedule-workflow`;
- `POST /api/v1/matches/{gameMatch}/request-reschedule`;
- `POST /api/v1/matches/{gameMatch}/confirm-reschedule`.

`request-reschedule` valida mediante un Form Request dedicado:

- `scheduled_date` es obligatorio, usa estrictamente `AAAA-MM-DD` y debe estar
  entre `1000-01-01` y la fecha equivalente a hoy más dos años, inclusive;
- `scheduled_time` es obligatorio y usa estrictamente `HH:MM` de 24 horas;
- `venue_id` es un entero obligatorio y debe identificar una pista existente;
- `comment` es texto opcional de hasta 2.000 caracteres.

No existe una restricción técnica de «hoy o posterior»: las fechas históricas
válidas dentro del intervalo están admitidas. `confirm-reschedule` no acepta
campos mutables. La autorización deportiva permanece en el servicio de dominio:
solo puede actuar un participante y, en dobles, cualquiera de sus miembros
representa al lado.

`GET /reschedule-workflow` y la confirmación serializan el partido mediante
`ParticipantMatchResource`. Conservan fecha, estado, tanteos solo validados,
participantes, pista y contexto básico de ronda/categoría/campeonato/temporada,
pero no exponen las claves internas, responsables, reportes ni timestamps del
`MatchResource` administrativo. En este contexto no se carga `winnerEntry`, por
lo que `winner_entry` no aparece.

Cada solicitud visible (`my_request`, `same_side_request_by_teammate`,
`opposite_request` y la solicitud devuelta por las escrituras) tiene esta
allowlist top-level exacta:

```json
{
    "side": "home",
    "requested_scheduled_date": "2026-10-10T18:30:00+02:00",
    "status": "submitted",
    "comment": "Propuesta",
    "requested_venue": { "id": 3, "name": "Pista Central" }
}
```

No incluye id de solicitud o partido, `user_id`, `player_id`,
`requested_venue_id`, timestamps, usuario, jugador ni email. La posición del
objeto dentro del workflow expresa quién realizó la solicitud sin publicar al
actor.

Sin propuesta propia ni rival, `can_submit` es `true`. El autor de una propuesta
`submitted` puede actualizarla mientras no exista una propuesta rival; durante
ese intervalo el workflow devuelve `can_submit: true`, `can_confirm: false` y
`blocked_reason: null`. Una solicitud de la pareja bloquea al otro miembro del
mismo lado. Una propuesta rival pendiente habilita `can_confirm`, y su
confirmación actualiza fecha y pista dentro de la misma transacción. Una vez
validadas ambas solicitudes no se reabre el flujo ni se introduce otro estado.

El backend rechaza partidos cerrados y colisiones exactas de pista/fecha/hora
dentro del mismo campeonato, y vuelve a comprobar la ocupación al confirmar.
Este límite no cubre todavía la ocupación física compartida entre campeonatos
ni añade garantías concurrentes nuevas.

Los dos `POST` comparten el limiter `match.reschedules`, de diez intentos por
minuto para la combinación de usuario autenticado e IP. Al superar la cuota
responden `429`, mantienen las cabeceras estándar de rate limit y usan el
envelope estable:

```json
{
    "message": "Demasiados intentos. Inténtalo de nuevo más tarde.",
    "data": null
}
```

El `GET` del workflow no está limitado por esta cuota.

La UI React de reprogramación todavía no está implementada; este endurecimiento
solo define el contrato backend que consumirá ese trabajo posterior.

---

# 8. Compatibilidad

Antes de modificar un endpoint debe comprobarse:

- si React lo consume;
- si existe un Resource asociado;
- si existen tests;
- si el cambio rompe el contrato actual.

---

# 9. Evolución prevista

Se consideran mejoras futuras:

- normalización completa del envelope;
- documentación OpenAPI;
- paginación homogénea;
- normalización de errores;
- metadatos comunes;
- revisión completa de serialización.

Estas mejoras deberán abordarse de forma coordinada y no mezclarse con pequeños desarrollos funcionales.

---

# 10. CMS público

La API pública incorpora lectura de páginas CMS publicadas mediante una estructura JSON de bloques.

## Listar páginas publicadas

`GET /api/v1/cms/pages`

Reglas:

- es público y no requiere autenticación;
- devuelve únicamente páginas con estado `published`;
- `published_at = null` significa publicación inmediata y la página es visible;
- una fecha pasada o igual al momento actual es visible;
- una fecha futura significa publicación programada y la página no es visible hasta alcanzarla;
- las páginas `draft` nunca son visibles;
- no devuelve bloques;
- no expone identificadores internos, estado, timestamps ni campos administrativos;
- el orden es `published_at` descendente y, en caso de empate, `id` descendente.

Respuesta:

```json
{
    "message": null,
    "data": [
        {
            "slug": "federarse",
            "title": "Federarse",
            "seo_description": "Información pública para federarse.",
            "published_at": "2026-06-24T10:00:00.000000Z",
            "url": "/contenidos/federarse"
        }
    ]
}
```

## Obtener página publicada por slug

`GET /api/v1/cms/pages/{slug}`

Reglas:

- es público y no requiere autenticación;
- devuelve únicamente páginas con estado `published`;
- `published_at = null` publica la página inmediatamente;
- si `published_at` tiene una fecha futura, la página todavía no se considera visible;
- las páginas inexistentes, en borrador o programadas para el futuro devuelven `404`;
- los bloques se devuelven ordenados por `order`;
- no expone identificadores internos, estado, timestamps ni claves foráneas del CMS.

Respuesta:

```json
{
    "message": null,
    "data": {
        "slug": "federarse",
        "title": "Federarse",
        "seo_title": "Federarse en Galotxas",
        "seo_description": "Información pública para federarse.",
        "published_at": "2026-06-24T10:00:00.000000Z",
        "blocks": [
            {
                "type": "heading",
                "order": 10,
                "data": {
                    "text": "Federarse"
                }
            }
        ]
    }
}
```

Tipos iniciales de bloque:

- `heading`: `{ "text": "...", "level": 2 }`;
- `text`: `{ "text": "..." }`;
- `list`: `{ "items": ["..."] }`;
- `image`: `{ "url": "...", "alt": "..." }`;
- `gallery`: `{ "urls": ["..."] }`;
- `button`: `{ "label": "...", "url": "..." }`;
- `document_link`: `{ "label": "...", "url": "..." }`.

El campo `data` es JSON estructurado y su forma depende del tipo de bloque. Esta base no incorpora todavía endpoints de noticias, formularios públicos ni subida de documentos o imágenes.

El listado y el detalle reutilizan el mismo criterio backend de publicación: estado `published` y fecha nula o no futura. La presentación administrativa «Programada» es derivada; no se expone un estado adicional ni cambia el envelope público.

## Consumo desde React

El frontend público consume este endpoint mediante la ruta:

`/contenidos/{slug}`

React renderiza los bloques con componentes controlados por `type` y no interpreta HTML libre. La ruta se mantiene bajo el prefijo `/contenidos` para evitar conflictos con rutas públicas ya existentes.

## Navegación CMS pública

`GET /api/v1/cms-navigation` es público, anónimo, no paginado y responde con
`Cache-Control: no-store`. Devuelve sólo la capa CMS dinámica; la navegación
estructural no sale de Laravel.

```json
{
    "message": null,
    "data": [
        {
            "slot": "club",
            "label": "Historia",
            "url": "/contenidos/historia",
            "sort_order": 10
        }
    ]
}
```

La allowlist exacta de cada item es `slot`, `label`, `url` y `sort_order`. Sólo
se incluyen placements `is_active = true`, del slot `club`, con relación
existente, página efectivamente publicada, etiqueta válida y slug distinto de
`nosotros`, `contacto`, `federarse` y `documentos`. El orden es `slot`,
`sort_order ASC`, `id ASC`; sin resultados devuelve `data: []`.

`url` no se persiste ni procede de la petición administrativa: el Resource la
deriva del slug actual. No se exponen ID, `cms_page_id`, activación, estado o
fecha editorial, timestamps ni relaciones. Pasar una página a borrador o
programarla en el futuro retira automáticamente su placement; republicarla lo
restaura si sigue activo.

---

# 11. Relación con otros documentos

- `00-glossary.md`
- `01-domain.md`
- `02-architecture.md`
- `08-resources.md`

## Escuela de Galotxas

### `GET /api/v1/school`

Endpoint público de sólo lectura implementado en 6B.4. No exige autenticación, no usa el limitador específico de inscripciones y no modifica estado.

Cuando no existe un programa con `is_public = true`, la ruta continúa existiendo y responde:

```json
{
  "message": null,
  "data": null
}
```

Este contrato no diferencia públicamente entre ausencia, privacidad o una configuración todavía incompleta y nunca selecciona un programa privado como fallback.

Cuando existe programa público, la forma es:

```json
{
  "message": null,
  "data": {
    "name": "Escuela de Galotxas",
    "description": "Presentación pública administrada.",
    "enrollment_information": "Proceso público administrado.",
    "enrollment_status": "open",
    "enrollments_open": true,
    "privacy_notice": {
      "id": "NOTICE-SCHOOL-ENROLLMENT",
      "version": "1.0.0",
      "privacy_url": "/legal/privacidad"
    },
    "default_location": {
      "id": 1,
      "name": "Canchas de Monóvar",
      "locality": "Monóvar",
      "address": null
    },
    "levels": [
      {
        "id": 1,
        "name": "Infantil/juvenil",
        "minimum_age": null,
        "maximum_age": null,
        "schedules": [
          {
            "id": 1,
            "day_of_week": 2,
            "starts_at": "17:00",
            "ends_at": "18:30",
            "location": {
              "id": 1,
              "name": "Canchas de Monóvar",
              "locality": "Monóvar",
              "address": null
            }
          }
        ]
      }
    ]
  }
}
```

`enrollment_status` admite `open`, `closed` y `unavailable`.
`enrollments_open` sólo es `true` en el primer estado y con aviso vigente.
`description` y `enrollment_information` proceden de Blade. Teléfono y correo
del programa o de solicitudes no forman parte del contrato. `default_location`
es nullable y sólo aparece como objeto si la ubicación habitual está activa.

Los niveles deben pertenecer al programa y ser activos y públicos; se ordenan por `sort_order` e `id`. Un nivel sin horario efectivo permanece en la colección con `schedules: []`. Los horarios exigen horario activo, nivel efectivo y ubicación activa; se ordenan por día ISO, hora inicial, `sort_order` e `id`. `day_of_week` utiliza ISO 1–7 y las horas usan `HH:MM`.

Los cuatro Resources públicos usan allowlist. Sólo se exponen los IDs de nivel, horario y ubicación. No se exponen ID de programa, flags, órdenes, claves foráneas, notas, timestamps, inscripciones, alumnado, usuarios, centros o actividades educativas.

### `POST /api/v1/school/enrollments`

Endpoint público de escritura implementado en 6B.2. No exige autenticación; si se presenta una sesión Sanctum válida, el backend toma exclusivamente de ella el `user_id` opcional. No crea cuenta, `Player`, perfil deportivo o permisos.

Payload admitido:

```json
{
  "participant_name": "Nombre completo",
  "participant_birth_date": "2012-08-01",
  "contact_phone": "600 000 000",
  "contact_email": "contacto@example.com",
  "guardian_name": "Nombre del representante",
  "guardian_relationship": "Madre",
  "school_level_id": 1,
  "privacy_acknowledged": true,
  "privacy_notice_id": "NOTICE-SCHOOL-ENROLLMENT",
  "privacy_notice_version": "1.0.0",
  "website": "",
  "public_identity_authorization": {
    "mode": "alias",
    "notice_version": "1.0.0",
    "guardian_authority_declared": true
  }
}
```

`school_level_id` y `public_identity_authorization` son opcionales; ID, versión
y confirmación de Privacidad son obligatorios y separados. `website` es el
honeypot y debe permanecer vacío para una persona. Si se informa nivel, debe
ser activo y público dentro del programa resuelto. Nombre, nacimiento no
futuro, teléfono válido y correo válido son obligatorios; un menor exige los
dos campos de representante y un adulto los normaliza a `null`.

La autorización opcional sólo se admite para menores cuando
`PUBLIC_IDENTITY_AUTHORIZATION_ENABLED=true`. `mode` admite `alias`,
`name_initial` o `anonymous`; los dos primeros exigen la declaración de
autoridad del representante. El objeto no altera el `201` ni bloquea la
inscripción si se omite o se elige `anonymous`. Su persistencia precede al
correo y un fallo de envío no revierte la solicitud.

El payload es cerrado. Se rechazan campos desconocidos y, expresamente,
`school_program_id`, `user_id`, `status`, fechas del ciclo, `admin_notes`,
`is_public` y `enrollments_open`. El servidor normaliza espacios, correo a
minúsculas y genera `requested_at`; toda solicitud real se crea `pending`. Un
honeypot relleno recibe el mismo `201` sin persistencia.

Respuesta `201 Created`:

```json
{
  "message": "La solicitud de inscripción se ha recibido correctamente.",
  "data": null
}
```

La respuesta no incluye identificador, estado, nombre, correo, teléfono, nivel, fechas ni notas. No existe código de seguimiento.

Errores:

- `409 Conflict` con `La inscripción no está disponible actualmente.` cuando
  la decisión central no está `open`; no distingue flag, ausencia, privacidad,
  cierre o configuración incompleta;
- `422 Unprocessable Entity` para validación de payload o nivel;
- `429 Too Many Requests` al superar cinco intentos por minuto para la combinación de IP y hash del correo normalizado.

El limitador se llama `school-enrollments`, no afecta al resto de la API y usa
un HMAC de IP y correo normalizado; nunca conserva el correo en claro en su
clave. El backend parte de `SCHOOL_ENROLLMENT_ENABLED=false`.

### Confirmación de identidad pública de menores

7D.2C2A añade tres POST anónimos y cerrados:

- `/api/v1/public-identity/confirmation/lookup`;
- `/api/v1/public-identity/confirmation/confirm`;
- `/api/v1/public-identity/confirmation/deny`.

Todos aceptan exclusivamente `{ "token": "…" }`. `lookup` devuelve sólo
`scope`, `mode`, `notice_version` y `expires_at`; nunca devuelve participante,
representante, correo o IDs. Confirmar y rechazar devuelven
`data.received = true`. Un token desconocido, usado, denegado o caducado
comparte `404` y el mismo mensaje genérico. Consulta y decisiones tienen rate
limits separados con claves HMAC que no conservan el token en claro.

Continúan ausentes:

- `GET /api/v1/school/enrollments` y cualquier consulta por ID;
- endpoints públicos de alumnos, centros o actividades;
- endpoints administrativos de `EducationalCenter` o `EducationalActivity`.

Los centros y actividades implementados en 6B.3 son deliberadamente privados y
administrativos. No forman parte de `GET /api/v1/school`, que se limita al
programa, contenido, estado, aviso, niveles, horarios y ubicaciones efectivas.
No existe API administrativa de Escuela: Blade utiliza rutas web con sesión,
CSRF y administrador activo.

Desde 6C, React consume ambos contratos exclusivamente en `/escuela`. La lectura conserva el orden y tolera datos parciales; el formulario sólo envía la allowlist documentada, no exige cuenta y no muestra identificador o estado interno tras `201`. La interfaz trata `409`, `422` y `429` sin ampliar ni modificar este contrato.

## Contacto institucional

### `GET /api/v1/contact/config`

Endpoint público anónimo. Sólo expone si el formulario está habilitado:

```json
{
  "message": null,
  "data": {
    "enabled": false
  }
}
```

No expone flag de notificación, destinatario, mailer, host, credenciales o
secretos. El default es `false`.

Si todos los gates técnicos son válidos, la allowlist es:

```json
{
  "message": null,
  "data": {
    "enabled": true,
    "notice_id": "NOTICE-CONTACT-FORM",
    "notice_version": "1.0.0",
    "privacy_url": "/legal/privacidad"
  }
}
```

Falta de flag, aviso compilado, URL, destinatario o persistencia devuelve sólo
`enabled: false`. La respuesta nunca expone remitente, destinatario, proveedor,
estado de notificación o motivo técnico.

### `POST /api/v1/contact-requests`

Endpoint anónimo protegido por feature flag y por un límite de cinco
solicitudes cada diez minutos para la combinación HMAC de IP y correo
normalizado. Payload allowlisted:

```json
{
  "name": "Nombre",
  "email": "persona@example.com",
  "subject": "Asunto",
  "message": "Mensaje con detalle suficiente.",
  "privacy_accepted": true,
  "privacy_notice_id": "NOTICE-CONTACT-FORM",
  "privacy_notice_version": "1.0.0",
  "website": ""
}
```

Nombre, correo RFC válido, asunto, mensaje, aceptación e identificación exacta
del aviso vigente son obligatorios.
`website` es el honeypot: si llega relleno con un payload válido, la respuesta
continúa siendo el mismo 201, pero no se guarda ni notifica nada.

Respuesta `201 Created`:

```json
{
  "message": "Tu mensaje se ha recibido correctamente.",
  "data": {
    "received": true
  }
}
```

La API devuelve 422 para validación, 429 para el límite y 503 con `data: null`
cuando cualquier gate de disponibilidad falla. No devuelve ID, estado, consentimiento,
IP/hash, destinatario o detalles de correo. La persistencia precede a la
notificación opcional; un fallo de mail conserva el registro y el 201. Ese
acuse acredita persistencia, no entrega de correo.

Desde 7C.2, `/club/contacto` consulta la configuración y muestra el formulario
sólo cuando `enabled` es exactamente `true`. La UI conserva el contenido CMS si
falla esta consulta, gestiona 201/422/429/503/red sin ampliar el envelope y no
expone ni persiste campos internos. El default productivo continúa desactivado;
privacidad y operación técnica quedan preparadas en 7D.2C2B; proveedor,
remitente verificado, entrega, logs, scheduler, backups y activación continúan
como gates de 7F.

### Colaboradores institucionales

`GET /api/v1/sponsors` es una lectura pública anónima y no paginada. Incluye
todos los registros que cumplen `is_active = true`, inicio nulo o inclusivo y
fin nulo o exclusivo, ordenados por `sort_order ASC, id ASC`. La allowlist es:

```json
{
  "message": null,
  "data": [
    {
      "id": 1,
      "name": "Empresa colaboradora",
      "logo": {
        "url": "https://api.example.test/api/v1/sponsors/1/logo",
        "width": 1200,
        "height": 600,
        "variants": [
          {
            "url": "https://api.example.test/api/v1/sponsors/1/logo/320",
            "width": 320,
            "height": 160,
            "mime_type": "image/webp"
          }
        ]
      },
      "website_url": "https://example.com"
    }
  ]
}
```

Sin colaboradores devuelve `data: []`. Nunca expone `logo_key`, orden,
activación, fechas, timestamps, disco o nombre original. No existe detalle
público. `GET /api/v1/sponsors/{sponsor}/logo` responde `404` ante registro no
efectivo, inexistente u objeto ausente, y `503` genérico ante fallo de storage;
en S3 responde `302` a una GET prefirmada corta. El JSON nunca persiste ni
entrega esa URL temporal. `GET /api/v1/sponsors/{sponsor}/logo/{width}` sólo
acepta una variante presente en un manifest válido. Sin manifest válido, el
objeto `logo` conserva `url`, `width` y `height` sin `variants`. La variante
mantiene la política HTTP de la master sponsor: `private, no-store`,
`X-Robots-Tag: noindex, nofollow`, `X-Accel-Redirect` en local y redirect
temporal corto en S3.

### Noticias

`GET /api/v1/news?page=1` devuelve exclusivamente noticias efectivamente
publicadas, ordenadas por `published_at DESC, id DESC` y paginadas de 12 en 12.
Una página fuera de rango responde `200`, `data: []` y metadata coherente:

```json
{
  "message": null,
  "data": [
    {
      "slug": "jornada-de-galotxes",
      "title": "Jornada de galotxes",
      "excerpt": "Resumen editorial.",
      "published_at": "2026-08-21T10:00:00+00:00",
      "image": {
        "url": "https://api.example.test/api/v1/news/jornada-de-galotxes/image",
        "width": 1600,
        "height": 900,
        "alt": "Material deportivo preparado para la jornada",
        "credit": null,
        "variants": [
          {
            "url": "https://api.example.test/api/v1/news/jornada-de-galotxes/image/640",
            "width": 640,
            "height": 360,
            "mime_type": "image/webp"
          }
        ]
      }
    }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 12,
    "total": 1,
    "has_more": false
  }
}
```

`GET /api/v1/news/{slug}` usa la misma proyección y añade `content_format`,
`body`, `blocks`, `seo_title`, `seo_description` y `social_image`. Borradores, futuras, eliminadas y slugs inexistentes
devuelven el mismo `404`. `GET /api/v1/news/{slug}/image` exige igualmente una
noticia efectiva; devuelve `404` si falta registro u objeto y `503` saneado si
falla storage. Local usa entrega interna y S3 un redirect temporal público.
`GET /api/v1/news/{slug}/image/{width}` exige la misma publicación y una
variante declarada por el manifest. Sin manifest válido se mantiene la master,
sus dimensiones persistidas, alt y crédito, sin `variants`.

Ninguna respuesta expone `status`, timestamps internos, `image_key`,
`image_source`, confirmación/responsable de derechos, disco o URL firmada
persistida. No existe endpoint por ID ni endpoint público de borradores.

#### Portada para redes

`social_image` aparece solo en el detalle, en ambos formatos: `url`, `width` (1200) y `height` (630), o `null` si no hay
portada. La URL es `GET /api/v1/news/{slug}/social/{version}`. `version` son 16 caracteres hexadecimales derivados de la
portada: cambia al sustituirla y no revela su clave.

La respuesta es siempre un JPEG de menos de 600 KB, sin metadatos y sin redirect. Las portadas verticales se muestran
enteras sobre fondo azul; las demás se recortan al centro. Devuelve `404` si la noticia no es pública, falta la portada
o la versión no es la vigente, y `503` saneado si falla storage o la imagen no se puede procesar.

#### Noticias por bloques

Solo afectan al detalle. El listado y Home no cambian.

- `content_format`: `text` o `blocks`.
- `body`: cadena no vacía en ambos formatos. En `blocks` es la proyección textual que genera el servidor, de hasta 20.000
  unidades UTF-16 (`body.length` en JavaScript) y siempre en UTF-8 válido. Al recortarla se procura conservar completos los
  grafemas, como los emojis compuestos o los acentos combinados, salvo que uno solo supere el límite disponible. El
  contenido original de `blocks` se conserva íntegro.
- `blocks`: `[]` en `text`. En `blocks`, los bloques en su orden, cada uno con `type` y `data`:

| `type` | `data` |
| --- | --- |
| `heading` | `level` (2, 3 o 4) y `text` |
| `text` | `paragraphs`: lista de párrafos; cada uno es una lista de fragmentos con `text` y, si procede, `bold`, `italic` y `href` |
| `image` | imagen: `url`, `width`, `height`, `variants` opcional, `alt`, `credit` y `caption` |
| `gallery` | `images`: lista ordenada de imágenes con la forma anterior |
| `list` | `ordered` e `items` |
| `button` | `label` y `url` |
| `document_link` | `label` y `url` |

El detalle corresponde siempre a una única versión publicada, aunque se guarde otra durante la lectura.

Ningún texto contiene HTML. Los enlaces son `http(s)`, rutas internas o `mailto`; `document_link` no admite `mailto`. En
`http(s)`, el puerto, si aparece, está entre 1 y 65535.
Un cliente debe omitir los tipos que no conozca y, si no puede representar ningún bloque, mostrar `body`.

```json
{
  "type": "image",
  "data": {
    "url": "https://api.example.test/api/v1/news/jornada-de-galotxes/images/7",
    "width": 700,
    "height": 400,
    "variants": [
      {
        "url": "https://api.example.test/api/v1/news/jornada-de-galotxes/images/7/320",
        "width": 320,
        "height": 183,
        "mime_type": "image/webp"
      }
    ],
    "alt": "Pista preparada para la jornada",
    "credit": null,
    "caption": "La pista, antes de empezar."
  }
}
```

`GET /api/v1/news/{slug}/images/{image}` y su variante `/{width}` responden solo si la noticia está efectivamente
publicada, la imagen le pertenece, la cita algún bloque guardado y su clave es válida para el perfil `content`. En otro
caso devuelven `404`: borradores, programadas, eliminadas, imágenes ajenas o pendientes, y anchos fuera del manifest.
Las condiciones que dependen de la base de datos se comprueban sobre una misma versión de la noticia. La
entrega es la misma que la de la portada: interna en local, redirect temporal en S3 y `503` saneado si falla storage.
La procedencia, la confirmación de derechos, la clave y la versión de edición no se exponen.

### Novedades públicas (6.D.4-a)

`GET /api/v1/updates` devuelve lo más reciente que es público en este momento. No admite
parámetros. Devuelve como máximo 20 elementos, sin paginación ni `meta`, con
`Cache-Control: no-store`. Sin novedades responde `200` y `data: []`.

**Acceso, desde 6.D.4-b:** exige sesión y cuenta activa, como `/me/*`: `401` sin sesión y `403`
con la cuenta inactiva. Todas las cuentas activas reciben lo mismo, con o sin perfil de jugador.
Sustituye al acceso anónimo de 6.D.4-a, que no llegó a desplegarse. El resto del contrato no
cambia, y los recursos anunciados siguen siendo públicos en sus propios endpoints.

```json
{
  "message": null,
  "data": [
    {
      "type": "league.result_officialized",
      "occurred_at": "2026-10-04T10:00:00.000000Z",
      "context": { "category_name": "Primera", "championship_name": "Liga de otoño" },
      "target": { "type": "category", "id": 12 }
    },
    {
      "type": "news.published",
      "occurred_at": "2026-10-02T09:00:00.000000Z",
      "context": { "title": "Jornada de galotxes" },
      "target": { "type": "news", "slug": "jornada-de-galotxes" }
    }
  ]
}
```

| `type` | `occurred_at` | `context` | `target` |
|---|---|---|---|
| `news.published` | Publicación efectiva | `title` | `news`, `slug` |
| `championship.published` | Primera publicación | `championship_name` | `championship`, `id` |
| `category.published` | Primera publicación | `category_name`, `championship_name` | `category`, `id` |
| `league.result_officialized` | Oficialización vigente | `category_name`, `championship_name` | `category`, `id` |
| `cup.result_officialized` | Oficialización vigente | `category_name`, `championship_name` | `category`, `id` |

- **Orden:** `occurred_at` descendente, con precisión de segundos. A igualdad, el orden de la
  tabla y después el registro más reciente. Es estable entre peticiones.
- **Destino:** siempre presente y accesible sin sesión en el momento de la respuesta. Un recurso
  que deja de ser público no aparece con destino nulo: desaparece.
- **Resultados oficiales:** solo se comunica el hecho. No incluyen nombres de participantes,
  posiciones, marcadores, quién oficializó ni motivos. Una reapertura los retira.
- **Identidad:** un elemento no tiene identificador propio. `type` y `target` lo distinguen
  dentro de una respuesta.
- Un consumidor debe tolerar los `type` que no conozca, con un texto genérico u omitiéndolos.
- **Confirmar la consulta, desde 6.D.4-c:** `POST /api/v1/updates/seen` con `until`, el
  `occurred_at` del primer elemento mostrado y **sin modificar** (`422` en otro formato):

  ```json
  { "until": "2026-10-04T10:00:00.000000Z" }
  ```

  Responde `{"has_new_club_updates": false}` en `data`, o `true` si queda algo posterior, por
  ejemplo publicado entre la carga y la confirmación. Afecta solo a la cuenta autenticada, es
  idempotente y nunca retrocede. Una fecha futura se limita al instante actual. Consultar la
  lista no confirma nada por sí solo.
- No incluye inscripciones, por el [defecto de zona horaria H7](06-roadmap.md#zona-horaria-de-los-plazos-de-inscripción).

### Identidad pública desde 7D.2B y 7D.2C2A

Los endpoints públicos de ranking, clasificación, calendario y partido usan
la proyección `public_display_name`. Para adultos es alias o, si falta, nombres
de pila más inicial del primer apellido. Menores, nacimiento ausente o datos
incompletos devuelven `Participante`. Desde 7D.2C2A, un menor puede proyectar
únicamente el modo de una autorización efectiva para
`public_competition_identity`; ausencia de vínculo, confirmación, conformidad
14–17, revisión, versión reconocida o vigencia vuelve a `Participante`. La
revocación se refleja inmediatamente. No se exponen edad, motivo, autorización,
correo, versión o estado.

Una entrada pública contiene sólo `entry_type` y `public_display_name`. Las
clasificaciones eliminan `entry_id`, `entry` y el antiguo `name`; los rankings
agregados eliminan `player_id`, `player` y `name`. Partido y calendario no
incluyen objetos/IDs de jugador, equipo o entrada, aunque conservan IDs de
entidades deportivas necesarios para rutas y contexto. Los contratos
autenticados y administrativos siguen separados y no pierden sus datos
operativos. No existe buscador ni perfil público de jugador.

---

## Mantenimiento

Siempre que se modifique el contrato público de un endpoint deberá revisarse este documento y, cuando proceda, la documentación específica correspondiente.

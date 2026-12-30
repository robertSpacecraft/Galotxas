# Resources — Galotxas

## Propósito

Este documento define la estrategia de serialización utilizada por la API de Galotxas.

Los Resources constituyen la capa de traducción entre el dominio interno del backend y los contratos de salida de la API.

No describen cómo se almacenan los datos, sino cómo deben exponerse a cada consumidor.

---

# 1. Principios

- Los Resources forman parte del contrato de la API en su contexto público, privado o administrativo.
- Un cambio en un Resource puede romper consumidores.
- El dominio y la API pueden evolucionar de forma parcialmente independiente.
- Los nuevos endpoints no deben devolver modelos Eloquent directamente.

---

# 2. Estado actual

El proyecto se encuentra en una migración progresiva hacia una serialización homogénea mediante Resources.

Actualmente conviven:

- endpoints completamente serializados mediante Resources;
- endpoints heredados pendientes de adaptación;
- distintas estrategias de serialización según la antigüedad del módulo.

Esta situación es conocida y aceptada.

La migración debe realizarse de forma incremental, aprovechando la evolución natural de cada módulo.

No se pretende una reescritura masiva únicamente para homogeneizar la serialización.

---

## Resources del usuario autenticado

`MeResource` compone la respuesta de `GET /api/v1/me` sin exponer modelos Eloquent directamente.

Delega los datos de cuenta en `UserResource` y el perfil deportivo opcional en `PlayerProfileResource`.

`UserResource` expone únicamente `id`, `name`, `lastname`, `email`, `role`, `active`, `has_player` y `profile_photo`. Este último es `null` o un objeto generado por `ProfilePhotoResource` con la URL estable autenticada. No serializa `profile_photo_path`, object keys, disco, URL temporal, credenciales, tokens, verificación de email, timestamps ni otros campos internos.

---

## Resource de calendario privado

`CalendarDayResource` serializa cada día devuelto por `GET /api/v1/me/calendar`.

Mantiene la agrupación mediante `date` y delega la serialización de cada partido en `ParticipantMatchResource`, evitando devolver modelos Eloquent directamente.

---

## Resource de rankings privados

`MyRankingResource` serializa cada fila devuelta por `GET /api/v1/me/rankings`.

Recibe una estructura explícita preparada por `BuildMyRankingsService` y expone únicamente campeonato, categoría, tipo y nombre de inscripción, posición y estadísticas deportivas. No expone el modelo `CategoryEntry` utilizado internamente para localizar al jugador.

`CategoryRankingResource` serializa la clasificación de una categoría para individuales y equipos. Expone posición, identidad visible de la entrada y estadísticas calculadas por `BuildCategoryRankingService`; el Resource no recalcula desempates.

`ChampionshipRankingResource` se utiliza en los rankings agregados de campeonato y temporada y redondea los valores ponderados sin alterar el orden preparado por sus Services. El redondeo, igual en `AllTimeRankingResource` y en las vistas Blade, está en `RankingDisplayRounding` ([ADR-070](07-decisions.md#adr-070--redondeo-de-presentación-en-los-rankings-agregados)).

`AllTimeRankingResource` serializa el ranking histórico. El campo `win_rate` es numérico, se redondea a dos decimales y representa un porcentaje en escala `0–100`. Un consumidor debe mostrar `50` como `50 %`, sin volver a multiplicarlo por `100`.

Ningún Resource calcula puntos. Los Services entregan `points` para categoría y Mi Panel, y `raw_points`/`weighted_points` para los agregados, después de aplicar el reparto base `3-0` o `2-1` y las ponderaciones de dominio. Los Resources conservan sus allowlists y sólo serializan esos valores; la corrección del reparto no añade ni renombra campos y el histórico se refleja dinámicamente sin persistir puntos.

## Resources del workflow de resultados

`ParticipantMatchResource` serializa el partido devuelto a un participante desde:

- `GET /api/v1/me/matches`;
- los partidos de `GET /api/v1/me/calendar`;
- `GET /api/v1/me/matches/pending-actions`, dentro de `PendingMatchActionResource`;
- `GET /api/v1/matches/{gameMatch}/workflow`;
- `POST /api/v1/matches/{gameMatch}/submit-result`;
- `POST /api/v1/matches/{gameMatch}/confirm-result`;
- `POST /api/v1/matches/{gameMatch}/dispute-result`;
- `GET /api/v1/matches/{gameMatch}/reschedule-workflow`;
- `POST /api/v1/matches/{gameMatch}/confirm-reschedule`.

Expone únicamente:

- id, fecha y estado del partido;
- tanteos y ganador oficiales cuando el partido está validado;
- participantes visibles con nombres deportivos;
- pista básica;
- ronda, categoría, campeonato y temporada básicos.

No expone reportes agregados, responsables internos, emails, claves foráneas de trazabilidad ni timestamps.

`ParticipantMatchResultReportResource` serializa `my_report`, `same_side_report_by_teammate`, `opposite_report` y los reportes de las respuestas de escritura. Expone solo `side`, `home_score`, `away_score`, `status` y `comment`. No expone usuario, email, `user_id`, `player_id`, ids internos ni timestamps.

Cuando el usuario autenticado no tiene perfil de jugador o no participa en el partido, el workflow utiliza `PublicMatchResource` y no entrega ningún reporte.

`MatchRescheduleRequestResource` serializa las solicitudes visibles del workflow
privado de reprogramación y las respuestas de sus dos escrituras. Su allowlist
top-level exacta es `side`, `requested_scheduled_date`, `status`, `comment` y
`requested_venue`; esta última contiene solo `id` y `name`. No expone id propio,
`game_match_id`, `user_id`, `player_id`, `requested_venue_id`, timestamps,
usuario, jugador, email ni otro dato del actor. Los slots `my_request`,
`same_side_request_by_teammate` y `opposite_request` aportan el contexto de autor
necesario sin duplicar identidad.

## Resource de acciones pendientes de partidos

`PendingMatchActionResource` serializa cada elemento de `GET /api/v1/me/matches/pending-actions`.

Expone únicamente:

- `type`, con uno de los valores `submit_result`, `confirm_result` o `under_review`;
- `match`, delegado en `ParticipantMatchResource`.

`confirm_result` solo corresponde a reportes pendientes anteriores a R1. Un resultado validado directamente, aunque admita discrepancia, no genera ninguna entrada.

No incluye reportes, comentarios, usuarios, emails, responsables, claves de trazabilidad ni timestamps internos. `under_review` representa un aviso informativo y no una acción editable. En dobles, el contrato mantiene una única entrada por partido para cada jugador que consulta, aunque los dos integrantes compartan la representación del mismo lado.

## Resources públicos CMS

`PublicCmsPageSummaryResource` serializa cada elemento de `GET /api/v1/cms/pages`.

Expone únicamente:

- `slug`;
- `title`;
- `seo_description`;
- `published_at`;
- `url`.

No expone bloques, id interno, estado, timestamps ni datos administrativos. El frontend React lo consume desde `/contenidos` para construir el índice público.

`PublicCmsPageResource` serializa la respuesta de `GET /api/v1/cms/pages/{slug}`.

Expone únicamente:

- `slug`;
- `title`;
- `seo_title`;
- `seo_description`;
- `published_at`;
- `blocks`.

No expone el id interno de la página, estado, timestamps ni datos administrativos.

`PublicCmsBlockResource` serializa cada bloque público de una página CMS.

Expone únicamente:

- `type`;
- `order`;
- `data`.

No expone id interno, `cms_page_id`, `sort_order` ni timestamps. El campo `data` contiene JSON estructurado y controlado por el tipo de bloque.

Estructura pública actual de `data`:

- `heading`: `text` y `level`;
- `text`: `text`;
- `list`: `items`;
- `image`: `url` y `alt`;
- `gallery`: `urls`;
- `button`: `label` y `url`;
- `document_link`: `label` y `url`.

El frontend React consume el resumen desde `/contenidos` y la página completa desde `/contenidos/:slug`. Los bloques se renderizan mediante componentes controlados por `type`, sin interpretar HTML libre.

Slugs institucionales recomendados para el CMS MVP:

- `prensa-media`;
- `nosotros`;
- `federaciones`;
- `academy`;
- `documentos`;
- `federarse`.

El seeder `InstitutionalCmsPageSeeder` puede crear estas páginas y sus bloques mínimos en entornos de desarrollo sin sobrescribir páginas existentes.

---

## Resources públicos de Escuela

`GET /api/v1/school` utiliza cuatro Resources cerrados:

- `PublicSchoolResource` expone nombre, presentación, explicación del proceso,
  estado de apertura, aviso mínimo, ubicación habitual activa nullable y
  niveles cargados;
- `PublicSchoolLevelResource` expone ID, nombre, edades nullable y horarios cargados, incluida la colección vacía;
- `PublicSchoolScheduleResource` expone ID, día ISO, horas `HH:MM` y ubicación activa cargada;
- `PublicSchoolLocationResource` reutiliza una única allowlist de ID, nombre, localidad y dirección para ubicación habitual y horarios.

`SchoolPublicOverviewService` entrega al Resource únicamente el programa
público y relaciones ya filtradas y ordenadas mediante eager loading.
`SchoolEnrollmentAvailabilityService` reutiliza esas relaciones cargadas para
evitar consultas adicionales por entidad y calcula `open|closed|unavailable`.
El envelope lo aporta `ApiResponse`: la ausencia de programa produce
`message: null` y `data: null`.

No forman parte de estos contratos el ID del programa, teléfono, correo, flags,
órdenes, claves foráneas, ranura generada, notas, timestamps, inscripciones,
alumnado, usuarios, centros o actividades. No existen Resources públicos para
`SchoolEnrollment`, `EducationalCenter` o `EducationalActivity`.

## Resources públicos de contacto

`PublicContactConfigResource` expone `enabled` como booleano. Cuando es `true`,
añade únicamente `notice_id`, `notice_version` y `privacy_url`; cuando falla un
gate devuelve sólo `enabled: false`. No serializa notificación, destinatario,
remitente, mailer, estados, códigos o flags adicionales.

`PublicContactRequestResource` es un acuse mínimo: siempre proyecta
`received: true` tras una persistencia válida o un descarte silencioso por
honeypot. No expone modelo, ID, estado, datos personales, consentimiento,
timestamps o hash. La bandeja Blade consume modelos directamente dentro del
contexto administrativo y no reutiliza estos Resources públicos.

---

## Inventario de Resources implementados

Los Resources públicos de competición reciben las entidades y relaciones ya restringidas por las consultas de sus controladores: el Resource serializa, pero no decide por sí mismo si una entidad es pública. Las relaciones anidadas de temporadas y campeonatos llegan filtradas para impedir lazy loading de descendientes privados. `is_public` permanece como detalle interno y no se expone en ninguno de estos Resources ni en los de partidos o rankings.

Desde 6.C, `SeasonResource`, `ChampionshipPublicResource` y
`CategoryPublicResource` añaden `image`, siempre como `{ "url": "<ruta Laravel
estable>" }` o `null`. La colección anidada de Campeonatos en Temporada y la de
Categorías en Campeonato usan el descriptor de su entidad correspondiente; no
heredan imágenes del padre. Ningún Resource expone `image_path`, disco, bucket,
object key o URL firmada.

Desde 7D.2B, las entradas de partido/calendario contienen sólo `entry_type` y
`public_display_name`; standings y rankings usan la misma proyección y omiten
IDs y modelos personales. 7D.2C2A no añade campos: los Services cargan las
autorizaciones necesarias y `PublicPlayerIdentityService` decide si un menor
puede usar `alias` o `name_initial`. Resource y frontend nunca reciben estado,
correo, nacimiento, alcance, versión, motivo o ID de autorización.

| Resource | Contexto y uso actual |
|---|---|
| `SeasonResource` | listado público de temporadas y campeonatos cargados |
| `ChampionshipPublicResource` | listado/detalle público de campeonatos |
| `CategoryPublicResource` | detalle público de categoría |
| `AdminSeasonResource` | CRUD API administrativo de temporadas; incluye estado, fechas e `is_public` |
| `AdminChampionshipResource` | CRUD API administrativo de campeonatos; incluye campos administrables y temporada mínima |
| `AdminCategoryResource` | CRUD API administrativo de categorías; incluye campos administrables y jerarquía mínima |
| `CategoryScheduleRoundResource` | calendario público de una categoría |
| `CategoryRankingResource` | ranking público de categoría |
| `ChampionshipRankingResource` | rankings públicos de campeonato y temporada |
| `AllTimeRankingResource` | ranking histórico público |
| `PublicMatchResource` | detalle público y fallback seguro del workflow para no participantes |
| `PublicCmsPageSummaryResource` | índice público CMS |
| `PublicCmsPageResource` | detalle público CMS |
| `PublicCmsBlockResource` | bloques estructurados de una página pública |
| `PublicSchoolResource` | agregado público de Escuela y apertura efectiva |
| `PublicSchoolLevelResource` | niveles efectivos y sus horarios cargados |
| `PublicSchoolScheduleResource` | horario efectivo, día ISO, horas y ubicación |
| `PublicSchoolLocationResource` | ubicación pública reutilizada por programa y horarios |
| `PublicContactConfigResource` | flag público allowlisted del formulario institucional |
| `PublicContactRequestResource` | acuse mínimo de recepción sin datos internos o personales |
| `UserResource` | cuenta del usuario autenticado dentro de `MeResource` |
| `ProfilePhotoResource` | referencia privada allowlisted a la imagen propia autenticada |
| `PlayerProfileResource` | perfil deportivo privado del propio usuario y respuestas de auth |
| `MeResource` | composición privada de cuenta y perfil opcional |
| `ChampionshipRegistrationRequestResource` | solicitudes del propio usuario y gestión administrativa |
| `CalendarDayResource` | agrupación privada por día; delega cada partido en `ParticipantMatchResource` |
| `MyRankingResource` | posición privada del jugador en sus categorías |
| `MatchResource` | contrato amplio de los endpoints API administrativos de partidos |
| `MatchResultReportResource` | trazabilidad completa de reportes en API administrativa de conflictos |
| `MatchRescheduleRequestResource` | solicitud mínima del workflow privado de reprogramación |
| `ParticipantMatchResource` | partidos de Mi Panel y workflows privados de resultado y reprogramación |
| `ParticipantMatchResultReportResource` | reporte mínimo visible al participante |
| `PendingMatchActionResource` | acción pendiente segura de Mi Panel |

No existe un Resource específico de partido para administradores. La administración utiliza actualmente `MatchResource` y `MatchResultReportResource`; introducir otro contrato sería una decisión futura, no un hecho implementado.

Los tres Resources administrativos de competición evitan serializar modelos Eloquent completos. `AdminSeasonResource` expone `id`, nombre, estado, `is_public`, fechas y timestamps. `AdminChampionshipResource` añade identificador de temporada, slug, descripción, tipo, estado de inscripción, sus intervalos y una temporada mínima. `AdminCategoryResource` incluye identificador de campeonato, slug, descripción, nivel, género, estado y una jerarquía mínima campeonato-temporada. Los dos últimos también incluyen `is_public` propio y de los padres necesarios para el contexto administrativo.

`image_path` no forma parte de ningún contrato. Los Resources administrativos tampoco incluyen un descriptor de imagen y su API no gestiona ficheros; la subida o retirada se expresa sólo en los formularios Blade. `is_public` aparece únicamente en los Resources de administración y permanece ausente de todos los Resources públicos.

## Límites de seguridad por contexto

- `PublicMatchResource` no incluye reportes, comentarios, responsables ni timestamps y solo publica tanteo/ganador cuando el partido está `validated`.
- `ParticipantMatchResource` añade el contexto competitivo necesario, pero mantiene fuera reportes agregados, emails, responsables, claves foráneas de trazabilidad y timestamps.
- `ParticipantMatchResultReportResource` limita cada reporte a lado, tanteo, estado y comentario.
- `MatchRescheduleRequestResource` limita cada solicitud a lado, fecha propuesta, estado, comentario y pista básica; no identifica al actor ni expone ids técnicos o timestamps.
- `PendingMatchActionResource` solo añade el tipo de acción y el partido mínimo del participante.
- los tres Resources públicos CMS omiten IDs internos, estado administrativo, claves foráneas y timestamps de edición.
- los cuatro Resources públicos de Escuela omiten contacto, programa, flags,
  órdenes, notas, timestamps, claves foráneas y cualquier dato de
  inscripciones, centros o actividades.
- `UserResource`, `PlayerProfileResource` y `ChampionshipRegistrationRequestResource` pueden contener datos personales o administrativos y no deben reutilizarse en endpoints de lectura anónima. `MatchRescheduleRequestResource` es mínimo, pero su comentario y propuesta pertenecen igualmente al workflow privado.
- `ProfilePhotoResource` no contiene la key: sólo existe en el contexto propio autenticado y no debe incorporarse a Resources deportivos públicos, CMS o Sponsors.
- `MatchResource` y `MatchResultReportResource` contienen identificadores, responsables y trazabilidad del contexto administrativo; ambos están prohibidos para un detalle público o de participante nuevo.

`MatchResource` ya no se usa en “mis partidos”, calendario ni reprogramación. Se mantiene como contrato amplio de la API administrativa; no existe un Resource administrativo alternativo.

---

# 3. Responsabilidades

Un Resource debe:

- seleccionar los datos que se exponen;
- ocultar información interna;
- transformar relaciones cuando sea necesario;
- mantener un formato estable;
- representar únicamente el contexto para el que fue diseñado.

No debe:

- ejecutar reglas de negocio;
- consultar la base de datos;
- decidir permisos;
- calcular rankings;
- implementar lógica deportiva.

---

# 4. Resources por contexto

La estrategia oficial del proyecto es:

**Un contexto funcional ⇒ un Resource.**

No reutilizar un Resource únicamente porque comparte parte de los datos.

Ejemplos implementados actualmente:

- PublicMatchResource
- ParticipantMatchResource
- ParticipantMatchResultReportResource
- MatchRescheduleRequestResource
- PendingMatchActionResource
- PublicSponsorResource
- MatchResource y MatchResultReportResource para el contexto administrativo amplio

Los seis primeros son contratos específicos por contexto. `MatchResource` y `MatchResultReportResource` forman el contrato administrativo amplio de partidos y conflictos.

`PublicSponsorResource` es una allowlist cerrada: `id`, `name`, el objeto
`logo` con URL estable y dimensiones, y `website_url` nullable. No serializa
`logo_key`, orden, flags, ventana temporal, timestamps, disco o nombre
original. La consulta decide antes la efectividad; el Resource no ejecuta ese
scope ni genera una URL firmada persistible.

---

# 5. Contextos habituales

## Público

Información visible sin autenticación.

Debe excluir:

- emails;
- comentarios internos;
- usuarios responsables;
- trazabilidad administrativa.

## Participante autenticado

Información necesaria para la experiencia del jugador autenticado.

## Administrador

Información completa necesaria para gestionar la competición.

---

# 6. Relaciones

Las relaciones deben exponerse únicamente cuando aporten valor al consumidor.

Evitar:

- árboles excesivamente profundos;
- relaciones completas innecesarias;
- dependencias circulares.

Seleccionar únicamente los campos relevantes.

---

# 7. Enums

Los enums deben serializarse de forma explícita y estable.

No depender del comportamiento automático de Eloquent cuando ello pueda afectar al contrato.

---

# 8. Seguridad

Los Resources constituyen una capa adicional de protección.

Aunque una ruta esté protegida por middleware, el Resource solo debe exponer la información necesaria para ese contexto.

---

# 9. Relación con la API

El contrato API depende directamente de los Resources.

Antes de modificar un Resource debe comprobarse:

- compatibilidad con React;
- impacto sobre otros consumidores;
- tests existentes;
- documentación.

---

# 10. Buenas prácticas

Preferir:

- Resources pequeños;
- responsabilidad única;
- nombres descriptivos;
- serialización explícita;
- estabilidad del contrato.

Evitar:

- condicionales según contexto;
- reutilización excesiva;
- exposición accidental de datos internos;
- devolver modelos Eloquent completos.

---

# 11. Evolución prevista

El objetivo arquitectónico es que todos los endpoints relevantes utilicen Resources específicos y coherentes con su contexto funcional.

La adopción se realizará de forma progresiva conforme evolucionen los distintos módulos del proyecto.

Con la evolución del sistema de gestión de contenidos (CMS), deberá mantenerse de forma estricta la separación de Resources: los Resources administrativos podrán incluir metadatos, estado de borrador o trazabilidad, mientras que los Resources públicos seguirán entregando únicamente información visible para usuarios anónimos.

## Noticias públicas en 7F.2E

`PublicNewsArticleSummaryResource` es la allowlist del listado: `slug`, `title`,
`excerpt`, `published_at` e `image` (`url`, `width`, `height`, `alt`, `credit`).
`PublicNewsArticleResource` amplía esa forma únicamente con `content_format`, `body`, `blocks`, `seo_title`,
`seo_description` y `social_image`. Ambos reciben sólo modelos ya filtrados por publicación
efectiva y nunca serializan Eloquent de forma automática.

Quedan excluidos de ambos contextos `status`, `created_at`, `updated_at`,
`deleted_at`, `image_key`, `image_source`, derechos, administrador confirmante,
disco y URLs temporales. La URL de imagen es la ruta Laravel estable por slug;
la firma S3, cuando existe, pertenece únicamente a la respuesta binaria.

---

## Mantenimiento

Cuando cambie la estrategia de serialización deberá actualizarse este documento y, cuando corresponda, `03-api-contract.md`.

# Arquitectura — Galotxas

## Propósito

Este documento describe la arquitectura técnica del proyecto Galotxas y la relación entre sus distintas capas.

Complementa a `01-domain.md`, que describe el funcionamiento del negocio. Aquí se explica cómo dicho dominio se implementa técnicamente.

---

# 1. Visión general

Galotxas es un monorepo compuesto por dos aplicaciones que comparten un mismo dominio y una única base de datos.

Componentes principales:

- Frontend React.
- Backend Laravel.
- MariaDB.
- Docker como entorno de desarrollo y pruebas.

El backend constituye la fuente de verdad del dominio ejecutable y de la publicación de contenido administrable. `knowledge/` es la fuente editorial del conocimiento canónico y estable. `legal/` es la fuente versionada de los textos legales públicos y no forma parte del CMS ni de Knowledge.

---

# 2. Arquitectura actual

Actualmente el proyecto se encuentra en una fase de consolidación.

Conviven componentes ya adaptados al patrón arquitectónico objetivo con otros que todavía mantienen una implementación heredada.

Esto es una decisión consciente para priorizar la estabilidad del proyecto y evitar reescrituras innecesarias.

Ejemplos:

- coexistencia de endpoints ya serializados mediante Resources con otros pendientes de normalización;
- controladores con distintos niveles de extracción hacia Services;
- panel administrativo Blade y frontend React funcionando de forma paralela.

La arquitectura documentada debe reflejar este estado real.

---

# 3. Arquitectura objetivo

La evolución prevista del proyecto persigue:

- separación clara entre Controllers, Services y Resources;
- utilización sistemática de Resources en la API;
- reducción progresiva de lógica en controladores;
- contrato API homogéneo;
- reutilización de Services;
- mantenimiento de compatibilidad con los consumidores existentes.

La arquitectura objetivo constituye una guía para el desarrollo futuro y no implica que todas las áreas del proyecto hayan alcanzado todavía ese nivel de homogeneidad.

---

# 4. Capas de la aplicación

## Frontend React

Responsabilidades:

- interfaz pública;
- zona privada del participante;
- navegación;
- experiencia de usuario;
- consumo de la API.

No implementa reglas deportivas.

## Backend Laravel

Responsabilidades:

- dominio;
- autenticación;
- autorización;
- API REST;
- panel administrativo Blade;
- persistencia;
- generación de competiciones;
- rankings;
- validación de resultados.

Toda decisión deportiva pertenece al backend.

## Frontera de interfaz aprobada para el post-MVP

La internacionalización y la evolución visual aprobadas para el post-MVP
pertenecen a la interfaz pública y autenticada React. React resolverá la
localización de interfaz y los temas Light/Dark/System; esto no lo convierte en
fuente de contenido ni impide que Laravel persista o sirva en el futuro
traducciones de CMS, Noticias u otras fuentes públicas.

El panel administrativo continúa siendo Laravel/Blade, exclusivamente en
castellano y con su diseño actual. No participa en el selector de idioma, en
Liquid Glass ni en Light/Dark/System salvo decisión explícita posterior. Estas
capacidades están aprobadas arquitectónicamente, pero todavía no están
implementadas; ADR-046 y ADR-047 conservan el detalle.

## Base de datos

MariaDB es el único motor soportado por el proyecto.

No existe compatibilidad con SQLite.

Las pruebas utilizan una instancia MariaDB completamente aislada.

## Fuente legal build-time

`legal/` contiene exactamente Aviso legal, Privacidad y Cookies con metadatos
versionados. `frontend/scripts/legal/` aplica una allowlist y genera
`frontend/src/generated/legal/public-legal.json`; React consume sólo esa
proyección mediante una feature diferida. El build comprueba su sincronía y no
consulta Laravel, MariaDB, CMS o `knowledge/` para renderizar esas páginas.

Los borradores históricos permanecen en `docs/legal-drafts/` fuera del
compilador. La publicación en Git no activa Contacto, correo, consentimientos,
imágenes o despliegue.

## Aislamiento de entornos Docker

Desarrollo, integración backend y E2E son proyectos Compose distintos y explícitos:

- `galotxas` usa `docker-compose.yml`, su red propia y el único volumen persistente de desarrollo;
- `galotxas-test` usa `docker-compose.test.yml`, una red propia y MariaDB sobre `tmpfs`;
- `galotxas-e2e` usa `docker-compose.e2e.yml`, una red propia y MariaDB sobre `tmpfs`.

Los archivos de test no declaran `container_name` ni referencian la red o el volumen de desarrollo. Los runners pasan siempre `--project-name` y el archivo absoluto esperado. Antes de cualquier cleanup, una guarda inspecciona `docker compose config`, el entorno, la base y los recursos etiquetados; sólo un helper validado puede ejecutar `down --volumes --remove-orphans`. El contrato completo está en `13-docker-environment-isolation.md`.

## Arquitectura híbrida de contenidos

La arquitectura pública aprobada conecta tres canales diferentes:

1. **Dominio funcional:** `Laravel → API → React` para competición, inscripciones, calendarios, resultados y rankings.
2. **Contenido administrable:** `Panel Blade → base de datos → API pública → React` para contenido institucional, noticias, actividades, convocatorias y demás información editable sin despliegue.
3. **Conocimiento canónico:** `knowledge/ → compilador validado → datos generados → React` para Manual, Reglamento, Conceptos y contenido pedagógico estable.

Los tres canales disponen ya de una base comprobable. En el tercero, Fase 5A implementa el contrato editorial, el validador, el compilador determinista y un artefacto JSON canónico versionado. Fase 5A.1 aprueba editorialmente el Reglamento inicial, normaliza los 40 documentos a un único H1 y deja todo el corpus en estado `Vigente`. Fase 5B añade una proyección pública independiente, un repositorio frontend, un renderer seguro y las rutas iniciales de Aprende a jugar y el Manual. Fase 5C completa esa experiencia con contexto local, índices derivados de headings compilados, navegación canónica dentro de cada colección, fragmentos estables y carga diferida de toda la rama. La primera versión no utiliza MDX, HTML ejecutable, base de datos, API Laravel ni CRUD Blade.

Una misma pieza no debe mantenerse de forma editable en más de un canal. Los criterios de elección y la matriz de fuentes se definen en `10-content-governance.md`.

### Contrato híbrido de Escuela de Galotxas

Fases 6A y 6A.1 definen Escuela como una vertical híbrida independiente de Aprende a jugar, Club y Competición. 6B.1 implementa su núcleo operativo, 6B.2 añade el flujo privado de inscripciones y 6B.3 incorpora centros y actividades exclusivamente administrativos:

- `knowledge/` podrá aportar metodología, iniciación y recursos pedagógicos estables únicamente cuando exista una colección real y aprobada; mientras tanto, Escuela enlazará al Manual existente;
- Laravel/MariaDB es la fuente del programa permanente, niveles, horarios, ubicaciones, inscripciones, centros, actividades y datos personales;
- Blade administra programa, niveles, ubicaciones, horarios, inscripciones, centros y actividades;
- `GET /api/v1/school` entrega sólo contenido administrado, estado de apertura,
  aviso, niveles, horarios y ubicaciones efectivos; no entrega contactos;
- `POST /api/v1/school/enrollments` recibe solicitudes anónimas o vinculadas opcionalmente a la sesión, siempre pendientes y sujetas a revisión;
- React compone `/escuela` y su formulario desde la API, pero no almacena contenido editorial ni decide visibilidad o mayoría de edad;
- el CMS genérico podrá conservar piezas no estructuradas, pero nunca alumnos, centros, actividades, horarios o solicitudes.

El contrato completo queda formado por `SchoolProgram`, `SchoolLevel`, `SchoolSchedule`, `SchoolLocation`, `SchoolEnrollment`, `EducationalCenter` y `EducationalActivity`. Todos disponen de persistencia y dominio. `SchoolEnrollment` añade su servicio transaccional, controlador público de escritura y administración Blade. `EducationalActivityService` es el único punto para crear actividades planificadas, aplicar las transiciones definitivas, validar alumnado al completar y borrar únicamente registros planificados; sus controladores Blade no aceptan `status` desde el formulario general.

`SchoolLocation` es propia del dominio escolar y se comparte entre horarios y actividades. El `Venue` existente no se reutiliza: el generador de liga trata todos los registros de `venues` como pistas competitivas y sus relaciones y restricciones de borrado están acopladas a partidos y reprogramaciones.

La persistencia mantiene defaults privados e inactivos y claves foráneas
restrictivas. `SchoolProgramService` coordina la escritura y, desde 7E, impide
declarar abierta una configuración incompleta. MariaDB completa la garantía
concurrente mediante `public_slot`; no se despublica silenciosamente otro
registro.

Los scopes `effectivelyPublic()` de programa, nivel y horario centralizan la futura consulta pública. El horario efectivo exige programa público, nivel activo y público, horario activo y ubicación activa; no se propagan flags al ocultar padres. `SchoolDayOfWeek` aporta el valor ISO int-backed y las etiquetas administrativas.

La Escuela admite menores y adultos. El representante se exige sólo al menor calculado desde nacimiento y fecha de solicitud; teléfono y correo siempre son obligatorios. No se gestionan plazas, pagos, asistentes nominales de centros o cuentas obligatorias.

`SchoolEnrollmentAvailabilityService` es la única decisión de apertura:
configuración completa, aviso vigente, apertura declarada y
`SCHOOL_ENROLLMENT_ENABLED=true`. La flag parte de `false`; React no tiene una
flag paralela. `SchoolEnrollmentService` valida esa decisión dentro de la
transacción, la coherencia programa–nivel y las transiciones admitidas.

La escritura pública se limita a cinco intentos por minuto mediante un HMAC de
IP y correo normalizado e incorpora honeypot silencioso. La respuesta `201`
sólo contiene confirmación genérica; programa no disponible responde `409` sin
distinguir la causa. No existen lectura, consulta individual, Resources
públicos ni API administrativa de inscripciones.

Centros y actividades constituyen un subdominio operativo separado de las inscripciones. Sus dos tablas usan claves foráneas restrictivas, sus registros no se publican, Blade es su único consumidor y no existe API pública o administrativa. Los centros nacen inactivos; las actividades nacen `planned` y sólo pasan a `completed` o `cancelled`. Desactivar un centro o una ubicación preserva las relaciones históricas y sólo bloquea asociaciones nuevas.

`SchoolPublicOverviewService` centraliza la consulta pública de sólo lectura: resuelve el programa público, restringe y ordena niveles y horarios, limita las columnas cargadas y obtiene todas las relaciones mediante eager loading. `SchoolController` sólo coordina esa consulta y el envelope. `PublicSchoolResource`, `PublicSchoolLevelResource`, `PublicSchoolScheduleResource` y `PublicSchoolLocationResource` aplican allowlists por contexto y no consultan la base de datos.

La ausencia de programa público devuelve `200` con `data: null`. Con programa
público, `open`, `closed` y `unavailable` separan apertura de configuración
incompleta sin exponer causas técnicas. Teléfono, correo, inscripciones,
usuarios, centros, actividades, notas, flags y timestamps permanecen fuera de
la lectura.

Fase 6C completa el consumidor React en `frontend/src/features/school/`: servicio Axios y normalización ligera, hook remoto local, helpers puros, landing diferida y formulario. El cliente conserva el orden recibido, no importa el corpus Knowledge, no persiste datos personales y trata `data: null` como ausencia válida. Fase 6C.1 revalida ese cierre tras separar los tres entornos Docker; no cambia el dominio ni los contratos School. El contrato completo está en `12-school-of-galotxas.md`.

Fase 7E añade contenido público administrable al programa, primera capa
`NOTICE-SCHOOL-ENROLLMENT`, trazabilidad y retención. La purga es manual,
idempotente y con `--dry-run`; no se conecta al scheduler. Los gates y la
matriz operativa están en `26-school-operational-readiness.md` y ADR-040.

## Canalización build-time de Knowledge

`frontend/scripts/knowledge/` descubre únicamente las cuatro colecciones aprobadas, parsea el subconjunto escalar del front matter, valida UTF-8/LF, metadatos, IDs, slugs, rutas lógicas, headings, referencias y contenido no ejecutable, y serializa dos artefactos con `schemaVersion: 1`: `frontend/src/generated/knowledge/knowledge.json`, que conserva el corpus editorial completo, y `frontend/src/generated/knowledge/public-knowledge.json`, que sólo contiene documentos `Vigente`. Cada documento exige exactamente un H1 inicial coincidente con `titulo`, niveles H1–H6 y una jerarquía sin saltos; las secciones y subsecciones actuales usan H2 y H3.

El grafo editorial también forma parte del contrato canónico: un documento `Vigente` sólo puede referenciar otro documento `Vigente`. Los borradores futuros podrán relacionarse con borradores o vigentes dentro del artefacto canónico, pero se excluyen por completo de la proyección pública. Si una referencia pública explícita no resuelve a otro documento público y a una ruta permitida, la generación falla antes de escribir. El corpus actual proyecta 40 documentos y cuatro colecciones.

El mismo corpus genera los mismos bytes en ambos artefactos: colecciones, documentos, headings y referencias tienen orden explícito; los JSON no incorporan tiempo de ejecución, rutas absolutas, usuario o metadatos Git. La escritura coordinada prepara las dos salidas temporales, conserva copias de las versiones anteriores y restaura ambas si falla cualquiera de las promociones.

Los dos artefactos se versionan porque no existe todavía configuración CI o de despliegue que garantice acceso desde una raíz `frontend/` a la carpeta hermana `knowledge/`. Por esa misma razón, `npm run dev` y `npm run build` no ejecutan implícitamente el compilador. `npm run knowledge:check` valida en memoria ambas salidas y su determinismo sin escribir; `npm run knowledge:build` regenera el par y la suite comprueba su sincronía byte a byte.

La proyección transforma durante build el subconjunto real de Markdown en nodos serializables de heading, párrafo, listas, tabla, separador, texto, negrita, énfasis y referencia. El H1 se excluye de los bloques; React lo toma de `title`. Cualquier HTML, imagen, blockquote, bloque de código, lista anidada, tabla inconsistente o inline ambiguo no soportado bloquea la proyección. `frontend/src/features/knowledge/` importa exclusivamente el artefacto público, valida su versión y resuelve colecciones, documentos y rutas. `KnowledgeRenderer` convierte sólo esos nodos a HTML semántico y enlaces React, sin `dangerouslySetInnerHTML`, parsing Markdown o peticiones HTTP.

La canalización no crea una API, CMS o segunda fuente editorial. Las rutas `/aprende-a-jugar`, `/aprende-a-jugar/manual`, `/aprende-a-jugar/manual/reglamento/:slug` y `/aprende-a-jugar/manual/conceptos/:group/:slug` consumen la proyección local. `App.jsx` registra esas mismas rutas mediante `React.lazy` y `Suspense`: el repositorio, el renderer y `public-knowledge.json` quedan fuera del chunk inicial y sólo se descargan al entrar en Aprende. El fallback anunciado no añade otro `<main>` o `h1`, y los errores de carga no se convierten en la 404 documental. El contrato completo, las colecciones, nodos y exclusiones se mantienen en `11-knowledge-pipeline.md`.

## Base de visibilidad de la competición

La competición funcional separa dos dimensiones persistidas:

- **estado operativo**, expresado por los estados propios de temporada, campeonato o categoría;
- **visibilidad declarada**, expresada por el booleano `is_public` y gestionada desde Blade.

`is_public` no se deriva de estados, fechas, inscripciones, calendarios o resultados. Los modelos `Season`, `Championship` y `Category` lo castean a booleano y los nuevos registros son privados por defecto. La migración de incorporación marca como públicos los registros preexistentes para preservar su accesibilidad anterior.

La administración valida la jerarquía Temporada → Campeonato → Categoría al activar la visibilidad. Desactivar un padre no propaga escrituras a sus hijos: la visibilidad declarada de cada descendiente se conserva. La visibilidad efectiva es la conjunción de los flags de la rama completa.

`Season`, `Championship`, `Category` y `GameMatch` ofrecen scopes locales `effectivelyPublic()` y métodos de instancia basados en la misma consulta. No existen global scopes: cada controlador público opta expresamente por el filtro, mientras administración, generación, servicios internos y endpoints personales mantienen acceso a las entidades relacionadas con el usuario.

Los listados filtran primero la entidad raíz y restringen el eager loading de campeonatos y categorías, por lo que un Resource no puede serializar descendientes privados ni provocar lazy loading sin filtrar. Los detalles públicos verifican la misma regla y responden `404` cuando la rama es privada. Los rankings públicos activan explícitamente el filtro de partidos, sin cambiar el conjunto utilizado por los mismos Services en ámbitos internos.

`is_public` no forma parte de ningún contrato público. Los modelos ocultan el flag de su serialización Eloquent y no lo admiten mediante asignación masiva. Tanto Blade como la API administrativa lo asignan de forma explícita después de validar la misma jerarquía. No se añade un índice simple sobre el booleano, de baja cardinalidad: cualquier optimización de las consultas jerárquicas queda condicionada a medición real.

## Procedencia operacional de Liga

La escritura de genesis comparte la transacción de alta de categoría.
D07 usa la raíz de campeonato y el alcance E6 existente para reemplazar el
calendario y confirmar el lote completo de manifests. Los cambios de cohorte
que requieren un calendario nuevo entran por esa misma raíz. La retirada
confirma la observación con el estado, la evidencia y las revisiones bajo
mutex de categoría. El loader entrega una fuente al consumidor dentro de la
unidad física protegida y el clasificador sigue siendo puro.
[Contrato de procedencia](36-league-provenance-and-official-evidence.md#b2c3c4--implementación-local).

## API administrativa de competición

Los CRUD API de temporadas, campeonatos y categorías se mantienen separados de las consultas públicas aunque compartan modelos y reglas de integridad. Sus rutas planas bajo `/api/v1/admin` requieren Sanctum, usuario activo y rol administrador; no aplican `effectivelyPublic()`, por lo que permiten gestionar registros privados.

Las escrituras reutilizan los Form Requests de Blade cuando el contrato coincide. La creación plana de categorías amplía esas reglas mediante un Request API específico que exige un `championship_id` existente; la actualización no admite ese campo y conserva la relación. Los métodos de escritura de estos tres CRUD trabajan exclusivamente con `validated()`, construyen los atributos permitidos de forma explícita, derivan los slugs existentes del nombre y asignan `is_public` fuera de la asignación masiva. `image_path`, `image`, `remove_image`, identificadores, timestamps y relaciones deportivas quedan fuera de la whitelist de la API administrativa; los controles multimedia pertenecen sólo a los formularios Blade.

`AdminSeasonResource`, `AdminChampionshipResource` y `AdminCategoryResource` delimitan las respuestas de este contexto y exponen `is_public` junto con los datos administrativos necesarios. Los Resources públicos permanecen independientes, no incluyen ese flag y reciben exclusivamente consultas ya filtradas. Esta separación evita que la capacidad administrativa de consultar entidades privadas debilite la visibilidad efectiva pública.

## Integridad del ciclo de vida de temporadas

`SeasonService` centraliza la creación, actualización y cambio de estado de temporadas para el panel Blade y la API administrativa. Ejecuta la escritura en transacción, bloquea las filas de temporadas para serializar el precheck y convierte el conflicto de persistencia conocido en un error de validación sobre `status`. El `FormRequest` repite un precheck temprano para ofrecer feedback comprensible, pero no es la defensa definitiva.

MariaDB conserva la invariante incluso ante escrituras concurrentes mediante la columna generada almacenada `active_slot = IF(status = 'active', 1, NULL)` y el índice único `seasons_one_active_unique`. Los múltiples `NULL` permiten cero o varias temporadas no activas; el único valor `1` limita el sistema a una sola `Season` activa. El default de `status` es `planned`, coherente con `SeasonStatus`; `active_slot` permanece oculto en la serialización del modelo.

La defensa completa combina transacción, locks, índice único y traducción de la violación de unicidad a mensaje de dominio. La cobertura automatizada verifica cada capa y simula la traducción del conflicto de base de datos, pero no acredita que se haya ejecutado una carrera temporal real entre dos peticiones. React no reproduce esta integridad y los estados operativos `finished` o `cancelled` de temporada/campeonato continúan separados de cualquier oficialización deportiva futura.

## Persistencia versionada de resultados oficiales

6.F.3B añade un agregado de snapshots encabezado por
`CategoryOfficialResult`, separado de los partidos y rankings vivos. La tabla
`category_official_results` identifica `category_id`, `competition_part`,
`version` y `status`; conserva `officialized_at`,
`officialized_by_user_id` y `officialized_by_name_snapshot`, además de
`reopened_at`, `reopened_by_user_id`, `reopened_by_name_snapshot`,
`reopen_reason` y `source_digest`. La columna técnica generada `current_slot`
queda oculta de la serialización.

La clave única `(category_id, competition_part, version)` hace estable cada
secuencia. `current_slot = IF(status = 'official', 1, NULL)` junto con la clave
única `(category_id, competition_part, current_slot)` permite varios
históricos `reopened`, pero como máximo una versión `official` vigente de Liga
y una de Copa por categoría. No existe estado de borrador: una parte sin fila
vigente sigue siendo no oficial.

El agregado original de 6.F.3B tiene tres tipos de hijo:

- `category_official_league_rows` congela una clasificación completa:
  `position`, `source_entry_id`, `source_player_id`, `source_team_id`,
  `entry_type`, `identity_projection`, `played`, `wins`, `losses`, `points`,
  `games_for`, `games_against` y `games_diff`, que admite negativos;
- `category_official_cup_winners` congela sólo al campeón con sus fuentes de
  entrada/jugador/equipo, `entry_type`, identidad y `source_final_match_id`, sin
  modelar subcampeón ni tercer puesto;
- `category_official_result_match_snapshots` congela
  `source_game_match_id`, `source_round_id`, `stage`, `home_entry_id`,
  `away_entry_id`, tanteos y `winner_entry_id`.

c5 añade a Liga v2 `category_official_result_sources` y
`category_official_result_participants`. La fuente congela los bytes y digest.
Los participantes contienen P e identidad histórica. Las filas de Liga
enumeran E y los snapshots cubren resultados genuinos.

La lectura histórica consume esos valores persistidos y no vuelve a calcular
el resultado desde modelos vivos. `display_name_snapshot` conserva la
identidad histórica interna mínima, mientras `public_display_name` y
`public_anonymized_at` separan la futura proyección pública y su anonimización.
El esquema excluye identificadores civiles, contacto, nacimiento, licencia,
representación, autenticación, evidencias privadas, notas y fotografía.

Los campos `source_*` son evidencia escalar y deliberadamente no tienen claves
foráneas hacia entradas, jugadores, equipos, partidos o rondas. La relación
desde el resultado hacia `Category` usa `RESTRICT`, por lo que el historial
también detiene borrados transitivos de campeonato o temporada. Las referencias
a los usuarios actores usan `SET NULL` y conservan los nombres snapshot. Los
hijos originales usan `CASCADE` y los añadidos por c5 usan `RESTRICT`. El
lifecycle de aplicación conserva las versiones oficiales y sus hijos. El
alcance del agregado no corrige otras cascadas heredadas.

La migración es fail-closed ante colisiones: aborta y preserva el estado si
cualquiera de las cuatro tablas ya existe. Cada tabla nueva se marca con
`galotxas:6f3b:official-results`; ante un fallo parcial sólo se eliminan, en
orden inverso, tablas iniciadas y marcadas por esa misma ejecución. Esto evita
depender de una atomicidad DDL que no se atribuye a MariaDB. La migración no
hace backfill y deja las cuatro tablas vacías.

Los `CHECK` protegen versiones, digest, identidad, fuentes y resultados. El
`CHECK` de reapertura no usa `reopened_by_user_id` para exigir coherencia de
estado porque una versión `reopened` debe sobrevivir al borrado del actor
mediante `ON DELETE SET NULL`; por ello tampoco impone desde esa constraint su
nulidad cuando el estado es `official`. Fecha, nombre y motivo de reapertura sí
quedan protegidos. No se añade un trigger: el servicio de lifecycle posterior
completará esa garantía y esta limitación no se considera un defecto del cierre
de persistencia.

El alcance de 6.F.3B aportó sólo persistencia y relaciones Eloquent. No incluyó
servicios de oficialización/reapertura, locks o mutation guards, cálculo del
digest, readiness, acción de anonimización, administración Blade, endpoints o
Resources API ni presentación React.

## Locking común y mutation guards de resultados oficiales

6.F.3C incorpora una única disciplina de concurrencia para los writers que
pueden alterar la evidencia viva. `OfficialResultLockService` adquiere el
mutex por categoría y devuelve un `OfficialResultLock` con la categoría y sus
resultados vigentes. Para varias categorías ordena por identificador y, dentro
de cada una, bloquea los resultados de Liga antes que los de Copa. Sus métodos
de lock sólo pueden invocarse dentro de una transacción activa.

El orden completo y obligatorio es:

1. `Category`;
2. `CategoryOfficialResult` vigente, con `league` antes que `cup`;
3. `Round`;
4. `GameMatch`;
5. `CategoryEntry` y `Team`.

Todos esos locks y la escritura protegida comparten la misma transacción.
Desde 5.7-E `CategoryEntryService` es el único punto de escritura de
`CategoryEntry`: `lockForParticipantMutation()` aplica el guard de impacto
`PARTICIPANTS` y adquiere categoría, resultados vigentes, rondas, partidos,
entradas, equipos y miembros en este mismo orden, y devuelve el
`OfficialResultLock` que exigen sus métodos de escritura. Las inscripciones y
equipos de individuales y dobles, la API administrativa heredada de entradas y
el borrado de jugadores reutilizan esa disciplina.
`OfficialResultMutationGuard` clasifica el impacto antes de mutar: Liga y
participantes consultan ambas partes oficiales, mientras semifinal y Final de
Copa dependen de la parte Copa. El tercer puesto inequívoco queda fuera de v1;
un `Round` o partido que no pueda clasificarse con certeza usa la protección
de ambas partes y falla de forma cerrada.

`OfficialResultProtectedDeletionService` aplica el mismo orden a los borrados
de categoría, campeonato y temporada. Un oficial vigente activa el guard; una
versión histórica `reopened` activa un precheck específico y la clave foránea
`RESTRICT` permanece como última defensa. No existe un bypass de administrador,
un force-delete ni una operación normal que elimine historia oficial.

`ChampionshipMutationService` centraliza la actualización de campeonato: sólo
cuando cambia `type` adquiere los locks de todas sus categorías y protege el
cambio de reglas; además rechaza el cambio, con un error de validación sobre
`type`, mientras existan inscripciones, entradas o equipos en esas categorías
(5.7-E). Las entradas y equipos se toman de las filas ya bloqueadas en el orden
canónico y las inscripciones se leen con una lectura bloqueante al final de ese
orden, para que la comprobación observe datos confirmados. Estado, visibilidad y
metadatos admitidos siguen siendo mutables. Los writers de resultados, calendario, generación de Liga/Copa y
composición de participantes reutilizan los mismos servicios en lugar de
implementar prechecks aislados.

6.F.3C no crea ni reabre resultados oficiales y tampoco calcula
`source_digest`. 6.F.3D extiende este orden con los locks de las fuentes de
identidad y del actor después de entradas y equipos para oficializar o reabrir
Liga. 6.F.3E incorpora los servicios equivalentes de Copa sobre el mismo mutex
`Category` y la misma disciplina de locks.

## Lifecycle transaccional de resultados oficiales de Liga

El POST Blade delega en `OfficializeLeagueResultService` y
`PersistLeagueOfficialResultV2`. El writer obtiene la autoridad de
`LoadLeagueCompetitionSource::withLockedSource` y consume la fuente en esa
misma raíz. `EvaluateLeagueOfficializationReadinessService` usa c4 también
durante la preparación de solo lectura y aplica la proyección y las reglas
congeladas de c5+c6. El POST obtiene una fuente nueva. La clasificación v2
incluye dos o más elegibles y comprueba los empates residuales sin desempates
de presentación.

La raíz de competición selecciona READ COMMITTED en el PDO físico antes de
BEGIN y fija el mismo PDO durante la unidad. El orden es categoría, raíces
oficiales, estructura competitiva, participantes y evidencia c4/E6.
La emisión adquiere después autorizaciones públicas, jugadores y usuarios
ordenados. Verifica al administrador bajo lock. Toda invocación con
transacción ambiental se rechaza antes del SET o del primer lock. El POST
Blade y los demás recorridos de producción invocan la raíz directamente.

La verificación de la secuencia histórica precede al INSERT. MariaDB genera
el slot vigente. La raíz, fuente, P, clasificación E y snapshots genuinos se
escriben y verifican en bloque antes del commit. La identidad se resuelve
`asOf=officialized_at`. Los conflictos SQL autorizados se traducen sólo
cuando el coordinador acredita su origen y un rollback confirmado. Los
outcomes inciertos y los fallos de limpieza conservan su diagnóstico.

`ReopenLeagueResultService` abre una raíz propia, bloquea categoría y
resultados vigentes y comprueba la versión solicitada. Verifica la evidencia
v2 antes de cambiar el lifecycle, exige v2 después y compara la evidencia
conservada. El ordinal es independiente del esquema. La reapertura de una
raíz histórica v1 conserva el comportamiento previo.

`VerifyLeagueOfficialResult::verifyStored` usa el discriminante de c5. Una
fuente presente exige c6 completo. Participantes sin fuente se rechazan.
Una raíz histórica sin evidencia hija v2 sigue el lector v1, con sus
proyecciones persistidas. La verificación explícita de v1 requiere la
fuente histórica suministrada. [Contrato operacional y límites](36-league-provenance-and-official-evidence.md#b3--activación-operacional).

## Lifecycle transaccional de resultados oficiales de Copa

6.F.3E añade `EvaluateCupOfficializationReadinessService`,
`OfficializeCupResultService`, `ReopenCupResultService` y
`CupOfficialResultAggregateValidator` como superficie service-only. No añade
controller, route, Blade, Resource API ni consumidor React.

La readiness se ejecuta sobre colecciones ya bloqueadas. La clasificación que
genera los seeds utiliza `BuildCategoryLeagueTableService` sobre entradas y
partidos de Liga cargados bajo el mutex común; `BuildCategoryRankingService` no
se usa como autoridad porque su consulta independiente rompería la fotografía
transaccional. Cada partido de Liga que contribuye a ese seeding y cada partido
decisivo de Copa se vuelve a validar contra `MatchScoreRulesService` antes de
congelar evidencia.

El orden conserva la disciplina de ADR-049: categoría, versiones oficiales
vigentes, rondas, partidos, entradas/equipos, miembros de equipo y, cuando
corresponde, fuentes de identidad y actor. `OfficializeCupResultService`
evalúa, congela identidad y fuente, calcula el digest y persiste padre, campeón
y tres snapshots dentro de una única transacción.

`OfficialResultSourceDigestService` serializa `cup-source-v1` de forma
determinista. Incluye categoría, modalidad y reglas canónicas, seeds 1–4 con
sus referencias y composición, semifinales, Final y campeón. Excluye identidad
presentacional, actor, timestamps, pista, fecha programada, visibilidad,
metadatos editoriales, estadísticas agregadas de Liga y tercer puesto.

La historia Cup debe ser íntegra y contigua. La siguiente versión se calcula
como `max + 1` y MariaDB genera `current_slot`; el servicio nunca lo escribe.
La reapertura sólo cambia estado, actor, fecha y motivo de reapertura y valida
que campeón, snapshots y digest permanezcan invariantes. Sólo conflictos
conocidos de unicidad se traducen a concurrencia; no existe reparación
automática de historia.

La ronda `third_place`, cuando es estructuralmente única, queda fuera del
agregado oficial v1 y continúa editable con Copa oficial. Liga y Copa usan
slots e historias independientes, pero el guard común mantiene la dependencia
de seeding: un Cup oficial sigue protegiendo las mutaciones vivas de Liga y
participantes que podrían invalidar su cuadro.

### Cuadro de Copa vinculado a Liga oficial (G0.3-B4.1)

`CupQualificationReader` lee la versión oficial vigente de Liga mediante
`VerifyLeagueOfficialResult` y la contrasta con la categoría viva.
`CupDrawSourceV1` construye y verifica la carga `cup-draw-v1`.
`GenerateCupService::generateSemifinalsFromOfficialLeague` y
`CupRenunciationService` usan la raíz E6. Persisten en `cup_draw_sources` y
`cup_renunciations`, tablas inmutables por triggers. La lectura de Copa v1 y su
digest no cambian. [Contrato B4](41-cup-withdrawals.md).

### Resoluciones deportivas del cuadro acreditado (G0.3-B4.2)

`cup_withdrawals` conserva la retirada por cuadro e inscripción.
`cup_withdrawal_resolutions` conserva hechos por partido y sus causas.
Ambas tablas son independientes de las revisiones de resultados y se instalan
mediante DDL forward-only. Los lectores contrastan las relaciones del cuadro
y proyectan las fases, las posiciones y sus orígenes para B4.3.

La consulta y confirmación toman la raíz E6 y el mutex de categoría. La
generación de las fases posteriores reutiliza la raíz D10 de campeonato
y categoría. Las lecturas se hacen tras fijar el PDO y establecer
READ COMMITTED antes de BEGIN. Confirmación y generación escriben por
anexión, releen y validan antes de cerrar la raíz. El adaptador administrativo
queda preparado hasta que B4.3 conecte oficialización y presentación.
[Contrato de persistencia y servicios](41-cup-withdrawals.md#51-persistencia).

### Preparación y reconstrucción de Copa v2 (G0.3-B4.3)

`LoadCupOfficialSourceV2` comparte la raíz E6 y el lector de B4.2 entre la
evaluación de disponibilidad y la preparación del candidato.
`PrepareCupOfficialEvidenceV2` bloquea y resuelve las identidades y el actor,
y entrega bytes, digest y proyecciones verificadas dentro de esa raíz.
`VerifyCupOfficialSourceV2` reconstruye con el cuadro acreditado, la versión
histórica de Liga, las filas inmutables de participación y el prefijo del
diario. La preparación solo lee.
[Contrato](41-cup-withdrawals.md#6-b43--evidencia-cup-source-v2).

### Agregado oficial de Copa v2 (G0.3-B4.3b)

`cup_official_sources` y `cup_official_participants` son tablas CREATE-only
con FKs RESTRICT y triggers de inmutabilidad. `PersistCupOfficialResultV2`
escribe raíz, fuente, coordenadas, posiciones y snapshots genuinos en la
misma raíz E6 del cargador y relee el agregado con
`VerifyCupOfficialResult` antes del COMMIT.
`EvaluateCupOfficializationReadinessV2` clasifica la disponibilidad sin
escribir. `ReopenCupOfficialResultV2` cambia solo el lifecycle entre dos
verificaciones completas. `CupOfficialSchemaResolver` discrimina v1 y v2
por evidencia y falla cerrado ante un agregado v2 incompleto.
`OfficialResultConflict` clasifica los conflictos recuperables de Liga v2 y
Copa v2. `OfficialResultMutationGuard` protege el tercer puesto solo con
Copa v2 vigente. B4.3c conecta los lectores y writers acreditados con Blade
y con la proyección pública que consume React.
[Contrato](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2).

## Administración Blade e histórico de resultados oficiales

6.F.3F añade una capa HTTP y de presentación sobre los servicios y la
persistencia oficiales ya existentes. `CategoryOfficialResultsPresentationService`
carga el histórico por categoría bajo un lock compartido, valida la evidencia
v2 y distingue el current official de cada parte. Sólo evalúa
`EvaluateLeagueOfficializationReadinessService` o
`CupOfficialResultWorkflow` cuando la parte no tiene una versión vigente. `OfficialResultReadinessIssueFormatter` transforma
exclusivamente los códigos y contextos seguros del dominio en mensajes
administrativos en español; no replica reglas deportivas.

`CategoryOfficialResultController` expone POST separados para oficializar
Liga y Copa, detalle read-only de cualquier versión y el formulario/POST de
reapertura. Officialize y reopen delegan en los servicios de dominio
existentes, que vuelven a evaluar sus invariantes bajo el mutex transaccional.
El controlador traduce únicamente excepciones de dominio conocidas y no usa
`catch (Throwable)`.

El route model binding se complementa con una comprobación explícita de
ownership entre categoría y resultado. La reapertura HTTP sólo admite una
versión que siga en estado `official` para su categoría y parte, y los
servicios de reapertura vuelven a verificar dentro de la transacción que la
versión solicitada continúa siendo el current official. El motivo se valida
mediante `ReopenOfficialResultRequest` como texto obligatorio de hasta 2.000
caracteres.

Las vistas Blade distinguen tres estados por parte: current official con
metadatos y acciones de detalle/reapertura; READY con formulario POST y
confirmación; y NOT READY con motivos seguros y control deshabilitado sin
acción POST. El detalle histórico lee filas, campeón y snapshots persistidos,
sin reconstruir evidencia desde fuentes vivas. Esta capa no incorpora
migraciones, API pública, Resources ni consumidor React.

## API pública de resultados oficiales

6.F.3G añade una capa de lectura pública separada de las proyecciones vivas y
del histórico administrativo. La ruta
`GET /api/v1/categories/{category}/official-results` resuelve la categoría por
route model binding y el servicio exige
`Category::isEffectivelyPublic()` dentro de la lectura del agregado. Una
rama con categoría o ancestros privados responde `404`.

`PublicCategoryOfficialResultsService` selecciona únicamente las versiones
con estado `official` de la categoría y parte. Un lock compartido de categoría
serializa la selección, la carga de los hijos y la validación con oficialización
y reapertura. Liga ordena E por la posición persistida y verifica c6 para v2.
Copa conserva un único campeón. Identidad, clasificación y versión se sirven
desde las proyecciones oficiales cargadas en esa unidad.

La serialización se divide en Resources públicos específicos:
`PublicCategoryOfficialResultsResource`,
`PublicOfficialLeagueResultResource`, `PublicOfficialLeagueRowResource`,
`PublicOfficialCupResultResource` y `PublicOfficialCupWinnerResource`. Sus
allowlists publican sólo versión, fecha y evidencia pública mínima. Desde
G0.5b-FIX, el servicio decide el nombre con
`OfficialResultPublicIdentityPolicy` después de verificar el agregado. Parte
del `public_display_name` congelado y lo conserva o lo neutraliza según la
autorización efectiva, mediante `PublicPlayerIdentityService` y
`PublicIdentityAuthorizationService`. Deja el resultado como atributo
transitorio, sin persistirlo. El trait `ResolvesOfficialSnapshotPublicName`
solo serializa ese valor y proyecta `Participante` si falta o está vacío, sin
fallback al nombre interno.
[Regla](21-privacy-hardening-and-public-identity.md#identidad-histórica-y-autorización-efectiva-en-resultados-oficiales-g05b-fix).

Antes de serializar, el servicio exige filas para una Liga vigente y campeón
para una Copa vigente, además de rechazar evidencia tipada cruzada. Una
incoherencia lanza `OfficialResultSourceIntegrityException`; el controlador la
reporta y responde con un `500` genérico y `data: null`, sin payload parcial ni
reconstrucción viva. Esta capa no añade migraciones, endpoints de histórico o
versión, escritura administrativa ni consumidor React.

## Consumidor React de resultados oficiales

6.F.4 amplía `championshipsService` con la lectura de
`GET /api/v1/categories/{category}/official-results`. Resumen, Clasificación y
Copa coordinan esta petición con sus datos de contexto o fuentes vivas sin
introducir store global, rutas nuevas ni reglas de dominio en el cliente.

`official-results` es la única entrada que permite a React usar semántica
oficial. La clasificación principal usa exclusivamente `league.ranking` cuando
existe el snapshot; en caso contrario conserva los standings vivos como
«Clasificación actual». `CupBracket` conserva partidos, tanteos y el ganador de
cada partido validado, pero el bloque «Campeón de Copa» sólo usa
`cup.champion`. El resumen presenta el Top 3 de Liga tal como llega —sin ordenar
ni recalcular— y la etiqueta «Ganador» con el campeón snapshot de Copa.

La petición oficial falla de forma independiente: standings o schedule pueden
seguir visibles con un aviso controlado, pero nunca adquieren oficialidad por
fallback. El cliente tampoco presenta `version`, `officialized_at`, actores,
digest, reaperturas, motivos, fuentes o identificadores administrativos.
Aunque `version` y `officialized_at` forman parte del contrato público de
`official-results`, se omiten deliberadamente de la interfaz; el resto
permanece fuera de su proyección pública o pertenece a evidencia
administrativa/interna. Backend, dominio y API permanecen como fuente de verdad.

## Exportación PDF live de competición por categoría

6.F.3D.1 separa la adquisición de datos del renderizado. El controlador web
administrativo invoca `BuildCategoryCompetitionExportDocumentService`, que
captura un único `asOf` y ejecuta una transacción corta de lectura para cargar
la categoría, participantes aprobados y partidos. Dentro de esa transacción
clasifica de forma fail-closed la estructura de Liga y Copa, proyecta la
identidad pública y construye los DTO readonly
`CategoryCompetitionExportDocument` y
`CategoryCompetitionExportMatchRow`. El HTML y el PDF se renderizan después
de cerrar la transacción.

`RenderCategoryCompetitionPdfService` usa directamente Dompdf 3.1.6, sin
wrapper Laravel. Crea una instancia nueva por intento, fija A4 portrait,
deshabilita recursos remotos, PHP y JavaScript y prueba en orden los presets
`standard`, `compact` y `dense`. Tras cada render consulta el número real
de páginas: sólo acepta exactamente una y, si los tres presets desbordan,
devuelve un error de dominio sin recortar filas, nombres o secciones.

Los temporales de Dompdf son request-scoped, tienen nombre aleatorio y se
eliminan en `finally`, lo que evita compartir estado mutable entre
exportaciones concurrentes. El PDF se devuelve como respuesta binaria y no se
persiste en disco, base de datos u object storage. No intervienen colas,
migraciones, API pública ni React, y la exportación no consume snapshots de
`CategoryOfficialResult`.

## Arquitectura CMS pública

La primera base backend del CMS público sigue el mismo patrón general del proyecto:

- **Backend Laravel**: modelos `CmsPage` y `CmsBlock`, migraciones MariaDB y enums de estado/tipo.
- **Panel Blade**: gestión administrativa básica de páginas CMS, estado de publicación, metadatos SEO y bloques estructurados.
- **API pública**: endpoints de solo lectura para listar páginas publicadas y entregar una página publicada por `slug`.
- **Resources públicos**: `PublicCmsPageSummaryResource`, `PublicCmsPageResource` y `PublicCmsBlockResource` controlan el contrato serializado.
- **React**: consumo de la API pública desde `/contenidos` y `/contenidos/:slug`
  y desde cuatro fachadas canónicas Club, con un único renderer de bloques
  estructurados y sin HTML libre.
- **Navegación pública**: 7C.2 registra las fachadas Club y 7D.1 las incorpora
  al disclosure y footer global; las URLs `/contenidos/{slug}` continúan como
  acceso legado.

La subida de documentos o imágenes, las noticias como entidad propia y los formularios públicos quedan fuera de esta base inicial.

7C.1 amplía de forma acotada los enlaces del CMS: `button` y
`document_link` aceptan una dirección `mailto:` válida, mientras imágenes y
galerías conservan exclusivamente rutas internas y `http(s)`. Backend y
renderer aplican la misma separación y continúan rechazando esquemas
peligrosos.

`/contenidos` representa la estructura pública actual del CMS, pero se considera legada respecto a la arquitectura de información aprobada. Su implementación, API y contenido permanecen sin cambios hasta que se complete el inventario y la migración por áreas.

## Arquitectura técnica de contacto institucional

La infraestructura de contacto es una vertical funcional distinta del CMS:

- `ContactRequest` y MariaDB conservan el mensaje mínimo, referencia del aviso,
  consentimiento, HMAC de IP y ciclo operativo;
- un Form Request allowlisted normaliza y valida el payload anónimo;
- un servicio de disponibilidad verifica flag, aviso compilado, URL de
  Privacidad, destinatario y esquema antes de permitir el POST;
- middleware, honeypot y rate limiter HMAC protegen el POST;
- `ContactRequestService` persiste y registra historial antes de delegar una
  notificación auxiliar con estado y reintento limitado;
- Resources públicos cierran la configuración a `enabled` y, sólo al quedar
  habilitada, ID/versión/URL del aviso; el acuse se limita a `received`;
- Blade permite filtros, detalle, lectura, cierre, reintento, hold,
  anonimización vencida e historial bajo administrador activo;
- el servicio React alimenta el panel funcional de `/club/contacto`, que sólo
  monta campos cuando la configuración pública devuelve `enabled: true` y no
  bloquea el contenido CMS si falla.

`CONTACT_FORM_ENABLED=false` y `CONTACT_NOTIFICATION_ENABLED=false` son los
defaults. Cerrar inicia 12 meses de retención; los HMAC vencen a 30 días y los
comandos de purga no quedan programados. La activación productiva depende de
proveedor, entrega, logs, scheduler, backups y operación en 7F. El
destinatario nunca forma parte de respuestas públicas. `frontend/dist`
continúa como artefacto Vite ignorado y no participa como fuente de este flujo.

## Preparación legal y proyecciones de datos personales

Fase 7D.2A añade la base documental descrita en
`20-legal-privacy-and-cookies-readiness.md`; 7D.2B aplica el endurecimiento
técnico detallado en `21-privacy-hardening-and-public-identity.md`. Ninguno es
fuente editorial pública: los borradores siguen fuera de React, Laravel, CMS y
Knowledge.

`PublicPlayerIdentityService` centraliza la identidad deportiva anónima. Los
adultos usan alias o nombres de pila más inicial del primer apellido. Desde
7D.2C2A, un menor sólo puede usar `alias` o `name_initial` cuando Laravel
encuentra una autorización efectiva, versionada, confirmada, revisada,
vinculada y vigente; cualquier ausencia falla a `Participante`.
`PublicCompetitionEntryResource` y los Resources de rankings mantienen
allowlists con `public_display_name`; React consume esa cadena y no reconstruye
nombres. Junta y contratos privados permanecen separados.

La autorización vive en `PublicIdentityAuthorization` y su historial explícito,
no en `SchoolEnrollment`, `Player`, CMS o Knowledge. Escuela puede iniciar una
solicitud, pero no acredita por sí sola la relación con el jugador. El aviso
canónico está en `legal/notices/`, se compila a proyecciones específicas para
React y Laravel y no crea una cuarta página legal pública. Los tokens sólo se
guardan como hash y viajan al frontend en el fragmento de una ruta aislada;
confirmación y decisiones los envían en el cuerpo de POST.

Desde 5.7-J J3 React autentica con la cookie de sesión SPA HttpOnly
(`credentials: include`, `X-Galotxas-Auth-Mode: session`), mantiene el token
CSRF sólo en memoria, restaura el perfil en memoria mediante `/me` (verdad del
servidor) y no guarda ni envía Bearer. La limpieza de `localStorage` es sólo de
borrado: elimina `localStorage.token` y `localStorage.user` heredados sin leerlos
ni transmitirlos (no llama a `/auth/logout`). El estado de restauración (`restoring`, `anonymous`,
`authenticated`, `failed`) permite pintar al instante el contenido público;
sólo `ProtectedRoute`, la cuenta del Navbar y Login esperan. Un `403` ordinario
conserva Cuenta; `401` y el `403` de usuario inactivo limpian la sesión local y
piden a las demás pestañas que comprueben la suya (`BroadcastChannel` `galotxas-auth`).

Desde AUTH-1 cada petición queda ligada a la sesión que la originó
([ADR-067](07-decisions.md#adr-067--peticiones-ligadas-a-su-sesión-y-sin-reintentos-automáticos)):

- `authSession.js` mantiene en memoria un objeto por sesión. Entrar, salir, restaurar o
  recibir un aviso de otra pestaña lo sustituye, también al volver a la misma cuenta. No es
  una credencial ni sale del navegador.
- `client.js` lo captura, junto con el token CSRF, al hacer la petición. Una respuesta de una
  sesión anterior se entrega a quien la pidió, pero no invalida, avisa ni renueva nada.
- Ninguna escritura se repite automáticamente. Un `419` pide a `AuthContext` que compruebe la
  sesión.
- **Token preparatorio (AUTH-2).** `requestSpaCsrfToken()` devuelve el token de las cookies vigentes,
  que puede ser de otra cuenta, y nunca lo guarda. Login y registro lo envían solo en su petición
  (`csrfToken` en su configuración), donde prevalece sobre el de la cuenta mostrada. Si se
  rechazan, esa cuenta conserva su token y su sesión. El token común solo cambia al empezar o
  terminar una sesión y en `verifySession()`.
- Una respuesta de login o registro que llega con otra sesión ya vigente no se impone: la pestaña
  vuelve a preguntar a `/me` y avisa a las demás.
- `verifySession()` pide primero el token y después `/me`, y solo lo adopta si responde la cuenta
  mostrada. Entrar y salir renuevan el token en el servidor: si la cuenta cambia entre ambas
  peticiones, el token obtenido ya no sirve. Si la cuenta es otra, la pestaña pasa a mostrarla.
- Las renovaciones simultáneas de una sesión comparten petición; las de sesiones distintas, no.
- Una operación con pasos posteriores usa `captureSession()` para no continuar si su sesión ha
  terminado: inscripción, resultados, detalle de partido, foto y creación del perfil, también tras
  registrarse.

`AuthContext` identifica cada sesión con un objeto propio: una respuesta que llega
cuando esa sesión ya no está vigente no cambia el usuario. Si otra pestaña cambia
de sesión, la cuenta mostrada se retira y el estado pasa a `restoring` hasta que
`/me` responde; una pestaña anónima no se interrumpe. `ProtectedRoute` vuelve a
montar su contenido con cada cuenta. Una vista pública que guarde datos propios
debe vincularlos a la cuenta que los pidió, como `TournamentDetail`.

Estado final de autenticación (5.7-J J4, ADR-061): la sesión por cookie SPA es la
autenticación normal del navegador y el Bearer legacy está retirado por defecto.
Ni el login ni el registro de la SPA emiten PAT. Los endpoints legacy
(`/auth/login`, `/auth/register`, `/auth/logout`), los gates
(`RequireLegacyBearerIssuance`, `RejectLegacyBearer`) y la tabla
`personal_access_tokens` (`HasApiTokens`) permanecen sólo como infraestructura de
compatibilidad explícita / break-glass. Para abrir un gate Bearer se exige el
booleano exacto `true` (cualquier otro valor lo mantiene cerrado). Staging y
producción: `SPA_SESSION_AUTH_ENABLED=true`, `LEGACY_BEARER_ISSUANCE_ENABLED=false`,
`LEGACY_BEARER_ACCEPTANCE_ENABLED=false`, con 0 PAT de usuario tras la purga. J4
eligió retirar y purgar en lugar de introducir una expiración global de PAT, y hoy
no existe ningún cliente externo o móvil Bearer soportado.
Google Fonts, Bunny Fonts y jsDelivr se
retiran en favor de fuentes de sistema y recursos locales del panel. La
selección real de hosting, base, correo, backups y región pertenece a 7F.

## Gestión de pistas y generación de calendarios

La configuración de pistas se mantiene en el backend mediante el modelo `Venue` y un CRUD web protegido por el middleware administrativo. Los Form Requests validan los tres campos persistidos actualmente (`name`, `location` y `description`). No existe todavía un campo `active` en el esquema.

`Venue` expone relaciones explícitas con `GameMatch` y `MatchRescheduleRequest`. El panel solo permite borrar una pista cuando ninguna de esas relaciones existe, aunque la clave foránea histórica de `game_matches` admita `nullOnDelete`; esta defensa de aplicación evita perder la pista asignada a un partido.

`DefaultVenueSeeder` es un seeder de ejecución explícita, no registrado en `DatabaseSeeder`. Crea por nombre un conjunto mínimo estable y usa `firstOrCreate`, por lo que no necesita ni fuerza IDs concretos y no modifica pistas preexistentes.

`GenerateLeagueScheduleService` obtiene una sola vez todas las pistas mediante una consulta ordenada por `id`. La selección no depende de IDs consecutivos, nombres, modalidad, nivel de categoría ni de `DefaultVenueSeeder`. El orden estable se reutiliza al construir los huecos de cada jornada, por lo que una misma base de datos produce el mismo reparto.

Cada pista aporta los siete huecos temporales heredados por jornada. Dentro de la categoría procesada, el servicio nunca genera dos partidos con la misma combinación de pista y fecha/hora; si los cruces exceden la capacidad disponible, lanza un error dentro de la transacción. Todas las rondas y partidos de la liga se crean en una única transacción, de modo que una insuficiencia detectada tras crear una ronda o cualquier otro fallo de persistencia revierte la operación completa.

Si no existe ninguna pista, el servicio falla antes de abrir la transacción y antes de crear datos. No se ha añadido un scope `active()` porque el modelo no soporta ese estado.

La ocupación se calcula únicamente para la categoría que se está generando. Evitar solapamientos con calendarios ya generados de otras categorías exigiría coordinación de disponibilidad compartida y bloqueo concurrente; esa capacidad queda fuera de SCHEDULE-1.

---

# 5. Interfaces del sistema

Actualmente existen dos interfaces oficiales.

## Panel administrativo

Tecnología:

- Laravel Blade
- Bootstrap

Gestiona el dominio mediante controladores web.

## Frontend React

Consume exclusivamente la API REST.

No accede directamente a la base de datos.

---

# 6. Flujo de comunicación

Panel Blade

Administrador
→ Blade
→ Controllers Web
→ Services
→ Eloquent
→ MariaDB

Frontend

Usuario
→ React
→ API REST
→ Resources
→ Services
→ Eloquent
→ MariaDB

---

# 7. Organización del backend

La arquitectura backend se basa en responsabilidades separadas.

- Controllers coordinan peticiones.
- Form Requests validan entradas.
- Services implementan lógica de negocio.
- Resources serializan la API.
- Middleware controla la autorización y otras responsabilidades transversales.
- Models representan entidades persistentes.

Actualmente la autorización del proyecto se basa principalmente en Middleware y comprobaciones explícitas.

Las Policies forman parte de la arquitectura objetivo y podrán incorporarse progresivamente cuando aporten una mejora clara respecto a la implementación existente.

En el área privada, `BuildMyRankingsService` coordina el caso de uso de rankings del participante. Localiza sus categorías, reutiliza `BuildCategoryRankingService` para el cálculo deportivo y entrega una estructura explícita al Resource, evitando que el controlador gestione consultas, búsqueda de posición o modelos Eloquent.

Esta extracción no sustituye ni modifica el servicio de ranking de categoría.

`BuildCategoryRankingService` construye primero las estadísticas globales y agrupa las filas por puntos. El enfrentamiento directo se resuelve fuera del comparador general y únicamente para grupos de dos entradas; así un ciclo entre tres o más participantes no introduce un comparador no transitivo. Los grupos múltiples continúan por diferencia, juegos a favor, nombre e identificador estable.

Los rankings de campeonato, temporada e histórico mantienen sus criterios agregados existentes y utilizan `player_id` como último desempate técnico cuando también coincide el nombre. `BuildAllTimeRankingService` calcula `win_rate` en escala porcentual `0–100`; React solo formatea ese valor y no vuelve a calcularlo.

## Coordinación del workflow de resultados

`MatchController` coordina los endpoints del participante y delega la entrada en Form Requests. `MatchResultReportService` concentra autorización funcional, bloqueo del partido, persistencia de reportes y transiciones; `MatchResultService` valida las reglas deportivas del tanteo y determina el ganador.

El envío se ejecuta dentro de una transacción MariaDB y bloquea la fila del partido con `lockForUpdate`. La restricción única por partido y lado, junto con la comprobación de dominio, impide que un mismo jugador o su compañero sobrescriban el reporte existente. Cada operación (validar directamente, discrepar o responder a un reporte pendiente antiguo) crea el reporte, cambia el partido y anexa su única revisión en la misma unidad atómica.

`MatchResultReportService::eligibleAction()` es la única regla de elegibilidad. El writer la evalúa bajo los bloqueos y `availableAction()` la proyecta sin bloqueos para `workflow` y `pending-actions`, de modo que la API no ofrece lo que la escritura rechazaría. Para discrepar combina las columnas vivas con la cabeza verificada del diario, que debe ser la validación directa del reporte rival. La lectura reutiliza además las mismas comprobaciones de oficialidad, archivo y retirada (`CompetitionWithdrawalGuard::allowsMatchForRead()`).

En el flujo histórico, una coincidencia valida ambos reportes y fija el resultado vivo del partido; no crea una versión oficial de categoría. Una discrepancia conserva ambos como `conflict`, limpia cualquier tanteo validado y mueve el partido a `under_review`.

La interfaz Blade de conflictos entra por `Admin\MatchConflictController`: lista y carga exclusivamente partidos `under_review`, mientras `ResolveMatchConflictRequest` autoriza al administrador activo y valida la forma básica del tanteo. Tanto este controlador como el endpoint administrativo existente delegan la resolución en `MatchResultService`. El servicio abre una transacción, bloquea la fila del partido, vuelve a comprobar el estado y las reglas deportivas, fija tanteo, ganador y `validated_by`, y finalmente cambia el estado a `validated`. Los `MatchResultReport` se consultan para la revisión, pero nunca se reescriben durante la resolución.

Los Resources específicos por contexto siguen delimitando la salida: los participantes reciben el contrato privado mínimo y los usuarios ajenos conservan únicamente el detalle público.

## Notificaciones internas (6.D.3)

Aplica [ADR-065](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales) sobre el canal `database` de Laravel. El detalle funcional vive en el [documento 43](43-notifications-strategy.md#1216-implementación-de-6d3-b).

| Pieza | Responsabilidad |
|---|---|
| `MatchResultReportService`, `MatchResultService` | Crean el `operation_id`, lo registran en el diario y, al volver de su transacción, llaman al notificador |
| `ChampionshipRegistrationRequestService` | Detecta con la fila bloqueada si el estado cambia y llama a `Notifications\RegistrationNotifier` |
| `CategoryEntryWithdrawalService`, `GenerateLeagueScheduleService`, `GenerateCupService` | Al volver de su operación llaman a `Notifications\CompetitionNotifier`. Las dos generaciones le pasan, desde su propia transacción, las entradas que incorporan por primera vez, y Copa además su cuadro. No se consultan los partidos vigentes, que pueden ser ya de otra generación |
| `Notifications\MatchResultNotifier`, `RegistrationNotifier`, `CompetitionNotifier` | Traducen el acontecimiento a tipo, datos y destinatarios |
| `Notifications\NotificationDispatcher` | Entrega posterior al commit, exclusiones, duplicados y aislamiento de fallos |
| `App\Notifications\InternalNotification` | Una instancia por destinatario, con identificador determinista |
| `Notifications\NotificationContextResolver` | Comprueba el permiso vigente y resuelve el contexto al leer |

Los servicios viven en `App\Services`. `NotificationDispatcher` usa `DB::afterCommit`: una transacción exterior revertida no genera avisos. No hay observers, listeners ni entregas dentro de operaciones E6. Las operaciones E6 lo llaman cuando su `run()` ya ha terminado.

Cada entrega abre una transacción breve que bloquea la fila de la cuenta, primero sin esperar. Las cuentas bloqueadas se reintentan al final y comparten un máximo de unos cinco segundos por operación, no por destinatario. El bloqueo serializa la entrega con el borrado o la desactivación de la cuenta, y `created_at` sigue el orden de confirmación.

El frontend vive en `frontend/src/features/notifications/`:

| Pieza | Responsabilidad |
|---|---|
| `notificationsService.js` | Los cuatro endpoints personales |
| `NotificationsProvider` | Contador personal, indicador de novedades y lecturas de la sesión, compartidos por campana, panel e historial. Estado visible y operativo propios de cada sesión; descarta respuestas tardías |
| `useNotificationPage` | Carga de una página. Cada vista tiene su propio listado |
| `notificationPresentation.js` | Textos y destinos, sin JSX |
| `NotificationBell`, `NotificationPanel`, `NotificationsPage` | Vistas. La apertura del panel la gobierna `Navbar`, como en sus otros desplegables, y pertenece a la cuenta que lo abrió |
| `PersonalNotificationsSection` | Sección personal del panel: avisos recientes, lectura y enlace al historial |
| `ClubUpdatesSection`, `ClubUpdateItem` | Sección «Novedades del club» |
| `clubUpdatesService.js`, `useClubUpdates` | Consulta de `/updates` mientras su sección está abierta |
| `clubUpdatePresentation.js` | Textos y destinos de las novedades, sin JSX |

`NotificationPanel` monta solo la sección visible. Las dos no comparten estado ni ciclo de carga: el fallo de una no afecta a la otra. La lista de novedades no pasa por `NotificationsProvider`; vive en memoria mientras su sección está abierta, y cerrarla, cerrar sesión o cambiar de cuenta cancela la consulta y la descarta.

El contador personal y el indicador general llegan en la misma lectura, pero cada uno ordena sus respuestas por separado: una escritura en uno no descarta el dato del otro. La confirmación de novedades solo parte de una lista cargada en la sesión vigente, y el indicador solo se apaga con la respuesta del servidor. Tras un `419` no se repite: la siguiente apertura vuelve a confirmar. Si mientras espera se inicia otra lectura u otra confirmación, no se sabe cuál es más reciente: su respuesta no se aplica y se hace una sola lectura más del indicador. El panel se cierra al terminar la sesión que lo abrió, también en el ciclo A → B → A.

`navigation/accountRoutes.js` reúne las rutas de cuenta y las pestañas admitidas de Mi Panel. `MatchDetails` se vuelve a montar al cambiar de usuario, y solo recurre al `workflow` autenticado cuando el detalle público responde `404` ([A4](43-notifications-strategy.md#1217-implementación-de-6d3-c)).

---

# 8. Organización del frontend

La arquitectura del frontend evoluciona hacia una organización por funcionalidades.

Los elementos principales son:

- páginas;
- componentes;
- hooks;
- contextos;
- servicios API;
- CSS Modules.

Cada capa debe tener una responsabilidad clara.

Mi Panel consulta `GET /api/v1/me/matches/pending-actions` al montar el Dashboard del jugador. El backend determina el tipo de intervención y lo serializa mediante `PendingMatchActionResource`; React se limita a representar la etiqueta, los estados remotos y el enlace a `/matches/{id}`. Al abandonar el detalle y volver a Mi Panel, el Dashboard se monta de nuevo y vuelve a solicitar el resumen, sin polling ni estado deportivo duplicado en el cliente.

## Novedades públicas (6.D.4-a)

`GET /api/v1/updates` es una lectura sobre las fuentes existentes, sin tabla propia, caché ni relación con las notificaciones personales ([ADR-066](07-decisions.md#adr-066--fecha-de-primera-publicación-y-novedades-públicas-por-consulta)).

Desde 6.D.4-b está en el grupo autenticado de la API (`RejectLegacyBearer`, `auth:sanctum`, `EnsureUserIsActive`). La cuenta solo abre el acceso: el controlador no la consulta y la respuesta es la misma para todas. Las clases conservan el nombre `Public…` porque describe sus fuentes, que siguen siendo públicas.

| Pieza | Responsabilidad |
|---|---|
| `PublicUpdatesService` | Una consulta por fuente con el filtro público existente, su orden y el mismo máximo; combina, ordena y recorta |
| `PublicUpdateType` | Nombres estables de los tipos |
| `ClubUpdateViewService` | Referencia de consulta por cuenta e indicador de novedades pendientes |
| `PublicUpdateResource`, `PublicUpdateController` | Serialización y `Cache-Control: no-store` |
| `CompetitionPublication` | Único punto que asigna `is_public` y la primera `published_at` de campeonatos y categorías |

- **Corte exacto:** cada fuente aporta sus 20 elementos más recientes, así que los 20 del conjunto siempre están entre ellos.
- **Coste acotado:** cuatro consultas y la carga por lotes de los padres. No crece con el contenido.
- **Coherencia:** las lecturas comparten una transacción, para que un elemento y el nombre de su campeonato pertenezcan al mismo instante.
- **Escritura:** `ChampionshipMutationService` y `CategoryMutationService`, comunes a Blade y a la API administrativa, llaman a `CompetitionPublication` con la fila bloqueada. No hay observers ni listeners.
- **Rama comprobada bajo bloqueo:** al publicar se vuelve a leer la visibilidad de los padres dentro de la transacción, en el orden temporada (compartido), campeonato y categoría. Si se han ocultado después de validar la petición, se rechaza con el mismo error de validación y no se asigna fecha. Ningún flujo que bloquea un campeonato pide después su temporada, salvo cambiarlo de temporada sin publicarlo.
- **Referencia por cuenta:** `club_update_views` guarda una fila por cuenta, con clave primaria `user_id`, borrado en cascada y `seen_at`. Es una tabla auxiliar para no tocar `User`, que está en la huella de las guardas de calendario, ni exponer el dato al serializarlo.
- **Escritura monótona:** una sola sentencia conserva la fecha mayor, tras bloquear la cuenta en modo compartido. El orden de bloqueo coincide con el del borrado de cuentas.
- **Indicador ligero:** `existsAfter()` hace como máximo una comprobación de existencia por fuente, con las mismas consultas base que la lista. No carga novedades.
- **Modelos sin cambios:** `Championship` y `Category` forman parte de la huella de `ScheduleGenerationPrerequisites`. Por eso `published_at` no tiene cast y se interpreta en UTC al leerla.

Cualquier vía nueva que cambie `is_public` debe usar `CompetitionPublication`.

---

## Configuración del cliente API

El frontend centraliza todas las peticiones HTTP en la instancia Axios de `frontend/src/api/client.js`.

La URL base se resuelve por entorno:

- `VITE_API_BASE_URL`, cuando se configura, tiene prioridad y se normaliza eliminando espacios exteriores;
- durante desarrollo, si no existe variable, se utiliza `http://localhost:8080/api/v1`;
- en builds de producción sin variable se utiliza `/api/v1`, asumiendo un proxy inverso bajo el mismo dominio.

Los servicios funcionales no deben duplicar esta resolución ni definir URLs base propias. Los despliegues con frontend y API en dominios distintos deben configurar `VITE_API_BASE_URL` durante el build.

## Rutas React implementadas

`frontend/src/App.jsx` registra actualmente:

- `/`: inicio público;
- `/competicion`: landing dinámica de temporadas y campeonatos públicos, preview del ranking histórico global y acceso a los destinos deportivos, sobre el sistema común de landings públicas;
- `/aprende-a-jugar` y sus rutas de Manual: conocimiento público compilado y carga diferida;
- `/escuela`: landing diferida del programa público, niveles, horarios, ubicaciones, contacto e inscripción;
- `/club/quienes-somos`, `/club/contacto`, `/club/federarse` y
  `/club/documentos`: fachadas diferidas sobre un mapeo cerrado de slugs CMS;
- `/nosotros`: página estática heredada;
- `/torneos` y `/torneos/:championshipId`: listado y detalle de campeonatos;
- `/categories/:categoryId`, `/categories/:categoryId/standings` y `/categories/:categoryId/schedule`: detalle, clasificación y calendario de categoría;
- `/matches/:matchId`: detalle público o workflow de resultado según la sesión;
- `/rankings`: rankings públicos;
- `/contenidos` y `/contenidos/:slug`: índice y páginas CMS;
- `/login`, `/register`, `/forgot-password` y `/reset-password`: autenticación;
- `/player`: Mi Panel protegido por sesión React.
- `*`: fallback React accesible para cualquier URL no reconocida.

No existe un panel administrativo React. Tampoco existen todavía rutas React para reprogramación ni edición completa del perfil.

El calendario y la clasificación independientes de categoría obtienen su contexto mediante `GET /categories/{id}` y, en paralelo, consumen sus colecciones dedicadas. Las llamadas pasan por `championshipsService`: React no reconstruye contenedores inexistentes, no calcula posiciones ni reglas deportivas y usa `position` y los valores entregados por Laravel. Un fallo del contexto conserva la colección disponible con fallbacks explícitos; un fallo de la colección produce un estado de error recuperable sin ocultar la navegación contextual.

`frontend/src/navigation/competitionRoutes.js` centraliza las raíces estáticas y la construcción defensiva de las URLs deportivas reutilizadas. No registra rutas ni aliases: refleja exclusivamente Competición, Torneos, Rankings y los detalles existentes de campeonato, categoría, standings, schedule y partido ya declarados en `App.jsx`. `CategoryNavigation` comparte las tres vistas de categoría y marca la actual con `aria-current="page"`; los retornos apuntan a un destino determinista de la jerarquía y no dependen del historial del navegador.

`frontend/src/navigation/publicNavigation.js` es la fuente única del menú
editorial. Desde 7D.1 declara Inicio y Competición como enlaces y Aprende/Club
como disclosures sin ruta, con hijos, match exacto y por prefijo, visibilidad y
audiencia. Torneos, Rankings y detalles deportivos siguen como destinos
secundarios de Competición; las cuatro fachadas Club ocupan sólo su grupo. La
coincidencia exacta utiliza `aria-current="page"`; un descendiente conserva el
estado visual de su rama sin anunciar otra URL como página actual.

Desktop, móvil y tablet reutilizan el mismo árbol. Los disclosures son botones
nativos con `aria-expanded` y `aria-controls`, exclusión mutua, cierre exterior
y cierre al navegar. Escape cierra primero el grupo y devuelve foco a su
disparador; después cierra el menú móvil y devuelve foco a Menú. Los paneles
cerrados usan `hidden`. Cuenta continúa como grupo hermano: el visitante recibe
Iniciar sesión y el usuario autenticado conserva saludo, Mi Panel y Salir.

El router no define nesting, loaders ni acciones, pero sí una ruta wildcard
final que muestra una experiencia 404 con enlaces de recuperación y sin
redirección automática. El servidor SPA puede seguir entregando inicialmente
`index.html` con HTTP 200; coordinar una respuesta HTTP 404 real pertenece al
despliegue posterior. `App` aporta `main#main-content`, destino del skip link, y
monta un footer global tras él. El layout flex mantiene ese footer al final del
viewport sin fijarlo. La rama no consumida de `ProtectedRoute` hacia
`/dashboard` se mantiene documentada como deuda, sin crear esa ruta.

## Sistema común de landings públicas

`frontend/src/components/PublicLanding/` contiene la base visual y semántica incorporada en Fase 3C. Es una capa de presentación independiente de Laravel, CMS, `knowledge/`, slugs y servicios concretos: recibe títulos, introducciones, acciones, destinos y contenido mediante props o `children`.

- `PublicLanding` aporta un contenedor `<article>` responsive, sin crear un Layout paralelo ni un segundo `<main>`.
- `LandingHeader` produce el único `h1`, asocia su introducción y admite acciones opcionales controladas.
- `LandingSection` exige un identificador explícito y estable, usa `<section>` y enlaza su `h2` mediante `aria-labelledby`.
- `LandingActions`, `LandingLinkGrid` y `LandingLinkCard` generan navegación React Router real, targets de al menos 44 px, foco visible y una única interacción por tarjeta.
- Históricamente, `PageMetadata` sólo actualizaba título y descripción y la 404 añadía `noindex` local. Fase 7D.3 sustituye esa responsabilidad aislada por el proveedor SEO transversal descrito más abajo.

El módulo CSS común usa grids fluidos, corte a una columna cuando no hay espacio y texto no truncado, sin alturas rígidas ni estilos globales nuevos. La matriz Playwright valida 320, 375, 768, 1024, 1280 y 1440 px, además del acceso por Tab y activación con Enter.

La adopción comenzó en `/competicion` y se extendió a Aprende a jugar y
`/escuela`. Escuela reutiliza cabecera, secciones, acciones y metadatos, pero
mantiene sus estados y componentes operativos dentro de la feature. Home usa
una composición propia y acotada: metadatos, hero y cuatro recorridos reales,
sin peticiones nuevas, importación de Knowledge o contenido CMS duplicado.

`championshipsService.getSeasons` mantiene la comunicación HTTP y extrae `data` del envelope; `useCompetitionOverview` coordina carga, éxito, error, vacío, reintento y descarte de respuestas posteriores al desmontaje; los componentes específicos `CompetitionOverview`, `CompetitionSeason` y `CompetitionChampionshipCard` se limitan a presentar el contrato deportivo, y `CompetitionPage` compone esos estados dentro de `PublicLanding`. No se consulta `/championships` ni detalles para construir el resumen, porque `/seasons` ya entrega los campeonatos públicos y su recuento de categorías en una sola respuesta.

`championshipsService.getAllTimeRanking` sigue siendo el único consumidor HTTP del ranking histórico tanto para `/rankings` como para la landing. `useAllTimeRanking` aporta a 4B un ciclo remoto propio con reintento y descarte de respuestas obsoletas, mientras `CompetitionRankingPreview` limita visualmente la colección con `slice(0, 5)`. No ordena, puntúa, posiciona ni completa filas: muestra `public_display_name`, `position` sólo cuando existe, `weighted_points` sólo cuando es numérico y `categories_played_list` sólo cuando contiene contexto real. Los IDs personales ya no forman parte del contrato público; React usa posición e índice sólo como clave de render. `/rankings` conserva su tabla completa y su paginación visual previa.

Las cargas de temporadas y ranking son independientes: el error, retry, loading o vacío de una no bloquea ni borra la otra. Fase 4C aplica el mismo principio por recurso en Torneos, campeonato, clasificación, calendario y Rankings, sin crear un estado remoto global para contratos distintos. React conserva el orden de la API, no interpreta ni vuelve a filtrar `is_public` y no deriva posiciones, oficialidad o reglas; Laravel continúa siendo la fuente de verdad. Los datos nulos se omiten cuando no aportan información, los desconocidos usan fallbacks neutrales y cada bloque conserva un reintento acotado cuando es recuperable.

El cierre 4C ordena `/competicion` como propósito, acceso principal a Torneos, temporadas y campeonatos, y ranking histórico. Elimina el acceso duplicado a Rankings porque el propio bloque histórico mantiene su enlace completo. `/torneos` distingue error de vacío y cada tarjeta ofrece una sola acción al detalle. El campeonato mantiene su información si falla el ranking; el detalle de categoría queda como resumen de la entidad y deja standings y schedule en sus URLs compartibles. Partido regresa al calendario real de su categoría. No se añaden endpoints, rutas, filtros, cálculos, resultados destacados ni bloques nuevos en la landing.

## Arquitectura pública objetivo

Fase 7B sustituye la topología plana inicial por cuatro controles editoriales:

- **Inicio** (`/`) es un enlace a la landing híbrida.
- **Competición** (`/competicion`) es un enlace al dominio público deportivo y
  agrupa semánticamente Torneos, Rankings, Calendarios, Clasificaciones y
  Resultados sin mover sus rutas.
- **Aprende** es un disclosure sin ruta propia. Agrupa Aprende a jugar
  (`/aprende-a-jugar`), Manual y reglas (`/aprende-a-jugar/manual`) y Escuela
  de Galotxas (`/escuela`).
- **Club** es un disclosure sin landing propia. Agrupa
  `/club/quienes-somos`, `/club/contacto`, `/club/federarse` y
  `/club/documentos`, implementadas como fachadas CMS diferidas en 7C.2.

La zona de autenticación conservará identidad, acceso, Mi Panel y cierre de sesión como bloque separado del menú editorial. Las rutas actuales de Torneos, Rankings y detalles deportivos permanecen como destinos funcionales secundarios; no se trasladarán bajo `/competicion` sin una necesidad demostrable. `/contenidos` y `/contenidos/:slug` permanecen como compatibilidad técnica durante una migración incremental, pero no formarán parte del primer nivel final.

La agrupación es sólo arquitectura de información. Escuela conserva su dominio
Laravel, ruta y contrato; no se fusiona con Knowledge. Club utiliza CMS como
fuente única, mientras React aporta fachadas de ruta y presentación. El padre
Club no enlaza `/club`, porque no existe una función independiente que
justifique otra landing.

En el estado actual están registradas `/`, `/competicion`,
`/aprende-a-jugar`, `/escuela` y las cuatro fachadas Club. 7D.1 aplica en el
Navbar los disclosures Aprende/Club y mantiene Cuenta separada. Competición
presenta datos públicos reales; Aprende a jugar deriva sus 40 documentos y
cuatro colecciones; Escuela presenta el agregado `GET /api/v1/school`; y Club
presenta sólo las páginas que Laravel considera publicadas. 7D.2A deja la base
legal interna auditada y 7D.2B aplica el endurecimiento técnico. 7D.2C1 publica
las tres rutas desde `legal/`. 7D.2C2A añade la autorización verificable de
identidad de menores sin alterar ese árbol; activación productiva de Contacto,
correo e imágenes continúa pendiente.
El detalle operativo se mantiene en `09-public-navigation.md` y el cierre
editorial de 7B en `15-mvp-editorial-and-navigation-contract.md`; la aplicación
de 7D.1 se registra en `19-navigation-home-and-footer.md`.

La secuencia aprobada separa responsabilidades: 3B–3C establecieron navegación y landings; 4A–4C completaron Competición; 5A–5C consolidaron Knowledge y Aprende; 6A–6B.4 establecieron el dominio escolar, 6C publica su consumo y 6C.1 revalida el cierre de la Fase 6 con aislamiento Docker efectivo. Fase 7D.3 añade la política transversal de canonical e indexación; redirects, retirada del legado y despliegue continúan como bloques independientes posteriores.

## SEO e indexación pública transversal

Fase 7D.3 incorpora un manifiesto próximo al router que clasifica las rutas
como canónicas, aliases, públicas no indexables, privadas, transitorias o 404.
`SeoProvider` resuelve esa política una sola vez por navegación y
`PageMetadata` permite que CMS, Knowledge y Legal aporten título y resumen sin
convertir React en fuente editorial. El proveedor limpia title, description,
robots, canonical, Open Graph y JSON-LD anteriores para que una ruta no herede
la política de otra.

`VITE_PUBLIC_SITE_URL` y `VITE_PUBLIC_INDEXING_ENABLED` forman una guarda
fail-closed: el default es noindex; activar exige un origen HTTPS no local. El
plugin Vite genera `robots.txt` siempre y `sitemap.xml` sólo bajo configuración
indexable válida. El sitemap se deriva del manifiesto, los 40 documentos
Knowledge públicos y las tres páginas Legal, no del reloj del build. El
canonical de los cinco aliases institucionales no implica un redirect HTTP.

La arquitectura continúa siendo una SPA. Los metadatos de cada ruta requieren
ejecución JavaScript y los previews de bots sin JavaScript pueden limitarse a
los fallbacks de `index.html`. Respuesta HTTP 404, dominio, activación real,
previews sobre el host final y una eventual estrategia SSR/prerender quedan
como gates de despliegue. El contrato completo está en
`25-public-seo-accessibility-and-indexing.md` y ADR-039.

## Topología preparada para staging y producción

Fase 7F.1 fija Vercel para la SPA React/Vite, Railway para un único servicio
Nginx/PHP-FPM/Laravel y una MariaDB Railway persistente separada. Producción
utiliza `https://galotxesmonover.es` y
`https://api.galotxesmonover.es`; `www` es sólo una entrada con redirect
permanente al apex. Staging replica las tres piezas con recursos físicamente
independientes y permanece noindex.

`frontend/vercel.json` define instalación reproducible, preflight, salida
`dist`, fallback SPA y headers mínimos. `backend/Dockerfile` escucha el `PORT`
de Railway, reconstruye cachés y no ejecuta migraciones, seeders, worker o
scheduler. `/up` es una liveness sin sesión ni DB; la readiness detallada se
ejecuta mediante `php artisan deploy:check`. Las migraciones son manuales y
forward-only conforme a ADR-041.

React (J3) usa la sesión SPA también en producción. CORS admite exclusivamente
el origen frontend configurado y habilita credenciales sólo con
`SPA_SESSION_AUTH_ENABLED=true` (activo en producción). 5.7-J J2 añadió en
backend una sesión SPA aislada y desactivada por defecto que J3 consume
(ADR-059, ADR-060). Blade conserva
sesión DB con cookie Secure/HttpOnly/SameSite. Los proxies de Railway sólo se
confían mediante variable explícita y el smoke debe acreditar el esquema HTTPS.

La primera publicación mantiene indexación, Contacto, Escuela, autorización y
notificación de identidad de menores y scheduler desactivados. CMS permanece
en MariaDB y se recrea manualmente; el filesystem efímero no admite uploads.
Backups, restore, DNS, SMTP y activación requieren ejecución humana posterior.
El contrato y los runbooks se encuentran en
`27-production-readiness-and-deployment-runbook.md`.

## Multimedia privada de 7F.2B y consumidores funcionales

El backend dispone de una infraestructura común de imágenes, incorporada
inicialmente para `Sponsor` y reutilizada después por avatares, Noticias y
portadas de competición. `FILESYSTEM_DISK=local` continúa gobernando el
filesystem general y `MEDIA_DISK` selecciona de forma independiente uno de
estos discos privados:

- `media_local`, con raíz aislada en `storage/app/media`, sin `storage:link`;
- `media_s3`, S3-compatible, con credenciales `MEDIA_*`, endpoint y path-style
  configurables, sin URL pública fija ni ACL pública.

`config/media.php` centraliza allowlist, TTL y perfiles `avatar`, `banner`,
`sponsor_logo` y `content`. `ImageNormalizer` acepta únicamente JPEG, PNG y WebP acreditados por
MIME y decodificación reales; limita bytes, dimensiones y píxeles antes de
persistir, aplica orientación EXIF, descarta animación, reduce sin crop ni
upscale y re-encodea en el formato original con metadata eliminada. El
resultado normalizado ya no depende del nombre o extensión aportados por el
usuario.

`MediaObjectKeyGenerator` produce keys UUID bajo los prefijos cerrados
`avatars/`, `banners/`, `sponsors/`, `news/` y `cms/`. `MediaStorageService` sólo conoce
esas keys e imágenes normalizadas y ofrece `store`, `exists`, metadata,
lectura por stream, `delete` y `temporaryUrl`; los errores se propagan mediante una excepción
saneada. Las primitivas soportan el patrón futuro «guardar nuevo → confirmar
la escritura de dominio → borrar anterior», sin fingir una transacción común
con MariaDB.

El comando `php artisan media:probe` escribe, verifica y elimina un objeto
mínimo bajo `probes/`. La comprobación opcional `--temporary-url` está separada
porque `media_local` no habilita serving ni URLs firmadas. PHP-FPM dispone de
GD, EXIF y soporte JPEG/PNG/WebP; Nginx admite 12 MiB y PHP limita cada fichero
a 10 MiB dentro de un POST de 12 MiB.

7F.2C añade `Sponsor` sin crear `Banner`, campaña, placement o plataforma
publicitaria. Blade normaliza y almacena el logo antes de confirmar la fila;
la sustitución bloquea la fila, confirma MariaDB y sólo entonces limpia el
objeto anterior. Las rutas estables comprueban estado y objeto: S3 redirige a
una GET firmada corta y `media_local` delega el binario mediante una ubicación
Nginx `internal`, nunca mediante `storage:link`. El volumen E2E vive fuera del
bind mount y se elimina con el stack.

React consume la colección pública efectiva y monta una rejilla institucional
inmediatamente antes del footer. Un fallo, contrato inválido o colección vacía
renderiza `null`. Esta integración no incluye publicidad, tracking, cookies,
carousel ni contenido editorial. 7F.2B está cerrada; 7F.2C queda implementada
en `develop` y parcialmente validada en staging, pero abierta hasta comprobar
ventanas temporales, redeploy, borrado y revisión móvil/accesible.

### Foto de perfil privada de Usuario en 7F.2D

`User.profile_photo_path` contiene exclusivamente una object key privada
`avatars/<uuid>.(jpg|png|webp)` y queda fuera de asignación masiva y de todo
Resource público. `ProfilePhotoService` normaliza con el perfil `avatar`, guarda
el objeto nuevo, bloquea la fila `User` dentro de la transacción y confirma la
referencia antes de limpiar el objeto anterior. Un fallo de persistencia
compensa el objeto nuevo; un fallo de cleanup posterior sólo genera un warning
saneado y no revierte el estado ya confirmado. Borrar el `User` aplica el mismo
cleanup; borrar únicamente `Player` conserva cuenta y foto.

La API expone una referencia estable autenticada, nunca la key ni una URL S3
persistida. En local/E2E, Nginx entrega el objeto mediante una ubicación
`internal` y conserva el origen CORS que Laravel ya autorizó. Con `media_s3`,
Laravel lee el objeto privado mediante stream y responde directamente `200`
con el binario y cabeceras privadas; no emite `Location` ni URL prefirmada. Esta
excepción evita la cadena cross-origin API → `302` → bucket en la descarga XHR
autenticada. Los logos públicos de Sponsor mantienen el redirect S3 temporal.
React descarga el binario con la cookie de sesión (históricamente Bearer antes de J3), crea un object URL sólo en memoria y lo
revoca al sustituir, borrar o desmontar. El fallback son las iniciales de la
cuenta.

La foto no forma parte de `Player`, identidad deportiva, CMS o Sponsors, y su
subida no constituye consentimiento de publicación para adultos ni menores.
7F.2D está implementada y validada localmente en `develop`, pero permanece
abierta hasta superar su gate manual de staging.

### Noticias editoriales dedicadas en 7F.2E

`NewsArticle` constituye un vertical independiente del CMS institucional:
`Blade → NewsArticleService → MariaDB/media privada → Resources públicos →
React`. El servicio es dueño de publicación, slug y lifecycle multimedia. Una
escritura nueva se compensa si falla MariaDB; una sustitución confirma primero
la referencia nueva bajo lock y limpia después la anterior; eliminar hace soft
delete antes del cleanup. No existe transacción ficticia entre MariaDB y object
storage.

La lectura pública usa un scope efectivo (`published`, fecha no futura y no
eliminada), Resources cerrados y rutas por slug. La URL master estable se
conserva siempre; cuando existe un manifest responsive válido, el Resource añade
dimensiones y variantes servidas por rutas Laravel estables. `media_local`
delega mediante `X-Accel-Redirect`; `media_s3` redirige a una GET temporal porque
la portada es pública e indexable. Esta semántica se separa del redirect público
de Sponsor y del stream privado `200` del avatar. React valida el contrato, usa
`srcset` y `sizes`, no persiste URLs firmadas y renderiza cuerpo de texto
escapado.

El índice `/noticias` es estructural, lazy e indexable; los detalles obtienen
metadata `article` y JSON-LD únicamente tras una respuesta válida. El sitemap
build-time incluye el índice, no consulta Laravel y aplaza como P1 el inventario
runtime de slugs. 7F.2E fue aceptada en staging tras aplicar explícitamente su
migración y validar el flujo editorial completo.

Desde N1, las imágenes interiores de las noticias por bloques usan el perfil `content` y el prefijo `cms/`, con el mismo
`ResponsiveMediaLifecycle`: compensación si falla la escritura y limpieza tras el commit. Su referencia vive en
`news_article_images`, no en `ManagedMediaDomain`.
Desde N2 tienen rutas públicas propias, con la misma entrega que la portada, condicionadas a que la noticia esté publicada
y su contenido guardado las cite. React representa los bloques con elementos propios, sin interpretar HTML ni compartir
renderer con el CMS, y muestra `body` en las noticias de texto o si no hay ningún bloque válido.
Desde N3, `NewsSocialImage` genera al pedirla una versión JPEG de la portada para redes, a partir de la master y sin
guardar nada. Un Routing Middleware de Vercel limitado a `/noticias/:slug` escribe los metadatos de la noticia en el HTML
inicial ([contrato](25-public-seo-accessibility-and-indexing.md#16-open-graph)).

### Portadas de competición en 6.C

`CompetitionImageService` aplica el núcleo multimedia existente a una portada
opcional e independiente de `Season`, `Championship` y `Category`. Usa
`MediaPurpose::Banner` y el perfil de normalización `banner`; las referencias
gestionadas de `image_path` son keys opacas bajo `banners/`. Un valor legado
que no cumple ese contrato no se sirve ni se elimina como media gestionada,
aunque el administrador puede sustituirlo o limpiarlo con seguridad.

El servicio guarda el objeto nuevo antes de la mutación de dominio, lo compensa
si ésta falla y elimina la referencia anterior sólo tras el commit. Un fallo de
cleanup posterior se registra sin revertir la escritura confirmada. El mismo
orden protege la sustitución, retirada y eliminación de la entidad; no existe
una transacción ficticia entre MariaDB y el object storage.

Las respuestas públicas contienen `image.url` con la ruta Laravel master
estable o `null`. Un manifest privado válido amplía el descriptor con
`width`, `height` y `variants`; si falta o es inválido se conserva el contrato
master. El resolver guarda resultados positivos durante 600 segundos y
negativos durante 60. La entrega exige visibilidad efectiva y resuelve
local/S3 mediante el servicio común; el preview Blade usa las rutas
administrativas autenticadas y puede mostrar entidades privadas. Las variantes
de sponsor heredan `private, no-store` y `noindex` de su master; noticias y
competición conservan el max-age público corto. React valida las rutas de
variante, añade la master como último candidato de `srcset` cuando conoce su
anchura, mantiene `sizes` por layout y conserva el frame
con `aspect-ratio` también para registros legacy sin dimensiones y aplica la
cascada explícita variante → master → ocultación existente, evitando reintentar
la master si `currentSrc` demuestra que ya fue el candidato fallido. No procesa,
redimensiona ni amplía imágenes en el cliente.

### Navegación CMS administrable y acotada en 7F.2F

`CmsNavigationItem` separa la colocación de una página CMS de su contenido. El
MVP sólo admite el enum DB/PHP `club`: cada página puede ocuparlo una vez, el
placement nace inactivo y su URL se deriva siempre del `slug` relacionado. No
existe un editor libre de árboles, URL manual, enlace externo ni modificación
de rutas React.

La API pública devuelve únicamente placements activos cuya `CmsPage` cumple
`CmsPage::published()`, con etiqueta válida y slug no reservado. React valida
esa allowlist y compone en memoria los elementos después de Quiénes somos,
Contacto, Federarse y Documentos, sin mutar `publicNavigation`. Un fallo,
respuesta vacía o elemento inválido conserva exactamente el árbol estructural.
Home, footer, Cuenta, Legal, Noticias, Competición y Aprende permanecen fuera
del control CMS. Las rutas `/contenidos/:slug` continúan siendo `noindex` y no
entran en el sitemap.

7F.2F está implementada y validada localmente; la migración y el recorrido
editorial aún requieren aceptación en staging.

---

# 9. Contrato API

La API constituye el contrato entre backend y consumidores.

Los consumidores nunca deben depender de modelos Eloquent.

Las respuestas relevantes deben serializarse mediante Resources.

La normalización completa del contrato se documenta en `03-api-contract.md`.

---

# 10. Seguridad

La arquitectura incorpora actualmente:

- Sanctum;
- Middleware;
- comprobación de usuarios activos;
- rate limiting;
- recuperación segura de contraseña;
- separación entre recursos públicos y privados.

La incorporación de Policies forma parte de la arquitectura objetivo, pero actualmente la autorización se implementa mediante Middleware y comprobaciones explícitas.

---

# 11. Testing

Se distinguen claramente:

- base de desarrollo;
- base de pruebas.

Las pruebas nunca deben ejecutarse sobre la base de desarrollo.

La ejecución oficial utiliza Docker y una instancia MariaDB temporal.

El frontend utiliza Vitest integrado en `vite.config.js`, React Testing Library y `@testing-library/user-event`. Los tests de componentes se ejecutan en `jsdom`, cargan los matchers de `jest-dom` desde un setup central y limpian el árbol React después de cada caso.

Las pruebas se mantienen junto al código cubierto. `renderWithProviders` aporta `MemoryRouter`, rutas parametrizadas y un `AuthContext` controlado cuando resulta necesario; los hooks y servicios remotos se simulan de forma localizada en cada suite. Esta capa valida utilidades, contratos de presentación e interacciones React sin iniciar Laravel ni realizar llamadas HTTP reales.

Vitest/RTL no sustituye las pruebas Feature de Laravel ni constituye E2E.

El smoke E2E implementado utiliza Playwright con Chromium y el proyecto Compose explícito `galotxas-e2e`. Levanta Laravel, Nginx y una MariaDB `galotxas_e2e` sobre `tmpfs`, ejecuta `E2ESmokeSeeder`, inicia Vite desde el runner oficial y recorre frontend React y panel Blade con servicios reales. La suite es serial. El script valida la configuración resuelta antes de levantar y antes de limpiar, y elimina únicamente contenedores y red etiquetados para ese proyecto.

El E2E cubre el recorrido crítico del MVP; no constituye una matriz multibrowser ni sustituye QA visual/manual.

---

# Auditoría de paridad y arquitectura pendiente del MVP

Fase 7A compara las capacidades reales de Laravel, Blade, API y React en
`14-mvp-parity-audit.md`. La arquitectura funcional ya implementada cubre
Competición, Knowledge, Escuela, autenticación y la administración interna,
pero todavía no acredita una experiencia institucional canónica ni un
despliegue productivo completo.

Fase 7B aprueba documentalmente agrupar los destinos formativos bajo
**Aprende** sin fusionar sus fuentes: Aprende a jugar y Manual continúan en la
proyección build-time de `knowledge/`, mientras Escuela conserva su dominio
Laravel y su ruta independiente. También aprueba **Club** como disclosure de
Quiénes somos, Contacto, Federarse y Documentos, con CMS como fuente editorial
única y sin landing `/club`.

ADR-033 registra navegación, rutas, CMS, footer y compatibilidad, sustituyendo
parcialmente la topología plana de ADR-028. No cierra la política de identidad
pública ni aporta contenido, legal, datos School o implementación. Esos gates,
las plantillas y el plan 7C–7G se definen en
`15-mvp-editorial-and-navigation-contract.md`. La Fase 7 permanece abierta; el
anterior candidato técnico no equivale a despliegue ni a MVP público completo.

7C.1 implementa la preparación privada de Club: audita assets y CMS, añade el
backend de contacto desactivado y su cliente React aislado. ADR-034 sustituye el
punto de ADR-033 que descartaba el formulario. 7C.2 incorpora las cuatro rutas
exactas y diferidas, valida el slug CMS esperado, reutiliza el renderer y monta
el formulario sólo con configuración pública positiva, sin convertir código en
fuente editorial. Privacidad, activación productiva, publicación por entorno,
Navbar, aliases y redirects siguen pendientes.

---

# 12. Gestión de dependencias

Las dependencias se auditan distinguiendo el árbol de producción del tooling de desarrollo. `npm audit --omit=dev` delimita la exposición del bundle frontend, mientras que la auditoría completa cubre también Vite, ESLint, Vitest y Playwright. Composer se ejecuta siempre dentro del contenedor oficial y su resultado se clasifica igualmente según el paquete pertenezca a `require` o `require-dev`.

Las correcciones se realizan mediante actualizaciones dirigidas de los paquetes afectados y sus dependencias compatibles. No se regeneran locks manualmente, no se aplican actualizaciones globales ni se fuerzan saltos de versión principal. Cada cambio debe conservar Node 22, React 19, Vite 8, la versión de PHP fijada en los Dockerfiles, Laravel 12 y la infraestructura Docker/MariaDB, salvo que un bloque futuro apruebe expresamente una migración principal.

Después de modificar un lock son obligatorias una nueva auditoría, la validación del árbol instalado y la regresión completa de la capa afectada. Cuando cambian dependencias de producción de ambas aplicaciones, se ejecutan además la suite Laravel sobre MariaDB aislada y el smoke Playwright del sistema completo.

**Laravel y las guardas de calendario.** Todos los entornos usan `laravel/framework` 12.78.0.
`ScheduleGenerationPrerequisites` fija 38 huellas SHA-256 sobre 37 archivos: 25 del framework y 13 de modelos, con `Pivot` en ambas listas. Por eso, actualizar
Laravel puede bloquear la generación y el borrado de calendarios, y las altas y bajas que los regeneran. Es deliberado: el bloqueo
se levanta [reauditando cada archivo](39-competitive-history-deletion-guards.md#302-preflight-y-auditoría-del-grafo-real), no recalculando
las huellas. Para la 12.78.0 se levantó en M3, con dos huellas sustituidas
([revalidación](39-competitive-history-deletion-guards.md#m3--revalidación-sobre-laravel-12780)).

## Runtime de PHP y construcción de imágenes

Decisión: [ADR-069](07-decisions.md#adr-069--mantenimiento-tecnológico-php-85-y-plataforma-de-construcción).
En producción desde el 2026-12-31 ([M5](05-testing.md#m5--producción-y-cierre-del-mantenimiento)).

**Runtime efectivo: PHP 8.5.14 y Laravel 12.78.0,** en desarrollo, pruebas, staging y producción. `composer.json` declara `php ^8.2` y
`laravel/framework ^12.0`: son los rangos admitidos, no las versiones en uso. La de PHP la fijan los Dockerfiles, y la de Laravel, `composer.lock`. PHP 8.2 ya no se
prueba ni se despliega.

- **Misma base en todos los entornos:** `backend/docker/app/Dockerfile` (desarrollo, pruebas y E2E) y `backend/Dockerfile`
  (producción) parten de `php:8.5.14-fpm-alpine3.25`, y ambos toman el ejecutable de `composer:2.11.4`.
- **Referencias fijadas por etiqueta y digest.** El digest es el del índice multiarquitectura, así que no limita la
  construcción a `amd64`. Las referencias se cambian siempre a la vez en los dos archivos.
- **Extensiones que se compilan:** `bcmath`, `exif`, `gd` (JPEG, WebP y FreeType), `intl`, `pdo_mysql` y `zip`. `mbstring`,
  `mysqlnd` y OPcache ya vienen en la imagen oficial y no se reinstalan.
- **JIT desactivado de forma explícita** en las dos configuraciones de PHP. En producción, OPcache sigue activo y no comprueba
  cambios en los archivos.

La imagen de producción se construye por etapas:

| Etapa | Parte de | Función |
| --- | --- | --- |
| `php-base` | Imagen oficial de PHP | Extensiones y configuración de producción |
| `vendor` | `php-base` | Instala las dependencias desde el lock con el mismo PHP que las ejecutará |
| `runtime` | `php-base` | Nginx, usuario, permisos y aplicación |
| `platform-check` | `runtime` | `composer check-platform-reqs` sobre el filesystem definitivo |
| Final | `runtime` | Solo añade el informe `/usr/local/share/galotxas/platform-reqs.txt` |

Si falla un requisito, falla la construcción. Copiar el informe obliga a BuildKit a ejecutar esa etapa, que de otro modo
omitiría. Composer, Git y los compiladores no llegan a la imagen final.

La comprobación cubre lo que declaran los paquetes, y ninguno exige `gd`, `intl`, `pdo_mysql`, `exif`, `bcmath` ni `zip`. Da
por satisfechas `mbstring` y `ctype` mediante sus polyfills. La presencia de esas extensiones se comprueba aparte
([M2.1](05-testing.md#m21--php-85-y-plataforma-de-construcción)).

---

# 13. Principios arquitectónicos

- Backend como fuente de verdad.
- React sin lógica deportiva.
- Un contexto funcional ⇒ un Resource.
- Blade y React son interfaces oficiales.
- Services para la lógica de dominio.
- MariaDB como único motor soportado.
- Evolución incremental sin reescrituras masivas.

---

# Relación con el resto de la documentación

La dirección futura de procedencia de Liga y evidencia oficial v2 se recoge en
[36-league-provenance-and-official-evidence.md](36-league-provenance-and-official-evidence.md)
(G0.3-B2.c1, revisado independientemente y commiteado en `a2af5d9`).
Distingue invariantes vigentes, estructuras propuestas y E1–E5, aprobadas
como decisiones de producto el 2026-12-14.
**E6 APPROVED** por ADR-063 (2026-11-14) sustituye sólo la consecuencia de
ADR-062 que permite perder evidencia de retirada al borrar categoría/ancestros;
el texto histórico y las demás reglas deportivas de ADR-062 se preservan.
La arquitectura ejecutable sigue sin implementar esa protección E6.

El contrato aprobado permite borrar categoría vacía con sólo genesis, pero
protege cualquier manifest generado/adoptado y toda historia deportiva real,
también legacy sin procedencia. Campeonato/temporada deben rechazar el borrado
completo si algún descendiente está protegido, sin bajas ni limpieza de media
parciales. Requiere guards comunes Blade/API bajo locks y defensa DB contra
todas las rutas de cascada destructivas, preservando la protección oficial
vigente/reabierta. La regeneración legítima conserva procedencia; Copa revisa
los fixtures realmente reemplazados/eliminados, sin bloquear por evidencia ajena.
La atribución histórica se conserva sin retener innecesariamente cuentas de actor.

C2 reserva sólo tres tablas de procedencia vacías, sin guards ni writers.
C2b implementa los guards administrativos E6 de historia legacy y revisiones,
además del writer de revisiones y protección de regeneración; el núcleo legacy
no depende de aprobar E3. C3 extiende protección y concurrencia para manifests y
observaciones operacionales. c5 añade fuente oficial y participantes
históricos inmutables a la protección E6. Reutiliza raíz, filas y
snapshots oficiales y mantiene la escritura dentro de la raíz c4. c6
reconstruye deporte e inspecciona las proyecciones con los registros
oficiales. El [documento 36](36-league-provenance-and-official-evidence.md#b2c5c6--contrato-de-evidencia-oficial-liga-v2)
fija las dos tablas, la frontera de identidad y el contrato de activación B3.
El diseño de guards debe cerrar antes de implementarse las categorías con
entradas aprobadas/inscripciones sin calendario, fixtures legacy sólo programados
sin manifests y el catálogo de historia protegida. Inscripción no equivale a
historia jugada; ausencia de manifest no demuestra ausencia histórica.
Se preserva genesis aislada eliminable. No declarar producción conforme con E6
hasta implementar y verificar la protección de toda evidencia realmente escrita
y todos los puntos de borrado; la aprobación documental no cierra la brecha
temporal con el código desplegado. Se mantiene la numeración c1–c6.
B2.c2 implementa bajo autorización propia sólo tres tablas vacías con el DDL
revisado y pruebas MariaDB 11.4 locales: sesión PDO sin replay, journal durable
configurable y recuperación forward-only. Detalle y evidencia en el documento 36.
Las fases posteriores y cualquier despliegue conservan su autorización propia.
C1 y la aprobación de E6 no autorizan código, migraciones, despliegues, purgas
excepcionales ni anulación administrativa, ni aprueban E1–E5 o política de Copa.

- `00-glossary.md`
- `01-domain.md`
- `03-api-contract.md`
- `04-admin-panel.md`
- `08-resources.md`
- `09-public-navigation.md`
- `10-content-governance.md`
- `14-mvp-parity-audit.md`
- `15-mvp-editorial-and-navigation-contract.md`
- `17-club-technical-preparation-and-contact.md`

## Mantenimiento

Cuando cambie la arquitectura del proyecto o se adopte un nuevo patrón estructural, este documento deberá actualizarse.


## Archivo administrativo de categorías (DM-2)

`CategoryArchiveService` usa la raíz transaccional E6 y la lectura de
evidencia existente. Bloquea primero el campeonato y luego la categoría.
Relee la oficialidad, los fixtures y la evidencia competitiva antes de
confirmar la huella. Persiste proyección, evento, partidos aplazados y
revisiones en la misma unidad. Adquisición y liberación ordenan los locks de
pista después de competición con el servicio de ocupación común. El índice
vigente libera las reservas con el aplazamiento.

Los guards deportivos consultan la proyección bloqueada; las operaciones
de contenedor incluyen la historia de archivo en E6. D07 determina el
conjunto afectado tras bloquear todas sus categorías y aplica E6, DP-1 y
las comprobaciones de cardinalidad sólo a las categorías no archivadas.
Las FK, los triggers de inmutabilidad y la verificación de pertenencia
previenen pérdida de evidencia y referencias transversales. API y Blade
exponen el contrato correspondiente a su audiencia.
[Contrato de DM-2](40-category-administrative-archive.md).

### Activación de Copa v2 (G0.3-B4.3c)

`CupOfficialResultWorkflow` conecta el panel con los escritores por esquema.
La selección previa de escritor se vuelve a verificar bajo el bloqueo de
categoría. Los lectores de oficiales verifican la evidencia v2 antes de
extraer posiciones. La API calcula `cup_sporting_state` en la consulta del
partido, usando la resolución efectiva, y mantiene separados marcador,
avance y clasificación. Los listados no verifican el agregado oficial por
partido. React presenta la proyección en cuadro, partidos y Mi Panel.
[Contrato de Copa](41-cup-withdrawals.md#79-activación-operacional-b43c).

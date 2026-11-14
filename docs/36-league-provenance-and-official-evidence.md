# Procedencia de Liga y evidencia oficial v2 — G0.3-B2.c

## Estado, autoridad y alcance

**B2.c1: arquitectura y contrato de producto, verificados localmente; pendiente
de cierre independiente tras incorporar la revisión final.** Base inspeccionada:
`develop @ a931e08`. Recoge la dirección arquitectónica solicitada; las tablas
y servicios siguientes son **propuestos, no implementados**. No autoriza
B2.c2, migraciones, despliegues ni activación de retiradas. E1–E6 requieren
aprobación explícita de producto, separada de la revisión de este diseño.

Fuentes: [decisiones](07-decisions.md), ADR-062 (retirada), ADR-041
(migraciones), ADR-048/049/050 (agregado oficial, mutex y v1) y ADR-057
(identidad competitiva); [dominio](01-domain.md) y [pruebas](05-testing.md).
La revisión coordinada no requiere cambios en `backend/`, `frontend/` ni
`knowledge/`: c1 no cambia dominio ejecutable, API, presentación ni contenido
canónico del deporte. La evidencia interna no crea una sección pública o CMS.

Inspección de implementación: [generación](../backend/app/Services/GenerateLeagueScheduleService.php),
[resultados](../backend/app/Services/MatchResultService.php),
[digest v1](../backend/app/Services/OfficialResultSourceDigestService.php),
[persistencia oficial](../backend/database/migrations/2026_09_03_000000_create_category_official_results_tables.php)
y [persistencia de retirada](../backend/database/migrations/2026_11_08_000000_create_category_entry_withdrawals_tables.php).

## Invariantes establecidos y realidad del código

- ADR-062: conservar resultados genuinos; excluir íntegramente para ambos lados
  los partidos contra retirados de categoría/campeonato; conservarlos en
  temporada/histórico con sus pesos. Cancelar sin tanteo ni ganador los no
  disputados. Un 10-0 no acredita por sí solo una anulación legacy.
- La retirada afecta a la entrada completa, incluida la pareja; no borra
  identidad, no sustituye miembros ni se revierte por el flujo normal.
- Reabrir una versión oficial conserva fuente y snapshots. Rectificar después
  requiere nueva versión; no sobrescribir la anterior.
- `league-source-v1` y `cup-source-v1` siguen siendo los formatos ejecutables.
  B2.a conserva `withdrawals_require_v2` hasta implementación y validación
  independiente de B3. Crear tablas o clasificar no levanta ese guard.
- B2.b es puro y siempre declara `original_cohort_unproven`. Comprueba el round
  robin contra S observado, sin demostrar cohorte original. No tiene loader ni
  acredita procedencia mediante fechas o ausencia de fixtures.
- `GenerateLeagueScheduleService` usa una transacción por campeonato, bloquea
  Championship y categorías ordenadas y reemplaza estructura aparentemente
  intacta. Rechaza oficiales históricos, evidencia de retirada, estados o
  campos de resultado, reportes y reprogramaciones. No hay manifests ni journal
  de revisiones. `MatchResultService::updateFromAdmin` puede devolver un
  validado a `scheduled` limpiando sus campos: el estado vivo puede perder la
  prueba anterior si no queda otra evidencia. c1 identifica el hueco.
- `category_official_league_rows` guarda ranking e identidad;
  `category_official_result_match_snapshots` exige tanteos no nulos. Sirve para
  resultados genuinos, no para cancelaciones con scores inventados.

El mínimo de tres de la readiness vigente y la comprobación descriptiva de
elegibles en B2.b no son E1–E6. Tampoco lo es la compatibilidad con autoría
legacy anulable. c1 no cambia esos contratos ni las fórmulas deportivas.

## E1–E6: recomendaciones pendientes de aprobación explícita

E1–E5 conservan la numeración y significado de la revisión independiente de
arquitectura B2.c. E6 se añade al incorporar sus correcciones. **Ninguna fila
es una regla deportiva aprobada ni una ampliación implícita de ADR-062.**

| ID | Decisión de producto pendiente | Recomendación | Gate futuro |
| --- | --- | --- | --- |
| E1 — Oficialización de calendarios legacy adoptados | Si v2 puede oficializar un calendario sustentado en adopción auditada, en lugar de generación instrumentada. | Sólo después de que G0.4 defina y apruebe un procedimiento auditable de adopción. | Producto aprueba E1 y el procedimiento G0.4; B3 no acepta adopción por mera existencia de un manifest. |
| E2 — Retiradas anteriores al calendario en categorías legacy | Si una retirada observada sin fixtures, pero sin procedencia fiable, puede admitir v2. | Fallar cerrado hasta disponer de evidencia suficiente. | Aprobación de producto; ausencia de fixtures, fechas o adopción posterior no suplen evidencia perdida. |
| E3 — Regeneración después de revisiones de resultado | Si puede regenerarse un campeonato cuando algún partido afectado tiene historia de revisiones, incluso un validado devuelto a programado. | Prohibir regeneración por defecto, conservando las correcciones administrativas auditadas. | Aprobación de producto y protección B2.c2b antes de aceptar como seguro el writer instrumentado. Corregir no permite borrar. |
| E4 — Altas después de generar el calendario | Si se permiten nuevas entradas aprobadas después de generar. | Mantener por ahora el comportamiento de inscripción; bloquear oficialización si un elegible falta en la cohorte acreditada. | Aprobación de producto; c1 no cierra inscripciones ni modifica sus writers. |
| E5 — Identidad histórica de retirados | Cómo representar a los retirados en evidencia oficial y presentación pública. | Preservar identidad histórica mínima y reglas existentes de anonimización, sin inventar posiciones clasificatorias. | Aprobación de producto; B3/G0.4 delimitan consumo oficial y presentación. Sin acción nueva de anonimización. |
| E6 — Borrado de categorías, campeonatos y temporadas con manifests o revisiones de resultado | Qué borrados admitir cuando existe evidencia de procedencia o revisiones, distinguiendo estructura vacía de historia competitiva protegida. | Preservar el borrado de categorías sin historia competitiva e impedir que operaciones administrativas ordinarias destruyan historia deportiva protegida. | Aprobación explícita de E6 antes de autorizar B2.c2 y antes de elegir acciones FK de borrado; comprobar sus efectos sobre las rutas reales del dominio. |

Hasta resolver cada gate no hay fallback permisivo. Guardar evidencia no la
convierte en admisible para oficializar. Aprobar c1 no aprueba E1–E6; autorizar
c2 requiere primero E6, sin aprobar por ello las demás políticas.

### E6: conflicto de conservación y borrado, sin decisión de FK

ADR-062 mantiene hoy las cascadas de categoría/entrada/partido y sus límites;
G0.1 no cambió el borrado de categoría ni ancestros. El historial oficial tiene
además sus protecciones propias. Una FK nueva `RESTRICT` podría impedir que
esas cascadas destruyan manifests o revisiones, pero aplicada indiscriminadamente
a genesis también podría hacer permanente una categoría realmente vacía.
Conservar la historia competitiva efectiva no equivale a retener para siempre
toda estructura creada por error.

El principio provisional de E6 es una **recomendación no aprobada**. Requiere
definir qué constituye historia protegida y verificar borrado directo de
categoría y borrado transitivo por campeonato/temporada, con y sin genesis,
manifests, resultados, revisiones y oficiales. Revisar los guards y las rutas
reales de `OfficialResultProtectedDeletionService` y las cascadas de dominio,
no sólo borrados SQL aislados. Ni el nombre de un registro de procedencia ni
su ausencia sustituyen esa evaluación.

No se elige ahora `RESTRICT`, `CASCADE`, `SET NULL` ni otra acción final para
las FK nuevas. Deben derivarse de E6 expresamente aprobada y de sus efectos
verificados, sin una compensación que borre evidencia protegida para superar
un guard. Las tablas siguientes son propuestas estructurales, **no DDL
aprobado**. Este contrato no modifica las reglas vigentes de ADR-062.

## Genesis, generaciones y límites de procedencia

La genesis instrumentada `empty_instrumented` debe insertarse en la **misma
transacción que crea la categoría**: categoría y genesis se confirman juntas
o no existe ninguna. No se difiere a un observer posterior al commit, job ni
primera generación. Una vez creada, las operaciones usan el mutex de categoría.
Antes de c3 debe existir un inventario de **todas las rutas operacionales de
alta**: servicio/controlador, comandos, jobs, importaciones y cualquier seeder
usado operacionalmente. El inventario debe verificar cobertura real, no dar
por cubierto un writer porque otro use `CategoryMutationService`.

Rollback y reintento de la transacción completa deben conservar esa atomicidad,
sin genesis huérfana, categorías sin genesis o duplicados. Las colisiones y
reintentos no permiten completar a posteriori una categoría histórica como si
se hubiera observado desde creación. La unicidad es por categoría; sólo hay
una frontera inicial, inmutable.

Una categoría preexistente **no recibe genesis instrumentada retrospectiva**,
aunque esté vacía. Si necesita frontera legacy, sólo el writer explícito de
frontera de c3 podrá registrar `legacy_boundary` bajo lock, en la misma
transacción de la operación instrumentada que la establece. Debe declarar
origen `legacy_observation`, instante actual, writer/actor conocido, alcance y
estado realmente observado; no atribuirse su creación ni ausencia de historia.
El alta nueva declara origen `category_creation`. C2 no crea fronteras ni las
rellena mediante migración. Una frontera existente se valida y conserva; no
se transforma en instrumentada. G0.4 conserva la adopción legacy auditada,
distinta de registrar esta observación limitada y sujeta a E1/E2.
Preview no crea esa frontera; si una operación requiere establecerla, debe
hacerse explícitamente antes de aceptar una preview v3 que dependa de ella.
Confirmar no puede crear una frontera para validar una propuesta que observó
su ausencia: debe rechazarla y requerir nueva preview tras el establecimiento
autorizado, sin inventar continuidad.

Genesis es una frontera de procedencia de aplicación, no un número de
generación ni prueba criptográfica contra SQL directo o writers sin
instrumentar. SHA-256 contrasta bytes con un digest retenido; no autentica
frente a quien pueda modificar ambos. UUID, timestamp y comentario de tabla
tampoco prueban historia. La garantía requiere cobertura de todos los writers
desde la frontera declarada.

Una generación instrumentada posterior en una categoría legacy acredita ese
nuevo lote, sin convertir en conocido el pasado anterior a la frontera.

Cada calendario acreditado añade un manifest inmutable con secuencia positiva
contigua por categoría. Genesis sin manifest significa cero generaciones
acreditadas, **no** ausencia histórica probada en legacy. Regenerar añade
secuencia; nunca actualiza/elimina manifests anteriores. El manifest conserva
por valor cohorte, identidad deportiva, rondas y fixtures, incluso si más tarde
se sustituye estructura programada sin historia. No se reutilizan sus IDs.

La generación instrumentada por campeonato tiene un único `generation_run_id`
UUID canónico común a los manifests de todas las categorías afectadas. Plan,
fixtures y manifests se confirman en la misma transacción; cualquier fallo
revierte el lote completo. No hay commits por categoría. La secuencia por
categoría es independiente de la versión oficial. El UUID correlaciona el
lote, pero SQL no garantiza por su presencia la completitud ni atomicidad.
El payload declara la lista ordenada de categorías afectadas, común al lote;
la aplicación contrasta esa lista con las categorías bloqueadas y los manifests
insertados antes del commit.

### Tipos de procedencia explícitos

| `provenance_type` propuesto | Qué acredita | Qué no acredita |
| --- | --- | --- |
| `instrumented_generation` | El writer instrumentado produjo esa cohorte y fixtures bajo genesis, locks y transacción comunes. | Generaciones anteriores a genesis, juego efectivo o inmunidad a SQL externo. |
| `audited_legacy_adoption` | Un procedimiento auditado certificó un estado observado concreto y su alcance al adoptar. | No prueba necesariamente el calendario original, participantes desaparecidos, generaciones borradas ni cronología anterior. No equivale al tipo instrumentado. |

Adoptar conserva instante real de observación, actor, procedimiento versionado,
alcance y evidencias disponibles, sin retrofechar la generación. Su
`generation_run_id` identifica el lote de adopción, no un run histórico
desconocido. Firmar no sanea inconsistencias. Cambiar lo observado requiere
otro registro, sin editar el anterior ni convertirlo en instrumentado. E1
decide si alguna adopción admite v2; G0.4 conserva el procedimiento operacional.

No se pueden reconstruir pruebas no guardadas. Calendario completo actual,
resultado vigente, declaración administrativa o retirada sin cruces no
recuperan automáticamente cohorte original, resultados sustituidos ni orden
de hechos perdido. Esa limitación permanece después de adoptar.

## Observación separada de retirada

Las dos tablas de retirada de ADR-062 permanecen intactas. Una tabla nueva
guarda la relación observada entre retirada y procedencia. La confirmación
instrumentada inserta esa observación en la misma transacción que estado,
retirada y evidencia de partidos.

| `generation_context` propuesto | Relación persistida | Validación de aplicación |
| --- | --- | --- |
| `before_first_generation` | Genesis y ningún manifest asociado. | Genesis `empty_instrumented`, cobertura desde creación y ninguna generación acreditada bajo lock. La generación posterior conserva fuera de su cohorte esa retirada previa. |
| `manifested_generation` | Genesis y manifest específico vigente al confirmar. | Misma categoría y cohorte; conserva el tipo del manifest. Una adopción no prueba el pasado anterior a su observación. |
| `legacy_unproven` | Genesis legacy, sin asociación cronológica afirmada. | Falta prueba suficiente del momento respecto del calendario; permanece no acreditada, sujeta a E2. |

Una retirada existente sin observación no se clasifica como anterior al
calendario. La migración no la rellena. Una futura auditoría sólo registra una
observación actual explícitamente legacy; no inventa el contexto original.
La observación es única e inmutable por retirada, sin redirigirla a otra
generación. Acreditaciones suplementarias necesitarían otro contrato
append-only, fuera de c1.

Si ambos lados se retiran, se mantiene la retirada causal que canceló el
partido y su observación/manifest. No se reasigna al último retirado. El orden
serializado y la evidencia causal acreditan los hechos cubiertos por writers,
no cronología legacy inferida de timestamps. `confirmed_digest` de preview no
sustituye manifest ni prueba ese pasado.

### B2.c3 — contrato de preview/confirmación de retirada v3

Estos cambios pertenecen a los **writers de c3**, no al loader de c4. El
contrato vigente calcula el digest con `version: 2`; c1 no lo modifica.
Aceptación futura obligatoria:

1. Declarar proyecciones explícitas de columnas para **cada** consulta del
   snapshot de retirada y procedencia, con tipos, nulos y orden deterministas.
   Sin `SELECT *` ni columnas incidentales que cambien el digest al ampliar una
   tabla. No omitir fuentes que hoy sostienen un bloqueo; probar las consultas
   reales y su normalización PDO antes de construir el snapshot.
2. Publicar contrato de preview **v3**, con versión explícita y canonicalización
   documentada. Incluir estado observado de procedencia: genesis/tipo de
   frontera o ausencia explícita, generación manifestada o contexto desconocido,
   `manifest_id`, `generation_sequence`, `generation_run_id`, tipo de procedencia
   y digest del manifest cuando existan. Incorporarlos a la huella v3 junto
   con el estado/decisión de retirada; un nulo no acredita retirada previa.
3. Preview sigue siendo lectura, sin crear genesis, adopción u observaciones.
   Confirmar una retirada nueva exige releer estado actual bajo locks y
   contrastar **exactamente** versión, procedencia, identidad/digest de generación,
   huella completa y conjuntos propuestos. Cambios de generación, contexto o
   estado entre preview y confirmación invalidan la propuesta. No confiar en
   un precheck ni en el snapshot previo del llamador.
4. Estado, retirada, evidencia de partidos, observación y revisiones de resultado
   que correspondan se escriben atómicamente, con los guards de c2b/c3. Mantener
   las declaraciones colectivas y verificación especial existentes; v3 no
   suple la evidencia causal ni elimina bloqueos deportivos/administrativos.
5. Conservar intactas las retiradas existentes y su `confirmed_digest`: son la
   huella original de su decisión, **no** un digest de generación ni de v3.
   No recalcularlos, cambiar su significado o rellenar procedencia retroactiva.
   Para una retirada nueva v3, el mismo campo guarda la huella de esa
   confirmación v3; su versión y contexto deben quedar identificables en la
   observación nueva, según el formato aprobado para c3.
6. Reintentos exactos de retiradas ya confirmadas siguen contrastándose con la
   decisión original y su evidencia, incluida la hora original para verificar
   propuestas pasadas/sin fecha. Un retry legacy no requiere una observación que
   nunca existió ni se recalcula contra el estado posterior a la retirada.
   Actor, motivo, miembro, digest, conjuntos o acreditaciones divergentes
   fallan cerrado. Un retry exacto no duplica retirada, observación o revisión.
   El dispatch de versión se define explícitamente sin inferirla del SHA-256;
   la ausencia legacy de observación no se confunde con una v3 parcial corrupta.
7. Una preview v2 pendiente no autoriza una **nueva** retirada v3 omitiendo
   procedencia: requiere volver a previsualizar. Ese rechazo no debe romper
   los reintentos exactos de retiradas v2 ya confirmadas. Probar ambas rutas.

## Revisiones append-only de resultado — dependencia B2.c2b

Se propone un journal independiente del estado vivo y versiones oficiales.
Cada cambio de estado o campos deportivos/autoría del resultado registra bajo
lock de categoría y partido una revisión con antes/después, secuencia,
operación, actor conocido, motivo cuando proceda y contexto de procedencia.
Incluye validación, coincidencia/discrepancia de reportes, resolución,
rectificación, vuelta a programado y anulación legacy explícita. Reprogramar
sin alterar resultado no inventa una revisión.

Revisión y cambio vivo son atómicos. La primera captura legacy declara su
estado previo **observado ahora**, sin reconstruir revisiones desconocidas.
Una captura baseline sin cambio se distingue de un evento de mutación. Puede
guardar contexto aún no manifestado: c2b precede a la instrumentación y no
necesita fingir genesis o manifest para preservar un resultado preexistente.

Corregir sigue siendo posible con nueva revisión y guards vigentes de oficial
y retirada. No modifica revisiones ni versiones oficiales anteriores. Reabrir
tampoco elimina esa historia. La recomendación E3 exige comprobar revisiones
de **todos los partidos de todas las categorías afectadas** antes de regenerar,
aunque hoy estén `scheduled` sin tanteos, actores, reportes o snapshots. No
basta el estado vivo ni la última revisión. No se propone un bypass.

**B2.c2b es dependencia obligatoria antes de aceptar B2.c3 como seguro** y
necesita autorización propia. Auditará todos los writers de resultado y
borrado, incluidos `MatchResultService`, `MatchResultReportService`,
`CategoryEntryWithdrawalService`, administración, generación y cascadas de
ancestros. E3 sigue pendiente; documentarla no implementa su recomendación.

## Estructuras propuestas por bloque — sin DDL aprobado en c1

Las estructuras siguientes separan **c2 (sólo procedencia)**, **c2b (revisiones)**
y **c5 (evidencia oficial v2)**. No son definiciones SQL aprobadas. Cada bloque
requiere revisión de su DDL y autorización propia; c5 además requiere formato
y decisiones de producto relevantes aprobados antes de su persistencia.
Ninguna tabla oficial v2 ni de revisiones pertenece a c2.

IDs positivos; secuencias `UNSIGNED` con
`CHECK > 0`; UUID `CHAR(36)` canónico; hashes `CHAR(64)` hexadecimales minúsculos
con comparación binaria. Observaciones con timestamps UTC explícitos, sin
reinterpretar `scheduled_date` civil Europe/Madrid.

| Bloque | Tabla nueva propuesta | Columnas/claves mínimas | Restricciones propuestas; acciones de borrado pendientes de E6 |
| --- | --- | --- | --- |
| B2.c2 | `league_category_geneses` | `id`, `category_id`, `boundary_kind`, `recorded_at`, `writer_version`, actor conocido opcional, `genesis_payload`, `genesis_digest`. | `UNIQUE(category_id)`; relación FK a categoría; sólo las dos fronteras declaradas. Sin `updated_at` mutable. |
| B2.c2 | `league_generation_manifests` | `id`, `category_id`, `genesis_id`, `generation_sequence`, `generation_run_id`, `provenance_type`, `recorded_at`, actor conocido opcional, `manifest_payload`, `manifest_digest`. | `UNIQUE(category_id, generation_sequence)` y `UNIQUE(category_id, generation_run_id)`; FK genesis/categoría compuesta; índice por run. |
| B2.c2 | `category_entry_withdrawal_observations` | `id`, `category_id`, `genesis_id`, `withdrawal_id`, `generation_context`, `manifest_id` nullable, `observed_at`, versión de confirmación cuando proceda, payload y digest de observación. | `UNIQUE(withdrawal_id)`; relaciones FK retirada/genesis/categoría y manifest/categoría compuesta. CHECK exige manifest sólo en `manifested_generation`; otros contextos exigen `NULL`. |
| B2.c2b | `game_match_result_revisions` | `id`, `category_id`, `game_match_id`, `revision_sequence`, `event_kind`, `manifest_id` nullable, contexto manifestado o `legacy_unproven`, `recorded_at`, actor conocido opcional, motivo, payload antes/después y digest. | `UNIQUE(game_match_id, revision_sequence)`; relaciones FK categoría/partido y manifest/categoría compuesta cuando exista. Índice categoría/partido para guard de regeneración. Resetear/cancelar no elimina evidencia. |
| B2.c5 | `category_official_result_sources` | `id`, `official_result_id`, `source_schema`, `canonical_payload`, `payload_digest`. | `UNIQUE(official_result_id)`; relación FK a resultado; inicialmente sólo `league-source-v2`. Una fila por versión v2, cero por v1 histórica. Digest igual a `category_official_results.source_digest`. |
| B2.c5 | `category_official_result_participants` | `id`, `official_result_id`, `source_entry_id`, `entry_type`, `source_player_id`/`source_team_id`, composición/roles históricos, pertenencia a cohorte, elegibilidad, referencias escalares de retirada/observación y proyecciones mínimas de identidad. | `UNIQUE(official_result_id, source_entry_id)`; relación FK a resultado; CHECK jugador/equipo exclusivo. Sin fila de ranking ni posición obligatoria para retirados. IDs históricos sin dependencia destructiva a identidad viva. |

Las FK compuestas necesitan claves candidatas explícitas en sus padres, por
ejemplo `(id, category_id)` en genesis/manifest. La correspondencia retirada →
entrada → categoría y partido → ronda → categoría requiere validación de
aplicación cuando el esquema vivo no ofrece clave compuesta. No se promete
una FK sobre propiedades que sólo existen dentro del JSON.

Payloads nuevos: texto UTF-8 con comparación binaria, sin normalizar bytes en
almacenamiento y con `CHECK JSON_VALID` explícito, incluido el payload canónico
guardado como texto. No basta confiar en el alias JSON. Forma, semántica y
canonicalización corresponden a aplicación. Los `source_*`, composición,
lados, tanteos y actores históricos se guardan por valor; una FK viva no los
sustituye. Actores operacionales conocidos requieren una política explícita de
conservación; no se elige su acción FK ahora ni se permite perder autoría
histórica por una mutación silenciosa. Nulos declaran sistema/autoría desconocida,
sin inventar administrador. Cada bloque cierra esa política para sus tablas,
con las acciones de borrado sujetas a E6.

El `RESTRICT` inicialmente propuesto es una opción a evaluar bajo E6, no una
acción FK decidida. Se revisarán conjuntamente constraints y guards de
categoría, partido, retirada, versión oficial, ancestros y actores para proteger
historia efectiva sin impedir innecesariamente el borrado de categorías vacías.
ADR-062/G0.1 mantienen hoy sus cascadas y límites. Esta propuesta preferentemente
CREATE-only no modifica por sí misma las FK históricas ni aprueba su sustitución.

### Contenido mínimo de los payloads probatorios propuestos

- Genesis: esquema propio, categoría/campeonato/modalidad observados, tipo de
  frontera, versión del writer y alcance de la observación inicial. Distinguir
  «vacío observado» de «nuevo cubierto desde creación» sin una fecha inventada.
- Manifest: esquema propio, identidad de genesis/categoría/campeonato,
  secuencia/run/tipo de procedencia, categorías afectadas, versión del generador
  o procedimiento de adopción, cohorte ordenada por ID y su identidad
  jugador/equipo con miembros y roles, rondas con ID/orden/type/phase/stage y
  fixtures con ID/ronda/lados.
  La adopción conserva además el estado deportivo observado, sin llamarlo
  estado original. El manifest no es una FK a una estructura viva mutable.
- Observación de retirada: esquema propio, retirada/entrada/categoría, contexto,
  genesis y manifest/digest cuando proceda, y referencias causales a la evidencia
  de partidos. La ausencia de manifest es explícita y no significa pre-calendario.
- Revisión: esquema propio, partido/categoría/lados, secuencia/contexto,
  operación y antes/después de `status`, `home_score`, `away_score`,
  `winner_entry_id`, `submitted_by` y `validated_by`, con nulos explícitos.
  `event_kind` discrimina baseline observado y mutación; no confunde ausencia
  de estado anterior conocido con resultado vacío demostrado.

Cada payload tiene una canonicalización y digest propios, verificados al
escribir/leer. Metadatos operacionales como actor registrador, motivo libre y
fecha de observación permanecen en columnas de auditoría fuera del payload
deportivo; no se inventan para completar legacy. No se incluyen nombres de
presentación en esos payloads deportivos. El formato exacto y sus vectores se
cierran en los bloques propietarios, sin alterar la canonicalización v1.

## Fuente oficial v2 y proyecciones relacionales

La versión conserva raíz `category_official_results`, numeración y slot
vigente. Una única fila de fuente guarda los **bytes canónicos inmutables**
de `league-source-v2`; el digest raíz es SHA-256 de esos mismos bytes. No hay
payload distinto por participante ni otro documento editable. Los hijos son
proyecciones deportivas comprobables de la misma fuente, insertadas
atómicamente. Sus campos de identidad de presentación se validan separadamente
contra la resolución histórica de identidad de esa operación; no se afirma
que nombres excluidos del digest estén protegidos por él.

- **S**: participantes encontrados en fixtures observados, como en B2.b.
- **A**: cohorte acreditada por el manifest seleccionado, con su tipo de
  procedencia. Se contrasta S contra A; S no define A por conveniencia. Una
  adopción acredita sólo el alcance que declara.
- **E**: entradas competitivamente elegibles según estado, identidad y retirada.
  Un elegible ajeno a A bloquea: no se omite ni se añade al manifest anterior.
- **P**: participantes a conservar en la versión: A más las retiradas anteriores
  a la generación debidamente acreditadas, aunque no tengan fixtures. No trata
  como hechos probados las retiradas legacy de contexto desconocido.

La fuente congelará esquema/parte, categoría/modalidad, reglas deportivas
versionadas, genesis y manifest con sus tipos/digests, A/E/P, identidades
deportivas y composición/roles, retiradas y observaciones causales, desenlace
por fixture, revisiones fuente pertinentes y clasificación. Incluye **por
valor** lo necesario para verificar sin consultar estado vivo: IDs o hashes de
otros documentos solos no bastan. La presentación de identidad se congela
aparte del cálculo deportivo, como en ADR-050; la proyección pública se
resuelve a `officialized_at`.

B2.c5 fijará, tras aprobar formato y decisiones de producto relevantes y antes
de su persistencia, las claves y orden de listas (IDs, secuencias, posiciones),
tipos escalares, nulos y codificación. El digest
deportivo excluye programación, nombres de presentación, notas privadas,
motivos libres, actor de oficialización y timestamps operacionales. Incluye
referencias/hechos de procedencia, revisiones y causalidad necesarios para no
sustituir una fuente por otra. Los metadatos excluidos conservan su evidencia
de auditoría propia; no pasan a ser públicos. Cambiar después el formato exige
otro esquema, nunca reinterpretar bytes v2 emitidos.
La reconstrucción histórica independiente, igualdad de agregados y verificación
de compatibilidad de ese formato y sus vectores corresponden a B2.c6.

| Persistencia de la versión | Contenido obligatorio |
| --- | --- |
| Fuente canónica única | Toda la evidencia deportiva/causal admitida, incluidas cancelaciones `not_played` y `legacy_annulled`, valores previos reales y referencias. No inventa un resultado actual. |
| Participantes relacionales | Exactamente P; elegibilidad/pertenencia explícitas, identidad histórica mínima y proyección pública según E5 cuando se apruebe. Retirados conservados sin fila clasificatoria. |
| `category_official_league_rows` existente | Exactamente E, posiciones contiguas y estadísticas sólo de `genuine_eligible`. Sin posición ficticia ni fila a cero para representar un retirado. |
| `category_official_result_match_snapshots` existente | **Todos** los resultados genuinos validados: `genuine_eligible` y `genuine_withdrawn`, con tanteos reales, lados y ganador, aunque no cuenten en standings competitivos. |

Cada lado del snapshot debe tener evidencia de participante, sin exigir fila
de ranking. Cancelaciones no generan snapshots 0-0/10-0 ni convierten tanteos
previos de una anulación legacy en resultado genuino. Se conservan en payload
y evidencia tipada ADR-062. Un 10-0 genuino sí tiene snapshot. Pendientes,
ambiguos, inconsistencias y procedencia no admitida bloquean la aceptación.

## Compatibilidad v1 y reparto de integridad

`league-source-v1` se conserva **byte por byte**: serializer, orden,
canonicalización, reglas, digest y vector fijo
`backend/tests/Fixtures/official-results/league-source-v1.json`. No cambia la
semántica de filas/snapshots históricos ni se añade evidencia retrospectiva.
Cero backfill oficial, conversiones v1→v2 o recálculo de digests/identidad
histórica. `cup-source-v1` permanece fuera del cambio.

La fuente discrimina v2 sin columna nueva en la raíz: una versión v2 tiene
exactamente una fuente y sus participantes; v1 histórica no tiene ninguna.
B3 debe garantizar creación atómica y dispatch por esquema. Una fuente ausente,
incompleta o corrupta en una operación esperada como v2 es error, sin fallback
v1 después de capturarlo. La ausencia sola no detecta el borrado arbitrario de
todos los hijos v2: lo previenen los guards de inmutabilidad, con SQL
privilegiado fuera de esa garantía. Los lectores v1 existentes no verifican
automáticamente este nuevo contrato.

| Responsabilidad | SQL MariaDB 11.4 propuesto | Aplicación y aceptación futura |
| --- | --- | --- |
| Forma local | PK, UNIQUE, FK con acciones de borrado por aprobar bajo E6, NOT NULL, CHECK de discriminantes/nulos, hashes, secuencias positivas y JSON válido sintácticamente. | DTO estricto, claves completas, tipos PDO normalizados explícitamente, esquema JSON cerrado y semántica. `JSON_VALID` no valida deporte. |
| Procedencia y cronología | Referencias y ausencia de duplicados. | Mutex, secuencias contiguas, lote completo, relación genesis/manifest/retirada, causalidad y límites legacy. Ningún CHECK prueba el pasado. |
| Identidad histórica | Exclusividad jugador/equipo escalar y unicidad por versión. | Congelar y validar composición/roles, identidad mínima y proyección pública vigente. No recalcular desde jugadores vivos. |
| Fuente y digest | Formato de hash y unicidad de fuente. | Canonicalizar, contrastar bytes y SHA-256, comparar digest de raíz y verificar proyecciones, cantidades y conjuntos antes del commit y en verificación histórica. Una FK no prueba igualdad con JSON. |
| Borrados | Acciones de las FK nuevas pendientes de E6 y de verificar efectos en las rutas reales. Un `source_*` sin FK no protege su fuente viva. | Aplicar E6 sólo tras aprobación: revisar guards de actores, identidad y ancestros; conservar borrado sin historia competitiva y proteger historia deportiva sin borrar evidencia para superar un guard. |
| Append-only e inmutabilidad | UNIQUE no impide UPDATE/DELETE; no se presuponen triggers ni permisos SQL nuevos. | Repositorios sin setters/borrados, guards, revisión de todos los writers y validación integral. Reabrir sólo cambia el lifecycle permitido de raíz; fuente, participantes, filas y snapshots siguen inmutables. |

Una política futura de anonimización no concede permiso general para
reescribir evidencia. Conserva la separación entre fuente deportiva y
proyección pública, con aprobación y auditoría propias; c1 no implementa una
acción de anonimización.

## Transacciones, locks y versiones mixtas

Category es el primer **mutex de competición** de ADR-049; después oficiales
Liga/Copa vigentes, rondas/partidos, entradas/equipos/miembros y evidencia
asociada, con IDs ascendentes. Genesis/manifests/observaciones/revisiones se
leen/escriben bajo ese mutex. No se adquiere otra categoría siguiendo una
referencia discordante. Identidad/actor se bloquean después de las fuentes
deportivas. El orden dentro de evidencia será común a writers/loader; no se
introduce un lock inverso desde un hijo.

Se conserva el prefijo de ancestros cuando procede: generar ya bloquea
Championship antes de **todas** sus categorías ordenadas; borrar ancestros
usa el prefijo Season/Championship. «Category-first» no permite invertir ese
orden ni tomar Championship después de hijos. Planificar mantiene Venue tras
los locks de competición y no adquiere locks deportivos nuevos después.

Raíz: READ COMMITTED antes de BEGIN, sin cambiar el default de sesión;
lecturas actuales bajo locks, sin reutilizar una lectura consistente anterior
al mutex como autoridad. El loader debe entregar **todas** las rondas de
categoría, incluidas vacías/ambiguas, antes de excluir Copa reconocida. Se
conserva el criterio obligatorio B2.b/M-2 de `01-domain.md`: probar consulta
real, no sólo arrays ni eager-loading filtrado que oculte rondas inválidas.

Una transacción externa conserva su aislamiento, sin SET ni reintento interno.
Ante 1213/1205 se exige rollback completo explícito y fatal de invalidación de
la unidad externa, según G0.2c/B2.a. El llamador aborta y propaga, sin convertir
el fatal en recuperable ni continuar escribiendo. En raíz se conserva el mapeo
de conflicto de cada servicio; otros SQL no se ocultan. Savepoints no bastan;
ignorar el fatal permite autocommit posterior. El SET previo a BEGIN no cubre
reconexión intermedia ni promete independencia universal entre categorías.

Una migración aditiva no hace seguro un rollout mixto: binarios antiguos
pueden generar sin manifest, retirar sin observación, corregir sin revisión o
leer v2 suponiendo que todos sus snapshots cuentan en standings. Antes de
iniciar genesis utilizable se deben cubrir web, workers, CLI, scripts y todos
los writers administrativos; drenar operaciones en curso y congelar escrituras
cuando no se garantice compatibilidad. Registrar la frontera después de ese
gate, sin cobertura retroactiva. Volver a un binario que no conserva evidencia
requiere mantener el freeze; no seguir escribiendo ni borrar tablas. El
runbook concreto se revisará con la implementación. c1 no autoriza despliegues.
Un binario anterior que cree una categoría sin genesis no puede recibir
después `empty_instrumented` como reparación: su continuidad no está acreditada
y sólo cabe la frontera legacy declarada. El gate de cobertura precede al alta
instrumentada; coexistir versiones no permite afirmar una continuidad falsa.

## B2.c2 — aceptación de migraciones futuras, aún no autorizadas

**Antes de autorizar c2:** cierre independiente de c1 tras la revisión final,
aprobación explícita de **E6**, revisión/aprobación de las definiciones DDL de
procedencia y de su plan de validación/recuperación, y autorización específica
del usuario para implementar el bloque. C1 no aprueba SQL final. La validación
real siguiente es aceptación de la futura implementación autorizada, no una
migración a ejecutar ahora ni permiso de despliegue.

1. Limitar c2 a `league_category_geneses`, `league_generation_manifests` y
   `category_entry_withdrawal_observations`. **Sin tabla de revisiones (c2b) ni
   tablas oficiales v2 (c5)**, writers, preview v3 o adopción. C2b tiene su propia
   persistencia y writer/guard; c5 sólo añade persistencia oficial tras aprobar
   su formato y decisiones de producto relevantes.
2. Validar DDL real en MariaDB **11.4**, no sólo compilar Blueprint o inspeccionar
   SQL generado. Comparar `SHOW CREATE TABLE` de cada tabla con las definiciones
   aprobadas: columnas, tipos/nulos, engine/collation, CHECK, índices, FK y sus
   acciones. Acreditar equivalencias de representación del servidor sin aceptar
   diferencias semánticas. Revisar las claves compuestas.
   Preferir sólo CREATE de tablas nuevas, con constraints y marcador
   de propiedad en CREATE. Si Laravel emite ALTER posterior, limitarlo a tablas
   nuevas de esa ejecución y documentar cada fallo parcial. ALTER de tablas
   existentes exige justificación y revisión aparte. Cerrar columnas,
   nulabilidad, actores y acciones de borrado conforme a E6 antes de aprobar DDL.
3. Tablas vacías, sin escribir dominio/oficiales ni genesis, adopciones u
   observaciones retroactivas. Comparar contenido/digests oficiales
   antes/después, no sólo conteos. Sin cambios v1, Copa ni guard B2.a.
   Verificar mediante las rutas reales de borrado que **tablas nuevas vacías**
   no alteran involuntariamente los flujos existentes de categoría/campeonato/
   temporada. La ausencia de filas no sustituye esa comprobación. La matriz
   con evidencia poblada corresponde también al bloque propietario c2b/c3/c5,
   conforme a E6, sin activar writers para aceptar el esquema vacío.
4. Evaluar explícitamente metadata locks al crear FK sobre tablas existentes:
   padres afectados, operaciones concurrentes, esperas y duración, límites de
   espera/aborto y procedimiento de intervención. No deducir que CREATE de una
   tabla hija vacía no bloquea a lectores/writers del padre. Ensayar en MariaDB
   aislada y revisar el riesgo operacional antes de cualquier ejecución remota.
5. Preflight fail-closed si existe **cualquiera** de los nombres de c2.
   Sin `IF NOT EXISTS` que adopte tablas parciales/ajenas ni ownership por nombre.
6. Asumir DDL no transaccional y commits implícitos. Cada ejecución usa marcador
   único dentro del CREATE, antes de fallos posteriores de índices/FK/CHECK.
   Compensación automática sólo sobre tablas **vacías** creadas por esa misma
   ejecución con marcador exacto, en orden inverso de dependencias. No elimina
   tablas preexistentes ni evidencia durable.
7. Simular fallo tras cada frontera DDL, colisión, fallo de limpieza e
   interrupción del proceso. Ante residuales: detenerse, inspeccionar esquema,
   filas, dependencias, marcador y registro de migraciones; recuperación manual
   expresamente autorizada. Sin rollback/fresh/drops indiscriminados ni marcar
   aplicada la migración sin verificarla.
8. `down()` rechaza la operación: **forward-only**, sin rollback destructivo ni
   borrado automático de evidencia. Corregir con migración forward revisada;
   restore sólo por decisión humana conforme a ADR-041.
9. Probar SQL directo en MariaDB aislada: hashes/JSON inválidos, nulos, contextos
   incompatibles, duplicados, referencias cruzadas y borrados por cascada.
   Separar rechazos SQL de los que sólo puede hacer el validador de aplicación.
10. No desplegar ni activar writers antes de las aprobaciones requeridas y de
   sus gates propios. Remotos: conservar preflight, backup/dump verificado y
   autorización manual ADR-041, independientes de autorizar la implementación;
   migración fuera del arranque. Preparar matriz de compatibilidad de binarios
   y freeze de writers antes de instrumentar.

Son criterios de revisión de B2.c2, **no autorización para iniciarlo**. Su
validación futura requerirá Docker/MariaDB. c1 sólo ejecuta consistencia
documental y `git diff --check`.

## Fronteras de implementación y exclusiones

Esta descomposición delimita bloques futuros; ninguno se inicia por cerrar c1.

| Bloque | Alcance reservado y dependencia | No concede |
| --- | --- | --- |
| B2.c1 | Arquitectura y contrato de producto. Verificación local; pendiente de cierre independiente final. | Código, migraciones, aprobación E1–E6 ni autorización c2. |
| B2.c2 | Esquema de persistencia de procedencia. Sólo las tres tablas de procedencia vacías; depende de E6 y DDL aprobados y autorización propia. | Persistencia de revisiones u oficial v2, writers, adopción o backfill. |
| B2.c2b | Persistencia append-only de revisiones de resultado, writer y protección de regeneración. Depende de c2 y políticas aplicables E3/E6; auditoría de todos los writers y borrados afectados. | Impedir correcciones auditadas, destruir historia o reconstruir revisiones perdidas. |
| B2.c3 | Writers de procedencia: genesis de categoría, generación de calendario, observaciones de retirada y preview de retirada v3. Depende de c2/c2b, inventario de altas y cobertura de writers; genesis atómica con alta. | Procedencia retroactiva, adopción operacional ni activación administrativa de retirada. |
| B2.c4 | Loader de snapshot bloqueado, validación de procedencia e integración del clasificador. Depende de c3; verifica todas las rondas, manifests, observaciones y revisiones, respetando E1/E2/E4. | Hacer consultar DB a B2.b puro, cambiar preview, omitir bloqueos o certificar historia legacy original. |
| B2.c5 | Esquema de persistencia oficial v2, payload canónico de fuente y evidencia relacional de participantes. Tras aprobar formato y decisiones de producto relevantes; depende de c4 y de su propia autorización DDL. | Adelantar tablas oficiales a c2, oficializar o levantar `withdrawals_require_v2`. |
| B2.c6 | Reconstrucción histórica, integridad del agregado y verificación de compatibilidad. Verifica c5 sin fuentes vivas, proyecciones/vectores y v1 byte por byte. | Reconstruir evidencia perdida, oficializar, exponer datos privados o aprobar producto. |
| B3 | Oficialización operacional de Liga compatible con retiradas. Depende de c6 y validación independiente/gates de producto; sólo entonces revisar guard B2.a. | Admitir adopción por mera existencia de manifest ni activar administrativamente G0.4. |
| B4 | Política de Copa. | Reinterpretar `cup-source-v1`, seeding o clasificación de Copa desde c1. |
| G0.4 | Activación administrativa de retirada y adopción legacy auditada. Incluye resolver solicitudes/reportes con auditoría y presentación Blade/React, tras aprobaciones aplicables. | Inventar prueba perdida, resultados o posiciones. |

B5 conserva el cierre integrado de G0.3. c1 no cambia endpoints, permisos, UI,
rankings vivos, desempates, mínimos, pesos, alineaciones ni sustituciones.
Autoría legacy y los LOW de B2.b siguen explícitos; el diseño de tablas no los
da por resueltos.

Las garantías forward-only, ausencia de backfill y recuperación segura del DDL
se aplican también a las migraciones **propias** de c2b/c5, sin incluir sus tablas
en c2 ni anticipar su aprobación. C5 exige primero formato y decisiones
relevantes explícitamente aprobados; c6 verifica después reconstrucción,
integridad histórica y compatibilidad de lo persistido.

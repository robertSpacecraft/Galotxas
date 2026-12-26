# Copa con retiradas — G0.3-B4

## Propósito y estado

Este documento es el contrato técnico de la Copa con retiradas. Define la
clasificación desde la Liga oficial, las renuncias previas al sorteo, la
evidencia del cuadro y las reglas aprobadas para las retiradas posteriores.
Las decisiones de producto se registran en
[07 · G0.3-B4](07-decisions.md#g03-b4--copa-con-retiradas).

| Sub-bloque | Estado |
| --- | --- |
| **B4.1** — fuente oficial, selección, renuncias y concurrencia | **Implementado y revisado localmente** (B4.1-REVIEW). Regresión global recuperada en [B3-REGRESSION-FIX](05-testing.md#b3-regression-fix--recuperación-de-la-regresión-global). |
| **B4.2** — retiradas de Copa tras el sorteo | Implementación local de persistencia, resolución, guardas y adaptador Blade. La [sección 5](#5-b42--retiradas-tras-el-sorteo) define sus entradas para B4.3. |
| **B4.3a y B4.3b** — evidencia, emisión y reapertura | Contrato canónico verificado y agregado oficial persistente. [Secciones 6](#6-b43--evidencia-cup-source-v2) y [7](#7-b43b--agregado-oficial-de-copa-v2). |
| **B4.3c** — activación operacional | Recorridos de Blade, API y React conectados. La aceptación local se registra en [validación](05-testing.md#g03-b43c--activación-operacional-de-copa-v2). |

Aceptada en staging, [nivel 3](05-testing.md#g05e--migración-y-aceptación-en-staging), el
2026-12-25 y desplegada en producción ese día, [nivel 4](05-testing.md#g05f--despliegue-y-cierre-en-producción).
E6 integrada está **VALIDATED** en el
[alcance acreditado](05-testing.md#alcance-de-e6-validated).

## 1. Principios

- Liga y Copa son competiciones independientes. La Copa consume una versión
  oficial verificada de Liga y nunca la modifica.
- La clasificación de Copa sale de la evidencia `league-source-v2` de la
  versión oficial vigente, no del ranking vivo.
- Se necesitan al menos cuatro participantes elegibles y disponibles. Los
  cuatro primeros disponibles por orden oficial son semifinalistas: 1 contra 4
  y 2 contra 3. No hay cuadros alternativos, finales directas ni plazas
  ficticias. Con dos o tres elegibles la Liga se oficializa, pero no hay Copa.
- Las renuncias y retiradas de Copa no alteran participación, partidos,
  revisiones, manifests, clasificación, versiones, participantes, digest ni
  snapshots de Liga. No reutilizan `CategoryEntryWithdrawalService`.
- Un resultado genuino, una resolución por retirada y una posición final son
  conceptos distintos. Una resolución por retirada nunca crea marcador,
  puntos, partidos jugados ni estadísticas.

## 2. Persistencia B4.1

Migración forward-only `2026_12_19_000000_create_cup_draw_evidence`, con el
patrón de `LeagueOfficialEvidenceMigration`: SQL literal con SHA-256,
artefactos efectivos de MariaDB 11.4, `GET_LOCK`, diario de ejecución, PDO
dedicado que rechaza staging y producción, comprobación del predecesor y
`down()` prohibido. No hay backfill. Las tablas nacen vacías.

| Tabla | Contenido | Garantías |
| --- | --- | --- |
| `cup_renunciations` | Una renuncia irrevocable por inscripción: versión oficial y digest de Liga observados, posición oficial, miembro afectado en parejas, autor y nombre congelado, motivo y digest confirmado. | `UNIQUE(category_entry_id)`, FK `RESTRICT` a categoría, inscripción y resultado oficial, `CHECK` de identificadores, digests y textos, triggers que rechazan `UPDATE` y `DELETE`. |
| `cup_draw_sources` | Cada cuadro de semifinales generado desde Liga oficial: secuencia por categoría, ronda de semifinales, versión de Liga, carga canónica `cup-draw-v1` y su SHA-256. | `UNIQUE(category_id, draw_sequence)`, `UNIQUE(semifinal_round_id)`, `CHECK payload_digest = SHA2(canonical_payload, 256)`, FK `RESTRICT`, triggers inmutables. |

`semifinal_round_id` no tiene FK: el cuadro intacto puede eliminarse por D09 y
la evidencia del sorteo permanece como historia. Los artefactos viven en
`backend/database/schema/cup-draw/`.

## 3. Lectura de la clasificación y carga `cup-draw-v1`

`CupQualificationReader` lee dentro de una raíz ya bloqueada:

1. Renuncias de la categoría, enumeradas y bloqueadas por `PRIMARY`, con
   comprobación de alcance de categoría e inscripción.
2. Resultado oficial vigente de Liga. Sin oficial: `league_not_official`. Sin
   fuente v2: `league_source_not_v2`. Verificación fallida:
   `league_source_unverifiable`.
3. Carga verificada por `VerifyLeagueOfficialResult`. Las coordenadas de la
   categoría y la identidad viva de cada elegible (estado aprobado, jugador o
   pareja y miembros) deben coincidir con la evidencia; si no,
   `league_source_live_mismatch`.

`CupDrawSourceV1` construye y verifica la carga canónica con claves cerradas:
categoría, versión de Liga (`official_result_id`, `version`, `source_schema`,
`source_digest`), clasificación completa, participantes elegibles, renuncias
ordenadas, selección recalculada, emparejamientos constantes, secuencia y los
dos partidos de semifinal. `verify` recalcula la selección desde la
clasificación y las renuncias y rechaza cualquier discrepancia.

### 3.1 Cuadro vigente y cuadros históricos

`CupDrawReader` es la única autoridad que distingue el cuadro vigente de los
históricos de una categoría. Se ejecuta bajo el mutex de la categoría y bloquea
las filas por `PRIMARY`. Para cada fila exige esquema, digest, carga canónica
verificable y columnas que repiten la carga: categoría, versión de Liga,
secuencia y ronda de semifinales. Las secuencias deben ser contiguas desde 1 y
crecer con el identificador.

Un cuadro está **vigente** exactamente cuando su ronda de semifinales existe.
Esa ronda debe ser la semifinal de Copa de la categoría y conservar los mismos
partidos y participantes congelados. Solo la última secuencia puede estar
vigente. Un cuadro cuya ronda ya no existe es **histórico**. Cualquier otra
combinación es ambigua: falla cerrada con `OfficialResultSourceIntegrityException`
y nunca se interpreta como historia. La guarda de reapertura de Liga y la
generación usan este lector. La nueva generación toma la secuencia siguiente y
no relee ni modifica bytes anteriores.

## 4. Operaciones B4.1

### 4.1 Generación desde Liga oficial

`GenerateCupService::generateSemifinalsFromOfficialLeague(Category, User)`
usa la raíz E6 (`CompetitionDestructiveTransaction`) mediante `mutate`: READ
COMMITTED antes de `BEGIN`, PDO fijado y rechazo de transacción ambiental. Orden
de locks: campeonato → categoría → oficiales vigentes → rondas y partidos →
inscripciones y equipos → evidencia (renuncias, cuadros) → sedes →
identidad. Reemplaza solo rondas de Copa intactas, inserta semifinales y la
fila `cup_draw_sources` en la misma unidad, la relee y la decodifica. No aplica
el veto `assertCupGenerationAllowed`, porque las renuncias y las retiradas de
Liga ya están resueltas por la clasificación oficial.

### 4.2 Renuncia previa al sorteo

`CupRenunciationService::preview` es de solo lectura y devuelve la selección
antes y después, la disponibilidad, los bloqueos y un digest del estado y de la
decisión. `confirm` exige motivo no vacío (máximo 2.000 caracteres), digest
vigente y administrador activo; inserta, relee y compara. Un reintento exacto
(mismo autor, motivo, miembro y digest) devuelve la fila original; cualquier
diferencia falla cerrada con `retry_mismatch`.

Bloqueos: incidencias de la fuente, categoría archivada, Copa oficial,
`cup_draw_constituted` (existe cualquier ronda de Copa), inscripción no
elegible, miembro ajeno a la pareja y renuncia ya registrada. En parejas, la
renuncia de un miembro retira a la pareja completa de la Copa. La renuncia
pertenece a la Copa de la categoría, sobrevive a la reapertura y
reoficialización de Liga y no puede revocarse en este bloque.

### 4.3 Protección de Liga e historia

- `ReopenLeagueResultService` rechaza la reapertura ordinaria
  (`league_reopen_cup_draw`) mientras exista un cuadro vivo registrado en
  `cup_draw_sources`. Antes de B4 no existía ninguna protección de este tipo,
  pese a que el contrato B4 la daba por existente. La guarda solo afecta a
  cuadros B4; una Copa v1 conserva su comportamiento.
- Eliminar una Copa intacta (D09) conserva la evidencia del sorteo, que pasa a
  histórica. Entonces la Liga puede reabrirse y reoficializarse. Una nueva
  generación usa la versión oficial vigente y la secuencia siguiente. Las
  renuncias anteriores siguen aplicándose a la nueva clasificación.
- La ruta Blade usa la generación acreditada. Los cuadros históricos v1
  conservan su recorrido de fases posteriores, consulta y resultados oficiales.
- El lector E6 añade `cup_renunciations` y `cup_draws` como razones protegidas
  de contenedor y valida su alcance. No protegen el reemplazo de Copa intacta.
- `CompetitiveHistoryDeletionGuard` impide borrar una inscripción con renuncia.

## 5. B4.2 — Retiradas tras el sorteo

Reglas aplicadas al cuadro acreditado

| Momento | Resolución |
| --- | --- |
| Semifinal pendiente | El rival pasa a la final por retirada, sin marcador. El retirado pierde el 3.º/4.º y conserva su participación. |
| Semifinal con resultado genuino validado | Se conserva; la retirada solo afecta a fases posteriores pendientes. |
| Reporte pendiente (`submitted`, `under_review`) | La confirmación espera a la validación o al rechazo del reporte por el recorrido ordinario. La retirada vuelve a evaluarse sobre el estado resultante. |
| Final | El rival es campeón y el retirado subcampeón por retirada. |
| Tercer puesto | El rival es 3.º y el retirado 4.º. |
| Segunda retirada en el mismo partido todavía abierto | Se registra el impedimento deportivo y se conserva la resolución previa. El enfrentamiento carece de ganador efectivo y bloquea la clasificación completa. |
| Participación ya completada | No cambia nada. |
| Parejas | Un miembro retirado retira a la pareja. |

Un resultado disputado y validado completa la fase del participante. Una
resolución por la primera retirada mantiene abierta una semifinal hasta que se
genere y conserve el cuadro posterior. En final y tercer puesto, la
oficialización será su frontera de cierre. Después de generar las rondas
posteriores, una retirada del ganador por incomparecencia del rival afecta
solo a la final pendiente. Si los dos semifinalistas que pierden por retirada
coinciden en el tercer puesto, ese partido nace con el impedimento y sin una
resolución individual previa.

### 5.1 Persistencia

La migración forward-only `2026_12_19_000001_create_cup_withdrawal_evidence`
reutiliza el procedimiento CREATE-only de B4.1. Las dos tablas nacen vacías,
usan InnoDB, claves foráneas `RESTRICT`, restricciones verificadas contra
`SHOW CREATE TABLE` y triggers de inmutabilidad. No hay backfill. Los
artefactos SQL viven en `backend/database/schema/cup-withdrawal/`.

| Tabla | Hecho registrado |
| --- | --- |
| `cup_withdrawals` | Una retirada por cuadro e inscripción. Conserva el miembro afectado, el partido que acredita su fase, la fase efectiva, autor y nombre congelado, motivo, fecha y digest de confirmación. Si las fases posteriores aún no existen, un resultado genuino de semifinal acredita si la retirada afecta a final o tercer puesto. |
| `cup_withdrawal_resolutions` | Un hecho `walkover` o `double_withdrawal` por partido, con las causas por ID y fecha de resolución. El impedimento puede seguir a un `walkover` previo sin sustituir sus bytes. Cuando el partido se materializa con los dos participantes ya retirados, se emite únicamente `double_withdrawal`. |

La categoría y la versión de Liga se obtienen del cuadro persistido. La
inscripción, los lados y la ronda de cada partido se contrastan con ese
cuadro y con las causas. Las resoluciones viven en su propio registro y
conservan íntegros los tanteos, autores y estados deportivos existentes.
Si una fase se genera con resolución conocida, se materializa el partido
con sus dos plazas y sin reserva ni horario. Las reservas existentes se
conservan. Las guardas
de resultado, reprogramación y DM-2 las tratan como historia protegida donde
corresponda.

### 5.2 Lectura y confirmación

`CupWithdrawalEvidenceReader` verifica el cuadro vigente mediante B4.1, la
clasificación de Liga enlazada, la composición viva y las revisiones
genuinas de los partidos. Rechaza discrepancias técnicas.
`CupSportingProgress` deriva el avance, la final, el tercer puesto, las
posiciones y los impedimentos a partir de resultados genuinos y causas
inmutables. `CupWithdrawalEvidenceWriter` inserta por anexión y relee las
filas dentro de la raíz que las crea.

`CupWithdrawalService::availability` y `preview` son de solo lectura.
`confirm` contrasta el digest con cuadros, partidos, reportes,
reprogramaciones, revisiones y hechos vigentes, después de bloquear.
Verifica el administrador activo y guarda los efectos en la misma raíz.
El reintento exacto devuelve la fila original. Los cambios en autor, motivo,
integrante o digest invalidan el reintento. La raíz E6 fija PDO, prepara READ COMMITTED
antes de BEGIN y valida la ausencia de transacción ambiental. El prefijo de
retirada es Categoría → oficiales → rondas y partidos → inscripciones y
composición → evidencia competitiva → identidad. La generación D10 conserva
su prefijo Campeonato → Categoría y toma las sedes antes de materializar el
cuadro posterior.

`GenerateCupService::generateFinalsFromAccreditedDraw` consume la misma
proyección. D10 reemplaza únicamente fases posteriores intactas. Una
resolución vigente protege su partido. D09 puede borrar un cuadro intacto
conservando su evidencia de sorteo, y se bloquea cuando la retirada ya
compromete historia. Un reporte, una corrección o una reprogramación que se
confirme primero obliga a previsualizar de nuevo. Tras la retirada, la
guarda común impide reescribir los partidos acreditados por esa decisión.

### 5.3 Administración y consumidores

`CategoryCupParticipationController`, el Form Request y las vistas Blade
gestionan consulta, motivo, selección de jugador o pareja, previsualización y
confirmación. Las rutas se sirven bajo los middleware ordinarios de
administración. Las vistas presentan irrevocabilidad, sustitución previa al
sorteo, independencia de Liga, partidos disputados, resoluciones y dobles
retiradas. Los rankings agregan marcadores genuinamente validados según sus
ámbitos. La clasificación de categoría usa Liga. Las posiciones de Copa
proceden de su proyección oficial.
[Validación B4.2](05-testing.md#g03-b42--retiradas-de-copa).

## 6. B4.3 — Evidencia `cup-source-v2`

El núcleo interno prepara y verifica un documento de cuatro posiciones bajo
los bloqueos de B4.2. Parte de `cup-draw-v1` y `league-source-v2`. La persistencia
del agregado oficial, sus guardas y la activación constituyen el siguiente
tramo de B4.3. Copa v1 conserva sus semifinales, final y campeón históricos.

### 6.1 Documento canónico

| Campo | Contenido y orden |
| --- | --- |
| `schema`, `competition_part`, `category` | `cup-source-v2`, `cup` y coordenadas históricas de categoría, campeonato, temporada y modalidad. El ordinal de la versión oficial pertenece a su futuro registro de lifecycle, fuera del formato. |
| `draw`, `league`, `selection` | ID, secuencia y SHA-256 del cuadro concreto. ID, ordinal, esquema y SHA-256 de la versión oficial de Liga. Cuatro semillas en orden de selección con ID de inscripción y posición original de Liga. El cuadro acredita los lados de las dos semifinales. |
| `renunciations`, `withdrawals`, `resolutions` | Listas de objetos `id, digest` en orden ascendente de ID numérico. Cada digest vincula la fila íntegra inmutable en B4.1 o B4.2. Las relaciones por ID recuperan inscripción, miembro, origen, fase, causas, momento y auditoría. |
| `fixtures` | Semifinal 1, semifinal 2, final y tercer puesto. Cada fixture contiene su fase, estado `game-match-result-state-v1` y referencias `id, digest` al prefijo de revisiones verificado, en orden de secuencia. Los reportes del estado conservan su orden ascendente por ID. |
| `positions` | Posiciones 1 a 4 en orden. Cada fila contiene la inscripción, el partido decisivo y su origen `played` o `walkover`, con IDs de retirada en orden numérico. `semifinal` registra el partido, el origen y las causas de la trayectoria que llevó a esa fase. |
| `identities` | Cuatro identidades en orden ascendente de ID de inscripción. Se congelan el modo de proyección, el nombre interno y el nombre público resueltos bajo los bloqueos de identidad. La identidad deportiva, incluidos pareja y roles, pertenece al cuadro verificado. |

El esquema admite claves cerradas, identificadores enteros positivos, tanteos
enteros no negativos o `null`, cadenas UTF-8 y digests hexadecimales ASCII en
minúsculas. Usa `ResultRevisionCanonicalJson` v1. Las claves de cada objeto se
ordenan con `SORT_STRING` y las listas conservan el orden descrito. La
codificación usa JSON compacto, `JSON_UNESCAPED_UNICODE` y
`JSON_UNESCAPED_SLASHES`, sin normalización Unicode, BOM, espacios añadidos ni
salto final. El digest es el SHA-256 hexadecimal de los bytes exactos. El
lector vuelve a codificar y exige igualdad byte a byte.

Una resolución deja `home_score`, `away_score` y `winner_entry_id` del estado
de partido en `null`. La posición resultante se acredita con los hechos
causales. Solo los partidos genuinos validados producen una proyección de
snapshot de resultado. Las posiciones y su trayectoria sirven para
reconstruir el orden de Copa. Los rankings siguen consumiendo los resultados
genuinos de sus respectivos ámbitos.

### 6.2 Preparación y reconstrucción

`LoadCupOfficialSourceV2` abre la raíz E6 con READ COMMITTED antes de BEGIN y
PDO fijado. Toma categoría, oficiales vigentes, estructura, inscripción y
composición antes de usar `CupWithdrawalEvidenceReader`. La disponibilidad
distingue cuadro ausente, archivo, oficial vigente, partido pendiente, reporte
pendiente, doble retirada y clasificación incompleta. Una incoherencia en
los hechos es un fallo de integridad. Una doble retirada en el tercer puesto
puede coexistir con la final resuelta y sigue impidiendo preparar el documento.

`PrepareCupOfficialEvidenceV2` toma los bloqueos de identidad y autorización
en esa raíz, acredita al actor, crea los snapshots, codifica el documento y
lo verifica antes de devolverlo a su llamador. El resultado es un candidato
interno en memoria. El autor y el instante de preparación quedan fuera del
documento y acompañan al candidato.

`VerifyCupOfficialSourceV2` comprueba digest y canonicalización. Lee el
cuadro y la fuente de Liga por ID y digest, contrasta sus coordenadas, derechos,
renuncias, clasificación y selección, y recompone las trayectorias con
`CupSportingProgress`. Comprueba los prefijos de revisiones contra el diario
inmutable, el estado observado y su identidad de partido, sin consultar
resultados, reportes, participantes ni ranking vivos. Para el archivo
administrativo, el diario puede consultar su propia evidencia inmutable.
La proyección compartida de B4.2 queda congelada para este formato, con un
tanteo ganador de 10 juegos en individuales y 12 en parejas, sin empate. Un cambio
reglamentario deberá seleccionar una proyección versionada distinta y
preservar esta. El resultado incluye participantes, posiciones y snapshots
derivados de los partidos genuinos.

### 6.3 Vectores reproducibles

Los fixtures viven en `backend/tests/Fixtures/official-results/`. Se
preparan con los recorridos reales de generación, revisión, renuncia y
retirada sobre datos sintéticos, secuencias de identificación reiniciadas y
reloj y UUID deterministas.

| Vector | Caso | SHA-256 |
| --- | --- | --- |
| `cup-source-v2-played.json` | Individuales, cuatro partidos genuinos, menor sin autorización | `c65a90426f44cb5f05e99859f8c06c385c634b17080c38a8d49c120a90b33d8c` |
| `cup-source-v2-renunciation.json` | Renuncia previa de la primera plaza y selección de la quinta | `b4fbc74299bca7244ffaef706c77a47fb7b31794e400e4ec7fa75eeb884569d7` |
| `cup-source-v2-semi.json` | Resolución de semifinal y derrota por retirada en tercer puesto | `989e12cc1e918f7b56d05cab199ed690ddfafa2fc2a59e3f9c46391027306da8` |
| `cup-source-v2-later.json` | Parejas, retirada tras semifinal genuina y resoluciones en final y tercer puesto | `9a1464ca3340d8a7d4187fce27c0fd6e91bfa10b021192ec371259c2a28fcf3f` |

### 6.4 Frontera del checkpoint B4.3a

B4.3a dejaba el candidato sin raíz oficial persistida. B4.3b fija ahora su
digest, ordinal, auditoría, coordenadas y proyecciones (sección 7). Siguen
vigentes estos límites del documento canónico:

- Un operador con capacidad para reescribir a la vez testimonios, digests,
  raíz y coordenadas puede construir otra historia coherente. Ningún
  verificador interno lo impide; la defensa es la inmutabilidad física y la
  restricción de privilegios de base de datos.
- El verificador histórico comprueba la forma de las identidades congeladas.
  Su autorización corresponde a la preparación y al instante acreditado, sin
  consultar autorizaciones vivas al reconstruir.
- Una corrección que pretendiera sustituir una resolución ya oficializada por
  otro desenlace requeriría decidir cómo acreditar la rectificación
  preservando el hecho original. B4.3b conserva las guardas de B4.2 y no
  añade esa facultad.

La conexión operacional abarca las rutas Blade de renuncia y retirada,
la generación ordinaria desde Liga, los oficiales actuales e históricos y
los consumidores de calendario, partidos, reportes, Mi Panel, cuadro de Copa,
clasificaciones y exportación. Para cuadros nuevos, la falta de procedencia
impide generar semifinales. El recorrido v1 queda reservado a cuadros
históricos constituidos. Los rankings preservan su fuente de partidos
genuinos. La API sirve el estado deportivo derivado por el backend. React consume
la proyección pública.

## 7. B4.3b — Agregado oficial de Copa v2

B4.3b persiste, verifica, reabre y protege la versión oficial de Copa v2.
B4.3c conecta estos servicios con Blade, API y React (sección 7.9).

### 7.1 Persistencia inmutable

La migración forward-only `2026_12_19_000002_create_cup_official_evidence`
crea dos tablas con el patrón CREATE-only de B4.1/B4.2: SQL literal con
SHA-256 fijado, artefactos `.effective.sql` de MariaDB 11.4, `GET_LOCK`,
diario de ejecución, comprobación del predecesor
`2026_12_19_000001_create_cup_withdrawal_evidence` y `down()` prohibido. Los
artefactos viven en `backend/database/schema/cup-official-v2/`.

| Tabla | Contenido |
| --- | --- |
| `cup_official_sources` | Una fila por raíz v2: `official_result_id` único, categoría, `official_version`, cuadro `cup_draw_source_id`, documento `cup-source-v2` y su digest, documento de coordenadas `cup-official-coordinates-v1` y su digest, copia inmutable del emisor (`actor_user_id` sin FK y `actor_name_snapshot`) y `recorded_at`. `UNIQUE(category_id, official_version)`. |
| `cup_official_participants` | Cuatro filas por raíz: posición 1–4, inscripción, tipo, jugador o pareja con miembros, cabeza de serie, posición de Liga, partido decisivo, origen `played` o `walkover` e identidad pública congelada. Claves únicas por raíz y posición, inscripción y cabeza de serie. |

Las claves foráneas hacia `category_official_results`, `categories` y
`cup_draw_sources` son RESTRICT. Los CHECK fijan esquemas, digests SHA-256
de los bytes exactos, combinaciones de tipo e identidad y orígenes válidos.
Cuatro triggers `no_update`/`no_delete` rechazan con `SIGNAL 45000` toda
mutación. Una versión v2 no escribe `category_official_cup_winners` ni filas
de Liga. Los snapshots de resultado se crean solo para partidos genuinos
validados: una resolución por retirada nunca se convierte en tanteo. El
ordinal continúa la historia de Copa de la categoría con independencia del
formato.

La migración no hace backfill. Las raíces de Copa v1 existentes conservan su
contrato. El despliegue exige ejecutar antes B4.1 y B4.2 y no requiere
mantenimiento de datos. En una ejecución con ACK de DDL perdido, el diario
queda sin resolver y bloquea el replay hasta la intervención de un operador,
igual que en Liga v2.

### 7.2 Discriminación v1/v2

`CupOfficialSchemaResolver` resuelve cada raíz de Copa:

- `cup-source-v2` si existe su fila en `cup_official_sources`; el verificador
  exige entonces el agregado completo.
- `cup-source-v1` solo si no hay filas de participantes v2 para la raíz, no
  hay fuentes v2 en la categoría y ningún cuadro acreditado de la categoría
  conserva su ronda semifinal ni aparece en los snapshots de la raíz.

Todas las raíces de Copa de una categoría pertenecen a un único cuadro: la
generación y el borrado de Copa se rechazan con historial oficial de Copa, y
el recorrido v1 rechaza cuadros acreditados. La discriminación se ancla en
evidencia B4.1 inmutable anterior a la emisión. Por tanto, borrar con
privilegios las filas v2 falla cerrado y nunca se lee como v1. El límite
documentado es el de la sección 6.4: reescribir a la vez las filas v2, la
ronda del cuadro y su evidencia sí puede producir una historia
indistinguible. No se simula historia v2 para raíces anteriores.

### 7.3 Coordenadas acreditadas

`CupOfficialCoordinatesV1` observa, con los bloqueos de la emisión, la
raíz (ID, categoría, parte y versión), la fuente (esquema y digest), la
categoría con campeonato, temporada y modalidad, el cuadro con su secuencia,
digest y ronda semifinal, las tres rondas de Copa con fase y etapa, los
cuatro partidos con ronda y emparejamiento, y las inscripciones del cuadro
con estado, tipo y miembros. El documento canónico se guarda junto al
documento `cup-source-v2`, sin modificar el contrato congelado ni los
vectores. El verificador comprueba su coherencia con la raíz, el documento
verificado, el cuadro y las posiciones sin consultar tablas vivas.

### 7.4 Emisión

`PersistCupOfficialResultV2::persist` usa la raíz E6 de
`LoadCupOfficialSourceV2`: READ COMMITTED antes de BEGIN, PDO fijado, rechazo
de transacción ambiente y bloqueos en el orden categoría, oficiales,
estructura, inscripciones y composición, evidencia e identidad. Dentro de la
misma transacción evalúa la disponibilidad, prepara el candidato, crea la
raíz, observa las coordenadas, inserta fuente, posiciones y snapshots,
relee el agregado con el verificador histórico y lo compara con lo
preparado. Si cualquier paso falla se hace ROLLBACK completo. Un COMMIT sin
acuse se propaga como `commit_uncertain` sin reintento: el siguiente intento
encuentra la versión vigente y falla con `CupAlreadyOfficialException`.
Los interbloqueos, esperas agotadas y colisiones de ranura de raíz se
traducen a `OfficialResultConcurrencyConflictException` mediante el
clasificador compartido `OfficialResultConflict`, que también usa Liga v2.

### 7.5 Disponibilidad

`EvaluateCupOfficializationReadinessV2` no escribe. Devuelve un estado:
`ready` con el siguiente ordinal, `cup_already_official`,
`archived_category`, `no_accredited_draw`, `missing_draw_provenance` (rondas
de Copa sin cuadro acreditado), `sporting_blocker` con códigos de partido
pendiente, reporte sin resolver, doble retirada y clasificación incompleta,
o `technical_failure` ante una incoherencia de integridad. Final y tercer
puesto son obligatorios; una doble retirada en el tercer puesto bloquea la
emisión. Con historia previa, exige versiones 1..N reabiertas, todas v2,
verificadas y del mismo cuadro.

### 7.6 Verificador histórico

`VerifyCupOfficialResult::verify` reconstruye la versión sin estado vivo:
raíz y lifecycle, ordinal y digest de la fuente, auditoría de emisión
contra la copia inmutable, ausencia de proyecciones v1 y de Liga, documento
`cup-source-v2` mediante el verificador de B4.3a (fuente de Liga, cuadro,
renuncias, retiradas, resoluciones causales, prefijos de revisiones),
coordenadas, posiciones con identidades congeladas y snapshots de los
partidos genuinos. `verifyStored` despacha por esquema y devuelve `null`
para una raíz v1. Las versiones anteriores siguen verificando tras cambios
de alias, revisiones legítimas posteriores, reaperturas y nuevas emisiones.

### 7.7 Reapertura

`ReopenCupOfficialResultV2` usa una raíz E6 propia: bloquea categoría y
oficiales, rechaza archivo, exige una única versión vigente y la versión
esperada, exige esquema v2, verifica antes, acredita al actor, actualiza
solo el lifecycle sin tocar marcas de tiempo, verifica después y compara
ambas lecturas salvo los campos de lifecycle. No modifica la evidencia de
Liga ni deshace fronteras deportivas: tras una reapertura,
`CupWithdrawalService` sigue bloqueando nuevas retiradas por
`cup_official_history`. `ReopenCupResultService` (v1) rechaza una raíz v2.

### 7.8 Protección oficial

`OfficialResultMutationGuard::classifyMatchImpact` clasifica el tercer
puesto como decisivo cuando la Copa vigente de la categoría es v2, con el
bloqueo de la categoría tomado. En v1 el tercer puesto sigue editable, porque no
forma parte de la versión emitida, y por eso la discrepancia de
[R1](07-decisions.md#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1)
también se admite en él. Con
una versión v2 vigente quedan bloqueados ambas semifinales, final y tercer
puesto (reportes, discrepancias, validación, corrección, reset y resolución de
reprogramaciones mediante `lockAndGuardMatch`), la generación D10 y el
borrado D09. Las retiradas de Copa se rechazan por `cup_already_official` y,
tras reabrir, por `cup_official_history`. El borrado directo y ancestral y la
reapertura de Liga permanecen bloqueados. El archivo DM-2 preserva la
versión y una vista previa anterior a la emisión queda obsoleta. El lector
E6 incorpora `cup_official_sources` y `cup_official_participants`, verifica
cada fuente y protege sus partidos e identidades.

### 7.9 Activación operacional B4.3c

- Blade genera nuevas semifinales con `GenerateCupService::generateSemifinalsFromOfficialLeague`
  y usa el cuadro efectivo bajo el bloqueo de la categoría para generar fases
  posteriores. Las rondas v1 conservan la selección de finalistas histórica.
- Participación en Copa ofrece la consulta y las operaciones en dos pasos.
  El servicio vuelve a validar el digest, el alcance, el actor y el estado
  bajo bloqueo. Un reintento exacto recupera el registro original.
- La emisión entra en el writer de su esquema y vuelve a comprobarlo bajo
  bloqueo. La reapertura usa la raíz esperada. El detalle administrativo de
  una versión v2 verifica el agregado y muestra cuatro posiciones, el formato
  de evidencia y sus snapshots genuinos. El ordinal pertenece al lifecycle.
- El calendario, el cuadro, el detalle y Mi Panel reciben el estado deportivo
  del partido en la misma consulta que la fila de calendario. Una resolución
  se acredita con los hechos inmutables de B4.2 y conserva las reservas
  anteriores cuando existan. Desde G0.5b-FIX2, `venue_reserved` acredita si
  el partido ocupa realmente su pista. Uno aplazado o cancelado conserva la
  fecha sin reserva y React lo presenta con la etiqueta neutra.
  [Contrato API](03-api-contract.md#calendario-público-común-para-liga-y-copa).
  Las guardas de escritura mantienen el rechazo bajo concurrencia. El PDF
  distingue resolución y tanteo.
- El lector público verifica el agregado antes de proyectar las cuatro
  posiciones. Aplica la autorización actual cuando publica una identidad de
  menor. La reconstrucción conserva la identidad congelada. El endpoint
  histórico de v1 conserva el campeón y su forma de respuesta.
  [Contrato API](03-api-contract.md#calendario-público-común-para-liga-y-copa).

**GO local para B4.3c y para el cierre funcional de B4.**
[Validación B4.3c](05-testing.md#g03-b43c--activación-operacional-de-copa-v2).

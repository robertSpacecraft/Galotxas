# Copa con retiradas — G0.3-B4

## Propósito y estado

Este documento es el contrato técnico de la Copa con retiradas. Define la
clasificación desde la Liga oficial, las renuncias previas al sorteo, la
evidencia del cuadro y las reglas aprobadas para las retiradas posteriores.
Las decisiones de producto se registran en
[07 · G0.3-B4](07-decisions.md#g03-b4--copa-con-retiradas).

| Sub-bloque | Estado |
| --- | --- |
| **B4.1** — fuente oficial, selección, renuncias y concurrencia | **Implementado y revisado localmente** (B4.1-REVIEW), sin activar en Blade. Regresión global recuperada en [B3-REGRESSION-FIX](05-testing.md#b3-regression-fix--recuperación-de-la-regresión-global). |
| **B4.2** — retiradas de Copa tras el sorteo | Implementación local de persistencia, resolución, guardas y adaptador Blade. La [sección 5](#5-b42--retiradas-tras-el-sorteo) define sus entradas para B4.3. |
| **B4.3** — oficialización `cup-source-v2` y activación | **No implementado.** Contrato en la [sección 6](#6-b43--evidencia-cup-source-v2-y-activación-contrato-pendiente). |

La ruta ordinaria de Blade sigue llamando a `GenerateCupService::generateSemifinals`,
que siembra desde la clasificación viva y conserva el veto de retirada. No se
activa parcialmente: la nueva generación solo se conecta cuando B4.2 y B4.3
puedan resolver y oficializar todas sus consecuencias. E6 integrado sigue
**NOT_VALIDATED**.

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
- La ruta Blade continúa llamando a la generación v1 y rechaza el uso de esa
  ruta si encuentra una renuncia registrada o un cuadro acreditado vigente.
  El adaptador Blade de B4 queda sin rutas registradas hasta B4.3.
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
preparan consulta, motivo, selección de jugador o pareja, previsualización y
confirmación. Muestran las notas sobre irrevocabilidad, sustitución previa al
sorteo e independencia de Liga, y distinguen resultados disputados,
resoluciones y dobles retiradas. Las acciones se prueban con los middleware
ordinarios de administración y carecen de rutas registradas en aplicación.

API y React conservan sus contratos de Copa v1. Los rankings de campeonato,
temporada e histórico agregan marcadores genuinamente validados. La
clasificación de categoría usa Liga. Los juegos, las victorias, los partidos
jugados y los puntos por resultado proceden de partidos disputados. Las posiciones se
obtienen de la proyección de Copa. [Validación B4.2](05-testing.md#g03-b42--retiradas-de-copa).

## 6. B4.3 — Evidencia `cup-source-v2` y activación (contrato pendiente)

`cup-source-v1` solo representa semifinales, final y campeón, y su contrato
histórico no puede cambiar. **Aprobado (2026-12-19):** nueva evidencia
`cup-source-v2`, conservando íntegramente Copa v1. Debe contener: posiciones 1–4,
origen genuino o por retirada de cada plaza, vínculo con `cup_draw_sources` y
la versión de Liga, verificación y reconstrucción independiente. Decisiones
aprobadas: el 3.º/4.º es obligatorio en v2 y debe estar validado o resuelto
por retirada. `OfficialResultMutationGuard::classifyMatchImpact` devuelve hoy
`null` para `third_place`; v2 debe proteger ese partido tras oficializar.
Después se conecta la ruta Blade a la nueva generación y se revisan API,
React y rankings.

B4.3 debe consumir el cuadro, las revisiones verificadas, las retiradas, sus
resoluciones y las posiciones que entrega `CupWithdrawalEvidenceReader`.
La proyección ofrece `classification_complete` e impedimentos por fase.
Las discrepancias de integridad interrumpen la lectura. La activación debe
conectar conjuntamente la generación acreditada de semifinales y finales,
las rutas y enlaces Blade bajo autorización, la protección oficial del tercer
puesto, la oficialización, la verificación histórica y las proyecciones de
estado del calendario y de reportes en API y React. Las posiciones oficiales
deben preservar el origen y la causalidad de cada plaza. La pantalla y la
mutación de oficialización v1 rechazan cuadros acreditados.

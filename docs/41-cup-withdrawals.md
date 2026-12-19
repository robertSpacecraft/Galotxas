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
| **B4.2** — retiradas de Copa tras el sorteo | **Pendiente de implementación.** La dependencia de regresión de B4.1 está cubierta localmente. Contrato aprobado en la [sección 5](#5-b42--retiradas-tras-el-sorteo-contrato-pendiente), con persistencia independiente aprobada. |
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
- Mientras no se active B4.3, la ruta Blade de Copa v1 ignora las renuncias. No
  existe ningún llamador operacional de la generación B4 ni del servicio de
  renuncias, de modo que no pueden coexistir renuncias y una Copa v1 fuera de
  las pruebas. Una Copa v1 sobre un cuadro B4 lo convierte en histórico.
- El lector E6 añade `cup_renunciations` y `cup_draws` como razones protegidas
  de contenedor y valida su alcance. No protegen el reemplazo de Copa intacta.
- `CompetitiveHistoryDeletionGuard` impide borrar una inscripción con renuncia.

## 5. B4.2 — Retiradas tras el sorteo (contrato pendiente)

Reglas aprobadas, sin implementar:

| Momento | Resolución |
| --- | --- |
| Semifinal pendiente | El rival pasa a la final por retirada, sin marcador. El retirado pierde el 3.º/4.º y conserva su participación. |
| Semifinal con resultado genuino validado | Se conserva; la retirada solo afecta a fases posteriores pendientes. |
| Reporte pendiente (`submitted`, `under_review`) | Impedimento: el administrador valida o rechaza el reporte antes de confirmar. |
| Final | El rival es campeón y el retirado subcampeón por retirada. |
| Tercer puesto | El rival es 3.º y el retirado 4.º. |
| Retirada doble en cualquier partido | Se registra. Impedimento deportivo explícito; no hay ganador arbitrario ni desempate por Liga. Bloquea la oficialización si no hay clasificación válida. |
| Participación ya completada | No cambia nada. |
| Parejas | Un miembro retirado retira a la pareja. |

Exigencias técnicas: persistencia específica de Copa con autor, motivo,
causalidad e idempotencia; previsualización de solo lectura y confirmación
transaccional en la raíz E6; generación de la final desde semifinales resueltas
por retirada; administración Blade con la nota obligatoria:

> \* Las retiradas de Copa no afectan a la clasificación oficial de Liga. Los
> partidos pendientes se resolverán conforme a las reglas de retirada de Copa,
> sin asignar marcadores ficticios.

**Decisión aprobada (2026-12-19).** Las resoluciones de Copa por retirada se
persisten de forma independiente, sin debilitar ni reinterpretar
`ck_gmrr_event` ni `ck_gmrr_withdrawal_cause` de `game_match_result_revisions`.
Los lectores deben distinguir resultado genuino y resolución sin escribir
marcadores.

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

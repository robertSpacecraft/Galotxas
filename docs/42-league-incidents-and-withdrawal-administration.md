# G0.4 — Incidencias de Liga, retirada administrativa y presentación

Contrato técnico de G0.4. Las decisiones de producto están en
[07-decisions.md](07-decisions.md#g04--resolución-auditada-de-incidencias-de-liga).
El dominio de la retirada está en [01-domain.md](01-domain.md#retirada-competitiva-de-participantes-persistencia-g02a)
y la evidencia oficial en [36](36-league-provenance-and-official-evidence.md#g04--resoluciones-de-incidencia-en-league-source-v2).

## 1. Resolución auditada de incidencias

Hay dos clases de incidencia de Liga que no tienen un resultado deportivo:

| Tipo | Evidencia | Elegible cuando |
|---|---|---|
| `reschedule_request` | Solicitud de reprogramación en `submitted` | La categoría pertenece a la Liga y no está archivada, no existe una Liga oficial vigente, ningún lado está retirado y el partido no tiene evidencia de retirada. Se admite cualquier estado del partido, también `validated`. |
| `result_report` | Reportes de un partido sin resultado vivo | Mismas guardas, y el partido debe estar `scheduled`, `postponed` o `cancelled` sin campos de resultado. `submitted` y `under_review` siguen la resolución ordinaria; con `validated`, el resultado ya resuelve los reportes. |

La operación se resuelve con `LeagueIncidentResolutionService::preview` y `resolve`:

- La previsualización es de solo lectura. Su huella SHA-256 cubre el estado
  leído y la decisión, que incluye el conjunto abierto completo.
- La confirmación vuelve a enviar la huella, todos los identificadores abiertos
  (no se seleccionan filas sueltas) y el motivo, que es obligatorio y tiene un
  máximo de 2.000 caracteres. Bajo bloqueo se recalcula todo. Si los hechos
  cambiaron, se rechaza como previsualización caducada.
- Si se reintenta exactamente lo mismo (mismos identificadores, administrador,
  motivo, tipo y partido), se devuelven las filas ya escritas sin escribir de
  nuevo. Cualquier otro reintento sobre evidencia ya cerrada se rechaza.
- El orden de bloqueo es categoría → resultados oficiales → ronda → partido →
  entradas y evidencia de retirada → reportes, solicitudes y resoluciones. Es
  el mismo de `CompetitionWithdrawalGuard::lockAndGuardMatch`. El administrador
  se bloquea y debe estar activo.

### Persistencia `league_incident_resolutions`

Es una tabla append-only. La migración `2026_12_20_000000` es forward-only y
sigue el patrón CREATE-only de Copa: DDL literal verificado por sha256, artefacto
`.effective.sql`, journal, triggers `BEFORE UPDATE/DELETE` con `SIGNAL 45000` y
un `down()` que lanza excepción.

Se escribe una fila por evidencia cerrada:

- `operation_id`: UUID v4 de la operación.
- Coordenadas: categoría y partido.
- `evidence_type` y exactamente uno de `result_report_id` o
  `reschedule_request_id`. Cada uno es UNIQUE, así que una evidencia se cierra
  una sola vez.
- **Ancla causal:** `revision_sequence` y `revision_digest`, la cabeza de
  revisiones del partido capturada bajo el bloqueo del partido al resolver.
- `evidence_payload` canónico (`league-incident-evidence-v1`) y
  `evidence_digest`. Es una copia de la evidencia original: no incluye el
  comentario del jugador.
- Autoría: `actor_user_id` y `actor_name_snapshot`, más `reason` y
  `resolved_at`.

Las FK con `RESTRICT` a categoría, partido, reporte y solicitud impiden borrar
la evidencia resuelta. E6 trata la tabla como historia protegida.

### Cobertura exacta

`LeagueIncidentEvidence::coverage` considera inconsistente una resolución si:

- la categoría o el partido no coinciden;
- falta la fila viva que cierra;
- la fila resuelta no está intacta (huella, JSON canónico, tipo, identificador,
  partido o ancla);
- está duplicada;
- su copia difiere de la evidencia viva.

Una cobertura inconsistente nunca vale como cierre:

- el clasificador emite `inconsistent_incident_resolution`;
- la retirada bloquea el partido;
- la previsualización de incidencias informa `inconsistent_resolution`.

### Irrevocabilidad de la incidencia, no del partido

Una solicitud cerrada no puede confirmarse, sobrescribirse ni reutilizarse. Por
la unicidad de solicitudes por partido y lado, los jugadores tampoco pueden
abrir otra solicitud en ese partido, así que los cambios de horario se hacen
desde la edición administrativa del partido. Cerrar la solicitud no impide
reportar un resultado genuino.

Los reportes cerrados no pueden confirmarse ni sustituirse, ni por el mismo lado
ni por el rival. Un resultado genuino posterior se registra por la edición
administrativa auditada.

El cierre no prueba que el partido no se disputara: la retirada sigue exigiendo
sus declaraciones. Cerrar una solicitud sobre un partido `validated` no altera
su resultado.

## 2. Retirada de Liga desde Blade

Rutas del grupo `auth` + `IsAdmin` (administrador activo; un administrador
inactivo es expulsado y redirigido al login):

| Ruta | Uso |
|---|---|
| `GET admin/categories/{category}/league-withdrawals` | Inscripciones con «Retirado», el historial administrativo (actor, fecha, integrante, motivo interno) y la acción «Previsualizar retirada». |
| `POST …/league-withdrawals/preview` | Previsualización de solo lectura. |
| `POST …/league-withdrawals/confirm` | Confirmación íntegra. |
| `POST …/league-incidents/preview` | Previsualización de la resolución de una incidencia. |
| `POST …/league-incidents/confirm` | Resolución auditada. |

- La acción se ofrece sobre un jugador o sobre una pareja. En dobles se puede
  elegir el integrante que abandona, o dejarlo sin determinar, pero la retirada
  afecta siempre a la pareja completa y no hay sustitución.
- La previsualización muestra:
  - los resultados genuinos que se conservan, con una casilla de anulación
    legacy explícita que vuelve a previsualizar; un 10-0 no acredita por sí
    solo un resultado artificial;
  - los partidos propuestos como no disputados, con aviso cuando tienen fecha
    pasada o no tienen fecha;
  - las cancelaciones ya existentes;
  - los bloqueos, cada uno con su acción: cerrar la incidencia (`pending_reschedule` o
    `unresolved_reports`), ir a la resolución ordinaria (`unresolved_result`) o
    devolver al calendario una cancelación ordinaria (`ordinary_cancellation`,
    [§7](#7-remediación-g05b-fix)).
- Las categorías sin procedencia instrumentada se muestran como no elegibles
  (E1/E2). Blade nunca ofrece `establishLegacyBoundary` ni la adopción legacy.
- La confirmación exige dos declaraciones distintas:
  - `confirm_all_not_played`, que es colectiva y cubre el conjunto completo;
  - `attest_past_or_undated`, la atestación especial, cuando hay partidos con
    fecha pasada o sin fecha.

  Además envía la huella, todos los identificadores propuestos y la selección
  legacy. El servicio rechaza una previsualización caducada y devuelve un
  reintento exacto sin escribir de nuevo.
- Se mantienen todas las guardas: archivo, Liga oficial vigente y Copa
  generada. Con Copa, la retirada se gestiona desde Participación en Copa.
- En la ficha de la categoría, los partidos protegidos por una retirada (con
  evidencia o con un lado retirado) se muestran en solo lectura, con su
  etiqueta.

## 3. API y React

`LeagueMatchWithdrawalState` lee la evidencia tipada
(`category_entry_withdrawal_matches`) en la misma sentencia que el partido,
mediante `CupMatchSportingState::select`. Nunca deduce la retirada de un estado
`cancelled`. Se añade a los contratos de forma aditiva:

- partidos (`PublicMatchResource`, `ParticipantMatchResource` y calendario de
  categoría): `league_withdrawal` = `{outcome: not_played|legacy_annulled,
  withdrawn_side: home|away|null, upcoming: bool}`;
- entradas públicas y de participante: `withdrawn: true` solo cuando la entrada
  está retirada. La clave no aparece en las demás, así que los contratos
  existentes no cambian.

No se exponen el motivo, el administrador, los reportes internos, las
resoluciones ni las huellas. La identidad pública conserva la política de
protección de menores.

El flujo del participante (`workflow` y `reschedule-workflow`) bloquea con
`league_withdrawal`. Las acciones pendientes de Mi Panel no incluyen esos
partidos, porque están `cancelled`. Desde G0.5b-FIX, ese flujo tampoco
serializa los reportes del partido retirado (`my_report`,
`same_side_report_by_teammate` y `opposite_report` son `null`), y una
incidencia cerrada bloquea con `incident_closed`
([§7](#7-remediación-g05b-fix)).

La exportación PDF de la categoría incluye las inscripciones retiradas: la
lista de participantes las marca «· Retirado» y los partidos conservan la
identidad histórica de ambos rivales. Antes de G0.4, cualquier retirada hacía
fallar la exportación con `INVALID_PARTICIPANTS`.

React se limita a poner texto a lo que decide el backend:

- «No se disputará · Retirada de [nombre público]» cuando el partido es
  futuro;
- «No disputado por retirada» cuando el partido ya no es futuro;
- «Resultado anulado por retirada» en la anulación legacy;
- «· Retirado» junto al nombre.

No muestra tanteos, acciones de resultado ni la invitación a iniciar sesión.
Los rankings no cambian en G0.4: la exclusión B1 por categoría y campeonato ya
la aplica el backend.

## 4. Concurrencia y vinculación oficial

Todos los cruces materiales se serializan sobre el registro de la categoría.
La resolución bloquea con `lockAndGuardMatch`, igual que los escritores de
reportes, de solicitudes y administrativos, y la oficialización y la retirada
bloquean desde su raíz. Quien espera relee bajo bloqueo:

- un writer de jugador que llega tarde encuentra la evidencia cerrada y se
  rechaza;
- una resolución que llega tarde detecta los hechos cambiados por su huella y
  se rechaza por previsualización caducada;
- la oficialización posterior emite con el cierre;
- una retirada cuya previsualización estaba bloqueada nunca se habilita: o
  caduca o sigue bloqueada.

Un resultado administrativo validado sigue siendo posible después del cierre,
porque es la vía aprobada para un resultado genuino.
[Registro](05-testing.md#revisión-final-concurrencia-del-writer-de-incidencias).

La copia de una solicitud cerrada queda vinculada al agregado oficial, aunque
el verificador histórico no consulte las solicitudes vivas:

- forma parte de `canonical_payload`, protegido por `payload_digest` y
  `source_digest`;
- se identifica por el `id` de la fila inmutable de la resolución, por el
  identificador de la solicitud y del partido, y por `evidence_digest`, que es
  el SHA-256 de los mismos bytes guardados en `evidence_payload`;
- al emitir, la cobertura exige que coincida con la solicitud viva.

Un cambio posterior de la solicitud viva no altera el agregado emitido. Una
nueva clasificación lo detecta como `inconsistent_incident_resolution`.

El documento canónico congela de la resolución solo `revision_sequence`; no
contiene `revision_digest`. Desde G0.5b-FIX, la carga bajo bloqueo verifica el
ancla completa contra el diario antes de emitir
([§7](#7-remediación-g05b-fix)); el verificador histórico no puede repetir esa
comprobación sobre un agregado ya emitido.

## 5. Límites

- Las solicitudes de reprogramación no forman parte del estado deportivo de
  `league-source-v2`. El verificador comprueba la forma, la integridad, el
  autor del lado y el estado `submitted` de la copia, pero no puede contrastarla
  con la fila viva. Esa comparación se hace al emitir y en toda clasificación
  posterior.
- Las filas de `match_reschedule_requests` y `match_result_reports` no tienen
  triggers de inmutabilidad. Los escritores de la aplicación rechazan la
  evidencia cerrada y las FK impiden borrarla, pero una actualización SQL
  directa sería posible. Esa actualización no altera ningún agregado emitido, y
  la siguiente clasificación la rechaza.
- Una solicitud cerrada impide que los jugadores pidan otra reprogramación de
  ese partido.
- Las carreras acreditan la serialización sobre la categoría y la relectura
  bajo bloqueo. La atomicidad ante fallos se acredita en G0.5a (§6). La
  interrupción física del proceso PHP no se ensaya por separado: equivale a un
  ROLLBACK de InnoDB antes del COMMIT o a la incertidumbre del §6.
- La aceptación definitiva de E6 y la auditoría global corresponden a G0.5.

## 6. Atomicidad del writer (G0.5a)

La resolución escribe todas sus filas en una única transacción física de
`MatchParticipantTransaction`. Dos pruebas de `LeagueIncidentResolutionTest`
inyectan fallos con `ScheduleMutationFaultPdo` sobre MariaDB real. El partido
tiene dos reportes huérfanos y la categoría ya contiene una resolución previa.

- **Fallo tras la primera de varias inserciones.** El fallo se inyecta después
  de insertar la primera de las dos filas. La transacción registra un `begin`,
  ningún `commit` y un `rollback`. No queda transacción abierta ni en el PDO ni
  en Laravel. Las tablas de resoluciones, reportes, solicitudes, partidos y
  revisiones conservan sus bytes, incluida la resolución previa. La huella de
  previsualización no cambia. El mismo envío, sin fallo, escribe las dos filas
  con un único `operation_id`.
- **Pérdida del acuse de COMMIT.** El servidor confirma, pero el cliente
  recibe un error. Se propaga la excepción original, sin convertirla en
  conflicto de concurrencia, rechazo de dominio ni ROLLBACK confirmado. La
  transacción registra un `begin`, un `commit` y ningún `rollback`. El
  controlador Blade solo captura excepciones de dominio, así que la propaga
  como error técnico, sin mensaje de éxito. Esto se comprueba en el código,
  no con una prueba HTTP. El reintento exacto
  (mismos identificadores, administrador, motivo, tipo y partido) devuelve las
  filas confirmadas en una nueva transacción, sin escribir y sin duplicados.
  Un reintento con otro motivo se rechaza («La evidencia ya fue resuelta por
  otra operación») y la previsualización informa `no_open_evidence`.

No se detectó ningún defecto de aplicación.

## 7. Remediación G0.5b-FIX

La auditoría global de G0.5b detectó tres defectos en este ámbito. La
corrección no cambia el esquema, el formato canónico ni los vectores.
[Registro](05-testing.md#g05b-fix--remediación-de-la-auditoría-global).

### Cancelación ordinaria de la entrada que se retira (H02)

Tras la retirada, `CompetitionWithdrawalGuard` congela los partidos de la
entrada. Una cancelación ordinaria sin evidencia de retirada quedaba así
irresoluble, y la clasificación de Liga la bloqueaba para siempre con
`ordinary_cancellation_unresolved`.

- La previsualización y la confirmación transaccional comparten
  `matchBlocker`. Un partido `cancelled` sin `category_entry_withdrawal_matches`
  y sin campos de resultado bloquea con `ordinary_cancellation`. Uno con
  marcador sigue diagnosticándose como `ambiguous_result`.
- El bloqueo rechaza la operación completa sin escrituras, como el resto de
  bloqueos.
- Blade identifica el partido y enlaza su fila en el calendario de Liga
  (`#league-match-{id}`). El recorrido de recuperación es la edición
  administrativa auditada existente: devolver el partido a «Programado» o
  «Aplazado» y volver a previsualizar. Entonces la retirada lo propone como no
  disputado con las declaraciones habituales.
- No se infiere un resultado, no se convierte la cancelación automáticamente
  y no se relaja ninguna guarda.
- Una cancelación con causa de retirada válida, la de una retirada anterior
  del rival, se conserva en «cancelaciones existentes» y no bloquea las
  retiradas sucesivas.

### Ancla causal verificada (M01)

El writer captura el ancla bajo el bloqueo del partido: es la cabeza del
diario en ese momento. Desde G0.5b-FIX2, `LeagueIncidentEvidence::anchored`
comprueba después, sin consultar ningún reloj, lo que el diario puede
demostrar:

- **Forma.** La secuencia es un entero no negativo. `revision_sequence = 0`
  exige `revision_digest` nulo y una secuencia positiva exige un digest.
- **Pertenencia, existencia y digest.** Con secuencia positiva, la revisión
  existe en el diario de su propio partido, pertenece a la misma categoría y
  tiene el mismo digest. Un diario con secuencias duplicadas o ilegible se
  rechaza.
- **Prefijo del reporte.** Para un `result_report`, la revisión que introdujo
  el reporte (`report_submitted`, `details.report_id`) no es posterior al
  ancla. Además, el reporte figura en el estado del diario en el ancla: el
  estado posterior de esa revisión, o el estado anterior de la primera para el
  ancla cero. Un reporte legado anterior al diario se acepta con el ancla
  cero, y también con un diario vacío.
- **Precedencia de la retirada.** El writer rechaza resolver un partido con
  evidencia de retirada. Por eso ninguna revisión de retirada
  (`cause_withdrawal_id` o `event_kind` `withdrawal_*`) puede estar en el
  prefijo anclado. Un ancla igual o posterior a la retirada que consumió el
  partido se rechaza.
- **Anclas anteriores legítimas.** Las revisiones posteriores al ancla no la
  invalidan. La cabeza actual no se confunde con el ancla.

`recorded_at` y `resolved_at` no intervienen en la aceptación. Un retroceso del
reloj, instantes iguales o una revisión posterior registrada con una hora
anterior a la resolución no bloquean la retirada ni la oficialización.
`LeagueIncidentEvidence::temporalDiagnostics` informa de esas discrepancias
(`anchor_recorded_after_resolution`,
`later_revision_recorded_before_resolution`, `unreadable_timestamps`). La carga
de Liga las registra como aviso técnico en el log, con categoría, partido y
`operation_id`, sin token ni datos personales. No es un bloqueo deportivo.

**Límite.** Los datos persistidos no permiten demostrar a posteriori la cabeza
exacta de cada cierre. Un ancla que nombra una revisión anterior real del
mismo partido, previa a cualquier retirada y compatible con el prefijo del
reporte, no se distingue de una legítima. Tampoco un ancla cero sobre un
diario que ya tenía revisiones. La garantía de cabeza reside en el writer, que
captura el ancla bajo el bloqueo del partido y en la misma transacción que la
escritura. No se añaden formatos canónicos ni mecanismos de ordenación
persistida.

La comprobación se aplica en:

- la cobertura de la resolución de incidencias, informada como
  `inconsistent_resolution`;
- la retirada, en previsualización y confirmación, con
  `inconsistent_incident_resolution`;
- la carga de Liga bajo bloqueo, que alimenta la preparación y la emisión. Un
  ancla discordante produce `inconsistent_incident_resolution`, que readiness
  trata como fallo técnico (`league_source_integrity`). La oficialización se
  rechaza antes de escribir.

La dependencia de reloj que G0.5b-FIX2 dejó registrada en la observación de
retirada (`observed_at` frente a `manifest.recorded_at`) se corrige en
G0.5b-CLOCK con el mismo criterio: el orden causal procede del contexto
capturado bajo bloqueo y el reloj solo produce diagnóstico. Lo mismo vale para
la retirada anterior a la primera generación y para la reapertura de la raíz
oficial.
[Comparaciones y límites](36-league-provenance-and-official-evidence.md#g05b-clock--integridad-histórica-ante-discontinuidades-del-reloj).

### Acciones alineadas con los writers (M02/M03)

`MatchController` aplica las guardas de los writers de incidencias:

- un reporte cerrado deja de ofrecerse en las acciones pendientes de Mi Panel;
- `workflow` bloquea con `incident_closed` (`can_report = false`) cuando el
  partido tiene reportes cerrados. Esos reportes nunca se serializan, ni su
  marcador ni su comentario;
- `reschedule-workflow` bloquea con `incident_closed` (`can_submit` y
  `can_confirm` en `false`) y oculta la solicitud cerrada;
- cerrar una solicitud no bloquea un reporte posterior genuino, porque los
  cierres de reportes y de solicitudes se evalúan por separado;
- en un partido resuelto por retirada, el flujo no republica el marcador ni
  el comentario de ningún reporte, cerrado o anulado.

La evidencia original no se modifica. React presenta `incident_closed` como
texto, sin decidir nada.

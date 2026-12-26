# Writers transaccionales de revisiones — G0.3-B2.c2b etapa 2

## Estado y autoridad

Implementación y verificación exclusivamente locales sobre `develop @ 25eaa15`, con los tres
cambios documentales D1/D2 anteriores conservados. Auditoría independiente de implementación recibida: GO WITH CONDITIONS,
sin BLOCKER/HIGH; remediación M-1–M-5 verificada localmente y confirmada por
auditoría diferencial independiente. Esa revisión detectó N-1, cuya corrección
focal se documenta al final. Sin despliegue. La autorización del usuario
aprueba D1/D2 y limita esta etapa a writers, consumidores y verificación aislada.
La autorización de Stage 2 cubrió sólo las revisiones y sus consumidores.
La integración posterior de E6 y la opción A de E6-A N-1 se recogen en el
[estado por operación](39-competitive-history-deletion-guards.md#estado-por-operación).
Ese N-1 es distinto del de mensajes de calendario de Stage 2.
C3, preview v3, oficialización v2, backfill, reparación y purga quedaron
fuera de Stage 2.

Se leyeron los cinco Markdown del paquete recibido y se verificaron sus bytes
con `sha256sum --check SHA256SUMS.txt`: todos OK.

| Fuente | SHA-256 |
| --- | --- |
| `00_LEEME_PRECEDENCIA_STAGE2.md` | `299a05fafb7dec7c5b07bbcd00255f9e3e12fcaa4ea35c265a9519c97a696ad4` |
| `01_diseno_corregido_codex_20261114.md` | `01025e260c5de8849ea610bbb0821505b0ab776528f7923a419edb5b8d5bc30d` |
| `02_auditoria_diferencial_claude_20261114.md` | `6a5bf509dd70a0c4f3128bb13cd7b3aba986502376b9390c5da05c560be9dd26` |
| `03_adenda_tecnica_final_codex_20261115.md` | `dcf686153a81597c1de961ee634a55eaeff900b33c47973135257131791e3d38` |
| `04_contrato_implementacion_stage2.md` | `f1cb3d1c359352fa88b6cabc06084a89179979168dec042f43b500a8934e2b6a` |

La auditoría diferencial del diseño anterior fue **GO WITH CONDITIONS**; la
adenda resuelve N-1/N-2/N-3 y prevalece sobre sus propuestas contradictorias.
No se atribuye a aquella auditoría de diseño de Claude la revisión posterior de
la implementación. La auditoría de implementación comunicada por el usuario y
su remediación se documentan al final de este contrato.
Verificación vigente tras N-1: **3.399 tests backend / 27.832 aserciones**, exit 0
en MariaDB 11.4.10 aislada, con el runner oficial sin opciones ni bootstrap
diagnóstico y el límite original de **256 MB**; frontend focal previo:
3 tests, ESLint y build PASS. Dictamen: **GO WITH CONDITIONS para commit local**
por la intermitencia de observación de concurrencia documentada al final,
sin operación Git de escritura ni autorización de despliegue.
ADR-062/063 y los documentos 36/37 conservan su autoridad y fronteras históricas.

## Cobertura operacional

| Servicio / camino aceptado | Revisión |
| --- | --- |
| `MatchResultService::updateFromAdmin` | Creación, validación, corrección, reset o cambio de estado/autoría según cambio efectivo. |
| `validateExistingResult` | Validación desde estado no validado; corrección de ganador o atribución cuando corresponda; sin revisión si no cambia nada. |
| `resolveConflict` | `conflict_resolved`; conserva los reportes. |
| `MatchResultReportService::submitReport`, primer resultado (R1) | `report_submitted` hacia `validated`. |
| `MatchResultReportService::disputeResult` (R1) | `reports_disagreed` desde `validated`. |
| Primer reporte pendiente, anterior a R1 | `report_submitted` hacia `submitted`. Ya no se emite. |
| Segundo reporte concordante | `reports_agreed`, después de actualizar ambos reportes y el partido. |
| Segundo reporte discrepante | `reports_disagreed`, después de actualizar ambos reportes y el partido. |
| Confirmación del reporte rival | Misma ruta de reportes; obtiene sus tanteos mediante lectura actual dentro del servicio. |
| Retirada, partido no disputado realmente modificado | `withdrawal_not_played`. |
| Retirada, anulación legacy explícita | `withdrawal_legacy_annulled`. |

### Formas admitidas desde R1

No hay eventos, columnas ni versión de writer nuevos. La transición acreditada distingue las formas de un mismo evento:

| Evento | Origen | Destino | Qué se exige |
| --- | --- | --- | --- |
| `report_submitted` directo | `scheduled`, sin reportes, resultado ni autoría | `validated` | Un único reporte nuevo `validated` del actor, en su lado; tanteo del reporte igual al del partido; ganador correcto; actor en `submitted_by` y `validated_by`; ningún otro cambio. |
| `report_submitted` histórico | Sin reportes | `submitted` | Reglas anteriores, sin cambios. |
| `reports_disagreed` desde `validated` | Validación directa | `under_review` | La revisión inmediatamente anterior es la validación directa del reporte rival. |
| `reports_agreed` | Distinto de `validated` | `validated` | Consenso histórico. |

Las cadenas anteriores se verifican igual y sus digests no cambian. `VerifyLeagueOfficialSportV2` aplica las mismas formas a la evidencia de Liga v2. Copa v2 usa este verificador y no necesita cambios.

**Limitación de rollback.** El código anterior a R1 rechaza la forma directa. Desde que se persiste la primera validación directa, volver a él bloquea esos partidos, sus oficializaciones y las categorías que los contienen. La recuperación debe conservar lectores compatibles y avanzar.

Los retornos de reportes pasan por el mismo finalizador. Una operación
aceptada produce una revisión por partido si cambia estado deportivo o reportes.
Un reporte duplicado sigue rechazado; no recibe una segunda revisión.

La retirada conserva resultados genuinos y cancelaciones previas sin revisarlos.
Primero verifica las cadenas de todos los partidos propuestos; después crea la
retirada, evidencia tipada, cancelaciones y revisiones, y cambia la entrada en
la misma transacción. Comparte un UUID de operación entre los partidos de esa
confirmación, sin convertirlo en una clave de idempotencia HTTP.

El reintento exacto conserva actor, motivo, miembro, digest v2, conjuntos y
acreditación colectiva. Una retirada anterior sin revisiones sigue sin ellas.
Cuando existe instrumentación para sus partidos causales, todas las cabezas
deben corresponder exactamente a esa retirada y acción; una instrumentación
parcial o incoherente se rechaza. Nunca se completa mediante backfill.

## Clasificación administrativa definitiva

Se validan guards y estado posterior antes de clasificar. Sean `T` los tanteos
y ganador, `U` los dos actores y `S` el estado. `H(X)` significa algún campo de
`T(X)` no nulo; `D` significa algún campo de `T` pasa de no nulo a nulo.

| Evento | Predicado efectivo |
| --- | --- |
| `admin_reset_result` | `D`: eliminación real de resultado. |
| `admin_set_result` | Sin reset, `¬H(B)` y `H(A)`. |
| `admin_validate_result` | Sin reset/creación, estado anterior distinto de validated y posterior validated, mismos tanteos completos, ganador posterior correcto y anterior nulo o igual. |
| `admin_correct_result` | Cambia `T`, excluidos los tres casos anteriores. |
| `admin_status_changed` | Cambia `S`, excluidos los cuatro casos anteriores; puede limpiar autoría asociada. |
| `admin_attribution_changed` | No cambian `S` ni `T`, cambia `U`. |
| Ninguna | Estado, resultado, actores y reportes iguales. |

Vacío submitted/under_review → scheduled sin eliminación de resultado es cambio
de estado. Cero es un tanteo presente, distinto de null. Validar un resultado ya
validado con otro actor es atribución, nunca una nueva validación. Nuevos tanteos
más validación son creación; tanteos corregidos más validación son corrección.
La derivación inicial de ganador al validar no se etiqueta como corrección.
La resolución explícita de conflicto conserva su evento propio.

Los cambios combinados producen un evento principal, una lista ordenada de
campos deportivos modificados y, en edición administrativa, calendario anterior
y posterior en el contexto causal. No se fabrican revisiones para no-ops.

**D2 APPROVED:** una edición con los mismos datos deportivos solicitados conserva
`submitted_by` y `validated_by`, aunque cambie fecha/pista. No genera revisión
deportiva. Las validaciones explícitas siguen siendo operaciones distintas.

## Formato, canonicalización e integridad

`GameMatchResultRevisionWriter` sólo inserta. No ofrece update, delete, reparación
ni una ruta de mutación sin journal. Usa el esquema Stage 1 existente, sin cambios.
Cada inserción comparte conexión y transacción con la mutación deportiva.

La primera secuencia es 1, `first_observed`, con predecesor nulo y un estado
previo observado ahora. No acredita ausencia de historia anterior. Cada secuencia
posterior es `continuous`, apunta a la inmediatamente anterior y a su digest.
No hay `baseline_observed` ni revisiones históricas reconstruidas.

Antes de escribir se relee y verifica la cadena completa: versión, secuencias,
predecesores, digests, proyecciones canónicas, clasificación, cambios de reportes,
actor y causalidad. El último after debe coincidir exactamente con el estado
deportivo y reportes actuales. La aplicación comprueba también categoría real,
entradas del partido y correspondencia de la evidencia causal. Cualquier
incoherencia falla cerrado; recargar un formulario no la repara.

Canonicalización v1: UTF-8 sin escapes de Unicode/slashes, claves de objetos
ordenadas con SORT_STRING, listas con su orden conservado, sin espacios de
presentación. Se admiten strings, enteros, booleanos y null; se rechazan floats
y objetos. No se normaliza Unicode. Los IDs/tanteos SQL se normalizan a enteros
y los null se conservan. Reportes ordenados por ID. JSON inválido, tipos o
claves incompatibles y representación no canónica son errores de integridad.

El vector fijo
`{"a":[null,0,false,"á/雪"],"schema":"v1","z":{"a":1,"b":2}}`
tiene SHA-256 `bf0ae4a5971f7709dfc19a621c623beb76fb800140710fd9965c2aac18c4bcd0`.

El digest de revisión cubre todas las columnas salvo `id` y el propio digest,
incluidos timestamp UTC de seis decimales, UUID v4, actor, comando, predecesor,
versiones y los tres JSON como strings canónicos. `command_digest` usa el
documento `game-match-result-command-v1` con evento, actor, after y causa.
Las proyecciones usan `game-match-result-state-v1` y
`game-match-result-cause-v1`; `writer_version=game-match-result-writer-v1`.

Estado encadenado: IDs de partido/ronda/entradas, estado, tanteos, ganador,
submitted_by, validated_by y reportes mínimos. Cada reporte sólo contiene
id, side, user_id, player_id, tanteos y estado. Fecha, pista y solicitudes no
forman parte de la continuidad deportiva: sí forman parte del token.

El contexto es `legacy_unproven` mientras no exista acreditación operacional de
pertenencia de la fixture. Una genesis o un manifest en la categoría no la
acreditan. Stage 2 no instala el verificador ni los writers de c3, no inventa
esa asociación y no acepta cadenas de versiones desconocidas como propias.

La causalidad de retirada comprueba retirada/evidencia del mismo partido,
categoría y entrada participante, actor, acción y todos los valores previous_*.
El motivo permanece en la retirada; no se duplica. No se guardan nombres,
comentarios, emails, perfiles ni el preview completo. Los IDs de actor por
valor siguen siendo datos personales vinculables. No se aprueba E5 ni retención
personal adicional. Motivos administrativos no son obligatorios ni se añade
captura de texto libre en esta etapa.

## D1 y contrato administrativo

`MatchWritePrecondition` produce `gmrs1.<64 hexadecimales minúsculos>` en servidor.
Los formularios de Liga/Copa de categoría y el detalle Blade de conflicto llevan
campo oculto. Los GET administrativos under-review y conflict y las respuestas
administrativas de mutación incluyen el token en su `MatchResource`. React
transporta el recibido con el detalle mostrado y conserva los datos ante 409;
no deriva ni reemplaza automáticamente el token para reenviar la intención.
No se expone en Resources públicos o de participante.

`MatchFormSnapshot` agrupa cada partido y su token. Todas sus relaciones de
presentación se materializan en una transacción raíz corta RR/read-only, sin
locks exclusivos de categoría y sin completar el formulario después del cierre.
El resto de la página administrativa puede usar sus lectores existentes.

El token incorpora propósito/versionado, estado deportivo, reportes, cabeza o
ausencia explícita, calendario, clasificación de ronda/modalidad, estados de
entradas, solicitudes y evidencia relevante de retirada. Al mutar se calcula
desde filas actuales bloqueadas. Los guards oficiales y de retirada preceden
a la comparación de estado en el servicio; el token no permite eludirlos.

| Situación | Respuesta |
| --- | --- |
| Token ausente/malformado | Validación 422 en JSON; errores de formulario Blade. No se recorta el token mediante TrimStrings. |
| Token bien formado pero obsoleto | API 409 con message y data:null; Blade redirect con flash error. |
| Cadena incoherente | API 409; GET/HEAD Blade 409 sin redirect ni token; mutaciones Blade con flash. Requiere investigación técnica. |
| Resultado oficial o retirada protegidos | Guard original y su precedencia. |
| Conflicto 1213/1205 en raíz | Conflicto controlado existente, sin efecto deportivo parcial. |
| Error SQL/conexión diferente | Se propaga; no se presenta como conflicto deportivo ni se reintenta. |

La cabeza detecta ABA deportivo instrumentado. No hay garantía de ABA puro de
calendario que vuelva a valores idénticos sin evidencia durable adicional.
Los reportes concurrentes de ambos participantes no requieren token. No se añade
columna genérica de versión de partido.

## Transacciones y concurrencia

`updateFromAdmin` exige raíz propia RC, incluso para un no-op. Rechaza cualquier
transacción ambiental, también RC, antes de seleccionar aislamiento, bloquear
o escribir. No hay coordinador ni bypass para testing.

Validación, conflictos, reportes y retirada abren RC en raíz y conservan las
transacciones externas compatibles RR/RC. El propietario externo debe respetar
categoría antes que hijos y abortar la unidad cuando se invalida. No se modifica
su aislamiento ni se finge renovar un snapshot RR mediante savepoints.

Se selecciona aislamiento en el PDO físico y se verifica identidad tras BEGIN,
antes del primer lock. Coordenadas iniciales son una pista; el guard revalida
categoría, ronda y partido con lecturas bloqueadas. Estado, reportes, solicitudes,
evidencia y cadena decisivos usan locking reads. No se usan refresh/loadMissing
para reconstruir before ni cabeza. La modalidad sigue la invariante existente:
no puede cambiar mientras haya participantes protegidos. No se introduce ningún
lock shared de campeonato. El digest v2 de retirada y su límite de metadatos en
contextos externos RR se conservan.

1213/1205 descartan la unidad completa, incluidos cambios previos del propietario
externo; en ambient se propaga el fatal diferenciado. Otros errores SQL anidados
también invalidan la unidad externa, intentando rollback íntegro. Si falla la
conexión o el resultado del commit es incierto, se conserva esa incertidumbre.
El fatal es un contrato: si un llamador lo ignora, no impide físicamente escribir
después en autocommit. Nunca se reintenta sólo una revisión ni se usa un job
posterior al commit.

### Consumidor de oficialización de Liga v2

B3 lee las cadenas desde c4 dentro del mutex de categoría. Un primer reporte
histórico, anterior a R1, deja el encuentro `submitted`, identifica al autor y
mantiene nulos los campos del resultado. El clasificador de Liga reconoce
esta transición como deportiva pendiente cuando el autor coincide con el
reporte verificado. La oficialización espera un desenlace acreditado. Si un
reporte concordante completa la validación antes de la emisión, ésta reevalúa
la cadena confirmada y congela el resultado genuino.
[Contrato de Liga v2](36-league-provenance-and-official-evidence.md#b3--activación-operacional).

### Lecturas bloqueadas adicionales de reportes

El reporte conserva el orden categoría/oficiales → ronda/partido → entradas y
retirada. La captura del writer relee partido, ronda, entradas y reportes y
verifica la cadena mediante locking reads. La carga de homeEntry/awayEntry,
sus jugadores, equipos y jugadores de equipo usa ahora FOR UPDATE; la consulta
de jugadores de pareja también bloquea las filas de team_members del join.
Se mantienen las lecturas actuales de reportes por lado y la relectura del
rival después del INSERT. La confirmación rival obtiene el tanteo dentro del
servicio bloqueado. Son locks adicionales de composición/evidencia, no un lock
shared de campeonato. Pueden aumentar contención entre operaciones que comparten
jugadores; 1213/1205 conservan el aborto de la unidad completa.

C26 usa procesos independientes, barreras publicadas con rename y observación
de INNODB_LOCK_WAITS/INNODB_TRX filtrada por connection ID. El polling permite
renovar la caché breve de information_schema; la condición de avance siempre es
la fila real de espera. Cubre commits de reportes concordantes/discrepantes y
propuestas/confirmaciones de reprogramación entre coordenadas y categoría,
incluida RR externa donde está soportada, con tokens antiguos y nuevos.

## Límites y evidencia

- Append-only y detección de cadenas corresponden a los writers de aplicación;
  las FK/CHECK no autentican frente a SQL privilegiado que reescriba evidencia.
- La desaparición completa de todas las revisiones sin un testigo independiente
  no se detecta universalmente. No se instala un marcador ni backfill para ello.
- La verificación completa de cadenas crece con su longitud; no se sustituye por
  un MAX o una cabeza leída desde snapshot antiguo.
- Los conflictos de locks heredados siguen siendo posibles. Se garantiza aborto
  de la unidad, no ausencia universal de deadlocks.
- Las pruebas de sustitución de PDO y error tras commit son inyecciones
  conservadoras, no una reproducción de pérdida real del ACK en red.
- La activación en versiones mixtas o remotos requiere un procedimiento y
  autorización posteriores. Esta etapa no los proporciona.

Resultados finales y comandos de este bloque: [05-testing.md](05-testing.md).
Ninguna evidencia histórica de Stage 1 sustituye sus pruebas operacionales.
Frontend coordina el transporte del token. Se ha revisado knowledge/: no cambia
porque no se modifican reglas editoriales del deporte ni se crea contenido público.


## Inventario completo del cambio Stage 2

**81 archivos respecto de `25eaa15`**: 65 del alcance previo a la auditoría,
13 incorporados por M-1–M-5 y tres políticas/asignador incorporados por N-1.
Dentro del conjunto se han tocado
**23 archivos** al remediar M-1–M-5; su inventario diferencial figura abajo.
Todo sigue sin preparar ni commit. La normalización LF de `03-api-contract.md`
pertenece al bloque inicial; no añade comportamiento en párrafos ajenos.

### Aplicación backend

- [backend/app/Exceptions/MatchParticipantTransactionInvalidatedException.php](../backend/app/Exceptions/MatchParticipantTransactionInvalidatedException.php) — modificado.
- [backend/app/Exceptions/ResultRevisionIntegrityException.php](../backend/app/Exceptions/ResultRevisionIntegrityException.php) — nuevo.
- [backend/app/Exceptions/ScheduleGenerationException.php](../backend/app/Exceptions/ScheduleGenerationException.php) — nuevo.
- [backend/app/Exceptions/StaleMatchWritePreconditionException.php](../backend/app/Exceptions/StaleMatchWritePreconditionException.php) — nuevo.
- [backend/app/Http/Controllers/Admin/CategoryController.php](../backend/app/Http/Controllers/Admin/CategoryController.php) — modificado.
- [backend/app/Http/Controllers/Admin/ChampionshipController.php](../backend/app/Http/Controllers/Admin/ChampionshipController.php) — modificado.
- [backend/app/Http/Controllers/Admin/GameMatchController.php](../backend/app/Http/Controllers/Admin/GameMatchController.php) — modificado.
- [backend/app/Http/Controllers/Admin/MatchConflictController.php](../backend/app/Http/Controllers/Admin/MatchConflictController.php) — modificado.
- [backend/app/Http/Controllers/Api/V1/Admin/MatchController.php](../backend/app/Http/Controllers/Api/V1/Admin/MatchController.php) — modificado.
- [backend/app/Http/Controllers/Api/V1/MatchController.php](../backend/app/Http/Controllers/Api/V1/MatchController.php) — modificado.
- [backend/app/Http/Controllers/Concerns/HandlesScheduleMutationErrors.php](../backend/app/Http/Controllers/Concerns/HandlesScheduleMutationErrors.php) — nuevo.
- [backend/app/Http/Requests/Admin/ResolveMatchConflictRequest.php](../backend/app/Http/Requests/Admin/ResolveMatchConflictRequest.php) — modificado.
- [backend/app/Http/Requests/Admin/UpdateGameMatchRequest.php](../backend/app/Http/Requests/Admin/UpdateGameMatchRequest.php) — modificado.
- [backend/app/Http/Resources/MatchResource.php](../backend/app/Http/Resources/MatchResource.php) — modificado.
- [backend/app/Services/CategoryEntryWithdrawalService.php](../backend/app/Services/CategoryEntryWithdrawalService.php) — modificado.
- [backend/app/Services/ChampionshipCalendarWindow.php](../backend/app/Services/ChampionshipCalendarWindow.php) — modificado.
- [backend/app/Services/CupSchedulePolicy.php](../backend/app/Services/CupSchedulePolicy.php) — modificado.
- [backend/app/Services/GameMatchResultRevisionWriter.php](../backend/app/Services/GameMatchResultRevisionWriter.php) — nuevo.
- [backend/app/Services/GenerateCupService.php](../backend/app/Services/GenerateCupService.php) — modificado.
- [backend/app/Services/GenerateLeagueScheduleService.php](../backend/app/Services/GenerateLeagueScheduleService.php) — modificado.
- [backend/app/Services/LeagueWeekendAllocator.php](../backend/app/Services/LeagueWeekendAllocator.php) — modificado.
- [backend/app/Services/MatchFormSnapshot.php](../backend/app/Services/MatchFormSnapshot.php) — nuevo.
- [backend/app/Services/MatchParticipantTransaction.php](../backend/app/Services/MatchParticipantTransaction.php) — modificado.
- [backend/app/Services/MatchResultReportService.php](../backend/app/Services/MatchResultReportService.php) — modificado.
- [backend/app/Services/MatchResultService.php](../backend/app/Services/MatchResultService.php) — modificado.
- [backend/app/Services/MatchWritePrecondition.php](../backend/app/Services/MatchWritePrecondition.php) — nuevo.
- [backend/app/Services/ResultRevisionCanonicalJson.php](../backend/app/Services/ResultRevisionCanonicalJson.php) — nuevo.
- [backend/bootstrap/app.php](../backend/bootstrap/app.php) — modificado.
- [backend/resources/views/admin/categories/show.blade.php](../backend/resources/views/admin/categories/show.blade.php) — modificado.
- [backend/resources/views/admin/errors/result-revision-integrity.blade.php](../backend/resources/views/admin/errors/result-revision-integrity.blade.php) — nuevo.
- [backend/resources/views/admin/match-conflicts/show.blade.php](../backend/resources/views/admin/match-conflicts/show.blade.php) — modificado.

### Pruebas backend

- [backend/tests/Concerns/CleansTruncatedDatabase.php](../backend/tests/Concerns/CleansTruncatedDatabase.php) — nuevo.
- [backend/tests/Feature/AdminCategoryOfficialResultTest.php](../backend/tests/Feature/AdminCategoryOfficialResultTest.php) — modificado.
- [backend/tests/Feature/AdminCategoryTest.php](../backend/tests/Feature/AdminCategoryTest.php) — modificado.
- [backend/tests/Feature/AdminGameMatchUpdateTest.php](../backend/tests/Feature/AdminGameMatchUpdateTest.php) — modificado.
- [backend/tests/Feature/AdminMatchConflictResolutionTest.php](../backend/tests/Feature/AdminMatchConflictResolutionTest.php) — modificado.
- [backend/tests/Feature/AdminPlayerProfileIntegrityTest.php](../backend/tests/Feature/AdminPlayerProfileIntegrityTest.php) — modificado.
- [backend/tests/Feature/CategoryCompetitionPdfExportTest.php](../backend/tests/Feature/CategoryCompetitionPdfExportTest.php) — modificado.
- [backend/tests/Feature/CompetitionScheduleDateTimeContractTest.php](../backend/tests/Feature/CompetitionScheduleDateTimeContractTest.php) — modificado.
- [backend/tests/Feature/CompetitionWithdrawalWriterConcurrencyTest.php](../backend/tests/Feature/CompetitionWithdrawalWriterConcurrencyTest.php) — modificado.
- [backend/tests/Feature/CompetitionWithdrawalWritersTest.php](../backend/tests/Feature/CompetitionWithdrawalWritersTest.php) — modificado.
- [backend/tests/Feature/CupOfficialResultConcurrencyTest.php](../backend/tests/Feature/CupOfficialResultConcurrencyTest.php) — modificado.
- [backend/tests/Feature/CupOfficialResultLifecycleTest.php](../backend/tests/Feature/CupOfficialResultLifecycleTest.php) — modificado.
- [backend/tests/Feature/CupResultWorkflowTest.php](../backend/tests/Feature/CupResultWorkflowTest.php) — modificado.
- [backend/tests/Feature/GameMatchResultRevisionWriterTest.php](../backend/tests/Feature/GameMatchResultRevisionWriterTest.php) — nuevo.
- [backend/tests/Feature/GenerateCupServiceTest.php](../backend/tests/Feature/GenerateCupServiceTest.php) — modificado.
- [backend/tests/Feature/LeagueOfficialResultLifecycleTest.php](../backend/tests/Feature/LeagueOfficialResultLifecycleTest.php) — modificado.
- [backend/tests/Feature/LeagueOfficializationWithdrawalTest.php](../backend/tests/Feature/LeagueOfficializationWithdrawalTest.php) — modificado.
- [backend/tests/Feature/MatchParticipantConcurrencyTest.php](../backend/tests/Feature/MatchParticipantConcurrencyTest.php) — modificado.
- [backend/tests/Feature/MatchResultWorkflowTest.php](../backend/tests/Feature/MatchResultWorkflowTest.php) — modificado.
- [backend/tests/Feature/OfficialResultMutationGuardTest.php](../backend/tests/Feature/OfficialResultMutationGuardTest.php) — modificado.
- [backend/tests/Feature/PublicMatchResourceTest.php](../backend/tests/Feature/PublicMatchResourceTest.php) — modificado.
- [backend/tests/Feature/ResultRevisionAdministrativeHtmlTest.php](../backend/tests/Feature/ResultRevisionAdministrativeHtmlTest.php) — nuevo.
- [backend/tests/Feature/ResultRevisionConcurrencyTest.php](../backend/tests/Feature/ResultRevisionConcurrencyTest.php) — nuevo.
- [backend/tests/Feature/ResultRevisionRegenerationFailureTest.php](../backend/tests/Feature/ResultRevisionRegenerationFailureTest.php) — nuevo.
- [backend/tests/Feature/ResultRevisionStage2Test.php](../backend/tests/Feature/ResultRevisionStage2Test.php) — nuevo.
- [backend/tests/Feature/VenueOccupancyConcurrencyTest.php](../backend/tests/Feature/VenueOccupancyConcurrencyTest.php) — modificado.
- [backend/tests/Support/AdministrativeMatchPrecondition.php](../backend/tests/Support/AdministrativeMatchPrecondition.php) — nuevo.
- [backend/tests/Support/CompetitionWithdrawalWriterRaceWorker.php](../backend/tests/Support/CompetitionWithdrawalWriterRaceWorker.php) — modificado.
- [backend/tests/Support/CompetitionWriterActions.php](../backend/tests/Support/CompetitionWriterActions.php) — modificado.
- [backend/tests/Support/MemoryProfileBootstrap.php](../backend/tests/Support/MemoryProfileBootstrap.php) — nuevo.
- [backend/tests/Support/MemoryProfileGcBootstrap.php](../backend/tests/Support/MemoryProfileGcBootstrap.php) — nuevo.
- [backend/tests/Support/OfficialResultRaceWorker.php](../backend/tests/Support/OfficialResultRaceWorker.php) — modificado.
- [backend/tests/Support/ResultRevisionRaceWorker.php](../backend/tests/Support/ResultRevisionRaceWorker.php) — nuevo.
- [backend/tests/Support/VenueOccupancyRaceWorker.php](../backend/tests/Support/VenueOccupancyRaceWorker.php) — modificado.
- [backend/tests/TestCase.php](../backend/tests/TestCase.php) — modificado.
- [backend/tests/Unit/ResultRevisionCanonicalJsonTest.php](../backend/tests/Unit/ResultRevisionCanonicalJsonTest.php) — nuevo.
- [backend/tests/Unit/ResultRevisionClassificationTest.php](../backend/tests/Unit/ResultRevisionClassificationTest.php) — nuevo.

### Frontend

- [frontend/src/hooks/useConflicts.js](../frontend/src/hooks/useConflicts.js) — modificado.
- [frontend/src/hooks/useConflicts.test.jsx](../frontend/src/hooks/useConflicts.test.jsx) — nuevo.

### Documentación

- [CHANGELOG.md](../CHANGELOG.md) — modificado.
- [docs/01-domain.md](01-domain.md) — modificado.
- [docs/03-api-contract.md](03-api-contract.md) — modificado.
- [docs/05-testing.md](05-testing.md) — modificado.
- [docs/06-roadmap.md](06-roadmap.md) — modificado.
- [docs/07-decisions.md](07-decisions.md) — modificado.
- [docs/36-league-provenance-and-official-evidence.md](36-league-provenance-and-official-evidence.md) — modificado.
- [docs/37-result-revision-persistence.md](37-result-revision-persistence.md) — modificado.
- [docs/38-result-revision-writers.md](38-result-revision-writers.md) — nuevo.
- [docs/CURRENT_STATE.md](CURRENT_STATE.md) — modificado.
- [docs/README.md](README.md) — modificado.

## Remediación focal de auditoría independiente — M-1 a M-5

La auditoría de implementación comunicó GO WITH CONDITIONS, sin BLOCKER/HIGH,
y cinco MEDIUM previos al commit. Esta remediación preserva D1/D2 y no activa
E6, P1/P2, c3, backfill, purga ni operaciones remotas. La evidencia inicial de
512 MB de arriba es histórica; la investigación y el resultado actualizado del
runner se registran en `05-testing.md`, apartado de remediación.

### M-1 / M-5 — Formularios reales y errores visibles

El detalle Blade de conflicto muestra ahora el flash error y el error de
validación write_precondition mediante alerts Bootstrap con role=alert.
Conserva los errores de tanteo existentes. Los errores de precondición de ese
FormRequest tienen mensajes españoles que requieren recargar el formulario.
Los contratos API 422/409 no cambian.

Las pruebas renderizan las páginas reales de categoría y conflicto, extraen
por action cada campo oculto y sus inputs asociados mediante form=id y envían
esos valores. Comprueban Liga/Copa, resolución, D2 por edición de calendario,
tokens de otro partido, token obsoleto y token ausente/malformado. En rechazos
comparan partido, reportes, revisiones y evidencia antes/después. El hook React
comprueba transporte del token del detalle actualmente seleccionado y ausencia
de refresh/reenvío automático ante 409. No se sustituye el token del POST.

### M-2 — Protección FK e información técnica

**Decisión expresa de alcance:** no se implementa en Stage 2 un nuevo preflight
E6 para borrado o regeneración. Un partido validado y devuelto a scheduled
conserva su revisión. Los guards históricos basados en estado vivo pueden dejar
pasar la operación hasta que fk_gmrr_match rechace el DELETE con 1451. Esa FK
permanece activa; su fallo revierte la transacción completa.

Los controladores de Liga/Copa comparten una respuesta técnica genérica y
reportan la excepción sólo en servidor. No muestran SQL, constraint names,
stack traces ni mensajes de Throwable arbitrarios. La revisión de la cadena
de causas impide también exponer un PDOException envuelto. Los rechazos de
negocio ya existentes de los generadores reciben ScheduleGenerationException,
subclase de RuntimeException; no se cambian sus condiciones ni sus mensajes.
Los guards de dominio tipados mantienen su precedencia.

No se clasifica automáticamente un 1451 como historia deportiva protegida.
Tanto una FK de revisiones como otra FK o un fallo inesperado dan el mensaje:
«No se pudo confirmar el cambio de calendario. Recarga la página y, si persiste
el problema, solicita una revisión técnica». No se afirma rollback de un commit
incierto. La causa técnica exacta queda disponible al operador en el reporte
servidor, no en el HTML.

Las pruebas de Liga, regeneración de Copa, regeneración de finales y borrado
puro verifican un 1451 real de fk_gmrr_match y comparan todas las filas antes/
después. En Copa se ejecuta una eliminación previa de fixtures no revisadas,
que también debe revertirse. No desaparecen rondas, partidos ni revisiones.
Se comprueban además un 1451 ajeno y una excepción SQL envuelta, sin atribuirles
una razón E6 inventada.

**Límite interino:** la UX comunica un fallo técnico controlado, no una razón
E6 específica. El guard preventivo de historia/revisiones y su rechazo de
dominio se reservan para la etapa futura de guards, con autorización propia,
matriz de concurrencia y precedencia oficial. Esta remediación no acredita
conformidad operacional completa con ADR-063.

### M-4 — Lecturas con una cadena dañada

El handler anterior usaba back() también en GET; con Referer igual a la URL
solicitada podía devolver un redirect a la misma pantalla y repetirse sin
mostrar el error. GET/HEAD HTML devuelven ahora una página explícita 409, sin
Location ni token, con aviso de revisión técnica y enlace al panel. JSON
conserva message/data:null y 409. Las mutaciones conservan su comportamiento
fail-closed y los flashes de Blade.

Una cadena dañada bloquea el formulario y cualquier lote de lectura que la
incluya: la página de categoría y la lista administrativa API under-review
pueden quedar indisponibles completas. No se genera un token sustituto ni se
renderiza una colección parcial que oculte corrupción. Otras categorías sin
esa cadena siguen disponibles. Las pruebas cubren Referer autorreferente,
GET/HEAD, detalle y colección JSON, y conservación de las filas dañadas.

Recuperación: investigación técnica de sólo lectura para delimitar categoría,
partidos, secuencias y causa; no se presenta como un simple formulario obsoleto.
No existe reparación, baseline, rebase, backfill ni bypass administrativo. Una
recuperación mutante excepcional requiere evidencia fiable, plan revisado y
autorización específica separada; recargar no modifica la cadena.

### M-3 — Memoria de la suite

La instrumentación opcional MemoryProfileBootstrap registra memoria PHP usada,
asignada, picos y gc_status por test, sin elevar el límite. La rama diagnóstica
MemoryProfileGcBootstrap fuerza GC sólo para el ensayo A/B. Se reproducen el
baseline Stage 1 exportado de 25eaa15, Stage 2 sin limpieza y Stage 2 con
recolección. No se cambia de rama ni se copia configuración privada; el control
usa una clave pública sintética de testing y el mismo vendor/composer.lock.

Se demuestra memoria cíclica recuperable entre casos: hasta 20.661.984 bytes en
un caso de PDF. El mayor conjunto de tests reduce el margen ya muy estrecho de
Stage 1 y cambia la fase de GC automático. No se ha encontrado un acumulador
persistente de cadenas en el writer; éste conserva sólo dependencias, y sus
payloads/cadenas son locales a la operación. No se relaja la verificación ni
se cambia la canonicalización para reducir memoria. El fallo se manifiesta al
pedir un buffer de imagen, pero atribuir su causa a los tests de imágenes sin
medir la memoria anterior era insuficiente.

Tests\TestCase recoge ciclos y libera las cachés del asignador PHP después del
teardown de Laravel. No altera transacciones, reglas, límites de producción ni
objetos vivos. El runner oficial y php.ini conservan **256 MB**. Las mediciones,
salidas brutas, resultados y comparación final constan en `05-testing.md`.


### Inventario diferencial de la remediación

23 archivos cambiados respecto del estado Stage 2 auditado: 7 archivos nuevos
y 16 existentes modificados. Incluye seis archivos que estaban limpios en el
árbol inicial y se incorporan al alcance; no descarta los otros cambios Stage 2.

- [CHANGELOG.md](../CHANGELOG.md) — modificado sobre Stage 2 previo.
- [backend/app/Exceptions/ScheduleGenerationException.php](../backend/app/Exceptions/ScheduleGenerationException.php) — nuevo.
- [backend/app/Http/Controllers/Admin/CategoryController.php](../backend/app/Http/Controllers/Admin/CategoryController.php) — modificado sobre Stage 2 previo.
- [backend/app/Http/Controllers/Admin/ChampionshipController.php](../backend/app/Http/Controllers/Admin/ChampionshipController.php) — existente incorporado al alcance.
- [backend/app/Http/Controllers/Concerns/HandlesScheduleMutationErrors.php](../backend/app/Http/Controllers/Concerns/HandlesScheduleMutationErrors.php) — nuevo.
- [backend/app/Http/Requests/Admin/ResolveMatchConflictRequest.php](../backend/app/Http/Requests/Admin/ResolveMatchConflictRequest.php) — modificado sobre Stage 2 previo.
- [backend/app/Services/GenerateCupService.php](../backend/app/Services/GenerateCupService.php) — existente incorporado al alcance.
- [backend/app/Services/GenerateLeagueScheduleService.php](../backend/app/Services/GenerateLeagueScheduleService.php) — existente incorporado al alcance.
- [backend/bootstrap/app.php](../backend/bootstrap/app.php) — modificado sobre Stage 2 previo.
- [backend/resources/views/admin/errors/result-revision-integrity.blade.php](../backend/resources/views/admin/errors/result-revision-integrity.blade.php) — nuevo.
- [backend/resources/views/admin/match-conflicts/show.blade.php](../backend/resources/views/admin/match-conflicts/show.blade.php) — modificado sobre Stage 2 previo.
- [backend/tests/Feature/ResultRevisionAdministrativeHtmlTest.php](../backend/tests/Feature/ResultRevisionAdministrativeHtmlTest.php) — nuevo.
- [backend/tests/Feature/ResultRevisionRegenerationFailureTest.php](../backend/tests/Feature/ResultRevisionRegenerationFailureTest.php) — nuevo.
- [backend/tests/Feature/ResultRevisionStage2Test.php](../backend/tests/Feature/ResultRevisionStage2Test.php) — modificado sobre Stage 2 previo.
- [backend/tests/Feature/VenueOccupancyConcurrencyTest.php](../backend/tests/Feature/VenueOccupancyConcurrencyTest.php) — existente incorporado al alcance.
- [backend/tests/Support/MemoryProfileBootstrap.php](../backend/tests/Support/MemoryProfileBootstrap.php) — nuevo.
- [backend/tests/Support/MemoryProfileGcBootstrap.php](../backend/tests/Support/MemoryProfileGcBootstrap.php) — nuevo.
- [backend/tests/TestCase.php](../backend/tests/TestCase.php) — existente incorporado al alcance.
- [docs/05-testing.md](05-testing.md) — modificado sobre Stage 2 previo.
- [docs/06-roadmap.md](06-roadmap.md) — existente incorporado al alcance.
- [docs/38-result-revision-writers.md](38-result-revision-writers.md) — modificado sobre Stage 2 previo.
- [docs/CURRENT_STATE.md](CURRENT_STATE.md) — modificado sobre Stage 2 previo.
- [frontend/src/hooks/useConflicts.test.jsx](../frontend/src/hooks/useConflicts.test.jsx) — modificado sobre Stage 2 previo.

Verificación de remediación: **M-1, M-2, M-3, M-4 y M-5 RESOLVED** en el
alcance aprobado. Foco 160/933 y backend completo 3.386/27.677 PASS a 256 MB;
3 tests React, ESLint, build, Pint y lint PASS. Picos, salidas y logs íntegros:
`05-testing.md`, apartado de remediación. Auditoría diferencial final pendiente;
sin Git de escritura, E6 nuevo, P1/P2, c3 ni acciones remotas.

## Corrección final N-1 — Mensajes de calendario y frontera técnica

La auditoría diferencial independiente confirma M-1–M-5 RESOLVED, sin
BLOCKER/HIGH, y detecta N-1: las políticas seguían lanzando RuntimeException
para validaciones esperadas, por lo que el handler ocultaba sus instrucciones
tras el mensaje técnico genérico.

ChampionshipCalendarWindow y CupSchedulePolicy lanzan ahora la excepción
existente ScheduleGenerationException, subclase compatible de RuntimeException
sin constructor propio. Se mantienen exactamente las condiciones y los textos:

- Fechas ausentes: «Define las fechas de inicio y fin del campeonato antes de
  generar el calendario».
- Ventana insuficiente o invertida: revisar fecha de fin, duración requerida
  y las dos semanas reservadas para Copa.
- Copa sin grupo de edad: clasificar la categoría identificada antes de generar.
- Copa sin género requerido: «Define el género de la categoría antes de generar
  la Copa». La excepción juvenil existente, que no requiere género para fijar
  la hora, se conserva.

Los dos rechazos esperados de capacidad de LeagueWeekendAllocator también
usan esa excepción. GenerateLeagueScheduleService añade «Jornada N» sólo al
capturar ese tipo explícito. Ya no convierte cualquier RuntimeException del
asignador en un error de negocio seguro. No se amplía la allowlist del handler,
ni se modifican controladores, autorización, redirects, reglas, locks o unidades
transaccionales. Una causa PDOException, incluso envuelta por una excepción
reconocida, continúa teniendo precedencia y recibe el mensaje técnico genérico.

Las regresiones HTTP extraen el flash y renderizan su destino real; comprueban
los mensajes, ausencia de SQL/constraints/stack, ausencia de success y snapshot
íntegro tras el rechazo. Incluyen falta de inicio, fin o ambos, ventana corta e
invertida, edad y género de Copa, capacidad esperada y fallos inesperados
RuntimeException/PDOException/Error del asignador. Estos últimos ocurren después
de eliminar fixtures reemplazables, y prueban su restauración por rollback.
La columna persistida gender es NOT NULL: su caso ausente se inyecta en la
frontera de la política durante una petición real y ejecuta finalHour real;
no se fabrica una fila imposible ni se altera el esquema para el test.
Invitados siguen redirigidos al login y participantes reciben 403.

### Observaciones LOW conservadas

**L-1 — Borrado de contenedores, límite interino:** hasta la futura etapa de
guards E6, borrar una categoría, campeonato o temporada que contenga partidos
protegidos por revisiones puede terminar en HTTP 500 por FK. La transacción se
revierte y protege los datos, pero no existe todavía rechazo E6 de dominio
controlado para esas rutas. **La activación productiva debe verificar
APP_DEBUG=false** para no exponer detalles internos en errores no capturados.
Esta comprobación queda como condición operacional futura; no se accede a
infraestructura remota ni se implementan guards en esta corrección.

**L-2 — Fallos inesperados de Liga:** el controlador reporta el fallo en servidor
y presenta el mensaje técnico genérico. No muestra mensajes arbitrarios de
Throwable, RuntimeException o PDOException. La instrucción accionable se reserva
a los rechazos de dominio tipados; no se infiere E6 de un errno 1451.

Aquel cierre dejó P1/P2, guards E6 y c3 para bloques posteriores. Sin backfill, reparación automática,
purga, migraciones remotas, despliegues ni operaciones Git de escritura.

Inventario N-1 respecto del árbol previo:

- [backend/app/Services/ChampionshipCalendarWindow.php](../backend/app/Services/ChampionshipCalendarWindow.php).
- [backend/app/Services/CupSchedulePolicy.php](../backend/app/Services/CupSchedulePolicy.php).
- [backend/app/Services/LeagueWeekendAllocator.php](../backend/app/Services/LeagueWeekendAllocator.php).
- [backend/app/Services/GenerateLeagueScheduleService.php](../backend/app/Services/GenerateLeagueScheduleService.php).
- [backend/tests/Feature/ResultRevisionRegenerationFailureTest.php](../backend/tests/Feature/ResultRevisionRegenerationFailureTest.php).
- [docs/38-result-revision-writers.md](38-result-revision-writers.md).
- [docs/05-testing.md](05-testing.md).
- [docs/CURRENT_STATE.md](CURRENT_STATE.md).

Ocho archivos modificados; ninguno nuevo. El inventario Stage 2 asciende a 81
por tres servicios que antes estaban limpios. Evidencia final de ejecución
oficial sin bootstrap diagnóstico: apartado N-1 de `05-testing.md`.

**N-1 RESOLVED.** Foco 219 tests / 1.482 aserciones, exit 0; suite completa
plana final 3.399 / 27.832, 264,81 s, exit 0. Pint: 65 archivos PHP, PASS;
sintaxis: 68 PHP/Blade, PASS; los 51 artefactos protegidos siguen idénticos.

La primera suite plana completó sin OOM, pero falló una observación de espera
de categoría en CompetitionWithdrawalWriterConcurrencyTest (1 failed / 3.398
passed, exit 1). Su clase pasó aislada (37 / 241) y la repetición completa pasó
sin cambiar código. Se conservan ambos logs y no se debilita el helper. La
causa de esa intermitencia no está demostrada; no se atribuye a N-1 ni se
presenta como corregida. **GO WITH CONDITIONS para commit de Stage 2:** mantener
su seguimiento explícito. L-1 conserva además la comprobación APP_DEBUG=false
antes de cualquier activación productiva futura, que no está autorizada aquí.
Ninguna observación amplía este bloque a E6 ni a etapas posteriores.


## Extensión DM-2 de `admin_status_changed`

El archivo registra cambios `scheduled → postponed` con el writer existente.
El payload causal identifica el evento de archivo real y conserva las
coordenadas de calendario. El writer comprueba el motivo de revisión, acción,
UUID, actor, categoría, partido y valores anteriores contra el evento y sus
partidos. La retirada conserva su causalidad propia. La validación sigue
aceptando los formatos de revisiones anteriores y sus bytes se conservan.
La confirmación escribe estado, evento, evidencia y revisiones en una sola
raíz. [Contrato DM-2](40-category-administrative-archive.md).

## Procedencia operacional B2.c3

El writer contrasta la generación vigente y su digest con el fixture,
incluidas la ronda y las identidades de los dos lados. Una revisión nueva con
pertenencia acreditada guarda `manifested_generation` y la pareja de
referencias ID/digest. La lectura de la cadena verifica esa pertenencia para
cada revisión enlazada. La cobertura, los bytes y los enlaces de revisiones
históricas se conservan. Las revisiones de archivo DM-2 mantienen la causa
`archive_event_id` y pueden acreditar el mismo manifest. Una reprogramación
sólo de calendario sigue fuera del journal deportivo. [Contrato operativo](36-league-provenance-and-official-evidence.md#b2c3c4--implementación-local).

## Copa B4.1 y B4.2

Renuncias y retiradas de Copa conservan la cadena de revisiones de partidos.
B4.2 guarda las resoluciones por retirada en evidencia independiente y
verifica la cadena genuina cuando utiliza un partido validado del cuadro.
`ck_gmrr_event` y `ck_gmrr_withdrawal_cause` conservan su dominio. La guarda
común protege las resoluciones, sus partidos de origen y las semifinales de
las que ya dependen fases posteriores de un cuadro acreditado. Los writers
ordinarios siguen verificando la precondición `gmrs1` para resultados.
[Contrato B4.2](41-cup-withdrawals.md#5-b42--retiradas-tras-el-sorteo).

## Prefijo histórico de resultados de Copa v2

El documento interno `cup-source-v2` referencia por ID y digest el prefijo
del diario verificado por B4.2 y conserva el estado terminal de partido.
`GameMatchResultRevisionWriter::verifyCupV2Prefix` reutiliza las
comprobaciones de secuencia, continuidad, evento, comando y digest. La
pertenencia procede de las coordenadas congeladas y las retiradas de Copa
se verifican mediante B4.2. La reconstrucción sigue recuperando el mismo
prefijo cuando el diario contiene revisiones posteriores. Los snapshots
derivados corresponden a partidos genuinos validados.
[Contrato B4.3](41-cup-withdrawals.md#6-b43--evidencia-cup-source-v2).

En B4.3b, con Copa v2 vigente, los escritores que usan
`OfficialResultMutationGuard::lockAndGuardMatch` (`MatchResultService`,
`MatchResultReportService` y la resolución de reprogramaciones) rechazan
también el tercer puesto. Las pruebas cubren reset, corrección, reporte y
confirmación de una reprogramación pactada. Tras la reapertura, una
corrección legítima añade revisiones al diario; la versión anterior sigue
verificando su prefijo original y la nueva emisión referencia el prefijo
ampliado.
[Contrato B4.3b](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2).

Con B4.3c, los workflows de resultado y de reprogramación informan del
bloqueo `cup_match_resolved`. Los writers de ambos recorridos mantienen
la comprobación bajo el bloqueo de categoría cuando reciben una petición
directa o desde una vista obsoleta. La resolución se guarda en la evidencia
de Copa. El diario de revisiones continúa acreditando los resultados genuinos.

## Evidencia cerrada por una resolución de incidencia (G0.4)

`MatchResultReportService` rechaza cualquier envío o confirmación de un jugador
si algún reporte del partido, de su lado o del rival, está cerrado en
`league_incident_resolutions`. `MatchRescheduleRequestService` rechaza enviar,
reenviar o confirmar una solicitud cerrada. Las consultas bloquean las filas de
resolución dentro de la transacción del escritor. Las resoluciones no escriben
revisiones de resultado: anclan la cabeza vigente. La edición administrativa
auditada sigue siendo la vía de un resultado genuino posterior.
[Contrato](42-league-incidents-and-withdrawal-administration.md#irrevocabilidad-de-la-incidencia-no-del-partido).

G0.5b-FIX no cambia estos writers. Alinea con ellos las acciones que la API
ofrece (`incident_closed`) y deja de serializar los reportes cerrados en los
flujos del participante.
[Contrato](42-league-incidents-and-withdrawal-administration.md#acciones-alineadas-con-los-writers-m02m03).
La validez de una resolución exige además su ancla causal verificada. Las
resoluciones siguen sin escribir revisiones.
[Regla](42-league-incidents-and-withdrawal-administration.md#ancla-causal-verificada-m01).

## Instantes de los writers y orden causal (G0.5b-CLOCK)

Los writers de revisiones, observaciones, resoluciones y reaperturas guardan
el instante de escritura (`recorded_at`, `observed_at`, `resolved_at`,
`reopened_at`) como dato declarado. El orden entre escrituras se acredita por
la secuencia y el digest del diario, por el contexto capturado bajo bloqueo y
por las referencias persistidas, nunca por la comparación de esos instantes.
Una discrepancia cronológica queda como diagnóstico.

Los writers de Copa (retirada y generación de fases posteriores) conservan una
comprobación cronológica entre la resolución y su causa. Releen la Copa bajo
bloqueo antes de confirmar, así que una discrepancia revierte la transacción
sin dejar evidencia. Es un rechazo transitorio recuperable.
[Comparaciones examinadas](36-league-provenance-and-official-evidence.md#comparaciones-examinadas).
